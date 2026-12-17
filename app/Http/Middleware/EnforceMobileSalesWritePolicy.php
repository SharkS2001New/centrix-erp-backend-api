<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Auth\UserLoginChannelService;
use App\Services\Auth\UserPermissionService;
use App\Services\Erp\ErpContext;
use App\Services\Mobile\MobileCardAccess;
use App\Services\Erp\IndustryRegistry;
use App\Support\SanctumTokenResolver;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnforceMobileSalesWritePolicy
{
    /** @var array<string, string> */
    private const CARD_PERMISSION_CODES = [
        'intermediaries' => 'intermediary_stock.intermediaries_card.view',
        'my_intermediary_sales' => 'intermediary_stock.my_intermediary_sales_card.view',
        'expiring_products' => 'centrix_as_mobile.expiring_products_card.view',
        'deliveries' => 'centrix_as_mobile.deliveries_card.view',
    ];

    public function __construct(
        protected UserPermissionService $permissions,
        protected ErpContext $erpContext,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $this->mobileSalesUser($request);
        if (! $user) {
            return $next($request);
        }

        if ($this->isPersonalMutation($request)) {
            return $next($request);
        }

        $path = $this->apiPath($request);
        $cards = $this->cardForPath($path, $request, $user);
        $industry = IndustryRegistry::industryForProfile(
            (string) $user->organization?->deployment_profile,
        );
        if (
            ($industry === 'driving' && $cards !== null)
            || (str_starts_with($path, 'spa/') && $industry !== 'spa')
            || (
                str_starts_with($path, 'sales/rep-stock-allocations')
                && $industry !== 'commerce'
            )
        ) {
            return $this->deniedResponse();
        }

        if ($cards === null) {
            if (str_starts_with($path, 'spa/')) {
                return $this->deniedResponse();
            }

            if ($this->isSafeMethod($request)) {
                return $next($request);
            }

            return $this->deniedResponse();
        }

        $action = $this->actionForRequest($request, $path);
        $permissionAction = match ($action) {
            'read' => 'view',
            'update' => 'edit',
            default => $action,
        };
        $organization = $user->organization;
        $gate = $organization
            ? $this->erpContext->gateForOrganization($organization)
            : null;

        $allowedCard = null;
        foreach ($cards as $card) {
            if ($this->cardAllows($user, $card, $permissionAction, $gate)) {
                $allowedCard = $card;
                break;
            }
        }

        if ($allowedCard === null) {
            return $this->deniedResponse($cards[0] ?? null, $action);
        }

        $request->attributes->set('centrix_as_mobile_card_user_id', (int) $user->getKey());
        try {
            return $next($request);
        } finally {
            $request->attributes->remove('centrix_as_mobile_card_user_id');
        }
    }

    protected function mobileSalesUser(Request $request): ?User
    {
        $token = SanctumTokenResolver::fromRequest($request);
        $user = $token?->tokenable;

        if (
            ! $user instanceof User
            || $user->is_admin
            || $user->is_super_admin
            || $token->login_channel !== UserLoginChannelService::CENTRIX_AS_MOBILE
            || ! $user->organization
        ) {
            return null;
        }

        $gate = $this->erpContext->gateForOrganization($user->organization);
        if ($this->permissions->hasPermission($user, 'admin.manage', $gate)) {
            return null;
        }
        $path = $this->apiPath($request);
        $cards = $this->cardForPath($path, $request, $user);
        $hasCardPermission = false;
        foreach ($cards ?? [] as $card) {
            $viewPermission = self::CARD_PERMISSION_CODES[$card]
                ?? "centrix_as_mobile.{$card}_card.view";
            foreach (['view', 'create', 'edit', 'delete'] as $action) {
                $permission = str_replace('.view', ".{$action}", $viewPermission);
                if ($this->permissions->hasPermission($user, $permission, $gate)) {
                    $hasCardPermission = true;
                    break 2;
                }
            }
        }

        $isMobileSalesUser = $this->permissions->hasPermission($user, 'sales.create', $gate)
            || $this->permissions->hasPermission($user, 'mobile_sales.orders.create', $gate)
            || $this->permissions->hasPermission($user, 'sales.orders.create', $gate)
            || $this->permissions->hasPermission($user, 'centrix_as_mobile.app.access', $gate)
            || $hasCardPermission;

        return $isMobileSalesUser ? $user : null;
    }

    protected function isPersonalMutation(Request $request): bool
    {
        $path = $this->apiPath($request);

        return str_starts_with($path, 'auth/')
            || in_array($path, [
                'notifications/read-all',
                'notifications/clear-all',
                'device-tokens',
                'mobile/device-tokens',
                'system-issue-reports',
            ], true)
            || preg_match('#^notifications/[^/]+/(?:read|dismiss)$#', $path) === 1
            || preg_match('#^whats-new/[^/]+/dismiss$#', $path) === 1;
    }

    protected function isSafeMethod(Request $request): bool
    {
        return in_array(strtoupper($request->method()), ['GET', 'HEAD', 'OPTIONS'], true);
    }

    protected function actionForRequest(Request $request, string $path): string
    {
        if (
            $this->isSafeMethod($request)
            && (
                $path === 'inventory/branch-transfer/branches'
                || ($path === 'products' && $request->boolean('for_branch_transfer'))
            )
        ) {
            return 'create';
        }

        if (
            preg_match('#^inventory/stock-take/[^/]+/(?:initialize|save-counts|serial-variances|resolve-missing-serials|complete)$#', $path) === 1
            || preg_match('#^sales/rep-stock-allocations/(?:transfer|serialized-release|[^/]+/release)$#', $path) === 1
            || preg_match('#^sales/delivery-orders/[^/]+/process$#', $path) === 1
            || $path === 'inventory/adjust'
            || preg_match('#^pos/sessions/[^/]+/(?:add-float|close)$#', $path) === 1
            || preg_match('#^hospitality/pos/checks/[^/]+/(?:guest|table|hold|resume|settle)(?:/|$)#', $path) === 1
            || preg_match('#^products/[^/]+/image(?:/|$)#', $path) === 1
        ) {
            return 'update';
        }

        return match (strtoupper($request->method())) {
            'GET', 'HEAD', 'OPTIONS' => 'read',
            'POST' => 'create',
            'PUT', 'PATCH' => 'update',
            'DELETE' => 'delete',
            default => 'update',
        };
    }

    protected function apiPath(Request $request): string
    {
        $path = ltrim($request->path(), '/');

        return str_starts_with($path, 'api/v1/')
            ? substr($path, 7)
            : $path;
    }

    protected function cardForPath(string $path, Request $request, User $user): ?array
    {
        if ($path === 'branches' && $this->isSafeMethod($request)) {
            return ['administration', 'products'];
        }

        if ($path === 'sales/import-batch') {
            return ['sales'];
        }

        if ($path === 'erp/settings/sales') {
            return $this->isSafeMethod($request) ? null : ['settings'];
        }

        if ($this->hasPrefix($path, ['payment-methods'])) {
            return $this->isSafeMethod($request) ? null : ['settings'];
        }

        if (preg_match('#^sales/delivery-orders(?:/|$)#', $path) === 1) {
            return ['deliveries', 'reprint'];
        }

        if ($path === 'sales/rep-stock-allocations/pos-balances' && $this->isSafeMethod($request)) {
            return ['sales'];
        }

        if (preg_match('#^sales/rep-stock-allocations(?:/|$)#', $path) === 1) {
            if (
                $path === 'sales/rep-stock-allocations/serialized'
                && $this->isSafeMethod($request)
                && (int) $request->query('user_id') === (int) $user->getKey()
            ) {
                return ['my_intermediary_sales', 'intermediaries'];
            }

            $isOwnStatement = $this->isSafeMethod($request)
                && in_array($path, [
                    'sales/rep-stock-allocations/settlement-summary',
                    'sales/rep-stock-allocations/statement',
                    'sales/rep-stock-allocations/balances',
                    'sales/rep-stock-allocations/movements',
                    'sales/rep-stock-allocations/remittances',
                ], true)
                && (int) $request->query('user_id') === (int) $user->getKey();

            // Anyone who can sell may see their own gain and balance on the home card.
            if ($isOwnStatement && $path === 'sales/rep-stock-allocations/settlement-summary') {
                return ['my_intermediary_sales', 'sales', 'end_of_day'];
            }

            if (! $isOwnStatement) {
                return ['intermediaries'];
            }

            return ['my_intermediary_sales'];
        }

        if (preg_match('#^inventory/expiring-batches(?:/|$)#', $path) === 1) {
            return ['expiring_products'];
        }

        if (str_starts_with($path, 'spa/')) {
            $cards = match (true) {
                preg_match('#^spa/services(?:/|$)#', $path) === 1 => ['products'],
                preg_match('#^spa/resources(?:/|$)#', $path) === 1,
                preg_match('#^spa/staff(?:/|$)#', $path) === 1 => ['staff'],
                preg_match('#^spa/appointments(?:/|$)#', $path) === 1 => ['orders'],
                preg_match('#^spa/queue(?:/|$)#', $path) === 1 => ['queue'],
                preg_match('#^spa/checkout(?:/|$)#', $path) === 1 => ['sales'],
                preg_match('#^spa/payroll(?:/|$)#', $path) === 1 => ['staff_pay'],
                preg_match('#^spa/service-report(?:/|$)#', $path) === 1,
                preg_match('#^spa/end-of-day(?:/|$)#', $path) === 1 => ['reports', 'end_of_day'],
                default => null,
            };

            return $cards;
        }

        if (
            preg_match('#^mobile/orders/[^/]+/returns(?:/|$)#', $path) === 1
            || preg_match('#^sales/[^/]+/returns(?:/|$)#', $path) === 1
            || $this->hasPrefix($path, ['returns', 'sales/returns'])
        ) {
            return ['returns'];
        }

        if (
            preg_match('#^customers/[^/]+/payments(?:/|$)#', $path) === 1
            || in_array($path, ['customer-invoice-payments'], true)
        ) {
            return ['repayment'];
        }

        if (
            preg_match('#^(?:sales/(?:carts|order-numbers)(?:/|$)|orders(?:/|$)|mobile/orders(?:/|$))#', $path) === 1
        ) {
            return ['orders'];
        }

        if (
            preg_match('#^(?:sales/[^/]+/payments(?:/|$)|sale-payments(?:/|$))#', $path) === 1
        ) {
            return ['reprint'];
        }

        if (preg_match('#^pos/sessions/[^/]+/expenses(?:/|$)#', $path) === 1) {
            return ['expenses'];
        }

        if (
            preg_match('#^(?:pos/sessions(?:/|$)|tills(?:/|$)|hospitality/pos/checks(?:/|$))#', $path) === 1
        ) {
            return ['sales'];
        }

        if (preg_match('#^products/[^/]+/(?:stock|reconcile)(?:/|$)#', $path) === 1) {
            return ['stock'];
        }

        if (preg_match('#^suppliers/[^/]+/payments(?:/|$)#', $path) === 1) {
            return ['purchases'];
        }

        // POS product listing bypasses products card permission check when for_pos is set
        if (
            $path === 'products'
            && $this->isSafeMethod($request)
            && $request->boolean('for_branch_transfer')
        ) {
            return ['stock'];
        }

        if ($path === 'products' && $this->isSafeMethod($request) && $request->query('for_pos')) {
            return null;
        }

        if ($this->hasPrefix($path, [
            'products',
            'categories',
            'uoms',
            'retail-package-settings',
            'serialized-inventory',
            'product-styles',
            'product-sizes',
        ])) {
            return ['products'];
        }
        if ($this->hasPrefix($path, ['suppliers', 'reference/suppliers'])) {
            return ['suppliers'];
        }
        if ($this->hasPrefix($path, ['vats', 'sub-categories'])) {
            return ['products'];
        }
        if ($this->hasPrefix($path, ['routes'])) {
            return ['deliveries'];
        }
        if ($this->hasPrefix($path, ['employees'])) {
            return ['staff'];
        }
        if ($this->hasPrefix($path, ['customers', 'mobile/customers'])) {
            return ['customers'];
        }
        if ($this->hasPrefix($path, ['shop-debtors'])) {
            return ['debtors'];
        }
        if ($this->hasPrefix($path, ['expenses'])) {
            return ['expenses'];
        }
        if ($this->hasPrefix($path, [
            'purchase-orders',
            'purchases',
            'purchase-invoices',
            'supplier-payments',
            'supplier-credit-notes',
            'supplier-returns',
        ])) {
            return ['purchases'];
        }
        if ($this->hasPrefix($path, [
            'stock-receipts',
            'receipts',
            'inventory/receive',
            'inventory/receipts',
        ])) {
            return ['receive_stock'];
        }
        if ($this->hasPrefix($path, [
            'stock-takes',
            'stock-take',
            'stock-take-sessions',
            'stock-take-lines',
            'inventory/stock-take',
        ])) {
            return ['stock_take'];
        }
        if ($this->hasPrefix($path, [
            'stock',
            'inventory/stock',
            'inventory/adjust',
            'inventory/movements',
            'inventory/transfers',
            'inventory/branch-transfers',
            'inventory/branch-transfer',
            'inventory/damages',
        ])) {
            return ['stock'];
        }
        if ($this->hasPrefix($path, ['returns', 'sales/returns'])) {
            return ['returns'];
        }
        if ($this->hasPrefix($path, ['reports', 'end-of-day'])) {
            return ['reports'];
        }
        if ($this->hasPrefix($path, ['kra'])) {
            return ['sales'];
        }
        if ($this->hasPrefix($path, ['sales'])) {
            return $path === 'sales' && strtoupper($request->method()) !== 'GET'
                ? ['sales']
                : ['reprint'];
        }
        if ($this->hasPrefix($path, ['spa', 'appointments'])) {
            return ['orders'];
        }
        if ($this->hasPrefix($path, ['payroll'])) {
            return ['staff_pay'];
        }
        if ($this->hasPrefix($path, ['branches', 'users', 'roles'])) {
            return ['administration'];
        }

        return null;
    }

    /**
     * @param  list<string>  $prefixes
     */
    protected function hasPrefix(string $path, array $prefixes): bool
    {
        foreach ($prefixes as $prefix) {
            if ($path === $prefix || str_starts_with($path, $prefix.'/')) {
                return true;
            }
        }

        return false;
    }

    protected function cardAllows(User $user, string $card, string $permissionAction, $gate): bool
    {
        return MobileCardAccess::allows($this->permissions, $user, $card, $permissionAction, $gate);
    }

    protected function deniedResponse(?string $card = null, ?string $action = null): Response
    {
        return response()->json([
            'message' => $card && $action
                ? "Your role does not have the {$action} permission for the {$card} card."
                : 'Your role does not have a mobile card permission for this action.',
            'code' => 'mobile_card_permission_required',
            'card' => $card,
            'action' => $action,
        ], Response::HTTP_FORBIDDEN);
    }
}
