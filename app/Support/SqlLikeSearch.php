<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Centrix operational list search (products, sales, customers).
 *
 * Apply only after the caller has scoped the query to the authenticated tenant:
 * organization_id, branch limits, and (for sales) CentrixSalesScope::excludeLegacyMaterialized().
 *
 * Uses substring matching (%term%) on Centrix tables; user-supplied % and _ are escaped.
 * Multi-word product queries require every token to match (AND), tokens may appear in any order.
 * Money-like terms also match exact unit_price (e.g. 6300, 6,300.00).
 */
class SqlLikeSearch
{
    /**
     * One unbroken search is turned into an ngram phrase. MySQL rejects that
     * (error 191) once the phrase exceeds 128 words, which a long pasted number does.
     */
    public const MAX_TERM_LENGTH = 80;

    public const TOO_LONG_MESSAGE = 'That search is too long. Use a shorter name, code, or number.';

    /** @var bool|null Cached for the request: ngram FULLTEXT index present + enabled. */
    protected static ?bool $productNameFulltext = null;

    public static function isTooLong(string $term): bool
    {
        return mb_strlen(trim($term)) > self::MAX_TERM_LENGTH;
    }

    /**
     * Stop before the query runs so a pasted string never becomes a server error.
     */
    public static function abortIfTooLong(string $term): void
    {
        if (! self::isTooLong($term)) {
            return;
        }

        throw new HttpResponseException(response()->json([
            'message' => self::TOO_LONG_MESSAGE,
            'code' => 'search_too_long',
        ], 422));
    }

    public static function escape(string $term): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term);
    }

    /**
     * Strip MySQL FULLTEXT boolean operators from a user token.
     */
    public static function escapeFulltextBooleanToken(string $token): string
    {
        $clean = preg_replace('/[+\-><()~*"@]+/', ' ', $token) ?? $token;
        $clean = trim(preg_replace('/\s+/', ' ', $clean) ?? '');

        return $clean;
    }

    /**
     * Whether product name search may use MySQL ngram FULLTEXT (pg_trgm equivalent).
     * Disabled in unit tests via PRODUCT_SEARCH_FULLTEXT=false unless overridden.
     */
    public static function canUseProductNameFulltext(): bool
    {
        if (self::$productNameFulltext !== null) {
            return self::$productNameFulltext;
        }

        if (! filter_var(env('PRODUCT_SEARCH_FULLTEXT', true), FILTER_VALIDATE_BOOLEAN)) {
            return self::$productNameFulltext = false;
        }

        try {
            $connection = DB::connection();
            if ($connection->getDriverName() !== 'mysql') {
                return self::$productNameFulltext = false;
            }
            if (! Schema::hasTable('products')) {
                return self::$productNameFulltext = false;
            }
            $indexes = collect(Schema::getIndexes('products'))->pluck('name')->all();

            return self::$productNameFulltext = in_array('products_product_name_ngram', $indexes, true);
        } catch (\Throwable) {
            return self::$productNameFulltext = false;
        }
    }

    /** @internal tests */
    public static function resetProductNameFulltextCache(): void
    {
        self::$productNameFulltext = null;
    }

    /** @internal tests */
    public static function forceProductNameFulltext(?bool $enabled): void
    {
        self::$productNameFulltext = $enabled;
    }

    /**
     * @return list<string>
     */
    public static function tokenize(string $term): array
    {
        $parts = preg_split('/[\s,;|\/]+/', trim($term)) ?: [];
        $tokens = [];
        foreach ($parts as $part) {
            $token = trim((string) $part);
            if ($token !== '') {
                $tokens[] = $token;
            }
        }

        return array_values(array_unique($tokens));
    }

    /**
     * Collapse spaces / punctuation the way POS client search does ("post man" ↔ "postman").
     */
    public static function compactSearchNeedle(string $term): string
    {
        $compact = preg_replace('/[\s\-_\/.]+/u', '', mb_strtolower(trim($term))) ?? '';

        return $compact;
    }

    /**
     * SQL expression that strips spaces / hyphens / underscores from a column (MySQL / SQLite).
     */
    protected static function compactColumnSql(string $column): string
    {
        return "REPLACE(REPLACE(REPLACE(LOWER({$column}), ' ', ''), '-', ''), '_', '')";
    }

    /**
     * Match product_name via ngram FULLTEXT when available, else LIKE contains.
     * Also matches spacing-insensitive compact form so "postman" finds "Post Man".
     *
     * @param  EloquentBuilder<mixed>|QueryBuilder  $inner
     */
    protected static function orWhereProductName(
        EloquentBuilder|QueryBuilder $inner,
        string $nameColumn,
        string $token,
        string $containsLike,
    ): void {
        $ftToken = self::escapeFulltextBooleanToken($token);
        $compact = self::compactSearchNeedle($token);
        $compactLike = $compact !== '' && mb_strlen($compact) >= 3
            ? '%'.self::escape($compact).'%'
            : null;

        if (self::canUseProductNameFulltext() && mb_strlen($ftToken) >= 2 && mb_strlen($ftToken) <= self::MAX_TERM_LENGTH) {
            // BOOLEAN MODE + ngram: substring-friendly; keep LIKE as OR for safety on odd tokens.
            $inner->orWhere(function ($name) use ($nameColumn, $ftToken, $containsLike, $compactLike) {
                $name->whereRaw('MATCH('.$nameColumn.') AGAINST(? IN BOOLEAN MODE)', [$ftToken])
                    ->orWhere($nameColumn, 'like', $containsLike);
                if ($compactLike !== null) {
                    $name->orWhereRaw(self::compactColumnSql($nameColumn).' LIKE ?', [$compactLike]);
                }
            });

            return;
        }

        $inner->orWhere(function ($name) use ($nameColumn, $containsLike, $compactLike) {
            $name->where($nameColumn, 'like', $containsLike);
            if ($compactLike !== null) {
                $name->orWhereRaw(self::compactColumnSql($nameColumn).' LIKE ?', [$compactLike]);
            }
        });
    }

    /**
     * Spacing-insensitive match on product_code / shelf (postman ↔ post-man).
     *
     * @param  EloquentBuilder<mixed>|QueryBuilder  $inner
     */
    protected static function orWhereCompactColumn(
        EloquentBuilder|QueryBuilder $inner,
        string $column,
        string $token,
    ): void {
        $compact = self::compactSearchNeedle($token);
        if ($compact === '' || mb_strlen($compact) < 3) {
            return;
        }
        $inner->orWhereRaw(
            self::compactColumnSql($column).' LIKE ?',
            ['%'.self::escape($compact).'%'],
        );
    }

    /**
     * @param  EloquentBuilder<mixed>|QueryBuilder  $query
     * @return 'exact_code'|'code_like'|'name'|null  Match mode (for relevance ordering).
     */
    public static function applyProductSearch(
        EloquentBuilder|QueryBuilder $query,
        string $term,
        string $codeColumn = 'products.product_code',
        string $nameColumn = 'products.product_name',
        ?string $shelfColumn = 'products.shelf_location',
        string $priceColumn = 'products.unit_price',
    ): ?string {
        $term = trim($term);
        if ($term === '') {
            return null;
        }

        self::abortIfTooLong($term);

        $tokens = self::tokenize($term);
        if ($tokens === []) {
            return null;
        }

        // Money-like terms (6,300 / KES 2500): keep as one token so commas are not split.
        if (self::parseAmountSearchTerm($term) !== null) {
            $tokens = [$term];
        }

        // Pure numeric barcodes: skip expensive name %term% scans.
        $strongBarcode = (bool) preg_match('/^\d{6,}$/', $term);
        if ($strongBarcode) {
            $escaped = self::escape($term);
            $query->where(function ($inner) use ($term, $escaped, $codeColumn) {
                $inner->where($codeColumn, '=', $term)
                    ->orWhere($codeColumn, 'like', $escaped.'%');
            });

            return 'code_like';
        }

        // Multi-token: every token must match code, name, shelf, or exact unit price (any order).
        if (count($tokens) > 1) {
            foreach ($tokens as $token) {
                $escaped = self::escape($token);
                $contains = '%'.$escaped.'%';
                $amount = self::parseAmountSearchTerm($token);
                $query->where(function ($inner) use ($contains, $codeColumn, $nameColumn, $shelfColumn, $priceColumn, $amount, $token) {
                    $inner->where($codeColumn, 'like', $contains);
                    self::orWhereCompactColumn($inner, $codeColumn, $token);
                    self::orWhereProductName($inner, $nameColumn, $token, $contains);
                    if ($shelfColumn) {
                        $inner->orWhere($shelfColumn, 'like', $contains);
                        self::orWhereCompactColumn($inner, $shelfColumn, $token);
                    }
                    self::orWhereProductUnitPrice($inner, $priceColumn, $amount);
                });
            }

            return 'name';
        }

        $escaped = self::escape($term);
        $prefix = $escaped.'%';
        $contains = '%'.$escaped.'%';
        $amount = self::parseAmountSearchTerm($term);

        // Code-like terms: prefer exact/prefix on product_code (index-friendly).
        $looksLikeCode = (bool) preg_match('/^[A-Za-z0-9][A-Za-z0-9\\-_\\/.]*$/', $term)
            && strlen($term) <= 64;

        $query->where(function ($inner) use ($term, $prefix, $contains, $codeColumn, $nameColumn, $shelfColumn, $priceColumn, $looksLikeCode, $amount) {
            if ($looksLikeCode) {
                $inner->where($codeColumn, '=', $term)
                    ->orWhere($codeColumn, 'like', $prefix)
                    // Mid-string name/code (e.g. "unia" → "Gunia", partial SKUs).
                    ->orWhere($codeColumn, 'like', $contains);
                self::orWhereCompactColumn($inner, $codeColumn, $term);
                self::orWhereProductName($inner, $nameColumn, $term, $contains);
                if ($shelfColumn) {
                    $inner->orWhere($shelfColumn, 'like', $contains);
                    self::orWhereCompactColumn($inner, $shelfColumn, $term);
                }
                self::orWhereProductUnitPrice($inner, $priceColumn, $amount);

                return;
            }

            $inner->where($codeColumn, 'like', $contains);
            self::orWhereCompactColumn($inner, $codeColumn, $term);
            self::orWhereProductName($inner, $nameColumn, $term, $contains);
            if ($shelfColumn) {
                $inner->orWhere($shelfColumn, 'like', $contains);
                self::orWhereCompactColumn($inner, $shelfColumn, $term);
            }
            self::orWhereProductUnitPrice($inner, $priceColumn, $amount);
        });

        return $looksLikeCode ? 'code_like' : 'name';
    }

    /**
     * Order product matches by code/name relevance before applying caller-specific tie-breakers.
     *
     * @param  EloquentBuilder<mixed>|QueryBuilder  $query
     */
    public static function orderProductSearch(
        EloquentBuilder|QueryBuilder $query,
        string $term,
        string $codeColumn = 'products.product_code',
        string $nameColumn = 'products.product_name',
    ): void {
        $term = trim($term);
        if ($term === '') {
            return;
        }

        $escaped = self::escape($term);
        if (preg_match('/^\d{4}$/', $term)) {
            $query->orderByRaw(
                "CASE
                    WHEN {$codeColumn} = ? THEN 0
                    WHEN {$codeColumn} LIKE ? THEN 1
                    WHEN {$codeColumn} LIKE ? THEN 2
                    WHEN {$nameColumn} LIKE ? THEN 3
                    ELSE 4
                END",
                [$term, $escaped.'%', '%'.$escaped, '%'.$escaped.'%'],
            );

            return;
        }

        $query->orderByRaw(
            "CASE
                WHEN {$codeColumn} = ? THEN 0
                WHEN {$codeColumn} LIKE ? THEN 1
                WHEN {$nameColumn} LIKE ? THEN 2
                WHEN {$codeColumn} LIKE ? THEN 3
                WHEN {$nameColumn} LIKE ? THEN 4
                ELSE 5
            END",
            [$term, $escaped.'%', $escaped.'%', '%'.$escaped.'%', '%'.$escaped.'%'],
        );
    }

    /**
     * Exact unit-price match for money-like search tokens (e.g. 6300, 6,300.00, KES 2500).
     *
     * @param  EloquentBuilder<mixed>|QueryBuilder  $inner
     */
    protected static function orWhereProductUnitPrice(
        EloquentBuilder|QueryBuilder $inner,
        string $priceColumn,
        ?float $amount,
    ): void {
        if ($amount === null) {
            return;
        }

        $inner->orWhereRaw('ROUND('.$priceColumn.', 2) = ?', [$amount]);
    }

    /**
     * When an exact product_code hit exists in the already-scoped query, restrict to that code only.
     *
     * @param  EloquentBuilder<mixed>  $query
     */
    public static function restrictToExactProductCodeIfPresent(
        EloquentBuilder $query,
        string $term,
        string $codeColumn = 'products.product_code',
    ): bool {
        $term = trim($term);
        if ($term === '') {
            return false;
        }

        // Four numeric digits are commonly used to search the end of a scanned barcode.
        // Let normal substring search include suffix matches even if a short SKU exists.
        if (preg_match('/^\d{4}$/', $term)) {
            return false;
        }

        $exists = (clone $query)->where($codeColumn, $term)->limit(1)->exists();
        if (! $exists) {
            return false;
        }

        $query->where($codeColumn, $term);

        return true;
    }

    /**
     * Parse a money-like search term (1500, 1,500.00, KES 2500, 5480 KES, 5 480).
     */
    public static function parseAmountSearchTerm(string $term): ?float
    {
        $trimmed = trim($term);
        if ($trimmed === '') {
            return null;
        }

        $stripped = preg_replace('/[\x{00A0}\x{202F}\x{2009}]/u', ' ', $trimmed) ?? $trimmed;
        $stripped = preg_replace('/^(?:kes|kshs?\.?|sh\.?|usd|\$)\s*/iu', '', $stripped) ?? $stripped;
        $stripped = preg_replace('/\s*(?:kes|kshs?\.?|sh\.?|usd|\$)$/iu', '', $stripped) ?? $stripped;
        $stripped = trim($stripped);
        if ($stripped === '') {
            return null;
        }

        // Whole shillings, optional thousands separators (comma or space), optional cents.
        if (! preg_match('/^[\d, ]+(?:\.\d{0,2})?$/', $stripped)) {
            return null;
        }

        $normalized = preg_replace('/[^\d.]/', '', $stripped);
        if ($normalized === null || $normalized === '' || $normalized === '.' || ! is_numeric($normalized)) {
            return null;
        }

        return round((float) $normalized, 2);
    }

    /**
     * Exact + display-format match for money columns (order total, amount paid, tender).
     * Binds a decimal string so PHP floats do not miss ROUND(order_total, 2) = 5480.00.
     *
     * @param  EloquentBuilder<mixed>|QueryBuilder  $inner
     * @param  list<string>  $columns  Trusted SQL column expressions
     */
    public static function orWhereMoneyColumns(
        EloquentBuilder|QueryBuilder $inner,
        array $columns,
        string $term,
    ): void {
        $amount = self::parseAmountSearchTerm($term);
        if ($amount === null || $columns === []) {
            return;
        }

        $exact = number_format($amount, 2, '.', '');
        $plain = rtrim(rtrim($exact, '0'), '.');
        $needles = array_values(array_unique(array_filter([$exact, $plain], fn ($v) => $v !== '')));

        foreach ($columns as $column) {
            $inner->orWhereRaw('ABS(ROUND('.$column.', 2) - ?) < 0.009', [$exact]);
            foreach ($needles as $needle) {
                $inner->orWhereRaw(
                    "REPLACE(REPLACE(CAST(ROUND({$column}, 2) AS CHAR), ',', ''), ' ', '') LIKE ?",
                    ['%'.self::escape($needle).'%'],
                );
            }
        }
    }

    /**
     * Global sales / mobile-orders list search: order #, customer, phone, amount, and line products.
     *
     * @param  EloquentBuilder<mixed>|QueryBuilder  $query
     */
    public static function applySalesOrderSearch(
        EloquentBuilder|QueryBuilder $query,
        string $term,
        bool $includeCustomerRelation = false,
    ): void {
        $term = trim($term);
        if ($term === '') {
            return;
        }

        self::abortIfTooLong($term);
        $compactImei = preg_replace('/[\s-]+/', '', $term) ?? '';
        $imeiSearch = preg_match('/^\d{15}$/', $compactImei) ? $compactImei : null;
        $isEloquent = $query instanceof EloquentBuilder;

        if (preg_match('/^#?S0*(\d+)$/i', $term, $matches) || ctype_digit($term)) {
            // S1554 and 1554 must resolve identically (org order_num). Also accept the
            // same integer as Cash Sales / pos_order_num so either form finds the ticket.
            $orderNum = ctype_digit($term) ? (int) $term : (int) $matches[1];
            if ($orderNum > 0) {
                $query->where(function ($sub) use ($orderNum, $imeiSearch, $isEloquent) {
                    $sub->where('sales.order_num', $orderNum)
                        ->orWhere('sales.pos_order_num', $orderNum);

                    if ($imeiSearch !== null && $isEloquent) {
                        self::orWhereSalesImei($sub, $imeiSearch);
                    }
                });

                return;
            }
        }

        // Offline POS sync recovery: find the prior upload by client uuid / pos_sync_id
        // so an edit-before-sync supersedes instead of posting a second live sale.
        $isClientSaleUuid = (bool) preg_match(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i',
            $term,
        );
        $isPrevEditUuid = str_starts_with(strtolower($term), 'prev-edit-');
        if ($isClientSaleUuid || $isPrevEditUuid) {
            $query->where(function ($sub) use ($term) {
                $sub->where('sales.fulfillment_meta->client_sale_uuid', $term)
                    ->orWhere('sales.fulfillment_meta->offline_client_sale_uuid', $term)
                    ->orWhere('sales.fulfillment_meta->pos_sync_id', $term)
                    ->orWhere('sales.fulfillment_meta->pos_sync_id', 'like', $term.':%');
            });

            return;
        }

        $escaped = self::escape($term);
        $like = '%'.$escaped.'%';
        $prefix = $escaped.'%';
        $isDigits = ctype_digit($term);
        $amount = self::parseAmountSearchTerm($term);

        $query->where(function ($sub) use (
            $term,
            $like,
            $prefix,
            $isDigits,
            $amount,
            $imeiSearch,
            $includeCustomerRelation,
            $isEloquent,
        ) {
            if ($isDigits) {
                $orderNum = (int) $term;
                $sub->where('sales.order_num', $orderNum)
                    ->orWhere('sales.pos_order_num', $orderNum)
                    ->orWhere('sales.customer_num', $orderNum)
                    ->orWhere('sales.order_num', 'like', $prefix);
            } else {
                $sub->where('sales.customer_name_override', 'like', $like)
                    ->orWhereRaw('CAST(sales.order_num AS CHAR) LIKE ?', [$like])
                    ->orWhereRaw('CAST(sales.pos_order_num AS CHAR) LIKE ?', [$like])
                    ->orWhereRaw('CAST(sales.customer_num AS CHAR) LIKE ?', [$like]);
            }

            if ($amount !== null) {
                self::orWhereMoneyColumns($sub, [
                    'sales.order_total',
                    'COALESCE(sales.amount_paid, 0)',
                ], $term);
            }

            if ($includeCustomerRelation && $isEloquent) {
                $sub->orWhereHas('customer', function ($customer) use ($like, $isDigits, $term) {
                    if ($isDigits) {
                        $customer->where('customer_num', (int) $term)
                            ->orWhere('phone_number', 'like', $like)
                            ->orWhere('additional_phone', 'like', $like);

                        return;
                    }

                    $customer->where('customer_name', 'like', $like)
                        ->orWhere('phone_number', 'like', $like)
                        ->orWhere('additional_phone', 'like', $like)
                        ->orWhere('kra_pin', 'like', $like)
                        ->orWhere('town', 'like', $like);
                });
            }

            // Line products: name / code — find which customers bought an item.
            if ($isEloquent) {
                $sub->orWhereHas('items', function ($items) use ($like) {
                    $items->where('product_code', 'like', $like)
                        ->orWhere('item_code', 'like', $like)
                        ->orWhereHas('product', function ($product) use ($like) {
                            $product->where('product_name', 'like', $like)
                                ->orWhere('product_code', 'like', $like);
                        });
                });

                if ($imeiSearch !== null) {
                    self::orWhereSalesImei($sub, $imeiSearch);
                }
            }
        });
    }

    private static function orWhereSalesImei(EloquentBuilder $query, string $imei): void
    {
        $query->orWhereHas('items.serialUnit', function ($unit) use ($imei) {
            $unit->where('serialized_inventory_units.status', 'sold')
                ->whereColumn('serialized_inventory_units.organization_id', 'sales.organization_id')
                ->whereColumn('serialized_inventory_units.branch_id', 'sales.branch_id')
                ->whereColumn('serialized_inventory_units.sale_id', 'sale_items.sale_id')
                ->whereColumn('serialized_inventory_units.sale_item_id', 'sale_items.id')
                ->whereHas(
                    'identifiers',
                    fn ($identifier) => $identifier->where('normalized_imei', $imei),
                );
        });
    }

    /**
     * @param  EloquentBuilder<mixed>|QueryBuilder  $query
     */
    public static function applyCustomerSearch(EloquentBuilder|QueryBuilder $query, string $term): void
    {
        $term = trim($term);
        if ($term === '') {
            return;
        }

        self::abortIfTooLong($term);

        $like = '%'.self::escape($term).'%';

        $query->where(function ($inner) use ($term, $like) {
            if (ctype_digit($term)) {
                $inner->where('customer_num', (int) $term)
                    ->orWhere('phone_number', 'like', $like)
                    ->orWhere('additional_phone', 'like', $like);

                return;
            }

            $inner->where('customer_name', 'like', $like)
                ->orWhere('phone_number', 'like', $like)
                ->orWhere('additional_phone', 'like', $like)
                ->orWhere('town', 'like', $like)
                ->orWhere('kra_pin', 'like', $like);

            if (preg_match('/^\d+$/', $term)) {
                $inner->orWhere('customer_num', (int) $term);
            }
        });
    }

    /**
     * @param  EloquentBuilder<mixed>|QueryBuilder  $query
     * @param  list<string>  $columns
     */
    public static function applyOrColumnsSearch(
        EloquentBuilder|QueryBuilder $query,
        string $term,
        array $columns,
    ): void {
        $term = trim($term);
        if ($term === '' || $columns === []) {
            return;
        }

        self::abortIfTooLong($term);

        $like = '%'.self::escape($term).'%';

        $query->where(function ($inner) use ($like, $columns) {
            foreach ($columns as $i => $col) {
                $method = $i === 0 ? 'where' : 'orWhere';
                $inner->{$method}($col, 'like', $like);
            }
        });
    }
}
