<?php
namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\ScopesViaParentOrganization;
use App\Models\StockTakeLine;
use App\Models\StockTakeSession;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StockTakeLineController extends BaseResourceController
{
    use ScopesViaParentOrganization;

    protected function modelClass(): string
    {
        return StockTakeLine::class;
    }

    protected function parentOrganizationScope(): array
    {
        return ['relation' => 'session', 'column' => 'organization_id'];
    }

    public function store(Request $request)
    {
        if ($request->filled('session_id')) {
            $this->findWritableSession($request, (int) $request->input('session_id'));
        }
        $this->markSubmittedCountAsCounted($request);

        return parent::store($request);
    }

    public function update(Request $request, string $id)
    {
        $line = $this->findScopedModel($request, $id);
        $sessionId = (int) $line->session_id;
        if ($request->exists('session_id') && (int) $request->input('session_id') !== $sessionId) {
            throw ValidationException::withMessages([
                'session_id' => ['A stock-take line cannot be moved to another session.'],
            ]);
        }
        $this->findWritableSession($request, $sessionId);
        $this->markSubmittedCountAsCounted($request);

        return parent::update($request, $id);
    }

    private function findWritableSession(Request $request, int $sessionId): StockTakeSession
    {
        $query = StockTakeSession::query()->whereKey($sessionId);
        if ($user = $request->user()) {
            $organizationId = $this->access()->organizationId($user, $request);
            if (! $organizationId) {
                abort(403, 'You do not have access to this stock take.');
            }
            $query->where('organization_id', $organizationId);
        }

        $session = $query->firstOrFail();
        if ($user) {
            $this->access()->assertBranchInOrganization($user, (int) $session->branch_id, $request);
            $this->access()->assertBranchAccess($user, (int) $session->branch_id);
        }

        if ($session->status === 'completed') {
            throw ValidationException::withMessages([
                'session_id' => ['Counts cannot be changed after a stock take is completed.'],
            ]);
        }

        return $session;
    }

    private function markSubmittedCountAsCounted(Request $request): void
    {
        if ($request->exists('counted_quantity') && $request->input('counted_quantity') !== null) {
            $request->merge(['is_counted' => true]);
        }
    }

    public function index(Request $request)
    {
        $query = $this->baseQuery($request)
            ->leftJoin('stock_take_sessions as sts', 'sts.id', '=', 'stock_take_lines.session_id')
            ->leftJoin('branches as b', 'b.id', '=', 'sts.branch_id')
            ->leftJoin('products as p', function ($join) {
                // One catalog row per code. A branch product and an organization
                // product would otherwise duplicate the line and show a different
                // carton size than the quantity that gets saved.
                $join->whereRaw('p.id = (
                    SELECT p2.id
                    FROM products p2
                    WHERE p2.product_code = stock_take_lines.product_code
                      AND p2.organization_id = b.organization_id
                      AND p2.deleted_at IS NULL
                      AND (p2.branch_id = sts.branch_id OR p2.branch_id IS NULL)
                    ORDER BY CASE WHEN p2.branch_id = sts.branch_id THEN 0 ELSE 1 END, p2.id
                    LIMIT 1
                )');
            })
            ->leftJoin('uoms as u', 'u.id', '=', 'p.unit_id')
            ->leftJoin('current_stock as cs', function ($join) {
                $join->on('cs.product_code', '=', 'stock_take_lines.product_code')
                    ->on('cs.branch_id', '=', 'sts.branch_id');
            })
            ->select([
                'stock_take_lines.*',
                'b.organization_id as stock_take_organization_id',
                'p.product_name',
                'p.style_code',
                'p.size_label',
                'p.unit_id',
                'p.subcategory_id',
                'p.sell_by_amount',
                'p.track_imei',
                'u.full_name as uom_name',
                'u.conversion_factor',
                'u.small_packaging_label',
                'u.middle_packaging_label',
                'u.middle_factor',
                'u.uses_small_packaging',
                'u.uom_type',
            ])
            ->selectRaw(
                'CASE WHEN stock_take_lines.stock_location = \'store\' '
                .'THEN COALESCE(cs.store_quantity, 0) ELSE COALESCE(cs.shop_quantity, 0) END as live_quantity'
            );

        foreach ((array) $request->input('filter', []) as $col => $val) {
            if ($col === 'subcategory_id' || $col === 'category_id') {
                continue;
            }
            if (in_array($col, $this->filterableColumns(), true)) {
                $query->where('stock_take_lines.'.$col, $val);
            }
        }

        $subcategoryId = (int) ($request->input('filter.subcategory_id') ?: $request->input('subcategory_id') ?: 0);
        if ($subcategoryId > 0) {
            $query->where('p.subcategory_id', $subcategoryId);
        }

        $categoryId = (int) ($request->input('filter.category_id') ?: $request->input('category_id') ?: 0);
        if ($categoryId > 0) {
            $query->whereIn('p.subcategory_id', function ($sub) use ($categoryId) {
                $sub->select('id')
                    ->from('sub_categories')
                    ->where('category_id', $categoryId);
            });
        }

        if ($q = $request->input('q')) {
            $query->where(function ($inner) use ($q) {
                $inner->where('stock_take_lines.product_code', 'like', "%{$q}%")
                    ->orWhere('p.product_name', 'like', "%{$q}%");
            });
        }

        $perPage = min(max((int) $request->input('per_page', 25), 1), 200);
        $page = max((int) $request->input('page', 1), 1);
        $locationFilter = strtolower((string) data_get($request->input('filter', []), 'stock_location', ''));

        // Shop + store sessions are edited as one row per product. Paging the
        // raw lines splits a product so the store column is blank and that
        // count is never saved, then complete skips it.
        if (! in_array($locationFilter, ['shop', 'store'], true)) {
            $totalProducts = (int) (clone $query)
                ->reorder()
                ->distinct()
                ->count('stock_take_lines.product_code');
            $codes = (clone $query)
                ->reorder()
                ->select('stock_take_lines.product_code')
                ->groupBy('stock_take_lines.product_code')
                ->orderByRaw('MIN(COALESCE(p.product_name, stock_take_lines.product_code)) asc')
                ->orderBy('stock_take_lines.product_code')
                ->forPage($page, $perPage)
                ->pluck('product_code');

            $linesQuery = clone $query;
            if ($codes->isEmpty()) {
                $linesQuery->whereRaw('1 = 0');
            } else {
                $linesQuery->whereIn('stock_take_lines.product_code', $codes->all());
            }
            $this->applyListOrdering($request, $linesQuery, 'p.product_name', 'asc');
            $linesQuery->orderBy('stock_take_lines.stock_location');

            $paginator = new LengthAwarePaginator(
                $linesQuery->get(),
                $totalProducts,
                $perPage,
                $page,
                ['path' => $request->url(), 'query' => $request->query()],
            );
        } else {
            $this->applyListOrdering($request, $query, 'p.product_name', 'asc');
            $query->orderBy('stock_take_lines.stock_location');
            $paginator = $query->paginate($perPage, ['*'], 'page', $page);
        }

        $lines = collect($paginator->items());
        $countedUnitIds = $lines
            ->flatMap(fn ($line) => (array) ($line->counted_serial_unit_ids ?? []))
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values();
        $organizationIds = $lines
            ->pluck('stock_take_organization_id')
            ->filter()
            ->unique()
            ->values();
        $primaryImeis = $countedUnitIds->isEmpty()
            ? collect()
            : DB::table('serialized_inventory_identifiers')
                ->whereIn('organization_id', $organizationIds)
                ->whereIn('unit_id', $countedUnitIds)
                ->where('slot', 1)
                ->pluck('imei', 'unit_id');

        foreach ($lines as $line) {
            $line->sell_by_amount = (bool) $line->sell_by_amount;
            $line->track_imei = (bool) $line->track_imei;
            if ($line->uses_small_packaging !== null) {
                $line->uses_small_packaging = (bool) $line->uses_small_packaging;
            }
            $line->counted_serial_imeis = collect((array) ($line->counted_serial_unit_ids ?? []))
                ->map(fn ($id) => $primaryImeis->get((int) $id))
                ->filter()
                ->values();
        }

        return response()->json($paginator);
    }
}
