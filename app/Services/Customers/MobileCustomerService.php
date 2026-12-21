<?php

namespace App\Services\Customers;

use App\Models\Customer;
use App\Models\RouteModel;
use App\Models\User;
use App\Services\Auth\UserAccessService;
use App\Services\Auth\UserMobileOrderScopeService;
use App\Services\Erp\CapabilityGate;
use App\Support\SqlLikeSearch;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MobileCustomerService
{
    public function __construct(
        protected CustomerUniquenessValidator $uniqueness,
        protected UserMobileOrderScopeService $mobileScope,
        protected CustomerRoutePolicy $customerRoutePolicy,
        protected UserAccessService $access,
    ) {}

    public function list(User $user, array $filters): array
    {
        $perPage = min((int) ($filters['per_page'] ?? 40), 200);
        $page = max(1, (int) ($filters['page'] ?? 1));
        $term = trim((string) ($filters['q'] ?? ''));
        $routeId = isset($filters['route_id']) ? (int) $filters['route_id'] : null;

        // Customers only — no routes/users joins. Joins force MySQL to materialize the
        // full scoped set before LIMIT and make paginate()'s COUNT(*) expensive.
        $query = $this->scopedQuery($user, $routeId)
            ->select([
                'customers.customer_num',
                'customers.branch_id',
                'customers.customer_name',
                'customers.customer_type',
                'customers.phone_number',
                'customers.additional_phone',
                'customers.email',
                'customers.town',
                'customers.address',
                'customers.latitude',
                'customers.longitude',
                'customers.route_id',
                'customers.kra_pin',
                'customers.terms_of_payment',
                'customers.credit_limit',
                'customers.current_balance',
                'customers.discount_used_this_cycle',
                'customers.customer_status',
            ]);

        if ($term !== '') {
            SqlLikeSearch::applyCustomerSearch($query, $term);
        }

        // Peek one extra row instead of COUNT(*) — mobile only needs hasMore (last_page).
        $rows = $query
            ->orderBy('customers.customer_name')
            ->orderBy('customers.customer_num')
            ->forPage($page, $perPage + 1)
            ->get();

        $hasMore = $rows->count() > $perPage;
        if ($hasMore) {
            $rows = $rows->take($perPage)->values();
        }

        $routeNames = $this->routeNamesById(
            $rows->pluck('route_id')
                ->filter(fn ($id) => $id !== null && (int) $id > 0)
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values()
                ->all()
        );

        $data = $rows
            ->map(function ($row) use ($routeNames) {
                $row->route_name = $routeNames[(int) ($row->route_id ?? 0)] ?? null;
                $row->created_by_username = '';

                return $this->presentRow($row);
            })
            ->values()
            ->all();

        $count = count($data);

        return [
            'data' => $data,
            'meta' => [
                'current_page' => $page,
                'last_page' => $hasMore ? $page + 1 : $page,
                'per_page' => $perPage,
                // Lower-bound total (enough for clients that ignore total and use hasMore).
                'total' => (($page - 1) * $perPage) + $count + ($hasMore ? 1 : 0),
            ],
        ];
    }

    public function show(User $user, int $customerNum): array
    {
        $row = $this->scopedQuery($user)
            ->leftJoin('routes', 'customers.route_id', '=', 'routes.id')
            ->leftJoin('users', 'customers.created_by', '=', 'users.id')
            ->select([
                'customers.*',
                'routes.route_name',
                'users.username as created_by_username',
            ])
            ->where('customers.customer_num', $customerNum)
            ->firstOrFail();

        return $this->presentRow($row);
    }

    public function store(User $user, array $data): array
    {
        $payload = $this->normalizePayload($data);
        $assigned = $this->mobileScope->assignedRouteIds($user);
        if ($assigned !== []) {
            $payload['customer_type'] = 'route';
            if (count($assigned) === 1) {
                $payload['route_id'] = $assigned[0];
            }
        }
        if (array_key_exists('branch_id', $payload) && $payload['branch_id'] !== null) {
            $this->access->assertBranchInOrganization($user, (int) $payload['branch_id']);
            $this->access->assertBranchAccess($user, (int) $payload['branch_id']);
        }
        $this->mobileScope->assertCustomerPayload($user, $payload);
        $gate = app(CapabilityGate::class)->forOrganization($user->organization);
        $payload = $this->customerRoutePolicy->applyDistributionCustomerRules($payload, $gate);
        $this->uniqueness->assertUnique(
            (int) $user->organization_id,
            $payload['phone_number'] ?? null,
            $payload['additional_phone'] ?? null,
            $payload['kra_pin'] ?? null,
        );

        $customer = DB::transaction(function () use ($user, $payload) {
            $payload['customer_num'] = app(CustomerNumberAllocator::class)
                ->nextForOrganization((int) $user->organization_id);
            $payload['organization_id'] = (int) $user->organization_id;
            $payload['created_by'] = (int) $user->id;

            if (empty($payload['branch_id'])) {
                $payload['branch_id'] = (int) $user->branch_id;
            }

            return Customer::create($payload);
        });

        return $this->presentCustomerModel($customer, $user);
    }

    public function update(User $user, int $customerNum, array $data): array
    {
        $customer = $this->scopedQuery($user)
            ->where('customer_num', $customerNum)
            ->firstOrFail();

        $payload = $this->normalizePayload($data, partial: true);
        $assigned = $this->mobileScope->assignedRouteIds($user);
        if ($assigned !== []) {
            $payload['customer_type'] = 'route';
            if (count($assigned) === 1) {
                $payload['route_id'] = $assigned[0];
            } elseif (! array_key_exists('route_id', $payload) && $customer->route_id) {
                // Keep existing route when multi-locked and client omits route_id.
                $payload['route_id'] = (int) $customer->route_id;
            }
        }
        if (array_key_exists('branch_id', $payload) && $payload['branch_id'] !== null) {
            $this->access->assertBranchInOrganization($user, (int) $payload['branch_id']);
            $this->access->assertBranchAccess($user, (int) $payload['branch_id']);
        }
        $this->mobileScope->assertCustomerPayload($user, $payload, $customer);
        $gate = app(CapabilityGate::class)->forOrganization($user->organization);
        $payload = $this->customerRoutePolicy->applyDistributionCustomerRules($payload, $gate, $customer);
        $this->uniqueness->assertUnique(
            (int) $user->organization_id,
            $payload['phone_number'] ?? $customer->phone_number,
            $payload['additional_phone'] ?? $customer->additional_phone,
            $payload['kra_pin'] ?? $customer->kra_pin,
            (int) $customer->customer_num,
        );

        $customer->update($payload);

        return $this->show($user, (int) $customer->customer_num);
    }

    protected function scopedQuery(User $user, ?int $routeId = null)
    {
        $assigned = $this->mobileScope->assignedRouteIds($user);
        if ($routeId !== null && $routeId > 0) {
            if ($assigned === []) {
                $this->mobileScope->assertCartRouteId($user, $routeId);
            } elseif (! in_array($routeId, $assigned, true)) {
                // Locked users cannot bypass via query param — ignore and use allowlist.
                $routeId = null;
            }
        }

        // SoftDeletes already excludes deleted rows; keep explicit table-qualified
        // filter for joined queries (show/update) so the predicate stays unambiguous.
        $query = Customer::query()
            ->whereNull('customers.deleted_at');

        $this->mobileScope->applyCustomerScope($query, $user, $routeId);

        return $query;
    }

    /**
     * @param  list<int>  $routeIds
     * @return array<int, string>
     */
    protected function routeNamesById(array $routeIds): array
    {
        if ($routeIds === []) {
            return [];
        }

        return RouteModel::query()
            ->whereIn('id', $routeIds)
            ->pluck('route_name', 'id')
            ->map(fn ($name) => (string) $name)
            ->all();
    }

    /** @param array<string, mixed> $data */
    protected function normalizePayload(array $data, bool $partial = false): array
    {
        $allowed = [
            'branch_id',
            'customer_name',
            'customer_type',
            'phone_number',
            'additional_phone',
            'email',
            'town',
            'address',
            'latitude',
            'longitude',
            'route_id',
            'kra_pin',
            'terms_of_payment',
            'credit_limit',
        ];

        $payload = [];
        foreach ($allowed as $field) {
            if ($partial && ! array_key_exists($field, $data)) {
                continue;
            }
            if (array_key_exists($field, $data)) {
                $payload[$field] = $data[$field];
            }
        }

        if (array_key_exists('customer_name', $payload)) {
            $payload['customer_name'] = trim((string) $payload['customer_name']);
        }

        foreach (['phone_number', 'additional_phone', 'kra_pin', 'terms_of_payment', 'town', 'address', 'email'] as $field) {
            if (! array_key_exists($field, $payload)) {
                continue;
            }
            $value = trim((string) ($payload[$field] ?? ''));
            $payload[$field] = $value === '' ? null : $value;
        }

        if (array_key_exists('customer_type', $payload)) {
            $type = (string) $payload['customer_type'];
            if (! in_array($type, ['debtor', 'route', 'regular'], true)) {
                throw ValidationException::withMessages([
                    'customer_type' => ['Customer type must be debtor, route, or regular.'],
                ]);
            }
            if (in_array($type, ['debtor', 'regular'], true)) {
                $payload['route_id'] = null;
            }
            if ($type === 'route' && empty($payload['route_id'])) {
                throw ValidationException::withMessages([
                    'route_id' => ['Route is required for route customers.'],
                ]);
            }
        }

        if (array_key_exists('route_id', $payload) && $payload['route_id'] !== null) {
            $payload['route_id'] = (int) $payload['route_id'];
            if ($payload['route_id'] <= 0) {
                $payload['route_id'] = null;
            }
        }

        if (array_key_exists('branch_id', $payload) && $payload['branch_id'] !== null) {
            $payload['branch_id'] = (int) $payload['branch_id'];
            if ($payload['branch_id'] <= 0) {
                $payload['branch_id'] = null;
            }
        }

        if (array_key_exists('credit_limit', $payload)) {
            $payload['credit_limit'] = max(0, (float) ($payload['credit_limit'] ?? 0));
        }

        $latProvided = array_key_exists('latitude', $payload);
        $lngProvided = array_key_exists('longitude', $payload);
        if ($latProvided || $lngProvided) {
            $lat = $payload['latitude'] ?? null;
            $lng = $payload['longitude'] ?? null;
            $latSet = $lat !== null && $lat !== '';
            $lngSet = $lng !== null && $lng !== '';

            if ($latSet xor $lngSet) {
                throw ValidationException::withMessages([
                    'latitude' => ['Latitude and longitude must both be provided together.'],
                    'longitude' => ['Latitude and longitude must both be provided together.'],
                ]);
            }

            if (! $latSet) {
                $payload['latitude'] = null;
                $payload['longitude'] = null;
            } else {
                $payload['latitude'] = round((float) $lat, 7);
                $payload['longitude'] = round((float) $lng, 7);
            }
        }

        return $payload;
    }

    /** @return array<string, mixed> */
    protected function presentCustomerModel(Customer $customer, ?User $creator = null): array
    {
        $customer->loadMissing('route:id,route_name');

        return [
            'customer_num' => (int) $customer->customer_num,
            'branch_id' => $customer->branch_id !== null ? (int) $customer->branch_id : null,
            'customer_name' => (string) $customer->customer_name,
            'customer_type' => (string) ($customer->customer_type ?? 'debtor'),
            'phone_number' => $customer->phone_number,
            'additional_phone' => $customer->additional_phone,
            'email' => $customer->email,
            'town' => $customer->town,
            'address' => $customer->address,
            'latitude' => $customer->latitude !== null ? (float) $customer->latitude : null,
            'longitude' => $customer->longitude !== null ? (float) $customer->longitude : null,
            'has_location' => $customer->latitude !== null && $customer->longitude !== null,
            'route_id' => $customer->route_id !== null ? (int) $customer->route_id : null,
            'route_name' => $customer->route?->route_name,
            'kra_pin' => $customer->kra_pin,
            'terms_of_payment' => $customer->terms_of_payment,
            'credit_limit' => round((float) ($customer->credit_limit ?? 0), 2),
            'current_balance' => round((float) ($customer->current_balance ?? 0), 2),
            'discount_used_this_cycle' => (bool) ($customer->discount_used_this_cycle ?? false),
            'customer_status' => $customer->customer_status,
            'createdBy' => $creator?->username ?? '',
        ];
    }

    /** @return array<string, mixed> */
    protected function presentRow(object $row): array
    {
        return [
            'customer_num' => (int) $row->customer_num,
            'branch_id' => $row->branch_id !== null ? (int) $row->branch_id : null,
            'customer_name' => (string) $row->customer_name,
            'customer_type' => (string) ($row->customer_type ?? 'debtor'),
            'phone_number' => $row->phone_number,
            'additional_phone' => $row->additional_phone,
            'email' => $row->email,
            'town' => $row->town,
            'address' => $row->address,
            'latitude' => $row->latitude !== null ? (float) $row->latitude : null,
            'longitude' => $row->longitude !== null ? (float) $row->longitude : null,
            'has_location' => $row->latitude !== null && $row->longitude !== null,
            'route_id' => $row->route_id !== null ? (int) $row->route_id : null,
            'route_name' => $row->route_name,
            'kra_pin' => $row->kra_pin,
            'terms_of_payment' => $row->terms_of_payment,
            'credit_limit' => round((float) ($row->credit_limit ?? 0), 2),
            'current_balance' => round((float) ($row->current_balance ?? 0), 2),
            'discount_used_this_cycle' => (bool) ($row->discount_used_this_cycle ?? false),
            'customer_status' => $row->customer_status,
            'createdBy' => $row->created_by_username ?? '',
        ];
    }
}
