<?php

namespace App\Services;

use App\Models\Organization;
use App\Models\Product;
use App\Services\Ai\AiSettingsResolver;
use App\Services\Erp\AdvancedDataImportPageRegistry;
use App\Services\Erp\CapabilityGate;
use App\Services\Erp\IndustryRegistry;
use App\Services\Erp\OrderWorkflowService;
use App\Services\Purchasing\ProcurementSettingsResolver;
use App\Services\Sales\ClassicPosThemeSettings;
use App\Services\Sales\PosCashRoundingSettings;
use Illuminate\Validation\ValidationException;

class OrganizationPlatformConfigService
{
    public static function resolveAsMobilePosMode(array $sales): string
    {
        $mode = $sales['as_mobile_pos_mode'] ?? null;
        if (in_array($mode, ['modern', 'legacy', 'line_items'], true)) {
            return $mode;
        }
        if ((bool) ($sales['as_mobile_legacy_pos_mode'] ?? false)) {
            return 'legacy';
        }

        return 'line_items';
    }

    /** @return list<string> */
    public function platformControlledSalesKeys(): array
    {
        return config('erp.platform_controlled.sales', []);
    }

    /**
     * Percent above or below the current selling price. Null means no limit.
     * A missing value stays at the 20% default.
     */
    public static function mobilePriceAdjustmentPercent(array $salesSettings): ?float
    {
        if (! array_key_exists('as_mobile_price_adjustment_percent', $salesSettings)) {
            return 20.0;
        }

        return self::normalizeMobilePriceAdjustmentPercent(
            $salesSettings['as_mobile_price_adjustment_percent'],
        );
    }

    public static function normalizeMobilePriceAdjustmentPercent(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (! is_numeric($value)) {
            return 20.0;
        }
        $percent = (float) $value;
        if (! is_finite($percent) || $percent < 0) {
            return 20.0;
        }

        return min(1000.0, $percent);
    }

    /**
     * True allows a price above or below the selling price.
     * False allows only the selling price or a higher price.
     * A missing value stays on.
     */
    public static function mobilePriceDecreaseAllowed(array $salesSettings): bool
    {
        if (! array_key_exists('as_mobile_allow_price_decrease', $salesSettings)) {
            return true;
        }

        return filter_var($salesSettings['as_mobile_allow_price_decrease'], FILTER_VALIDATE_BOOLEAN);
    }

    /** @return list<string> */
    public function platformControlledDistributionKeys(): array
    {
        return config('erp.platform_controlled.distribution', []);
    }

    /** @return list<string> */
    public function platformControlledFinanceKeys(): array
    {
        return config('erp.platform_controlled.finance', []);
    }

    /** @return list<string> */
    public function platformControlledAiKeys(): array
    {
        return config('erp.platform_controlled.ai', []);
    }

    /** @return list<string> */
    public function platformControlledWhatsappKeys(): array
    {
        return config('erp.platform_controlled.whatsapp', []);
    }

    /** @return list<string> */
    public function platformControlledInvestorsKeys(): array
    {
        return config('erp.platform_controlled.investors', []);
    }

    /** @return list<string> */
    public function platformControlledInventoryKeys(): array
    {
        return config('erp.platform_controlled.inventory', []);
    }

    /** @return list<string> */
    public function platformControlledAdminKeys(): array
    {
        return config('erp.platform_controlled.admin', []);
    }

    /** @return list<string> */
    public function platformControlledGeneralKeys(): array
    {
        return config('erp.platform_controlled.general', []);
    }

    /** @return list<string> */
    public function platformControlledHrPayrollKeys(): array
    {
        return config('erp.platform_controlled.hr_payroll', []);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function filterOrgManagerGeneralPayload(array $data): array
    {
        foreach ($this->platformControlledGeneralKeys() as $key) {
            unset($data[$key]);
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $salesPlatform
     */
    public function applySalesPlatformConfig(Organization $org, array $salesPlatform): Organization
    {
        if ($salesPlatform === []) {
            return $org;
        }

        $gate = app(CapabilityGate::class)->forOrganization($org);
        $workflowService = OrderWorkflowService::forGate($gate);
        $currentSales = $gate->moduleSettings('sales');
        $currentSales['serialized_inventory_enabled'] = $gate->serializedInventoryEnabled();
        $nextSales = $currentSales;
        $supportsSerializedInventory = IndustryRegistry::industryForProfile(
            (string) $org->deployment_profile,
        ) === 'commerce';

        if (array_key_exists('serialized_inventory_enabled', $salesPlatform)
            && filter_var($salesPlatform['serialized_inventory_enabled'], FILTER_VALIDATE_BOOLEAN)
            && ! $supportsSerializedInventory) {
            throw ValidationException::withMessages([
                'sales_platform.serialized_inventory_enabled' => [
                    'IMEI tracking is only available for Retail & Distribution organizations.',
                ],
            ]);
        }

        if ($supportsSerializedInventory
            && array_key_exists('serialized_inventory_enabled', $salesPlatform)
            && ! filter_var($salesPlatform['serialized_inventory_enabled'], FILTER_VALIDATE_BOOLEAN)
            && Product::withTrashed()
                ->where('organization_id', $org->id)
                ->where('track_imei', true)
                ->exists()) {
            throw ValidationException::withMessages([
                'sales_platform.serialized_inventory_enabled' => [
                    'IMEI tracking cannot be disabled while the organization has IMEI-tracked products.',
                ],
            ]);
        }

        foreach ($this->platformControlledSalesKeys() as $key) {
            if (array_key_exists($key, $salesPlatform)) {
                if ($key === 'lpo_cost_price_includes_vat') {
                    continue;
                }
                $nextSales[$key] = $salesPlatform[$key];
            }
        }

        if (array_key_exists('as_mobile_price_adjustment_percent', $salesPlatform)) {
            $nextSales['as_mobile_price_adjustment_percent'] = self::normalizeMobilePriceAdjustmentPercent(
                $salesPlatform['as_mobile_price_adjustment_percent'],
            );
        }

        if (array_key_exists('as_mobile_allow_price_decrease', $salesPlatform)) {
            $nextSales['as_mobile_allow_price_decrease'] = filter_var(
                $salesPlatform['as_mobile_allow_price_decrease'],
                FILTER_VALIDATE_BOOLEAN,
            );
        }

        // Sold-order line items are mandatory for every organization.
        $nextSales['as_mobile_show_order_items_by_line'] = true;

        if (array_key_exists('as_mobile_pos_mode', $salesPlatform)) {
            $nextSales['as_mobile_legacy_pos_mode'] = $salesPlatform['as_mobile_pos_mode'] === 'legacy';
        }

        if (array_key_exists('stock_deduct_on', $salesPlatform)) {
            $nextSales['stock_deduct_on'] = $this->normalizeStockDeductOn(
                $salesPlatform['stock_deduct_on'],
                (bool) ($salesPlatform['show_checkout_on_create_order'] ?? $nextSales['show_checkout_on_create_order'] ?? true),
                (bool) ($org->enabled_modules['sales.pos'] ?? false),
            );
        }

        if (array_key_exists('order_workflow', $salesPlatform) && is_array($salesPlatform['order_workflow'])) {
            $defaults = config('erp.default_order_workflow', []);
            $nextSales['order_workflow'] = $workflowService->normalize(
                $workflowService->mergeWorkflowConfig($defaults, $salesPlatform['order_workflow']),
            );
        }

        if (array_key_exists('enable_pos_order_edit', $salesPlatform)) {
            $nextSales['enable_pos_order_edit'] = (bool) $salesPlatform['enable_pos_order_edit'];
        }

        if (array_key_exists('enable_held_order_amount_paid', $salesPlatform)) {
            $nextSales['enable_held_order_amount_paid'] = (bool) $salesPlatform['enable_held_order_amount_paid'];
        }

        if (array_key_exists('pos_combine_identical_lines', $salesPlatform)) {
            $nextSales['pos_combine_identical_lines'] = (bool) $salesPlatform['pos_combine_identical_lines'];
        }

        if (array_key_exists('append_same_day_customer_orders', $salesPlatform)) {
            $nextSales['append_same_day_customer_orders'] = (bool) $salesPlatform['append_same_day_customer_orders'];
        }

        if (array_key_exists('enable_pos_cash_rounding', $salesPlatform)) {
            $nextSales['enable_pos_cash_rounding'] = (bool) $salesPlatform['enable_pos_cash_rounding'];
        }

        if (array_key_exists('receipt_show_all_payment_methods', $salesPlatform)) {
            $nextSales['receipt_show_all_payment_methods'] = (bool) $salesPlatform['receipt_show_all_payment_methods'];
        }

        if (array_key_exists('external_pos_layout', $salesPlatform)) {
            $nextSales['external_pos_layout'] = $this->normalizePosUiLayout(
                $salesPlatform['external_pos_layout'],
            );
        }

        if (array_key_exists('backoffice_product_search_mode', $salesPlatform)) {
            $mode = strtolower((string) $salesPlatform['backoffice_product_search_mode']);
            $nextSales['backoffice_product_search_mode'] = in_array($mode, ['live', 'indexeddb'], true)
                ? $mode
                : 'indexeddb';
        }

        if (array_key_exists('backoffice_order_edit_layout', $salesPlatform)) {
            $nextSales['backoffice_order_edit_layout'] = $this->normalizePosUiLayout(
                $salesPlatform['backoffice_order_edit_layout'],
            );
        }

        if (array_key_exists('classic_pos_theme_template', $salesPlatform)) {
            $nextSales['classic_pos_theme_template'] = ClassicPosThemeSettings::normalizeThemeTemplate(
                $salesPlatform['classic_pos_theme_template'],
            );
        }

        if (array_key_exists('classic_pos_theme_colors', $salesPlatform)) {
            $nextSales['classic_pos_theme_colors'] = ClassicPosThemeSettings::normalizeThemeColors(
                $salesPlatform['classic_pos_theme_colors'],
            );
        }

        if (array_key_exists('erp_theme_template', $salesPlatform)) {
            $nextSales['erp_theme_template'] = ClassicPosThemeSettings::normalizeThemeTemplate(
                $salesPlatform['erp_theme_template'],
            );
        }

        if (array_key_exists('erp_theme_colors', $salesPlatform)) {
            $nextSales['erp_theme_colors'] = ClassicPosThemeSettings::normalizeThemeColors(
                $salesPlatform['erp_theme_colors'],
            );
        }

        if (array_key_exists('external_pos_theme_template', $salesPlatform)) {
            $nextSales['external_pos_theme_template'] = ClassicPosThemeSettings::normalizeThemeTemplate(
                $salesPlatform['external_pos_theme_template'],
            );
        }

        if (array_key_exists('external_pos_theme_colors', $salesPlatform)) {
            $nextSales['external_pos_theme_colors'] = ClassicPosThemeSettings::normalizeThemeColors(
                $salesPlatform['external_pos_theme_colors'],
            );
        }

        if (array_key_exists('enable_backoffice_order_edit', $salesPlatform)) {
            $nextSales['enable_backoffice_order_edit'] = (bool) $salesPlatform['enable_backoffice_order_edit'];
        }

        if (array_key_exists('enable_shop_debtors', $salesPlatform)) {
            $nextSales['enable_shop_debtors'] = (bool) $salesPlatform['enable_shop_debtors'];
        }
        if (array_key_exists('allow_debtors_overpayment', $salesPlatform)) {
            $nextSales['allow_debtors_overpayment'] = (bool) $salesPlatform['allow_debtors_overpayment'];
        }
        if (($nextSales['enable_shop_debtors'] ?? true) === false) {
            $nextSales['enable_credit_payment'] = false;
        }

        if (array_key_exists('backoffice_sections', $salesPlatform) && is_array($salesPlatform['backoffice_sections'])) {
            $sections = \App\Services\Erp\BackofficeSections::normalize($salesPlatform['backoffice_sections']);
            $tillSales = array_merge($nextSales, $salesPlatform);
            $nextSales['backoffice_sections'] = \App\Services\Erp\BackofficeSections::applyTillFloat(
                $sections,
                \App\Services\Erp\BackofficeSections::salesUsesTillFloat($tillSales),
            );
        }

        if (array_key_exists('hr_sections', $salesPlatform) && is_array($salesPlatform['hr_sections'])) {
            $nextSales['hr_sections'] = \App\Services\Erp\SetupProfileMenuService::normalizeGroup(
                \App\Services\Erp\SetupProfileMenuService::HR_KEYS,
                $salesPlatform['hr_sections'],
            );
        }

        if (array_key_exists('accounting_sections', $salesPlatform) && is_array($salesPlatform['accounting_sections'])) {
            $nextSales['accounting_sections'] = \App\Services\Erp\SetupProfileMenuService::normalizeGroup(
                \App\Services\Erp\SetupProfileMenuService::ACCOUNTING_KEYS,
                $salesPlatform['accounting_sections'],
            );
        }

        if (array_key_exists('sidebar_features', $salesPlatform) && is_array($salesPlatform['sidebar_features'])) {
            $nextSales['sidebar_features'] = $this->normalizeSidebarFeatureMap($salesPlatform['sidebar_features']);
        }

        if (array_key_exists('as_mobile_home_cards', $salesPlatform)) {
            $nextSales['as_mobile_home_cards'] = $this->normalizeAsMobileHomeCards(
                $salesPlatform['as_mobile_home_cards'],
            );
        }

        if (array_key_exists('sidebar_feature_overrides', $salesPlatform) && is_array($salesPlatform['sidebar_feature_overrides'])) {
            $nextSales['sidebar_feature_overrides'] = $this->normalizeSidebarFeatureMap(
                $salesPlatform['sidebar_feature_overrides'],
            );
        }

        if (array_key_exists('limit_sidebar_features', $salesPlatform)) {
            $nextSales['limit_sidebar_features'] = (bool) $salesPlatform['limit_sidebar_features'];
        }

        if (array_key_exists('edit_order_statuses', $salesPlatform)) {
            $nextSales['edit_order_statuses'] = $this->normalizeRequiredActionStatuses(
                $salesPlatform['edit_order_statuses'],
                config('erp.module_settings_defaults.sales.edit_order_statuses', ['booked', 'pending', 'editable']),
            );
        }

        if (array_key_exists('print_invoice_statuses', $salesPlatform)) {
            $nextSales['print_invoice_statuses'] = $this->normalizeOptionalActionStatuses(
                $salesPlatform['print_invoice_statuses'],
            );
        }

        if (array_key_exists('collect_payment_statuses', $salesPlatform)) {
            $nextSales['collect_payment_statuses'] = $this->normalizeRequiredActionStatuses(
                $salesPlatform['collect_payment_statuses'],
                config('erp.module_settings_defaults.sales.collect_payment_statuses', ['unpaid', 'pending_payment']),
            );
        }

        if (array_key_exists('cancel_order_statuses', $salesPlatform)) {
            $cancelFallback = OrderWorkflowService::defaultCancelOrderStatusesFromWorkflowConfig(
                is_array($nextSales['order_workflow'] ?? null)
                    ? $nextSales['order_workflow']
                    : $workflowService->config(),
            );
            $nextSales['cancel_order_statuses'] = $this->normalizeRequiredActionStatuses(
                $salesPlatform['cancel_order_statuses'],
                $cancelFallback,
            );
        }

        if (array_key_exists('convert_to_paid_statuses', $salesPlatform)) {
            $nextSales['convert_to_paid_statuses'] = $this->normalizeActionStatusList(
                $salesPlatform['convert_to_paid_statuses'],
            );
        }

        if (array_key_exists('convert_to_unpaid_statuses', $salesPlatform)) {
            $nextSales['convert_to_unpaid_statuses'] = $this->normalizeActionStatusList(
                $salesPlatform['convert_to_unpaid_statuses'],
            );
        }

        if (array_key_exists('customer_return_statuses', $salesPlatform)) {
            $nextSales['customer_return_statuses'] = $this->normalizeRequiredActionStatuses(
                $salesPlatform['customer_return_statuses'],
                config('erp.module_settings_defaults.sales.customer_return_statuses', ['paid', 'processed', 'delivered', 'completed']),
            );
        }

        $moduleSettings = $org->module_settings ?? [];
        $moduleSettings['sales'] = $nextSales;
        if (array_key_exists('lpo_cost_price_includes_vat', $salesPlatform)) {
            $procurement = is_array($moduleSettings['procurement'] ?? null)
                ? $moduleSettings['procurement']
                : [];
            $procurement['lpo_cost_price_includes_vat'] = filter_var(
                $salesPlatform['lpo_cost_price_includes_vat'],
                FILTER_VALIDATE_BOOLEAN,
            );
            $moduleSettings['procurement'] = $procurement;
        }

        if (array_key_exists('hotel_pos_grid_columns', $salesPlatform)) {
            $currentHospitality = is_array($moduleSettings['hospitality'] ?? null)
                ? $moduleSettings['hospitality']
                : [];
            $currentHospitality['hotel_pos_grid_columns'] = \App\Services\Hospitality\HospitalityPosSettings::normalizeGridColumns(
                $salesPlatform['hotel_pos_grid_columns'],
            );
            if (array_key_exists('hotel_pos_collect_payment', $salesPlatform)) {
                $currentHospitality['hotel_pos_collect_payment'] = \App\Services\Hospitality\HospitalityPosSettings::normalizeCollectPayment(
                    $salesPlatform['hotel_pos_collect_payment'],
                );
            }
            if (array_key_exists('hotel_pos_catalog_limit', $salesPlatform)) {
                $currentHospitality['hotel_pos_catalog_limit'] = \App\Services\Hospitality\HospitalityPosSettings::normalizeCatalogLimit(
                    $salesPlatform['hotel_pos_catalog_limit'],
                );
            }
            if (array_key_exists('hotel_pos_theme_template', $salesPlatform)) {
                $currentHospitality['hotel_pos_theme_template'] = \App\Services\Hospitality\HospitalityPosSettings::normalizeThemeTemplate(
                    $salesPlatform['hotel_pos_theme_template'],
                );
            }
            if (array_key_exists('hospitality_services', $salesPlatform) && is_array($salesPlatform['hospitality_services'])) {
                $currentHospitality['services'] = \App\Services\Hospitality\HospitalityServices::normalize(
                    $salesPlatform['hospitality_services'],
                );
            }
            if (array_key_exists('hospitality_payment_workflow', $salesPlatform) && is_array($salesPlatform['hospitality_payment_workflow'])) {
                $currentHospitality['payment_workflow'] = \App\Services\Hospitality\HospitalityPaymentWorkflow::normalize(
                    $salesPlatform['hospitality_payment_workflow'],
                );
            }
            if (array_key_exists('hotel_pos_payment_methods', $salesPlatform) && is_array($salesPlatform['hotel_pos_payment_methods'])) {
                $currentHospitality['payment_methods'] = \App\Services\Hospitality\HospitalityPosPaymentMethods::normalize(
                    $salesPlatform['hotel_pos_payment_methods'],
                );
            }
            // Checkout mode is XOR: pay-now OR save-for-later (never both).
            if (array_key_exists('hotel_pos_collect_payment', $salesPlatform)) {
                $collectNow = \App\Services\Hospitality\HospitalityPosSettings::normalizeCollectPayment(
                    $salesPlatform['hotel_pos_collect_payment'],
                );
                $workflow = is_array($currentHospitality['payment_workflow'] ?? null)
                    ? $currentHospitality['payment_workflow']
                    : \App\Services\Hospitality\HospitalityPaymentWorkflow::DEFAULTS;
                if ($collectNow) {
                    $workflow['unpaid'] = false;
                    $workflow['paid'] = true;
                } else {
                    $workflow['unpaid'] = true;
                    $workflow['paid'] = true;
                }
                $currentHospitality['payment_workflow'] = \App\Services\Hospitality\HospitalityPaymentWorkflow::normalize($workflow);
            }
            $moduleSettings['hospitality'] = $currentHospitality;
        } elseif (
            array_key_exists('hotel_pos_collect_payment', $salesPlatform)
            || array_key_exists('hotel_pos_catalog_limit', $salesPlatform)
            || array_key_exists('hotel_pos_theme_template', $salesPlatform)
            || array_key_exists('hospitality_services', $salesPlatform)
            || array_key_exists('hospitality_payment_workflow', $salesPlatform)
            || array_key_exists('hotel_pos_payment_methods', $salesPlatform)
        ) {
            $currentHospitality = is_array($moduleSettings['hospitality'] ?? null)
                ? $moduleSettings['hospitality']
                : [];
            if (array_key_exists('hotel_pos_collect_payment', $salesPlatform)) {
                $currentHospitality['hotel_pos_collect_payment'] = \App\Services\Hospitality\HospitalityPosSettings::normalizeCollectPayment(
                    $salesPlatform['hotel_pos_collect_payment'],
                );
            }
            if (array_key_exists('hotel_pos_catalog_limit', $salesPlatform)) {
                $currentHospitality['hotel_pos_catalog_limit'] = \App\Services\Hospitality\HospitalityPosSettings::normalizeCatalogLimit(
                    $salesPlatform['hotel_pos_catalog_limit'],
                );
            }
            if (array_key_exists('hotel_pos_theme_template', $salesPlatform)) {
                $currentHospitality['hotel_pos_theme_template'] = \App\Services\Hospitality\HospitalityPosSettings::normalizeThemeTemplate(
                    $salesPlatform['hotel_pos_theme_template'],
                );
            }
            if (array_key_exists('hospitality_services', $salesPlatform) && is_array($salesPlatform['hospitality_services'])) {
                $currentHospitality['services'] = \App\Services\Hospitality\HospitalityServices::normalize(
                    $salesPlatform['hospitality_services'],
                );
            }
            if (array_key_exists('hospitality_payment_workflow', $salesPlatform) && is_array($salesPlatform['hospitality_payment_workflow'])) {
                $currentHospitality['payment_workflow'] = \App\Services\Hospitality\HospitalityPaymentWorkflow::normalize(
                    $salesPlatform['hospitality_payment_workflow'],
                );
            }
            if (array_key_exists('hotel_pos_payment_methods', $salesPlatform) && is_array($salesPlatform['hotel_pos_payment_methods'])) {
                $currentHospitality['payment_methods'] = \App\Services\Hospitality\HospitalityPosPaymentMethods::normalize(
                    $salesPlatform['hotel_pos_payment_methods'],
                );
            }
            if (array_key_exists('hotel_pos_collect_payment', $salesPlatform)) {
                $collectNow = \App\Services\Hospitality\HospitalityPosSettings::normalizeCollectPayment(
                    $salesPlatform['hotel_pos_collect_payment'],
                );
                $workflow = is_array($currentHospitality['payment_workflow'] ?? null)
                    ? $currentHospitality['payment_workflow']
                    : \App\Services\Hospitality\HospitalityPaymentWorkflow::DEFAULTS;
                if ($collectNow) {
                    $workflow['unpaid'] = false;
                    $workflow['paid'] = true;
                } else {
                    $workflow['unpaid'] = true;
                    $workflow['paid'] = true;
                }
                $currentHospitality['payment_workflow'] = \App\Services\Hospitality\HospitalityPaymentWorkflow::normalize($workflow);
            }
            $moduleSettings['hospitality'] = $currentHospitality;
        }

        $currentDistribution = is_array($moduleSettings['distribution'] ?? null) ? $moduleSettings['distribution'] : [];
        foreach ($this->platformControlledDistributionKeys() as $key) {
            if (array_key_exists($key, $salesPlatform)) {
                $currentDistribution[$key] = (bool) $salesPlatform[$key];
            }
        }
        $moduleSettings['distribution'] = $currentDistribution;

        $currentFinance = is_array($moduleSettings['finance'] ?? null) ? $moduleSettings['finance'] : [];
        foreach ($this->platformControlledFinanceKeys() as $key) {
            if (array_key_exists($key, $salesPlatform)) {
                $currentFinance[$key] = (bool) $salesPlatform[$key];
            }
        }
        $moduleSettings['finance'] = $currentFinance;

        $currentAi = is_array($moduleSettings['ai'] ?? null) ? $moduleSettings['ai'] : [];
        foreach ($this->platformControlledAiKeys() as $key) {
            if (array_key_exists($key, $salesPlatform)) {
                $currentAi[$key] = (bool) $salesPlatform[$key];
            }
        }
        if (array_key_exists('enable_ai_chat', $salesPlatform)) {
            $currentAi['enable_ai_chat'] = (bool) $salesPlatform['enable_ai_chat'];
            $currentAi['enable_ai'] = (bool) $salesPlatform['enable_ai_chat'];
        }
        if (array_key_exists('enable_ai_talk', $salesPlatform)) {
            $currentAi['enable_ai_talk'] = (bool) $salesPlatform['enable_ai_talk'];
        }
        if (array_key_exists('use_platform_gemini', $salesPlatform) && $salesPlatform['use_platform_gemini']) {
            $freeProvider = AiSettingsResolver::platformFreeAiProvider();
            $currentAi['enable_ai'] = true;
            $currentAi['enable_ai_chat'] = true;
            $currentAi['provider'] = $freeProvider;
            $currentAi['use_platform_gemini'] = true;
            $currentAi['use_platform_ai'] = true;
        }
        if (array_key_exists('enable_ai', $salesPlatform) && ! $salesPlatform['enable_ai'] && ! ($salesPlatform['enable_ai_chat'] ?? false)) {
            $currentAi['enable_ai'] = false;
            $currentAi['enable_ai_chat'] = false;
            $currentAi['use_platform_gemini'] = false;
        }
        $moduleSettings['ai'] = $currentAi;

        $currentWhatsapp = is_array($moduleSettings['whatsapp'] ?? null) ? $moduleSettings['whatsapp'] : [];
        foreach ($this->platformControlledWhatsappKeys() as $key) {
            if (array_key_exists($key, $salesPlatform)) {
                $currentWhatsapp[$key] = (bool) $salesPlatform[$key];
            }
        }
        if (array_key_exists('enable_whatsapp_orders', $salesPlatform) && ! $salesPlatform['enable_whatsapp_orders']) {
            $currentWhatsapp['enabled'] = false;
        }
        $moduleSettings['whatsapp'] = $currentWhatsapp;

        $currentInvestors = is_array($moduleSettings['investors'] ?? null) ? $moduleSettings['investors'] : [];
        foreach ($this->platformControlledInvestorsKeys() as $key) {
            if (array_key_exists($key, $salesPlatform)) {
                $currentInvestors[$key] = (bool) $salesPlatform[$key];
            }
        }
        $moduleSettings['investors'] = $currentInvestors;

        $currentAdmin = is_array($moduleSettings['admin'] ?? null) ? $moduleSettings['admin'] : [];
        foreach ($this->platformControlledAdminKeys() as $key) {
            if (! array_key_exists($key, $salesPlatform)) {
                continue;
            }
            if ($key === 'advanced_data_import_pages') {
                $currentAdmin[$key] = AdvancedDataImportPageRegistry::normalizeOverrides($salesPlatform[$key]);

                continue;
            }
            $currentAdmin[$key] = (bool) $salesPlatform[$key];
        }
        $moduleSettings['admin'] = $currentAdmin;

        $currentInventory = is_array($moduleSettings['inventory'] ?? null) ? $moduleSettings['inventory'] : [];
        foreach ($this->platformControlledInventoryKeys() as $key) {
            if (! array_key_exists($key, $salesPlatform)) {
                continue;
            }
            if ($key === 'cart_reservation_ttl_minutes') {
                $currentInventory[$key] = min(15, max(0, (int) $salesPlatform[$key]));

                continue;
            }
            if ($key === 'mobile_cart_reservation_ttl_minutes') {
                $currentInventory[$key] = min(480, max(0, (int) $salesPlatform[$key]));

                continue;
            }
            $currentInventory[$key] = (bool) $salesPlatform[$key];
        }
        $moduleSettings['inventory'] = $currentInventory;

        if (array_key_exists('orders_list_default_days', $nextSales)) {
            $nextSales['orders_list_default_days'] = $this->normalizeOrdersListDefaultDays($nextSales['orders_list_default_days']);
        }
        if (array_key_exists('shop_debtors_default_days', $nextSales)) {
            $nextSales['shop_debtors_default_days'] = $this->normalizeShopDebtorsDefaultDays(
                $nextSales['shop_debtors_default_days'],
            );
        }
        if (array_key_exists('reports_default_date_range_days', $nextSales)) {
            $nextSales['reports_default_date_range_days'] = $this->normalizeReportsDefaultDateRangeDays(
                $nextSales['reports_default_date_range_days'],
            );
        }
        if (array_key_exists('orders_list_search_days', $nextSales)) {
            $nextSales['orders_list_search_days'] = $this->normalizeOrdersListSearchDays(
                $nextSales['orders_list_search_days'],
                (int) ($nextSales['orders_list_default_days'] ?? 14),
            );
        }
        if (array_key_exists('orders_list_sort', $nextSales)) {
            $nextSales['orders_list_sort'] = $this->normalizeOrdersListSort($nextSales['orders_list_sort']);
        }
        if (array_key_exists('orders_list_visible_columns', $nextSales)) {
            $nextSales['orders_list_visible_columns'] = $this->normalizeOrdersListVisibleColumns(
                $nextSales['orders_list_visible_columns'],
            );
        }
        if (array_key_exists('orders_list_visible_columns_by_queue', $nextSales)) {
            $nextSales['orders_list_visible_columns_by_queue'] = $this->normalizeOrdersListVisibleColumnsByQueue(
                $nextSales['orders_list_visible_columns_by_queue'],
            );
        }

        $updates = ['module_settings' => $moduleSettings];
        if (array_key_exists('enable_investors', $salesPlatform)) {
            $modules = is_array($org->enabled_modules) ? $org->enabled_modules : [];
            $modules['investors'] = (bool) $salesPlatform['enable_investors'];
            $modules['investors.reports'] = (bool) $salesPlatform['enable_investors'];
            $updates['enabled_modules'] = $modules;
        }

        $org->forceFill($updates)->save();

        app(\App\Services\Erp\ErpContext::class)->forgetOrganizationCache((int) $org->id);

        return $org->fresh();
    }

    /**
     * @param  array<string, mixed>  $payrollPlatform
     */
    public function applyPayrollPlatformConfig(Organization $org, array $payrollPlatform): Organization
    {
        if ($payrollPlatform === []) {
            return $org;
        }

        $moduleSettings = $org->module_settings ?? [];
        $currentHr = is_array($moduleSettings['hr_payroll'] ?? null) ? $moduleSettings['hr_payroll'] : [];

        foreach ($this->platformControlledHrPayrollKeys() as $key) {
            if (! array_key_exists($key, $payrollPlatform)) {
                continue;
            }
            $value = $payrollPlatform[$key];
            if ($key === 'shif_minimum_monthly' && ($value === '' || $value === false)) {
                $value = null;
            }
            $currentHr[$key] = $value;
        }

        $moduleSettings['hr_payroll'] = \App\Services\Hr\HrPayrollSettingsResolver::normalize($currentHr);
        $org->forceFill(['module_settings' => $moduleSettings])->save();

        app(\App\Services\Erp\ErpContext::class)->forgetOrganizationCache((int) $org->id);

        return $org->fresh();
    }

    /**
     * @return array<string, mixed>
     */
    public function payrollPlatformConfigForOrganization(Organization $org): array
    {
        $hr = \App\Services\Hr\HrPayrollSettingsResolver::forOrganization($org);

        return [
            'payroll_month_days_basis' => $hr['payroll_month_days_basis'] ?? 'calendar',
            'shif_minimum_monthly' => $hr['shif_minimum_monthly'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function filterOrgManagerHrPayrollPayload(array $data): array
    {
        foreach ($this->platformControlledHrPayrollKeys() as $key) {
            unset($data[$key]);
        }

        return $data;
    }

    /**
     * Default platform sales config for a new tenant.
     *
     * @return array<string, mixed>
     */
    public function defaultSalesPlatformConfig(string $deploymentProfile = 'wholesale_retail'): array
    {
        $isDistribution = $deploymentProfile === 'distribution';

        $workflowDefaults = config('erp.default_order_workflow', []);
        $profileWorkflow = config("erp.order_workflow_profiles.{$deploymentProfile}", []);
        if (is_array($profileWorkflow['steps'] ?? null)) {
            $workflowDefaults['steps'] = $profileWorkflow['steps'];
        }
        $setupProfiles = app(\App\Services\Erp\SetupProfileMenuService::class);
        $profileApplications = $setupProfiles->applicationsForProfile($deploymentProfile);
        $profileMenuGroups = $setupProfiles->forProfile($deploymentProfile);
        $disabledMenus = static fn (array $map): array => array_fill_keys(array_keys($map), false);
        $profileMenuSettings = [
            'backoffice_sections' => ($profileApplications['backoffice'] ?? false)
                || ($profileApplications['hospitality_backoffice'] ?? false)
                ? $profileMenuGroups['backoffice']
                : $disabledMenus(\App\Services\Erp\BackofficeSections::DEFAULTS),
            'hr_sections' => ($profileApplications['hr'] ?? false)
                ? $profileMenuGroups['hr']
                : $disabledMenus(\App\Services\Erp\SetupProfileMenuService::defaultGroup(
                    \App\Services\Erp\SetupProfileMenuService::HR_KEYS,
                )),
            'accounting_sections' => ($profileApplications['accounting'] ?? false)
                ? $profileMenuGroups['accounting']
                : $disabledMenus(\App\Services\Erp\SetupProfileMenuService::defaultGroup(
                    \App\Services\Erp\SetupProfileMenuService::ACCOUNTING_KEYS,
                )),
            'sidebar_features' => $profileMenuGroups['sidebar_features'],
            'limit_sidebar_features' => $profileMenuGroups['limit_sidebar_features'],
            'sidebar_feature_overrides' => [],
        ];
        $profileSalesSettings = array_replace(
            $profileMenuSettings,
            $setupProfiles->salesPlatformSettingsForProfile($deploymentProfile),
        );
        $customWorkflow = $profileSalesSettings['order_workflow'] ?? null;
        if (is_array($customWorkflow)) {
            $customWorkflowWithoutSteps = $customWorkflow;
            unset($customWorkflowWithoutSteps['steps']);
            $workflowDefaults = array_replace_recursive($workflowDefaults, $customWorkflowWithoutSteps);
            if (is_array($customWorkflow['steps'] ?? null)) {
                $workflowDefaults['steps'] = array_values($customWorkflow['steps']);
            }
        }
        $workflowStatuses = array_values(array_map(
            static fn (array $step): string => (string) $step['status'],
            array_filter(
                $workflowDefaults['steps'] ?? [],
                static fn (array $step): bool => ($step['enabled'] ?? true) === true,
            ),
        ));
        $customerReturnStatuses = array_values(array_intersect(
            ['paid', 'processed', 'delivered', 'completed'],
            $workflowStatuses,
        ));
        $editOrderStatuses = array_values(array_unique(array_merge(
            array_values(array_intersect(['booked', 'pending'], $workflowStatuses)),
            ['editable'],
        )));
        $collectPaymentStatuses = array_values(array_intersect(
            ['unpaid', 'pending_payment'],
            $workflowStatuses,
        ));

        $defaults = [
            'service_sales_enabled' => false,
            'casual_earnings_enabled' => false,
            'lpo_cost_price_includes_vat' => (bool) (
                config('erp.module_settings_defaults.procurement.lpo_cost_price_includes_vat') ?? true
            ),
            'show_checkout_on_create_order' => true,
            'as_mobile_new_order_pending' => false,
            'enable_mobile_orders' => ! in_array($deploymentProfile, ['small_shop', 'supermarket'], true),
            // Centrix AS Mobile outlet app — on by default when the org has shop sales shells.
            'sales_rep_stock_enabled' => false,
            'sales_rep_stock_only_assigned_products' => false,
            'sales_rep_stock_on_behalf_enabled' => null,
            'serialized_inventory_enabled' => false,
            'show_product_code_on_receipt' => false,
            'enable_centrix_as_mobile' => true,
            'as_mobile_approvals_enabled' => false,
            'as_mobile_allow_org_switch' => false,
            'as_mobile_home_cards' => config('erp.module_settings_defaults.sales.as_mobile_home_cards', []),
            'as_mobile_auto_generate_product_code' => true,
            // Product photos only. Hotel & Bar on by default; retail/wholesale off until Platform enables.
            'as_mobile_show_images' => $deploymentProfile === 'hotel_bar',
            'require_product_images' => false,
            'as_mobile_ask_quantity_on_add' => false,
            'as_mobile_allow_price_update' => false,
            'as_mobile_price_adjustment_percent' => 20,
            'as_mobile_allow_price_decrease' => true,
            'as_mobile_pos_mode' => 'modern',
            'as_mobile_legacy_pos_mode' => false,
            'as_mobile_show_order_items_by_line' => true,
            'as_mobile_post_login_screen' => 'module_home',
            'mobile_enable_field_attendance' => false,
            'mobile_enable_driver_app' => in_array($deploymentProfile, ['distribution', 'wholesale_retail'], true),
            'show_load_tonnage' => in_array($deploymentProfile, ['distribution', 'wholesale_retail'], true),
            'mobile_enable_driver_attendance' => false,
            'enable_mpesa_stk' => true,
            'enable_equity_bank' => true,
            'enable_kra_integration' => true,
            'enable_ai' => false,
            'enable_ai_chat' => false,
            'enable_ai_talk' => false,
            'use_platform_gemini' => false,
            'enable_whatsapp_orders' => false,
            'enable_investors' => false,
            'enable_advanced_data_import' => false,
            'advanced_data_import_pages' => AdvancedDataImportPageRegistry::defaultEnabledMap(),
            'allow_duplicate_product_names' => false,
            'stock_deduct_on' => [
                'pos' => 'order_created',
                'mobile' => 'order_completed',
                'backend' => 'order_completed',
            ],
            'require_pos_till_float' => false,
            'require_as_mobile_till_float' => false,
            'auto_approve_expenses' => false,
            'enable_pos_cash_rounding' => false,
            'pos_touch_search_keypad' => true,
            'receipt_show_all_payment_methods' => true,
            'external_pos_layout' => 'modern',
            'backoffice_product_search_mode' => 'indexeddb',
            'classic_pos_theme_template' => ClassicPosThemeSettings::THEME_TEMPLATE_DEFAULT,
            'classic_pos_theme_colors' => [],
            'hotel_pos_grid_columns' => 4,
            'hotel_pos_collect_payment' => true,
            'hotel_pos_catalog_limit' => 30,
            'hotel_pos_theme_template' => 'centrix',
            'hospitality_services' => \App\Services\Hospitality\HospitalityServices::DEFAULTS,
            'hospitality_payment_workflow' => \App\Services\Hospitality\HospitalityPaymentWorkflow::DEFAULTS,
            'hotel_pos_payment_methods' => \App\Services\Hospitality\HospitalityPosPaymentMethods::DEFAULTS,
            'order_workflow' => $workflowDefaults,
            'order_cancellation_enabled' => true,
            'enable_pos_order_edit' => false,
            'enable_held_order_amount_paid' => false,
            'pos_combine_identical_lines' => true,
            'append_same_day_customer_orders' => false,
            'enable_backoffice_order_edit' => true,
            'backoffice_order_edit_layout' => 'modern',
            'backoffice_sections' => \App\Services\Erp\BackofficeSections::DEFAULTS,
            'sidebar_features' => [],
            'limit_sidebar_features' => false,
            'sidebar_feature_overrides' => [],
            'reserve_stock_on_cart' => true,
            'cart_reservation_ttl_minutes' => 15,
            'mobile_cart_reservation_ttl_minutes' => 30,
            'enable_receive_batch_tracking' => false,
            // Wholesale/retail: 2 weeks list / 1 month search. Distribution: wider operational window.
            'orders_list_default_days' => $isDistribution ? 30 : 14,
            // Shop Debtors often need a wider window than day-to-day orders (1 month default).
            'shop_debtors_default_days' => 30,
            'enable_shop_debtors' => true,
            'allow_debtors_overpayment' => false,
            'reports_default_date_range_days' => 30,
            'orders_list_search_days' => $isDistribution ? 60 : 30,
            'orders_list_sort' => '-created_at',
            'orders_list_visible_columns' => $this->normalizeOrdersListVisibleColumns(
                config('erp.module_settings_defaults.sales.orders_list_visible_columns', []),
            ),
            'orders_list_visible_columns_by_queue' => $this->normalizeOrdersListVisibleColumnsByQueue(
                config('erp.module_settings_defaults.sales.orders_list_visible_columns_by_queue', []),
            ),
            'edit_order_statuses' => $editOrderStatuses,
            'print_invoice_statuses' => null,
            'collect_payment_statuses' => $collectPaymentStatuses,
            'cancel_order_statuses' => OrderWorkflowService::defaultCancelOrderStatusesFromWorkflowConfig($workflowDefaults),
            'convert_to_paid_statuses' => [],
            'convert_to_unpaid_statuses' => [],
            'customer_return_statuses' => $customerReturnStatuses,
        ];

        if (is_array($customWorkflow)) {
            $profileSalesSettings['order_workflow'] = $workflowDefaults;
        }

        return array_replace($defaults, $profileSalesSettings);
    }

    /**
     * Default platform payroll config for a new tenant.
     *
     * @return array{payroll_month_days_basis: string, shif_minimum_monthly: float|int|null}
     */
    public function defaultPayrollPlatformConfig(string $deploymentProfile = 'wholesale_retail'): array
    {
        $defaults = \App\Services\Hr\HrPayrollSettingsResolver::defaults();
        $profileSettings = app(\App\Services\Erp\SetupProfileMenuService::class)
            ->payrollPlatformSettingsForProfile($deploymentProfile);
        $settings = array_merge($defaults, $profileSettings);
        $normalized = \App\Services\Hr\HrPayrollSettingsResolver::normalize($settings);

        return [
            'payroll_month_days_basis' => $normalized['payroll_month_days_basis'],
            'shif_minimum_monthly' => $normalized['shif_minimum_monthly'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function salesPlatformConfigForOrganization(Organization $org): array
    {
        $gate = app(CapabilityGate::class)->forOrganization($org);
        $sales = $gate->moduleSettings('sales');
        $procurement = ProcurementSettingsResolver::forOrganization($org);
        $customSales = is_array($org->module_settings['sales'] ?? null)
            ? $org->module_settings['sales']
            : [];
        $distribution = $gate->distributionSettings();
        $inventory = $gate->moduleSettings('inventory');
        $finance = $gate->moduleSettings('finance');
        $ai = $gate->moduleSettings('ai');
        $whatsapp = $gate->moduleSettings('whatsapp');
        $admin = $gate->moduleSettings('admin');
        $workflow = OrderWorkflowService::forGate($gate)->config();
        $importPages = AdvancedDataImportPageRegistry::resolveEnabledMap(
            is_array($admin['advanced_data_import_pages'] ?? null) ? $admin['advanced_data_import_pages'] : [],
            (bool) ($admin['enable_advanced_data_import'] ?? false),
        );

        return [
            'service_sales_enabled' => $gate->serviceSalesEnabled(),
            'casual_earnings_enabled' => $gate->casualEarningsEnabled(),
            'lpo_cost_price_includes_vat' => (bool) ($procurement['lpo_cost_price_includes_vat'] ?? true),
            'show_checkout_on_create_order' => (bool) ($sales['show_checkout_on_create_order'] ?? true),
            'as_mobile_new_order_pending' => filter_var(
                $sales['as_mobile_new_order_pending'] ?? false,
                FILTER_VALIDATE_BOOLEAN,
            ),
            'enable_mobile_orders' => (bool) ($sales['enable_mobile_orders'] ?? true),
            'enable_mobile_orders_returns_card' => (bool) ($sales['enable_mobile_orders_returns_card'] ?? false),
            'enable_mobile_orders_payments_card' => (bool) ($sales['enable_mobile_orders_payments_card'] ?? false),
            'enable_mobile_orders_expenses_card' => (bool) ($sales['enable_mobile_orders_expenses_card'] ?? false),
            'allow_debtors_overpayment' => (bool) ($sales['allow_debtors_overpayment'] ?? false),
            'auto_approve_expenses' => (bool) ($sales['auto_approve_expenses'] ?? false),
            'sales_rep_stock_enabled' => (bool) ($sales['sales_rep_stock_enabled'] ?? false),
            'sales_rep_stock_only_assigned_products' => (bool) ($sales['sales_rep_stock_only_assigned_products'] ?? false),
            'sales_rep_stock_on_behalf_enabled' => array_key_exists(
                'sales_rep_stock_on_behalf_enabled',
                $customSales,
            ) && $customSales['sales_rep_stock_on_behalf_enabled'] !== null
                ? (bool) $customSales['sales_rep_stock_on_behalf_enabled']
                : null,
            'serialized_inventory_enabled' => $gate->serializedInventoryEnabled(),
            'show_product_code_on_receipt' => (bool) ($sales['show_product_code_on_receipt'] ?? false),
            'enable_centrix_as_mobile' => (bool) ($sales['enable_centrix_as_mobile'] ?? true),
            'as_mobile_approvals_enabled' => (bool) ($sales['as_mobile_approvals_enabled'] ?? false),
            'as_mobile_allow_org_switch' => (bool) ($sales['as_mobile_allow_org_switch'] ?? false),
            'as_mobile_home_cards' => $this->normalizeAsMobileHomeCards($sales['as_mobile_home_cards'] ?? null),
            'as_mobile_auto_generate_product_code' => (bool) ($sales['as_mobile_auto_generate_product_code'] ?? true),
            'enable_product_mixtures' => (bool) ($sales['enable_product_mixtures'] ?? false),
            'as_mobile_show_images' => array_key_exists('as_mobile_show_images', $customSales)
                ? (bool) $customSales['as_mobile_show_images']
                : $gate->asMobileShowImages(),
            'require_product_images' => (bool) ($sales['require_product_images'] ?? false),
            'as_mobile_ask_quantity_on_add' => (bool) ($sales['as_mobile_ask_quantity_on_add'] ?? false),
            'as_mobile_allow_price_update' => (bool) ($sales['as_mobile_allow_price_update'] ?? false),
            'as_mobile_price_adjustment_percent' => array_key_exists('as_mobile_price_adjustment_percent', $customSales)
                ? self::normalizeMobilePriceAdjustmentPercent($customSales['as_mobile_price_adjustment_percent'])
                : 20,
            'as_mobile_allow_price_decrease' => array_key_exists('as_mobile_allow_price_decrease', $customSales)
                ? filter_var($customSales['as_mobile_allow_price_decrease'], FILTER_VALIDATE_BOOLEAN)
                : true,
            'as_mobile_pos_mode' => self::resolveAsMobilePosMode($sales),
            'as_mobile_legacy_pos_mode' => (bool) ($sales['as_mobile_legacy_pos_mode'] ?? false),
            'as_mobile_show_order_items_by_line' => true,
            'as_mobile_post_login_screen' => in_array(
                (string) ($sales['as_mobile_post_login_screen'] ?? 'module_home'),
                ['module_home', 'operations_dashboard'],
                true,
            )
                ? (string) $sales['as_mobile_post_login_screen']
                : 'module_home',
            'mobile_enable_field_attendance' => (bool) ($sales['mobile_enable_field_attendance'] ?? false),
            'mobile_enable_driver_app' => (bool) ($distribution['mobile_enable_driver_app'] ?? true),
            'show_load_tonnage' => (bool) ($distribution['show_load_tonnage'] ?? false),
            'mobile_enable_driver_attendance' => (bool) ($distribution['mobile_enable_driver_attendance'] ?? false),
            'enable_mpesa_stk' => (bool) ($finance['enable_mpesa_stk'] ?? true),
            'enable_equity_bank' => (bool) ($finance['enable_equity_bank'] ?? true),
            'enable_kra_integration' => (bool) ($finance['enable_kra_integration'] ?? true),
            'enable_ai' => $gate->aiPlatformChatEnabled(),
            'enable_ai_chat' => $gate->aiPlatformChatEnabled(),
            'enable_ai_talk' => $gate->aiPlatformTalkEnabled(),
            'use_platform_gemini' => (bool) ($ai['use_platform_gemini'] ?? false),
            'enable_whatsapp_orders' => (bool) ($whatsapp['enable_whatsapp_orders'] ?? false),
            'enable_investors' => (bool) (($gate->moduleSettings('investors')['enable_investors'] ?? false)
                || ($org->enabled_modules['investors'] ?? false)),
            'enable_advanced_data_import' => (bool) ($admin['enable_advanced_data_import'] ?? false),
            'advanced_data_import_pages' => $importPages,
            'allow_duplicate_product_names' => (bool) ($admin['allow_duplicate_product_names'] ?? false),
            'stock_deduct_on' => $this->normalizeStockDeductOn(
                $sales['stock_deduct_on'] ?? null,
                (bool) ($sales['show_checkout_on_create_order'] ?? true),
                (bool) ($org->enabled_modules['sales.pos'] ?? false),
            ),
            'require_pos_till_float' => (bool) ($sales['require_pos_till_float'] ?? false),
            'require_as_mobile_till_float' => (bool) ($sales['require_as_mobile_till_float'] ?? false),
            'enable_pos_cash_rounding' => PosCashRoundingSettings::enabled($sales, $customSales),
            'pos_touch_search_keypad' => ($sales['pos_touch_search_keypad'] ?? true) !== false,
            'receipt_show_all_payment_methods' => (bool) ($sales['receipt_show_all_payment_methods'] ?? true),
            'require_backoffice_till_float' => (bool) ($sales['require_backoffice_till_float'] ?? false),
            'external_pos_layout' => in_array(($sales['external_pos_layout'] ?? 'modern'), ['modern', 'classic'], true)
                ? (string) $sales['external_pos_layout']
                : 'modern',
            'backoffice_product_search_mode' => in_array(
                strtolower((string) ($sales['backoffice_product_search_mode'] ?? 'indexeddb')),
                ['live', 'indexeddb'],
                true,
            )
                ? strtolower((string) $sales['backoffice_product_search_mode'])
                : 'indexeddb',
            'backoffice_order_edit_layout' => $this->normalizePosUiLayout(
                $sales['backoffice_order_edit_layout'] ?? 'modern',
            ),
            'classic_pos_theme_template' => ClassicPosThemeSettings::normalizeThemeTemplate(
                $sales['classic_pos_theme_template'] ?? ClassicPosThemeSettings::THEME_TEMPLATE_DEFAULT,
            ),
            'classic_pos_theme_colors' => ClassicPosThemeSettings::normalizeThemeColors(
                $sales['classic_pos_theme_colors'] ?? [],
            ),
            'erp_theme_template' => ClassicPosThemeSettings::resolveErpThemeTemplate($sales),
            'erp_theme_colors' => ClassicPosThemeSettings::resolveErpThemeColors($sales),
            'external_pos_theme_template' => ClassicPosThemeSettings::resolveExternalPosThemeTemplate($sales),
            'external_pos_theme_colors' => ClassicPosThemeSettings::resolveExternalPosThemeColors($sales),
            'hotel_pos_grid_columns' => \App\Services\Hospitality\HospitalityPosSettings::gridColumnsForOrganization($org),
            'hotel_pos_collect_payment' => \App\Services\Hospitality\HospitalityPosSettings::forOrganization($org)['hotel_pos_collect_payment'],
            'hotel_pos_catalog_limit' => \App\Services\Hospitality\HospitalityPosSettings::forOrganization($org)['hotel_pos_catalog_limit'],
            'hotel_pos_theme_template' => \App\Services\Hospitality\HospitalityPosSettings::forOrganization($org)['hotel_pos_theme_template'],
            'hospitality_services' => \App\Services\Hospitality\HospitalityServices::forOrganization($org),
            'hospitality_payment_workflow' => \App\Services\Hospitality\HospitalityPaymentWorkflow::forOrganization($org),
            'hotel_pos_payment_methods' => \App\Services\Hospitality\HospitalityPosPaymentMethods::forOrganization($org),
            'enable_mpesa_code' => (bool) ($sales['enable_mpesa_code'] ?? false),
            'enable_cheque_number' => (bool) ($sales['enable_cheque_number'] ?? false),
            'enable_pos_order_edit' => (bool) ($sales['enable_pos_order_edit'] ?? false),
            'enable_held_order_amount_paid' => (bool) ($sales['enable_held_order_amount_paid'] ?? false),
            'pos_combine_identical_lines' => ($sales['pos_combine_identical_lines'] ?? true) !== false,
            'append_same_day_customer_orders' => (bool) ($sales['append_same_day_customer_orders'] ?? false),
            'enable_backoffice_order_edit' => (bool) ($sales['enable_backoffice_order_edit'] ?? true),
            'backoffice_sections' => \App\Services\Erp\BackofficeSections::forOrganization($org),
            'sidebar_features' => $this->normalizeSidebarFeatureMap($sales['sidebar_features'] ?? []),
            'limit_sidebar_features' => (bool) ($sales['limit_sidebar_features'] ?? false),
            'sidebar_feature_overrides' => $this->normalizeSidebarFeatureMap(
                $sales['sidebar_feature_overrides'] ?? [],
            ),
            'edit_order_statuses' => $this->normalizeRequiredActionStatuses(
                $sales['edit_order_statuses'] ?? null,
                config('erp.module_settings_defaults.sales.edit_order_statuses', ['booked', 'pending', 'editable']),
            ),
            'hr_sections' => \App\Services\Erp\SetupProfileMenuService::storedGroup($sales, 'hr_sections', \App\Services\Erp\SetupProfileMenuService::HR_KEYS),
            'accounting_sections' => \App\Services\Erp\SetupProfileMenuService::storedGroup($sales, 'accounting_sections', \App\Services\Erp\SetupProfileMenuService::ACCOUNTING_KEYS),
            'print_invoice_statuses' => $this->normalizeOptionalActionStatuses(
                $sales['print_invoice_statuses'] ?? null,
            ),
            'collect_payment_statuses' => $this->normalizeRequiredActionStatuses(
                $sales['collect_payment_statuses'] ?? null,
                config('erp.module_settings_defaults.sales.collect_payment_statuses', ['unpaid', 'pending_payment']),
            ),
            'cancel_order_statuses' => $this->normalizeRequiredActionStatuses(
                $sales['cancel_order_statuses'] ?? null,
                OrderWorkflowService::defaultCancelOrderStatusesFromWorkflowConfig($workflow),
            ),
            'convert_to_paid_statuses' => $this->normalizeActionStatusList(
                $sales['convert_to_paid_statuses'] ?? [],
            ),
            'convert_to_unpaid_statuses' => $this->normalizeActionStatusList(
                $sales['convert_to_unpaid_statuses'] ?? [],
            ),
            'customer_return_statuses' => $this->normalizeRequiredActionStatuses(
                $sales['customer_return_statuses'] ?? null,
                config('erp.module_settings_defaults.sales.customer_return_statuses', ['paid', 'processed', 'delivered', 'completed']),
            ),
            'order_workflow' => $workflow,
            'reserve_stock_on_cart' => ($inventory['reserve_stock_on_cart'] ?? true) !== false,
            'cart_reservation_ttl_minutes' => min(
                15,
                max(0, (int) ($inventory['cart_reservation_ttl_minutes'] ?? 15)),
            ),
            'mobile_cart_reservation_ttl_minutes' => min(
                480,
                max(0, (int) ($inventory['mobile_cart_reservation_ttl_minutes'] ?? 30)),
            ),
            'enable_receive_batch_tracking' => (bool) ($inventory['enable_receive_batch_tracking'] ?? false),
            'order_expiry_enabled' => ($sales['order_expiry_enabled'] ?? true) !== false,
            'order_expiry_days' => max(1, min(90, (int) ($sales['order_expiry_days'] ?? 5))),
            'order_expiry_before_status' => (string) ($sales['order_expiry_before_status'] ?? 'processed'),
            'order_cancellation_enabled' => ($sales['order_cancellation_enabled'] ?? true) !== false,
            'orders_list_default_days' => $this->normalizeOrdersListDefaultDays($sales['orders_list_default_days'] ?? null),
            'enable_shop_debtors' => ($sales['enable_shop_debtors'] ?? true) !== false,
            'shop_debtors_default_days' => $this->normalizeShopDebtorsDefaultDays(
                $sales['shop_debtors_default_days'] ?? null,
            ),
            'reports_default_date_range_days' => $this->normalizeReportsDefaultDateRangeDays(
                $sales['reports_default_date_range_days'] ?? null,
            ),
            'orders_list_search_days' => $this->normalizeOrdersListSearchDays(
                $sales['orders_list_search_days'] ?? null,
                $this->normalizeOrdersListDefaultDays($sales['orders_list_default_days'] ?? null),
            ),
            'orders_list_sort' => $this->normalizeOrdersListSort($sales['orders_list_sort'] ?? null),
            'orders_list_visible_columns' => $this->normalizeOrdersListVisibleColumns(
                $sales['orders_list_visible_columns'] ?? null,
            ),
            'orders_list_visible_columns_by_queue' => $this->normalizeOrdersListVisibleColumnsByQueue(
                $sales['orders_list_visible_columns_by_queue'] ?? null,
            ),
        ];
    }

    public function mobileOrdersEnabledForOrganization(Organization $org): bool
    {
        return (bool) ($this->salesPlatformConfigForOrganization($org)['enable_mobile_orders'] ?? true);
    }

    /**
     * @param  array<string, bool>  $enabledModules
     * @param  array<string, mixed>  $salesPlatform
     * @return array<string, bool>
     */
    public function reconcileEnabledModules(Organization $org, array $enabledModules, array $salesPlatform = []): array
    {
        $mobileOrders = array_key_exists('enable_mobile_orders', $salesPlatform)
            ? (bool) $salesPlatform['enable_mobile_orders']
            : $this->mobileOrdersEnabledForOrganization($org);

        if (! $mobileOrders) {
            $enabledModules['sales.mobile'] = false;
        } else {
            $enabledModules['sales.mobile'] = true;
        }

        if (($enabledModules['distribution'] ?? false) && ! $mobileOrders) {
            throw ValidationException::withMessages([
                'enabled_modules' => ['Distribution requires mobile orders to be enabled for this organization.'],
            ]);
        }

        if ($enabledModules['sales.pos'] ?? false) {
            $enabledModules = array_merge($enabledModules, [
                'sales' => true,
                'sales.pos' => true,
                'sales.backend' => true,
                'sales.dashboard' => true,
                'sales.reports' => true,
                'inventory' => true,
                'inventory.dashboard' => true,
                'inventory.reports' => true,
                'customers_suppliers' => true,
                'customers_suppliers.reports' => true,
            ]);
        }

        $enabledModules['centrix_payments'] = false;
        $enabledModules['centrix_payments.reports'] = false;

        return $enabledModules;
    }

    /**
     * Strip keys tenant managers cannot change via org settings API.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function filterOrgManagerSalesPayload(array $data, ?CapabilityGate $gate = null): array
    {
        foreach ($this->platformControlledSalesKeys() as $key) {
            unset($data[$key]);
        }
        unset($data['order_workflow']);
        unset(
            $data['edit_order_statuses'],
            $data['print_invoice_statuses'],
            $data['collect_payment_statuses'],
            $data['cancel_order_statuses'],
            $data['customer_return_statuses'],
        );

        if ($gate && ! $gate->mobileSalesEnabled()) {
            foreach (array_keys($data) as $key) {
                if (
                    str_starts_with($key, 'mobile_')
                    || $key === 'enable_mobile_orders'
                    || str_starts_with($key, 'enable_mobile_orders_')
                ) {
                    unset($data[$key]);
                }
            }
        }

        if ($gate && ! $gate->driverMobileEnabled()) {
            unset($data['mobile_enable_driver_app'], $data['mobile_enable_driver_attendance']);
        }

        if ($gate && ! $gate->mpesaStkPlatformEnabled()) {
            unset($data['enable_mpesa_amount'], $data['enable_mpesa_code']);
        }

        if ($gate && ! $gate->equityBankPlatformEnabled()) {
            unset($data['enable_equity_bank']);
        }

        return $data;
    }

    /**
     * Strip keys tenant managers cannot change via org inventory settings API.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function filterOrgManagerInventoryPayload(array $data): array
    {
        foreach ($this->platformControlledInventoryKeys() as $key) {
            unset($data[$key]);
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function filterOrgManagerDistributionPayload(array $data): array
    {
        foreach ($this->platformControlledDistributionKeys() as $key) {
            unset($data[$key]);
        }
        unset($data['enable_distribution_ops']);

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function filterOrgManagerFinancePayload(array $data, ?CapabilityGate $gate = null): array
    {
        foreach ($this->platformControlledFinanceKeys() as $key) {
            unset($data[$key]);
        }

        if (isset($data['enable_kra_device']) && ! $this->kraIntegrationAllowedForPayload($data)) {
            unset(
                $data['enable_kra_device'],
                $data['enable_kra_agent'],
                $data['kra_device_ip'],
                $data['kra_direct_device_ip'],
                $data['kra_agent_comstore_url'],
                $data['kra_comstore_api_key'],
                $data['kra_serial_number'],
                $data['kra_pin_number'],
            );
        }

        if (isset($data['mpesa']) && is_array($data['mpesa'])) {
            if ($gate && ! $gate->mpesaStkPlatformEnabled()) {
                unset($data['mpesa']);
            } elseif (! $this->mpesaStkAllowedForPayload($data)) {
                unset($data['mpesa']);
            }
        }

        if (isset($data['equity']) && is_array($data['equity'])) {
            if ($gate && ! $gate->equityBankPlatformEnabled()) {
                unset($data['equity']);
            }
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function filterOrgManagerAiPayload(array $data, CapabilityGate $gate): array
    {
        foreach ($this->platformControlledAiKeys() as $key) {
            unset($data[$key]);
        }

        if (! $gate->aiPlatformChatEnabled()) {
            unset($data['enabled'], $data['api_key'], $data['model'], $data['base_url'], $data['provider']);
        }
        if (! $gate->aiPlatformTalkEnabled()) {
            unset($data['talk_enabled']);
        }

        // Platform selects free AI for the org; tenants choose platform vs own key via use_platform_ai.
        unset($data['use_platform_gemini'], $data['enable_ai'], $data['enable_ai_chat'], $data['enable_ai_talk'], $data['tools']);

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function filterOrgManagerWhatsappPayload(array $data, CapabilityGate $gate): array
    {
        foreach ($this->platformControlledWhatsappKeys() as $key) {
            unset($data[$key]);
        }

        if (! $gate->whatsappPlatformEnabled()) {
            unset(
                $data['enabled'],
                $data['agent_name'],
                $data['display_phone'],
                $data['phone_number_id'],
                $data['waba_id'],
                $data['access_token'],
                $data['bot_user_id'],
                $data['branch_id'],
                $data['graph_api_version'],
            );
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function mpesaStkAllowedForPayload(array $data): bool
    {
        if (array_key_exists('enable_mpesa_stk', $data)) {
            return (bool) $data['enable_mpesa_stk'];
        }

        return true;
    }

    /**
     * @return array<string, bool>
     */
    protected function normalizeSidebarFeatureMap(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $features = [];
        foreach ($raw as $key => $enabled) {
            if (is_string($key) && $key !== '') {
                $features[$key] = filter_var($enabled, FILTER_VALIDATE_BOOLEAN);
            }
        }

        return $features;
    }

    /**
     * @return array<string, bool>
     */
    protected function normalizeAsMobileHomeCards(mixed $raw): array
    {
        $defaults = config('erp.module_settings_defaults.sales.as_mobile_home_cards', []);
        $cards = [];
        foreach ($defaults as $key => $default) {
            $value = is_array($raw) && array_key_exists($key, $raw) ? $raw[$key] : $default;
            $cards[$key] = filter_var($value, FILTER_VALIDATE_BOOLEAN);
        }

        return $cards;
    }

    /**
     * @return array<string, string>|string
     */
    public function normalizeStockDeductOn(
        mixed $value,
        bool $posCheckoutOnCreate = true,
        bool $externalPosEnabled = true,
    ): array|string {
        $allowed = ['order_created', 'order_completed', 'trip_pick', 'trip_load', 'trip_depart'];
        $defaults = [
            'pos' => 'order_created',
            'mobile' => 'order_completed',
            'backend' => 'order_completed',
        ];

        if (is_string($value) && in_array($value, $allowed, true)) {
            $map = ['pos' => $value, 'mobile' => $value, 'backend' => $value];
        } elseif (is_array($value)) {
            $map = $defaults;
            foreach (['pos', 'mobile', 'backend'] as $channel) {
                $timing = (string) ($value[$channel] ?? '');
                if (in_array($timing, $allowed, true)) {
                    $map[$channel] = $timing;
                }
            }
        } else {
            $map = $defaults;
        }

        if ($externalPosEnabled && $posCheckoutOnCreate) {
            $map['pos'] = 'order_created';
        }

        return $map;
    }

    public function normalizeOrdersListDefaultDays(mixed $value): int
    {
        $days = (int) $value;

        if ($days < 1) {
            return 14;
        }

        return min(90, $days);
    }

    public function normalizeShopDebtorsDefaultDays(mixed $value): int
    {
        $days = (int) $value;

        if ($days < 1) {
            return 30;
        }

        return min(90, $days);
    }

    public function normalizeReportsDefaultDateRangeDays(mixed $value): int
    {
        $days = (int) $value;

        if ($days < 1) {
            return 30;
        }

        return min(90, $days);
    }

    /**
     * Search window (days). Never narrower than the default list filter window.
     */
    public function normalizeOrdersListSearchDays(mixed $value, ?int $defaultListDays = null): int
    {
        $minDays = max(1, (int) ($defaultListDays ?? 14));
        $days = (int) $value;

        if ($days < 1) {
            $days = max(30, $minDays);
        }

        return min(90, max($minDays, $days));
    }

    public function normalizeOrdersListSort(mixed $value): string
    {
        $allowed = ['-created_at', 'created_at', '-order_num', 'order_num'];
        $sort = (string) ($value ?? '-created_at');

        return in_array($sort, $allowed, true) ? $sort : '-created_at';
    }

    /**
     * @return list<string>
     */
    public function normalizeOrdersListVisibleColumns(mixed $value): array
    {
        $allowed = [
            'order',
            'customer',
            'branch',
            'route',
            'delivery_date',
            'connectivity',
            'amount',
            'amount_paid',
            'balance',
            'discount',
            'vat',
            'status',
            'method',
            'source',
            'placed_by',
        ];
        $incoming = is_array($value)
            ? $value
            : config('erp.module_settings_defaults.sales.orders_list_visible_columns', $allowed);

        $seen = [];
        $out = [];
        foreach ($incoming as $item) {
            $key = trim((string) $item);
            if ($key === '' || isset($seen[$key]) || ! in_array($key, $allowed, true)) {
                continue;
            }
            $seen[$key] = true;
            $out[] = $key;
        }

        return $out;
    }

    /**
     * @return array<string, list<string>>
     */
    public function normalizeOrdersListVisibleColumnsByQueue(mixed $value): array
    {
        $allowedQueues = [
            'all',
            'booked',
            'pending',
            'unpaid',
            'pending_payment',
            'paid',
            'processed',
            'delivered',
            'completed',
            'mobile',
            'whatsapp',
            'pending_approval',
            'editable',
            'cancelled',
            'expired',
        ];
        if (! is_array($value)) {
            return [];
        }

        $out = [];
        foreach ($value as $queue => $columns) {
            $key = trim((string) $queue);
            if ($key === '' || ! in_array($key, $allowedQueues, true)) {
                continue;
            }
            $out[$key] = $this->normalizeOrdersListVisibleColumns($columns);
        }

        return $out;
    }

    /**
     * Required action stage list (edit / collect). Empty input falls back to defaults.
     *
     * @param  list<string>|null  $fallback
     * @return list<string>
     */
    public function normalizeRequiredActionStatuses(mixed $value, array $fallback): array
    {
        $normalized = $this->normalizeActionStatusList($value);
        if ($normalized === []) {
            return array_values(array_unique(array_map('strval', $fallback)));
        }

        return $normalized;
    }

    /**
     * Optional action stage list (print). Empty / null means all stages allowed.
     *
     * @return list<string>|null
     */
    public function normalizeOptionalActionStatuses(mixed $value): ?array
    {
        if ($value === null || $value === '' || $value === []) {
            return null;
        }

        $normalized = $this->normalizeActionStatusList($value);

        return $normalized === [] ? null : $normalized;
    }

    /**
     * @return list<string>
     */
    protected function normalizeActionStatusList(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $allowed = OrderWorkflowService::actionStageKeys();
        $out = [];
        $seen = [];
        foreach ($value as $status) {
            $key = strtolower(trim((string) $status));
            if ($key === '' || isset($seen[$key]) || ! in_array($key, $allowed, true)) {
                continue;
            }
            $seen[$key] = true;
            $out[] = $key;
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function kraIntegrationAllowedForPayload(array $data): bool
    {
        if (array_key_exists('enable_kra_integration', $data)) {
            return (bool) $data['enable_kra_integration'];
        }

        return true;
    }

    protected function normalizePosUiLayout(mixed $layout): string
    {
        $value = strtolower(trim((string) $layout));

        return in_array($value, ['modern', 'classic'], true) ? $value : 'modern';
    }
}
