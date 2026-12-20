<?php
namespace App\Http\Controllers\Api\V1;

use App\Models\Customer;
use App\Models\Sale;
use App\Services\Customers\CustomerNumberAllocator;
use App\Services\Customers\CustomerRoutePolicy;
use App\Services\Customers\CustomerUniquenessValidator;
use App\Services\Accounting\CustomerReceivablePaymentService;
use App\Services\Accounting\CustomerAccountCreditService;
use App\Services\Accounting\CustomerBalanceDiscountService;
use App\Services\Auth\UserAccessService;
use App\Services\Auth\UserMobileOrderScopeService;
use App\Services\Erp\ErpContext;
use App\Services\Auth\UserPermissionService;
use App\Services\Cache\OrganizationCache;
use App\Support\SqlLikeSearch;
use App\Support\TenantRouteRules;
use App\Support\UploadedImageProcessor;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Support\StoredPublicFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class CustomerController extends BaseResourceController
{
    public function __construct(
        protected CustomerUniquenessValidator $customerUniqueness,
        protected CustomerRoutePolicy $customerRoutePolicy,
        protected ErpContext $erp,
    ) {}

    protected function modelClass(): string
    {
        return Customer::class;
    }

    protected function routeKeyColumn(): string
    {
        return 'customer_num';
    }

    protected function findScopedModel(Request $request, string $id, ?string $nestedId = null): \Illuminate\Database\Eloquent\Model
    {
        $resourceId = $this->resolveResourceId($id, $nestedId);
        $query = $this->baseQuery($request)->where($this->routeKeyColumn(), $resourceId);
        if ($user = $request->user()) {
            app(UserMobileOrderScopeService::class)->applyOwnedCustomers($query, $user);
        }

        return $query->firstOrFail();
    }

    protected function sortableColumns(): array
    {
        return [
            'customer_num',
            'customer_name',
            'customer_type',
            'phone_number',
            'town',
            'credit_limit',
            'current_balance',
            'created_at',
        ];
    }

    public function index(Request $request)
    {
        $query = $this->baseQuery($request);

        $status = (string) $request->input('status', 'active');
        if ($status === 'inactive') {
            $query->onlyTrashed();
        } elseif ($status === 'all') {
            $query->withTrashed();
        }

        foreach ((array) $request->input('filter', []) as $col => $val) {
            if ($val === null || $val === '') {
                continue;
            }
            if (in_array($col, $this->filterableColumns(), true)) {
                $query->where($col, $val);
            }
        }

        if ($q = trim((string) $request->input('q', ''))) {
            SqlLikeSearch::applyCustomerSearch($query, $q);
        }

        if ($user = $request->user()) {
            app(UserMobileOrderScopeService::class)->applyOwnedCustomers($query, $user);
        }

        $perPage = min((int) $request->input('per_page', 25), 100);
        $this->applyListOrdering($request, $query, 'customer_num', 'desc');

        return response()->json($query->paginate($perPage));
    }

    /** GET /customers/summary */
    public function summary(Request $request)
    {
        $user = $request->user();
        $orgId = $this->access()->organizationId($user, $request);
        $ttl = max(60, min(300, (int) config('cache.hub_summary_ttl', 120)));
        $customerTypeFilter = trim((string) data_get($request->input('filter'), 'customer_type', ''));
        if ($customerTypeFilter !== '' && ! in_array($customerTypeFilter, ['debtor', 'route', 'regular'], true)) {
            $customerTypeFilter = '';
        }

        $build = function () use ($request, $user, $customerTypeFilter) {
            $query = $this->baseQuery($request)->whereNull('deleted_at');
            if ($user) {
                app(UserMobileOrderScopeService::class)->applyOwnedCustomers($query, $user);
            }
            if ($customerTypeFilter !== '') {
                $query->where('customer_type', $customerTypeFilter);
            }
            $now = now();

            $row = (clone $query)->selectRaw(
                'COUNT(*) AS active,
                 SUM(CASE WHEN MONTH(created_at) = ? AND YEAR(created_at) = ? THEN 1 ELSE 0 END) AS new_this_month,
                 SUM(CASE WHEN route_id IS NOT NULL THEN 1 ELSE 0 END) AS on_routes,
                 COALESCE(SUM(current_balance), 0) AS outstanding_balance',
                [$now->month, $now->year],
            )->first();

            return [
                'active' => (int) ($row->active ?? 0),
                'new_this_month' => (int) ($row->new_this_month ?? 0),
                'on_routes' => (int) ($row->on_routes ?? 0),
                'outstanding_balance' => (float) ($row->outstanding_balance ?? 0),
            ];
        };

        if ($orgId) {
            $branchKey = $this->access()->branchId($user)
                ?? ((string) data_get($request->input('filter'), 'branch_id', $request->input('branch_id', '')) ?: 'all');
            $typeKey = $customerTypeFilter !== '' ? $customerTypeFilter : 'all';

            return response()->json(
                OrganizationCache::remember(
                    $orgId,
                    'customers.summary:'.$branchKey.':'.$typeKey,
                    $ttl,
                    $build,
                ),
            );
        }

        return response()->json($build());
    }

    /** GET /customers/{customerNum}/sales — orders; line items optional via with_items=1 */
    public function sales(Request $request, string $customer)
    {
        $model = $this->findScopedModel($request, $customer);

        $query = Sale::query()
            ->where('customer_num', $model->customer_num)
            ->where('organization_id', $model->organization_id)
            ->whereNull('deleted_at')
            ->orderByDesc('id');

        if ($request->boolean('with_items')) {
            $query->with(['items.product']);
        }

        $perPage = min((int) $request->input('per_page', 20), 100);

        return response()->json($query->paginate($perPage));
    }

    public function storePayment(Request $request, string $customer)
    {
        $model = $this->findScopedModel($request, $customer);
        $data = $request->validate([
            'amount_paid' => 'required|numeric|min:0.01',
            'payment_method_id' => 'required|integer|exists:payment_methods,id',
            'customer_invoice_id' => 'nullable|integer',
            'reference_number' => 'nullable|string|max:100',
            'cheque_number' => 'nullable|string|max:45',
            'date_paid' => 'nullable|date|before_or_equal:today',
            'notes' => 'nullable|string|max:1000',
        ]);

        $result = app(CustomerReceivablePaymentService::class)->receive(
            $model,
            $request->user(),
            $data,
        );

        return response()->json([
            'payments' => $result['payments'],
            'amount_applied' => $result['amount_applied'],
            'customer' => $result['customer'],
        ], 201);
    }

    public function accountCredit(Request $request, string $customer)
    {
        $model = $this->findScopedModel($request, $customer);

        return response()->json([
            'customer_num' => (int) $model->customer_num,
            'available_credit_balance' => app(CustomerAccountCreditService::class)
                ->availableBalance((int) $model->organization_id, (int) $model->customer_num),
        ]);
    }

    public function store(Request $request)
    {
        $user = $request->user();
        $fields = array_values(array_filter(
            $this->fillableFields(),
            fn (string $field) => $field !== 'customer_num',
        ));
        $data = $this->normalizeCustomerPayload($request->validate(
            $this->customerRules($fields, request: $request),
        ));
        $gate = $this->erp->gateForUser($user);
        $data = $this->customerRoutePolicy->applyDistributionCustomerRules($data, $gate);
        $organizationId = (int) ($this->access()->organizationId($user, $request) ?? $data['organization_id'] ?? 0);
        $this->customerUniqueness->assertUnique(
            $organizationId,
            $data['phone_number'] ?? null,
            $data['additional_phone'] ?? null,
            $data['kra_pin'] ?? null,
        );

        $customer = DB::transaction(function () use ($data, $organizationId, $user) {
            if (empty($data['customer_num'])) {
                $data['customer_num'] = app(CustomerNumberAllocator::class)->nextForOrganization($organizationId);
            }

            $data['organization_id'] = $organizationId;
            if (empty($data['branch_id']) && $user?->branch_id) {
                $data['branch_id'] = (int) $user->branch_id;
            }
            $data['created_by'] = (int) $user->id;

            return Customer::create($data);
        });

        return response()->json($customer->fresh(), 201);
    }

    public function update(Request $request, string $id)
    {
        $customer = $this->findScopedModel($request, $id);
        $data = $this->normalizeCustomerPayload($request->validate(
            $this->customerRules($this->fillableFields(), partial: true, request: $request),
        ));
        unset($data['created_by']);
        $gate = $this->erp->gateForUser($request->user());
        $data = $this->customerRoutePolicy->applyDistributionCustomerRules($data, $gate, $customer);

        $this->customerUniqueness->assertUnique(
            (int) $customer->organization_id,
            $data['phone_number'] ?? $customer->phone_number,
            $data['additional_phone'] ?? $customer->additional_phone,
            $data['kra_pin'] ?? $customer->kra_pin,
            (int) $customer->customer_num,
        );

        $customer->update($data);

        return response()->json($customer->fresh());
    }

    public function applyBalanceDiscount(Request $request, string $customer)
    {
        $model = $this->findScopedModel($request, $customer);
        $data = $request->validate([
            'discount_amount' => 'required|numeric|min:0.01|max:9999999999.99',
            'amount_paid' => 'sometimes|numeric|min:0.01|max:9999999999.99',
            'payment_method_id' => 'required_with:amount_paid|integer|min:1',
            'reference_number' => 'nullable|string|max:100',
        ]);

        $paymentData = null;
        if (isset($data['amount_paid'])) {
            $user = $request->user();
            $gate = $this->erp->gateForUser($user);
            $permissions = app(UserPermissionService::class);
            $canCollectPayment = collect([
                'payments.manage',
                'accounting.manage',
                'sales.collect_payment.create',
            ])->contains(
                fn (string $permission) => $permissions->hasPermission($user, $permission, $gate),
            );
            $paymentModuleEnabled = collect(['payments', 'accounting', 'sales'])
                ->contains(fn (string $module) => $gate->enabled($module));
            abort_unless(
                $canCollectPayment && $paymentModuleEnabled,
                Response::HTTP_FORBIDDEN,
                'You do not have permission to record customer payments.',
            );

            $paymentData = [
                'amount_paid' => (float) $data['amount_paid'],
                'payment_method_id' => (int) $data['payment_method_id'],
                'reference_number' => $data['reference_number'] ?? null,
            ];
        }

        $result = app(CustomerBalanceDiscountService::class)->apply(
            $model,
            $request->user(),
            (float) $data['discount_amount'],
            $paymentData,
        );

        return response()->json([
            'customer' => $result['customer'],
            'adjustments' => $result['adjustments'],
            'payment' => $result['payment'],
        ], 201);
    }

    /** GET /customers/{customerNum}/shop-image/file — authenticated image bytes */
    public function shopImageFile(Request $request, string $customer)
    {
        $model = $this->findScopedModel($request, $customer);

        if (! StoredPublicFile::exists($model->shop_image)) {
            abort(Response::HTTP_NOT_FOUND);
        }

        return StoredPublicFile::response($model->shop_image, 'image/jpeg');
    }

    /** POST /customers/{customerNum}/shop-image — multipart shop photo */
    public function uploadShopImage(Request $request, string $customer)
    {
        $model = $this->findScopedModel($request, $customer);

        $request->validate([
            'image' => 'required|image|mimes:jpeg,jpg,png,webp|max:5120',
        ]);

        if ($model->shop_image) {
            Storage::disk('public')->delete($model->shop_image);
        }

        $stored = UploadedImageProcessor::forPhoto()->storePublicImage(
            $request->file('image'),
            \App\Support\OrganizationPublicStorage::path($model->organization_id ?? $request->user()?->organization_id, 'customers', (string) $model->customer_num),
        );

        $model->update(['shop_image' => $stored['path']]);

        return response()->json($model->fresh());
    }

    /** DELETE /customers/{customerNum}/shop-image */
    public function deleteShopImage(Request $request, string $customer)
    {
        $model = $this->findScopedModel($request, $customer);

        if ($model->shop_image) {
            Storage::disk('public')->delete($model->shop_image);
            $model->update(['shop_image' => null]);
        }

        return response()->json($model->fresh());
    }

    protected function customerRules(array $fields, bool $partial = false, ?Request $request = null): array
    {
        $prefix = $partial ? 'sometimes|' : '';

        $rules = [];
        foreach ($fields as $field) {
            if ($field === 'route_id') {
                continue;
            }
            $rules[$field] = $prefix.'nullable';
        }

        $rules['latitude'] = ($partial ? 'sometimes|' : '').'nullable|numeric|between:-90,90';
        $rules['longitude'] = ($partial ? 'sometimes|' : '').'nullable|numeric|between:-180,180';

        if (in_array('route_id', $fields, true)) {
            $orgId = $request
                ? (int) ($this->access()->organizationId($request->user(), $request) ?? 0)
                : 0;
            $rules['route_id'] = $partial
                ? array_merge(['sometimes'], TenantRouteRules::nullable($orgId ?: null))
                : TenantRouteRules::nullable($orgId ?: null);
        }

        return $rules;
    }

    protected function normalizeCustomerPayload(array $data): array
    {
        $latProvided = array_key_exists('latitude', $data);
        $lngProvided = array_key_exists('longitude', $data);

        if (! $latProvided && ! $lngProvided) {
            return $data;
        }

        $lat = $data['latitude'] ?? null;
        $lng = $data['longitude'] ?? null;
        $latSet = $lat !== null && $lat !== '';
        $lngSet = $lng !== null && $lng !== '';

        if ($latSet xor $lngSet) {
            throw ValidationException::withMessages([
                'latitude' => ['Latitude and longitude must both be provided together.'],
                'longitude' => ['Latitude and longitude must both be provided together.'],
            ]);
        }

        if (! $latSet) {
            $data['latitude'] = null;
            $data['longitude'] = null;
        } else {
            $data['latitude'] = round((float) $lat, 7);
            $data['longitude'] = round((float) $lng, 7);
        }

        return $data;
    }
}
