<?php

namespace App\Services\Erp;

use App\Models\Organization;
use App\Models\Product;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\Ai\AiSettingsResolver;
use App\Services\Catalog\ProductCatalogScopeService;
use App\Services\Erp\GeneralSettingsResolver;
use App\Services\Erp\ModuleRegistry;
use App\Services\Mpesa\MpesaSettingsResolver;
use App\Services\Sales\MobileCheckoutSettings;
use App\Services\Sales\MobileProductListSettings;

class CapabilityGate
{
    public function __construct(
        protected ?Organization $organization = null,
    ) {}

    protected bool $packageResolved = false;

    /** @var array{modules: list<string>, features: array<string, list<string>>}|null */
    protected ?array $packageCache = null;

    /** @var array<string, bool>|null */
    protected ?array $resolvedModuleMapCache = null;

    /** @var array<string, bool>|null */
    protected ?array $allModulesCache = null;

    public function organization(): ?Organization
    {
        return $this->organization;
    }

    public function serializedInventoryEnabled(): bool
    {
        if (
            ! $this->organization
            || IndustryRegistry::industryForProfile((string) $this->organization->deployment_profile) !== 'commerce'
        ) {
            return false;
        }

        $customSales = $this->organization->module_settings['sales'] ?? [];
        if (is_array($customSales) && array_key_exists('serialized_inventory_enabled', $customSales)) {
            return filter_var($customSales['serialized_inventory_enabled'], FILTER_VALIDATE_BOOLEAN);
        }

        return Product::withTrashed()
            ->where('organization_id', $this->organization->id)
            ->where('track_imei', true)
            ->exists();
    }

    public function forOrganization(Organization $organization): self
    {
        return new self($organization);
    }

    public function enabled(string $moduleKey): bool
    {
        if (! $this->organization) {
            return false;
        }

        // Package inclusion is a default only; explicit platform application choices win.
        $decision = $this->packageDecision($moduleKey);
        if ($decision === true && ! $this->hasExplicitModuleMap()) {
            return true;
        }

        if ($this->spaIncludesModule($moduleKey)) {
            return true;
        }

        if (str_ends_with($moduleKey, '.reports')) {
            return $this->reportModuleEnabled($moduleKey);
        }

        if (! $this->selfEnabled($moduleKey)) {
            return false;
        }

        $parent = ModuleRegistry::parentKey($moduleKey);
        if ($parent !== null && $parent !== $moduleKey) {
            return $this->enabled($parent);
        }

        return true;
    }

    protected function spaIncludesModule(string $moduleKey): bool
    {
        if (! $this->organization) {
            return false;
        }

        $profile = (string) ($this->organization->deployment_profile ?? 'wholesale_retail');
        if (IndustryRegistry::industryForProfile($profile) !== 'spa' || ! $this->selfEnabled('spa')) {
            return false;
        }

        return $moduleKey === 'admin'
            || $moduleKey === 'customers_suppliers'
            || $moduleKey === 'hr_payroll'
            || str_starts_with($moduleKey, 'hr_payroll.');
    }

    /**
     * Report bundles inherit from their parent domain unless the org explicitly
     * disabled the reports submodule in enabled_modules.
     */
    public function reportModuleEnabled(string $moduleKey): bool
    {
        if (! $this->organization) {
            return false;
        }

        if ($this->selfEnabled($moduleKey)) {
            return $this->parentDomainEnabled($moduleKey);
        }

        if (! str_ends_with($moduleKey, '.reports')) {
            return false;
        }

        $parent = ModuleRegistry::parentKey($moduleKey);
        if ($parent === null || ! $this->selfEnabled($parent)) {
            return false;
        }

        $overrides = $this->organizationModuleOverrides();
        if (array_key_exists($moduleKey, $overrides)) {
            return (bool) $overrides[$moduleKey];
        }

        return true;
    }

    protected function parentDomainEnabled(string $moduleKey): bool
    {
        $parent = ModuleRegistry::parentKey($moduleKey);
        if ($parent === null || $parent === $moduleKey) {
            return true;
        }

        return $this->selfEnabled($parent);
    }

    /** @return array<string, bool> */
    protected function organizationModuleOverrides(): array
    {
        if (! $this->organization) {
            return [];
        }

        $overrides = ModuleRegistry::expandLegacyModules(
            is_array($this->organization->enabled_modules) ? $this->organization->enabled_modules : [],
        );

        return $this->compactDenseModuleOverrides($overrides);
    }

    /**
     * Legacy org records stored every module key as false/true. Drop inherited false
     * flags so report bundles follow their parent domain unless a sparse map explicitly
     * disabled them.
     *
     * @param  array<string, bool>  $overrides
     * @return array<string, bool>
     */
    protected function compactDenseModuleOverrides(array $overrides): array
    {
        if ($overrides === []) {
            return [];
        }

        $isSparseMap = count($overrides) < (int) (count(ModuleRegistry::keys()) / 2);
        if ($isSparseMap) {
            return $overrides;
        }

        $compact = [];
        foreach ($overrides as $key => $value) {
            if ($value) {
                $compact[$key] = true;
            }
        }

        return $compact;
    }

    public function selfEnabled(string $moduleKey): bool
    {
        if (! $this->organization) {
            return false;
        }

        return (bool) ($this->resolvedModuleMap()[$moduleKey] ?? false);
    }

    /** @return array<string, bool> */
    protected function resolvedModuleMap(): array
    {
        if ($this->resolvedModuleMapCache !== null) {
            return $this->resolvedModuleMapCache;
        }

        if (! $this->organization) {
            return $this->resolvedModuleMapCache = [];
        }

        $profile = $this->organization->deployment_profile ?? 'wholesale_retail';
        $profileModules = config("erp.profiles.{$profile}.modules", []);
        $overrides = $this->organizationModuleOverrides();

        // When the org has an explicit enabled_modules map (sparse "on" keys from
        // Applications / provisioning), that map is the full source of truth.
        // Merging the deployment profile afterwards re-enabled unchecked apps
        // because false flags are not stored in the sparse map.
        $merged = $this->hasExplicitModuleMap()
            ? $overrides
            : $profileModules;

        $cascaded = ModuleRegistry::cascade(ModuleRegistry::sanitizeModuleMap($merged));

        foreach (ModuleRegistry::domainRoots() as $domain) {
            if (! ($cascaded[$domain] ?? false)) {
                continue;
            }

            foreach (ModuleRegistry::descendantKeys($domain) as $child) {
                if (! str_ends_with($child, '.reports') && ! str_ends_with($child, '.dashboard')) {
                    continue;
                }

                if (array_key_exists($child, $overrides)) {
                    continue;
                }

                $cascaded[$child] = true;
            }
        }

        return $this->resolvedModuleMapCache = $cascaded;
    }

    protected function hasExplicitModuleMap(): bool
    {
        return is_array($this->organization?->enabled_modules)
            && $this->organization->enabled_modules !== [];
    }

    public function serviceSalesEnabled(): bool
    {
        $salesSettings = $this->organization?->module_settings['sales'] ?? [];
        if (is_array($salesSettings) && array_key_exists('service_sales_enabled', $salesSettings)) {
            return filter_var($salesSettings['service_sales_enabled'], FILTER_VALIDATE_BOOLEAN);
        }

        return false;
    }

    public function casualEarningsEnabled(): bool
    {
        if (! $this->serviceSalesEnabled()) {
            return false;
        }

        $salesSettings = $this->organization?->module_settings['sales'] ?? [];
        if (is_array($salesSettings) && array_key_exists('casual_earnings_enabled', $salesSettings)) {
            return filter_var($salesSettings['casual_earnings_enabled'], FILTER_VALIDATE_BOOLEAN);
        }

        return true;
    }

    /** @return array<string, bool> */
    public function allModules(): array
    {
        if ($this->allModulesCache !== null) {
            return $this->allModulesCache;
        }

        $out = [];
        foreach (ModuleRegistry::keys() as $key) {
            $out[$key] = $this->enabled($key);
        }
        $out['service_sales'] = $this->serviceSalesEnabled();

        return $this->allModulesCache = $out;
    }

    /** @return list<string> */
    public function allowedChannels(): array
    {
        $channels = [];
        if ($this->enabled('sales.pos')) {
            $channels[] = 'pos';
        }
        if ($this->mobileSalesEnabled()) {
            $channels[] = 'mobile';
        }
        if ($this->enabled('sales.backend')) {
            $channels[] = 'backend';
        }

        return $channels;
    }

    /** @return list<string> User login_channel values allowed for this organization. */
    public function allowedLoginChannels(): array
    {
        $channels = [];
        // Platform ops console has no tenant sales.backend modules but must allow web login.
        if ($this->isPlatformOrganization()) {
            $channels[] = \App\Services\Auth\UserLoginChannelService::BACKOFFICE;
        }
        // Retail backoffice sales OR hospitality shells use the web/backoffice login channel.
        if (
            $this->enabled('sales.backend')
            || $this->enabled('hospitality.backend')
            || $this->enabled('hospitality.bar_pos')
            || $this->enabled('admin')
            || $this->enabled('accounting')
            || $this->enabled('hr_payroll')
        ) {
            $channels[] = \App\Services\Auth\UserLoginChannelService::BACKOFFICE;
        }
        if ($this->enabled('sales.pos')) {
            $channels[] = \App\Services\Auth\UserLoginChannelService::POS;
        }
        if ($this->mobileSalesEnabled()) {
            $channels[] = \App\Services\Auth\UserLoginChannelService::MOBILE;
        }
        // CentrixAsMobile supports shop and Spa/Salon/Kinyozi workflows; Platform can disable it per org.
        if ($this->centrixAsMobileEnabled()) {
            $channels[] = \App\Services\Auth\UserLoginChannelService::CENTRIX_AS_MOBILE;
        }
        if ($this->managerAppEnabled()) {
            $channels[] = \App\Services\Auth\UserLoginChannelService::MANAGER;
        }

        return $channels !== []
            ? array_values(array_unique($channels))
            : [\App\Services\Auth\UserLoginChannelService::BACKOFFICE];
    }

    public function channelEnabled(string $channel): bool
    {
        return match ($channel) {
            'pos' => $this->enabled('sales.pos'),
            'mobile' => $this->mobileSalesEnabled(),
            'centrix_as_mobile' => $this->centrixAsMobileEnabled(),
            'backend' => $this->enabled('sales.backend'),
            // WhatsApp carts are a distinct channel but require backoffice sales + WhatsApp orders.
            'whatsapp' => $this->enabled('sales.backend') && $this->whatsappOrdersRuntimeEnabled(),
            default => false,
        };
    }

    /** Org WhatsApp ordering is live (platform gate + org enabled settings). */
    public function whatsappOrdersRuntimeEnabled(): bool
    {
        if (! $this->whatsappPlatformEnabled()) {
            return false;
        }

        $whatsapp = $this->moduleSettings('whatsapp');

        return (bool) ($whatsapp['enabled'] ?? false);
    }

    /** Mobile app, mobile login channel, and backoffice mobile-order views when enabled for the org. */
    public function mobileSalesEnabled(): bool
    {
        $package = $this->package();
        if (is_array($package) && in_array('mobile', $package['modules'], true)) {
            return true;
        }

        $sales = $this->moduleSettings('sales');
        $ordersOn = (bool) ($sales['enable_mobile_orders'] ?? true);

        // Hotel & Bar tenants use the same AS mobile channel for outlet shop ops.
        if (
            $ordersOn
            && (
                $this->selfEnabled('sales.mobile')
                || $this->selfEnabled('hospitality.bar_pos')
                || $this->selfEnabled('hospitality.backend')
            )
        ) {
            return true;
        }

        return false;
    }

    /**
     * Centrix AS Mobile (login_channel=centrix_as_mobile).
     * Platform/setup-type flag enable_centrix_as_mobile; requires a supported application shell.
     */
    public function centrixAsMobileEnabled(): bool
    {
        $sales = $this->moduleSettings('sales');
        if (($sales['enable_centrix_as_mobile'] ?? true) === false) {
            return false;
        }

        return $this->mobileSalesEnabled()
            || $this->enabled('sales.backend')
            || $this->enabled('sales.pos')
            || $this->enabled('hospitality.bar_pos')
            || $this->enabled('hospitality.backend')
            || $this->enabled('spa');
    }

    /**
     * Product photos only (AS mobile + backoffice). Not customer/shop images.
     * Explicit org setting wins; otherwise Hotel & Bar enables product images by default.
     * Retail / wholesale stay off until Platform Admin enables them for that org.
     */
    public function asMobileShowImages(): bool
    {
        $customSales = is_array($this->organization?->module_settings['sales'] ?? null)
            ? $this->organization->module_settings['sales']
            : [];

        if (array_key_exists('as_mobile_show_images', $customSales)) {
            return (bool) $customSales['as_mobile_show_images'];
        }

        return IndustryRegistry::isHospitality($this->organization?->deployment_profile);
    }

    /** True when the org may upload / serve product photos (show and/or require). */
    public function productImagesEnabled(): bool
    {
        if ($this->asMobileShowImages()) {
            return true;
        }

        return (bool) ($this->moduleSettings('sales')['require_product_images'] ?? false);
    }

    /** Centrix Manager app for approvals, reports, and mobile administration. */
    public function managerAppEnabled(): bool
    {
        // Platform org has no tenant sales.backend modules but must allow manager-channel ops.
        if ($this->isPlatformOrganization()) {
            return true;
        }

        $package = $this->package();
        if (is_array($package) && in_array('manager', $package['modules'], true)) {
            return true;
        }

        $sales = $this->moduleSettings('sales');
        if (array_key_exists('enable_manager_app', $sales) && $sales['enable_manager_app'] === false) {
            return false;
        }

        // Sales tenants: Manager follows the sales platform toggle.
        if ($this->enabled('sales.backend')) {
            return (bool) ($sales['enable_manager_app'] ?? true);
        }

        // Non-sales tenants (HR-only, accounting-only, etc.): allow Manager when
        // any operational module is enabled — the app then shows only those modules.
        return $this->enabled('hr_payroll')
            || $this->enabled('accounting')
            || $this->enabled('inventory')
            || $this->enabled('admin')
            || $this->enabled('customers_suppliers')
            || $this->enabled('distribution')
            || $this->enabled('hospitality.backend')
            || $this->enabled('hospitality.bar_pos');
    }

    public function isPlatformOrganization(): bool
    {
        if (! $this->organization) {
            return false;
        }

        $platformCode = strtoupper((string) config('erp.platform_company_code', 'PLATFORM'));

        return strtoupper((string) $this->organization->company_code) === $platformCode
            || (bool) ($this->organization->module_settings['platform'] ?? false);
    }

    /** Driver delivery module on the mobile app (requires mobile sales + distribution). */
    public function driverMobileEnabled(): bool
    {
        if (! $this->mobileSalesEnabled() || ! $this->distributionOpsEnabled()) {
            return false;
        }

        $distribution = $this->distributionSettings();

        return (bool) ($distribution['mobile_enable_driver_app'] ?? true);
    }

    /** Driver sign-in photo + GPS on the mobile app. */
    public function driverAttendanceEnabled(): bool
    {
        if (! $this->driverMobileEnabled()) {
            return false;
        }

        $distribution = $this->distributionSettings();

        return (bool) ($distribution['mobile_enable_driver_attendance'] ?? false);
    }

    public function posOrderEditEnabled(): bool
    {
        if (! $this->enabled('sales.pos')) {
            return false;
        }

        $sales = $this->moduleSettings('sales');

        return (bool) ($sales['enable_pos_order_edit'] ?? false);
    }

    public function backofficeOrderEditEnabled(): bool
    {
        if (! $this->enabled('sales')) {
            return false;
        }

        $sales = $this->moduleSettings('sales');

        return (bool) ($sales['enable_backoffice_order_edit'] ?? true);
    }

    public function mpesaStkPlatformEnabled(): bool
    {
        $finance = $this->moduleSettings('finance');

        return (bool) ($finance['enable_mpesa_stk'] ?? true);
    }

    public function equityBankPlatformEnabled(): bool
    {
        $finance = $this->moduleSettings('finance');

        return (bool) ($finance['enable_equity_bank'] ?? true);
    }

    public function kraIntegrationPlatformEnabled(): bool
    {
        $finance = $this->moduleSettings('finance');

        return (bool) ($finance['enable_kra_integration'] ?? true);
    }

    public function aiPlatformEnabled(): bool
    {
        return $this->aiPlatformChatEnabled() || $this->aiPlatformTalkEnabled();
    }

    /** Floating AI chat. Off unless a platform administrator enables it for this organisation. */
    public function aiPlatformChatEnabled(): bool
    {
        $ai = $this->storedAiSettings();
        if (array_key_exists('enable_ai_chat', $ai)) {
            return (bool) $ai['enable_ai_chat'];
        }

        return (bool) ($ai['enable_ai'] ?? false);
    }

    /** Header Talk to Centrix. Off unless a platform administrator enables it for this organisation. */
    public function aiPlatformTalkEnabled(): bool
    {
        return (bool) ($this->storedAiSettings()['enable_ai_talk'] ?? false);
    }

    /** @return array<string, mixed> */
    protected function storedAiSettings(): array
    {
        $ai = $this->organization?->module_settings['ai'] ?? [];

        return is_array($ai) ? $ai : [];
    }

    public function whatsappPlatformEnabled(): bool
    {
        $whatsapp = $this->moduleSettings('whatsapp');

        return (bool) ($whatsapp['enable_whatsapp_orders'] ?? false);
    }

    public function investorsPlatformEnabled(): bool
    {
        if ($this->enabled('investors')) {
            return true;
        }
        $investors = $this->moduleSettings('investors');

        return (bool) ($investors['enable_investors'] ?? false);
    }

    public function centrixPaymentsPlatformEnabled(): bool
    {
        if ($this->enabled('centrix_payments')) {
            return true;
        }
        $settings = $this->moduleSettings('centrix_payments');

        return (bool) ($settings['enable_centrix_payments'] ?? false);
    }

    public function advancedDataImportPlatformEnabled(): bool
    {
        $admin = $this->moduleSettings('admin');

        return (bool) ($admin['enable_advanced_data_import'] ?? false);
    }

    public function tabWorkspacePlatformEnabled(): bool
    {
        $general = $this->moduleSettings('general');

        return (bool) ($general['enable_tab_workspace'] ?? true);
    }

    /** @return array<string, bool> */
    public function advancedDataImportPagesEnabled(): array
    {
        $admin = $this->moduleSettings('admin');
        $overrides = is_array($admin['advanced_data_import_pages'] ?? null)
            ? $admin['advanced_data_import_pages']
            : [];

        return AdvancedDataImportPageRegistry::resolveEnabledMap(
            $overrides,
            $this->advancedDataImportPlatformEnabled(),
        );
    }

    public function advancedDataImportPageEnabled(string $page): bool
    {
        return ($this->advancedDataImportPagesEnabled()[$page] ?? false) === true;
    }

    public function moduleSettings(string $section = 'sales'): array
    {
        $defaults = config("erp.module_settings_defaults.{$section}", []);
        $custom = $this->organization?->module_settings[$section] ?? [];
        $custom = is_array($custom) ? $custom : [];
        $merged = array_merge($defaults, $custom);

        if ($section === 'finance') {
            $defaultMpesa = is_array($defaults['mpesa'] ?? null) ? $defaults['mpesa'] : [];
            $customMpesa = is_array($custom['mpesa'] ?? null) ? $custom['mpesa'] : [];
            $merged['mpesa'] = array_merge($defaultMpesa, $customMpesa);

            if ($this->organization) {
                $organizationId = (int) $this->organization->id;
                $merged['kra_comstore_api_key'] = \App\Services\Cache\OrganizationCache::remember(
                    $organizationId,
                    'kra.comstore_api_key',
                    300,
                    fn (): string => trim((string) ($custom['kra_comstore_api_key'] ?? '')),
                );
            }
        }

        if ($section === 'sales') {
            $merged['service_sales_enabled'] = $this->serviceSalesEnabled();
            $merged['casual_earnings_enabled'] = $this->casualEarningsEnabled();
            $sellByAmount = array_key_exists('enable_sell_by_amount', $custom)
                ? filter_var($custom['enable_sell_by_amount'], FILTER_VALIDATE_BOOLEAN)
                : filter_var($merged['enable_retail_pricing'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $merged['enable_sell_by_amount'] = $sellByAmount
                && filter_var($merged['enable_retail_pricing'] ?? false, FILTER_VALIDATE_BOOLEAN)
                && ! $this->serviceSalesEnabled();
            $merged = \App\Services\Sales\DiscountApprovalService::normalizeDiscountApprovalSettings(
                $merged,
                $custom,
            );
        }

        return $this->overlayPackageSettings($section, $merged);
    }

    /**
     * The payment package on this organisation, when it stores a feature list.
     *
     * @return array{modules: list<string>, features: array<string, list<string>>}|null
     */
    public function package(): ?array
    {
        if ($this->packageResolved) {
            return $this->packageCache;
        }

        $this->packageResolved = true;
        if (! $this->organization) {
            return $this->packageCache = null;
        }

        $licenses = app(\App\Services\Platform\OrganizationLicenseService::class);
        $license = $licenses->resolveForOrganization($this->organization);
        $mode = $licenses->accessMode($license);
        if ($licenses->usesPackageOne($license)) {
            $free = app(\App\Services\Platform\FreePlanAccess::class);
            $industry = $free->industryFor($this->organization);
            $features = $free->stored()[$industry]['feature_keys'] ?? [];
            $features = is_array($features) ? $features : [];

            return $this->packageCache = [
                'modules' => array_values(array_map('strval', array_keys($features))),
                'features' => $features,
            ];
        }

        // Paid and trial packages use the assigned plan's modules and features.
        if (in_array($mode, ['full', 'trial', 'token'], true)) {
            return $this->packageCache = app(\App\Services\Platform\PackageFeatureCatalog::class)
                ->packageFor($this->organization);
        }

        return $this->packageCache = null;
    }

    /**
     * True when the package includes this module, false when it leaves it out,
     * null when this organisation has no feature list yet.
     */
    protected function packageDecision(string $moduleKey): ?bool
    {
        $package = $this->package();
        if ($package === null) {
            return null;
        }

        $owners = $this->packageOwners($moduleKey);
        if ($owners === null) {
            return null;
        }

        $have = array_flip($package['modules']);
        foreach ($owners as $owner) {
            if (isset($have[$owner])) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string>|null */
    protected function packageOwners(string $moduleKey): ?array
    {
        return match ($moduleKey) {
            'sales' => ['pos', 'mobile', 'backoffice'],
            'sales.pos' => ['pos'],
            'sales.mobile' => ['mobile'],
            'sales.backend', 'sales.dashboard', 'sales.reports' => ['backoffice'],
            'hospitality' => ['hotel_bar_pos', 'hospitality_backoffice'],
            'hospitality.bar_pos' => ['hotel_bar_pos'],
            'hospitality.backend', 'hospitality.dashboard', 'hospitality.reports' => ['hospitality_backoffice'],
            'distribution', 'distribution.dashboard', 'distribution.reports' => ['distribution'],
            'accounting', 'accounting.dashboard', 'accounting.reports' => ['accounting'],
            'hr_payroll', 'hr_payroll.dashboard', 'hr_payroll.reports' => ['hr'],
            'admin' => ['admin'],
            'spa' => ['spa'],
            'driving' => ['driving'],
            default => null,
        };
    }

    /** @param  array<string, mixed>  $merged */
    protected function overlayPackageSettings(string $section, array $merged): array
    {
        $package = $this->package();
        if ($package === null) {
            return $merged;
        }

        $modules = array_flip($package['modules']);
        $features = is_array($package['features']) ? $package['features'] : [];

        if ($section === 'sales') {
            // Package may turn mobile/manager on; do not force them off when the org enabled them.
            $merged['enable_mobile_orders'] = isset($modules['mobile'])
                || (bool) ($merged['enable_mobile_orders'] ?? false)
                || $this->selfEnabled('sales.mobile');
            $merged['enable_manager_app'] = isset($modules['manager'])
                || (bool) ($merged['enable_manager_app'] ?? false);
            $profile = (string) ($this->organization?->deployment_profile ?? 'wholesale_retail');
            $industry = IndustryRegistry::industryForProfile($profile);
            if ($industry === 'commerce' || isset($modules['backoffice']) || $this->selfEnabled('sales.backend')) {
                $catalog = app(\App\Services\Platform\PackageFeatureCatalog::class);
                $on = isset($modules['backoffice'])
                    ? ($catalog->backofficeSections(['backoffice' => $features['backoffice'] ?? []]) ?? [])
                    : [];
                $existing = is_array($merged['backoffice_sections'] ?? null) ? $merged['backoffice_sections'] : [];
                $map = BackofficeSections::DEFAULTS;
                foreach (array_keys($map) as $key) {
                    $map[$key] = array_key_exists($key, $existing)
                        ? (bool) $existing[$key]
                        : in_array($key, $on, true);
                }
                // Org has backoffice enabled beyond package: keep previously configured sections.
                if ($on === [] && $this->selfEnabled('sales.backend') && $existing !== []) {
                    $merged['backoffice_sections'] = $existing;
                } else {
                    $merged['backoffice_sections'] = $map;
                }
            }
        }

        if ($section === 'spa' || $section === 'driving') {
            $picked = array_flip(array_map('strval', is_array($features[$section] ?? null) ? $features[$section] : []));
            $flags = is_array($merged['features'] ?? null) ? $merged['features'] : [];
            foreach (app(\App\Services\Platform\PackageFeatureCatalog::class)->forIndustry($section === 'spa' ? 'spa' : 'driving') as $entry) {
                if (($entry['id'] ?? '') !== $section) {
                    continue;
                }
                foreach ($entry['features'] ?? [] as $feature) {
                    $flag = (string) ($feature['flag'] ?? '');
                    if ($flag === '') {
                        continue;
                    }
                    $flags[$flag] = isset($modules[$section]) && isset($picked[(string) $feature['id']]);
                }
            }
            $merged['features'] = $flags;
        }

        return $merged;
    }

    public function externalPosEnabled(): bool
    {
        return $this->enabled('sales.pos');
    }

    public function posCheckoutOnCreateEnabled(): bool
    {
        if (! $this->externalPosEnabled()) {
            return false;
        }

        $sales = $this->moduleSettings('sales');

        return (bool) ($sales['show_checkout_on_create_order'] ?? true);
    }

    /** When inventory is reduced: order_created, order_completed (workflow status), trip_pick, trip_load, or trip_depart. */
    public function stockDeductTiming(?string $channel = null): string
    {
        if ($channel === 'pos' && $this->posCheckoutOnCreateEnabled()) {
            return 'order_created';
        }

        $sales = $this->moduleSettings('sales');
        $raw = $sales['stock_deduct_on'] ?? null;
        $channel = $channel ? OrderWorkflowService::forGate($this)->normalizeSalesChannel($channel) : null;
        $allowed = ['order_created', 'order_completed', 'trip_pick', 'trip_load', 'trip_depart'];
        $timing = null;

        if (is_array($raw) && $channel) {
            $candidate = (string) ($raw[$channel] ?? $raw['default'] ?? '');
            if (in_array($candidate, $allowed, true)) {
                $timing = $candidate;
            }
        }

        if ($timing === null && is_string($raw) && in_array($raw, $allowed, true)) {
            $timing = $raw;
        }

        if ($timing === null) {
            $dist = is_array($this->organization?->module_settings['distribution'] ?? null)
                ? $this->organization->module_settings['distribution']
                : [];
            $legacy = (string) ($dist['deduct_stock_on'] ?? 'order_completed');
            $timing = in_array($legacy, $allowed, true)
                ? $legacy
                : 'order_completed';
        }

        // Trip pick/load/depart never run without Distribution — fall back to placement.
        if (
            ! $this->distributionOpsEnabled()
            && in_array($timing, ['trip_pick', 'trip_load', 'trip_depart'], true)
        ) {
            return 'order_created';
        }

        return $timing;
    }

    public function shouldDeferStockToTrip(?string $channel = null): bool
    {
        return $this->distributionOpsEnabled()
            && in_array($this->stockDeductTiming($channel), ['trip_pick', 'trip_load', 'trip_depart'], true);
    }

    public function shouldDeductStockAtCheckout(
        OrderWorkflowService $workflow,
        string $orderStatus,
        string $channel,
    ): bool {
        // Soft holds must keep reservations — never hard-deduct ledger stock.
        if (in_array($orderStatus, ['held', 'draft', 'pending_approval'], true)) {
            return false;
        }

        if ($this->shouldDeferStockToTrip($channel)) {
            return false;
        }

        return match ($this->stockDeductTiming($channel)) {
            'order_created' => true,
            'order_completed' => $workflow->shouldDeductStockOn($orderStatus, $channel),
            default => false,
        };
    }

    public function shouldDeductStockOnWorkflowTransition(
        OrderWorkflowService $workflow,
        string $toStatus,
        string $channel,
    ): bool {
        if ($this->shouldDeferStockToTrip($channel) || $this->stockDeductTiming($channel) !== 'order_completed') {
            return false;
        }

        return $workflow->shouldDeductStockOn($toStatus, $channel);
    }

    public function shouldReserveStockOnTransition(
        OrderWorkflowService $workflow,
        string $toStatus,
        string $channel,
    ): bool {
        if ($channel === 'pos' && $this->posCheckoutOnCreateEnabled()) {
            return false;
        }

        if ($this->stockDeductTiming($channel) === 'order_created') {
            return false;
        }

        return $workflow->shouldReserveStockOn($toStatus, $channel);
    }

    public function shouldReserveStockOnCheckout(
        OrderWorkflowService $workflow,
        string $orderStatus,
        string $channel,
    ): bool {
        if ($channel === 'pos' && $this->posCheckoutOnCreateEnabled()) {
            return false;
        }

        if ($this->stockDeductTiming($channel) === 'order_created') {
            return false;
        }

        if ($workflow->shouldReserveStockOn($orderStatus, $channel)) {
            return true;
        }

        // Saved directly at a later pipeline step without passing through reserve_stock_on.
        return $workflow->shouldHaveStockReserved($orderStatus, $channel);
    }

    /**
     * Transfer cart holds to the sale (or create sale holds) instead of releasing at checkout.
     * Includes held/pending orders so stock stays soft-allocated until cancel or deduct.
     */
    public function shouldHoldStockOnCheckout(
        OrderWorkflowService $workflow,
        string $orderStatus,
        string $channel,
    ): bool {
        if (in_array($orderStatus, ['held', 'pending_approval'], true)) {
            return true;
        }

        // Hard deduct on this checkout — soft holds are not the checkout outcome.
        // (Checkout still transfers cart holds via pendingStockDeduct before deduct.)
        if ($this->shouldDeductStockAtCheckout($workflow, $orderStatus, $channel)) {
            return false;
        }

        return $this->shouldReserveStockOnCheckout($workflow, $orderStatus, $channel);
    }

    /** @deprecated Use shouldReserveStockOnTransition or shouldReserveStockOnCheckout */
    public function shouldReserveStockForOrder(
        OrderWorkflowService $workflow,
        string $orderStatus,
        string $channel,
    ): bool {
        return $this->shouldReserveStockOnCheckout($workflow, $orderStatus, $channel);
    }

    /** @return array<string, mixed> */
    public function toArray(?User $user = null): array
    {
        $profile = $this->organization?->deployment_profile ?? 'wholesale_retail';
        $profileConfig = config("erp.profiles.{$profile}", []);

        $system = $this->organization
            ? SystemSetting::query()
                ->where('organization_id', $this->organization->id)
                ->orderBy('id')
                ->first()
            : null;

        $moduleSettings = array_merge(
            config('erp.module_settings_defaults', []),
            $this->organization?->module_settings ?? [],
        );
        if ($this->organization) {
            $customSales = is_array($this->organization->module_settings['sales'] ?? null)
                ? $this->organization->module_settings['sales']
                : [];
            $sales = $this->moduleSettings('sales');
            $sales['serialized_inventory_enabled'] = $this->serializedInventoryEnabled();
            $sales = \App\Services\Sales\SalesVatSettings::applyCapabilityOverrides($sales);
            $sales['enable_pos_cash_rounding'] = \App\Services\Sales\PosCashRoundingSettings::enabled(
                $sales,
                $customSales,
            );
            $sales['order_workflow'] = OrderWorkflowService::forGate($this)->config();
            $discounts = app(\App\Services\Sales\DiscountApprovalService::class);
            $sales['effective_allow_edit_line_discount'] = $discounts->allowsManualLineDiscount($sales);
            $sales['effective_enable_order_discount'] = $discounts->allowsOrderDiscount($sales, $user, 'backend');
            $sales['effective_allow_discounts'] = $discounts->allowsLineDiscountAmount($sales);
            $sales['discount_approval_enabled_mobile'] = $discounts->discountApprovalEnabled($sales, 'mobile');
            $sales['discount_approval_enabled_backoffice'] = $discounts->discountApprovalEnabled($sales, 'backend');
            $sales['discount_approval_enabled'] = $discounts->discountApprovalEnabled($sales);
            $sales['discount_for_approval_mode'] = $user !== null
                ? $discounts->requiresDiscountRequestWorkflow($sales, $user)
                : $discounts->discountApprovalEnabled($sales);
            $moduleSettings['sales'] = $sales;
            if ($this->package() !== null) {
                $moduleSettings['spa'] = $this->moduleSettings('spa');
                $moduleSettings['driving'] = $this->moduleSettings('driving');
            }

            $moduleSettings['general'] = GeneralSettingsResolver::forGate($this);
            $moduleSettings['local_printing'] = \App\Services\Print\LocalPrintingSettingsResolver::forGate($this);

            $finance = is_array($moduleSettings['finance'] ?? null) ? $moduleSettings['finance'] : [];
            if (isset($finance['mpesa']) && is_array($finance['mpesa'])) {
                $finance['mpesa'] = MpesaSettingsResolver::maskForClient($finance['mpesa']);
            }
            if (! empty($finance['kra_pin_number'])) {
                $finance['kra_pin_number'] = '********';
            }
            if (! empty($finance['kra_comstore_api_key'])) {
                $finance['kra_comstore_api_key'] = '********';
            }
            $moduleSettings['finance'] = $finance;

            $ai = is_array($moduleSettings['ai'] ?? null) ? $moduleSettings['ai'] : [];
            $moduleSettings['ai'] = AiSettingsResolver::maskForClient(
                array_merge(AiSettingsResolver::defaults(), $ai)
            );

            $moduleSettings['distribution'] = $this->distributionSettings();
            $moduleSettings = $this->maskPlatformDisabledModuleSettings($moduleSettings);
        }

        return [
            'organization_id' => $this->organization?->id,
            'deployment_profile' => $profile,
            'profile_label' => $profileConfig['label'] ?? $profile,
            'industry' => IndustryRegistry::industryForProfile($profile),
            'industry_label' => IndustryRegistry::labelForProfile($profile),
            'distribution_ops_enabled' => $this->distributionOpsEnabled(),
            'product_shelf_location_enabled' => $this->productShelfLocationEnabled(),
            'driver_mobile_enabled' => $this->driverMobileEnabled(),
            'driver_attendance_enabled' => $this->driverAttendanceEnabled(),
            'mobile_orders_enabled' => $this->mobileSalesEnabled(),
            'mobile_checkout_mode' => $this->mobileSalesEnabled()
                ? app(MobileCheckoutSettings::class)->mode($this->moduleSettings('sales'))
                : MobileCheckoutSettings::MODE_SAVE_ONLY,
            'mobile_product_list_mode' => $this->mobileSalesEnabled()
                ? app(MobileProductListSettings::class)->mode($this->moduleSettings('sales'))
                : MobileProductListSettings::MODE_IN_STOCK_ONLY,
            'as_mobile_show_images' => $this->asMobileShowImages(),
            'as_mobile_approvals_enabled' => filter_var(
                $this->moduleSettings('sales')['as_mobile_approvals_enabled'] ?? false,
                FILTER_VALIDATE_BOOLEAN,
            ),
            'as_mobile_auto_generate_product_code' => (bool) ($this->moduleSettings('sales')['as_mobile_auto_generate_product_code'] ?? true),
            'require_product_images' => (bool) ($this->moduleSettings('sales')['require_product_images'] ?? false),
            'as_mobile_ask_quantity_on_add' => (bool) ($this->moduleSettings('sales')['as_mobile_ask_quantity_on_add'] ?? false),
            'as_mobile_allow_price_update' => (bool) ($this->moduleSettings('sales')['as_mobile_allow_price_update'] ?? false),
            'as_mobile_price_adjustment_percent' => \App\Services\OrganizationPlatformConfigService::mobilePriceAdjustmentPercent(
                $this->moduleSettings('sales'),
            ),
            'as_mobile_allow_price_decrease' => \App\Services\OrganizationPlatformConfigService::mobilePriceDecreaseAllowed(
                $this->moduleSettings('sales'),
            ),
            'as_mobile_post_login_screen' => in_array(
                (string) ($this->moduleSettings('sales')['as_mobile_post_login_screen'] ?? 'module_home'),
                ['module_home', 'operations_dashboard'],
                true,
            )
                ? (string) $this->moduleSettings('sales')['as_mobile_post_login_screen']
                : 'module_home',
            'pos_order_edit_enabled' => $this->posOrderEditEnabled(),
            'backoffice_order_edit_enabled' => $this->backofficeOrderEditEnabled(),
            'platform_mpesa_stk_enabled' => $this->mpesaStkPlatformEnabled(),
            'platform_equity_bank_enabled' => $this->equityBankPlatformEnabled(),
            'platform_kra_integration_enabled' => $this->kraIntegrationPlatformEnabled(),
            'platform_ai_enabled' => $this->aiPlatformEnabled(),
            'platform_whatsapp_enabled' => $this->whatsappPlatformEnabled(),
            'platform_investors_enabled' => $this->investorsPlatformEnabled(),
            'platform_centrix_payments_enabled' => $this->centrixPaymentsPlatformEnabled(),
            'platform_advanced_data_import_enabled' => $this->advancedDataImportPlatformEnabled(),
            'platform_tab_workspace_enabled' => $this->tabWorkspacePlatformEnabled(),
            'advanced_data_import_pages' => $this->advancedDataImportPagesEnabled(),
            'service_sales_enabled' => $this->serviceSalesEnabled(),
            'casual_earnings_enabled' => $this->casualEarningsEnabled(),
            'modules' => $this->allModules(),
            'channels' => $this->allowedChannels(),
            'allowed_login_channels' => $this->allowedLoginChannels(),
            'workflows' => $this->workflowForOrg(),
            'module_settings' => $moduleSettings,
            'ai_assistant' => $this->organization
                ? AiSettingsResolver::clientCapabilities($this)
                : ['enabled' => false, 'available' => false],
            'whatsapp_orders' => $this->organization
                ? \App\Services\WhatsApp\WhatsAppSettingsResolver::clientCapabilities($this)
                : ['platform_enabled' => false, 'enabled' => false, 'configured' => false],
            'allow_negative_stock' => (bool) ($system?->allow_below_stock ?? false),
            'stock_alert_mode' => $system?->stock_alert_mode ?? 'per_product',
            'global_low_stock_threshold' => $system?->global_low_stock_threshold,
            'general' => $this->organization
                ? GeneralSettingsResolver::forGate($this)
                : GeneralSettingsResolver::normalize(GeneralSettingsResolver::defaults()),
            'session_idle_minutes' => $this->organization
                ? \App\Services\Auth\SecuritySettingsResolver::forGate($this)['session_idle_minutes']
                : (int) config('erp.session_idle_minutes', 15),
            'screen_lock_minutes' => $this->organization
                ? \App\Services\Auth\SecuritySettingsResolver::forGate($this)['screen_lock_minutes']
                : (int) config('erp.screen_lock_minutes', 5),
            'night_session' => app(\App\Services\Auth\NightSessionPolicy::class)->clientSettings(),
            'catalog' => $this->organization
                ? app(ProductCatalogScopeService::class)->metadata((int) $this->organization->id)
                : [
                    'multi_branch' => false,
                    'branch_count' => 0,
                    'head_office_branch_id' => null,
                    'head_office_branch_code' => null,
                    'head_office_branch_name' => null,
                    'default_branch_id' => null,
                ],
        ];
    }

    /** @return array<string, mixed> */
    protected function workflowForOrg(): array
    {
        return OrderWorkflowService::forGate($this)->workflowsByChannel();
    }

    /** @param  array<string, mixed>  $moduleSettings */
    public function maskPlatformDisabledModuleSettings(array $moduleSettings): array
    {
        if (! $this->aiPlatformEnabled()) {
            unset($moduleSettings['ai']);
        }

        if (! $this->whatsappPlatformEnabled()) {
            unset($moduleSettings['whatsapp']);
        }

        if (isset($moduleSettings['finance']) && is_array($moduleSettings['finance'])) {
            if (! $this->mpesaStkPlatformEnabled()) {
                unset($moduleSettings['finance']['mpesa'], $moduleSettings['finance']['enable_mpesa_stk']);
            }
            if (! $this->equityBankPlatformEnabled()) {
                unset($moduleSettings['finance']['equity'], $moduleSettings['finance']['enable_equity_bank']);
            }
            if (! $this->kraIntegrationPlatformEnabled()) {
                foreach ([
                    'enable_kra_device', 'enable_kra_agent', 'kra_device_ip', 'kra_direct_device_ip',
                    'kra_agent_comstore_url', 'kra_comstore_api_key', 'kra_device_hardware_ip', 'kra_serial_number', 'kra_pin_number',
                    'kra_device_test_mode', 'kra_plu_register_path', 'default_submit_kra', 'kra_sales_scope', 'kra_bypass_above_amount',
                ] as $key) {
                    unset($moduleSettings['finance'][$key]);
                }
            }
        }

        if (isset($moduleSettings['sales']) && is_array($moduleSettings['sales'])) {
            if (! $this->mobileSalesEnabled()) {
                unset(
                    $moduleSettings['sales']['mobile_enable_checkout_location_verification'],
                    $moduleSettings['sales']['mobile_allow_offline_orders'],
                    $moduleSettings['sales']['mobile_checkout_location_radius_metres'],
                    $moduleSettings['sales']['mobile_checkout_mode'],
                    $moduleSettings['sales']['mobile_product_list_mode'],
                    $moduleSettings['sales']['mobile_enable_field_attendance'],
                );
            }
        }

        return $moduleSettings;
    }

    public function distributionOpsEnabled(): bool
    {
        // Platform enables the distribution module → operational features on by default.
        return $this->enabled('distribution');
    }

    public function productShelfLocationEnabled(): bool
    {
        if (! $this->distributionOpsEnabled()) {
            return false;
        }

        $settings = $this->distributionSettings();

        return ! empty($settings['enable_product_shelf_location']);
    }

    /** @return array<string, mixed> */
    public function distributionSettings(): array
    {
        $defaults = config('erp.module_settings_defaults.distribution', []);
        $custom = $this->organization?->module_settings['distribution'] ?? [];
        $merged = array_merge($defaults, is_array($custom) ? $custom : []);

        $legacyKeys = [
            'enable_distribution_ops',
            'inherit_customer_route',
            'assign_on_status',
            'auto_assign_truck',
            'auto_assign_driver',
            'require_weight_on_load',
            'set_delivery_date_on',
            'require_pod_on_delivered',
        ];
        $sales = is_array($this->organization?->module_settings['sales'] ?? null)
            ? $this->organization->module_settings['sales']
            : [];

        foreach ($legacyKeys as $key) {
            if (! array_key_exists($key, $custom) && array_key_exists($key, $sales)) {
                $merged[$key] = $sales[$key];
            }
        }

        if (! array_key_exists('show_load_tonnage', $custom)) {
            $merged['show_load_tonnage'] = $this->enabled('distribution')
                || $this->enabled('sales.mobile');
        }

        $merged['enable_distribution_ops'] = $this->distributionOpsEnabled();

        return $merged;
    }
}
