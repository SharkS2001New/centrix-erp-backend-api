<?php

use App\Http\Controllers\Api\V1\AiAssistantController;
use App\Http\Controllers\Api\V1\AiInsightsController;
use App\Http\Controllers\Api\V1\DamageController;
use App\Http\Controllers\Api\V1\FieldRepHrLinkageController;
use App\Http\Controllers\Api\V1\Hospitality\HospitalityCheckController;
use App\Http\Controllers\Api\V1\Hospitality\HospitalityDashboardController;
use App\Http\Controllers\Api\V1\Hospitality\HospitalityFloorTableController;
use App\Http\Controllers\Api\V1\Hospitality\HospitalityFolioController;
use App\Http\Controllers\Api\V1\Hospitality\HospitalityFrontDeskController;
use App\Http\Controllers\Api\V1\Hospitality\HospitalityHousekeepingController;
use App\Http\Controllers\Api\V1\Hospitality\HospitalityNightAuditController;
use App\Http\Controllers\Api\V1\Hospitality\HospitalityOutletController;
use App\Http\Controllers\Api\V1\Hospitality\HospitalityPosController;
use App\Http\Controllers\Api\V1\Hospitality\HospitalityRatePlanController;
use App\Http\Controllers\Api\V1\Hospitality\HospitalityRecipeController;
use App\Http\Controllers\Api\V1\Hospitality\HospitalityReportController;
use App\Http\Controllers\Api\V1\Hospitality\HospitalityReservationController;
use App\Http\Controllers\Api\V1\Hospitality\HospitalityRoomController;
use App\Http\Controllers\Api\V1\Hospitality\HospitalityRoomTypeController;
use App\Http\Controllers\Api\V1\Hospitality\HospitalitySettingsController;
use App\Http\Controllers\Api\V1\KraAgentController;
use App\Http\Controllers\Api\V1\KraResponseController;
use App\Http\Controllers\Api\V1\MobileDriverAttendanceAdminController;
use App\Http\Controllers\Api\V1\MobileFieldAttendanceController;
use App\Http\Controllers\Api\V1\Operations\AccountingReportController;
use App\Http\Controllers\Api\V1\Operations\AccountingSettingsController;
use App\Http\Controllers\Api\V1\Operations\AttendanceClockController;
use App\Http\Controllers\Api\V1\Operations\AttendanceMissedPunchesController;
use App\Http\Controllers\Api\V1\Operations\BackofficeOrderLineEditController;
use App\Http\Controllers\Api\V1\Operations\BankReconciliationController;
use App\Http\Controllers\Api\V1\Operations\BranchStockTransferController;
use App\Http\Controllers\Api\V1\Operations\CartOperationsController;
use App\Http\Controllers\Api\V1\Operations\CheckoutController;
use App\Http\Controllers\Api\V1\Operations\ServiceLaborerAccountController;
use App\Http\Controllers\Api\V1\Operations\ServiceMaterialDebtController;
use App\Http\Controllers\Api\V1\Operations\ServiceLaborerController;
use App\Http\Controllers\Api\V1\Operations\ServiceLaborerLevelController;
use App\Http\Controllers\Api\V1\Operations\ServiceLaborerPaymentsController;
use App\Http\Controllers\Api\V1\Operations\ServicePaymentRuleController;
use App\Http\Controllers\Api\V1\Operations\CompanyPremisesController;
use App\Http\Controllers\Api\V1\Operations\EquityReconciliationController;
use App\Http\Controllers\Api\V1\Operations\ExternalAccountingController;
use App\Http\Controllers\Api\V1\Operations\FiscalPeriodController;
use App\Http\Controllers\Api\V1\Operations\HrReportController;
use App\Http\Controllers\Api\V1\Operations\JournalOperationsController;
use App\Http\Controllers\Api\V1\Operations\KraOperationsController;
use App\Http\Controllers\Api\V1\Operations\KraProductRegistrationController;
use App\Http\Controllers\Api\V1\Operations\LpoReceiveController;
use App\Http\Controllers\Api\V1\Operations\MobileAttendanceController;
use App\Http\Controllers\Api\V1\Operations\MobileDriverAttendanceController;
use App\Http\Controllers\Api\V1\Operations\MobileDriverController;
use App\Http\Controllers\Api\V1\Operations\MobileManagerAdminController;
use App\Http\Controllers\Api\V1\Operations\MobileManagerController;
use App\Http\Controllers\Api\V1\Operations\MobileSalesController;
use App\Http\Controllers\Api\V1\Operations\MpesaPaymentController;
use App\Http\Controllers\Api\V1\Operations\MpesaReconciliationController;
use App\Http\Controllers\Api\V1\Operations\OrderNumberReserveController;
use App\Http\Controllers\Api\V1\Operations\OrderWorkflowController;
use App\Http\Controllers\Api\V1\Operations\PaymentOperationsController;
use App\Http\Controllers\Api\V1\Operations\PayrollOperationsController;
use App\Http\Controllers\Api\V1\Operations\ReferencePickerController;
use App\Http\Controllers\Api\V1\Operations\ReportBuilderController;
use App\Http\Controllers\Api\V1\Operations\ReportController;
use App\Http\Controllers\Api\V1\Operations\ReturnOperationsController;
use App\Http\Controllers\Api\V1\Operations\SaleMergeController;
use App\Http\Controllers\Api\V1\Operations\StockOperationsController;
use App\Http\Controllers\Api\V1\Operations\StockTakeOperationsController;
use App\Http\Controllers\Api\V1\Operations\StockTransferController;
use App\Http\Controllers\Api\V1\Operations\TillOperationsController;
use App\Http\Controllers\Api\V1\Operations\YearEndCloseController;
use App\Http\Controllers\Api\V1\PodRecordController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth:sanctum')->group(function () {

    // ---- Centrix Manager app ----
    Route::middleware(['erp.manager_app', 'erp.permission:mobile_manager.app.access'])->prefix('manager')->group(function () {
        Route::get('dashboard', [MobileManagerController::class, 'dashboard'])
            ->middleware('erp.permission:mobile_manager.dashboard.view|mobile_manager.approvals.view');
        Route::get('branches', [MobileManagerController::class, 'branches']);
        Route::get('reports/catalog', [MobileManagerController::class, 'reportsCatalog'])
            ->middleware('erp.permission:mobile_manager.reports.view');
        Route::get('customers/search', [MobileManagerController::class, 'searchCustomers']);
        Route::get('suppliers/search', [MobileManagerController::class, 'searchSuppliers']);
        Route::post('device-tokens', [MobileManagerController::class, 'registerDeviceToken']);
        Route::delete('device-tokens', [MobileManagerController::class, 'unregisterDeviceToken']);

        Route::prefix('admin')->group(function () {
            Route::get('users', [MobileManagerAdminController::class, 'indexUsers'])
                ->middleware('erp.permission:mobile_manager.users.view');
            Route::get('users/{user}', [MobileManagerAdminController::class, 'showUser'])
                ->middleware('erp.permission:mobile_manager.users.view');
            Route::post('users', [MobileManagerAdminController::class, 'storeUser'])
                ->middleware('erp.permission:mobile_manager.users.create');
            Route::match(['put', 'patch'], 'users/{user}', [MobileManagerAdminController::class, 'updateUser'])
                ->middleware('erp.permission:mobile_manager.users.edit');
            Route::delete('users/{user}', [MobileManagerAdminController::class, 'destroyUser'])
                ->middleware('erp.permission:mobile_manager.users.delete');
            Route::get('users/{user}/permissions', [MobileManagerAdminController::class, 'userPermissions'])
                ->middleware('erp.permission:mobile_manager.users.view');
            Route::put('users/{user}/permissions', [MobileManagerAdminController::class, 'syncUserPermissions'])
                ->middleware('erp.permission:mobile_manager.users.edit');

            Route::get('roles', [MobileManagerAdminController::class, 'indexRoles'])
                ->middleware('erp.permission:mobile_manager.roles.view');
            Route::post('roles', [MobileManagerAdminController::class, 'storeRole'])
                ->middleware('erp.permission:mobile_manager.roles.edit');
            Route::delete('roles/{role}', [MobileManagerAdminController::class, 'destroyRole'])
                ->middleware('erp.permission:mobile_manager.roles.edit');
            Route::get('roles/permission-matrix', [MobileManagerAdminController::class, 'permissionMatrix'])
                ->middleware('erp.permission:mobile_manager.roles.view');
            Route::get('roles/{role}/permissions', [MobileManagerAdminController::class, 'rolePermissions'])
                ->middleware('erp.permission:mobile_manager.roles.view');
            Route::put('roles/{role}/permissions', [MobileManagerAdminController::class, 'syncRolePermissions'])
                ->middleware('erp.permission:mobile_manager.roles.edit');

            Route::get('branches', [MobileManagerAdminController::class, 'branches'])
                ->middleware('erp.permission:mobile_manager.users.view|mobile_manager.users.create|mobile_manager.users.edit|mobile_manager.roles.view');
        });
    });

    // ---- CentrixAsMobile Past Sales / Orders / Daily Sales fallback ----
    // Shop & Hotel orgs often lack Field Mobile (sales.mobile). Read-only order lists and
    // reconciliation must still work with all_channels=1 (same pattern as /mobile/expenses).
    Route::middleware([
        'erp.module:sales.mobile,hospitality.bar_pos,hospitality.backend,sales.backend,sales.pos,spa',
        'erp.mobile_sales',
        'erp.permission:sales.create|centrix_as_mobile.app.access|pos.checkout.create|pos.terminal.view|sales.view|hotel_bar_pos.terminal.view|hotel_bar_pos.checks.view|reports.view',
    ])->prefix('mobile')->group(function () {
        Route::get('reconciliation', [MobileSalesController::class, 'reconciliation']);
        Route::get('orders', [MobileSalesController::class, 'index']);
        Route::get('orders/{saleId}', [MobileSalesController::class, 'show']);
        Route::get('eod-report', [ReportController::class, 'eodReport']);
        Route::get('filter-cashiers', [ReportController::class, 'filterCashiers']);
        Route::post('orders/{saleId}/payments', [MobileSalesController::class, 'storePayment'])
            ->middleware('erp.permission:sales.create|centrix_as_mobile.app.access|sales.collect_payment.create|payments.manage');
        Route::post('orders/{saleId}/returns', [MobileSalesController::class, 'storeReturn'])
            ->middleware('erp.permission:sales.create|sales.returns.create|centrix_as_mobile.app.access');
    });

    // ---- Mobile field sales (route reps) ----
    Route::middleware(['erp.module:sales.mobile', 'erp.mobile_sales', 'erp.permission:sales.create'])->prefix('mobile')->group(function () {
        Route::get('dashboard', [MobileSalesController::class, 'dashboard']);
        Route::get('routes', [MobileSalesController::class, 'indexRoutes']);
        Route::patch('orders/{saleId}/editable-lines', [MobileSalesController::class, 'updateEditableLines']);
        Route::get('customers', [MobileSalesController::class, 'indexCustomers']);
        Route::get('customers/{customerNum}', [MobileSalesController::class, 'showCustomer']);
        Route::post('customers', [MobileSalesController::class, 'storeCustomer']);
        Route::put('customers/{customerNum}', [MobileSalesController::class, 'updateCustomer']);
        Route::get('attendance/session', [MobileAttendanceController::class, 'session']);
        Route::get('attendance/summary', [MobileAttendanceController::class, 'summary']);
        Route::post('attendance/sign-in', [MobileAttendanceController::class, 'signIn']);
        Route::post('attendance/suspend', [MobileAttendanceController::class, 'suspend']);
        Route::post('attendance/resume', [MobileAttendanceController::class, 'resume']);
        Route::post('attendance/sign-out', [MobileAttendanceController::class, 'signOut']);
        Route::post('device-tokens', [MobileSalesController::class, 'registerDeviceToken']);
        Route::delete('device-tokens', [MobileSalesController::class, 'unregisterDeviceToken']);
    });

    // Route / AS shop expenses — Hotel & Bar may lack sales.mobile but still need expense lists.
    Route::middleware([
        'erp.module:sales.mobile,hospitality.bar_pos,hospitality.backend,sales.backend,sales.pos,accounting',
        'erp.permission:sales.create|centrix_as_mobile.app.access|hotel_bar_pos.terminal.view|hospitality.dashboard.view|reports.view|pos.checkout.create|sales.view',
    ])->prefix('mobile')->group(function () {
        Route::get('expense-options', [TillOperationsController::class, 'expenseGroups']);
        Route::get('expenses', [MobileSalesController::class, 'indexExpenses']);
        Route::post('expenses', [MobileSalesController::class, 'storeExpense'])
            ->middleware('erp.permission:sales.create|centrix_as_mobile.app.access|pos.till_management.create|pos.till_management.edit');
    });

    Route::middleware(['erp.module:sales.mobile', 'erp.module:distribution', 'erp.mobile_driver', 'erp.permission:driver.mobile'])->prefix('mobile/driver')->group(function () {
        Route::get('attendance/session', [MobileDriverAttendanceController::class, 'session']);
        Route::get('attendance/summary', [MobileDriverAttendanceController::class, 'summary']);
        Route::post('attendance/sign-in', [MobileDriverAttendanceController::class, 'signIn']);
        Route::post('attendance/suspend', [MobileDriverAttendanceController::class, 'suspend']);
        Route::post('attendance/resume', [MobileDriverAttendanceController::class, 'resume']);
        Route::post('attendance/sign-out', [MobileDriverAttendanceController::class, 'signOut']);
        Route::get('trips/today', [MobileDriverController::class, 'todayTrips']);
        Route::get('trips/upcoming', [MobileDriverController::class, 'upcomingTrips']);
        Route::get('trips/by-date', [MobileDriverController::class, 'tripsByDate']);
        Route::get('trips/{tripId}', [MobileDriverController::class, 'showTrip']);
        Route::get('trips/{tripId}/stops', [MobileDriverController::class, 'tripStops']);
        Route::post('trips/{tripId}/settle', [MobileDriverController::class, 'settleTrip']);
        Route::get('stops/{saleId}', [MobileDriverController::class, 'showStop']);
        Route::post('stops/{saleId}/deliver', [MobileDriverController::class, 'deliverStop']);
    });

    // Reference pickers for forms/reports — org-scoped, no resource-view permission required.
    Route::prefix('reference')->group(function () {
        Route::get('users', [ReferencePickerController::class, 'users']);
        Route::get('vats', [ReferencePickerController::class, 'vats']);
        Route::get('categories', [ReferencePickerController::class, 'categories']);
        Route::get('sub-categories', [ReferencePickerController::class, 'subCategories']);
        Route::get('uoms', [ReferencePickerController::class, 'uoms']);
        Route::get('suppliers', [ReferencePickerController::class, 'suppliers']);
        Route::get('routes', [ReferencePickerController::class, 'routes']);
        Route::get('payment-methods', [ReferencePickerController::class, 'paymentMethods']);
    });

    // ---- Sales ----
    Route::middleware('erp.permission:sales.create|pos.checkout.create|pos.terminal.view|pos.till_management.create|centrix_as_mobile.orders_card.create')->prefix('sales')->group(function () {
        Route::post('carts', [CartOperationsController::class, 'store']);
        Route::get('carts/{cartId}', [CartOperationsController::class, 'show']);
        Route::patch('carts/{cartId}', [CartOperationsController::class, 'update']);
        Route::post('carts/{cartId}/discount-requests', [CartOperationsController::class, 'requestDiscount']);
        Route::post('carts/{cartId}/lines', [CartOperationsController::class, 'addLine']);
        Route::post('carts/{cartId}/mixtures', [CartOperationsController::class, 'addMixture']);
        Route::put('carts/{cartId}/lines', [CartOperationsController::class, 'replaceLines']);
        Route::patch('carts/{cartId}/lines/{lineRef}', [CartOperationsController::class, 'updateLine']);
        Route::delete('carts/{cartId}/lines/{lineRef}', [CartOperationsController::class, 'deleteLine']);
        Route::delete('carts/{cartId}/lines', [CartOperationsController::class, 'clear']);
        Route::get('customers/lookup', [CartOperationsController::class, 'lookupCustomers']);
        Route::get('orders/same-day-for-customer', [CartOperationsController::class, 'sameDayForCustomer']);
        Route::get('loyalty-cards/lookup', [CartOperationsController::class, 'lookupLoyaltyCard']);
        Route::post('carts/{cartId}/loyalty', [CartOperationsController::class, 'attachLoyaltyCard']);
        Route::post('carts/{cartId}/payment/voucher', [CartOperationsController::class, 'applyVoucherPayment']);
        Route::post('carts/{cartId}/payment/points', [CartOperationsController::class, 'applyPointsPayment']);
    });

    Route::prefix('sales')->group(function () {
        Route::get('service-payment-rules', [ServicePaymentRuleController::class, 'index'])
            ->middleware('erp.permission:sales.create|pos.checkout.create|pos.terminal.view|pos.till_management.create|centrix_as_mobile.orders_card.create');
        Route::post('service-payment-rules', [ServicePaymentRuleController::class, 'store'])
            ->middleware('erp.permission:sales.create|pos.checkout.create|pos.terminal.view|pos.till_management.create|centrix_as_mobile.orders_card.create')
            ->middleware('erp.permission:sales.create|centrix_as_mobile.orders_card.create');
        Route::post('service-payment-rules/quote', [ServicePaymentRuleController::class, 'quote'])
            ->middleware('erp.permission:sales.create|pos.checkout.create|pos.terminal.view|pos.till_management.create|centrix_as_mobile.orders_card.create');
        Route::post('service-payment-rules/services', [ServicePaymentRuleController::class, 'registerService'])
            ->middleware('erp.permission:sales.create|pos.checkout.create|pos.terminal.view|pos.till_management.create|centrix_as_mobile.orders_card.create')
            ->middleware('erp.permission:sales.create|centrix_as_mobile.orders_card.create');
        Route::delete('service-payment-rules/{ruleId}', [ServicePaymentRuleController::class, 'destroy'])
            ->middleware('erp.permission:sales.create|pos.checkout.create|pos.terminal.view|pos.till_management.create|centrix_as_mobile.orders_card.create')
            ->middleware('erp.permission:sales.create|centrix_as_mobile.orders_card.create');
        Route::get('service-laborer-levels', [ServiceLaborerLevelController::class, 'index'])
            ->middleware('erp.permission:sales.create|pos.checkout.create|pos.terminal.view|pos.till_management.create|centrix_as_mobile.orders_card.create');
        Route::post('service-laborer-levels', [ServiceLaborerLevelController::class, 'store'])
            ->middleware('erp.permission:sales.create|pos.checkout.create|pos.terminal.view|pos.till_management.create|centrix_as_mobile.orders_card.create')
            ->middleware('erp.permission:sales.create|centrix_as_mobile.orders_card.create');
        Route::patch('service-laborer-levels/{levelId}', [ServiceLaborerLevelController::class, 'update'])
            ->middleware('erp.permission:sales.create|pos.checkout.create|pos.terminal.view|pos.till_management.create|centrix_as_mobile.orders_card.create')
            ->middleware('erp.permission:sales.create|centrix_as_mobile.orders_card.create');
        Route::get('service-laborers', [ServiceLaborerController::class, 'index'])
            ->middleware('erp.permission:sales.create|pos.checkout.create|pos.terminal.view|pos.till_management.create|centrix_as_mobile.orders_card.create');
        Route::get('service-laborer-payments', [ServiceLaborerPaymentsController::class, 'index'])
            ->middleware('erp.permission:sales.create|pos.checkout.create|pos.terminal.view|pos.till_management.create|centrix_as_mobile.orders_card.create')
            ->middleware('erp.permission:sales.view|sales.create|centrix_as_mobile.orders_card.view|centrix_as_mobile.orders_card.create|centrix_as_mobile.app.access');
        Route::get('service-laborers/{laborerId}/payments', [ServiceLaborerPaymentsController::class, 'show'])
            ->middleware('erp.permission:sales.create|pos.checkout.create|pos.terminal.view|pos.till_management.create|centrix_as_mobile.orders_card.create')
            ->middleware('erp.permission:sales.view|sales.create|centrix_as_mobile.orders_card.view|centrix_as_mobile.orders_card.create|centrix_as_mobile.app.access');
        Route::post('service-laborers/{laborerId}/earnings', [ServiceLaborerPaymentsController::class, 'storeEarning'])
            ->middleware('erp.permission:sales.create|pos.checkout.create|pos.terminal.view|pos.till_management.create|centrix_as_mobile.orders_card.create')
            ->middleware('erp.permission:sales.create|centrix_as_mobile.orders_card.create|centrix_as_mobile.app.access');
        Route::post('service-laborers', [ServiceLaborerController::class, 'store'])
            ->middleware('erp.permission:sales.create|pos.checkout.create|pos.terminal.view|pos.till_management.create|centrix_as_mobile.orders_card.create')
            ->middleware('erp.permission:sales.create|centrix_as_mobile.orders_card.create');
        Route::patch('service-laborers/{laborerId}', [ServiceLaborerController::class, 'update'])
            ->middleware('erp.permission:sales.create|pos.checkout.create|pos.terminal.view|pos.till_management.create|centrix_as_mobile.orders_card.create')
            ->middleware('erp.permission:sales.create|centrix_as_mobile.orders_card.create');
        Route::delete('service-laborers/{laborerId}', [ServiceLaborerController::class, 'destroy'])
            ->middleware('erp.permission:sales.create|pos.checkout.create|pos.terminal.view|pos.till_management.create|centrix_as_mobile.orders_card.create')
            ->middleware('erp.permission:sales.create|centrix_as_mobile.orders_card.create');
        Route::post('service-laborer-payments/payouts', [ServiceLaborerPaymentsController::class, 'storeWeeklyPayout'])
            ->middleware('erp.permission:admin.manage|accounting.manage|centrix_as_mobile.casual_payouts.create');
        Route::post('service-laborer-payments/payouts/{payoutId}/undo', [ServiceLaborerPaymentsController::class, 'undoPayout'])
            ->middleware('erp.permission:admin.manage|accounting.manage|centrix_as_mobile.casual_payouts.create');
        Route::post('service-laborer-payments/weekly-payout-groups/{groupId}/undo', [ServiceLaborerPaymentsController::class, 'undoWeeklyPayoutGroup'])
            ->middleware('erp.permission:admin.manage|accounting.manage|centrix_as_mobile.casual_payouts.create');
        Route::post('service-laborers/{laborerId}/payouts', [ServiceLaborerPaymentsController::class, 'storePayout'])
            ->middleware('erp.permission:admin.manage|accounting.manage|centrix_as_mobile.casual_payouts.create');
        Route::get('service-laborer-payments/statement', [ServiceLaborerAccountController::class, 'periodStatement'])
            ->middleware('erp.permission:sales.view|sales.create|centrix_as_mobile.orders_card.view|centrix_as_mobile.orders_card.create|centrix_as_mobile.app.access');
        Route::get('service-laborers/{laborerId}/statement', [ServiceLaborerAccountController::class, 'laborerStatement'])
            ->middleware('erp.permission:sales.view|sales.create|centrix_as_mobile.orders_card.view|centrix_as_mobile.orders_card.create|centrix_as_mobile.app.access');
        Route::get('service-laborers/{laborerId}/loans', [ServiceLaborerAccountController::class, 'loans'])
            ->middleware('erp.permission:sales.view|sales.create|centrix_as_mobile.orders_card.view|centrix_as_mobile.orders_card.create|centrix_as_mobile.app.access');
        Route::post('service-laborers/{laborerId}/loans', [ServiceLaborerAccountController::class, 'storeLoan'])
            ->middleware('erp.permission:admin.manage|accounting.manage|centrix_as_mobile.casual_payouts.create');
        Route::post('service-laborers/{laborerId}/loan-repayments', [ServiceLaborerAccountController::class, 'storeRepayment'])
            ->middleware('erp.permission:admin.manage|accounting.manage|centrix_as_mobile.casual_payouts.create');
        Route::post('service-laborer-loans/quote', [ServiceLaborerAccountController::class, 'quoteLoan'])
            ->middleware('erp.permission:admin.manage|accounting.manage|centrix_as_mobile.casual_payouts.create');
        Route::get('sold-services', [ServiceMaterialDebtController::class, 'soldServices'])
            ->middleware('erp.permission:sales.view|sales.create|centrix_as_mobile.orders_card.view|centrix_as_mobile.orders_card.create|centrix_as_mobile.app.access');
        Route::get('service-supplier-debts', [ServiceMaterialDebtController::class, 'unpaid'])
            ->middleware('erp.permission:sales.view|sales.create|purchasing.suppliers.view|centrix_as_mobile.orders_card.view|centrix_as_mobile.orders_card.create|centrix_as_mobile.app.access');
        Route::post('service-laborer-earnings', [ServiceLaborerPaymentsController::class, 'storeServiceEarnings'])
            ->middleware('erp.permission:sales.create|pos.checkout.create|pos.terminal.view|pos.till_management.create|centrix_as_mobile.orders_card.create')
            ->middleware('erp.permission:sales.create|centrix_as_mobile.orders_card.create|centrix_as_mobile.app.access');
        Route::patch('carts/{cartId}/payment/extras', [CartOperationsController::class, 'updateCartPaymentExtras']);
        Route::post('carts/{cartId}/payment/mpesa/stk-push', [MpesaPaymentController::class, 'stkPush']);
        Route::get('carts/{cartId}/payment/mpesa/status', [MpesaPaymentController::class, 'paymentStatus']);
        Route::get('carts/{cartId}/payment/mpesa/incoming', [MpesaPaymentController::class, 'lookupIncomingPayments']);
        Route::post('carts/{cartId}/payment/mpesa/apply', [MpesaPaymentController::class, 'applyIncomingPayment']);
        Route::post('carts/{cartId}/payment/mpesa/skip', [MpesaPaymentController::class, 'skipIncomingPayment']);
        Route::delete('carts/{cartId}/payment', [CartOperationsController::class, 'clearCartPayments']);
        Route::post('carts/{cartId}/checkout', [CheckoutController::class, 'fromCart']);
        Route::post('carts/{cartId}/checkout-quote', [CheckoutController::class, 'quoteFromCart']);
        Route::post('order-numbers/reserve', [OrderNumberReserveController::class, 'reserve']);
        Route::post('orders/{saleId}/restore-to-cart', [CartOperationsController::class, 'restoreHeldOrder']);
        Route::post('orders/{saleId}/cancel-held', [CartOperationsController::class, 'cancelHeldOrder']);
        Route::post('orders/{saleId}/cancel', [CartOperationsController::class, 'cancelOrder']);
        Route::post('orders/{saleId}/request-cancellation', [OrderWorkflowController::class, 'requestCancellation']);
    });

    Route::middleware('erp.permission:sales.manage')->prefix('sales')->group(function () {
        Route::get('orders/{saleId}/load-weight-status', [OrderWorkflowController::class, 'loadWeightStatus']);
        Route::post('orders/{saleId}/product-weights', [OrderWorkflowController::class, 'updateOrderProductWeights']);
        Route::post('orders/{saleId}/transition', [OrderWorkflowController::class, 'transition']);
        Route::post('orders/{saleId}/pod', [PodRecordController::class, 'storeForSale']);
    });

    Route::middleware('erp.permission:sales.orders.edit')->prefix('sales')->group(function () {
        Route::patch('orders/{saleId}/line-quantities', [BackofficeOrderLineEditController::class, 'updateLineQuantities']);
        Route::post('orders/merge', [SaleMergeController::class, 'merge']);
    });

    Route::post('sales/{saleId}/payments', [PaymentOperationsController::class, 'paySale'])
        ->middleware([
            'erp.module:payments,sales',
            'erp.permission:payments.manage|payments.sale_payments.create|sales.collect_payment.create',
        ]);
    Route::middleware(['erp.module:payments,sales', 'erp.permission:payments.manage'])->group(function () {
        Route::post('sales/{saleId}/convert-to-paid', [PaymentOperationsController::class, 'convertToPaid']);
        Route::post('sales/{saleId}/convert-to-unpaid', [PaymentOperationsController::class, 'convertToUnpaid']);
    });

    // ---- POS till ----
    Route::middleware([
        'erp.till_float',
        'erp.permission:pos.till|pos.checkout.create|pos.terminal.view',
    ])->prefix('pos')->group(function () {
        Route::post('sessions/open', [TillOperationsController::class, 'openSession']);
        Route::post('sessions/{sessionId}/add-float', [TillOperationsController::class, 'addFloat']);
        Route::post('sessions/{sessionId}/cash-movement', [TillOperationsController::class, 'recordCashMovement']);
        Route::post('sessions/{sessionId}/expenses', [TillOperationsController::class, 'recordSessionExpense']);
        Route::get('sessions/{sessionId}/expenses', [TillOperationsController::class, 'listSessionExpenses']);
        Route::get('expense-groups', [TillOperationsController::class, 'expenseGroups']);
        Route::post('sessions/{sessionId}/suspend', [TillOperationsController::class, 'suspendSession']);
        Route::post('sessions/{sessionId}/resume', [TillOperationsController::class, 'resumeSession']);
        Route::post('sessions/{sessionId}/handover', [TillOperationsController::class, 'handoverSession']);
        Route::post('sessions/{sessionId}/close', [TillOperationsController::class, 'closeSession']);
        Route::post('sessions/{sessionId}/reopen', [TillOperationsController::class, 'reopenSession']);
        Route::get('sessions/{sessionId}/x-report', [TillOperationsController::class, 'xReport']);
        Route::get('sessions/{sessionId}/z-report', [TillOperationsController::class, 'zReport']);
    });

    // ---- Inventory ----
    Route::middleware(['erp.module:inventory', 'erp.permission:inventory.view'])->prefix('inventory')->group(function () {
        Route::get('availability', [StockOperationsController::class, 'availability']);
    });

    Route::middleware(['erp.module:inventory', 'erp.permission:inventory.adjustments.create|inventory.manage'])
        ->prefix('inventory')
        ->group(function () {
            Route::post('adjust', [StockOperationsController::class, 'adjust']);
            Route::post('adjust/request', [StockOperationsController::class, 'requestAdjust']);
        });

    Route::middleware(['erp.module:inventory', 'erp.permission:inventory.damages.create|inventory.manage'])
        ->post('damages/request', [DamageController::class, 'requestStore']);

    Route::middleware(['erp.module:inventory', 'erp.permission:inventory.receipts.create|inventory.manage'])->prefix('inventory')->group(function () {
        Route::post('receive', [LpoReceiveController::class, 'store']);
    });

    Route::middleware(['erp.module:inventory', 'erp.permission:inventory.manage'])->prefix('inventory')->group(function () {
        Route::post('transfer', [StockTransferController::class, 'store']);
        Route::post('transfer/request', [StockTransferController::class, 'requestTransfer']);
        Route::get('branch-transfers', [BranchStockTransferController::class, 'index']);
        Route::post('branch-transfer/products', [BranchStockTransferController::class, 'bulkMoveProducts'])
            ->middleware('erp.permission:products.manage');
        Route::post('returns', [ReturnOperationsController::class, 'store']);
    });

    Route::middleware(['erp.module:inventory', 'erp.permission:inventory.transfers.create|inventory.manage'])
        ->prefix('inventory')
        ->group(function () {
            Route::get('branch-transfer/branches', [BranchStockTransferController::class, 'branches']);
            Route::post('branch-transfer', [BranchStockTransferController::class, 'store']);
            Route::post('branch-transfer/bulk', [BranchStockTransferController::class, 'storeMany']);
        });

    Route::middleware(['erp.module:inventory', 'erp.permission:inventory.stock_take.create|inventory.manage'])
        ->prefix('inventory')
        ->group(function () {
            Route::post('stock-take/{sessionId}/initialize', [StockTakeOperationsController::class, 'initialize']);
            Route::post('stock-take/{sessionId}/save-counts', [StockTakeOperationsController::class, 'saveCounts']);
            Route::post('stock-take/{sessionId}/complete', [StockTakeOperationsController::class, 'complete']);
        });

    Route::middleware([
        'erp.module:inventory',
        'erp.permission:inventory.stock_take.view|inventory.stock_take.create|inventory.stock_take.approve|inventory.manage',
    ])->prefix('inventory')->group(function () {
        Route::get('stock-take/{sessionId}/serial-variances', [StockTakeOperationsController::class, 'serialVariances']);
    });

    Route::middleware([
        'erp.module:inventory',
        'erp.permission:inventory.stock_take.create|inventory.stock_take.approve|inventory.manage',
    ])
        ->prefix('inventory')
        ->post('stock-take/{sessionId}/resolve-missing-serials', [
            StockTakeOperationsController::class,
            'resolveMissingSerials',
        ]);

    Route::middleware([
        'erp.module:inventory',
        'erp.permission:inventory.stock_take.create|inventory.stock_take.approve|inventory.manage',
    ])->prefix('inventory')->group(function () {
        Route::post('stock-take/{sessionId}/resolve-missing-serials', [
            StockTakeOperationsController::class,
            'resolveMissingSerials',
        ]);
    });

    Route::middleware(['erp.module:inventory', 'erp.permission:inventory.stock_take.reset'])
        ->prefix('inventory')
        ->group(function () {
            Route::post('stock-take/{sessionId}/reset-stocks', [StockTakeOperationsController::class, 'resetStocks']);
        });

    // ---- Accounting ----
    Route::middleware(['erp.module:accounting', 'erp.permission:accounting.view'])->prefix('accounting')->group(function () {
        Route::get('settings', [AccountingSettingsController::class, 'show']);
        Route::get('bank-accounts', [BankReconciliationController::class, 'bankAccounts']);
        Route::get('bank-accounts/{accountId}/register', [BankReconciliationController::class, 'register']);
        Route::get('bank-reconciliations', [BankReconciliationController::class, 'index']);
        Route::get('bank-reconciliations/{reconciliationId}', [BankReconciliationController::class, 'show']);
    });

    Route::middleware(['erp.module:accounting', 'erp.permission:accounting.manage'])->prefix('accounting')->group(function () {
        Route::patch('settings', [AccountingSettingsController::class, 'update']);
        Route::post('seed-chart-of-accounts', [AccountingSettingsController::class, 'seedChart']);
        Route::post('journal-entries', [JournalOperationsController::class, 'store']);
        Route::post('journal-entries/{entryId}/request-post', [JournalOperationsController::class, 'requestPost']);
        Route::post('journal-entries/{entryId}/post', [JournalOperationsController::class, 'post']);
        Route::post('journal-entries/{entryId}/reverse', [JournalOperationsController::class, 'reverse']);
        Route::get('fiscal-periods', [FiscalPeriodController::class, 'index']);
        Route::post('fiscal-periods', [FiscalPeriodController::class, 'store']);
        Route::post('fiscal-periods/{periodId}/close', [FiscalPeriodController::class, 'close']);
        Route::post('fiscal-periods/{periodId}/reopen', [FiscalPeriodController::class, 'reopen']);
        Route::post('year-end-close', [YearEndCloseController::class, 'store']);
        Route::get('integration/status', [ExternalAccountingController::class, 'status']);
        Route::get('quickbooks/connect-url', [ExternalAccountingController::class, 'quickBooksConnectUrl']);
        Route::get('quickbooks/accounts', [ExternalAccountingController::class, 'quickBooksAccounts']);
        Route::post('quickbooks/disconnect', [ExternalAccountingController::class, 'quickBooksDisconnect']);
        Route::get('account-mappings', [ExternalAccountingController::class, 'listMappings']);
        Route::put('account-mappings', [ExternalAccountingController::class, 'syncMappings']);
        Route::get('export-queue', [ExternalAccountingController::class, 'exportQueue']);
        Route::post('export-queue/process', [ExternalAccountingController::class, 'processExportQueue']);
        Route::post('export-queue/retry-failed', [ExternalAccountingController::class, 'retryFailedExports']);
        Route::post('bank-statement-preview', [BankReconciliationController::class, 'previewStatement']);
        Route::post('bank-reconciliations', [BankReconciliationController::class, 'store']);
        Route::post('bank-reconciliations/{reconciliationId}/statement-lines', [BankReconciliationController::class, 'importStatement']);
        Route::post('bank-reconciliations/{reconciliationId}/matches/apply-suggestions', [BankReconciliationController::class, 'applySuggestedMatches']);
        Route::post('bank-reconciliations/{reconciliationId}/matches', [BankReconciliationController::class, 'applyMatch']);
        Route::delete('bank-reconciliations/{reconciliationId}/matches/{matchId}', [BankReconciliationController::class, 'removeMatch']);
        Route::post('bank-reconciliations/{reconciliationId}/statement-lines/{statementLineId}/exclude', [BankReconciliationController::class, 'excludeStatementLine']);
        Route::post('bank-reconciliations/{reconciliationId}/clear-book-item', [BankReconciliationController::class, 'clearBookItem']);
        Route::post('bank-reconciliations/{reconciliationId}/adjustment', [BankReconciliationController::class, 'createAdjustment']);
        Route::post('bank-reconciliations/{reconciliationId}/complete', [BankReconciliationController::class, 'complete']);
        Route::delete('bank-reconciliations/{reconciliationId}', [BankReconciliationController::class, 'destroy']);
    });

    // Payment reconciliation is available through Centrix Payments even when the
    // organization does not license the broader Accounting module.
    Route::middleware([
        'erp.module:accounting,centrix_payments',
        'erp.permission:accounting.view|centrix_payments.reconcile.view',
    ])->prefix('accounting')->group(function () {
        Route::get('mpesa-reconciliation', [MpesaReconciliationController::class, 'index']);
        Route::get('mpesa-reconciliation/{paymentId}', [MpesaReconciliationController::class, 'show']);
        Route::get('equity-reconciliation', [EquityReconciliationController::class, 'index']);
        Route::get('equity-reconciliation/{paymentId}', [EquityReconciliationController::class, 'show']);
    });

    Route::middleware([
        'erp.module:accounting,centrix_payments',
        'erp.permission:accounting.manage|centrix_payments.reconcile.manage',
    ])->prefix('accounting')->group(function () {
        Route::post('mpesa-reconciliation/{paymentId}/apply', [MpesaReconciliationController::class, 'apply']);
        Route::post('mpesa-reconciliation/{paymentId}/ignore', [MpesaReconciliationController::class, 'ignore']);
        Route::post('equity-reconciliation/{paymentId}/apply', [EquityReconciliationController::class, 'apply']);
        Route::post('equity-reconciliation/{paymentId}/ignore', [EquityReconciliationController::class, 'ignore']);
    });

    // ---- HR / Attendance (clock device) ----
    Route::middleware(['erp.module:hr_payroll'])->prefix('attendance')->group(function () {
        Route::middleware('erp.permission:hr.manage|admin.manage')->group(function () {
            Route::post('clock-punch', [AttendanceClockController::class, 'punch']);
            Route::post('clock-in', [AttendanceClockController::class, 'clockIn']);
            Route::post('clock-out', [AttendanceClockController::class, 'clockOut']);
            Route::delete('clock-sessions/{session}', [AttendanceClockController::class, 'destroySession']);
            Route::patch('clock-sessions/{session}', [AttendanceClockController::class, 'updateSession']);
            Route::post('clock-sessions/day-times', [AttendanceClockController::class, 'syncDayPunchTimes']);
            Route::get('company-premises', [CompanyPremisesController::class, 'show']);
            Route::post('company-premises', [CompanyPremisesController::class, 'update']);
        });
        Route::get('clock-sessions', [AttendanceClockController::class, 'sessions'])
            ->middleware('erp.permission:hr.view');
        Route::get('missed-punches', [AttendanceMissedPunchesController::class, 'index'])
            ->middleware('erp.permission:hr.missed_punches.view|hr.duplicate_punches.view|hr.attendance.view|hr.view');
        Route::post('missed-punches/retry', [AttendanceMissedPunchesController::class, 'retry'])
            ->middleware('erp.permission:hr.manage|admin.manage');
        Route::post('missed-punches/auto-map', [AttendanceMissedPunchesController::class, 'autoMap'])
            ->middleware('erp.permission:hr.manage|admin.manage');
        Route::post('missed-punches/events/{event}/apply', [AttendanceMissedPunchesController::class, 'applyEvent'])
            ->middleware('erp.permission:hr.manage|admin.manage');
        Route::post('missed-punches/{session}/clock-out', [AttendanceMissedPunchesController::class, 'closeClockOut'])
            ->middleware('erp.permission:hr.manage|admin.manage');
        Route::post('duplicate-punches/dismiss', [AttendanceMissedPunchesController::class, 'dismissDuplicates'])
            ->middleware('erp.permission:hr.duplicate_punches.view|hr.attendance.view|hr.manage|hr.view|admin.manage');
        Route::post('sync-from-devices', [AttendanceMissedPunchesController::class, 'syncFromDevices'])
            ->middleware('erp.permission:hr.attendance.view|hr.attendance.create|hr.manage|hr.view|admin.manage');
        Route::get('company-mobile-sessions', [CompanyPremisesController::class, 'sessions'])
            ->middleware('erp.permission:hr.view');
        Route::get('field-sessions', [MobileFieldAttendanceController::class, 'index'])
            ->middleware('erp.permission:hr.attendance.view|hr.view');
        Route::get('field-rep-hr-linkage', [FieldRepHrLinkageController::class, 'index'])
            ->middleware('erp.permission:hr.attendance.view|hr.view');
        Route::get('field-sessions/{sessionId}/sign-in-photo/file', [MobileFieldAttendanceController::class, 'signInPhotoFile'])
            ->middleware('erp.permission:hr.attendance.view|hr.view');
        Route::get('field-sessions/{sessionId}/sign-out-photo/file', [MobileFieldAttendanceController::class, 'signOutPhotoFile'])
            ->middleware('erp.permission:hr.attendance.view|hr.view');
        Route::get('field-sessions/{sessionId}', [MobileFieldAttendanceController::class, 'show'])
            ->middleware('erp.permission:hr.attendance.view|hr.view');
        Route::patch('field-sessions/{sessionId}', [MobileFieldAttendanceController::class, 'update'])
            ->middleware('erp.permission:hr.manage');
        Route::post('field-sessions/{sessionId}/reopen', [MobileFieldAttendanceController::class, 'reopen'])
            ->middleware('erp.permission:hr.manage');
        Route::get('driver-sessions', [MobileDriverAttendanceAdminController::class, 'index'])
            ->middleware('erp.permission:hr.attendance.view|hr.view|fulfillment.view');
        Route::get('driver-sessions/{sessionId}', [MobileDriverAttendanceAdminController::class, 'show'])
            ->middleware('erp.permission:hr.attendance.view|hr.view|fulfillment.view');
        Route::post('driver-sessions/{sessionId}/reopen', [MobileDriverAttendanceAdminController::class, 'reopen'])
            ->middleware('erp.permission:hr.manage|fulfillment.manage');
    });

    // ---- HR / Payroll ----
    Route::middleware(['erp.module:hr_payroll,spa'])->prefix('payroll')->group(function () {
        Route::middleware('erp.permission:hr.view')->group(function () {
            Route::get('kenya-statutory', [PayrollOperationsController::class, 'kenyaStatutory']);
            Route::get('run-schedule', [PayrollOperationsController::class, 'runSchedule']);
            Route::get('calculate', [PayrollOperationsController::class, 'calculate']);
        });
        Route::middleware('erp.permission:hr.manage|hr.payroll.run|spa.staff.edit')->group(function () {
            Route::post('runs/{runId}/process', [PayrollOperationsController::class, 'processRun']);
            Route::post('runs/{runId}/process-auto', [PayrollOperationsController::class, 'processAuto']);
            Route::post('runs/{runId}/exclude-lines', [PayrollOperationsController::class, 'excludeLines']);
        });
        Route::middleware('erp.permission:hr.manage|hr.payroll.approve|spa.staff.edit')->group(function () {
            Route::post('runs/{runId}/approve', [PayrollOperationsController::class, 'approveRun']);
            Route::post('runs/{runId}/reject', [PayrollOperationsController::class, 'rejectRun']);
            Route::post('runs/{runId}/mark-paid', [PayrollOperationsController::class, 'markPaidRun']);
        });
        Route::middleware('erp.permission:hr.manage|hr.payroll.create|hr.payroll.view')->group(function () {
            Route::post('runs/{runId}/email-receipts', [PayrollOperationsController::class, 'emailReceipts']);
            Route::post('runs/{runId}/lines/{lineId}/email-receipt', [PayrollOperationsController::class, 'emailLineReceipt']);
        });
    });

    // ---- KRA device ----
    Route::middleware('erp.permission:products.manage|sales.create|pos.checkout.create|pos.terminal.view|pos.till_management.create')->prefix('kra')->group(function () {
        Route::post('register-products', [KraProductRegistrationController::class, 'register']);
    });

    Route::middleware('erp.permission:reports.kra_receipts.view|admin.kra_responses.view|pricing_tax.kra_invoices.view')->group(function () {
        Route::get('kra-responses', [KraResponseController::class, 'index']);
        Route::get('kra-responses/{kraResponse}', [KraResponseController::class, 'show']);
        Route::get('kra/device-status', [KraOperationsController::class, 'deviceStatus']);
        Route::post('kra-responses/{kraResponse}/retry', [KraOperationsController::class, 'retry']);
    });

    Route::middleware('erp.permission:pricing_tax.kra_invoices.credit|admin.manage')->group(function () {
        Route::get('kra/live-replay-candidates', [KraOperationsController::class, 'liveReplayCandidates']);
        Route::post('kra/live-replay-tasks', [KraOperationsController::class, 'queueLiveReplay']);
        Route::post(
            'kra-responses/{kraResponse}/re-fiscalize-live',
            [KraOperationsController::class, 'reFiscalizeLive']
        );
        Route::post('kra-responses/{kraResponse}/credit', [KraOperationsController::class, 'credit']);
    });

    Route::middleware('erp.permission:admin.manage')->group(function () {
        Route::post('kra/device-health', [KraOperationsController::class, 'deviceHealth']);
        Route::post('kra/device-upload', [KraOperationsController::class, 'deviceUploadPendingInvoices']);
        Route::post('kra/device-init', [KraOperationsController::class, 'deviceInit']);
        Route::post('kra/device-restart', [KraOperationsController::class, 'deviceRestart']);
        Route::post('kra/agent-package', [KraAgentController::class, 'issueAgentPackage']);
        Route::get('kra/agent/status', [KraAgentController::class, 'status']);
    });

    // Shop-PC CentrixKraAgent — Sanctum agent token only (no admin.manage).
    Route::get('kra/agent/commands/pending', [KraAgentController::class, 'pendingCommands']);
    Route::post('kra/agent/heartbeat', [KraAgentController::class, 'heartbeat']);
    Route::post('kra/agent/commands/{commandId}/result', [KraAgentController::class, 'commandResult']);

    // ---- Reports ----
    Route::middleware(['erp.report_module'])->prefix('reports')->group(function () {
        // Operational inventory screens (sidebar uses inventory.*) call these report endpoints.
        Route::get('stock-on-hand', [ReportController::class, 'stockOnHand'])
            ->middleware('erp.permission:reports.view|inventory.view|reports.stock_on_hand.view');
        Route::get('items-currently-in-stock', [ReportController::class, 'stockOnHand'])
            ->middleware('erp.permission:reports.view|inventory.view|reports.stock_on_hand.view');
        Route::get('low-stock', [ReportController::class, 'lowStock'])
            ->middleware('erp.permission:reports.view|inventory.view|reports.low_stock.view');
        Route::get('stock-movement', [ReportController::class, 'stockMovement'])
            ->middleware('erp.permission:reports.view|inventory.view|reports.stock_movement.view');
        Route::get('stock-chain', [ReportController::class, 'stockChain'])
            ->middleware('erp.permission:reports.view|inventory.view|reports.stock_chain.view');
        Route::get('stock-valuation', [ReportController::class, 'stockValuation'])
            ->middleware('erp.permission:reports.view|inventory.view|reports.stock_valuation.view');
        Route::get('inventory-valuation-summary', [ReportController::class, 'inventoryValuationSummary'])
            ->middleware('erp.permission:reports.view|inventory.view|reports.stock_valuation.view');
        Route::get('stock-reservations', [ReportController::class, 'stockReservations'])
            ->middleware('erp.permission:reports.view|inventory.view|reports.stock_reservations.view');
        Route::get('stock-receipts', [ReportController::class, 'stockReceipts'])
            ->middleware('erp.permission:reports.view|inventory.view|reports.stock_receipts.view');
        Route::get('stock-transfers', [ReportController::class, 'stockTransfers'])
            ->middleware('erp.permission:reports.view|inventory.view|reports.stock_transfers.view');
        Route::get('branch-stock-transfers', [ReportController::class, 'branchStockTransfers'])
            ->middleware('erp.permission:reports.view|inventory.view|reports.branch_stock_transfers.view');
        Route::get('damages', [ReportController::class, 'damages'])
            ->middleware('erp.permission:reports.view|inventory.view|reports.damages.view');
        Route::get('price-list', [ReportController::class, 'priceList'])
            ->middleware('erp.permission:reports.view|inventory.view|pricing_tax.price_list.view|reports.price_list.view');
        Route::get('product-price-sheet', [ReportController::class, 'productPriceSheet'])
            ->middleware('erp.permission:reports.view|inventory.view|pricing_tax.price_list.view|reports.price_list.view');

        // POS operational screens (e.g. /sales/end-of-day) use these report endpoints.
        Route::get('eod-cashier', [ReportController::class, 'eodCashier'])
            ->middleware('erp.permission:reports.view|pos.end_of_day.view|pos.till|pos.terminal.view|sales.orders.create|reports.eod_cashier.view');
        Route::get('eod-report', [ReportController::class, 'eodReport'])
            ->middleware('erp.permission:reports.view|pos.end_of_day.view|pos.till|pos.terminal.view|sales.orders.create|reports.eod_report.view');
        Route::get('till-sessions', [ReportController::class, 'tillSessions'])
            ->middleware('erp.permission:reports.view|pos.end_of_day.view|pos.till|pos.terminal.view|reports.till_sessions.view');

        // Sales operational and analytics reports.
        // sales.create covers AS / mobile reps who can sell but lack reports.view.
        Route::get('sales-by-user', [ReportController::class, 'salesByUser'])
            ->middleware('erp.permission:reports.view|sales.view|sales.create|sales.orders.view|pos.checkout.create|centrix_as_mobile.app.access|reports.sales_by_user.view');
        Route::get('sales-by-user-orders', [ReportController::class, 'salesByUserOrders'])
            ->middleware('erp.permission:reports.view|sales.view|sales.create|sales.orders.view|pos.checkout.create|centrix_as_mobile.app.access|reports.sales_by_user.view');
        Route::get('sales-by-user-orders/{saleId}', [ReportController::class, 'salesByUserOrder'])
            ->whereNumber('saleId')
            ->middleware('erp.permission:reports.view|sales.view|sales.create|sales.orders.view|pos.checkout.create|centrix_as_mobile.app.access|reports.sales_by_user.view');
        Route::get('sales-by-product', [ReportController::class, 'salesByProduct'])
            ->middleware('erp.permission:reports.view|sales.view|sales.create|reports.sales_by_product.view');
        Route::get('sales-by-supplier', [ReportController::class, 'salesBySupplier'])
            ->middleware('erp.permission:reports.view|sales.view|sales.create|reports.sales_by_supplier.view');
        Route::get('sales-by-customer', [ReportController::class, 'salesByCustomer'])
            ->middleware('erp.permission:reports.view|sales.view|sales.create|reports.sales_by_customer.view');
        Route::get('sales-by-channel', [ReportController::class, 'salesByChannel'])
            ->middleware('erp.permission:reports.view|sales.view|sales.create|reports.sales_by_channel.view');
        Route::get('daily-sales', [ReportController::class, 'dailySales'])
            ->middleware('erp.permission:reports.view|sales.view|sales.create|reports.daily_sales.view');
        Route::get('sales-pipeline', [ReportController::class, 'salesPipeline'])
            ->middleware('erp.permission:reports.view|sales.view|sales.create|reports.sales_pipeline.view');
        Route::get('vat-collected', [ReportController::class, 'vatCollected'])
            ->middleware('erp.permission:reports.view|sales.view|sales.create|reports.vat_collected.view');
        Route::get('category-sales', [ReportController::class, 'categorySales'])
            ->middleware('erp.permission:reports.view|sales.view|sales.create|reports.category_sales.view');
        Route::get('discount-summary', [ReportController::class, 'discountSummary'])
            ->middleware('erp.permission:reports.view|sales.view|sales.create|reports.discount_summary.view');
        Route::get('payment-collection', [ReportController::class, 'paymentCollection'])
            ->middleware('erp.permission:reports.view|sales.view|sales.create|reports.payment_collection.view');
        Route::get('returns', [ReportController::class, 'returns'])
            ->middleware('erp.permission:reports.view|sales.view|sales.create|reports.returns.view');

        // Distribution / fulfillment reports.
        Route::get('mobile-route-sales', [ReportController::class, 'routeSales'])
            ->middleware('erp.permission:reports.view|fulfillment.view|reports.mobile_route_sales.view');
        Route::get('dispatch-trips', [ReportController::class, 'dispatchTrips'])
            ->middleware('erp.permission:reports.view|fulfillment.view|reports.dispatch_trips.view');
        Route::get('trip-cash-settlement', [ReportController::class, 'tripCashSettlement'])
            ->middleware('erp.permission:reports.view|fulfillment.view|reports.trip_cash_settlement.view');
        Route::get('pod-compliance', [ReportController::class, 'podCompliance'])
            ->middleware('erp.permission:reports.view|fulfillment.view|reports.pod_compliance.view');
        Route::get('driver-deliveries', [ReportController::class, 'driverDeliveries'])
            ->middleware('erp.permission:reports.view|fulfillment.view|reports.driver_deliveries.view');
        Route::get('vehicle-trip-loads', [ReportController::class, 'vehicleTripLoads'])
            ->middleware('erp.permission:reports.view|fulfillment.view|reports.vehicle_trip_loads.view');
        Route::get('driver-trip-loads', [ReportController::class, 'driverTripLoads'])
            ->middleware('erp.permission:reports.view|fulfillment.view|reports.driver_trip_loads.view');

        // Purchasing operational reports (e.g. open LPO from accounts payable).
        Route::get('open-lpo', [ReportController::class, 'openLpo'])
            ->middleware('erp.permission:reports.view|purchasing.view|reports.open_lpo.view');
        Route::get('purchases-by-supplier', [ReportController::class, 'purchasesBySupplier'])
            ->middleware('erp.permission:reports.view|purchasing.view|reports.purchases_by_supplier.view');
        Route::get('supplier-returns', [ReportController::class, 'supplierReturns'])
            ->middleware('erp.permission:reports.view|purchasing.view|reports.supplier_returns.view');

        Route::middleware('erp.permission:reports.view|hr.view|accounting.view|inventory.view|sales.view|purchasing.view|fulfillment.view|customers.view|pos.end_of_day.view|pos.terminal.view|admin.view|pricing_tax.kra_invoices.view|catalogue.view')->group(function () {
            Route::get('/', [ReportController::class, 'catalog']);
            Route::get('dashboard', [ReportController::class, 'dashboard']);
            Route::get('filter-cashiers', [ReportController::class, 'filterCashiers']);

            Route::middleware('erp.permission:reports.builder')->prefix('builder')->group(function () {
                Route::get('schema', [ReportBuilderController::class, 'schema']);
                Route::get('sources', [ReportBuilderController::class, 'sources']);
                Route::post('suggest', [ReportBuilderController::class, 'suggest']);
                Route::get('templates', [ReportBuilderController::class, 'indexTemplates']);
                Route::post('templates', [ReportBuilderController::class, 'storeTemplate']);
                Route::get('templates/{templateId}', [ReportBuilderController::class, 'showTemplate']);
                Route::patch('templates/{templateId}', [ReportBuilderController::class, 'updateTemplate']);
                Route::delete('templates/{templateId}', [ReportBuilderController::class, 'destroyTemplate']);
                Route::post('preview', [ReportBuilderController::class, 'preview']);
                Route::get('templates/{templateId}/run', [ReportBuilderController::class, 'runTemplate']);
            });

            Route::get('kra-compliance-summary', [ReportController::class, 'kraComplianceSummary']);
            Route::get('kra-receipts', [ReportController::class, 'kraReceipts'])
                ->middleware('erp.permission:reports.kra_receipts.view|pricing_tax.kra_invoices.view|admin.kra_responses.view');
            Route::get('kra-unfiscalized-sales', [ReportController::class, 'kraUnfiscalizedSales']);
            Route::get('audit-trail', [ReportController::class, 'auditTrail']);
        });

        Route::middleware('erp.permission:reports.view|hospitality.reports.view')->group(function () {
            Route::get('hospitality-occupancy', [HospitalityReportController::class, 'occupancy']);
            Route::get('hospitality-kpi-occupancy', [HospitalityReportController::class, 'kpiOccupancy']);
            Route::get('hospitality-arrivals-departures', [HospitalityReportController::class, 'arrivalsDepartures']);
            Route::get('hospitality-folio-balances', [HospitalityReportController::class, 'folioBalances']);
            Route::get('hospitality-room-revenue', [HospitalityReportController::class, 'roomRevenue']);
            Route::get('hospitality-fnb-checks', [HospitalityReportController::class, 'fnbChecks']);
            Route::get('hospitality-fnb-by-outlet', [HospitalityReportController::class, 'fnbByOutlet']);
            Route::get('hospitality-fnb-by-hour', [HospitalityReportController::class, 'fnbByHour']);
            Route::get('hospitality-fnb-by-category', [HospitalityReportController::class, 'fnbByCategory']);
            Route::get('hospitality-open-checks', [HospitalityReportController::class, 'openChecks']);
            Route::get('hospitality-voids', [HospitalityReportController::class, 'voids']);
            Route::get('hospitality-manager-flash', [HospitalityReportController::class, 'managerFlash']);
            Route::get('hospitality-eod-cashier', [HospitalityReportController::class, 'eodCashier']);
            Route::get('hospitality-consumption-variance', [HospitalityReportController::class, 'consumptionVariance']);
        });
        Route::get('hospitality-profit-loss', [HospitalityReportController::class, 'profitLoss'])
            ->middleware('erp.permission:reports.profit_loss.view|accounting.profit_loss.view');

        Route::get('hospitality-payments-breakdown', [ReportController::class, 'hospitalityPaymentsBreakdown'])
            ->middleware('erp.permission:reports.view|hospitality.reports.view|hospitality.payments_breakdown.view');
        Route::get('hospitality-eod-report', [ReportController::class, 'hospitalityEodReport'])
            ->middleware('erp.permission:reports.view|hospitality.reports.view');

        Route::get('payroll-summary', [ReportController::class, 'payrollSummary'])
            ->middleware('erp.permission:reports.view|hr.view|reports.payroll_summary.view');
        Route::get('leave-balance', [HrReportController::class, 'leaveBalance'])
            ->middleware('erp.permission:reports.view|hr.view|hr.leave.view');
        Route::get('attendance-register', [HrReportController::class, 'attendanceRegister'])
            ->middleware('erp.permission:reports.view|hr.view|hr.attendance.view');
        Route::get('lateness-list', [HrReportController::class, 'latenessList'])
            ->middleware('erp.permission:reports.view|hr.view|hr.lateness.view');
        Route::get('statutory-deductions', [HrReportController::class, 'statutoryDeductions'])
            ->middleware('erp.permission:reports.view|hr.view|hr.payroll.view');
        Route::get('bank-transfer', [HrReportController::class, 'bankTransfer'])
            ->middleware('erp.permission:reports.view|hr.view|hr.payroll.view');
        Route::get('nssf-remittance', [HrReportController::class, 'nssfRemittance'])
            ->middleware('erp.permission:reports.view|hr.view|hr.payroll.view');
        Route::get('other-deductions', [HrReportController::class, 'otherDeductionsByPeriod'])
            ->middleware('erp.permission:reports.view|hr.view|hr.payroll.view');
        Route::get('cash-advances', [HrReportController::class, 'cashAdvances'])
            ->middleware('erp.permission:reports.view|hr.view|hr.cash_advances.view');
        Route::get('staff-turnover', [HrReportController::class, 'staffTurnover'])
            ->middleware('erp.permission:reports.view|hr.view|hr.employees.view');
        Route::get('headcount', [HrReportController::class, 'headcount'])
            ->middleware('erp.permission:reports.view|hr.view|hr.employees.view');
        Route::get('contract-expiry', [HrReportController::class, 'contractExpiry'])
            ->middleware('erp.permission:reports.view|hr.view|hr.employees.view');
        Route::get('hr-dashboard-kpi', [HrReportController::class, 'hrDashboardKpi'])
            ->middleware('erp.permission:reports.view|hr.view|hr.employees.view');

        Route::get('journal-register', [ReportController::class, 'journalRegister'])
            ->middleware('erp.permission:reports.view|accounting.view|payments.sale_payments.view|pos.end_of_day.view|pos.till_management.view|pos.payments_breakdown.view|reports.journal_register.view');
        Route::get('general-ledger', [AccountingReportController::class, 'generalLedger'])
            ->middleware('erp.permission:reports.view|accounting.view|payments.sale_payments.view|pos.end_of_day.view|pos.till_management.view|pos.payments_breakdown.view|accounting.general_ledger.view');
        Route::get('trial-balance', [AccountingReportController::class, 'trialBalance'])
            ->middleware('erp.permission:reports.view|accounting.view|payments.sale_payments.view|pos.end_of_day.view|pos.till_management.view|pos.payments_breakdown.view|accounting.trial_balance.view');
        Route::get('balance-sheet', [AccountingReportController::class, 'balanceSheet'])
            ->middleware('erp.permission:reports.view|accounting.view|payments.sale_payments.view|pos.end_of_day.view|pos.till_management.view|pos.payments_breakdown.view|accounting.balance_sheet.view');
        Route::get('cash-flow', [AccountingReportController::class, 'cashFlow'])
            ->middleware('erp.permission:reports.view|accounting.view|payments.sale_payments.view|pos.end_of_day.view|pos.till_management.view|pos.payments_breakdown.view|accounting.cash_flow.view');
        Route::get('accounts-receivable', [AccountingReportController::class, 'accountsReceivable'])
            ->middleware('erp.permission:reports.view|accounting.view|payments.sale_payments.view|pos.end_of_day.view|pos.till_management.view|pos.payments_breakdown.view|accounting.accounts_receivable.view');
        Route::get('accounts-payable', [AccountingReportController::class, 'accountsPayable'])
            ->middleware('erp.permission:reports.view|accounting.view|payments.sale_payments.view|pos.end_of_day.view|pos.till_management.view|pos.payments_breakdown.view|accounting.accounts_payable.view');
        Route::get('subledger-reconciliation', [AccountingReportController::class, 'subledgerReconciliation'])
            ->middleware('erp.permission:reports.view|accounting.view|payments.sale_payments.view|pos.end_of_day.view|pos.till_management.view|pos.payments_breakdown.view|reports.subledger_reconciliation.view');
        Route::get('ar-aging', [ReportController::class, 'arAging'])
            ->middleware('erp.permission:reports.view|accounting.view|payments.sale_payments.view|pos.end_of_day.view|pos.till_management.view|pos.payments_breakdown.view|reports.ar_aging.view');
        Route::get('top-debtors', [ReportController::class, 'topDebtors'])
            ->middleware('erp.permission:reports.view|accounting.view|payments.sale_payments.view|pos.end_of_day.view|pos.till_management.view|pos.payments_breakdown.view|reports.top_debtors.view');
        Route::get('invoice-payments', [ReportController::class, 'invoicePayments'])
            ->middleware('erp.permission:reports.view|accounting.view|payments.sale_payments.view|pos.end_of_day.view|pos.till_management.view|pos.payments_breakdown.view|reports.invoice_payments.view');
        Route::get('credit-outstanding', [ReportController::class, 'creditOutstanding'])
            ->middleware('erp.permission:reports.view|accounting.view|payments.sale_payments.view|pos.end_of_day.view|pos.till_management.view|pos.payments_breakdown.view|reports.credit_outstanding.view');
        Route::middleware('erp.permission:reports.profit_loss.view|accounting.profit_loss.view')->group(function () {
            Route::get('profit-loss-gl', [AccountingReportController::class, 'profitLossGl']);
            Route::get('profit-loss', [ReportController::class, 'profitLoss']);
        });
        Route::get('profit-loss-by-product', [ReportController::class, 'profitLossByProduct'])
            ->middleware('erp.permission:reports.profit_loss_by_product.view|reports.profit_loss.view|accounting.profit_loss.view');
        Route::get('payments-breakdown', [ReportController::class, 'paymentsBreakdown'])
            ->middleware('erp.permission:reports.view|accounting.view|payments.sale_payments.view|pos.end_of_day.view|pos.till_management.view|pos.payments_breakdown.view|sales.orders.create');

        // Hotel & Bar / AS shop expenses report — do not require the Accounting app.
        Route::get('expenses', [ReportController::class, 'expenses'])
            ->middleware('erp.permission:reports.view|accounting.view|hospitality.reports.view|hospitality.dashboard.view|pos.end_of_day.view|pos.till_management.view|centrix_as_mobile.app.access|sales.create|reports.expenses.view|accounting.expenses.view');

        Route::get('customers/{customerNum}/statement', [ReportController::class, 'customerStatement'])
            ->middleware('erp.permission:reports.view|customers.view|centrix_as_mobile.app.access|reports.customer_statement.view');
    });

    // ---- Hotel & Bar POS (hospitality checks — not retail carts) ----
    Route::prefix('hospitality/pos')->group(function () {
        Route::get('catalog', [HospitalityPosController::class, 'catalog'])
            ->middleware('erp.permission:hotel_bar_pos.terminal.view');
        Route::patch('catalog/{product}/price', [HospitalityPosController::class, 'updateCatalogPrice'])
            ->middleware('erp.permission:hotel_bar_pos.checks.edit|products.manage')
            ->where('product', '[^/]+');
        Route::get('rooms', [HospitalityPosController::class, 'sellableRooms'])
            ->middleware('erp.permission:hotel_bar_pos.terminal.view');
        Route::get('settings', [HospitalityPosController::class, 'settings'])
            ->middleware('erp.permission:hotel_bar_pos.terminal.view');
        Route::get('checks/held', [HospitalityPosController::class, 'held'])
            ->middleware('erp.permission:hotel_bar_pos.checks.view');
        Route::get('checks/collectible', [HospitalityPosController::class, 'collectible'])
            ->middleware('erp.permission:hotel_bar_pos.checks.view');
        Route::post('check-numbers/reserve', [HospitalityPosController::class, 'reserveCheckNumbers'])
            ->middleware('erp.permission:hotel_bar_pos.checks.create');
        Route::post('checks/offline-sync', [HospitalityPosController::class, 'offlineSync'])
            ->middleware('erp.permission:hotel_bar_pos.checks.create|hotel_bar_pos.checks.edit');
        Route::post('checks', [HospitalityPosController::class, 'openCheck'])
            ->middleware('erp.permission:hotel_bar_pos.checks.create');
        Route::get('checks/{checkId}', [HospitalityPosController::class, 'showCheck'])
            ->middleware('erp.permission:hotel_bar_pos.checks.view')
            ->whereNumber('checkId');
        Route::patch('checks/{checkId}/table', [HospitalityPosController::class, 'assignTable'])
            ->middleware('erp.permission:hotel_bar_pos.checks.edit')
            ->whereNumber('checkId');
        Route::patch('checks/{checkId}/guest', [HospitalityPosController::class, 'assignGuest'])
            ->middleware('erp.permission:hotel_bar_pos.checks.edit')
            ->whereNumber('checkId');
        Route::post('checks/{checkId}/lines', [HospitalityPosController::class, 'addLine'])
            ->middleware('erp.permission:hotel_bar_pos.checks.edit')
            ->whereNumber('checkId');
        Route::post('checks/{checkId}/room-stays', [HospitalityPosController::class, 'addRoomStay'])
            ->middleware('erp.permission:hotel_bar_pos.checks.edit')
            ->whereNumber('checkId');
        Route::patch('checks/{checkId}/lines/{lineId}', [HospitalityPosController::class, 'updateLine'])
            ->middleware('erp.permission:hotel_bar_pos.checks.edit')
            ->whereNumber('checkId')
            ->whereNumber('lineId');
        Route::delete('checks/{checkId}/lines/{lineId}', [HospitalityPosController::class, 'removeLine'])
            ->middleware('erp.permission:hotel_bar_pos.checks.edit')
            ->whereNumber('checkId')
            ->whereNumber('lineId');
        Route::post('checks/{checkId}/clear', [HospitalityPosController::class, 'clear'])
            ->middleware('erp.permission:hotel_bar_pos.checks.edit')
            ->whereNumber('checkId');
        Route::post('checks/{checkId}/hold', [HospitalityPosController::class, 'hold'])
            ->middleware('erp.permission:hotel_bar_pos.checks.edit')
            ->whereNumber('checkId');
        Route::post('checks/{checkId}/resume', [HospitalityPosController::class, 'resume'])
            ->middleware('erp.permission:hotel_bar_pos.checks.edit')
            ->whereNumber('checkId');
        Route::post('checks/{checkId}/settle', [HospitalityPosController::class, 'settle'])
            ->middleware('erp.permission:hotel_bar_pos.checks.edit')
            ->whereNumber('checkId');
        Route::post('checks/{checkId}/save', [HospitalityPosController::class, 'save'])
            ->middleware('erp.permission:hotel_bar_pos.checks.edit')
            ->whereNumber('checkId');
        Route::post('checks/{checkId}/void', [HospitalityPosController::class, 'voidCheck'])
            ->middleware('erp.permission:hotel_bar_pos.checks.edit')
            ->whereNumber('checkId');
    });

    // ---- Hospitality Backoffice (settings + F&B recipes + rooms/outlets) ----
    Route::prefix('hospitality')->group(function () {
        Route::get('settings', [HospitalitySettingsController::class, 'show'])
            ->middleware('erp.permission:hospitality.settings.view');
        Route::patch('settings', [HospitalitySettingsController::class, 'update'])
            ->middleware('erp.permission:hospitality.settings.edit');
        Route::get('recipes', [HospitalityRecipeController::class, 'index'])
            ->middleware('erp.permission:hospitality.settings.view');
        Route::post('recipes', [HospitalityRecipeController::class, 'store'])
            ->middleware('erp.permission:hospitality.settings.edit');
        Route::put('recipes/{recipeId}', [HospitalityRecipeController::class, 'update'])
            ->middleware('erp.permission:hospitality.settings.edit')
            ->whereNumber('recipeId');
        Route::delete('recipes/{recipeId}', [HospitalityRecipeController::class, 'destroy'])
            ->middleware('erp.permission:hospitality.settings.edit')
            ->whereNumber('recipeId');

        Route::get('outlets', [HospitalityOutletController::class, 'index'])
            ->middleware('erp.permission:hospitality.outlets.view');
        Route::post('outlets', [HospitalityOutletController::class, 'store'])
            ->middleware('erp.permission:hospitality.outlets.create');
        Route::patch('outlets/{id}', [HospitalityOutletController::class, 'update'])
            ->middleware('erp.permission:hospitality.outlets.edit')
            ->whereNumber('id');

        Route::get('floor-tables', [HospitalityFloorTableController::class, 'index'])
            ->middleware('erp.permission:hospitality.outlets.view');
        Route::post('floor-tables', [HospitalityFloorTableController::class, 'store'])
            ->middleware('erp.permission:hospitality.outlets.create');
        Route::patch('floor-tables/{id}', [HospitalityFloorTableController::class, 'update'])
            ->middleware('erp.permission:hospitality.outlets.edit')
            ->whereNumber('id');

        Route::apiResource('room-types', HospitalityRoomTypeController::class)
            ->middlewareFor(['index', 'show'], ['erp.permission:hospitality.rooms.view'])
            ->middlewareFor(['store', 'update', 'destroy'], ['erp.permission:hospitality.rooms.create|hospitality.rooms.edit']);
        Route::post('rooms/bulk', [HospitalityRoomController::class, 'bulkStore'])
            ->middleware('erp.permission:hospitality.rooms.create|hospitality.rooms.edit');
        Route::apiResource('rooms', HospitalityRoomController::class)
            ->middlewareFor(['index', 'show'], ['erp.permission:hospitality.rooms.view'])
            ->middlewareFor(['store', 'update', 'destroy'], ['erp.permission:hospitality.rooms.create|hospitality.rooms.edit']);

        Route::get('rate-plans', [HospitalityRatePlanController::class, 'index'])
            ->middleware('erp.permission:hospitality.rooms.view');
        Route::post('rate-plans', [HospitalityRatePlanController::class, 'store'])
            ->middleware('erp.permission:hospitality.rooms.create|hospitality.rooms.edit');
        Route::put('rate-plans/{id}', [HospitalityRatePlanController::class, 'update'])
            ->middleware('erp.permission:hospitality.rooms.edit')
            ->whereNumber('id');
        Route::delete('rate-plans/{id}', [HospitalityRatePlanController::class, 'destroy'])
            ->middleware('erp.permission:hospitality.rooms.edit')
            ->whereNumber('id');

        Route::get('dashboard', [HospitalityDashboardController::class, 'summary'])
            ->middleware('erp.permission:hospitality.dashboard.view');

        Route::get('checks', [HospitalityCheckController::class, 'index'])
            ->middleware('erp.permission:hospitality.dashboard.view|hospitality.reports.view|hospitality.orders.view|hotel_bar_pos.checks.view');
        Route::get('checks/{id}', [HospitalityCheckController::class, 'show'])
            ->middleware('erp.permission:hospitality.dashboard.view|hospitality.reports.view|hospitality.orders.view|hotel_bar_pos.checks.view')
            ->whereNumber('id');

        Route::get('reservations', [HospitalityReservationController::class, 'index'])
            ->middleware('erp.permission:hospitality.reservations.view');
        Route::post('reservations', [HospitalityReservationController::class, 'store'])
            ->middleware('erp.permission:hospitality.reservations.create');
        Route::get('reservations/{id}', [HospitalityReservationController::class, 'show'])
            ->middleware('erp.permission:hospitality.reservations.view')
            ->whereNumber('id');
        Route::put('reservations/{id}', [HospitalityReservationController::class, 'update'])
            ->middleware('erp.permission:hospitality.reservations.edit')
            ->whereNumber('id');
        Route::post('reservations/{id}/status', [HospitalityReservationController::class, 'setStatus'])
            ->middleware('erp.permission:hospitality.reservations.edit')
            ->whereNumber('id');

        Route::get('folios', [HospitalityFolioController::class, 'index'])
            ->middleware('erp.permission:hospitality.folios.view');
        Route::get('folios/open', [HospitalityFolioController::class, 'openList'])
            ->middleware('erp.permission:hospitality.folios.view|hotel_bar_pos.room_charge.create');
        Route::post('folios', [HospitalityFolioController::class, 'store'])
            ->middleware('erp.permission:hospitality.folios.create');
        Route::get('folios/{id}', [HospitalityFolioController::class, 'show'])
            ->middleware('erp.permission:hospitality.folios.view')
            ->whereNumber('id');
        Route::post('folios/{id}/charges', [HospitalityFolioController::class, 'addCharge'])
            ->middleware('erp.permission:hospitality.folios.edit')
            ->whereNumber('id');
        Route::post('folios/{id}/payments', [HospitalityFolioController::class, 'addPayment'])
            ->middleware('erp.permission:hospitality.folios.edit')
            ->whereNumber('id');

        Route::get('front-desk/board', [HospitalityFrontDeskController::class, 'board'])
            ->middleware('erp.permission:hospitality.frontdesk.view');
        Route::get('front-desk/arrivals', [HospitalityFrontDeskController::class, 'arrivals'])
            ->middleware('erp.permission:hospitality.frontdesk.view');
        Route::get('front-desk/departures', [HospitalityFrontDeskController::class, 'departures'])
            ->middleware('erp.permission:hospitality.frontdesk.view');
        Route::get('front-desk/in-house', [HospitalityFrontDeskController::class, 'inHouse'])
            ->middleware('erp.permission:hospitality.frontdesk.view');
        Route::post('front-desk/check-in', [HospitalityFrontDeskController::class, 'checkIn'])
            ->middleware('erp.permission:hospitality.frontdesk.edit');
        Route::post('front-desk/folios/{folioId}/check-out', [HospitalityFrontDeskController::class, 'checkOut'])
            ->middleware('erp.permission:hospitality.frontdesk.edit')
            ->whereNumber('folioId');
        Route::post('front-desk/folios/{folioId}/assign-room', [HospitalityFrontDeskController::class, 'assignRoom'])
            ->middleware('erp.permission:hospitality.frontdesk.edit')
            ->whereNumber('folioId');
        Route::post('front-desk/rooms/{roomId}/check-out', [HospitalityFrontDeskController::class, 'checkOutRoom'])
            ->middleware('erp.permission:hospitality.frontdesk.edit')
            ->whereNumber('roomId');
        Route::post('front-desk/rooms/{roomId}/assign-room', [HospitalityFrontDeskController::class, 'reassignOccupiedRoom'])
            ->middleware('erp.permission:hospitality.frontdesk.edit')
            ->whereNumber('roomId');

        Route::get('housekeeping', [HospitalityHousekeepingController::class, 'board'])
            ->middleware('erp.permission:hospitality.housekeeping.view');
        Route::patch('housekeeping/rooms/{roomId}', [HospitalityHousekeepingController::class, 'setStatus'])
            ->middleware('erp.permission:hospitality.housekeeping.edit')
            ->whereNumber('roomId');

        Route::get('night-audit/preview', [HospitalityNightAuditController::class, 'preview'])
            ->middleware('erp.permission:hospitality.night_audit.view');
        Route::get('night-audit/history', [HospitalityNightAuditController::class, 'history'])
            ->middleware('erp.permission:hospitality.night_audit.view');
        Route::post('night-audit/run', [HospitalityNightAuditController::class, 'run'])
            ->middleware('erp.permission:hospitality.night_audit.create');

        Route::get('reports/{slug}', [HospitalityReportController::class, 'show'])
            ->middleware('erp.permission:hospitality.reports.view');
    });

    // ---- AI assistant ----
    Route::middleware('erp.permission:ai.assist')->prefix('ai')->group(function () {
        Route::get('status', [AiAssistantController::class, 'status']);
        Route::get('health', [AiAssistantController::class, 'health']);
        Route::get('schemas', [AiAssistantController::class, 'schemas']);
        Route::post('chat', [AiAssistantController::class, 'chat'])
            ->middleware('throttle:ai-chat');
        Route::post('chat/stream', [AiAssistantController::class, 'chatStream'])
            ->middleware('throttle:ai-chat');
        Route::post('teach', [AiAssistantController::class, 'teach']);
        Route::post('feedback', [AiAssistantController::class, 'feedback'])
            ->middleware('throttle:ai-chat');
        Route::post('transcribe', [AiAssistantController::class, 'transcribe'])
            ->middleware('throttle:ai-chat');
        Route::post('explore', [AiAssistantController::class, 'explore']);
        Route::post('knowledge/{id}/confirm', [AiAssistantController::class, 'confirmKnowledge']);
        Route::delete('knowledge/{id}', [AiAssistantController::class, 'discardKnowledge']);

        Route::prefix('insights')->group(function () {
            Route::get('dashboard', [AiInsightsController::class, 'dashboard']);
            Route::get('catalog', [AiInsightsController::class, 'catalog']);
            Route::post('analyze-report', [AiInsightsController::class, 'analyzeReport']);
            Route::post('ask', [AiInsightsController::class, 'ask']);
            Route::post('stock-pulse', [AiInsightsController::class, 'stockPulse']);
            Route::post('sales-brief', [AiInsightsController::class, 'salesBrief']);
            Route::post('run', [AiInsightsController::class, 'run']);
            Route::post('explain-screen', [AiInsightsController::class, 'explainScreen']);
            Route::post('deliver', [AiInsightsController::class, 'deliver']);
        });
    });
});
