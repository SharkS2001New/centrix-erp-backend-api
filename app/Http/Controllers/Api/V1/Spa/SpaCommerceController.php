<?php

namespace App\Http\Controllers\Api\V1\Spa;

use App\Http\Controllers\Api\V1\Operations\CartOperationsController;
use App\Http\Controllers\Api\V1\Operations\CheckoutController;
use App\Http\Controllers\Controller;
use App\Http\Requests\Sales\CheckoutRequest;
use App\Http\Requests\Sales\StoreCartRequest;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Models\SaleItem;
use App\Models\Spa\SpaAppointment;
use App\Models\Spa\SpaClientCareHistory;
use App\Models\Spa\SpaClientConsent;
use App\Models\Spa\SpaDepositTransaction;
use App\Models\Spa\SpaClientProfile;
use App\Models\Spa\SpaPackage;
use App\Models\Spa\SpaQueueEntry;
use App\Models\Spa\SpaService;
use App\Services\Auth\UserAccessService;
use App\Services\Auth\UserPermissionService;
use App\Services\Customers\CustomerNumberAllocator;
use App\Services\Erp\ErpContext;
use App\Services\Erp\SalePaymentColumnMapper;
use App\Services\Spa\SpaCatalogDefaults;
use App\Services\Spa\SpaDepositService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SpaCommerceController extends Controller
{
    public function __construct(protected UserAccessService $access) {}

    public function clients(Request $request)
    {
        $orgId = (int) $this->access->organizationId($request->user(), $request);
        $clients = Customer::query()
            ->where('organization_id', $orgId)
            ->whereNull('deleted_at')
            ->orderBy('customer_name')
            ->limit(300)
            ->get(['customer_num', 'customer_name', 'phone_number', 'email', 'customer_type']);
        $salesStats = collect();
        if (Schema::hasTable('sales')
            && Schema::hasColumn('sales', 'customer_num')
            && Schema::hasColumn('sales', 'fulfillment_meta')
            && Schema::hasColumn('sales', 'order_total')
            && $clients->isNotEmpty()) {
            $salesQuery = Sale::query()
                ->where('organization_id', $orgId)
                ->whereIn('customer_num', $clients->pluck('customer_num'))
                ->where('fulfillment_meta->spa->source', 'spa');
            if (Schema::hasColumn('sales', 'status')) {
                $salesQuery->whereNotIn('status', ['cancelled', 'void', 'voided']);
            }
            $salesStats = $salesQuery
                ->selectRaw('customer_num, COUNT(*) as visits, COALESCE(SUM(order_total), 0) as spent')
                ->groupBy('customer_num')
                ->get()
                ->keyBy('customer_num');
        }

        return response()->json(['data' => $clients->map(function (Customer $customer) use ($salesStats) {
            $stats = $salesStats->get($customer->customer_num);

            return [
                'id' => (string) $customer->customer_num,
                'name' => (string) $customer->customer_name,
                'phone' => (string) ($customer->phone_number ?? ''),
                'email' => (string) ($customer->email ?? ''),
                'status' => 'Active',
                'visits' => (int) ($stats?->visits ?? 0),
                'spent' => round((float) ($stats?->spent ?? 0), 2),
                'loyalty' => 0,
            ];
        })->values()]);
    }

    public function storeClient(Request $request)
    {
        $orgId = (int) $this->access->organizationId($request->user(), $request);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['required', 'string', 'max:50'],
            'email' => ['nullable', 'email', 'max:255'],
        ]);
        $customer = Customer::query()->create([
            'organization_id' => $orgId,
            'branch_id' => $request->user()?->branch_id,
            'customer_num' => app(CustomerNumberAllocator::class)->nextForOrganization($orgId),
            'customer_name' => trim($data['name']),
            'phone_number' => trim($data['phone']),
            'email' => $data['email'] ?? null,
            'customer_type' => 'regular',
            'created_by' => $request->user()?->id,
        ]);

        return response()->json(['data' => [
            'id' => (string) $customer->customer_num,
            'name' => $customer->customer_name,
            'phone' => (string) $customer->phone_number,
            'email' => (string) ($customer->email ?? ''),
            'status' => 'New',
            'visits' => 0,
            'spent' => 0,
            'loyalty' => 0,
        ]], 201);
    }

    public function care(Request $request, int $customerNum)
    {
        if (! Schema::hasTable('spa_client_profiles')) {
            throw ValidationException::withMessages([
                'care' => 'Client care records are not ready yet. Run the latest database migration.',
            ]);
        }
        $orgId = (int) $this->access->organizationId($request->user(), $request);
        $this->assertSpaClientExists($orgId, $customerNum);
        $profile = SpaClientProfile::query()
            ->where('organization_id', $orgId)
            ->where('customer_num', $customerNum)
            ->first();

        return response()->json(['data' => [
            'formula' => (string) ($profile->formula ?? ''),
            'allergies' => (string) ($profile->allergies ?? ''),
            'notes' => (string) ($profile->notes ?? ''),
            'patch_tested_at' => $profile?->patch_tested_at?->toDateString(),
            'history' => SpaClientCareHistory::query()
                ->where('organization_id', $orgId)
                ->where('customer_num', $customerNum)
                ->orderByDesc('recorded_at')
                ->orderByDesc('id')
                ->get(['formula', 'allergies', 'notes', 'patch_tested_at', 'recorded_at', 'recorded_by'])
                ->map(fn (SpaClientCareHistory $row) => [
                    'formula' => (string) ($row->formula ?? ''),
                    'allergies' => (string) ($row->allergies ?? ''),
                    'notes' => (string) ($row->notes ?? ''),
                    'patch_tested_at' => $row->patch_tested_at?->toDateString(),
                    'recorded_at' => $row->recorded_at?->toIso8601String(),
                    'recorded_by' => $row->recorded_by,
                ])->values(),
        ]]);
    }

    public function consents(Request $request, int $customerNum)
    {
        if (! Schema::hasTable('spa_client_consents')) {
            throw ValidationException::withMessages([
                'consent' => 'Client consent records are not ready yet. Run the latest database migration.',
            ]);
        }
        $orgId = (int) $this->access->organizationId($request->user(), $request);
        $this->assertSpaClientExists($orgId, $customerNum);

        return response()->json(['data' => SpaClientConsent::query()
            ->where('organization_id', $orgId)
            ->where('customer_num', $customerNum)
            ->orderByDesc('recorded_at')
            ->orderByDesc('id')
            ->get(['consent_type', 'consented', 'disclosure', 'capture_method', 'recorded_at', 'recorded_by'])
            ->map(fn (SpaClientConsent $row) => [
                'type' => $row->consent_type,
                'consented' => (bool) $row->consented,
                'disclosure' => $row->disclosure,
                'capture_method' => $row->capture_method,
                'recorded_at' => $row->recorded_at?->toIso8601String(),
                'recorded_by' => $row->recorded_by,
            ])->values()]);
    }

    public function saveCare(Request $request, int $customerNum)
    {
        if (! Schema::hasTable('spa_client_profiles')) {
            throw ValidationException::withMessages([
                'care' => 'Client formulas are not ready yet. Run the latest database migration.',
            ]);
        }
        $orgId = (int) $this->access->organizationId($request->user(), $request);
        $this->assertSpaClientExists($orgId, $customerNum);
        $data = $request->validate([
            'formula' => ['nullable', 'string', 'max:4000'],
            'allergies' => ['nullable', 'string', 'max:2000'],
            'notes' => ['nullable', 'string', 'max:4000'],
            'patch_tested' => ['nullable', 'boolean'],
        ]);
        $profile = DB::transaction(function () use ($data, $orgId, $customerNum, $request) {
            $profile = SpaClientProfile::query()->firstOrNew([
                'organization_id' => $orgId,
                'customer_num' => $customerNum,
            ]);
            $patchTested = filter_var($data['patch_tested'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $snapshot = [
                'formula' => filled($data['formula'] ?? null) ? trim($data['formula']) : null,
                'allergies' => filled($data['allergies'] ?? null) ? trim($data['allergies']) : null,
                'notes' => filled($data['notes'] ?? null) ? trim($data['notes']) : null,
                'patch_tested_at' => $patchTested
                    ? ($profile->patch_tested_at ?? now())
                    : null,
            ];
            $changed = ! $profile->exists
                || $profile->formula !== $snapshot['formula']
                || $profile->allergies !== $snapshot['allergies']
                || $profile->notes !== $snapshot['notes']
                || ($profile->patch_tested_at?->toDateString()) !== ($snapshot['patch_tested_at']?->toDateString());
            $profile->fill($snapshot);
            $profile->save();
            if ($changed) {
                SpaClientCareHistory::query()->create([
                    'organization_id' => $orgId,
                    'customer_num' => $customerNum,
                    ...$snapshot,
                    'recorded_by' => $request->user()?->id,
                    'recorded_at' => now(),
                ]);
            }

            return $profile;
        });

        return response()->json(['data' => [
            'formula' => (string) ($profile->formula ?? ''),
            'allergies' => (string) ($profile->allergies ?? ''),
            'notes' => (string) ($profile->notes ?? ''),
            'patch_tested_at' => $profile->patch_tested_at?->toDateString(),
        ]]);
    }

    public function storeConsent(Request $request, int $customerNum)
    {
        if (! Schema::hasTable('spa_client_consents')) {
            throw ValidationException::withMessages([
                'consent' => 'Client consent records are not ready yet. Run the latest database migration.',
            ]);
        }
        $orgId = (int) $this->access->organizationId($request->user(), $request);
        $this->assertSpaClientExists($orgId, $customerNum);
        $data = $request->validate([
            'type' => ['required', Rule::in(['marketing', 'treatment_record', 'photos'])],
            'consented' => ['required', 'boolean'],
            'disclosure' => ['required', 'string', 'max:2000'],
            'capture_method' => ['required', Rule::in(['written', 'verbal', 'digital'])],
        ]);
        $consent = SpaClientConsent::query()->create([
            'organization_id' => $orgId,
            'customer_num' => $customerNum,
            'consent_type' => $data['type'],
            'consented' => filter_var($data['consented'], FILTER_VALIDATE_BOOLEAN),
            'disclosure' => trim($data['disclosure']),
            'capture_method' => $data['capture_method'],
            'recorded_by' => $request->user()?->id,
            'recorded_at' => now(),
        ]);

        return response()->json(['data' => [
            'type' => $consent->consent_type,
            'consented' => (bool) $consent->consented,
            'disclosure' => $consent->disclosure,
            'capture_method' => $consent->capture_method,
            'recorded_at' => $consent->recorded_at?->toIso8601String(),
            'recorded_by' => $consent->recorded_by,
        ]], 201);
    }

    private function assertSpaClientExists(int $organizationId, int $customerNum): void
    {
        $exists = Customer::query()
            ->where('organization_id', $organizationId)
            ->where('customer_num', $customerNum)
            ->exists();
        abort_unless($exists, 404);
    }

    public function packages(Request $request)
    {
        if (! Schema::hasTable('spa_packages')) {
            return response()->json(['data' => []]);
        }
        $orgId = (int) $this->access->organizationId($request->user(), $request);

        return response()->json(['data' => SpaPackage::query()
            ->where('organization_id', $orgId)
            ->orderByDesc('id')
            ->get()
            ->map(fn (SpaPackage $row) => $this->presentPackage($row))]);
    }

    public function storePackage(Request $request)
    {
        if (! Schema::hasTable('spa_packages')) {
            throw ValidationException::withMessages([
                'package' => 'Packages are not ready yet. Run the latest database migration.',
            ]);
        }
        $orgId = (int) $this->access->organizationId($request->user(), $request);
        $data = $request->validate([
            'customer_num' => ['required', 'integer', Rule::exists('customers', 'customer_num')->where('organization_id', $orgId)],
            'name' => ['required', 'string', 'max:160'],
            'sessions' => ['required', 'integer', 'min:1', 'max:100'],
            'price' => ['nullable', 'numeric', 'min:0'],
        ]);
        $sessions = (int) $data['sessions'];
        $row = SpaPackage::query()->create([
            'organization_id' => $orgId,
            'branch_id' => $request->user()?->branch_id,
            'customer_num' => (int) $data['customer_num'],
            'name' => trim($data['name']),
            'total_sessions' => $sessions,
            'remaining_sessions' => $sessions,
            'price' => round((float) ($data['price'] ?? 0), 2),
        ]);

        return response()->json(['data' => $this->presentPackage($row)], 201);
    }

    public function sales(Request $request)
    {
        $orgId = (int) $this->access->organizationId($request->user(), $request);
        $rows = Sale::query()
            ->where('organization_id', $orgId)
            ->where('created_at', '>=', now()->subDays(14)->startOfDay())
            ->whereNotIn('status', ['cancelled', 'void', 'voided'])
            ->orderByDesc('id')
            ->limit(200)
            ->get(['id', 'order_num', 'order_total', 'status', 'created_at', 'customer_num', 'payment_method_code', 'fulfillment_meta']);

        $sales = $rows->filter(function (Sale $sale) {
            $meta = is_array($sale->fulfillment_meta) ? $sale->fulfillment_meta : [];

            return ($meta['spa']['source'] ?? null) === 'spa';
        })->map(function (Sale $sale) {
            $meta = is_array($sale->fulfillment_meta) ? $sale->fulfillment_meta : [];

            return [
                'id' => (string) $sale->id,
                'number' => (string) ($sale->order_num ?: $sale->id),
                'total' => round((float) $sale->order_total, 2),
                'status' => 'completed',
                'at' => $sale->created_at?->toIso8601String(),
                'clientId' => $sale->customer_num ? (string) $sale->customer_num : '',
                'staffId' => isset($meta['spa']['staff_id']) ? (string) $meta['spa']['staff_id'] : '',
                'tip' => round((float) ($meta['spa']['tip'] ?? 0), 2),
                'payment' => ['method' => strtolower((string) ($sale->payment_method_code ?: 'cash'))],
                'lines' => [],
            ];
        })->values();

        return response()->json(['data' => $sales]);
    }

    public function serviceReport(Request $request)
    {
        $orgId = (int) $this->access->organizationId($request->user(), $request);
        $data = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'branch_id' => ['nullable', 'integer'],
            'staff_id' => ['nullable', 'integer'],
        ]);
        $from = Carbon::parse($data['from'] ?? now()->toDateString())->startOfDay();
        $to = Carbon::parse($data['to'] ?? $from->toDateString())->endOfDay();
        if ($from->greaterThan($to)) {
            throw ValidationException::withMessages(['to' => 'Choose an end date on or after the start date.']);
        }
        if ($from->diffInDays($to) > 366) {
            throw ValidationException::withMessages(['to' => 'Choose a range of one year or less.']);
        }
        [$branchId, $staffFilter, $canChooseBranch, $canChooseStaff] = $this->reportScope($request, $orgId, $data);

        $bookings = (! $canChooseStaff && ! $staffFilter)
            ? ['bookings' => 0, 'kept' => 0, 'no_shows' => 0, 'cancelled' => 0, 'still_open' => 0]
            : $this->bookingCounts($orgId, $from, $to, $branchId, $staffFilter);
        $walkIns = 0;
        if ($canChooseStaff || $staffFilter) {
        if (Schema::hasTable('spa_queue_entries')) {
            $walkIns = SpaQueueEntry::query()
                ->where('organization_id', $orgId)
                ->when($branchId, fn ($query) => $query->where('branch_id', $branchId))
                ->when($staffFilter, fn ($query) => $query->where('staff_id', $staffFilter))
                ->whereBetween('arrived_at', [$from, $to])
                ->count();
        }
        }

        $sales = collect();
        if (Schema::hasTable('sales')) {
            $sales = Sale::query()
                ->where('organization_id', $orgId)
                ->when($branchId, fn ($query) => $query->where('branch_id', $branchId))
                ->when(! $canChooseStaff && ! $staffFilter, fn ($query) => $query->where('cashier_id', $request->user()->id))
                ->whereBetween('created_at', [$from, $to])
                ->where(function ($query) {
                    $query->whereNull('status')
                        ->orWhereNotIn('status', ['cancelled', 'void', 'voided']);
                })
                ->orderBy('id')
                ->limit(2000)
                ->get(['id', 'order_total', 'order_discount', 'payment_method_code', 'customer_num', 'fulfillment_meta', 'cashier_id', 'created_at']);
            $sales = $sales->filter(function (Sale $sale) {
                $meta = is_array($sale->fulfillment_meta) ? $sale->fulfillment_meta : [];

                return ($meta['spa']['source'] ?? null) === 'spa';
            })->values();
        }

        $services = Schema::hasTable('spa_services')
            ? SpaService::query()->where('organization_id', $orgId)->get(['id', 'name', 'commission_percent', 'staff_ids'])->keyBy('id')
            : collect();
        $staff = Schema::hasTable('employees')
            ? Employee::query()->where('organization_id', $orgId)->get(['id', 'full_name', 'user_id'])->keyBy('id')
            : collect();
        $byUser = [];
        foreach ($staff as $employee) {
            if ($employee->user_id) {
                $byUser[(int) $employee->user_id] = (int) $employee->id;
            }
        }

        $serviceRevenue = 0.0;
        $tips = 0.0;
        $productExtras = 0.0;
        $unassigned = 0.0;
        $payments = [];
        $byStaff = [];
        $byService = [];
        $byDay = [];
        $customerNums = [];

        $items = collect();
        if ($sales->isNotEmpty() && Schema::hasTable('sale_items')) {
            $items = SaleItem::query()
                ->whereIn('sale_id', $sales->pluck('id'))
                ->get(['sale_id', 'product_code', 'amount']);
        }
        $itemsBySale = $items->groupBy('sale_id');

        $includedSales = 0;
        $includedDiscount = 0.0;
        foreach ($sales as $sale) {
            $meta = is_array($sale->fulfillment_meta) ? $sale->fulfillment_meta : [];
            $metaStaff = (int) ($meta['spa']['staff_id'] ?? 0);
            $saleLines = $itemsBySale->get($sale->id, collect());
            if ($staffFilter) {
                $saleLines = $saleLines->filter(function ($line) use ($staffFilter, $metaStaff, $services, $byUser, $sale) {
                    return $this->lineStaffId($line, $metaStaff, $services, $byUser, (int) $sale->cashier_id) === $staffFilter;
                })->values();
                if ($saleLines->isEmpty()) {
                    continue;
                }
            }
            $total = round((float) $sale->order_total, 2);
            if ($staffFilter) {
                $total = round((float) $saleLines->sum(fn ($line) => (float) $line->amount), 2);
            }
            $includedSales++;
            if (! $staffFilter) {
                $includedDiscount = round($includedDiscount + (float) $sale->order_discount, 2);
            }
            $method = strtoupper((string) ($sale->payment_method_code ?: 'CASH'));
            $payments[$method] = round(($payments[$method] ?? 0) + $total, 2);
            $day = $sale->created_at?->toDateString() ?: $from->toDateString();
            $byDay[$day] = round(($byDay[$day] ?? 0) + $total, 2);
            if ($sale->customer_num) {
                $customerNums[(int) $sale->customer_num] = true;
            }
            foreach ($saleLines as $line) {
                $code = (string) $line->product_code;
                $amount = round((float) $line->amount, 2);
                $isTip = strcasecmp($code, 'spa-tip') === 0;
                $service = null;
                if (! $isTip && preg_match('/^svc-(\d+)$/i', $code, $match)) {
                    $service = $services->get((int) $match[1]);
                    $serviceRevenue = round($serviceRevenue + $amount, 2);
                    $name = (string) ($service->name ?? 'Service');
                    $bucket = $byService[$code] ?? ['name' => $name, 'count' => 0, 'amount' => 0];
                    $bucket['count']++;
                    $bucket['amount'] = round($bucket['amount'] + $amount, 2);
                    $byService[$code] = $bucket;
                } elseif ($isTip) {
                    $tips = round($tips + $amount, 2);
                } else {
                    $productExtras = round($productExtras + $amount, 2);
                }
                $assigned = $service
                    ? array_values(array_filter(array_map('intval', (array) ($service->staff_ids ?? []))))
                    : [];
                $staffId = $metaStaff > 0
                    ? $metaStaff
                    : (count($assigned) === 1 ? $assigned[0] : ($byUser[(int) $sale->cashier_id] ?? 0));
                if ($staffId > 0 && isset($staff[$staffId])) {
                    $row = $byStaff[$staffId] ?? [
                        'id' => $staffId,
                        'name' => (string) $staff[$staffId]->full_name,
                        'services' => 0,
                        'products' => 0,
                        'tips' => 0,
                        'commission' => 0,
                    ];
                    if ($isTip) {
                        $row['tips'] = round($row['tips'] + $amount, 2);
                    } elseif ($service) {
                        $row['services'] = round($row['services'] + $amount, 2);
                        $percent = (float) $service->commission_percent;
                        $row['commission'] = round($row['commission'] + ($amount * $percent / 100), 2);
                    } else {
                        $row['products'] = round($row['products'] + $amount, 2);
                    }
                    $byStaff[$staffId] = $row;
                } elseif ($service) {
                    $unassigned = round($unassigned + $amount, 2);
                }
            }
        }

        $returning = $this->returningClients($orgId, array_keys($customerNums), $from);
        $paymentRows = collect($payments)
            ->map(fn ($amount, $method) => ['method' => $this->paymentLabel((string) $method), 'amount' => round((float) $amount, 2)])
            ->sortByDesc('amount')
            ->values();
        $serviceRows = collect($byService)
            ->sortByDesc('amount')
            ->take(8)
            ->values();
        $staffRows = collect($byStaff)
            ->sortByDesc(fn ($row) => $row['services'] + $row['products'] + $row['tips'])
            ->values();
        $dayRows = collect($byDay)
            ->map(fn ($amount, $day) => ['date' => $day, 'takings' => round((float) $amount, 2)])
            ->sortBy('date')
            ->values();

        return response()->json(['data' => [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'bookings' => $bookings['bookings'],
            'kept' => $bookings['kept'],
            'no_shows' => $bookings['no_shows'],
            'cancelled' => $bookings['cancelled'],
            'still_open' => $bookings['still_open'],
            'walk_ins' => $walkIns,
            'service_revenue' => $serviceRevenue,
            'tips' => $tips,
            'product_extras' => $productExtras,
            'discounts' => $includedDiscount,
            'takings' => round((float) collect($byDay)->sum(), 2),
            'checkouts' => $includedSales,
            'payments' => $paymentRows,
            'staff' => $staffRows,
            'unassigned' => $unassigned,
            'top_services' => $serviceRows,
            'clients_served' => count($customerNums),
            'returning_clients' => $returning,
            'days' => $dayRows,
            'branch_id' => $branchId,
            'staff_id' => $staffFilter,
            'can_choose_branch' => $canChooseBranch,
            'can_choose_staff' => $canChooseStaff,
            'branches' => $this->reportBranches($orgId, $branchId, $canChooseBranch),
            'staff_options' => $this->reportStaffOptions($orgId, $branchId, $staffFilter, $canChooseStaff, (int) $request->user()->id),
        ]]);
    }

    public function checkout(Request $request)
    {
        $orgId = (int) $this->access->organizationId($request->user(), $request);
        $data = $request->validate([
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.product_code' => ['required', 'string', 'max:200'],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0'],
            'lines.*.unit_price' => ['required', 'numeric', 'min:0'],
            'discount' => ['nullable', 'numeric', 'min:0'],
            'tip' => ['nullable', 'numeric', 'min:0'],
            'staff_id' => ['nullable', 'integer'],
            'customer_num' => ['nullable', 'integer'],
            'customer_name' => ['nullable', 'string', 'max:255'],
            'customer_phone' => ['nullable', 'string', 'max:50'],
            'appointment_id' => ['nullable', 'integer'],
            'apply_deposit' => ['nullable', 'boolean'],
            'queue_id' => ['nullable', 'integer'],
            'package_id' => ['nullable', 'integer'],
            'payments' => ['sometimes', 'array'],
            'payments.*.method' => ['required', 'string', 'max:20'],
            'payments.*.amount' => ['required', 'numeric', 'min:0.01'],
            'payments.*.reference' => ['nullable', 'string', 'max:120'],
            'branch_id' => ['nullable', 'integer'],
        ]);

        $package = null;
        if (! empty($data['package_id'])) {
            if (! Schema::hasTable('spa_packages')) {
                throw ValidationException::withMessages(['package_id' => 'Packages are not ready yet. Run the latest database migration.']);
            }
            $package = SpaPackage::query()
                ->where('organization_id', $orgId)
                ->whereKey((int) $data['package_id'])
                ->first();
            if (! $package || $package->remaining_sessions < 1) {
                throw ValidationException::withMessages(['package_id' => 'That package has no sessions left.']);
            }
            if ((int) ($data['customer_num'] ?? 0) !== (int) $package->customer_num) {
                throw ValidationException::withMessages(['package_id' => 'That package belongs to a different client.']);
            }
            $packageServiceLines = collect($data['lines'])
                ->filter(fn (array $line) => preg_match('/^svc-\d+$/i', (string) $line['product_code']))
                ->values();
            if ($packageServiceLines->count() !== 1
                || (float) $packageServiceLines->first()['quantity'] !== 1.0) {
                throw ValidationException::withMessages([
                    'package_id' => 'A package session can be used for one service with quantity 1.',
                ]);
            }
        }

        $lines = [];
        $packageApplied = false;
        foreach ($data['lines'] as $line) {
            $price = round((float) $line['unit_price'], 2);
            $qty = (float) $line['quantity'];
            if ($package && ! $packageApplied && preg_match('/^svc-\d+$/i', (string) $line['product_code'])) {
                $price = 0;
                $packageApplied = true;
            }
            $lines[] = [
                'product_code' => (string) $line['product_code'],
                'quantity' => $qty,
                'unit_price' => $price,
                'display_unit_price' => $price,
                'amount' => round($price * $qty, 2),
                'on_wholesale_retail' => 1,
            ];
        }
        $tip = round((float) ($data['tip'] ?? 0), 2);
        if ($tip > 0) {
            $this->ensureTipProduct($orgId, (int) ($request->user()?->branch_id ?? 0), (int) $request->user()->id);
            $lines[] = [
                'product_code' => 'spa-tip',
                'quantity' => 1,
                'unit_price' => $tip,
                'display_unit_price' => $tip,
                'amount' => $tip,
                'on_wholesale_retail' => 1,
            ];
        }

        $cartPayload = $this->invokeForm($request, StoreCartRequest::class, [
            'channel' => 'pos',
            'order_source' => 'pos',
            'branch_id' => $data['branch_id'] ?? $request->user()?->branch_id,
            'order_discount' => round((float) ($data['discount'] ?? 0), 2),
            'lines' => $lines,
        ], fn (StoreCartRequest $form) => app(CartOperationsController::class)->store($form));

        $cartId = (int) ($cartPayload['cart']['id'] ?? $cartPayload['id'] ?? 0);
        if ($cartId <= 0) {
            throw ValidationException::withMessages(['checkout' => 'The till could not open a cart for this sale.']);
        }

        $serverDue = 0.0;
        foreach ($cartPayload['cart']['lines'] ?? [] as $line) {
            $serverDue += (float) ($line['amount'] ?? 0);
        }
        $serverDue = max(0, round($serverDue - (float) ($data['discount'] ?? 0), 2));

        [$salePayload, $sale, $depositApplied, $pay, $primaryMethod, $receiptParts] = DB::transaction(function () use (
            $request,
            $data,
            $orgId,
            $cartId,
            $serverDue,
            $package,
            $packageApplied,
        ) {
            $checkoutData = $data;
            $appointment = null;
            if (! empty($data['appointment_id'])) {
                $appointment = SpaAppointment::query()
                    ->where('organization_id', $orgId)
                    ->whereKey((int) $data['appointment_id'])
                    ->lockForUpdate()
                    ->firstOrFail();
                if (in_array($appointment->status, ['completed', 'cancelled', 'no_show', 'no-show'], true)) {
                    throw ValidationException::withMessages([
                        'appointment_id' => ['This booking is closed and cannot be checked out.'],
                    ]);
                }
                if ($appointment->customer_num) {
                    if (! empty($data['customer_num']) && (int) $data['customer_num'] !== (int) $appointment->customer_num) {
                        throw ValidationException::withMessages([
                            'customer_num' => ['The selected client does not match this booking.'],
                        ]);
                    }
                    $checkoutData['customer_num'] = (int) $appointment->customer_num;
                    $checkoutData['customer_name'] = $appointment->customer_name;
                    $checkoutData['customer_phone'] = $appointment->customer_phone;
                }
            }

            $depositAllocations = [];
            $depositApplied = 0.0;
            if (
                $appointment?->customer_num
                && filter_var($data['apply_deposit'] ?? true, FILTER_VALIDATE_BOOLEAN)
                && $serverDue > 0.01
            ) {
                $receipts = app(SpaDepositService::class)->lockAvailableReceipts(
                    $orgId,
                    (int) $appointment->customer_num,
                );
                $remaining = $serverDue;
                foreach ($receipts as $row) {
                    $amount = round(min($remaining, (float) $row['available']), 2);
                    if ($amount < 0.01) {
                        continue;
                    }
                    $depositAllocations[] = [
                        'receipt' => $row['receipt'],
                        'amount' => $amount,
                    ];
                    $depositApplied = round($depositApplied + $amount, 2);
                    $remaining = round($remaining - $amount, 2);
                    if ($remaining < 0.01) {
                        break;
                    }
                }
            }

            $cashDue = round(max(0, $serverDue - $depositApplied), 2);
            $cashPay = 0.0;
            $cashSplits = [];
            foreach ($data['payments'] ?? [] as $payment) {
                $amount = round((float) $payment['amount'], 2);
                $cashPay += $amount;
                $cashSplits[] = [
                    'method_code' => $this->methodCode((string) $payment['method']),
                    'amount' => $amount,
                    'reference_number' => $payment['reference'] ?? null,
                ];
            }
            if ($cashDue <= 0.01) {
                $cashSplits = [];
                $cashPay = 0;
            } elseif (abs($cashDue - $cashPay) > 0.05 && $cashPay > 0) {
                $scaled = [];
                $allocated = 0.0;
                foreach ($cashSplits as $index => $split) {
                    $isLast = $index === count($cashSplits) - 1;
                    $amount = $isLast
                        ? round($cashDue - $allocated, 2)
                        : round($cashDue * ($split['amount'] / $cashPay), 2);
                    $allocated += $amount;
                    $scaled[] = [
                        'method_code' => $split['method_code'],
                        'amount' => $amount,
                        'reference_number' => $split['reference_number'],
                    ];
                }
                $cashSplits = $scaled;
                $cashPay = $cashDue;
            }
            if ($cashDue > 0.01 && $cashPay <= 0) {
                throw ValidationException::withMessages([
                    'payments' => 'Add payment methods for the remaining amount due.',
                ]);
            }
            if ($serverDue <= 0.01 && $package && $packageApplied) {
                $cashSplits = [];
                $cashPay = 0;
            }

            $splits = $cashSplits;
            foreach ($depositAllocations as $allocation) {
                $receipt = $allocation['receipt'];
                $method = PaymentMethod::query()->find($receipt->payment_method_id);
                if (! $method || ! $method->method_code) {
                    throw ValidationException::withMessages([
                        'appointment_id' => ['A saved deposit has an invalid payment method; contact an administrator.'],
                    ]);
                }
                $splits[] = [
                    'method_code' => $method->method_code,
                    'amount' => $allocation['amount'],
                    'reference_number' => 'SPA-DEP-'.$receipt->id,
                ];
            }
            $pay = round($cashPay + $depositApplied, 2);
            $primaryMethod = $splits[0]['method_code']
                ?? $this->methodCode((string) ($data['payments'][0]['method'] ?? 'CASH'));
            $receiptParts = array_map(fn (array $split) => [
                'method' => strtolower($split['method_code']),
                'amount' => round((float) $split['amount'], 2),
                'reference' => $split['reference_number'],
            ], $cashSplits);
            foreach ($depositAllocations as $allocation) {
                $receiptParts[] = [
                    'method' => 'deposit',
                    'amount' => $allocation['amount'],
                    'reference' => $allocation['receipt']->reference_number,
                ];
            }

            $salePayload = $this->invokeForm($request, CheckoutRequest::class, [
                'customer_num' => $checkoutData['customer_num'] ?? null,
                'customer_name_override' => $checkoutData['customer_name'] ?? null,
                'customer_phone' => $checkoutData['customer_phone'] ?? null,
                'sales_workspace' => 'centrix_as_mobile',
                'status' => 'completed',
                'pay_now' => round($pay, 2),
                'amount_tendered' => round($pay, 2),
                'till_amount_due' => round($pay, 2),
                'payment_method_code' => $primaryMethod,
                'payment_splits' => $splits,
            ], fn (CheckoutRequest $form) => app(CheckoutController::class)->fromCart($form, $cartId));

            $saleId = (int) ($salePayload['id'] ?? 0);
            $sale = $saleId > 0 ? Sale::query()->where('organization_id', $orgId)->find($saleId) : null;
            if ($depositAllocations !== [] && ! $sale) {
                throw ValidationException::withMessages([
                    'checkout' => ['The sale was not created, so the booking deposit was not applied.'],
                ]);
            }

            $depositTenderAdjustments = [];
            foreach ($depositAllocations as $allocation) {
                /** @var SpaDepositTransaction $receipt */
                $receipt = $allocation['receipt'];
                $marker = 'SPA-DEP-'.$receipt->id;
                $salePayment = SalePayment::query()
                    ->where('sale_id', $sale->id)
                    ->where('reference_number', $marker)
                    ->where('payment_method_id', $receipt->payment_method_id)
                    ->where('amount', $allocation['amount'])
                    ->first();
                if (! $salePayment) {
                    throw ValidationException::withMessages([
                        'checkout' => ['The sale did not record the booking deposit tender correctly.'],
                    ]);
                }
                $salePayment->update([
                    'paid_at' => $receipt->created_at,
                    'reference_number' => $receipt->reference_number,
                    'float_session_id' => null,
                ]);
                $method = PaymentMethod::query()->find($receipt->payment_method_id);
                foreach (SalePaymentColumnMapper::incrementsForMethod(
                    (string) ($method?->method_code ?? ''),
                    (float) $allocation['amount'],
                ) as $column => $amount) {
                    $depositTenderAdjustments[$column] = ($depositTenderAdjustments[$column] ?? 0) + $amount;
                }
                app(SpaDepositService::class)->recordConsumption(
                    $receipt,
                    'applied',
                    $allocation['amount'],
                    (int) $sale->id,
                    (int) $salePayment->id,
                    (int) $receipt->payment_method_id,
                    $receipt->reference_number,
                    'Applied to service checkout',
                    $request->user()?->id,
                );
            }
            if ($depositTenderAdjustments !== []) {
                $sale->update(array_map(
                    fn (string $column, float $amount) => max(0, round((float) $sale->{$column} - $amount, 2)),
                    array_keys($depositTenderAdjustments),
                    array_values($depositTenderAdjustments),
                ));
            }

            return [$salePayload, $sale, $depositApplied, $pay, $primaryMethod, $receiptParts];
        });

        $saleId = (int) ($salePayload['id'] ?? 0);
        if ($sale) {
            $meta = is_array($sale->fulfillment_meta) ? $sale->fulfillment_meta : [];
            $meta['spa'] = [
                'source' => 'spa',
                'staff_id' => isset($data['staff_id']) ? (int) $data['staff_id'] : null,
                'tip' => $tip,
                'deposit_applied' => round((float) $depositApplied, 2),
                'appointment_id' => isset($data['appointment_id']) ? (int) $data['appointment_id'] : null,
                'queue_id' => isset($data['queue_id']) ? (int) $data['queue_id'] : null,
                'package_id' => $package?->id,
            ];
            $sale->fulfillment_meta = $meta;
            $sale->save();
        }
        if (! empty($data['appointment_id'])) {
            SpaAppointment::query()
                ->where('organization_id', $orgId)
                ->whereKey((int) $data['appointment_id'])
                ->update(['status' => 'completed']);
            if (Schema::hasTable('spa_queue_entries')) {
                SpaQueueEntry::query()
                    ->where('organization_id', $orgId)
                    ->where('appointment_id', (int) $data['appointment_id'])
                    ->whereIn('status', ['waiting', 'serving'])
                    ->update(['status' => 'completed']);
            }
        }
        if (! empty($data['queue_id']) && Schema::hasTable('spa_queue_entries')) {
            SpaQueueEntry::query()
                ->where('organization_id', $orgId)
                ->whereKey((int) $data['queue_id'])
                ->update(['status' => 'completed']);
        }
        if ($package && $packageApplied) {
            $package->remaining_sessions = max(0, $package->remaining_sessions - 1);
            $package->save();
        }

        return response()->json(['data' => [
            'id' => (string) ($sale?->id ?? $saleId),
            'number' => (string) ($sale?->order_num ?? ($salePayload['order_num'] ?? $saleId)),
            'total' => round((float) ($sale?->order_total ?? ($salePayload['order_total'] ?? $pay)), 2),
            'status' => 'completed',
            'at' => now()->toIso8601String(),
            'clientId' => isset($data['customer_num']) ? (string) $data['customer_num'] : '',
            'staffId' => isset($data['staff_id']) ? (string) $data['staff_id'] : '',
            'tip' => $tip,
            'deposit_applied' => round((float) $depositApplied, 2),
            'payment' => [
                'method' => $receiptParts === [] ? strtolower($primaryMethod) : implode(' + ', array_column($receiptParts, 'method')),
                'parts' => $receiptParts,
            ],
            'lines' => $data['lines'],
        ]], 201);
    }

    /**
     * @return array{bookings: int, kept: int, no_shows: int, cancelled: int, still_open: int}
     */
    protected function bookingCounts(int $orgId, Carbon $from, Carbon $to, ?int $branchId, ?int $staffId = null): array
    {
        $empty = ['bookings' => 0, 'kept' => 0, 'no_shows' => 0, 'cancelled' => 0, 'still_open' => 0];
        if (! Schema::hasTable('spa_appointments')) {
            return $empty;
        }
        $rows = SpaAppointment::query()
            ->where('organization_id', $orgId)
            ->when($branchId, fn ($query) => $query->where('branch_id', $branchId))
            ->when($staffId, fn ($query) => $query->where('staff_id', $staffId))
            ->whereBetween('starts_at', [$from, $to])
            ->get(['status']);
        $count = fn (array $statuses) => $rows->filter(fn ($row) => in_array(strtolower((string) $row->status), $statuses, true))->count();
        $cancelled = $count(['cancelled']);
        $noShows = $count(['no_show', 'no-show']);
        $kept = $count(['completed']);
        $open = $count(['booked', 'scheduled', 'confirmed', 'checked_in', 'waiting', 'called', 'in_progress']);

        return [
            'bookings' => $rows->count() - $cancelled,
            'kept' => $kept,
            'no_shows' => $noShows,
            'cancelled' => $cancelled,
            'still_open' => $open,
        ];
    }

    /**
     * @param  array<int, int>  $customerNums
     */
    protected function returningClients(int $orgId, array $customerNums, Carbon $from): int
    {
        if ($customerNums === [] || ! Schema::hasTable('sales')) {
            return 0;
        }
        $earlier = Sale::query()
            ->where('organization_id', $orgId)
            ->whereIn('customer_num', $customerNums)
            ->where('created_at', '<', $from)
            ->where('created_at', '>=', $from->copy()->subYear())
            ->where(function ($query) {
                $query->whereNull('status')
                    ->orWhereNotIn('status', ['cancelled', 'void', 'voided']);
            })
            ->get(['customer_num', 'fulfillment_meta']);
        $seen = [];
        foreach ($earlier as $sale) {
            $meta = is_array($sale->fulfillment_meta) ? $sale->fulfillment_meta : [];
            if (($meta['spa']['source'] ?? null) === 'spa') {
                $seen[(int) $sale->customer_num] = true;
            }
        }

        return count($seen);
    }

    protected function paymentLabel(string $method): string
    {
        return match (strtoupper($method)) {
            'MPESA', 'M-PESA' => 'M-Pesa',
            'CARD' => 'Card',
            'CASH' => 'Cash',
            default => ucfirst(strtolower($method)),
        };
    }

    protected function methodCode(string $method): string
    {
        return match (strtolower($method)) {
            'mpesa', 'm-pesa' => 'MPESA',
            'card' => 'CARD',
            default => 'CASH',
        };
    }

    protected function ensureTipProduct(int $orgId, int $branchId, int $userId): void
    {
        $existing = Product::withTrashed()
            ->where('organization_id', $orgId)
            ->whereRaw('LOWER(product_code) = ?', ['spa-tip'])
            ->first();
        if ($existing) {
            if ($existing->trashed()) {
                $existing->restore();
            }
            $existing->fill([
                'product_name' => 'Tip',
                'manage_stock' => false,
                'sell_on_retail' => true,
            ])->save();

            return;
        }
        $template = Product::query()->where('organization_id', $orgId)->whereNull('deleted_at')->first();
        Product::query()->create([
            'product_code' => 'spa-tip',
            'product_name' => 'Tip',
            'unit_price' => 0,
            'manage_stock' => false,
            'track_imei' => false,
            'track_batch_expiry' => false,
            'sell_on_retail' => true,
            'organization_id' => $orgId,
            'branch_id' => $branchId > 0 ? $branchId : $template?->branch_id,
            ...app(SpaCatalogDefaults::class)->ids($orgId, $userId),
            'created_by' => $userId > 0 ? $userId : null,
        ]);
    }

    /**
     * @param  class-string  $formClass
     * @param  array<string, mixed>  $payload
     */
    protected function invokeForm(Request $request, string $formClass, array $payload, callable $call): array
    {
        $sub = Request::create(
            $request->path(),
            'POST',
            $payload,
            [],
            [],
            [],
            json_encode($payload) ?: '{}',
        );
        $sub->headers->replace($request->headers->all());
        $sub->headers->set('Content-Type', 'application/json');
        $sub->headers->set('Accept', 'application/json');
        $sub->setUserResolver(fn () => $request->user());
        /** @var StoreCartRequest|CheckoutRequest $form */
        $form = $formClass::createFrom($sub);
        $form->setContainer(app())->setRedirector(app('redirect'));
        $form->validateResolved();
        $response = $call($form);
        $body = method_exists($response, 'getData') ? $response->getData(true) : [];

        return is_array($body) ? $body : [];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{0: ?int, 1: ?int, 2: bool, 3: bool}
     */
    protected function reportScope(Request $request, int $orgId, array $data): array
    {
        $user = $request->user();
        $limited = $this->access->branchId($user);
        $branchId = isset($data['branch_id']) ? (int) $data['branch_id'] : null;
        if ($limited !== null) {
            if ($branchId !== null && $branchId !== $limited) {
                $this->access->assertBranchAccess($user, $branchId);
            }
            $branchId = $limited;
        } elseif ($branchId) {
            $this->access->assertBranchInOrganization($user, $branchId, $request);
        }

        $canChooseStaff = $this->canReviewOtherStaffSales($request);
        $staffFilter = isset($data['staff_id']) ? (int) $data['staff_id'] : null;
        if (! $canChooseStaff) {
            $ownId = (int) Employee::query()
                ->where('organization_id', $orgId)
                ->where('user_id', $user->id)
                ->value('id');
            $staffFilter = $ownId > 0 ? $ownId : null;
        } elseif ($staffFilter) {
            $employee = Employee::query()
                ->where('organization_id', $orgId)
                ->whereKey($staffFilter)
                ->first(['id', 'branch_id']);
            if (! $employee) {
                throw ValidationException::withMessages(['staff_id' => 'Choose a staff member at this shop.']);
            }
            if ($branchId && $employee->branch_id && (int) $employee->branch_id !== $branchId) {
                throw ValidationException::withMessages(['staff_id' => 'That staff member is at another branch.']);
            }
        }

        $canChooseBranch = $limited === null;

        return [$branchId, $staffFilter, $canChooseBranch, $canChooseStaff];
    }

    protected function canReviewOtherStaffSales(Request $request): bool
    {
        $user = $request->user();
        if (! $user) {
            return false;
        }
        if ($user->is_admin || $user->is_super_admin) {
            return true;
        }
        $gate = app(ErpContext::class)->gateForUser($user);
        $permissions = app(UserPermissionService::class);
        foreach ([
            'spa.reports.view',
            'spa.staff.view',
            'centrix_as_mobile.reports_card.view',
            'centrix_as_mobile.end_of_day_card.view',
        ] as $code) {
            if ($permissions->hasPermission($user, $code, $gate)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  \Illuminate\Support\Collection<int, SpaService>  $services
     * @param  array<int, int>  $byUser
     */
    protected function lineStaffId($line, int $metaStaff, $services, array $byUser, int $cashierId): int
    {
        if ($metaStaff > 0) {
            return $metaStaff;
        }
        $code = (string) $line->product_code;
        if (preg_match('/^svc-(\d+)$/i', $code, $match)) {
            $service = $services->get((int) $match[1]);
            $assigned = array_values(array_filter(array_map('intval', (array) ($service->staff_ids ?? []))));
            if (count($assigned) === 1) {
                return $assigned[0];
            }
        }

        return $byUser[$cashierId] ?? 0;
    }

    /**
     * @return list<array{id: int, name: string}>
     */
    protected function reportBranches(int $orgId, ?int $branchId, bool $canChooseBranch): array
    {
        $query = Branch::query()->where('organization_id', $orgId)->orderBy('branch_name');
        if (! $canChooseBranch && $branchId) {
            $query->whereKey($branchId);
        }
        if (Schema::hasColumn('branches', 'is_active')) {
            $query->where('is_active', true);
        }

        return $query->get(['id', 'branch_name'])
            ->map(fn (Branch $branch) => [
                'id' => (int) $branch->id,
                'name' => (string) $branch->branch_name,
            ])
            ->values()
            ->all();
    }

    /**
     * @return list<array{id: int, name: string}>
     */
    protected function reportStaffOptions(int $orgId, ?int $branchId, ?int $staffFilter, bool $canChooseStaff, int $userId): array
    {
        $query = Employee::query()
            ->where('organization_id', $orgId)
            ->where('is_active', true)
            ->orderBy('full_name');
        if ($branchId) {
            $query->where(function ($inner) use ($branchId) {
                $inner->where('branch_id', $branchId)->orWhereNull('branch_id');
            });
        }
        if (! $canChooseStaff) {
            if ($staffFilter) {
                $query->whereKey($staffFilter);
            } else {
                $query->where('user_id', $userId);
            }
        }

        return $query->get(['id', 'full_name'])
            ->map(fn (Employee $employee) => [
                'id' => (int) $employee->id,
                'name' => (string) $employee->full_name,
            ])
            ->values()
            ->all();
    }

    protected function presentPackage(SpaPackage $row): array
    {
        return [
            'id' => (string) $row->id,
            'clientId' => (string) $row->customer_num,
            'name' => $row->name,
            'total' => (int) $row->total_sessions,
            'remaining' => (int) $row->remaining_sessions,
            'price' => round((float) $row->price, 2),
        ];
    }
}
