<?php

namespace App\Services\Mobile;

use App\Models\User;
use App\Services\Auth\UserLoginChannelService;
use App\Services\Auth\UserPermissionService;
use App\Services\Erp\BackofficeSections;
use App\Services\Erp\CapabilityGate;
use App\Services\Erp\IndustryRegistry;
use App\Services\Hospitality\HospitalityServices;
use App\Services\Sales\MobileFieldAttendanceService;
use App\Support\SanctumTokenResolver;

class MobileAppModuleAccessService
{
    /** @var array<string, string> */
    private const HOME_CARD_PERMISSION_CODES = [
        'products' => 'centrix_as_mobile.products_card.view',
        'suppliers' => 'centrix_as_mobile.suppliers_card.view',
        'orders' => 'centrix_as_mobile.orders_card.view',
        'queue' => 'centrix_as_mobile.queue_card.view',
        'staff' => 'centrix_as_mobile.staff_card.view',
        'staff_earnings' => 'centrix_as_mobile.staff_earnings_card.view',
        'staff_pay' => 'centrix_as_mobile.staff_pay_card.view',
        'debtors' => 'centrix_as_mobile.debtors_card.view',
        'sales' => 'centrix_as_mobile.sales_card.view',
        'end_of_day' => 'centrix_as_mobile.end_of_day_card.view',
        'stock' => 'centrix_as_mobile.stock_card.view',
        'purchases' => 'centrix_as_mobile.purchases_card.view',
        'receive_stock' => 'centrix_as_mobile.receive_stock_card.view',
        'reprint' => 'centrix_as_mobile.reprint_card.view',
        'returns' => 'centrix_as_mobile.returns_card.view',
        'expenses' => 'centrix_as_mobile.expenses_card.view',
        'reconciliation' => 'centrix_as_mobile.reconciliation_card.view',
        'stock_take' => 'centrix_as_mobile.stock_take_card.view',
        'customers' => 'centrix_as_mobile.customers_card.view',
        'reports' => 'centrix_as_mobile.reports_card.view',
        'repayment' => 'centrix_as_mobile.repayment_card.view',
        'intermediaries' => 'intermediary_stock.intermediaries_card.view',
        'my_intermediary_sales' => 'intermediary_stock.my_intermediary_sales_card.view',
        'expiring_products' => 'centrix_as_mobile.expiring_products_card.view',
        'deliveries' => 'centrix_as_mobile.deliveries_card.view',
        'settings' => 'centrix_as_mobile.settings_card.view',
    ];

    /** @var array<string, string> */
    private const HOME_CARD_ACTIONS = [
        'read' => 'view',
        'create' => 'create',
        'update' => 'edit',
        'delete' => 'delete',
    ];

    /** @var list<string> */
    public const HOME_MODULE_KEYS = [
        'menu_items',
        'vendors',
        'orders',
        'hotel_bar_pos',
        'kitchen_stock',
        'receiving',
        'past_checks',
        'expenses',
        'stock_count',
        'guests',
        'reports',
        'folio_pay',
    ];

    public function __construct(
        protected UserPermissionService $permissions,
        protected MobileFieldAttendanceService $fieldAttendance,
    ) {}

    /** @return array<string, mixed> */
    public function capabilitiesForUser(User $user, CapabilityGate $gate): array
    {
        $isAdmin = (bool) $user->is_admin;
        $industry = IndustryRegistry::industryForProfile(
            (string) $gate->organization()?->deployment_profile,
        );
        $supportsAsMobileSales = $industry !== 'driving';
        // CentrixAsMobile: explicit checkbox, active AS session (incl. hotel soft-allow login),
        // or org soft-allow eligibility — unlocks AS shop even when field sales.mobile is off.
        $asMobileChannel = $this->userHasCentrixAsMobileAccess($user, $gate);
        $salesOrgEnabled = $supportsAsMobileSales
            && ($gate->mobileSalesEnabled() || $asMobileChannel);
        $driverOrgEnabled = $gate->driverMobileEnabled();
        $driverAttendanceOrgEnabled = $gate->driverAttendanceEnabled();
        $fieldAttendanceOrgEnabled = $this->fieldAttendance->isEnabled($gate);

        // CentrixAsMobile login / soft-allow unlocks AS shop; Roles grant still works too.
        // Field sales app still uses sales.create / mobile_sales.*.
        $salesUserAllowed = $supportsAsMobileSales && ($isAdmin
            || $asMobileChannel
            || $this->permissions->hasPermission($user, 'centrix_as_mobile.app.access', $gate)
            || $this->permissions->hasPermission($user, 'sales.create', $gate)
            || $this->permissions->hasPermission($user, 'mobile_sales.orders.create', $gate));
        $driverUserAllowed = $isAdmin || $this->permissions->hasPermission($user, 'driver.mobile', $gate);

        $sales = $this->modulePayload(
            orgEnabled: $salesOrgEnabled,
            userAllowed: $salesUserAllowed,
            orgDisabledMessage: 'Mobile sales is not enabled for your organization. Contact your platform administrator.',
            userDisabledMessage: 'Enable CentrixAsMobile on Allowed login channels (or grant Centrix AS Mobile on the role).',
        );

        $driver = $this->modulePayload(
            orgEnabled: $driverOrgEnabled,
            userAllowed: $driverUserAllowed,
            orgDisabledMessage: 'The driver module is not enabled for your organization. Contact your platform administrator.',
            userDisabledMessage: 'Your account is not authorized for the driver module.',
        );

        if (! $isAdmin) {
            if (! $sales['accessible'] && ! $driver['accessible']) {
                $sales['disabled_message'] = $sales['disabled_message'] ?? $driver['disabled_message']
                    ?? 'Mobile access is limited to field sales and driver modules for your account.';
            }
        }

        $homeModules = $this->homeModulesForUser($user, $gate, $salesUserAllowed);

        return [
            'modules_locked' => ! $isAdmin,
            'mobile_orders_enabled' => $salesOrgEnabled,
            'driver_mobile_enabled' => $driverOrgEnabled,
            'driver_attendance_enabled' => $driverAttendanceOrgEnabled,
            'field_attendance_enabled' => $fieldAttendanceOrgEnabled,
            'industry' => $industry,
            'modules' => [
                'sales' => $sales,
                'driver' => $driver,
            ],
            // CentrixAsMobile home tiles — mirrors Platform Admin hotel/setup customization.
            'home_modules' => $homeModules,
            'home_cards' => $this->homeCardsForUser(
                $user,
                $gate,
                $homeModules,
                $sales,
                $industry === 'commerce',
                $industry === 'hospitality',
                $industry === 'spa',
                $this->permissions->directPermissionMapForUser($user, $gate),
            ),
        ];
    }

    /**
     * @param  array<string, array<string, mixed>>  $homeModules
     * @param  array<string, mixed>  $sales
     * @param  array<string, bool>  $permissionMap
     * @return array<string, array{org_enabled: bool, user_allowed: bool, accessible: bool, disabled_message: ?string}>
     */
    protected function homeCardsForUser(
        User $user,
        CapabilityGate $gate,
        array $homeModules,
        array $sales,
        bool $isCommerce,
        bool $isHospitality,
        bool $isSpa,
        array $permissionMap,
    ): array {
        $salesSettings = $gate->moduleSettings('sales');
        $configuredCards = is_array($salesSettings['as_mobile_home_cards'] ?? null)
            ? $salesSettings['as_mobile_home_cards']
            : [];
        $guestModule = $homeModules['guests'] ?? $this->modulePayload(
            orgEnabled: false,
            userAllowed: false,
            orgDisabledMessage: 'Customers are disabled for this organization.',
            userDisabledMessage: 'Your account is not authorized for CentrixAsMobile modules.',
        );
        $shopDebtorsEnabled = filter_var(
            $salesSettings['enable_shop_debtors'] ?? true,
            FILTER_VALIDATE_BOOLEAN,
        );
        $repayment = $isHospitality
            ? ($homeModules['folio_pay'] ?? $guestModule)
            : $this->modulePayload(
                orgEnabled: (bool) ($guestModule['org_enabled'] ?? false)
                    && $shopDebtorsEnabled,
                userAllowed: (bool) ($guestModule['user_allowed'] ?? false),
                orgDisabledMessage: ! $shopDebtorsEnabled
                    ? 'Customer repayments are disabled for this organization.'
                    : (string) ($guestModule['disabled_message'] ?? 'Customers are disabled for this organization.'),
                userDisabledMessage: 'Your account is not authorized for CentrixAsMobile modules.',
            );
        $debtors = $this->modulePayload(
            orgEnabled: (bool) ($sales['org_enabled'] ?? false) && $shopDebtorsEnabled,
            userAllowed: (bool) ($sales['user_allowed'] ?? false),
            orgDisabledMessage: ! $shopDebtorsEnabled
                ? 'Shop debtors are disabled for this organization.'
                : 'Sales are disabled for this organization.',
            userDisabledMessage: 'Your account is not authorized for CentrixAsMobile modules.',
        );
        $spaModule = $this->modulePayload(
            orgEnabled: $isSpa && $gate->enabled('spa'),
            userAllowed: true,
            orgDisabledMessage: 'Spa services are disabled for this organization.',
            userDisabledMessage: 'Your account is not authorized for CentrixAsMobile modules.',
        );
        $salesRepStockEnabled = filter_var(
            $salesSettings['sales_rep_stock_enabled'] ?? false,
            FILTER_VALIDATE_BOOLEAN,
        );
        $intermediaryEnabled = $isCommerce && $salesRepStockEnabled;
        $deliveriesModule = $this->modulePayload(
            orgEnabled: $salesRepStockEnabled && (bool) ($sales['org_enabled'] ?? false),
            userAllowed: (bool) ($sales['user_allowed'] ?? false),
            orgDisabledMessage: 'Deliveries are disabled for this organization.',
            userDisabledMessage: 'Your account is not authorized to view deliveries.',
        );
        $settingsModule = $this->modulePayload(
            orgEnabled: true,
            userAllowed: true,
            orgDisabledMessage: 'Settings are disabled for this organization.',
            userDisabledMessage: 'Your account is not authorized to view settings.',
        );
        $inventorySettings = $gate->moduleSettings('inventory');
        $expiringProductsEnabled = filter_var(
            $inventorySettings['enable_receive_batch_tracking'] ?? false,
            FILTER_VALIDATE_BOOLEAN,
        );
        $canManageIntermediaries = (bool) $user->is_admin
            || (bool) ($permissionMap['inventory.manage'] ?? false)
            || (
                (bool) ($permissionMap['intermediary_stock.intermediaries_card.view'] ?? false)
                && (bool) ($permissionMap['intermediary_stock.intermediaries_card.create'] ?? false)
                && (bool) ($permissionMap['intermediary_stock.intermediaries_card.edit'] ?? false)
            );
        $intermediariesModule = $this->modulePayload(
            orgEnabled: $intermediaryEnabled,
            userAllowed: $canManageIntermediaries && (bool) ($sales['user_allowed'] ?? false),
            orgDisabledMessage: $isCommerce
                ? 'Intermediary stock is disabled for this organization.'
                : 'Intermediary stock is available only for Commerce & Retail organizations.',
            userDisabledMessage: 'You need Intermediaries read, create, and update permissions.',
        );
        $myIntermediarySalesModule = $this->modulePayload(
            orgEnabled: $intermediaryEnabled,
            userAllowed: ! (bool) $user->is_admin && (bool) ($sales['user_allowed'] ?? false),
            orgDisabledMessage: $isCommerce
                ? 'Intermediary stock is disabled for this organization.'
                : 'Intermediary stock is available only for Commerce & Retail organizations.',
            userDisabledMessage: 'Your account is not authorized to view intermediary sales.',
        );
        $definitions = [
            'products' => [$isSpa ? $spaModule : ($homeModules['menu_items'] ?? []), 'Products'],
            'suppliers' => [$homeModules['vendors'] ?? [], 'Suppliers'],
            'orders' => [$isSpa ? $spaModule : ($homeModules['orders'] ?? []), 'Orders'],
            'debtors' => [$debtors, 'Debtors'],
            'sales' => [$sales, 'Sales'],
            'end_of_day' => [$homeModules['reports'] ?? [], 'End of day'],
            'stock' => [$homeModules['kitchen_stock'] ?? [], 'Stock'],
            'purchases' => [$homeModules['receiving'] ?? [], 'Purchases'],
            'receive_stock' => [$homeModules['receiving'] ?? [], 'Receive Stock'],
            'reprint' => [$homeModules['past_checks'] ?? [], 'Past sales'],
            'returns' => [$homeModules['past_checks'] ?? [], 'Returns'],
            'expenses' => [$homeModules['expenses'] ?? [], 'Expenses'],
            'reconciliation' => [$homeModules['stock_count'] ?? [], 'Stock reconciliation'],
            'stock_take' => [$homeModules['stock_count'] ?? [], 'Stock take'],
            'customers' => [$isSpa ? $spaModule : $guestModule, 'Customers'],
            'reports' => [$homeModules['reports'] ?? [], 'Reports'],
            'repayment' => [$repayment, 'Repayments'],
            'intermediaries' => [$intermediariesModule, 'Intermediaries'],
            'my_intermediary_sales' => [$myIntermediarySalesModule, 'My intermediary sales'],
            'deliveries' => [$deliveriesModule, 'Deliveries'],
            'settings' => [$settingsModule, 'Settings'],
            'expiring_products' => [
                $expiringProductsEnabled
                    ? ($homeModules['kitchen_stock'] ?? [])
                    : $this->modulePayload(
                        orgEnabled: false,
                        userAllowed: false,
                        orgDisabledMessage: 'Expiring product tracking is disabled for this organization.',
                        userDisabledMessage: 'Your account is not authorized to view expiring products.',
                    ),
                'Expiring products',
            ],
        ];
        if ($isSpa) {
            $definitions['queue'] = [$spaModule, 'Queue'];
            $definitions['staff'] = [$spaModule, 'Staff'];
            $definitions['staff_earnings'] = [$spaModule, 'Staff earnings'];
            $definitions['staff_pay'] = [$spaModule, 'Salary and commission'];
            $definitions['end_of_day'] = [$spaModule, 'End of day'];
            $definitions['reports'] = [$spaModule, 'Reports'];
            $definitions['reprint'] = [$spaModule, 'Past sales'];
            $definitions['sales'] = [$spaModule, 'Walk-in POS'];
        }

        $cards = [];
        foreach ($definitions as $key => [$module, $label]) {
            $module = is_array($module) ? $module : [];
            $setting = $configuredCards[$key] ?? true;
            $cardEnabled = filter_var($setting, FILTER_VALIDATE_BOOLEAN);
            $permissionCode = self::HOME_CARD_PERMISSION_CODES[$key];
            $orgEnabled = $cardEnabled && (bool) ($module['org_enabled'] ?? false);
            $cardPermissions = [];
            foreach (self::HOME_CARD_ACTIONS as $action => $permissionAction) {
                $code = str_replace('.view', ".{$permissionAction}", $permissionCode);
                $legacyPermission = match ($key) {
                    'deliveries' => (bool) ($permissionMap[
                        "centrix_as_mobile.reprint_card.{$permissionAction}"
                    ] ?? false),
                    'settings' => match ($action) {
                        'read' => ($permissionMap['admin.settings.view'] ?? false)
                            || ($permissionMap['admin.settings.edit'] ?? false),
                        'update' => (bool) ($permissionMap['admin.settings.edit'] ?? false),
                        default => false,
                    },
                    default => false,
                };
                $cardPermissions[$action] = $user->is_admin
                    || $user->is_super_admin
                    || ($permissionMap[$code] ?? false)
                    || MobileCardAccess::allows($this->permissions, $user, $key, $permissionAction, $gate)
                    || $legacyPermission;
            }

            $cards[$key] = [
                ...$this->modulePayload(
                    orgEnabled: $orgEnabled,
                    userAllowed: (bool) ($module['user_allowed'] ?? false)
                        && $cardPermissions['read'],
                    orgDisabledMessage: $cardEnabled
                        ? (string) ($module['disabled_message'] ?? "$label is not enabled for this organization.")
                        : "$label is disabled for this organization by Platform Admin.",
                    userDisabledMessage: "Your account is not authorized to view the $label card.",
                ),
                'permissions' => $cardPermissions,
            ];
        }

        return $cards;
    }

    /**
     * @return array<string, array{org_enabled: bool, user_allowed: bool, accessible: bool, disabled_message: ?string}>
     */
    public function homeModulesForUser(User $user, CapabilityGate $gate, ?bool $salesUserAllowed = null): array
    {
        if ($salesUserAllowed === null) {
            $isAdmin = (bool) $user->is_admin;
            $asMobileChannel = $this->userHasCentrixAsMobileAccess($user, $gate);
            $salesUserAllowed = $isAdmin
                || $asMobileChannel
                || $this->permissions->hasPermission($user, 'centrix_as_mobile.app.access', $gate)
                || $this->permissions->hasPermission($user, 'sales.create', $gate)
                || $this->permissions->hasPermission($user, 'mobile_sales.orders.create', $gate);
        }

        $org = $gate->organization();
        $sections = BackofficeSections::forOrganization($org);
        $services = HospitalityServices::forOrganization($org);
        $isHospitality = IndustryRegistry::isHospitality($org?->deployment_profile)
            || $gate->enabled('hospitality.bar_pos')
            || $gate->enabled('hospitality.backend');

        $barPos = $gate->enabled('hospitality.bar_pos');
        $hospitalityBackend = $gate->enabled('hospitality.backend');
        $hospitalityReports = $gate->enabled('hospitality.reports') || $hospitalityBackend;
        $inventory = $gate->enabled('inventory');
        $customersSuppliers = $gate->enabled('customers_suppliers') || $hospitalityBackend;

        $definitions = [
            'menu_items' => [
                'org' => ($sections['products'] ?? true)
                    && ($hospitalityBackend || $gate->enabled('sales.backend') || $inventory || $barPos),
                'off' => 'Menu / products are disabled for this organization in Platform setup.',
            ],
            'vendors' => [
                'org' => ($sections['suppliers'] ?? true) && $customersSuppliers,
                'off' => 'Vendors / suppliers are disabled for this organization in Platform setup.',
            ],
            'orders' => [
                'org' => $barPos
                    || (($sections['sales_orders'] ?? true) && ($gate->enabled('sales.backend') || $gate->enabled('sales.mobile'))),
                'off' => 'Orders are disabled for this organization in Platform setup.',
            ],
            'hotel_bar_pos' => [
                'org' => $isHospitality && $barPos,
                'off' => 'Hotel / Bar POS is disabled for this organization in Platform setup.',
            ],
            'kitchen_stock' => [
                'org' => $inventory && ($sections['inventory'] ?? true),
                'off' => 'Kitchen / bar stock is disabled for this organization in Platform setup.',
            ],
            'receiving' => [
                'org' => $inventory && ($sections['stock_movements'] ?? true),
                'off' => 'Receiving is disabled for this organization in Platform setup.',
            ],
            'past_checks' => [
                'org' => $gate->enabled('sales.backend')
                    || $gate->enabled('sales.mobile')
                    || $gate->enabled('sales.pos')
                    || $barPos,
                'off' => 'Past checks are disabled for this organization in Platform setup.',
            ],
            'expenses' => [
                'org' => ($sections['expenses'] ?? true)
                    && ($gate->enabled('accounting') || $hospitalityBackend || $gate->enabled('sales.backend')),
                'off' => 'Expenses are disabled for this organization in Platform setup.',
            ],
            'stock_count' => [
                'org' => $inventory && ($sections['inventory'] ?? true),
                'off' => 'Stock count is disabled for this organization in Platform setup.',
            ],
            'guests' => [
                'org' => ($sections['customers'] ?? true) && $customersSuppliers,
                'off' => 'Guests / customers are disabled for this organization in Platform setup.',
            ],
            'reports' => [
                'org' => ($sections['reports'] ?? true)
                    && ($hospitalityReports || $gate->enabled('sales.backend') || $gate->enabled('sales.mobile') || $barPos),
                'off' => 'Reports are disabled for this organization in Platform setup.',
            ],
            'folio_pay' => [
                'org' => $isHospitality
                    && ($barPos || $hospitalityBackend)
                    && (bool) ($services['folios'] ?? false),
                'off' => 'Folio pay is disabled for this organization in Platform hospitality services.',
            ],
        ];

        $out = [];
        foreach ($definitions as $key => $def) {
            $out[$key] = $this->modulePayload(
                orgEnabled: (bool) $def['org'],
                userAllowed: (bool) $salesUserAllowed,
                orgDisabledMessage: (string) $def['off'],
                userDisabledMessage: 'Your account is not authorized for CentrixAsMobile modules.',
            );
        }

        return $out;
    }

    /**
     * Map an API path (without api/v1/) to a CentrixAsMobile home module key.
     */
    public function homeModuleKeyForPath(string $path): ?string
    {
        $path = ltrim($path, '/');
        if (str_starts_with($path, 'api/v1/')) {
            $path = substr($path, 7);
        }

        return match (true) {
            str_starts_with($path, 'hospitality/pos'),
            str_starts_with($path, 'hospitality/floor-tables'),
            str_starts_with($path, 'hospitality/outlets') => 'hotel_bar_pos',
            str_starts_with($path, 'hospitality/checks') => 'past_checks',
            str_starts_with($path, 'hospitality/folios') => 'folio_pay',
            str_starts_with($path, 'hospitality/reports'),
            str_starts_with($path, 'reports/hospitality-') => 'reports',
            str_starts_with($path, 'stock-take-sessions'),
            str_starts_with($path, 'stock-take-lines'),
            str_starts_with($path, 'inventory/stock-take') => 'stock_count',
            str_starts_with($path, 'inventory/receive'),
            str_starts_with($path, 'stock-receipts') => 'receiving',
            str_starts_with($path, 'inventory/adjust'),
            $path === 'current-stock',
            str_starts_with($path, 'current-stock'),
            str_starts_with($path, 'inventory/availability') => 'kitchen_stock',
            str_starts_with($path, 'products'),
            str_starts_with($path, 'categories'),
            str_starts_with($path, 'sub-categories'),
            str_starts_with($path, 'uoms'),
            str_starts_with($path, 'vats'),
            str_starts_with($path, 'retail-package') => 'menu_items',
            str_starts_with($path, 'suppliers'),
            str_starts_with($path, 'supplier-payments'),
            str_starts_with($path, 'reference/suppliers') => 'vendors',
            str_starts_with($path, 'expenses'),
            str_starts_with($path, 'expense-groups') => 'expenses',
            str_starts_with($path, 'customers') => 'guests',
            $path === 'sales',
            str_starts_with($path, 'sales/orders'),
            str_starts_with($path, 'sales/carts') => 'orders',
            str_starts_with($path, 'reports/') => 'reports',
            default => null,
        };
    }

    public function homeModuleAccessibleFromCapabilities(array $mobileAppCapabilities, string $path): ?bool
    {
        $key = $this->homeModuleKeyForPath($path);
        if ($key === null) {
            return null;
        }

        $module = $mobileAppCapabilities['home_modules'][$key] ?? null;
        if (! is_array($module)) {
            return null;
        }

        return (bool) ($module['accessible'] ?? false);
    }

    public function hasAccessibleHomeCard(User $user, CapabilityGate $gate): bool
    {
        foreach ($this->capabilitiesForUser($user, $gate)['home_cards'] ?? [] as $card) {
            if (($card['accessible'] ?? false) === true) {
                return true;
            }
        }

        return false;
    }

    /**
     * True when the user may operate CentrixAsMobile APIs (path middleware + module gates).
     * Mirrors UserLoginChannelService::assertCanLogin soft-allow so hotel backoffice staff
     * who can sign in are not 403'd on every page afterward.
     */
    protected function userHasCentrixAsMobileAccess(User $user, CapabilityGate $gate): bool
    {
        try {
            $channels = app(UserLoginChannelService::class);

            if ($this->currentTokenChannel() === UserLoginChannelService::CENTRIX_AS_MOBILE) {
                return true;
            }

            $allowed = $channels->channelsFor($user);
            if (in_array(UserLoginChannelService::CENTRIX_AS_MOBILE, $allowed, true)) {
                return true;
            }

            // Legacy Field Mobile checkbox still unlocks AS (same as login remapping).
            if (in_array(UserLoginChannelService::MOBILE, $allowed, true)
                && in_array(UserLoginChannelService::CENTRIX_AS_MOBILE, $gate->allowedLoginChannels(), true)
            ) {
                return true;
            }

            // Hotel / shop soft-allow: org enables CentrixAsMobile + admin or web/POS channel.
            if (! in_array(UserLoginChannelService::CENTRIX_AS_MOBILE, $gate->allowedLoginChannels(), true)) {
                return false;
            }

            return (bool) $user->is_admin
                || array_intersect($allowed, [
                    UserLoginChannelService::BACKOFFICE,
                    UserLoginChannelService::POS,
                ]) !== [];
        } catch (\Throwable) {
            return false;
        }
    }

    protected function currentTokenChannel(): ?string
    {
        try {
            $token = SanctumTokenResolver::fromRequest(request());
            $channel = $token?->login_channel;

            return is_string($channel) && $channel !== '' ? strtolower($channel) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    public function assertSalesAccess(User $user, CapabilityGate $gate): void
    {
        $module = $this->capabilitiesForUser($user, $gate)['modules']['sales'];
        if (! ($module['accessible'] ?? false)) {
            abort(403, (string) ($module['disabled_message'] ?? 'Mobile sales is not available for your account.'));
        }
    }

    public function assertDriverAccess(User $user, CapabilityGate $gate): void
    {
        $module = $this->capabilitiesForUser($user, $gate)['modules']['driver'];
        if (! ($module['accessible'] ?? false)) {
            abort(403, (string) ($module['disabled_message'] ?? 'The driver module is not available for your account.'));
        }
    }

    /**
     * @return array{org_enabled: bool, user_allowed: bool, accessible: bool, disabled_message: ?string}
     */
    protected function modulePayload(
        bool $orgEnabled,
        bool $userAllowed,
        string $orgDisabledMessage,
        string $userDisabledMessage,
    ): array {
        $accessible = $orgEnabled && $userAllowed;
        $disabledMessage = null;

        if (! $orgEnabled) {
            $disabledMessage = $orgDisabledMessage;
        } elseif (! $userAllowed) {
            $disabledMessage = $userDisabledMessage;
        }

        return [
            'org_enabled' => $orgEnabled,
            'user_allowed' => $userAllowed,
            'accessible' => $accessible,
            'disabled_message' => $disabledMessage,
        ];
    }
}
