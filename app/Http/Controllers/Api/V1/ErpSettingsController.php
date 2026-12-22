<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\SystemSetting;
use App\Services\Accounting\QuickBooksSettingsResolver;
use App\Services\Auth\SecuritySettingsResolver;
use App\Services\Erp\CapabilityGate;
use App\Services\Erp\ErpContext;
use App\Services\Erp\GeneralSettingsResolver;
use App\Services\Erp\OrderWorkflowService;
use App\Services\Hr\HrPayrollSettingsResolver;
use App\Services\Inventory\StockLocationResolver;
use App\Services\Mpesa\MpesaSettingsResolver;
use App\Services\Notifications\NotificationSettingsResolver;
use App\Services\OrganizationPlatformConfigService;
use App\Services\Print\LocalPrintingSettingsResolver;
use App\Services\Purchasing\ProcurementSettingsResolver;
use App\Services\Sales\ReceiptPaymentDetailsResolver;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ErpSettingsController extends Controller
{
    public function __construct(
        protected ErpContext $erp,
        protected OrganizationPlatformConfigService $platformConfig,
    ) {}

    public function sales(Request $request)
    {
        $user = $request->user();
        $org = $this->erp->resolveOrganization($request);
        $gate = $this->erp->gateForRequest($request);

        $system = SystemSetting::query()
            ->where('organization_id', $org->id)
            ->orderBy('id')
            ->first();

        $sales = $gate->moduleSettings('sales');
        $sales['order_workflow'] = OrderWorkflowService::forGate($gate)->config();
        $sales['pricing_formulas'] = \App\Services\Sales\PricingFormulaSettings::normalize(
            $sales['pricing_formulas'] ?? null,
        );
        $sales['pricing_formula_defaults'] = \App\Services\Sales\PricingFormulaSettings::defaults();
        $sales['pricing_formula_placeholders'] = \App\Services\Sales\PricingFormulaSettings::placeholdersByKey();
        $sales['pricing_formula_examples'] = \App\Services\Sales\PricingFormulaSettings::examplesByKey();

        return response()->json([
            'sales' => $sales,
            'allow_negative_stock' => (bool) ($system?->allow_below_stock ?? false),
        ]);
    }

    public function previewPricingFormula(Request $request)
    {
        $org = $this->erp->resolveOrganization($request);
        $data = $request->validate([
            'product_code' => 'required|string|max:64',
            'qty' => 'required|numeric|min:0.0001',
            'is_retail' => 'sometimes|boolean',
            'route_id' => 'nullable|integer',
            'pricing_formulas' => 'sometimes|array',
            'pricing_formulas.retail_line' => 'sometimes|nullable|string|max:250',
            'pricing_formulas.wholesale_line' => 'sometimes|nullable|string|max:250',
            'pricing_formulas.route_retail' => 'sometimes|nullable|string|max:250',
            'pricing_formulas.route_wholesale' => 'sometimes|nullable|string|max:250',
        ]);

        $product = \App\Models\Product::query()
            ->where('organization_id', $org->id)
            ->where('product_code', $data['product_code'])
            ->firstOrFail();

        $formulas = array_key_exists('pricing_formulas', $data)
            ? \App\Services\Sales\PricingFormulaSettings::normalizeForSave($data['pricing_formulas'])
            : null;

        $preview = app(\App\Services\Sales\PosLinePricingService::class)->previewLine(
            $product,
            (float) $data['qty'],
            (bool) ($data['is_retail'] ?? true),
            isset($data['route_id']) ? (int) $data['route_id'] : null,
            (int) $org->id,
            $formulas,
        );

        return response()->json(['preview' => $preview]);
    }

    public function updateSales(Request $request)
    {
        $user = $request->user();
        $org = $this->erp->resolveOrganization($request);
        $gate = $this->erp->gateForRequest($request);
        if ($request->exists('centrix_mobile_theme')) {
            abort_unless(
                $user->is_admin,
                403,
                'Only organization administrators can set the Centrix mobile theme.',
            );
        }

        $salesKeys = [
            'allow_sell_from_shop',
            'allow_sell_from_store',
            'enable_retail_pricing',
            'enable_retail_package_selling',
            'allow_discounts',
            'allow_edit_line_discount',
            'allow_pos_edit_line_discount',
            'enable_order_discount',
            'discount_approval_enabled',
            'discount_approval_enabled_mobile',
            'discount_approval_enabled_backoffice',
            'discount_approval_threshold_percent',
            'order_cancellation_approval_enabled',
            'enable_vouchers',
            'enable_redeemable_points',
            'point_cash_value',
            'points_earn_per_kes',
            'allow_edit_unit_price',
            'allow_pos_edit_unit_price',
            'enable_barcode_scanner',
            'enable_vat',
            'default_tax_rate',
            'enable_cash_amount',
            'enable_mpesa_amount',
            'enable_mpesa_code',
            'enable_bank_select',
            'enable_equity_bank',
            'enable_kcb_bank',
            'enable_other_bank',
            'other_bank_name',
            'enable_bank_amount',
            'enable_cheque',
            'enable_cheque_number',
            'enable_payment_date',
            'enable_credit_payment',
            'enable_shop_debtors',
            'allow_credit_pay_now',
            'show_checkout_on_create_order',
            'enable_checkout_customer_name',
            'enable_checkout_customer_phone',
            'enable_pos_auto_continue_after_print',
            'retail_shop_wholesale_store_stock',
            'add_route_markup_prices',
            'backoffice_order_type_mode',
            'pos_order_type_mode',
            'enable_mobile_orders',
            'mobile_enable_checkout_location_verification',
            'mobile_allow_offline_orders',
            'mobile_checkout_location_radius_metres',
            'mobile_checkout_mode',
            'mobile_product_list_mode',
            'mobile_enable_field_attendance',
            'mobile_show_customer_phone',
            'mobile_sheets_default_days',
            'require_pos_till_float',
            'require_as_mobile_till_float',
            'require_backoffice_till_float',
            'blind_till_close',
            'default_submit_kra',
            'order_document_type',
            'show_invoice_receipt_title',
            'receipt_title_alignment',
            'show_invoice_vat_details',
            'receipt_title_font_size',
            'invoice_valid_days',
            'receipt_copies',
            'show_branch_on_receipt',
            'show_full_package_uom_on_documents',
            'stock_deduct_on',
            'orders_list_default_days',
            'reports_default_date_range_days',
            'shop_debtors_default_days',
            'orders_list_search_days',
            'orders_list_sort',
            'show_receipt_payment_details',
            'show_receipt_payment_section',
            'show_invoice_payment_details',
            'show_invoice_extra_header_details',
            'use_same_payment_details_for_routes',
            'pos_receipt_payment_details',
            'route_receipt_payment_details',
            'invoice_payment_details',
            'invoice_print_delivery_terms',
            'invoice_print_footer_lines',
            'show_print_proforma_invoice_option',
            'invoice_document_template',
            'proforma_document_template',
            'proforma_valid_days',
            'show_proforma_payment_details',
            'proforma_payment_details',
            'use_same_print_phones_for_proforma',
            'proforma_print_phones',
            'show_proforma_terms',
            'proforma_print_terms',
            'show_proforma_vat_note',
            'proforma_vat_note',
            'show_proforma_signatures',
            'proforma_confirmed_by',
            'show_proforma_banner',
            'proforma_banner_text',
            'show_proforma_customer_pin',
            'show_proforma_our_pin',
            'show_proforma_valid_until',
            'show_proforma_payment_terms',
            'show_proforma_totals_breakdown',
            'classic_pos_theme_template',
            'classic_pos_theme_colors',
            'centrix_mobile_theme',
            'erp_theme_template',
            'erp_theme_colors',
            'external_pos_theme_template',
            'external_pos_theme_colors',
            'external_pos_layout',
            'backoffice_order_edit_layout',
            'enable_pos_cash_rounding',
            'receipt_show_all_payment_methods',
            'receipt_print_show_all_payment_methods',
            'enable_pos_order_edit',
            'enable_held_order_amount_paid',
            'pos_combine_identical_lines',
            'enable_backoffice_order_edit',
            'pricing_formulas',
        ];

        $statusRule = Rule::in(OrderWorkflowService::ALL_STATUSES);

        $rules = [
            'allow_negative_stock' => 'sometimes|boolean',
            'other_bank_name' => 'sometimes|string|max:100',
            'pos_order_type_mode' => 'sometimes|in:normal,route,toggle',
            'backoffice_order_type_mode' => 'sometimes|in:normal,route,toggle',
            'pricing_formulas' => 'sometimes|array',
            'pricing_formulas.retail_line' => 'sometimes|nullable|string|max:250',
            'pricing_formulas.wholesale_line' => 'sometimes|nullable|string|max:250',
            'pricing_formulas.route_retail' => 'sometimes|nullable|string|max:250',
            'pricing_formulas.route_wholesale' => 'sometimes|nullable|string|max:250',
            'order_document_type' => 'sometimes|in:receipt,invoice,both',
            'classic_pos_theme_template' => 'sometimes|string|in:'.implode(',', \App\Services\Sales\ClassicPosThemeSettings::THEME_TEMPLATES),
            'classic_pos_theme_colors' => 'sometimes|array',
            'classic_pos_theme_colors.workspace' => 'sometimes|nullable|string|max:9',
            'classic_pos_theme_colors.header' => 'sometimes|nullable|string|max:9',
            'classic_pos_theme_colors.footer' => 'sometimes|nullable|string|max:9',
            'classic_pos_theme_colors.button' => 'sometimes|nullable|string|max:9',
            'classic_pos_theme_colors.select' => 'sometimes|nullable|string|max:9',
            'centrix_mobile_theme' => 'sometimes|nullable|array:id,name,description,primary,secondary,canvas,appBar',
            ...\App\Services\Sales\ClassicPosThemeSettings::themeTemplateValidationRules('erp_theme_template'),
            ...\App\Services\Sales\ClassicPosThemeSettings::themeColorsValidationRules('erp_theme_colors'),
            ...\App\Services\Sales\ClassicPosThemeSettings::themeTemplateValidationRules('external_pos_theme_template'),
            ...\App\Services\Sales\ClassicPosThemeSettings::themeColorsValidationRules('external_pos_theme_colors'),
            'external_pos_layout' => 'sometimes|in:modern,classic',
            'backoffice_order_edit_layout' => 'sometimes|in:modern,classic',
            'invoice_valid_days' => 'sometimes|integer|min:0|max:365',
            'order_workflow' => 'sometimes|array',
            'order_workflow.steps' => 'sometimes|array',
            'order_workflow.steps.*.status' => ['required_with:order_workflow.steps', 'string', $statusRule],
            'order_workflow.steps.*.label' => 'sometimes|string|max:60',
            'order_workflow.steps.*.enabled' => 'sometimes|boolean',
            'order_workflow.transitions' => 'sometimes|array',
            'order_workflow.save_status' => 'sometimes|array',
            'order_workflow.save_status.pos' => ['sometimes', 'string', $statusRule],
            'order_workflow.save_status.mobile' => ['sometimes', 'string', $statusRule],
            'order_workflow.save_status.backend' => ['sometimes', 'string', $statusRule],
            'order_workflow.checkout' => 'sometimes|array',
            'order_workflow.checkout.partial' => ['sometimes', 'string', $statusRule],
            'order_workflow.checkout.full_paid' => 'sometimes|array',
            'order_workflow.checkout.full_paid.pos' => ['sometimes', 'string', $statusRule],
            'order_workflow.checkout.full_paid.mobile' => ['sometimes', 'string', $statusRule],
            'order_workflow.checkout.full_paid.backend' => ['sometimes', 'string', $statusRule],
            'order_workflow.checkout.unpaid' => 'sometimes|array',
            'order_workflow.checkout.unpaid.pos' => ['sometimes', 'string', $statusRule],
            'order_workflow.checkout.unpaid.mobile' => ['sometimes', 'string', $statusRule],
            'order_workflow.checkout.unpaid.backend' => ['sometimes', 'string', $statusRule],
            'order_workflow.deduct_stock_on' => 'sometimes',
            'order_workflow.deduct_stock_on.pos' => ['sometimes', 'string', $statusRule],
            'order_workflow.deduct_stock_on.mobile' => ['sometimes', 'string', $statusRule],
            'order_workflow.deduct_stock_on.backend' => ['sometimes', 'string', $statusRule],
            'order_workflow.reserve_stock_on' => 'sometimes',
            'order_workflow.reserve_stock_on.pos' => ['sometimes', 'string', $statusRule],
            'order_workflow.reserve_stock_on.mobile' => ['sometimes', 'string', $statusRule],
            'order_workflow.reserve_stock_on.backend' => ['sometimes', 'string', $statusRule],
            'receipt_copies' => 'sometimes|integer|min:1|max:10',
            'stock_deduct_on' => 'sometimes',
            'stock_deduct_on.pos' => 'sometimes|in:order_created,order_completed,trip_pick,trip_load,trip_depart',
            'stock_deduct_on.mobile' => 'sometimes|in:order_created,order_completed,trip_pick,trip_load,trip_depart',
            'stock_deduct_on.backend' => 'sometimes|in:order_created,order_completed,trip_pick,trip_load,trip_depart',
            'orders_list_default_days' => 'sometimes|integer|min:1|max:90',
            'reports_default_date_range_days' => 'sometimes|integer|min:1|max:90',
            'shop_debtors_default_days' => 'sometimes|integer|min:1|max:90',
            'orders_list_search_days' => 'sometimes|integer|min:1|max:90',
            'discount_approval_threshold_percent' => 'sometimes|numeric|min:0|max:100',
            'orders_list_sort' => 'sometimes|in:-created_at,created_at,-order_num,order_num',
            'mobile_checkout_location_radius_metres' => 'sometimes|numeric|min:1|max:500',
            'mobile_checkout_mode' => 'sometimes|in:save_only,payment,ask',
            'mobile_product_list_mode' => 'sometimes|in:in_stock_only,all_products',
            'mobile_sheets_default_days' => 'sometimes|integer|min:1|max:90',
            'show_receipt_payment_details' => 'sometimes|boolean',
            'show_receipt_payment_section' => 'sometimes|boolean',
            'show_invoice_payment_details' => 'sometimes|boolean',
            'show_invoice_extra_header_details' => 'sometimes|boolean',
            'enable_vat' => 'sometimes|boolean',
            'show_invoice_vat_details' => 'sometimes|boolean',
            'receipt_title_font_size' => 'sometimes|integer|min:8|max:24',
            'receipt_title_alignment' => 'sometimes|in:left,center,right',
            'receipt_print_show_all_payment_methods' => 'sometimes|boolean',
            'use_same_payment_details_for_routes' => 'sometimes|boolean',
            'invoice_print_delivery_terms' => 'sometimes|nullable|string|max:4000',
            'invoice_print_footer_lines' => 'sometimes|nullable|string|max:4000',
            'show_print_proforma_invoice_option' => 'sometimes|boolean',
            'invoice_document_template' => 'sometimes|string|max:40',
            'proforma_document_template' => 'sometimes|string|max:40',
            'proforma_valid_days' => 'sometimes|integer|min:0|max:365',
            'show_proforma_payment_details' => 'sometimes|boolean',
            'use_same_print_phones_for_proforma' => 'sometimes|boolean',
            'show_proforma_terms' => 'sometimes|boolean',
            'proforma_print_terms' => 'sometimes|nullable|string|max:4000',
            'show_proforma_vat_note' => 'sometimes|boolean',
            'proforma_vat_note' => 'sometimes|nullable|string|max:500',
            'show_proforma_signatures' => 'sometimes|boolean',
            'proforma_confirmed_by' => 'sometimes|nullable|string|max:120',
            'show_proforma_banner' => 'sometimes|boolean',
            'proforma_banner_text' => 'sometimes|nullable|string|max:500',
            'show_proforma_customer_pin' => 'sometimes|boolean',
            'show_proforma_our_pin' => 'sometimes|boolean',
            'show_proforma_valid_until' => 'sometimes|boolean',
            'show_proforma_payment_terms' => 'sometimes|boolean',
            'show_proforma_totals_breakdown' => 'sometimes|boolean',
            'proforma_print_phones' => 'sometimes|nullable|array',
            'proforma_print_phones.tel1' => 'sometimes|nullable|string|max:40',
            'proforma_print_phones.tel2' => 'sometimes|nullable|string|max:40',
            ...ReceiptPaymentDetailsResolver::validationRules('pos_receipt_payment_details'),
            ...ReceiptPaymentDetailsResolver::validationRules('route_receipt_payment_details'),
            ...ReceiptPaymentDetailsResolver::validationRules('invoice_payment_details'),
            ...ReceiptPaymentDetailsResolver::validationRules('proforma_payment_details'),
        ];
        if ($request->exists('centrix_mobile_theme') && $request->input('centrix_mobile_theme') !== null) {
            $rules += [
                'centrix_mobile_theme.id' => ['required', 'string', 'max:80', 'regex:/^[A-Za-z0-9_-]+$/'],
                'centrix_mobile_theme.name' => 'required|string|max:40',
                'centrix_mobile_theme.description' => 'required|string|max:120',
                'centrix_mobile_theme.primary' => ['required', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
                'centrix_mobile_theme.secondary' => ['required', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
                'centrix_mobile_theme.canvas' => ['required', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
                'centrix_mobile_theme.appBar' => ['required', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            ];
        }
        foreach ($salesKeys as $key) {
            // Do not overwrite any rules that were explicitly defined above
            if (array_key_exists($key, $rules)) {
                continue;
            }
            if (in_array($key, ['other_bank_name', 'pos_order_type_mode', 'backoffice_order_type_mode', 'order_document_type', 'classic_pos_theme_template', 'erp_theme_template', 'external_pos_theme_template'], true)) {
                continue;
            }
            if (in_array($key, ['point_cash_value', 'points_earn_per_kes'], true)) {
                $rules[$key] = 'sometimes|numeric|min:0';

                continue;
            }
            if ($key === 'mobile_checkout_location_radius_metres') {
                continue;
            }
            $rules[$key] = str_starts_with($key, 'default_tax')
                ? 'sometimes|numeric|min:0|max:100'
                : 'sometimes|boolean';
        }

        $data = $request->validate($rules);

        if (! $user->is_super_admin) {
            $data = $this->platformConfig->filterOrgManagerSalesPayload($data, $gate);
        }

        $currentSales = $gate->moduleSettings('sales');
        $nextSales = array_merge($currentSales, array_filter(
            $data,
            fn ($key) => in_array($key, $salesKeys, true),
            ARRAY_FILTER_USE_KEY
        ));
        $nextSales['enable_checkout_customer_phone'] =
            (bool) ($nextSales['enable_checkout_customer_name'] ?? false)
            && (bool) ($nextSales['enable_checkout_customer_phone'] ?? false);
        if (($nextSales['enable_shop_debtors'] ?? true) === false) {
            $nextSales['enable_credit_payment'] = false;
        }

        if (array_key_exists('classic_pos_theme_template', $data) || $request->exists('classic_pos_theme_template')) {
            $nextSales['classic_pos_theme_template'] = \App\Services\Sales\ClassicPosThemeSettings::normalizeThemeTemplate(
                $data['classic_pos_theme_template'] ?? $request->input('classic_pos_theme_template'),
            );
        }
        // Empty `{}` / `[]` must clear overrides — Laravel may omit empty arrays from validated().
        if (array_key_exists('classic_pos_theme_colors', $data) || $request->exists('classic_pos_theme_colors')) {
            $nextSales['classic_pos_theme_colors'] = \App\Services\Sales\ClassicPosThemeSettings::normalizeThemeColors(
                $data['classic_pos_theme_colors'] ?? $request->input('classic_pos_theme_colors'),
            );
        }
        if (array_key_exists('centrix_mobile_theme', $data)) {
            $theme = $data['centrix_mobile_theme'];
            if (is_array($theme)) {
                foreach (['primary', 'secondary', 'canvas', 'appBar'] as $colorKey) {
                    $theme[$colorKey] = strtolower($theme[$colorKey]);
                }
            }
            $nextSales['centrix_mobile_theme'] = $theme;
        }

        if (array_key_exists('erp_theme_template', $data) || $request->exists('erp_theme_template')) {
            $nextSales['erp_theme_template'] = \App\Services\Sales\ClassicPosThemeSettings::normalizeThemeTemplate(
                $data['erp_theme_template'] ?? $request->input('erp_theme_template'),
            );
        }
        if (array_key_exists('erp_theme_colors', $data) || $request->exists('erp_theme_colors')) {
            $nextSales['erp_theme_colors'] = \App\Services\Sales\ClassicPosThemeSettings::normalizeThemeColors(
                $data['erp_theme_colors'] ?? $request->input('erp_theme_colors'),
            );
        }

        if (array_key_exists('external_pos_theme_template', $data) || $request->exists('external_pos_theme_template')) {
            $nextSales['external_pos_theme_template'] = \App\Services\Sales\ClassicPosThemeSettings::normalizeThemeTemplate(
                $data['external_pos_theme_template'] ?? $request->input('external_pos_theme_template'),
            );
        }
        if (array_key_exists('external_pos_theme_colors', $data) || $request->exists('external_pos_theme_colors')) {
            $nextSales['external_pos_theme_colors'] = \App\Services\Sales\ClassicPosThemeSettings::normalizeThemeColors(
                $data['external_pos_theme_colors'] ?? $request->input('external_pos_theme_colors'),
            );
        }

        if (array_key_exists('external_pos_layout', $data) || $request->exists('external_pos_layout')) {
            $layout = strtolower(trim((string) ($data['external_pos_layout'] ?? $request->input('external_pos_layout'))));
            $nextSales['external_pos_layout'] = in_array($layout, ['modern', 'classic'], true)
                ? $layout
                : 'modern';
        }

        if (array_key_exists('backoffice_order_edit_layout', $data) || $request->exists('backoffice_order_edit_layout')) {
            $layout = strtolower(trim((string) ($data['backoffice_order_edit_layout'] ?? $request->input('backoffice_order_edit_layout'))));
            $nextSales['backoffice_order_edit_layout'] = in_array($layout, ['modern', 'classic'], true)
                ? $layout
                : 'modern';
        }

        if (array_key_exists('order_workflow', $data) && is_array($data['order_workflow']) && $user->is_super_admin) {
            $workflowService = OrderWorkflowService::forGate($gate);
            $defaults = config('erp.default_order_workflow', []);
            $nextSales['order_workflow'] = $workflowService->normalize(
                $workflowService->mergeWorkflowConfig($defaults, $data['order_workflow']),
            );
        }

        $this->assertValidStockSourceSettings($nextSales);
        $this->normalizeStockSourceSettings($nextSales);

        if (array_key_exists('pricing_formulas', $data)) {
            $nextSales['pricing_formulas'] = \App\Services\Sales\PricingFormulaSettings::normalizeForSave(
                $data['pricing_formulas'],
            );
        }

        if (empty($nextSales['add_route_markup_prices'])) {
            $nextSales['pos_order_type_mode'] = 'normal';
            $nextSales['backoffice_order_type_mode'] = 'normal';
        } elseif (
            empty($nextSales['backoffice_order_type_mode'])
            || ! in_array($nextSales['backoffice_order_type_mode'], ['normal', 'route', 'toggle'], true)
        ) {
            $nextSales['backoffice_order_type_mode'] = 'toggle';
        }

        if (empty($nextSales['allow_edit_unit_price'])) {
            $nextSales['allow_pos_edit_unit_price'] = false;
        }

        if (empty($nextSales['mobile_enable_checkout_location_verification'])) {
            $nextSales['mobile_allow_offline_orders'] = false;
        }

        if (array_key_exists('mobile_checkout_location_radius_metres', $data)) {
            $nextSales['mobile_checkout_location_radius_metres'] = max(
                1,
                min(500, (float) ($data['mobile_checkout_location_radius_metres'] ?? 5)),
            );
        }

        if (array_key_exists('mobile_sheets_default_days', $data)) {
            $nextSales['mobile_sheets_default_days'] = max(
                1,
                min(90, (int) ($data['mobile_sheets_default_days'] ?? 5)),
            );
        }

        // allow_credit_pay_now (collect small payments) and enable_credit_payment
        // (POS / inline credit checkout) are independent — debtors often pay in installments.

        if (array_key_exists('other_bank_name', $data)) {
            $name = trim((string) $data['other_bank_name']);
            $nextSales['other_bank_name'] = $name !== '' ? $name : 'Other bank';
        }

        foreach (['pos_receipt_payment_details', 'route_receipt_payment_details', 'invoice_payment_details', 'proforma_payment_details'] as $detailsKey) {
            if (! array_key_exists($detailsKey, $data)) {
                continue;
            }
            $raw = $data[$detailsKey];
            $nextSales[$detailsKey] = ReceiptPaymentDetailsResolver::normalize(
                is_array($raw) ? $raw : null,
            ) ?? ReceiptPaymentDetailsResolver::defaults();
        }

        foreach (['proforma_print_phones'] as $phonesKey) {
            if (! array_key_exists($phonesKey, $data)) {
                continue;
            }
            $raw = is_array($data[$phonesKey] ?? null) ? $data[$phonesKey] : [];
            $nextSales[$phonesKey] = [
                'tel1' => trim((string) ($raw['tel1'] ?? '')),
                'tel2' => trim((string) ($raw['tel2'] ?? '')),
            ];
        }

        if (array_key_exists('orders_list_default_days', $data)) {
            $nextSales['orders_list_default_days'] = $this->platformConfig->normalizeOrdersListDefaultDays(
                $data['orders_list_default_days'],
            );
        }
        if (array_key_exists('shop_debtors_default_days', $data)) {
            $nextSales['shop_debtors_default_days'] = $this->platformConfig->normalizeShopDebtorsDefaultDays(
                $data['shop_debtors_default_days'],
            );
        }
        if (array_key_exists('reports_default_date_range_days', $data)) {
            $nextSales['reports_default_date_range_days'] = $this->platformConfig->normalizeReportsDefaultDateRangeDays(
                $data['reports_default_date_range_days'],
            );
        }
        if (array_key_exists('orders_list_search_days', $data) || array_key_exists('orders_list_default_days', $data)) {
            $nextSales['orders_list_search_days'] = $this->platformConfig->normalizeOrdersListSearchDays(
                $data['orders_list_search_days'] ?? ($nextSales['orders_list_search_days'] ?? null),
                (int) ($nextSales['orders_list_default_days'] ?? 14),
            );
        }
        if (array_key_exists('orders_list_sort', $data)) {
            $nextSales['orders_list_sort'] = $this->platformConfig->normalizeOrdersListSort(
                $data['orders_list_sort'],
            );
        }

        $nextSales = \App\Services\Sales\DiscountApprovalService::normalizeDiscountApprovalSettings($nextSales);

        $org->putModuleSettingsSection('sales', $nextSales);

        if (array_key_exists('enable_cash_amount', $data)) {
            app(\App\Services\Organization\OrganizationReferenceDataService::class)
                ->syncCashMethodActive(
                    (int) $org->id,
                    \App\Services\Sales\OrgPaymentMethodFilter::settingEnabled($nextSales['enable_cash_amount'] ?? true),
                );
        }

        if (array_key_exists('allow_negative_stock', $data)) {
            $system = SystemSetting::query()->firstOrCreate(
                ['organization_id' => $org->id],
                ['allow_below_stock' => 0, 'stock_alert_mode' => 'per_product'],
            );
            $system->update(['allow_below_stock' => $data['allow_negative_stock'] ? 1 : 0]);
        }

        $refreshedGate = $this->erp->gateForOrganization($org->fresh());
        $refreshed = $refreshedGate->moduleSettings('sales');
        $refreshed['order_workflow'] = OrderWorkflowService::forGate($refreshedGate)->config();
        $system = SystemSetting::query()->where('organization_id', $org->id)->orderBy('id')->first();

        return response()->json([
            'sales' => $refreshed,
            'allow_negative_stock' => (bool) ($system?->allow_below_stock ?? false),
        ]);
    }

    public function distribution(Request $request)
    {
        $user = $request->user();
        $gate = $this->erp->gateForRequest($request);

        return response()->json([
            'distribution' => $gate->distributionSettings(),
        ]);
    }

    public function updateDistribution(Request $request)
    {
        $user = $request->user();
        $org = $this->erp->resolveOrganization($request);
        $gate = $this->erp->gateForRequest($request);

        $distributionKeys = [
            'enable_distribution_ops',
            'inherit_customer_route',
            'assign_on_status',
            'auto_assign_truck',
            'auto_assign_driver',
            'auto_create_trips',
            'require_weight_on_load',
            'set_delivery_date_on',
            'require_pod_on_delivered',
            'enforce_vehicle_capacity',
            'enable_cod_reconciliation',
            'require_trip_cash_settlement',
            'require_picking_before_lock',
            'include_normal_orders_in_loading_list',
            'dispatch_board_processed_only',
            'loading_sheet_footer_lines',
            'loading_sheet_show_signatures',
            'loading_sheet_show_qty_column',
            'loading_sheet_show_price_columns',
            'loading_sheet_show_total',
            'loading_sheet_show_trip_expenses',
            'loading_sheet_show_trip_profit',
            'loading_sheet_default_checked_by',
            'enable_fulfillment_guidance',
            'enable_product_shelf_location',
            'show_load_tonnage',
            'mobile_enable_driver_app',
            'mobile_enable_driver_attendance',
        ];

        $statusRule = Rule::in(OrderWorkflowService::ALL_STATUSES);

        $rules = [
            'assign_on_status' => ['sometimes', 'string', $statusRule],
            'set_delivery_date_on' => ['sometimes', 'string', $statusRule],
            'loading_sheet_footer_lines' => 'sometimes|nullable|string|max:2000',
            'loading_sheet_default_checked_by' => 'sometimes|nullable|string|max:120',
        ];
        foreach ($distributionKeys as $key) {
            if (array_key_exists($key, $rules)) {
                continue;
            }
            $rules[$key] = 'sometimes|boolean';
        }

        $data = $request->validate($rules);

        if (! $user->is_super_admin) {
            $data = $this->platformConfig->filterOrgManagerDistributionPayload($data);
        }

        // Without Distribution module, only loading-sheet print keys may change
        // (field-sales / backoffice loading & picking lists).
        if (! $gate->enabled('distribution')) {
            $data = array_filter(
                $data,
                static fn ($key) => str_starts_with((string) $key, 'loading_sheet_')
                    || $key === 'show_load_tonnage'
                    || str_starts_with((string) $key, 'picking_list_')
                    || str_starts_with((string) $key, 'trip_chart_'),
                ARRAY_FILTER_USE_KEY,
            );
        }

        $current = $gate->distributionSettings();
        $next = array_merge($current, array_filter(
            $data,
            fn ($key) => in_array($key, $distributionKeys, true),
            ARRAY_FILTER_USE_KEY
        ));

        $org->putModuleSettingsSection('distribution', $next);

        $refreshedGate = $this->erp->gateForOrganization($org->fresh());

        return response()->json([
            'distribution' => $refreshedGate->distributionSettings(),
        ]);
    }

    public function inventory(Request $request)
    {
        $user = $request->user();
        $org = $this->erp->resolveOrganization($request);
        $gate = $this->erp->gateForRequest($request);
        $sales = $gate->moduleSettings('sales');
        $inventory = $gate->moduleSettings('inventory');
        $system = SystemSetting::query()
            ->where('organization_id', $org->id)
            ->orderBy('id')
            ->first();

        return response()->json([
            'inventory' => $this->inventorySettingsResponse($inventory, $sales, $system),
        ]);
    }

    public function updateInventory(Request $request)
    {
        $user = $request->user();
        $org = $this->erp->resolveOrganization($request);
        $gate = $this->erp->gateForRequest($request);

        $inventoryKeys = [
            'default_receive_location',
            'default_pos_sale_location',
            'default_distribution_sale_location',
            'stock_adjustment_approval_enabled',
            'branch_transfer_acceptance_enabled',
            'damage_write_off_approval_enabled',
        ];

        $stockSourceKeys = [
            'allow_sell_from_shop',
            'allow_sell_from_store',
            'enable_store_stock',
            'enable_retail_pricing',
            'enable_retail_package_selling',
            'enable_sell_by_amount',
            'retail_shop_wholesale_store_stock',
            'enable_barcode_scanner',
        ];

        $data = $request->validate([
            'default_receive_location' => 'sometimes|in:shop,store',
            'default_pos_sale_location' => 'sometimes|in:shop,store',
            'default_distribution_sale_location' => 'sometimes|in:shop,store',
            'allow_sell_from_shop' => 'sometimes|boolean',
            'allow_sell_from_store' => 'sometimes|boolean',
            'enable_store_stock' => 'sometimes|boolean',
            'enable_retail_pricing' => 'sometimes|boolean',
            'enable_retail_package_selling' => 'sometimes|boolean',
            'enable_sell_by_amount' => 'sometimes|boolean',
            'retail_shop_wholesale_store_stock' => 'sometimes|boolean',
            'enable_barcode_scanner' => 'sometimes|boolean',
            'stock_adjustment_approval_enabled' => 'sometimes|boolean',
            'branch_transfer_acceptance_enabled' => 'sometimes|boolean',
            'damage_write_off_approval_enabled' => 'sometimes|boolean',
            'allow_negative_stock' => 'sometimes|boolean',
            'stock_alert_mode' => 'sometimes|in:per_product,global,both',
            'global_low_stock_threshold' => 'sometimes|nullable|numeric|min:0',
        ]);

        $data = $this->platformConfig->filterOrgManagerInventoryPayload($data);

        $currentSales = $gate->moduleSettings('sales');
        if (
            ! empty($data['enable_retail_pricing'])
            && empty($currentSales['enable_retail_pricing'])
            && ! array_key_exists('enable_sell_by_amount', $data)
        ) {
            $data['enable_sell_by_amount'] = true;
        }
        $nextSales = array_merge($currentSales, array_filter(
            $data,
            fn ($key) => in_array($key, $stockSourceKeys, true),
            ARRAY_FILTER_USE_KEY
        ));

        $this->assertValidStockSourceSettings($nextSales);
        $this->normalizeStockSourceSettings($nextSales);

        $currentInventory = $gate->moduleSettings('inventory');
        $nextInventory = array_merge($currentInventory, array_filter(
            $data,
            fn ($key) => in_array($key, $inventoryKeys, true),
            ARRAY_FILTER_USE_KEY
        ));
        $singleLocation = StockLocationResolver::singleLocation($nextSales);
        if ($singleLocation !== null) {
            $nextInventory['default_receive_location'] = $singleLocation;
            $nextInventory['default_pos_sale_location'] = $singleLocation;
            $nextInventory['default_distribution_sale_location'] = $singleLocation;
        }

        $org->putModuleSettingsSections([
            'sales' => $nextSales,
            'inventory' => $nextInventory,
        ]);

        $systemPayload = array_filter(
            $data,
            fn ($key) => in_array($key, ['allow_negative_stock', 'stock_alert_mode', 'global_low_stock_threshold'], true),
            ARRAY_FILTER_USE_KEY
        );
        if ($systemPayload !== []) {
            $system = SystemSetting::query()->firstOrCreate(
                ['organization_id' => $org->id],
                ['allow_below_stock' => 0, 'stock_alert_mode' => 'per_product'],
            );
            $updates = [];
            if (array_key_exists('allow_negative_stock', $systemPayload)) {
                $updates['allow_below_stock'] = $systemPayload['allow_negative_stock'] ? 1 : 0;
            }
            if (array_key_exists('stock_alert_mode', $systemPayload)) {
                $updates['stock_alert_mode'] = $systemPayload['stock_alert_mode'];
            }
            if (array_key_exists('global_low_stock_threshold', $systemPayload)) {
                $updates['global_low_stock_threshold'] = $systemPayload['global_low_stock_threshold'];
            }
            if ($updates !== []) {
                $system->update($updates);
            }
        }

        $refreshedGate = $this->erp->gateForOrganization($org->fresh());
        $system = SystemSetting::query()->where('organization_id', $org->id)->orderBy('id')->first();

        return response()->json([
            'inventory' => $this->inventorySettingsResponse(
                $refreshedGate->moduleSettings('inventory'),
                $refreshedGate->moduleSettings('sales'),
                $system,
            ),
        ]);
    }

    /** @return array<string, mixed> */
    protected function inventorySettingsResponse(array $inventory, array $sales, ?SystemSetting $system): array
    {
        $singleLocation = StockLocationResolver::singleLocation($sales);
        if ($singleLocation !== null) {
            $inventory['default_receive_location'] = $singleLocation;
            $inventory['default_pos_sale_location'] = $singleLocation;
            $inventory['default_distribution_sale_location'] = $singleLocation;
        }

        $response = array_merge($inventory, [
            'allow_sell_from_shop' => (bool) ($sales['allow_sell_from_shop'] ?? false),
            'allow_sell_from_store' => (bool) ($sales['allow_sell_from_store'] ?? false),
            'enable_retail_pricing' => (bool) ($sales['enable_retail_pricing'] ?? false),
            'enable_retail_package_selling' => (bool) ($sales['enable_retail_package_selling'] ?? false),
            'enable_sell_by_amount' => (bool) ($sales['enable_sell_by_amount'] ?? false),
            'retail_shop_wholesale_store_stock' => (bool) ($sales['retail_shop_wholesale_store_stock'] ?? false),
            'enable_barcode_scanner' => (bool) ($sales['enable_barcode_scanner'] ?? false),
            'branch_transfer_acceptance_enabled' => (bool) ($inventory['branch_transfer_acceptance_enabled'] ?? false),
            'allow_negative_stock' => (bool) ($system?->allow_below_stock ?? false),
            'stock_alert_mode' => $system?->stock_alert_mode ?? 'per_product',
            'global_low_stock_threshold' => $system?->global_low_stock_threshold,
        ]);
        if (array_key_exists('enable_store_stock', $sales)) {
            $response['enable_store_stock'] = (bool) $sales['enable_store_stock'];
        }

        return $response;
    }

    /** @param  array<string, mixed>  $nextSales */
    protected function assertValidStockSourceSettings(array $nextSales): void
    {
        if (
            empty($nextSales['allow_sell_from_shop'])
            && empty($nextSales['allow_sell_from_store'])
            && (
                empty($nextSales['enable_retail_pricing'])
                || empty($nextSales['retail_shop_wholesale_store_stock'])
            )
        ) {
            throw ValidationException::withMessages([
                'allow_sell_from_shop' => 'Enable shop stock, store stock, or retail-from-shop / wholesale-from-store routing.',
            ]);
        }

        if (
            ! empty($nextSales['allow_sell_from_shop'])
            && ! empty($nextSales['allow_sell_from_store'])
        ) {
            throw ValidationException::withMessages([
                'allow_sell_from_shop' => 'Enable only shop stock or store stock — not both at the same time.',
            ]);
        }

        if (
            array_key_exists('enable_store_stock', $nextSales)
            && ! $nextSales['enable_store_stock']
            && (! empty($nextSales['allow_sell_from_store']) || ! empty($nextSales['retail_shop_wholesale_store_stock']))
        ) {
            throw ValidationException::withMessages([
                'enable_store_stock' => 'Enable store stock before allowing sales from store stock.',
            ]);
        }
    }

    /** @param  array<string, mixed>  $nextSales */
    protected function normalizeStockSourceSettings(array &$nextSales): void
    {
        if (! empty($nextSales['retail_shop_wholesale_store_stock'])) {
            $nextSales['allow_sell_from_shop'] = false;
            $nextSales['allow_sell_from_store'] = false;
        }

        if (! filter_var($nextSales['enable_retail_pricing'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $nextSales['enable_retail_package_selling'] = false;
            $nextSales['enable_sell_by_amount'] = false;
            $nextSales['retail_shop_wholesale_store_stock'] = false;
            if (
                empty($nextSales['allow_sell_from_shop'])
                && empty($nextSales['allow_sell_from_store'])
            ) {
                $nextSales['allow_sell_from_shop'] = true;
                $nextSales['allow_sell_from_store'] = false;
            }
        }

        if (filter_var($nextSales['service_sales_enabled'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $nextSales['enable_sell_by_amount'] = false;
        }
    }

    public function finance(Request $request)
    {
        $user = $request->user();
        $gate = $this->erp->gateForRequest($request);
        $org = $this->erp->resolveOrganization($request);
        $finance = $this->mergedFinanceSettings($gate);
        $mpesaConfig = MpesaSettingsResolver::forOrganization($org);
        $finance['mpesa'] = $this->mpesaForResponse($mpesaConfig);
        $finance['mpesa_status'] = MpesaSettingsResolver::describe($mpesaConfig);
        $finance['equity'] = \App\Services\Equity\EquitySettingsResolver::maskForClient(
            is_array($finance['equity'] ?? null) ? $finance['equity'] : [],
        );
        $qbStored = is_array($finance['quickbooks'] ?? null) ? $finance['quickbooks'] : [];
        $finance['quickbooks'] = QuickBooksSettingsResolver::maskStoredForClient($qbStored);
        $finance['quickbooks_status'] = QuickBooksSettingsResolver::describe(
            QuickBooksSettingsResolver::forOrganization($org)
        );

        return response()->json(['finance' => $this->sanitizeFinanceForClient($finance, $gate)]);
    }

    public function updateFinance(Request $request)
    {
        $user = $request->user();
        $org = $this->erp->resolveOrganization($request);
        $gate = $this->erp->gateForRequest($request);

        $data = $request->validate([
            'enable_mpesa_stk' => 'sometimes|boolean',
            'enable_kra_integration' => 'sometimes|boolean',
            'enable_kra_device' => 'sometimes|boolean',
            'enable_kra_agent' => 'sometimes|boolean',
            'kra_device_ip' => 'sometimes|nullable|string|max:250',
            'kra_direct_device_ip' => 'sometimes|nullable|string|max:250',
            'kra_agent_comstore_url' => 'sometimes|nullable|string|max:250',
            'kra_comstore_api_key' => 'sometimes|nullable|string|max:512',
            'kra_device_hardware_ip' => 'sometimes|nullable|string|max:100',
            'kra_serial_number' => 'sometimes|nullable|string|max:100',
            'kra_pin_number' => 'sometimes|nullable|string|max:45',
            'kra_device_test_mode' => 'sometimes|boolean',
            'kra_plu_register_path' => 'sometimes|nullable|string|max:250',
            'default_submit_kra' => 'sometimes|boolean',
            'kra_sales_scope' => 'sometimes|in:off,mobile,erp,both',
            'kra_bypass_above_amount' => 'sometimes|nullable|numeric|min:0',
            'mpesa' => 'sometimes|array',
            'mpesa.env' => 'sometimes|in:sandbox,live',
            'mpesa.enable_stk_push' => 'sometimes|boolean',
            'mpesa.enable_c2b_reconciliation' => 'sometimes|boolean',
            'mpesa.auto_apply_order_reference' => 'sometimes|boolean',
            'mpesa.payment_account_name' => 'sometimes|nullable|string|max:80',
            'mpesa.payment_account_hint' => 'sometimes|nullable|string|max:250',
            'mpesa.consumer_key' => 'sometimes|nullable|string|max:250',
            'mpesa.consumer_secret' => 'sometimes|nullable|string|max:250',
            'mpesa.shortcode' => 'sometimes|nullable|string|max:20',
            'mpesa.till_number' => 'sometimes|nullable|string|max:20',
            'mpesa.child_storecode' => 'sometimes|nullable|string|max:20',
            'mpesa.passkey' => 'sometimes|nullable|string|max:250',
            'mpesa.stk_callback_url' => 'sometimes|nullable|string|max:500',
            'mpesa.c2b_confirmation_url' => 'sometimes|nullable|string|max:500',
            'mpesa.c2b_validation_url' => 'sometimes|nullable|string|max:500',
            'equity' => 'sometimes|array',
            'equity.enable_paybill_reconciliation' => 'sometimes|boolean',
            'equity.auto_apply_order_reference' => 'sometimes|boolean',
            'equity.payment_account_name' => 'sometimes|nullable|string|max:80',
            'equity.payment_account_hint' => 'sometimes|nullable|string|max:250',
            'equity.primary_account_number' => 'sometimes|nullable|string|max:40',
            'equity.paybill_number' => 'sometimes|nullable|string|max:40',
            'equity.account_number' => 'sometimes|nullable|string|max:40',
            'equity.callback_url' => 'sometimes|nullable|string|max:500',
            'equity.callback_shared_secret' => 'sometimes|nullable|string|max:250',
            'accounting_mode' => 'sometimes|in:native,external',
            'accounting_provider' => 'sometimes|nullable|in:quickbooks',
            'accounting_sync_direction' => 'sometimes|in:export,import,bidirectional',
            'quickbooks' => 'sometimes|array',
            'quickbooks.client_id' => 'sometimes|nullable|string|max:250',
            'quickbooks.client_secret' => 'sometimes|nullable|string|max:250',
            'quickbooks.redirect_uri' => 'sometimes|nullable|string|max:500',
            'quickbooks.environment' => 'sometimes|in:sandbox,production',
        ]);

        if (! $user->is_super_admin) {
            $data = $this->platformConfig->filterOrgManagerFinancePayload($data, $gate);
        }

        if (array_key_exists('kra_pin_number', $data) && trim((string) $data['kra_pin_number']) === '********') {
            unset($data['kra_pin_number']);
        }
        if (array_key_exists('kra_comstore_api_key', $data) && trim((string) $data['kra_comstore_api_key']) === '********') {
            unset($data['kra_comstore_api_key']);
        }

        if (! empty($data['enable_kra_device'])) {
            if (! $gate->kraIntegrationPlatformEnabled()) {
                throw ValidationException::withMessages([
                    'enable_kra_device' => ['KRA integration is not enabled for this organization by the platform administrator.'],
                ]);
            }
            $ip = trim((string) ($data['kra_device_ip'] ?? $gate->moduleSettings('finance')['kra_device_ip'] ?? ''));
            $serial = trim((string) ($data['kra_serial_number'] ?? $gate->moduleSettings('finance')['kra_serial_number'] ?? ''));
            $pin = trim((string) ($data['kra_pin_number'] ?? $gate->moduleSettings('finance')['kra_pin_number'] ?? ''));
            // Centrix KRA Agent is the only supported connection path.
            $agentMode = true;
            if ($ip === '') {
                $ip = 'http://localhost:4000';
                $data['kra_device_ip'] = $ip;
            }
            if ($ip === '' || $serial === '' || $pin === '') {
                throw ValidationException::withMessages([
                    'enable_kra_device' => 'KRA serial number and shop PIN are required when the device is enabled (local Comstore URL defaults to http://localhost:4000 for Centrix KRA Agent).',
                ]);
            }
            // Persist a clean URL (allows localhost or 127.0.0.1).
            $data['kra_device_ip'] = app(\App\Services\Kra\KraAgentBridge::class)->normalizeComstoreUrl($ip);
            $data['enable_kra_agent'] = true;
            if (array_key_exists('kra_direct_device_ip', $data)) {
                $direct = trim((string) $data['kra_direct_device_ip']);
                $data['kra_direct_device_ip'] = $direct === ''
                    ? ''
                    : app(\App\Services\Kra\KraAgentBridge::class)->normalizeComstoreUrl($direct);
            }
            if (array_key_exists('kra_agent_comstore_url', $data)) {
                $agentUrl = trim((string) $data['kra_agent_comstore_url']);
                $data['kra_agent_comstore_url'] = $agentUrl === ''
                    ? ''
                    : app(\App\Services\Kra\KraAgentBridge::class)->normalizeComstoreUrl($agentUrl);
            } else {
                $data['kra_agent_comstore_url'] = $data['kra_device_ip'];
            }
        }

        if (! $user->is_super_admin && array_key_exists('mpesa', $data) && is_array($data['mpesa']) && ! $gate->mpesaStkPlatformEnabled()) {
            unset($data['mpesa']);
        }

        if (! $user->is_super_admin && array_key_exists('equity', $data) && is_array($data['equity']) && ! $gate->equityBankPlatformEnabled()) {
            unset($data['equity']);
        }

        $current = $gate->moduleSettings('finance');
        $nextFinance = array_merge($current, array_filter(
            $data,
            fn ($key) => ! in_array($key, ['mpesa', 'equity', 'quickbooks'], true),
            ARRAY_FILTER_USE_KEY,
        ));

        if (array_key_exists('mpesa', $data) && is_array($data['mpesa'])) {
            $mergedMpesa = MpesaSettingsResolver::mergeFinanceMpesa($current, $data['mpesa']);
            $nextFinance['mpesa'] = $mergedMpesa['mpesa'];
        }

        if (array_key_exists('equity', $data) && is_array($data['equity'])) {
            $existingEquity = is_array($current['equity'] ?? null) ? $current['equity'] : [];
            $incomingEquity = $data['equity'];
            if (($incomingEquity['callback_shared_secret'] ?? '') === '' && ! empty($existingEquity['callback_shared_secret'])) {
                $incomingEquity['callback_shared_secret'] = $existingEquity['callback_shared_secret'];
            } elseif (($incomingEquity['callback_shared_secret'] ?? '') === '********') {
                $incomingEquity['callback_shared_secret'] = $existingEquity['callback_shared_secret'] ?? '';
            }
            $nextFinance['equity'] = \App\Services\Equity\EquitySettingsResolver::normalize(
                array_merge($existingEquity, $incomingEquity),
            );
        }

        if (array_key_exists('quickbooks', $data) && is_array($data['quickbooks'])) {
            $mergedQuickBooks = QuickBooksSettingsResolver::mergeFinanceQuickBooks($current, $data['quickbooks']);
            $nextFinance['quickbooks'] = $mergedQuickBooks['quickbooks'];
        }

        if (array_key_exists('kra_bypass_above_amount', $nextFinance)) {
            $raw = $nextFinance['kra_bypass_above_amount'];
            if ($raw === null || $raw === '' || (float) $raw <= 0) {
                $nextFinance['kra_bypass_above_amount'] = null;
            } else {
                $nextFinance['kra_bypass_above_amount'] = (float) $raw;
            }
        }

        // Prefer explicit scope; keep legacy default_submit_kra boolean in sync.
        if (array_key_exists('kra_sales_scope', $nextFinance)) {
            $nextFinance = \App\Services\Kra\KraFiscalPolicy::applySalesScope(
                $nextFinance,
                (string) $nextFinance['kra_sales_scope'],
            );
        } elseif (array_key_exists('default_submit_kra', $nextFinance)) {
            $nextFinance = \App\Services\Kra\KraFiscalPolicy::applySalesScope(
                $nextFinance,
                ((bool) $nextFinance['default_submit_kra']) ? 'both' : 'off',
            );
        }

        $moduleSettings = $org->module_settings ?? [];
        $moduleSettings['finance'] = $nextFinance;
        $org->update(['module_settings' => $moduleSettings]);
        $this->erp->forgetOrganizationCache((int) $org->id);

        if (array_key_exists('mpesa', $data) && is_array($nextFinance['mpesa'] ?? null)) {
            try {
                app(\App\Services\Mpesa\MpesaPaybillAccountService::class)
                    ->syncDefaultFromOrgSettings($org->fresh(), $nextFinance['mpesa']);
            } catch (\InvalidArgumentException $e) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'mpesa.child_storecode' => [$e->getMessage()],
                ]);
            }
        }
        if (array_key_exists('equity', $data) && is_array($nextFinance['equity'] ?? null)) {
            try {
                app(\App\Services\Equity\EquityBankAccountService::class)
                    ->syncDefaultFromOrgSettings($org->fresh(), $nextFinance['equity']);
            } catch (\InvalidArgumentException $e) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'equity.primary_account_number' => [$e->getMessage()],
                ]);
            }
        }
        $refreshedGate = $this->erp->gateForOrganization($org->fresh());
        $finance = $this->mergedFinanceSettings($refreshedGate);
        $mpesaConfig = MpesaSettingsResolver::forOrganization($org->fresh());
        $finance['mpesa'] = $this->mpesaForResponse($mpesaConfig);
        $finance['mpesa_status'] = MpesaSettingsResolver::describe($mpesaConfig);
        $finance['equity'] = \App\Services\Equity\EquitySettingsResolver::maskForClient(
            is_array($finance['equity'] ?? null) ? $finance['equity'] : [],
        );
        $qbStored = is_array($finance['quickbooks'] ?? null) ? $finance['quickbooks'] : [];
        $finance['quickbooks'] = QuickBooksSettingsResolver::maskStoredForClient($qbStored);
        $finance['quickbooks_status'] = QuickBooksSettingsResolver::describe(
            QuickBooksSettingsResolver::forOrganization($org->fresh())
        );

        return response()->json([
            'finance' => $this->sanitizeFinanceForClient($finance, $refreshedGate),
        ]);
    }

    /** @param  array<string, mixed>  $mpesa */
    protected function mpesaForResponse(array $mpesa): array
    {
        return MpesaSettingsResolver::maskForClient($mpesa);
    }

    protected function mergedFinanceSettings(CapabilityGate $gate): array
    {
        $finance = $gate->moduleSettings('finance');
        $sales = $gate->moduleSettings('sales');

        if (! array_key_exists('default_submit_kra', $finance) && array_key_exists('default_submit_kra', $sales)) {
            $finance['default_submit_kra'] = (bool) $sales['default_submit_kra'];
        }

        $finance['kra_sales_scope'] = \App\Services\Kra\KraFiscalPolicy::salesScope($finance);
        $finance['default_submit_kra'] = $finance['kra_sales_scope'] !== 'off';

        return $finance;
    }

    public function general(Request $request)
    {
        $user = $request->user();
        $gate = $this->erp->gateForRequest($request);

        return response()->json([
            'general' => GeneralSettingsResolver::forGate($gate),
        ]);
    }

    public function updateGeneral(Request $request)
    {
        $user = $request->user();
        $org = $this->erp->resolveOrganization($request);
        $gate = $this->erp->gateForRequest($request);

        $data = $request->validate([
            'currency' => 'sometimes|string|max:10',
            'timezone' => 'sometimes|string|max:64',
            'date_format' => 'sometimes|in:DD/MM/YYYY,MM/DD/YYYY,YYYY-MM-DD',
            'language' => 'sometimes|in:en,sw',
            'decimal_places' => 'sometimes|integer|min:0|max:4',
            'number_thousands_separator' => 'sometimes|in:comma,space,none',
            'fiscal_year_start_month' => 'sometimes|integer|min:1|max:12',
            'week_starts_on' => 'sometimes|in:monday,sunday',
            'phone_country_code' => 'sometimes|string|max:8',
            'default_country_code' => 'sometimes|string|max:4',
            'document_footer_text' => 'sometimes|nullable|string|max:500',
            'print_footer_receipt' => 'sometimes|nullable|string|max:4000',
            'print_footer_a4_invoice' => 'sometimes|nullable|string|max:4000',
            'print_footer_lpo' => 'sometimes|nullable|string|max:4000',
            'print_footer_loading_sheet' => 'sometimes|nullable|string|max:4000',
            'print_footer_picking_list' => 'sometimes|nullable|string|max:4000',
            'print_footer_trip_chart' => 'sometimes|nullable|string|max:4000',
            'print_footer_payroll_receipt' => 'sometimes|nullable|string|max:4000',
            'show_organization_on_documents' => 'sometimes|boolean',
            'enable_tab_workspace' => 'sometimes|boolean',
            'document_header_display' => 'sometimes|in:auto,logo,name,logo_and_name',
            'use_same_print_phones_for_other' => 'sometimes|boolean',
            'other_print_phones' => 'sometimes|nullable|array',
            'other_print_phones.tel1' => 'sometimes|nullable|string|max:40',
            'other_print_phones.tel2' => 'sometimes|nullable|string|max:40',
            ...GeneralSettingsResolver::printFontValidationRules(),
            ...GeneralSettingsResolver::documentLogoValidationRules(),
        ]);

        if (! $user->is_super_admin) {
            $data = $this->platformConfig->filterOrgManagerGeneralPayload($data);
        }

        if (array_key_exists('other_print_phones', $data)) {
            $raw = is_array($data['other_print_phones'] ?? null) ? $data['other_print_phones'] : [];
            $data['other_print_phones'] = [
                'tel1' => trim((string) ($raw['tel1'] ?? '')),
                'tel2' => trim((string) ($raw['tel2'] ?? '')),
            ];
        }

        $next = GeneralSettingsResolver::normalize(array_merge(
            $gate->moduleSettings('general'),
            $data,
        ));
        $org->putModuleSettingsSection('general', $next);

        return response()->json([
            'general' => GeneralSettingsResolver::forGate(
                $this->erp->gateForOrganization($org->fresh()),
            ),
        ]);
    }

    public function notifications(Request $request)
    {
        $user = $request->user();
        $org = $this->erp->resolveOrganization($request);
        $gate = $this->erp->gateForRequest($request);
        $settings = NotificationSettingsResolver::forGate($gate);

        return response()->json([
            'organization_id' => $org->id,
            'organization_name' => $org->org_name,
            'notifications' => NotificationSettingsResolver::maskForClient($settings),
            'notifications_status' => NotificationSettingsResolver::describe($settings, $org),
            'mail_from' => NotificationSettingsResolver::mailFrom($org, $settings),
        ]);
    }

    public function updateNotifications(Request $request)
    {
        $user = $request->user();
        $org = $this->erp->resolveOrganization($request);
        $gate = $this->erp->gateForRequest($request);

        $data = $request->validate([
            'sms_enabled' => 'sometimes|boolean',
            'sms_provider' => 'sometimes|in:africas_talking',
            'africas_talking_username' => 'sometimes|nullable|string|max:120',
            'africas_talking_api_key' => 'sometimes|nullable|string|max:250',
            'africas_talking_sender_id' => 'sometimes|nullable|string|max:20',
            'email_enabled' => 'sometimes|boolean',
            'email_from_name' => 'sometimes|nullable|string|max:120',
            'email_from_address' => 'sometimes|nullable|email|max:250',
            'smtp_enabled' => 'sometimes|boolean',
            'smtp_host' => 'sometimes|nullable|string|max:200',
            'smtp_port' => 'sometimes|integer|min:1|max:65535',
            'smtp_username' => 'sometimes|nullable|string|max:200',
            'smtp_password' => 'sometimes|nullable|string|max:250',
            'smtp_encryption' => 'sometimes|in:tls,ssl,none',
            'notify_on_dispatch' => 'sometimes|boolean',
            'notify_on_delivery' => 'sometimes|boolean',
            'notify_on_order_placed' => 'sometimes|boolean',
            'order_placed_scope' => 'sometimes',
            'order_placed_scope.*' => 'sometimes|in:all,mobile,debtors,route_orders',
            'notify_on_debtor_payment' => 'sometimes|boolean',
            'debtor_payment_scope' => 'sometimes',
            'debtor_payment_scope.*' => 'sometimes|in:all,mobile,debtors,route_orders',
            'notify_on_debt_reminder' => 'sometimes|boolean',
            'debt_reminder_after_days' => 'sometimes|integer|min:1|max:365',
            'debt_reminder_scope' => 'sometimes',
            'debt_reminder_scope.*' => 'sometimes|in:all,mobile,debtors,route_orders',
            'dispatch_sms_template' => 'sometimes|nullable|string|max:500',
            'delivery_sms_template' => 'sometimes|nullable|string|max:500',
            'dispatch_email_template' => 'sometimes|nullable|string|max:500',
            'delivery_email_template' => 'sometimes|nullable|string|max:500',
            'order_placed_sms_template' => 'sometimes|nullable|string|max:500',
            'order_placed_email_template' => 'sometimes|nullable|string|max:500',
            'debtor_payment_sms_template' => 'sometimes|nullable|string|max:500',
            'debtor_payment_email_template' => 'sometimes|nullable|string|max:500',
            'debt_reminder_sms_template' => 'sometimes|nullable|string|max:500',
            'debt_reminder_email_template' => 'sometimes|nullable|string|max:500',
            'notify_on_approval_request' => 'sometimes|boolean',
            'notify_on_approval_outcome' => 'sometimes|boolean',
            'approval_request_email_subject' => 'sometimes|nullable|string|max:200',
            'approval_request_email_template' => 'sometimes|nullable|string|max:2000',
            'approval_outcome_email_subject' => 'sometimes|nullable|string|max:200',
            'approval_outcome_email_template' => 'sometimes|nullable|string|max:2000',
            'in_app_notify_on_trip_activity' => 'sometimes|boolean',
            'in_app_notify_on_whatsapp_handoff' => 'sometimes|boolean',
            'in_app_notify_on_order_status_change' => 'sometimes|boolean',
            'in_app_notify_on_fiscal_period_change' => 'sometimes|boolean',
            'in_app_notify_on_stock_receipt' => 'sometimes|boolean',
            'in_app_notify_on_stock_transfer' => 'sometimes|boolean',
            'in_app_notify_on_bank_reconciliation' => 'sometimes|boolean',
            'in_app_notify_on_year_end_close' => 'sometimes|boolean',
            'in_app_notify_on_approval_request' => 'sometimes|boolean',
            'in_app_notify_on_approval_outcome' => 'sometimes|boolean',
        ]);

        $current = $gate->moduleSettings('notifications');
        $merged = NotificationSettingsResolver::mergeStored($current, $data);
        $moduleSettings = $org->module_settings ?? [];
        $moduleSettings['notifications'] = $merged['notifications'];
        $org->update(['module_settings' => $moduleSettings]);

        $refreshed = NotificationSettingsResolver::forOrganization($org->fresh());

        return response()->json([
            'organization_id' => $org->id,
            'organization_name' => $org->org_name,
            'notifications' => NotificationSettingsResolver::maskForClient($refreshed),
            'notifications_status' => NotificationSettingsResolver::describe($refreshed, $org),
            'mail_from' => NotificationSettingsResolver::mailFrom($org, $refreshed),
        ]);
    }

    public function procurement(Request $request)
    {
        $user = $request->user();
        $gate = $this->erp->gateForRequest($request);

        return response()->json([
            'procurement' => ProcurementSettingsResolver::forGate($gate),
        ]);
    }

    public function hospitality(Request $request)
    {
        $settings = \App\Services\Hospitality\HospitalityPosSettings::forOrganization(
            $this->erp->resolveOrganization($request),
        );

        return response()->json([
            'hospitality' => $settings,
        ]);
    }

    public function updateHospitality(Request $request)
    {
        $org = $this->erp->resolveOrganization($request);
        $data = $request->validate([
            'check_receipt_copies' => 'sometimes|integer|min:1|max:3',
            'show_outlet_on_check_receipt' => 'sometimes|boolean',
            'show_organization_on_check_receipt' => 'sometimes|boolean',
            'enable_check_guest_name' => 'sometimes|boolean',
            'show_address_on_check_receipt' => 'sometimes|boolean',
            'show_tax_pin_on_check_receipt' => 'sometimes|boolean',
            'show_unit_price_on_check_receipt' => 'sometimes|boolean',
            'show_cashier_on_check_receipt' => 'sometimes|boolean',
            'show_datetime_on_check_receipt' => 'sometimes|boolean',
            'show_check_payment_details' => 'sometimes|boolean',
            'use_same_payment_details_for_check' => 'sometimes|boolean',
            'check_receipt_show_all_payment_methods' => 'sometimes|boolean',
            'check_receipt_footer' => 'sometimes|nullable|string|max:2000',
            'check_receipt_payment_details' => 'sometimes|nullable|array',
            'use_same_print_phones_for_check' => 'sometimes|boolean',
            'check_print_phones' => 'sometimes|nullable|array',
            'check_print_phones.tel1' => 'sometimes|nullable|string|max:40',
            'check_print_phones.tel2' => 'sometimes|nullable|string|max:40',
        ]);

        $current = $org->module_settings ?? [];
        if (! is_array($current)) {
            $current = [];
        }
        $hospitality = is_array($current['hospitality'] ?? null) ? $current['hospitality'] : [];

        foreach ($data as $key => $value) {
            if ($key === 'check_print_phones') {
                $raw = is_array($value) ? $value : [];
                $hospitality['check_print_phones'] = [
                    'tel1' => trim((string) ($raw['tel1'] ?? '')),
                    'tel2' => trim((string) ($raw['tel2'] ?? '')),
                ];
                continue;
            }
            if ($key === 'check_receipt_payment_details') {
                $hospitality['check_receipt_payment_details'] = \App\Services\Sales\ReceiptPaymentDetailsResolver::normalize(
                    is_array($value) ? $value : null,
                );
                continue;
            }
            $hospitality[$key] = $value;
        }

        $org->putModuleSettingsSection('hospitality', $hospitality);

        return response()->json([
            'hospitality' => \App\Services\Hospitality\HospitalityPosSettings::forOrganization($org->fresh()),
        ]);
    }

    public function updateProcurement(Request $request)
    {
        $user = $request->user();
        $org = $this->erp->resolveOrganization($request);
        $gate = $this->erp->gateForRequest($request);

        $procurementKeys = [
            'default_payment_terms_days',
            'require_lpo_approval',
            'lpo_cost_price_includes_vat',
            'default_receive_location',
            'auto_email_supplier_on_lpo',
            'lpo_print_delivery_notes',
            'lpo_print_kebs_warning',
            'lpo_print_vat_note',
            'lpo_print_footer_lines',
            'lpo_print_validity_days',
            'lpo_print_checked_by',
            'lpo_print_authorised_by',
            'lpo_document_template',
            'use_same_print_phones_for_lpo',
            'lpo_print_phones',
        ];

        $rules = [
            'default_payment_terms_days' => 'sometimes|integer|min:0|max:365',
            'default_receive_location' => 'sometimes|in:shop,store',
            'lpo_print_delivery_notes' => 'sometimes|nullable|string|max:4000',
            'lpo_print_kebs_warning' => 'sometimes|nullable|string|max:300',
            'lpo_print_vat_note' => 'sometimes|nullable|string|max:300',
            'lpo_print_footer_lines' => 'sometimes|nullable|string|max:4000',
            'lpo_print_validity_days' => 'sometimes|integer|min:1|max:365',
            'lpo_print_checked_by' => 'sometimes|nullable|string|max:120',
            'lpo_print_authorised_by' => 'sometimes|nullable|string|max:120',
            'lpo_document_template' => 'sometimes|string|max:40',
            'use_same_print_phones_for_lpo' => 'sometimes|boolean',
            'lpo_print_phones' => 'sometimes|nullable|array',
            'lpo_print_phones.tel1' => 'sometimes|nullable|string|max:40',
            'lpo_print_phones.tel2' => 'sometimes|nullable|string|max:40',
        ];
        foreach ($procurementKeys as $key) {
            if (array_key_exists($key, $rules)) {
                continue;
            }
            $rules[$key] = 'sometimes|boolean';
        }

        $data = $request->validate($rules);
        if (array_key_exists('lpo_print_phones', $data)) {
            $raw = is_array($data['lpo_print_phones'] ?? null) ? $data['lpo_print_phones'] : [];
            $data['lpo_print_phones'] = [
                'tel1' => trim((string) ($raw['tel1'] ?? '')),
                'tel2' => trim((string) ($raw['tel2'] ?? '')),
            ];
        }
        $next = ProcurementSettingsResolver::normalize(array_merge(
            $gate->moduleSettings('procurement'),
            array_filter(
                $data,
                fn ($key) => in_array($key, $procurementKeys, true),
                ARRAY_FILTER_USE_KEY,
            ),
        ));

        $org->putModuleSettingsSection('procurement', $next);

        return response()->json([
            'procurement' => ProcurementSettingsResolver::forGate(
                $this->erp->gateForOrganization($org->fresh()),
            ),
        ]);
    }

    public function security(Request $request)
    {
        $user = $request->user();
        $gate = $this->erp->gateForRequest($request);

        return response()->json([
            'security' => SecuritySettingsResolver::forGate($gate),
        ]);
    }

    public function updateSecurity(Request $request)
    {
        $user = $request->user();
        $org = $this->erp->resolveOrganization($request);
        $gate = $this->erp->gateForRequest($request);

        $data = $request->validate([
            'screen_lock_minutes' => 'sometimes|integer|min:1|max:120',
            'session_idle_minutes' => 'sometimes|integer|min:5|max:480',
            'require_strong_passwords' => 'sometimes|boolean',
            'password_min_length' => 'sometimes|integer|min:6|max:128',
            'password_expiry_enabled' => 'sometimes|boolean',
            'password_expiry_days' => 'sometimes|integer|min:30|max:730',
            'password_expiry_max_skips' => 'sometimes|integer|min:0|max:10',
            'enable_pin_unlock' => 'sometimes|boolean',
        ]);

        $current = $gate->moduleSettings('security');
        $screenLock = (int) ($data['screen_lock_minutes'] ?? $current['screen_lock_minutes'] ?? 5);
        $sessionIdle = (int) ($data['session_idle_minutes'] ?? $current['session_idle_minutes'] ?? 60);
        if ($screenLock >= $sessionIdle) {
            throw ValidationException::withMessages([
                'screen_lock_minutes' => ['Screen lock must be less than the sign-out timeout.'],
            ]);
        }

        $next = SecuritySettingsResolver::normalize(array_merge(
            $current,
            $data,
        ));
        $moduleSettings = $org->module_settings ?? [];
        $moduleSettings['security'] = $next;
        $org->update(['module_settings' => $moduleSettings]);

        return response()->json([
            'security' => SecuritySettingsResolver::forOrganization($org->fresh()),
        ]);
    }

    public function hr(Request $request)
    {
        $user = $request->user();
        $gate = $this->erp->gateForRequest($request);

        return response()->json([
            'hr_payroll' => HrPayrollSettingsResolver::forGate($gate),
        ]);
    }

    public function updateHr(Request $request)
    {
        $user = $request->user();
        $org = $this->erp->resolveOrganization($request);
        $gate = $this->erp->gateForRequest($request);

        $hrKeys = [
            'pay_frequency',
            'grace_days_after_month_end',
            'payroll_run_delete_lock_minutes',
            'enforce_month_end_run_schedule',
            'auto_calculate_statutory',
            'close_cycle_on_process',
            'include_overtime_in_payroll',
            'include_other_deductions_in_payroll',
            'require_payroll_approval',
            'require_attendance_for_payroll',
            'standard_work_hours_per_day',
            'overtime_rate_multiplier',
            'default_probation_months',
            'default_lunch_minutes',
            'default_lunch_required',
            'lunch_break_is_paid',
            'enable_cash_advance_deductions',
            'deduct_cash_advances_on_payroll',
            'attendance_capture_mode',
            'company_premises_latitude',
            'company_premises_longitude',
            'company_premises_radius_metres',
            'company_face_match_threshold',
            'company_fingerprint_match_threshold',
            'company_fingerprint_auto_enroll_on_clock',
            'company_mobile_verification_method',
            'morning_clock_in_from',
            'morning_clock_in_to',
            'lunch_clock_out_from',
            'lunch_clock_out_to',
            'lunch_clock_in_from',
            'lunch_clock_in_to',
            'evening_clock_out_from',
            'evening_clock_out_to',
            'clock_in_late_after',
            'hikvision_agent_poll_minutes',
        ];

        $rules = [
            'pay_frequency' => 'sometimes|in:monthly',
            'grace_days_after_month_end' => 'sometimes|integer|min:1|max:31',
            'payroll_run_delete_lock_minutes' => 'sometimes|integer|min:1|max:1440',
            'enforce_month_end_run_schedule' => 'sometimes|boolean',
            'standard_work_hours_per_day' => 'sometimes|numeric|min:1|max:24',
            'overtime_rate_multiplier' => 'sometimes|numeric|min:1|max:5',
            'default_probation_months' => 'sometimes|integer|min:0|max:24',
            'default_lunch_minutes' => 'sometimes|integer|min:0|max:240',
            'default_lunch_required' => 'sometimes|boolean',
            'lunch_break_is_paid' => 'sometimes|boolean',
            'attendance_capture_mode' => 'sometimes|in:clock_device,company_mobile',
            'company_premises_latitude' => 'sometimes|nullable|numeric|between:-90,90',
            'company_premises_longitude' => 'sometimes|nullable|numeric|between:-180,180',
            'company_premises_radius_metres' => 'sometimes|numeric|min:1|max:500',
            'company_face_match_threshold' => 'sometimes|numeric|min:0.5|max:0.99',
            'company_fingerprint_match_threshold' => 'sometimes|numeric|min:0.5|max:0.99',
            'company_mobile_verification_method' => 'sometimes|in:face,fingerprint,face_or_fingerprint,device_biometric,face_or_device_biometric',
            'morning_clock_in_from' => 'sometimes|string|max:8',
            'morning_clock_in_to' => 'sometimes|string|max:8',
            'lunch_clock_out_from' => 'sometimes|string|max:8',
            'lunch_clock_out_to' => 'sometimes|string|max:8',
            'lunch_clock_in_from' => 'sometimes|string|max:8',
            'lunch_clock_in_to' => 'sometimes|string|max:8',
            'evening_clock_out_from' => 'sometimes|string|max:8',
            'evening_clock_out_to' => 'sometimes|string|max:8',
            'clock_in_late_after' => 'sometimes|string|max:8',
            'hikvision_agent_poll_minutes' => 'sometimes|integer|min:1|max:60',
        ];
        foreach ($hrKeys as $key) {
            if (array_key_exists($key, $rules)) {
                continue;
            }
            $rules[$key] = 'sometimes|boolean';
        }

        $data = $request->validate($rules);
        $next = HrPayrollSettingsResolver::normalize(array_merge(
            $gate->moduleSettings('hr_payroll'),
            $this->platformConfig->filterOrgManagerHrPayrollPayload(array_filter(
                $data,
                fn ($key) => in_array($key, $hrKeys, true),
                ARRAY_FILTER_USE_KEY,
            )),
        ));

        $moduleSettings = $org->module_settings ?? [];
        $moduleSettings['hr_payroll'] = $next;
        $org->update(['module_settings' => $moduleSettings]);

        return response()->json([
            'hr_payroll' => HrPayrollSettingsResolver::forOrganization($org->fresh()),
        ]);
    }

    /** @param  array<string, mixed>  $finance */
    protected function sanitizeFinanceForClient(array $finance, CapabilityGate $gate): array
    {
        if (! $gate->kraIntegrationPlatformEnabled()) {
            foreach ([
                'enable_kra_device', 'enable_kra_agent', 'kra_device_ip', 'kra_direct_device_ip',
                'kra_agent_comstore_url', 'kra_comstore_api_key', 'kra_device_hardware_ip', 'kra_serial_number', 'kra_pin_number',
                'kra_device_test_mode', 'kra_plu_register_path', 'default_submit_kra', 'kra_sales_scope', 'kra_bypass_above_amount',
            ] as $key) {
                unset($finance[$key]);
            }
        }

        if (
            $gate->kraIntegrationPlatformEnabled()
            && ! empty($finance['kra_comstore_api_key'])
        ) {
            $finance['kra_comstore_api_key'] = '********';
        }

        if (! $gate->mpesaStkPlatformEnabled()) {
            unset($finance['mpesa'], $finance['mpesa_status']);
        }

        if (! $gate->equityBankPlatformEnabled()) {
            unset($finance['equity']);
        }

        return $finance;
    }

    public function localPrinting(Request $request)
    {
        $gate = $this->erp->gateForRequest($request);

        return response()->json([
            'local_printing' => LocalPrintingSettingsResolver::forGate($gate),
        ]);
    }

    public function updateLocalPrinting(Request $request)
    {
        $org = $this->erp->resolveOrganization($request);
        $gate = $this->erp->gateForRequest($request);

        $data = $request->validate([
            'provider' => ['sometimes', Rule::in(['browser', 'qz', 'qz-tray', 'qz_tray', 'agent', 'print-agent', 'print_agent'])],
            'printer_name' => 'sometimes|nullable|string|max:200',
            'kitchen_printer_name' => 'sometimes|nullable|string|max:200',
            'second_copy_enabled' => 'sometimes|boolean',
            'copies' => 'sometimes|integer|min:1|max:10',
            'fallback_to_browser' => 'sometimes|boolean',
            'require_qz' => 'sometimes|boolean',
            'use_signing' => 'sometimes|boolean',
        ]);

        $next = LocalPrintingSettingsResolver::normalize(array_merge(
            LocalPrintingSettingsResolver::forGate($gate),
            $data,
        ));

        $org->putModuleSettingsSection('local_printing', $next);

        return response()->json([
            'local_printing' => LocalPrintingSettingsResolver::forOrganization($org->fresh()),
        ]);
    }
}
