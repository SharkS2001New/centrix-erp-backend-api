<?php

namespace App\Http\Controllers\Api\V1\Spa;

use App\Http\Controllers\Api\V1\Operations\CartOperationsController;
use App\Http\Controllers\Api\V1\Operations\CheckoutController;
use App\Http\Controllers\Controller;
use App\Http\Requests\Sales\CheckoutRequest;
use App\Http\Requests\Sales\StoreCartRequest;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Spa\SpaAppointment;
use App\Models\Spa\SpaClientProfile;
use App\Models\Spa\SpaPackage;
use App\Services\Auth\UserAccessService;
use App\Services\Customers\CustomerNumberAllocator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SpaCommerceController extends Controller
{
    public function __construct(protected UserAccessService $access) {}

    public function clients(Request $request)
    {
        $orgId = (int) $this->access->organizationId($request->user(), $request);
        $profiles = Schema::hasTable('spa_client_profiles')
            ? SpaClientProfile::query()->where('organization_id', $orgId)->get()->keyBy('customer_num')
            : collect();

        $clients = Customer::query()
            ->where('organization_id', $orgId)
            ->whereNull('deleted_at')
            ->orderBy('customer_name')
            ->limit(300)
            ->get(['customer_num', 'customer_name', 'phone_number', 'email', 'customer_type']);

        return response()->json(['data' => $clients->map(function (Customer $customer) use ($profiles) {
            $profile = $profiles->get($customer->customer_num);

            return [
                'id' => (string) $customer->customer_num,
                'name' => (string) $customer->customer_name,
                'phone' => (string) ($customer->phone_number ?? ''),
                'email' => (string) ($customer->email ?? ''),
                'status' => 'Active',
                'visits' => 0,
                'spent' => 0,
                'loyalty' => 0,
                'formula' => (string) ($profile->formula ?? ''),
                'allergies' => (string) ($profile->allergies ?? ''),
                'notes' => (string) ($profile->notes ?? ''),
                'patch_tested_at' => $profile?->patch_tested_at?->toDateString(),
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
            'formula' => '',
            'allergies' => '',
            'notes' => '',
        ]], 201);
    }

    public function saveCare(Request $request, int $customerNum)
    {
        if (! Schema::hasTable('spa_client_profiles')) {
            throw ValidationException::withMessages([
                'care' => 'Client formulas are not ready yet. Run the latest database migration.',
            ]);
        }
        $orgId = (int) $this->access->organizationId($request->user(), $request);
        $exists = Customer::query()
            ->where('organization_id', $orgId)
            ->where('customer_num', $customerNum)
            ->exists();
        abort_unless($exists, 404);
        $data = $request->validate([
            'formula' => ['nullable', 'string', 'max:4000'],
            'allergies' => ['nullable', 'string', 'max:2000'],
            'notes' => ['nullable', 'string', 'max:4000'],
            'patch_tested' => ['nullable', 'boolean'],
        ]);
        $profile = SpaClientProfile::query()->updateOrCreate(
            ['organization_id' => $orgId, 'customer_num' => $customerNum],
            [
                'formula' => $data['formula'] ?? null,
                'allergies' => $data['allergies'] ?? null,
                'notes' => $data['notes'] ?? null,
                'patch_tested_at' => filter_var($data['patch_tested'] ?? false, FILTER_VALIDATE_BOOLEAN) ? now() : null,
            ],
        );

        return response()->json(['data' => [
            'formula' => (string) ($profile->formula ?? ''),
            'allergies' => (string) ($profile->allergies ?? ''),
            'notes' => (string) ($profile->notes ?? ''),
            'patch_tested_at' => $profile->patch_tested_at?->toDateString(),
        ]]);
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
            'package_id' => ['nullable', 'integer'],
            'payments' => ['required', 'array', 'min:1'],
            'payments.*.method' => ['required', 'string', 'max:20'],
            'payments.*.amount' => ['required', 'numeric', 'min:0.01'],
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

        $pay = 0.0;
        $splits = [];
        foreach ($data['payments'] as $payment) {
            $amount = round((float) $payment['amount'], 2);
            $pay += $amount;
            $splits[] = [
                'method_code' => $this->methodCode((string) $payment['method']),
                'amount' => $amount,
            ];
        }
        if ($serverDue > 0 && abs($serverDue - $pay) > 0.05 && $pay > 0) {
            $scaled = [];
            $allocated = 0.0;
            foreach ($splits as $index => $split) {
                $isLast = $index === count($splits) - 1;
                $amount = $isLast
                    ? round($serverDue - $allocated, 2)
                    : round($serverDue * ($split['amount'] / $pay), 2);
                $allocated += $amount;
                $scaled[] = ['method_code' => $split['method_code'], 'amount' => $amount];
            }
            $splits = $scaled;
            $pay = $serverDue;
        }

        $salePayload = $this->invokeForm($request, CheckoutRequest::class, [
            'customer_num' => $data['customer_num'] ?? null,
            'customer_name_override' => $data['customer_name'] ?? null,
            'customer_phone' => $data['customer_phone'] ?? null,
            'sales_workspace' => 'centrix_as_mobile',
            'status' => 'completed',
            'pay_now' => round($pay, 2),
            'amount_tendered' => round($pay, 2),
            'till_amount_due' => round($pay, 2),
            'payment_method_code' => $splits[0]['method_code'],
            'payment_splits' => $splits,
        ], fn (CheckoutRequest $form) => app(CheckoutController::class)->fromCart($form, $cartId));

        $saleId = (int) ($salePayload['id'] ?? 0);
        $sale = $saleId > 0 ? Sale::query()->where('organization_id', $orgId)->find($saleId) : null;
        if ($sale) {
            $meta = is_array($sale->fulfillment_meta) ? $sale->fulfillment_meta : [];
            $meta['spa'] = [
                'source' => 'spa',
                'staff_id' => isset($data['staff_id']) ? (int) $data['staff_id'] : null,
                'tip' => $tip,
                'appointment_id' => isset($data['appointment_id']) ? (int) $data['appointment_id'] : null,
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
            'payment' => ['method' => strtolower($splits[0]['method_code']), 'parts' => $data['payments']],
            'lines' => $data['lines'],
        ]], 201);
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
            'unit_id' => $template?->unit_id,
            'vat_id' => $template?->vat_id,
            'subcategory_id' => $template?->subcategory_id,
            'created_by' => $userId > 0 ? $userId : null,
        ]);
    }

    /**
     * @param  class-string  $formClass
     * @param  array<string, mixed>  $payload
     */
    protected function invokeForm(Request $request, string $formClass, array $payload, callable $call): array
    {
        $sub = Request::create($request->path(), 'POST', $payload);
        $sub->headers->replace($request->headers->all());
        $sub->setUserResolver(fn () => $request->user());
        /** @var StoreCartRequest|CheckoutRequest $form */
        $form = $formClass::createFrom($sub);
        $form->setContainer(app())->setRedirector(app('redirect'));
        $form->validateResolved();
        $response = $call($form);
        $body = method_exists($response, 'getData') ? $response->getData(true) : [];

        return is_array($body) ? $body : [];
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
