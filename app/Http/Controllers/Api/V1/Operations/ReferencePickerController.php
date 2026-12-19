<?php

namespace App\Http\Controllers\Api\V1\Operations;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\PaymentMethod;
use App\Models\RouteModel;
use App\Models\SubCategory;
use App\Models\Supplier;
use App\Models\Uom;
use App\Models\User;
use App\Models\Vat;
use App\Services\Auth\UserAccessService;
use App\Support\SalesReportUserScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * Org-scoped reference lists for form/report pickers.
 * Authenticated tenant users only — not gated by admin or catalogue view permissions.
 */
class ReferencePickerController extends Controller
{
    protected function organizationId(Request $request): int
    {
        $orgId = app(UserAccessService::class)->organizationId($request->user(), $request);
        abort_unless($orgId, 403);

        return (int) $orgId;
    }

    protected function perPage(Request $request, int $default = 200, int $max = 500): int
    {
        return min(max((int) $request->input('per_page', $default), 1), $max);
    }

    protected function applyLikeSearch(Builder $query, string $q, array $columns): void
    {
        $q = trim($q);
        if ($q === '' || $columns === []) {
            return;
        }

        $query->where(function ($inner) use ($columns, $q) {
            foreach ($columns as $index => $col) {
                if ($index === 0) {
                    $inner->where($col, 'like', "%{$q}%");
                } else {
                    $inner->orWhere($col, 'like', "%{$q}%");
                }
            }
        });
    }

    /** @param  Builder<User>  $query */
    protected function scopeUsersForPicker(Request $request, Builder $query): Builder
    {
        $access = app(UserAccessService::class);
        $user = $request->user();

        if ($access->isOrgWide($user)) {
            return $query;
        }

        $branchId = $access->branchId($user);
        if ($branchId === null) {
            return $query;
        }

        return $query->where(function ($inner) use ($branchId) {
            $inner->where('branch_id', $branchId)
                ->orWhere('access_scope', 'org');
        });
    }

    public function users(Request $request)
    {
        $orgId = $this->organizationId($request);

        $query = User::query()
            ->whereNull('deleted_at')
            ->where('organization_id', $orgId)
            ->orderBy('full_name');

        \App\Support\CentrixAgentServiceUser::excludeFromQuery($query);

        $query = $this->scopeUsersForPicker($request, $query);

        // Sales data / report seller pickers: create-order, POS, hotel POS, mobile sales.
        if ($request->boolean('sales_capable') || $request->input('for') === 'sales') {
            SalesReportUserScope::applySalesPickerUsers($query);
        } elseif (
            $request->boolean('active_only')
            || $request->boolean('is_active')
            || $request->input('for') === 'filter'
        ) {
            // Generic user filters (expenses, price history, etc.): active logins only.
            SalesReportUserScope::applyActivePickerUsers($query);
        }

        $this->applyLikeSearch($query, (string) $request->input('q', ''), ['full_name', 'username', 'email']);

        return response()->json($query->paginate($this->perPage($request)));
    }

    public function vats(Request $request)
    {
        $orgId = $this->organizationId($request);

        $query = Vat::query()
            ->where('organization_id', $orgId)
            ->orderBy('vat_name');
        $this->applyLikeSearch($query, (string) $request->input('q', ''), ['vat_name', 'vat_code']);

        return response()->json($query->paginate($this->perPage($request, 50, 200)));
    }

    public function categories(Request $request)
    {
        $orgId = $this->organizationId($request);

        $query = Category::query()
            ->where('organization_id', $orgId)
            ->orderBy('category_name');
        $this->applyLikeSearch($query, (string) $request->input('q', ''), ['category_name']);

        return response()->json(
            $query->paginate($this->perPage($request), ['id', 'category_name', 'organization_id']),
        );
    }

    public function subCategories(Request $request)
    {
        $orgId = $this->organizationId($request);

        $query = SubCategory::query()
            ->leftJoin('categories as c', function ($join) use ($orgId) {
                $join->on('c.id', '=', 'sub_categories.category_id')
                    ->where('c.organization_id', '=', $orgId);
            })
            ->where('sub_categories.organization_id', $orgId)
            ->orderBy('sub_categories.subcategory_name');
        $this->applyLikeSearch(
            $query,
            (string) $request->input('q', ''),
            ['sub_categories.subcategory_name', 'c.category_name'],
        );

        return response()->json(
            $query->paginate(
                $this->perPage($request, 500, 500),
                [
                    'sub_categories.id',
                    'sub_categories.category_id',
                    'sub_categories.subcategory_name',
                    'sub_categories.organization_id',
                    'c.category_name',
                ],
            ),
        );
    }

    public function uoms(Request $request)
    {
        $orgId = $this->organizationId($request);

        $query = Uom::query()
            ->where('organization_id', $orgId)
            ->whereNull('deleted_at')
            ->orderBy('full_name')
            ->orderBy('measure_name');
        $this->applyLikeSearch($query, (string) $request->input('q', ''), ['full_name', 'measure_name']);

        return response()->json($query->paginate($this->perPage($request, 500, 500)));
    }

    public function suppliers(Request $request)
    {
        $orgId = $this->organizationId($request);

        $query = Supplier::query()
            ->where('organization_id', $orgId)
            ->whereNull('deleted_at')
            ->orderBy('supplier_name');

        if ($request->filled('is_active') || $request->filled('filter.is_active')) {
            $active = $request->has('is_active')
                ? $request->boolean('is_active')
                : $request->boolean('filter.is_active');
            $query->where('is_active', $active);
        }

        $this->applyLikeSearch(
            $query,
            (string) $request->input('q', ''),
            ['supplier_name', 'supplier_code', 'contact_person', 'phone', 'email'],
        );

        if ($request->filled('ids')) {
            $ids = collect(explode(',', (string) $request->input('ids')))
                ->map(fn ($id) => (int) trim((string) $id))
                ->filter(fn (int $id) => $id > 0)
                ->unique()
                ->values()
                ->all();
            if ($ids === []) {
                $query->whereRaw('0 = 1');
            } else {
                $query->whereIn('id', $ids);
            }
        }

        // AS / mobile shop needs contact fields for supplier info without /suppliers/{id}.
        return response()->json(
            $query->paginate(
                $this->perPage($request),
                [
                    'id',
                    'supplier_code',
                    'supplier_name',
                    'contact_person',
                    'phone',
                    'alternate_phone',
                    'email',
                    'town',
                    'tax_pin',
                    'terms_of_payment',
                    'address',
                    'is_active',
                    'organization_id',
                ],
            ),
        );
    }

    public function routes(Request $request)
    {
        $orgId = $this->organizationId($request);
        $access = app(UserAccessService::class);
        $user = $request->user();

        $query = RouteModel::query()
            ->where('organization_id', $orgId)
            ->orderBy('route_name');

        if (! $access->isOrgWide($user)) {
            $access->scopeBranchIfLimitedOrShared($query, $user);
        }

        if ($request->filled('is_active') || $request->filled('filter.is_active')) {
            $active = $request->has('is_active')
                ? $request->boolean('is_active')
                : $request->boolean('filter.is_active');
            $query->where('is_active', $active);
        } else {
            $query->where('is_active', true);
        }

        $this->applyLikeSearch($query, (string) $request->input('q', ''), ['route_name', 'direction']);

        return response()->json(
            $query->paginate(
                $this->perPage($request, 50, 200),
                // route_markup_price is required by backoffice Create order / POS
                // route-order pricing (fetchRoutesCached → routeMarkupPerUnit).
                ['id', 'route_name', 'direction', 'route_markup_price', 'is_active', 'branch_id', 'organization_id'],
            ),
        );
    }

    public function paymentMethods(Request $request)
    {
        $orgId = $this->organizationId($request);
        $branchId = $this->paymentMethodBranchContext($request);

        // Centrix AS Mobile fallback when /payment-methods is forbidden — same
        // Recording payments filter as PaymentMethodController.
        if ($request->boolean('recording_payments') && $orgId > 0) {
            $gate = app(\App\Services\Erp\ErpContext::class)->gateForRequest($request);
            $methods = PaymentMethod::query()
                ->where('organization_id', $orgId)
                ->where(function ($query) {
                    $query->where('is_active', true)->orWhere('is_active', 1);
                })
                ->when($branchId !== null, fn ($query) => $query->forBranch($branchId))
                ->orderBy('method_name')
                ->get(['id', 'method_name', 'method_code', 'is_active', 'organization_id', 'branch_id']);

            $options = [
                'include_credit' => $request->boolean('include_credit', false),
                'mpesa_platform' => $gate->mpesaStkPlatformEnabled(),
                'equity_platform' => $gate->equityBankPlatformEnabled(),
            ];
            if ($branchId !== null) {
                $options['branch_id'] = $branchId;
            }
            $filtered = \App\Services\Sales\OrgPaymentMethodFilter::filter(
                $methods,
                $gate->moduleSettings('sales'),
                $options,
            );

            return response()->json([
                'data' => $filtered->values()->all(),
            ]);
        }

        $query = PaymentMethod::query()
            ->where('organization_id', $orgId)
            ->when($branchId !== null, fn ($query) => $query->forBranch($branchId))
            ->orderBy('method_name');

        if ($request->filled('is_active') || $request->filled('filter.is_active')) {
            $active = $request->has('is_active')
                ? $request->boolean('is_active')
                : $request->boolean('filter.is_active');
            $query->where('is_active', $active);
        } else {
            $query->where('is_active', true);
        }

        $this->applyLikeSearch($query, (string) $request->input('q', ''), ['method_name', 'method_code']);

        return response()->json(
            $query->paginate(
                $this->perPage($request, 50, 200),
                ['id', 'method_name', 'method_code', 'is_active', 'organization_id', 'branch_id'],
            ),
        );
    }

    private function paymentMethodBranchContext(Request $request): ?int
    {
        $user = $request->user();
        $access = app(UserAccessService::class);
        $assignedBranchId = $access->branchId($user);
        $requested = $request->input('branch_id');
        $requestedBranchId = $requested === null || $requested === '' ? null : (int) $requested;

        if ($assignedBranchId !== null) {
            if ($requestedBranchId !== null && $requestedBranchId !== $assignedBranchId) {
                abort(403, 'You can only view payment methods for your assigned branch.');
            }

            return $assignedBranchId;
        }

        if ($requestedBranchId !== null) {
            $access->assertBranchInOrganization($user, $requestedBranchId, $request);
        }

        return $requestedBranchId;
    }
}
