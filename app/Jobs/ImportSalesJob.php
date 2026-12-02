<?php

namespace App\Jobs;

use App\Jobs\Concerns\ProcessesImportRowOutcomes;
use App\Jobs\Concerns\ResolvesImportRowsFromTask;
use App\Jobs\Concerns\RunsBackgroundTaskOnce;
use App\Models\BackgroundTask;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\CustomerInvoicePayment;
use App\Models\Organization;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\User;
use App\Services\Accounting\CustomerInvoiceService;
use App\Services\Auth\UserAccessService;
use App\Services\Background\BackgroundTaskService;
use App\Services\Catalog\ProductCatalogScopeService;
use App\Services\Sales\OrderNumberAllocator;
use Carbon\Carbon;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class ImportSalesJob implements ShouldQueue
{
    use Queueable;
    use ProcessesImportRowOutcomes;
    use ResolvesImportRowsFromTask;
    use RunsBackgroundTaskOnce;

    public int $timeout = 3600;

    public function __construct(
        public string $taskId,
    ) {}

    public function handle(
        BackgroundTaskService $tasks,
        UserAccessService $access,
        ProductCatalogScopeService $catalogScope,
        OrderNumberAllocator $orderNumbers,
        CustomerInvoiceService $invoices,
    ): void {
        $task = BackgroundTask::query()->find($this->taskId);
        if ($this->shouldSkipBackgroundTask($task) || ! $tasks->markRunning($task)) {
            return;
        }

        try {
            $user = User::query()->find($task->user_id);
            if ($user === null) {
                throw new \RuntimeException('User not found for sales import task.');
            }

            $rows = $this->importRowsFromTask($task);
            if ($rows === []) {
                throw new \RuntimeException('No sales rows supplied for import.');
            }

            $organizationId = $this->importOrganizationId($task, $user);
            if ($organizationId <= 0) {
                throw new \RuntimeException('Sales import requires an organization context.');
            }
            Organization::query()->findOrFail($organizationId);

            $legacyPaymentMethod = PaymentMethod::query()->firstOrCreate(
                [
                    'organization_id' => $organizationId,
                    'method_code' => 'LEGACY',
                ],
                [
                    'method_name' => 'Legacy import',
                    'requires_reference' => false,
                    'is_active' => false,
                ],
            );
            if ($legacyPaymentMethod->method_name !== 'Legacy import' || $legacyPaymentMethod->is_active) {
                throw new \RuntimeException(
                    'The Legacy import payment method must exist and remain inactive for this organization.',
                );
            }
            $legacyPaymentMethodId = (int) $legacyPaymentMethod->id;
            $hasInvoicePaymentBranchColumn = Schema::hasColumn('customer_invoice_payments', 'branch_id');
            $hasDisplayUnitPriceColumn = Schema::hasColumn('sale_items', 'display_unit_price');

            $created = 0;
            $skipped = 0;
            $failures = [];
            $seenInvoiceNumbers = [];
            $total = count($rows);

            foreach ($rows as $index => $row) {
                if (($index + 1) % 5 === 0) {
                    $tasks->assertNotCancelled($task);
                }

                if (! is_array($row)) {
                    $failures[] = [
                        'row' => $index + 1,
                        'code' => null,
                        'message' => 'Import row must be an object.',
                    ];
                    $this->reportImportLoopProgress($tasks, $task, $index, $total);

                    continue;
                }

                $dataForFailure = null;
                try {
                    $data = $this->normalizeRow($row);
                    $dataForFailure = $data;
                    $invoiceKey = mb_strtolower($data['invoice_number']);
                    if (isset($seenInvoiceNumbers[$invoiceKey])) {
                        $skipped++;
                        $this->reportImportLoopProgress($tasks, $task, $index, $total);

                        continue;
                    }

                    if (CustomerInvoice::query()
                        ->where('organization_id', $organizationId)
                        ->where('invoice_number', $data['invoice_number'])
                        ->exists()) {
                        $seenInvoiceNumbers[$invoiceKey] = true;
                        $skipped++;
                        $this->reportImportLoopProgress($tasks, $task, $index, $total);

                        continue;
                    }

                    $customer = Customer::query()
                        ->where('organization_id', $organizationId)
                        ->where('customer_num', $data['customer_num'])
                        ->first();
                    if ($customer === null) {
                        throw new \InvalidArgumentException(
                            "Customer number {$data['customer_num']} does not exist in this organization.",
                        );
                    }

                    $data['branch_id'] = $this->resolveImportBranchId(
                        $row,
                        $customer,
                        $user,
                        $organizationId,
                        $access,
                    );
                    $data['items'] = $this->resolveImportItems(
                        $data['items'],
                        $organizationId,
                        $data['branch_id'],
                        $catalogScope,
                    );

                    $wasCreated = $this->createImportedSale(
                        $data,
                        $customer,
                        $user,
                        $organizationId,
                        $legacyPaymentMethodId,
                        $hasInvoicePaymentBranchColumn,
                        $hasDisplayUnitPriceColumn,
                        $orderNumbers,
                        $invoices,
                    );

                    $seenInvoiceNumbers[$invoiceKey] = true;
                    if ($wasCreated) {
                        $created++;
                    } else {
                        $skipped++;
                    }
                } catch (\Throwable $e) {
                    if (
                        $e instanceof \Illuminate\Database\UniqueConstraintViolationException
                        && is_array($dataForFailure)
                        && isset($dataForFailure['invoice_number'])
                        && CustomerInvoice::query()
                            ->where('organization_id', $organizationId)
                            ->where('invoice_number', $dataForFailure['invoice_number'])
                            ->exists()
                    ) {
                        $skipped++;
                    } else {
                        $failures[] = [
                            'row' => $index + 1,
                            'code' => $row['invoice_number'] ?? null,
                            'message' => $this->formatImportFailureMessage($e),
                        ];
                    }
                }

                $this->reportImportLoopProgress($tasks, $task, $index, $total);
            }

            $this->completeImportTask($tasks, $task, $this->buildImportResult($created, $skipped, $failures));
        } catch (\Throwable $e) {
            $this->failImportTask($tasks, $task, $e, 'ImportSalesJob');
        }
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{
     *   invoice_number: string,
     *   invoice_date: string,
     *   due_date: ?string,
     *   invoice_total: float,
     *   amount_paid: float,
     *   balance_due: float,
     *   total_vat: float,
     *   customer_num: int,
     *   branch_id?: int,
     *   items: list<array{
     *     product_code: string,
     *     quantity: float,
     *     selling_price: float,
     *     amount: float,
     *     discount_given: float,
     *     product_vat: float,
     *     uom: ?string,
     *     on_wholesale_retail: bool
     *   }>,
     *   notes: ?string
     * }
     */
    protected function normalizeRow(array $row): array
    {
        if (! is_string($row['invoice_number'] ?? null)) {
            throw new \InvalidArgumentException('Invoice number is required and must be text.');
        }
        $invoiceNumber = trim($row['invoice_number']);
        if ($invoiceNumber === '' || strlen($invoiceNumber) > 50) {
            throw new \InvalidArgumentException('Invoice number is required and must be 50 characters or fewer.');
        }

        $customerNum = $this->positiveInteger($row['customer_num'] ?? null, 'customer_num');
        $invoiceDate = $this->parseDate($row['invoice_date'] ?? null, 'invoice_date');
        $dueDate = $this->hasValue($row['due_date'] ?? null)
            ? $this->parseDate($row['due_date'], 'due_date')
            : null;
        $invoiceTotal = $this->money($row['invoice_total'] ?? null, 'invoice_total');
        if ($invoiceTotal <= 0 || $invoiceTotal > 99_999_999.99) {
            throw new \InvalidArgumentException('Invoice total must be greater than zero and at most 99,999,999.99.');
        }

        $hasPaid = $this->hasValue($row['amount_paid'] ?? null);
        $hasBalance = $this->hasValue($row['balance_due'] ?? null);
        if (! $hasPaid && ! $hasBalance) {
            throw new \InvalidArgumentException('Provide amount_paid or balance_due for each invoice.');
        }

        $amountPaid = $hasPaid
            ? $this->money($row['amount_paid'], 'amount_paid')
            : round($invoiceTotal - $this->money($row['balance_due'], 'balance_due'), 2);
        $balanceDue = $hasBalance
            ? $this->money($row['balance_due'], 'balance_due')
            : round($invoiceTotal - $amountPaid, 2);

        if ($amountPaid < 0 || $balanceDue < 0
            || $amountPaid > $invoiceTotal
            || $balanceDue > $invoiceTotal
            || abs(($amountPaid + $balanceDue) - $invoiceTotal) > 0.001) {
            throw new \InvalidArgumentException('Amount paid and balance due must reconcile to the invoice total.');
        }

        $items = $this->normalizeItems($row['items'] ?? null, array_key_exists('items', $row));
        $lineTotal = round(array_sum(array_column($items, 'amount')), 2);
        $lineVat = round(array_sum(array_column($items, 'product_vat')), 2);
        if ($items !== [] && abs($lineTotal - $invoiceTotal) > 0.001) {
            throw new \InvalidArgumentException('Sale item amounts must reconcile exactly to invoice_total.');
        }

        $hasTotalVat = $this->hasValue($row['total_vat'] ?? null);
        $totalVat = $hasTotalVat
            ? $this->money($row['total_vat'], 'total_vat')
            : ($items !== [] ? $lineVat : 0.0);
        if ($items !== [] && $hasTotalVat && abs($lineVat - $totalVat) > 0.001) {
            throw new \InvalidArgumentException('Sale item VAT amounts must reconcile exactly to total_vat.');
        }
        if ($totalVat < 0 || $totalVat > $invoiceTotal) {
            throw new \InvalidArgumentException('Total VAT must be between zero and the invoice total.');
        }

        if ($this->hasValue($row['notes'] ?? null) && ! is_string($row['notes'])) {
            throw new \InvalidArgumentException('Notes must be text.');
        }

        return [
            'invoice_number' => $invoiceNumber,
            'invoice_date' => $invoiceDate,
            'due_date' => $dueDate,
            'invoice_total' => $invoiceTotal,
            'amount_paid' => round($amountPaid, 2),
            'balance_due' => round($balanceDue, 2),
            'total_vat' => $totalVat,
            'customer_num' => $customerNum,
            'items' => $items,
            'notes' => $this->hasValue($row['notes'] ?? null)
                ? trim((string) $row['notes'])
                : null,
        ];
    }

    /**
     * @return list<array{
     *   product_code: string,
     *   quantity: float,
     *   selling_price: float,
     *   amount: float,
     *   discount_given: float,
     *   product_vat: float,
     *   uom: ?string,
     *   on_wholesale_retail: bool
     * }>
     */
    protected function normalizeItems(mixed $rawItems, bool $wasProvided): array
    {
        if (! $wasProvided) {
            return [];
        }
        if (! is_array($rawItems) || ! array_is_list($rawItems) || $rawItems === []) {
            throw new \InvalidArgumentException('items must be a non-empty list of sale item objects.');
        }

        $items = [];
        foreach ($rawItems as $index => $item) {
            if (! is_array($item)) {
                throw new \InvalidArgumentException('Sale item '.($index + 1).' must be an object.');
            }

            if (! is_string($item['product_code'] ?? null)) {
                throw new \InvalidArgumentException('Each sale item requires a text product_code.');
            }
            $productCode = trim($item['product_code']);
            if ($productCode === '' || strlen($productCode) > 200) {
                throw new \InvalidArgumentException('Each sale item requires a product_code of 200 characters or fewer.');
            }

            $quantity = $this->positiveNumber($item['quantity'] ?? null, 'item quantity');
            $discount = $this->hasValue($item['discount_given'] ?? null)
                ? $this->money($item['discount_given'], 'item discount_given')
                : 0.0;
            $amount = $this->hasValue($item['amount'] ?? null)
                ? $this->money($item['amount'], 'item amount')
                : null;
            $sellingPrice = $this->hasValue($item['selling_price'] ?? null)
                ? $this->money($item['selling_price'], 'item selling_price')
                : null;

            if ($amount === null && $sellingPrice === null) {
                throw new \InvalidArgumentException('Each sale item requires amount or selling_price.');
            }
            if ($amount === null) {
                $amount = round(($quantity * $sellingPrice) - $discount, 2);
            }
            if ($sellingPrice === null) {
                $sellingPrice = round(($amount + $discount) / $quantity, 2);
            }
            if ($amount < 0 || $discount < 0 || $sellingPrice < 0) {
                throw new \InvalidArgumentException('Sale item amounts and discounts cannot be negative.');
            }

            $productVat = $this->hasValue($item['product_vat'] ?? null)
                ? $this->money($item['product_vat'], 'item product_vat')
                : 0.0;
            if ($productVat < 0 || $productVat > $amount) {
                throw new \InvalidArgumentException('Item product_vat must be between zero and item amount.');
            }

            $uom = null;
            if ($this->hasValue($item['uom'] ?? null)) {
                if (! is_string($item['uom']) || strlen($item['uom']) > 45) {
                    throw new \InvalidArgumentException('Item uom must be text of 45 characters or fewer.');
                }
                $uom = trim($item['uom']);
            }

            $items[] = [
                'product_code' => $productCode,
                'quantity' => $quantity,
                'selling_price' => $sellingPrice,
                'amount' => $amount,
                'discount_given' => $discount,
                'product_vat' => $productVat,
                'uom' => $uom,
                'on_wholesale_retail' => $this->booleanValue($item['on_wholesale_retail'] ?? false, 'item on_wholesale_retail'),
            ];
        }

        return $items;
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    protected function resolveImportItems(
        array $items,
        int $organizationId,
        int $branchId,
        ProductCatalogScopeService $catalogScope,
    ): array {
        if ($items === []) {
            return [];
        }

        $products = $catalogScope->findAccessibleProductsByCodes(
            array_column($items, 'product_code'),
            $organizationId,
            $branchId,
        );

        foreach ($items as &$item) {
            /** @var Product $product */
            $product = $products->get(mb_strtolower($item['product_code']));
            $item['product_code'] = (string) $product->product_code;
            $item['product_name'] = (string) $product->product_name;
            $item['uom'] ??= $product->unit?->measure_name
                ?: (string) $product->unit_id;
        }
        unset($item);

        return $items;
    }

    protected function positiveNumber(mixed $value, string $field): float
    {
        if (! is_numeric($value) || ! is_finite((float) $value) || (float) $value <= 0) {
            throw new \InvalidArgumentException("{$field} must be a positive number.");
        }

        return (float) $value;
    }

    protected function booleanValue(mixed $value, string $field): bool
    {
        $parsed = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($parsed === null) {
            throw new \InvalidArgumentException("{$field} must be a boolean.");
        }

        return $parsed;
    }

    protected function resolveImportBranchId(
        array $row,
        Customer $customer,
        User $user,
        int $organizationId,
        UserAccessService $access,
    ): int {
        $requested = $this->hasValue($row['branch_id'] ?? null)
            ? $this->positiveInteger($row['branch_id'], 'branch_id')
            : null;
        $limitedBranchId = $access->branchId($user);

        if ($limitedBranchId !== null) {
            if ($requested !== null && $requested !== $limitedBranchId) {
                throw new \InvalidArgumentException('Branch-limited users can only import sales for their own branch.');
            }
            if ($customer->branch_id !== null && (int) $customer->branch_id !== $limitedBranchId) {
                throw new \InvalidArgumentException('Customer is outside the importing user\'s branch.');
            }
            $requested = $limitedBranchId;
        }

        $branchId = $requested
            ?? ($customer->branch_id ? (int) $customer->branch_id : null)
            ?? ($user->branch_id ? (int) $user->branch_id : null)
            ?? (int) (Branch::query()
                ->where('organization_id', $organizationId)
                ->orderByRaw("CASE WHEN branch_code = 'HQ' THEN 0 ELSE 1 END")
                ->orderBy('id')
                ->value('id') ?? 0);

        if ($branchId <= 0 || ! Branch::query()
            ->where('organization_id', $organizationId)
            ->where('id', $branchId)
            ->exists()) {
            throw new \InvalidArgumentException('Branch must exist in the importing organization.');
        }

        return $branchId;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function createImportedSale(
        array $data,
        Customer $customer,
        User $user,
        int $organizationId,
        int $legacyPaymentMethodId,
        bool $hasInvoicePaymentBranchColumn,
        bool $hasDisplayUnitPriceColumn,
        OrderNumberAllocator $orderNumbers,
        CustomerInvoiceService $invoices,
    ): bool {
        return $orderNumbers->withOrganizationLock($organizationId, function () use (
            $data,
            $customer,
            $user,
            $organizationId,
            $legacyPaymentMethodId,
            $hasInvoicePaymentBranchColumn,
            $hasDisplayUnitPriceColumn,
            $invoices,
        ): bool {
            if (CustomerInvoice::query()
                ->where('organization_id', $organizationId)
                ->where('invoice_number', $data['invoice_number'])
                ->exists()) {
                return false;
            }

            $lastLegacyOrderNum = (int) (DB::table('sales')
                ->where('organization_id', $organizationId)
                ->where('order_num', '>=', OrderNumberAllocator::LEGACY_IMPORTED_ORDER_NUM_MIN)
                ->where('order_num', '<', OrderNumberAllocator::SUPERSEDED_ORDER_NUM_BASE)
                ->max('order_num') ?? (OrderNumberAllocator::LEGACY_IMPORTED_ORDER_NUM_MIN - 1));
            $orderNum = max(
                OrderNumberAllocator::LEGACY_IMPORTED_ORDER_NUM_MIN,
                $lastLegacyOrderNum + 1,
            );
            if ($orderNum >= OrderNumberAllocator::SUPERSEDED_ORDER_NUM_BASE) {
                throw new \RuntimeException('No legacy order numbers remain for this organization.');
            }

            $sale = new Sale([
                'order_num' => $orderNum,
                'branch_id' => $data['branch_id'],
                'organization_id' => $organizationId,
                'channel' => 'backend',
                'cashier_id' => (int) $user->id,
                'customer_num' => (int) $customer->customer_num,
                'status' => 'completed',
                'total_vat' => $data['total_vat'],
                'order_total' => $data['invoice_total'],
                'order_discount' => 0,
                'amount_paid' => 0,
                'payment_method_code' => $data['amount_paid'] > 0 ? 'LEGACY' : 'CREDIT',
                'is_credit_sale' => $data['balance_due'] > 0.01,
                'stock_balanced' => 1,
                'comments' => $data['items'] === []
                    ? 'Imported historical invoice; line-item details were not supplied.'
                    : 'Imported historical invoice; inventory was not adjusted.',
                'fulfillment_meta' => [
                    'legacy_import' => true,
                    'source_invoice_number' => $data['invoice_number'],
                ],
            ]);
            $sale->created_at = $data['invoice_date'];
            $sale->completed_at = $data['invoice_date'];
            $sale->save();

            foreach ($data['items'] as $index => $item) {
                $saleItemData = [
                    'sale_id' => $sale->id,
                    'product_code' => $item['product_code'],
                    'product_name' => $item['product_name'],
                    'line_no' => $index + 1,
                    'item_code' => (string) ($index + 1),
                    'quantity' => $item['quantity'],
                    'uom' => $item['uom'],
                    'selling_price' => $item['selling_price'],
                    'discount_given' => $item['discount_given'],
                    'product_vat' => $item['product_vat'],
                    'amount' => $item['amount'],
                    'on_wholesale_retail' => $item['on_wholesale_retail'] ? 1 : 0,
                ];
                if ($hasDisplayUnitPriceColumn) {
                    $saleItemData['display_unit_price'] = $item['selling_price'];
                }
                SaleItem::query()->create($saleItemData);
            }

            $invoice = CustomerInvoice::query()
                ->where('sale_id', $sale->id)
                ->where('organization_id', $organizationId)
                ->firstOrFail();
            $invoiceNotes = 'Imported historical invoice; source payment dates and methods were not supplied.';
            if ($data['notes'] !== null) {
                $invoiceNotes .= "\n".$data['notes'];
            }
            $invoice->update([
                'invoice_number' => $data['invoice_number'],
                'invoice_date' => $data['invoice_date'],
                'due_date' => $data['due_date'],
                'notes' => $invoiceNotes,
            ]);

            if ($data['amount_paid'] > 0) {
                $paymentData = [
                    'customer_invoice_id' => $invoice->id,
                    'customer_num' => (int) $customer->customer_num,
                    'payment_method_id' => $legacyPaymentMethodId,
                    'amount_paid' => $data['amount_paid'],
                    'amount_due_snapshot' => $data['invoice_total'],
                    'date_paid' => $data['invoice_date'],
                    'received_by' => (int) $user->id,
                    'organization_id' => $organizationId,
                    'notes' => 'Historical amount paid imported; original receipt details are unavailable.',
                ];
                if ($hasInvoicePaymentBranchColumn) {
                    $paymentData['branch_id'] = $data['branch_id'];
                }
                CustomerInvoicePayment::query()->create($paymentData);

                $sale->forceFill([
                    'amount_paid' => $data['amount_paid'],
                    'payment_method_code' => 'LEGACY',
                ])->save();
            }

            $invoices->refreshCustomerBalance($organizationId, (int) $customer->customer_num);

            return true;
        });
    }

    protected function positiveInteger(mixed $value, string $field): int
    {
        $parsed = filter_var($value, FILTER_VALIDATE_INT);
        if ($parsed === false || $parsed <= 0) {
            throw new \InvalidArgumentException("{$field} must be a positive whole number.");
        }

        return (int) $parsed;
    }

    protected function money(mixed $value, string $field): float
    {
        if (! is_numeric($value) || ! is_finite((float) $value)) {
            throw new \InvalidArgumentException("{$field} must be a valid amount.");
        }

        return round((float) $value, 2);
    }

    protected function parseDate(mixed $value, string $field): string
    {
        if (! is_string($value)) {
            throw new \InvalidArgumentException("{$field} must use YYYY-MM-DD.");
        }
        $dateValue = trim($value);
        if ($dateValue === '') {
            throw new \InvalidArgumentException("{$field} is required and must use YYYY-MM-DD.");
        }

        try {
            $date = Carbon::createFromFormat('!Y-m-d', $dateValue);
        } catch (\Throwable) {
            $date = false;
        }

        if ($date === false || $date->format('Y-m-d') !== $dateValue) {
            throw new \InvalidArgumentException("{$field} must use YYYY-MM-DD.");
        }

        return $date->toDateString();
    }

    protected function hasValue(mixed $value): bool
    {
        return $value !== null && $value !== '';
    }

    protected function formatImportFailureMessage(\Throwable $e): string
    {
        if ($e instanceof ValidationException) {
            $messages = $e->validator?->errors()?->all() ?? [];

            return $messages !== [] ? implode(' ', $messages) : $e->getMessage();
        }

        return $e->getMessage();
    }
}
