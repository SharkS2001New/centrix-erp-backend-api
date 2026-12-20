<?php

use App\Http\Controllers\Api\V1\AiSettingsController;
use App\Http\Middleware\EnforceMobileSalesWritePolicy;
use App\Http\Controllers\Api\V1\AttendanceClockDeviceController;
use App\Http\Controllers\Api\V1\HikvisionDeviceController;
use App\Http\Controllers\Api\V1\AttendanceMobileDeviceController;
use App\Http\Controllers\Api\V1\AuditLogController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\BackgroundJobDispatchController;
use App\Http\Controllers\Api\V1\BackgroundTaskController;
use App\Http\Controllers\Api\V1\Operations\AttendanceMissedPunchesController;
use App\Http\Controllers\Api\V1\Operations\AttendanceClockController;
use App\Http\Controllers\Api\V1\Operations\CompanyPremisesController;
use App\Http\Controllers\Api\V1\Operations\BranchStockTransferController;
use App\Http\Controllers\Api\V1\BranchController;
use App\Http\Controllers\Api\V1\CartLineController;
use App\Http\Controllers\Api\V1\CategoryController;
use App\Http\Controllers\Api\V1\ChartOfAccountController;
use App\Http\Controllers\Api\V1\CurrentStockController;
use App\Http\Controllers\Api\V1\CustomerController;
use App\Http\Controllers\Api\V1\CustomerInvoiceController;
use App\Http\Controllers\Api\V1\CustomerInvoicePaymentController;
use App\Http\Controllers\Api\V1\CreditNoteController;
use App\Http\Controllers\Api\V1\CustomerReturnController;
use App\Http\Controllers\Api\V1\MobileOrdersQuickActionsController;
use App\Http\Controllers\Api\V1\CentrixPayments\DashboardController as CentrixPaymentsDashboardController;
use App\Http\Controllers\Api\V1\CentrixPayments\PaymentAccountController as CentrixPaymentAccountController;
use App\Http\Controllers\Api\V1\CentrixPayments\TransactionController as CentrixPaymentTransactionController;
use App\Http\Controllers\Api\V1\MpesaPaybillAccountController;
use App\Http\Controllers\Api\V1\EquityBankAccountController;
use App\Http\Controllers\Api\V1\DamageController;
use App\Http\Controllers\Api\V1\DepartmentController;
use App\Http\Controllers\Api\V1\DispatchTripController;
use App\Http\Controllers\Api\V1\Driving\DrivingBranchController;
use App\Http\Controllers\Api\V1\Driving\DrivingSchoolController;
use App\Http\Controllers\Api\V1\Driving\DrivingStaffController;
use App\Http\Controllers\Api\V1\Driving\DrivingTheoryController;
use App\Http\Controllers\Api\V1\DriverController;
use App\Http\Controllers\Api\V1\EmployeeAllowanceController;
use App\Http\Controllers\Api\V1\EmployeeAttendanceController;
use App\Http\Controllers\Api\V1\EmployeeBankAccountController;
use App\Http\Controllers\Api\V1\EmployeeCashAdvanceController;
use App\Http\Controllers\Api\V1\EmployeeController;
use App\Http\Controllers\Api\V1\EmployeeDeductionController;
use App\Http\Controllers\Api\V1\EmployeeDocumentController;
use App\Http\Controllers\Api\V1\EmployeeEmergencyContactController;
use App\Http\Controllers\Api\V1\EmployeeKpiController;
use App\Http\Controllers\Api\V1\EmployeeLeaveBalanceController;
use App\Http\Controllers\Api\V1\EmployeeLeaveDayController;
use App\Http\Controllers\Api\V1\EmployeeNextOfKinController;
use App\Http\Controllers\Api\V1\EmployeeOvertimeController;
use App\Http\Controllers\Api\V1\ErpCapabilitiesController;
use App\Http\Controllers\Api\V1\ErpSettingsController;
use App\Http\Controllers\Api\V1\ExpenseController;
use App\Http\Controllers\Api\V1\InvestorController;
use App\Http\Controllers\Api\V1\ExpenseGroupController;
use App\Http\Controllers\Api\V1\InAppNotificationController;
use App\Http\Controllers\Api\V1\InventoryTransactionController;
use App\Http\Controllers\Api\V1\JournalEntryController;
use App\Http\Controllers\Api\V1\JournalEntryLineController;
use App\Http\Controllers\Api\V1\KraResponseController;
use App\Http\Controllers\Api\V1\KraAgentController;
use App\Http\Controllers\Api\V1\Operations\KraOperationsController;
use App\Http\Controllers\Api\V1\LoyaltyCardController;
use App\Http\Controllers\Api\V1\LpoAttachmentController;
use App\Http\Controllers\Api\V1\LpoMstController;
use App\Http\Controllers\Api\V1\LpoStatusController;
use App\Http\Controllers\Api\V1\LpoSupplierInvoiceController;
use App\Http\Controllers\Api\V1\LpoTxnController;
use App\Http\Controllers\Api\V1\MobileFieldAttendanceController;
use App\Http\Controllers\Api\V1\MobileLoadingSheetController;
use App\Http\Controllers\Api\V1\MobilePickingSheetController;
use App\Http\Controllers\Api\V1\Operations\CompanyMobileAttendanceController;
use App\Http\Controllers\Api\V1\Operations\ExternalAccountingController;
use App\Http\Controllers\Api\V1\Operations\MpesaPaymentController;
use App\Http\Controllers\Api\V1\Operations\EquityPaymentController;
use App\Http\Controllers\Api\V1\OrganizationController;
use App\Http\Controllers\Api\V1\OrganizationHolidayController;
use App\Http\Controllers\Api\V1\OrganizationKpiController;
use App\Http\Controllers\Api\V1\OrganizationLeaveSettingsController;
use App\Http\Controllers\Api\V1\OrganizationProvisionController;
use App\Http\Controllers\Api\V1\PaginatedFetchController;
use App\Http\Controllers\Api\V1\PaymentMethodController;
use App\Http\Controllers\Api\V1\PayPeriodController;
use App\Http\Controllers\Api\V1\PayrollDeductionTypeController;
use App\Http\Controllers\Api\V1\PayrollLineController;
use App\Http\Controllers\Api\V1\PayrollRunController;
use App\Http\Controllers\Api\V1\PermissionController;
use App\Http\Controllers\Api\V1\PlatformActiveSessionsController;
use App\Http\Controllers\Api\V1\PlatformAdminUserController;
use App\Http\Controllers\Api\V1\PlatformAiTrainingController;
use App\Http\Controllers\Api\V1\PlatformContractController;
use App\Http\Controllers\Api\V1\PlatformMarketingPortfolioController;
use App\Http\Controllers\Api\V1\PlatformMailController;
use App\Http\Controllers\Api\V1\PlatformPlanController;
use App\Http\Controllers\Api\V1\PlatformPaybillController;
use App\Http\Controllers\Api\V1\SetupProfileMenuController;
use App\Http\Controllers\Api\V1\PlatformSubscriptionController;
use App\Http\Controllers\Api\V1\PlatformDatabaseBackupController;
use App\Http\Controllers\Api\V1\PlatformPublicMediaStorageController;
use App\Http\Controllers\Api\V1\RetailPackageImportController;
use App\Http\Controllers\Api\V1\PlatformSystemIssueReportController;
use App\Http\Controllers\Api\V1\PlatformWhatsNewController;
use App\Http\Controllers\Api\V1\WhatsNewController;
use App\Http\Controllers\Api\V1\PlatformKenyaPayrollSettingsController;
use App\Http\Controllers\Api\V1\PlatformPayrollScheduleSettingsController;
use App\Http\Controllers\Api\V1\PlatformSystemIssueAlertSettingsController;
use App\Http\Controllers\Api\V1\PlatformPrintAgentMsiController;
use App\Http\Controllers\Api\V1\QzTrayController;
use App\Http\Controllers\Api\V1\SystemIssueReportController;
use App\Http\Controllers\Api\V1\PlatformInvoiceController;
use App\Http\Controllers\Api\V1\PlatformOrganizationCacheController;
use App\Http\Controllers\Api\V1\PodRecordController;
use App\Http\Controllers\Api\V1\PosCatalogPricingController;
use App\Http\Controllers\Api\V1\PositionController;
use App\Http\Controllers\Api\V1\PriceHistoryController;
use App\Http\Controllers\Api\V1\ProductController;
use App\Http\Controllers\Api\V1\ProductAttributeController;
use App\Http\Controllers\Api\V1\ProductStyleController;
use App\Http\Controllers\Api\V1\RemoteImageController;
use App\Http\Controllers\Api\V1\CustomerImportController;
use App\Http\Controllers\Api\V1\ProductImportController;
use App\Http\Controllers\Api\V1\SalesImportController;
use App\Http\Controllers\Api\V1\EmployeeImportController;
use App\Http\Controllers\Api\V1\SupplierImportController;
use App\Http\Controllers\Api\V1\CategoryImportController;
use App\Http\Controllers\Api\V1\SubCategoryImportController;
use App\Http\Controllers\Api\V1\UomImportController;
use App\Http\Controllers\Api\V1\VatImportController;
use App\Http\Controllers\Api\V1\RouteImportController;
use App\Http\Controllers\Api\V1\RetailPackageSettingController;
use App\Http\Controllers\Api\V1\ReturnRecordController;
use App\Http\Controllers\Api\V1\RoleController;
use App\Http\Controllers\Api\V1\RouteModelController;
use App\Http\Controllers\Api\V1\RouteScheduleController;
use App\Http\Controllers\Api\V1\SaleController;
use App\Http\Controllers\Api\V1\SaleItemController;
use App\Http\Controllers\Api\V1\SalePaymentController;
use App\Http\Controllers\Api\V1\SalesRepStockAllocationController;
use App\Http\Controllers\Api\V1\IntermediarySettlementController;
use App\Http\Controllers\Api\V1\SerializedInventoryController;
use App\Http\Controllers\Api\V1\Spa\SpaController;
use App\Http\Controllers\Api\V1\Spa\SpaDepositController;
use App\Http\Controllers\Api\V1\Spa\SpaPayrollController;
use App\Http\Controllers\Api\V1\Spa\SpaCommerceController;
use App\Http\Controllers\Api\V1\StockReceiptController;
use App\Http\Controllers\Api\V1\ExpiringBatchController;
use App\Http\Controllers\Api\V1\StockReservationController;
use App\Http\Controllers\Api\V1\StockTakeLineController;
use App\Http\Controllers\Api\V1\StockTakeSessionController;
use App\Http\Controllers\Api\V1\SubCategoryController;
use App\Http\Controllers\Api\V1\SupplierController;
use App\Http\Controllers\Api\V1\SupplierPaymentController;
use App\Http\Controllers\Api\V1\SupplierReturnController;
use App\Http\Controllers\Api\V1\SupplierCreditNoteController;
use App\Http\Controllers\Api\V1\SupplierReturnDocumentController;
use App\Http\Controllers\Api\V1\SystemSettingController;
use App\Http\Controllers\Api\V1\TemporaryCartController;
use App\Http\Controllers\Api\V1\TillController;
use App\Http\Controllers\Api\V1\TillFloatSessionController;
use App\Http\Controllers\Api\V1\ProductSizeController;
use App\Http\Controllers\Api\V1\UomController;
use App\Http\Controllers\Api\V1\UserController;
use App\Http\Controllers\Api\V1\VatController;
use App\Http\Controllers\Api\V1\VehicleController;
use App\Http\Controllers\Api\V1\VoucherController;
use App\Http\Controllers\Api\V1\WhatsappAdminController;
use App\Http\Controllers\Api\V1\WhatsAppWebhookController;
use App\Http\Controllers\Api\V1\WhatsAppSettingsController;
use App\Http\Controllers\Api\V1\PlatformWhatsAppController;
use App\Http\Controllers\Api\V1\PlatformWhatsAppTrainingController;
use App\Http\Controllers\Api\V1\PlatformFcmPushController;
use App\Http\Controllers\Api\V1\WorkShiftController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Route; 

Broadcast::routes([
    'middleware' => [
        \App\Http\Middleware\AuthenticateApiTokenCookie::class,
        'auth:sanctum',
    ],
    'prefix' => 'v1',
]);

Route::prefix('v1')->group(function () {
    Route::get('health', [AuthController::class, 'health']);
    Route::get('onboarding-guide/video', [PlatformAiTrainingController::class, 'onboardingGuideVideo'])
        ->middleware('throttle:auth-org-preview');
    Route::get('landing-page/demo-video', [PlatformAiTrainingController::class, 'landingPageDemoVideo'])
        ->middleware('throttle:auth-org-preview');
    Route::get('marketing-portfolios/shared/{token}', [PlatformMarketingPortfolioController::class, 'shared'])
        ->where('token', '[A-Za-z0-9]{20,64}');
    Route::get('marketing-portfolios/shared/{token}/pdf', [PlatformMarketingPortfolioController::class, 'sharedPdf'])
        ->where('token', '[A-Za-z0-9]{20,64}');
    Route::get('auth/organization-preview', [AuthController::class, 'organizationPreview'])
        ->middleware('throttle:auth-org-preview');
    Route::prefix('company-mobile-attendance')->group(function () {
        Route::middleware('throttle:auth-org-preview')->group(function () {
            Route::get('device-status', [CompanyMobileAttendanceController::class, 'deviceStatus']);
            Route::get('branches', [CompanyMobileAttendanceController::class, 'branches']);
            Route::get('config', [CompanyMobileAttendanceController::class, 'config']);
            Route::post('claim', [CompanyMobileAttendanceController::class, 'claim']);
        });
        Route::middleware('throttle:company-mobile-attendance')->group(function () {
            Route::get('employees', [CompanyMobileAttendanceController::class, 'employees']);
            Route::get('employees/{employeeId}/session', [CompanyMobileAttendanceController::class, 'employeeSession']);
            Route::post('clock-in', [CompanyMobileAttendanceController::class, 'clockIn']);
            Route::post('clock-out', [CompanyMobileAttendanceController::class, 'clockOut']);
        });
    });
    Route::post('auth/login', [AuthController::class, 'login'])
        ->middleware('throttle.database:auth-login');
    Route::post('auth/pin-login', [AuthController::class, 'loginWithPin'])
        ->middleware('throttle.database:auth-login');
    Route::post('auth/pin-status', [AuthController::class, 'pinStatus'])
        ->middleware('throttle.database:auth-login');
    Route::post('auth/passkeys/login/options', [AuthController::class, 'passkeyLoginOptions'])
        ->middleware('throttle.database:auth-login');
    Route::post('auth/passkeys/login/availability', [AuthController::class, 'passkeyLoginAvailability'])
        ->middleware('throttle.database:auth-login');
    Route::post('auth/passkeys/login', [AuthController::class, 'passkeyLogin'])
        ->middleware('throttle.database:auth-login');
    Route::post('auth/2fa/verify', [AuthController::class, 'verifyTwoFactor'])
        ->middleware('throttle.database:auth-login');
    Route::post('auth/2fa/resend', [AuthController::class, 'resendTwoFactorEmail'])
        ->middleware('throttle.database:auth-login');
    Route::post('auth/2fa/passkey/options', [AuthController::class, 'passkeyTwoFactorOptions'])
        ->middleware('throttle.database:auth-login');
    Route::post('auth/2fa/passkey/verify', [AuthController::class, 'passkeyTwoFactorVerify'])
        ->middleware('throttle.database:auth-login');
    Route::post('auth/logout', [AuthController::class, 'logout'])
        ->middleware('throttle.database:auth-login');
    Route::post('auth/forgot-password', [AuthController::class, 'forgotPassword'])
        ->middleware('throttle:auth-password');
    Route::post('auth/reset-password', [AuthController::class, 'resetPassword'])
        ->middleware('throttle:auth-password');
    // Safaricom rejects callback URLs containing the word "mpesa" in the path.
    Route::middleware('erp.mpesa_callback_ip')->group(function () {
        Route::post('payments/stk/callback', [MpesaPaymentController::class, 'stkCallback']);
        Route::post('payments/c2b/validation', [MpesaPaymentController::class, 'validationRequest']);
        Route::post('payments/c2b/confirmation', [MpesaPaymentController::class, 'c2bConfirmation']);
    });
    Route::post('payments/equity/confirmation', [EquityPaymentController::class, 'confirmation'])
        ->middleware('throttle:api');
    Route::get('accounting/quickbooks/callback', [ExternalAccountingController::class, 'quickBooksCallback'])
        ->middleware('throttle:auth-org-preview');

    Route::prefix('webhooks')->middleware('throttle:api')->group(function () {
        Route::get('whatsapp', [WhatsAppWebhookController::class, 'verify']);
        Route::post('whatsapp', [WhatsAppWebhookController::class, 'handle']);
    });

    Route::prefix('public/marketing-blogs')->middleware('throttle:api')->group(function () {
        Route::get('/', [\App\Http\Controllers\Api\V1\PublicMarketingBlogController::class, 'index']);
        Route::post('{slug}/view', [\App\Http\Controllers\Api\V1\PublicMarketingBlogController::class, 'recordView'])
            ->where('slug', '[A-Za-z0-9\-]+');
        Route::get('{slug}', [\App\Http\Controllers\Api\V1\PublicMarketingBlogController::class, 'show'])
            ->where('slug', '[A-Za-z0-9\-]+');
    });
    Route::get('public/self-serve-plans', [\App\Http\Controllers\Api\V1\PublicSelfServePlansController::class, 'index'])
        ->middleware('throttle:api');
    Route::get('public/free-signup', [\App\Http\Controllers\Api\V1\PublicFreeSignupController::class, 'options'])
        ->middleware('throttle:api');
    Route::post('public/free-signup', [\App\Http\Controllers\Api\V1\PublicFreeSignupController::class, 'store'])
        ->middleware(['throttle:api', 'throttle:auth-login']);

    Route::middleware([
        'auth:sanctum',
        'erp.tenant',
        'erp.password_expiry',
        'throttle:api',
        EnforceMobileSalesWritePolicy::class,
    ])->group(function () {
        Route::get('auth/me', [AuthController::class, 'me']);
        Route::post('media/import-image', [RemoteImageController::class, 'import']);
        Route::patch('auth/me', [AuthController::class, 'updateMe']);
        Route::post('auth/email/verify/begin', [AuthController::class, 'beginEmailVerification']);
        Route::post('auth/email/verify/confirm', [AuthController::class, 'confirmEmailVerification']);
        Route::get('auth/2fa', [AuthController::class, 'twoFactorStatus']);
        Route::post('auth/2fa/email/begin', [AuthController::class, 'beginEmailTwoFactor']);
        Route::post('auth/2fa/email/confirm', [AuthController::class, 'confirmEmailTwoFactor']);
        Route::post('auth/2fa/totp/begin', [AuthController::class, 'beginTotpTwoFactor']);
        Route::post('auth/2fa/totp/confirm', [AuthController::class, 'confirmTotpTwoFactor']);
        Route::post('auth/2fa/disable', [AuthController::class, 'disableTwoFactor']);
        Route::get('auth/passkeys', [AuthController::class, 'listPasskeys']);
        Route::post('auth/passkeys/register/options', [AuthController::class, 'beginPasskeyRegistration']);
        Route::post('auth/passkeys/register', [AuthController::class, 'completePasskeyRegistration']);
        Route::patch('auth/passkeys/{id}', [AuthController::class, 'renamePasskey'])->whereNumber('id');
        Route::delete('auth/passkeys/{id}', [AuthController::class, 'deletePasskey'])->whereNumber('id');
        Route::post('auth/passkeys/unlock/options', [AuthController::class, 'passkeyUnlockOptions']);
        Route::post('auth/passkeys/unlock', [AuthController::class, 'passkeyUnlock']);
        Route::post('auth/change-password', [AuthController::class, 'changePassword']);
        Route::get('auth/platform-admin-current-password', [AuthController::class, 'platformAdminCurrentPassword']);
        Route::post('auth/skip-password-expiry', [AuthController::class, 'skipPasswordExpiry']);
        Route::post('auth/set-required-password', [AuthController::class, 'setRequiredPassword']);
        Route::post('auth/set-required-pin', [AuthController::class, 'setRequiredPin']);
        Route::post('auth/verify-password', [AuthController::class, 'verifyPassword']);
        Route::get('auth/pin-operators', [AuthController::class, 'pinOperators']);
        Route::post('auth/unlock-pin', [AuthController::class, 'unlockPin'])
            ->middleware('throttle.database:auth-login');
        Route::post('auth/switch-operator', [AuthController::class, 'switchOperator'])
            ->middleware('throttle.database:auth-login');
        Route::post('auth/me/pin', [AuthController::class, 'updateMyPin']);

        Route::prefix('driving-school')->middleware('erp.module:driving')->group(function () {
            Route::get('dashboard', [DrivingSchoolController::class, 'dashboard'])
                ->middleware('erp.permission:driving.dashboard.view');

            Route::get('branches', [DrivingSchoolController::class, 'branches'])
                ->middleware('erp.permission:driving.branches.view|driving.users.view');
            Route::get('branches/performance', [DrivingSchoolController::class, 'branchPerformance'])
                ->middleware('erp.permission:driving.branches.view');
            Route::post('branches', [DrivingBranchController::class, 'store'])
                ->middleware('erp.permission:driving.branches.create');
            Route::put('branches/{branch}', [DrivingBranchController::class, 'update'])
                ->whereNumber('branch')
                ->middleware('erp.permission:driving.branches.edit');
            Route::delete('branches/{branch}', [DrivingBranchController::class, 'destroy'])
                ->whereNumber('branch')
                ->middleware('erp.permission:driving.branches.delete');

            Route::get('students', [DrivingSchoolController::class, 'students'])
                ->middleware('erp.permission:driving.students.view');
            Route::get('students/reminders', [DrivingSchoolController::class, 'studentReminders'])
                ->middleware('erp.permission:driving.students.view');
            Route::post('students', [DrivingSchoolController::class, 'storeStudent'])
                ->middleware('erp.permission:driving.students.create');
            Route::get('students/{student}', [DrivingSchoolController::class, 'showStudent'])
                ->whereNumber('student')
                ->middleware('erp.permission:driving.students.view');
            Route::get('students/{student}/certificate', [DrivingSchoolController::class, 'certificate'])
                ->whereNumber('student')
                ->middleware('erp.permission:driving.students.view');
            Route::get('students/{student}/credits', [DrivingSchoolController::class, 'studentCredits'])
                ->whereNumber('student')
                ->middleware('erp.permission:driving.students.view');
            Route::post('students/{student}/credits', [DrivingSchoolController::class, 'sellCredits'])
                ->whereNumber('student')
                ->middleware('erp.permission:driving.fees.create');
            Route::get('students/{student}/documents', [DrivingSchoolController::class, 'studentDocuments'])
                ->whereNumber('student')
                ->middleware('erp.permission:driving.students.view');
            Route::post('students/{student}/documents', [DrivingSchoolController::class, 'storeStudentDocument'])
                ->whereNumber('student')
                ->middleware('erp.permission:driving.students.edit');
            Route::get('students/{student}/documents/{document}/file', [DrivingSchoolController::class, 'studentDocumentFile'])
                ->whereNumber('student')->whereNumber('document')
                ->middleware('erp.permission:driving.students.view');
            Route::delete('students/{student}/documents/{document}', [DrivingSchoolController::class, 'deleteStudentDocument'])
                ->whereNumber('student')->whereNumber('document')
                ->middleware('erp.permission:driving.students.edit');
            Route::put('students/{student}', [DrivingSchoolController::class, 'updateStudent'])
                ->whereNumber('student')
                ->middleware('erp.permission:driving.students.edit');
            Route::post('enrolments', [DrivingSchoolController::class, 'enrol'])
                ->middleware('erp.permission:driving.students.create');

            Route::get('courses', [DrivingSchoolController::class, 'courses'])
                ->middleware('erp.permission:driving.courses.view');
            Route::post('courses', [DrivingSchoolController::class, 'storeCourse'])
                ->middleware('erp.permission:driving.courses.create');
            Route::put('courses/{course}', [DrivingSchoolController::class, 'updateCourse'])
                ->whereNumber('course')
                ->middleware('erp.permission:driving.courses.edit');
            Route::post('courses/{course}/packages', [DrivingSchoolController::class, 'storePackage'])
                ->whereNumber('course')
                ->middleware('erp.permission:driving.courses.edit');
            Route::get('courses/{course}/resources', [DrivingSchoolController::class, 'courseResources'])
                ->whereNumber('course')
                ->middleware('erp.permission:driving.courses.view');
            Route::post('courses/{course}/resources', [DrivingSchoolController::class, 'storeCourseResource'])
                ->whereNumber('course')
                ->middleware('erp.permission:driving.courses.edit');
            Route::delete('course-resources/{resource}', [DrivingSchoolController::class, 'destroyCourseResource'])
                ->whereNumber('resource')
                ->middleware('erp.permission:driving.courses.edit');
            Route::post('courses/{course}/archive', [DrivingSchoolController::class, 'archiveCourse'])
                ->whereNumber('course')
                ->middleware('erp.permission:driving.courses.edit');

            Route::prefix('theory')->group(function () {
                Route::get('catalogue', [DrivingTheoryController::class, 'catalogue'])
                    ->middleware('erp.permission:driving.courses.view');
                Route::get('courses/{course}', [DrivingTheoryController::class, 'showCourse'])
                    ->whereNumber('course')
                    ->middleware('erp.permission:driving.courses.view');

                Route::get('courses/{course}/curriculum', [DrivingTheoryController::class, 'curriculum'])
                    ->whereNumber('course')
                    ->middleware('erp.permission:driving.courses.view');
                Route::post('courses/{course}/curriculum/modules', [DrivingTheoryController::class, 'storeModule'])
                    ->whereNumber('course')
                    ->middleware('erp.permission:driving.courses.edit');
                Route::post('courses/{course}/curriculum/reorder', [DrivingTheoryController::class, 'reorderCurriculum'])
                    ->whereNumber('course')
                    ->middleware('erp.permission:driving.courses.edit');
                Route::put('curriculum/modules/{module}', [DrivingTheoryController::class, 'updateModule'])
                    ->whereNumber('module')
                    ->middleware('erp.permission:driving.courses.edit');
                Route::delete('curriculum/modules/{module}', [DrivingTheoryController::class, 'destroyModule'])
                    ->whereNumber('module')
                    ->middleware('erp.permission:driving.courses.edit');
                Route::post('curriculum/modules/{module}/units', [DrivingTheoryController::class, 'storeUnit'])
                    ->whereNumber('module')
                    ->middleware('erp.permission:driving.courses.edit');
                Route::put('curriculum/units/{unit}', [DrivingTheoryController::class, 'updateUnit'])
                    ->whereNumber('unit')
                    ->middleware('erp.permission:driving.courses.edit');
                Route::delete('curriculum/units/{unit}', [DrivingTheoryController::class, 'destroyUnit'])
                    ->whereNumber('unit')
                    ->middleware('erp.permission:driving.courses.edit');
                Route::post('curriculum/units/{unit}/topics', [DrivingTheoryController::class, 'storeTopic'])
                    ->whereNumber('unit')
                    ->middleware('erp.permission:driving.courses.edit');
                Route::put('curriculum/topics/{topic}', [DrivingTheoryController::class, 'updateTopic'])
                    ->whereNumber('topic')
                    ->middleware('erp.permission:driving.courses.edit');
                Route::delete('curriculum/topics/{topic}', [DrivingTheoryController::class, 'destroyTopic'])
                    ->whereNumber('topic')
                    ->middleware('erp.permission:driving.courses.edit');

                Route::put('enrolments/{enrolment}/topics/{topic}', [DrivingTheoryController::class, 'updateTopicProgress'])
                    ->whereNumber('enrolment')->whereNumber('topic')
                    ->middleware('erp.permission:driving.students.edit');
                Route::get('students/{student}/progress', [DrivingTheoryController::class, 'studentProgress'])
                    ->whereNumber('student')
                    ->middleware('erp.permission:driving.students.view');
                Route::get('enrolments/{enrolment}/completion', [DrivingTheoryController::class, 'completion'])
                    ->whereNumber('enrolment')
                    ->middleware('erp.permission:driving.students.view');
                Route::post('enrolments/{enrolment}/completion', [DrivingTheoryController::class, 'storeCompletion'])
                    ->whereNumber('enrolment')
                    ->middleware('erp.permission:driving.students.edit');

                Route::get('sessions', [DrivingTheoryController::class, 'sessions'])
                    ->middleware('erp.permission:driving.schedule.view');
                Route::post('sessions', [DrivingTheoryController::class, 'storeSession'])
                    ->middleware('erp.permission:driving.schedule.create');
                Route::get('sessions/{session}', [DrivingTheoryController::class, 'showSession'])
                    ->whereNumber('session')
                    ->middleware('erp.permission:driving.schedule.view');
                Route::put('sessions/{session}', [DrivingTheoryController::class, 'updateSession'])
                    ->whereNumber('session')
                    ->middleware('erp.permission:driving.schedule.edit');
                Route::patch('sessions/{session}/status', [DrivingTheoryController::class, 'updateSessionStatus'])
                    ->whereNumber('session')
                    ->middleware('erp.permission:driving.schedule.edit');
                Route::delete('sessions/{session}', [DrivingTheoryController::class, 'destroySession'])
                    ->whereNumber('session')
                    ->middleware('erp.permission:driving.schedule.edit');
                Route::post('sessions/{session}/attendance', [DrivingTheoryController::class, 'saveAttendance'])
                    ->whereNumber('session')
                    ->middleware('erp.permission:driving.attendance.create');

                Route::get('questions', [DrivingTheoryController::class, 'questions'])
                    ->middleware('erp.permission:driving.exams.bank|driving.assessments.view');
                Route::post('questions', [DrivingTheoryController::class, 'storeQuestion'])
                    ->middleware('erp.permission:driving.exams.bank|driving.assessments.create');
                Route::put('questions/{question}', [DrivingTheoryController::class, 'updateQuestion'])
                    ->whereNumber('question')
                    ->middleware('erp.permission:driving.exams.bank|driving.assessments.create');
                Route::delete('questions/{question}', [DrivingTheoryController::class, 'destroyQuestion'])
                    ->whereNumber('question')
                    ->middleware('erp.permission:driving.exams.bank|driving.assessments.create');

                Route::get('assessments', [DrivingTheoryController::class, 'theoryAssessments'])
                    ->middleware('erp.permission:driving.assessments.view');
                Route::post('assessments', [DrivingTheoryController::class, 'storeTheoryAssessment'])
                    ->middleware('erp.permission:driving.assessments.create');
                Route::get('assessments/{assessment}', [DrivingTheoryController::class, 'showTheoryAssessment'])
                    ->whereNumber('assessment')
                    ->middleware('erp.permission:driving.assessments.view');
                Route::put('assessments/{assessment}', [DrivingTheoryController::class, 'updateTheoryAssessment'])
                    ->whereNumber('assessment')
                    ->middleware('erp.permission:driving.assessments.create');
                Route::delete('assessments/{assessment}', [DrivingTheoryController::class, 'destroyTheoryAssessment'])
                    ->whereNumber('assessment')
                    ->middleware('erp.permission:driving.assessments.create');
                Route::post('assessments/{assessment}/questions', [DrivingTheoryController::class, 'syncAssessmentQuestions'])
                    ->whereNumber('assessment')
                    ->middleware('erp.permission:driving.assessments.create');
                Route::get('assessments/{assessment}/results', [DrivingTheoryController::class, 'assessmentResults'])
                    ->whereNumber('assessment')
                    ->middleware('erp.permission:driving.assessments.view');
                Route::post('assessments/{assessment}/attempts', [DrivingTheoryController::class, 'storeAttempt'])
                    ->whereNumber('assessment')
                    ->middleware('erp.permission:driving.exams.start|driving.exams.results|driving.assessments.create');
                Route::get('attempts', [DrivingTheoryController::class, 'attempts'])
                    ->middleware('erp.permission:driving.exams.results|driving.assessments.view');
                Route::get('attempts/{attempt}', [DrivingTheoryController::class, 'showAttempt'])
                    ->whereNumber('attempt')
                    ->middleware('erp.permission:driving.assessments.view');

                Route::get('materials', [DrivingTheoryController::class, 'materials'])
                    ->middleware('erp.permission:driving.courses.view');
                Route::post('materials', [DrivingTheoryController::class, 'storeMaterial'])
                    ->middleware('erp.permission:driving.courses.edit');
                Route::put('materials/{resource}', [DrivingTheoryController::class, 'updateMaterial'])
                    ->whereNumber('resource')
                    ->middleware('erp.permission:driving.courses.edit');
                Route::patch('materials/{resource}/archive', [DrivingTheoryController::class, 'archiveMaterial'])
                    ->whereNumber('resource')
                    ->middleware('erp.permission:driving.courses.edit');

                Route::get('reports', [DrivingTheoryController::class, 'reports'])
                    ->middleware('erp.permission:driving.reports.view');
            });

            Route::get('attendance', [DrivingSchoolController::class, 'attendance'])
                ->middleware('erp.permission:driving.attendance.view');
            Route::post('attendance', [DrivingSchoolController::class, 'storeAttendance'])
                ->middleware('erp.permission:driving.attendance.create');
            Route::post('attendance/day', [DrivingSchoolController::class, 'storeAttendanceDay'])
                ->middleware('erp.permission:driving.attendance.create');

            Route::get('instructors', [DrivingSchoolController::class, 'instructors'])
                ->middleware('erp.permission:driving.instructors.view');
            Route::get('instructors/{instructor}', [DrivingSchoolController::class, 'showInstructor'])
                ->whereNumber('instructor')
                ->middleware('erp.permission:driving.instructors.view');
            Route::post('instructors', [DrivingSchoolController::class, 'storeInstructor'])
                ->middleware('erp.permission:driving.instructors.create');
            Route::put('instructors/{instructor}', [DrivingSchoolController::class, 'updateInstructor'])
                ->whereNumber('instructor')
                ->middleware('erp.permission:driving.instructors.edit');

            Route::get('vehicles', [DrivingSchoolController::class, 'vehicles'])
                ->middleware('erp.permission:driving.vehicles.view');
            Route::get('vehicles/{vehicle}', [DrivingSchoolController::class, 'showVehicle'])
                ->whereNumber('vehicle')
                ->middleware('erp.permission:driving.vehicles.view');
            Route::post('vehicles', [DrivingSchoolController::class, 'storeVehicle'])
                ->middleware('erp.permission:driving.vehicles.create');
            Route::put('vehicles/{vehicle}', [DrivingSchoolController::class, 'updateVehicle'])
                ->whereNumber('vehicle')
                ->middleware('erp.permission:driving.vehicles.edit');
            Route::get('vehicles/{vehicle}/services', [DrivingSchoolController::class, 'vehicleServices'])
                ->whereNumber('vehicle')
                ->middleware('erp.permission:driving.vehicles.view');
            Route::post('vehicles/{vehicle}/services', [DrivingSchoolController::class, 'storeService'])
                ->whereNumber('vehicle')
                ->middleware('erp.permission:driving.vehicles.edit');
            Route::post('vehicles/{vehicle}/fuel-logs', [DrivingSchoolController::class, 'storeFuelLog'])
                ->whereNumber('vehicle')
                ->middleware('erp.permission:driving.vehicles.edit');
            Route::delete('fuel-logs/{fuelLog}', [DrivingSchoolController::class, 'destroyFuelLog'])
                ->whereNumber('fuelLog')
                ->middleware('erp.permission:driving.vehicles.edit');

            Route::get('lessons', [DrivingSchoolController::class, 'lessons'])
                ->middleware('erp.permission:driving.schedule.view');
            Route::post('lessons', [DrivingSchoolController::class, 'storeLesson'])
                ->middleware('erp.permission:driving.schedule.create');
            Route::put('lessons/{lesson}', [DrivingSchoolController::class, 'updateLesson'])
                ->whereNumber('lesson')
                ->middleware('erp.permission:driving.schedule.edit');

            Route::get('assessments', [DrivingSchoolController::class, 'assessments'])
                ->middleware('erp.permission:driving.assessments.view');
            Route::post('assessments', [DrivingSchoolController::class, 'storeAssessment'])
                ->middleware('erp.permission:driving.assessments.create');

            Route::get('exams', [DrivingSchoolController::class, 'exams'])
                ->middleware('erp.permission:driving.exams.view|driving.assessments.view');
            Route::post('exams', [DrivingSchoolController::class, 'storeExamBooking'])
                ->middleware('erp.permission:driving.exams.schedule|driving.assessments.create');
            Route::patch('exams/{examBooking}', [DrivingSchoolController::class, 'updateExamBooking'])
                ->whereNumber('examBooking')
                ->middleware('erp.permission:driving.exams.schedule|driving.exams.results|driving.assessments.create');
            Route::post('exams/{examBooking}/retake-fee', [DrivingSchoolController::class, 'raiseExamRetakeFee'])
                ->whereNumber('examBooking')
                ->middleware('erp.permission:driving.exams.retakes|driving.assessments.create');
            Route::get('exam-settings', [DrivingSchoolController::class, 'examSettings'])
                ->middleware('erp.permission:driving.exams.settings|driving.assessments.view');
            Route::put('exam-settings', [DrivingSchoolController::class, 'updateExamSettings'])
                ->middleware('erp.permission:driving.exams.settings|driving.assessments.create');

            Route::get('invoices', [DrivingSchoolController::class, 'invoices'])
                ->middleware('erp.permission:driving.fees.view');
            Route::get('fees/overview', [DrivingSchoolController::class, 'feesOverview'])
                ->middleware('erp.permission:driving.fees.view');
            Route::post('invoices', [DrivingSchoolController::class, 'storeInvoice'])
                ->middleware('erp.permission:driving.fees.create');
            Route::post('payments', [DrivingSchoolController::class, 'storePayment'])
                ->middleware('erp.permission:driving.fees.create');
            Route::post('payments/{payment}/refunds', [DrivingSchoolController::class, 'storeRefund'])
                ->whereNumber('payment')
                ->middleware('erp.permission:driving.fees.create');

            Route::get('expenses', [DrivingSchoolController::class, 'expenses'])
                ->middleware('erp.permission:driving.expenses.view');
            Route::post('expenses', [DrivingSchoolController::class, 'storeExpense'])
                ->middleware('erp.permission:driving.expenses.create');

            Route::get('reports', [DrivingSchoolController::class, 'reports'])
                ->middleware('erp.permission:driving.reports.view');

            Route::get('notifications', [DrivingSchoolController::class, 'notifications'])
                ->middleware('erp.permission:driving.outreach.view');
            Route::post('notifications', [DrivingSchoolController::class, 'queueNotification'])
                ->middleware('erp.permission:driving.outreach.create');
            Route::post('notifications/send-queued', [DrivingSchoolController::class, 'sendQueuedNotifications'])
                ->middleware('erp.permission:driving.outreach.create|driving.settings.edit');
            Route::post('notifications/bulk-send', [DrivingSchoolController::class, 'sendBulkNotifications'])
                ->middleware('erp.permission:driving.outreach.create');
            Route::post('notifications/{notification}/send', [DrivingSchoolController::class, 'sendNotification'])
                ->whereNumber('notification')
                ->middleware('erp.permission:driving.outreach.create');
            Route::get('messaging', [DrivingSchoolController::class, 'messagingSettings'])
                ->middleware('erp.permission:driving.settings.view|driving.outreach.view');
            Route::patch('messaging', [DrivingSchoolController::class, 'updateMessagingSettings'])
                ->middleware('erp.permission:driving.settings.edit');
            Route::post('messaging/test-sms', [DrivingSchoolController::class, 'testMessagingSms'])
                ->middleware('erp.permission:driving.settings.edit');
            Route::post('messaging/test-email', [DrivingSchoolController::class, 'testMessagingEmail'])
                ->middleware('erp.permission:driving.settings.edit');

            // Staff records and the salary ledger are native driving-school tools.
            Route::get('staff', [DrivingStaffController::class, 'index'])
                ->middleware('erp.permission:driving.staff.view');
            Route::post('staff', [DrivingStaffController::class, 'store'])
                ->middleware('erp.permission:driving.staff.create');
            Route::put('staff/{employee}', [DrivingStaffController::class, 'update'])
                ->whereNumber('employee')
                ->middleware('erp.permission:driving.staff.edit');
            Route::delete('staff/{employee}', [DrivingStaffController::class, 'destroy'])
                ->whereNumber('employee')
                ->middleware('erp.permission:driving.staff.delete');
            Route::get('staff/attendance', [DrivingStaffController::class, 'attendance'])
                ->middleware('erp.permission:driving.staff.view');
            Route::post('staff/attendance', [DrivingStaffController::class, 'storeAttendance'])
                ->middleware('erp.permission:driving.staff.create|driving.staff.edit');
            Route::post('staff/attendance/day', [DrivingStaffController::class, 'storeAttendanceDay'])
                ->middleware('erp.permission:driving.staff.create|driving.staff.edit');
            Route::post('staff/attendance/sync-devices', [DrivingStaffController::class, 'syncAttendanceDevices'])
                ->middleware('erp.permission:driving.staff.create|driving.staff.edit');
            Route::get('staff/{employee}/pay-items', [DrivingStaffController::class, 'payItems'])
                ->whereNumber('employee')
                ->middleware('erp.permission:driving.payroll.view');
            Route::post('staff/{employee}/pay-items', [DrivingStaffController::class, 'storePayItem'])
                ->whereNumber('employee')
                ->middleware('erp.permission:driving.payroll.create');
            Route::delete('pay-items/{item}', [DrivingStaffController::class, 'destroyPayItem'])
                ->whereNumber('item')
                ->middleware('erp.permission:driving.payroll.create|driving.payroll.delete');
            Route::get('staff/{employee}/salary-payments', [DrivingStaffController::class, 'payments'])
                ->whereNumber('employee')
                ->middleware('erp.permission:driving.payroll.view');
            Route::post('staff/{employee}/salary-payments', [DrivingStaffController::class, 'storePayment'])
                ->whereNumber('employee')
                ->middleware('erp.permission:driving.payroll.create');
            Route::delete('salary-payments/{payment}', [DrivingStaffController::class, 'destroyPayment'])
                ->whereNumber('payment')
                ->middleware('erp.permission:driving.payroll.delete');
            Route::get('payroll/runs', [DrivingStaffController::class, 'runs'])
                ->middleware('erp.permission:driving.payroll.view');
            Route::post('payroll/generate', [DrivingStaffController::class, 'generatePayroll'])
                ->middleware('erp.permission:driving.payroll.create');
            Route::get('payroll/runs/{run}', [DrivingStaffController::class, 'run'])
                ->whereNumber('run')
                ->middleware('erp.permission:driving.payroll.view');
            Route::post('payroll/runs/{run}/approve', [DrivingStaffController::class, 'approvePayroll'])
                ->whereNumber('run')
                ->middleware('erp.permission:driving.payroll.approve');
            Route::get('payroll/summary', [DrivingStaffController::class, 'summary'])
                ->middleware('erp.permission:driving.payroll.view');

            // Access management lives inside the module: users, roles, branches.
            Route::get('users', [UserController::class, 'index'])
                ->middleware(['erp.mobile_admin', 'erp.permission:driving.users.view']);
            Route::post('users', [UserController::class, 'store'])
                ->middleware(['erp.mobile_admin', 'erp.permission:driving.users.create']);
            Route::put('users/{user}', [UserController::class, 'update'])
                ->whereNumber('user')
                ->middleware(['erp.mobile_admin', 'erp.permission:driving.users.edit']);
            Route::delete('users/{user}', [UserController::class, 'destroy'])
                ->whereNumber('user')
                ->middleware(['erp.mobile_admin', 'erp.permission:driving.users.delete']);
            Route::post('users/{user}/clear-password-lock', [UserController::class, 'clearPasswordLock'])
                ->whereNumber('user')
                ->middleware(['erp.mobile_admin', 'erp.permission:driving.users.edit']);
            Route::post('users/{user}/clear-two-factor', [UserController::class, 'clearTwoFactor'])
                ->whereNumber('user')
                ->middleware(['erp.mobile_admin', 'erp.permission:driving.users.edit']);
            Route::get('users/{user}/permissions', [UserController::class, 'permissions'])
                ->whereNumber('user')
                ->middleware(['erp.mobile_admin', 'erp.permission:driving.users.view']);
            Route::put('users/{user}/permissions', [UserController::class, 'syncPermissions'])
                ->whereNumber('user')
                ->middleware(['erp.mobile_admin', 'erp.permission:driving.users.edit']);
            Route::get('employees', [EmployeeController::class, 'index'])
                ->middleware('erp.permission:driving.staff.view');

            Route::get('roles/permissions/matrix', [RoleController::class, 'permissionMatrix'])
                ->middleware(['erp.mobile_admin', 'erp.permission:driving.roles.view|driving.users.view']);
            Route::get('roles/{role}/permissions', [RoleController::class, 'permissions'])
                ->whereNumber('role')
                ->middleware(['erp.mobile_admin', 'erp.permission:driving.roles.view|driving.users.view']);
            Route::put('roles/{role}/permissions', [RoleController::class, 'syncPermissions'])
                ->whereNumber('role')
                ->middleware(['erp.mobile_admin', 'erp.permission:driving.roles.edit']);
            Route::get('roles', [RoleController::class, 'index'])
                ->middleware(['erp.mobile_admin', 'erp.permission:driving.roles.view|driving.users.view']);
            Route::post('roles', [RoleController::class, 'store'])
                ->middleware(['erp.mobile_admin', 'erp.permission:driving.roles.create']);
            Route::put('roles/{role}', [RoleController::class, 'update'])
                ->whereNumber('role')
                ->middleware(['erp.mobile_admin', 'erp.permission:driving.roles.edit']);
            Route::delete('roles/{role}', [RoleController::class, 'destroy'])
                ->whereNumber('role')
                ->middleware(['erp.mobile_admin', 'erp.permission:driving.roles.delete']);

            Route::get('settings', [DrivingSchoolController::class, 'settings'])
                ->middleware('erp.permission:driving.settings.view');
            Route::put('settings', [DrivingSchoolController::class, 'updateSettings'])
                ->middleware('erp.permission:driving.settings.edit');

            Route::get('audit-logs', [AuditLogController::class, 'index'])
                ->middleware('erp.permission:driving.settings.view');
            Route::get('audit-logs/{id}', [AuditLogController::class, 'show'])
                ->whereNumber('id')
                ->middleware('erp.permission:driving.settings.view');
        });

        Route::delete('auth/me/pin', [AuthController::class, 'clearMyPin']);
        Route::get('auth/memberships', [AuthController::class, 'memberships']);
        Route::post('auth/switch-organization', [AuthController::class, 'switchOrganization']);
        Route::post('auth/switch-workspace', [AuthController::class, 'switchWorkspace']);

        Route::prefix('spa')->middleware('erp.module:spa')->group(function () {
            Route::get('profile', [SpaController::class, 'profile'])
                ->middleware('erp.permission:spa.services.view|spa.appointments.view|spa.queue.view');
            Route::put('profile', [SpaController::class, 'profileUpdate'])
                ->middleware('erp.permission:spa.services.edit');

            Route::get('services', [SpaController::class, 'serviceList'])
                ->middleware('erp.permission:spa.services.view|spa.appointments.view|spa.queue.view');
            Route::post('services', [SpaController::class, 'serviceStore'])
                ->middleware('erp.permission:spa.services.create');
            Route::patch('services/{service}', [SpaController::class, 'serviceUpdate'])
                ->whereNumber('service')
                ->middleware('erp.permission:spa.services.edit');

            Route::get('resources', [SpaController::class, 'resourceList'])
                ->middleware('erp.permission:spa.resources.view|spa.appointments.view|spa.queue.view');
            Route::post('resources', [SpaController::class, 'resourceStore'])
                ->middleware('erp.permission:spa.resources.create');
            Route::patch('resources/{resource}', [SpaController::class, 'resourceUpdate'])
                ->whereNumber('resource')
                ->middleware('erp.permission:spa.resources.edit');
            Route::delete('resources/{resource}', [SpaController::class, 'resourceDeactivate'])
                ->whereNumber('resource')
                ->middleware('erp.permission:spa.resources.edit');

            Route::get('appointments', [SpaController::class, 'appointmentList'])
                ->middleware('erp.permission:spa.appointments.view');
            Route::get('payroll', [SpaPayrollController::class, 'show'])
                ->middleware('erp.permission:spa.staff.view|spa.appointments.view|spa.queue.view');
            Route::get('payroll-sheet', [SpaPayrollController::class, 'sheet'])
                ->middleware('erp.permission:spa.staff.view|hr.view');
            Route::get('payroll/history', [SpaPayrollController::class, 'history'])
                ->middleware('erp.permission:spa.staff.view|hr.view');
            Route::get('payroll/history/{run}', [SpaPayrollController::class, 'historyDetail'])
                ->whereNumber('run')
                ->middleware('erp.permission:spa.staff.view|hr.view');
            Route::post('payroll/deductions', [SpaPayrollController::class, 'storeDeduction'])
                ->middleware('erp.permission:spa.staff.edit|hr.manage');
            Route::post('payroll/cash-advances', [SpaPayrollController::class, 'storeAdvance'])
                ->middleware('erp.permission:spa.staff.edit|hr.manage');
            Route::post('payroll/process', [SpaPayrollController::class, 'process'])
                ->middleware('erp.permission:spa.staff.edit|hr.payroll.run|hr.manage');
            Route::post('payroll/payouts', [SpaPayrollController::class, 'pay'])
                ->middleware('erp.permission:spa.staff.edit');
            Route::get('end-of-day', [\App\Http\Controllers\Api\V1\Operations\ReportController::class, 'eodReport'])
                ->middleware('erp.permission:spa.staff.view|spa.appointments.view|spa.queue.view|centrix_as_mobile.end_of_day_card.view');
            Route::get('clients', [SpaCommerceController::class, 'clients'])
                ->middleware('erp.permission:spa.appointments.view|spa.queue.view|spa.services.view');
            Route::post('clients', [SpaCommerceController::class, 'storeClient'])
                ->middleware('erp.permission:spa.appointments.create|spa.queue.create|spa.services.edit');
            Route::put('clients/{customerNum}/care', [SpaCommerceController::class, 'saveCare'])
                ->whereNumber('customerNum')
                ->middleware('erp.permission:spa.client_care.edit');
            Route::get('clients/{customerNum}/care', [SpaCommerceController::class, 'care'])
                ->whereNumber('customerNum')
                ->middleware('erp.permission:spa.client_care.view');
            Route::get('clients/{customerNum}/consents', [SpaCommerceController::class, 'consents'])
                ->whereNumber('customerNum')
                ->middleware('erp.permission:spa.client_consents.view');
            Route::post('clients/{customerNum}/consents', [SpaCommerceController::class, 'storeConsent'])
                ->whereNumber('customerNum')
                ->middleware('erp.permission:spa.client_consents.create');
            Route::get('packages', [SpaCommerceController::class, 'packages'])
                ->middleware('erp.permission:spa.services.view|spa.appointments.view');
            Route::post('packages', [SpaCommerceController::class, 'storePackage'])
                ->middleware('erp.permission:spa.services.edit|spa.appointments.edit');
            Route::get('service-report', [SpaCommerceController::class, 'serviceReport'])
                ->middleware('erp.permission:spa.appointments.view|spa.queue.view|spa.services.view|spa.staff.view|centrix_as_mobile.end_of_day_card.view|centrix_as_mobile.reports_card.view');
            Route::get('sales', [SpaCommerceController::class, 'sales'])
                ->middleware('erp.permission:spa.appointments.view|spa.queue.view|spa.services.view');
            Route::post('checkout', [SpaCommerceController::class, 'checkout'])
                ->middleware('erp.permission:spa.queue.edit|spa.appointments.edit|pos.checkout.create|centrix_as_mobile.app.access');

            Route::get('staff', [SpaController::class, 'staffList'])
                ->middleware('erp.permission:spa.staff.view|spa.appointments.view|spa.queue.view');
            Route::get('staff/{staff}/schedule', [SpaController::class, 'staffSchedule'])
                ->whereNumber('staff')
                ->middleware('erp.permission:spa.staff.view|spa.appointments.view');
            Route::put('staff/{staff}/schedule', [SpaController::class, 'staffScheduleUpdate'])
                ->whereNumber('staff')
                ->middleware('erp.permission:spa.staff.edit');
            Route::post('appointments', [SpaController::class, 'appointmentStore'])
                ->middleware('erp.permission:spa.appointments.create');
            Route::patch('appointments/{appointment}', [SpaController::class, 'appointmentUpdate'])
                ->whereNumber('appointment')
                ->middleware('erp.permission:spa.appointments.edit');
            Route::patch('appointments/{appointment}/status', [SpaController::class, 'appointmentStatus'])
                ->whereNumber('appointment')
                ->middleware('erp.permission:spa.appointments.edit');
            Route::get('appointments/{appointment}/deposits', [SpaDepositController::class, 'show'])
                ->whereNumber('appointment')
                ->middleware('erp.permission:spa.deposits.view|spa.appointments.view');
            Route::post('appointments/{appointment}/deposits', [SpaDepositController::class, 'receive'])
                ->whereNumber('appointment')
                ->middleware('erp.permission:spa.deposits.create|spa.appointments.edit');
            Route::post('appointments/{appointment}/deposits/disposition', [SpaDepositController::class, 'dispose'])
                ->whereNumber('appointment')
                ->middleware('erp.permission:spa.deposits.approve');

            Route::get('queue', [SpaController::class, 'queueList'])
                ->middleware('erp.permission:spa.queue.view');
            Route::post('queue', [SpaController::class, 'queueStore'])
                ->middleware('erp.permission:spa.queue.create');
            Route::post('queue/reorder', [SpaController::class, 'queueReorder'])
                ->middleware('erp.permission:spa.queue.edit');
            Route::patch('queue/{entry}', [SpaController::class, 'queueUpdate'])
                ->whereNumber('entry')
                ->middleware('erp.permission:spa.queue.edit');
            Route::patch('queue/{entry}/status', [SpaController::class, 'queueStatus'])
                ->whereNumber('entry')
                ->middleware('erp.permission:spa.queue.edit');
        });

        Route::get('notifications/unread-count', [InAppNotificationController::class, 'unreadCount']);
        Route::get('notifications/all', [InAppNotificationController::class, 'all']);
        Route::get('notifications', [InAppNotificationController::class, 'index']);
        Route::post('notifications/read-all', [InAppNotificationController::class, 'markAllRead']);
        Route::post('notifications/clear-all', [InAppNotificationController::class, 'clearAll']);
        Route::post('notifications/{id}/read', [InAppNotificationController::class, 'markRead']);
        Route::post('notifications/{id}/dismiss', [InAppNotificationController::class, 'dismiss']);
        Route::get('action-requests/my-discount-approvals', [InAppNotificationController::class, 'myDiscountApprovals']);
        Route::post('action-requests/{id}/approve', [InAppNotificationController::class, 'approveActionRequest']);
        Route::post('action-requests/{id}/reject', [InAppNotificationController::class, 'rejectActionRequest']);
        Route::post('action-requests/{id}/remind', [InAppNotificationController::class, 'remindActionRequest']);

        Route::get('whats-new/pending', [WhatsNewController::class, 'pending']);
        Route::post('whats-new/{id}/dismiss', [WhatsNewController::class, 'dismiss']);

        Route::get('catalog/pricing-revision', PosCatalogPricingController::class)
            ->middleware('erp.permission:sales.orders.create|pos.checkout.create|pos.terminal.view|mobile_sales.orders.create');

        Route::get('erp/capabilities', [ErpCapabilitiesController::class, 'show']);
        Route::get('erp/capabilities/version', [ErpCapabilitiesController::class, 'version']);
        Route::get('erp/organization/profile', [OrganizationController::class, 'currentProfile'])
            ->middleware(['erp.mobile_admin', 'erp.module:admin', 'erp.permission:admin.company.view|admin.view']);
        Route::patch('erp/organization/profile', [OrganizationController::class, 'updateCurrentProfile'])
            ->middleware(['erp.mobile_admin', 'erp.module:admin', 'erp.permission:admin.company.edit|admin.manage']);
        Route::post('erp/organization/logo', [OrganizationController::class, 'uploadCurrentLogo'])
            ->middleware(['erp.mobile_admin', 'erp.module:admin', 'erp.permission:admin.company.edit|admin.manage']);
        Route::get('erp/organization/logo/file', [OrganizationController::class, 'currentLogoFile'])
            ->middleware(['erp.module:admin', 'erp.permission:admin.company.view|admin.view']);
        Route::delete('erp/organization/logo', [OrganizationController::class, 'deleteCurrentLogo'])
            ->middleware(['erp.mobile_admin', 'erp.module:admin', 'erp.permission:admin.company.edit|admin.manage']);
        Route::get('erp/profiles', [ErpCapabilitiesController::class, 'profiles'])
            ->middleware(['erp.mobile_admin', 'erp.module:admin', 'erp.permission:admin.manage']);
        // Sales settings include Centrix ERP Themes (sidebar + primary buttons). Hotel orgs
        // store the same classic_pos_theme_* fields without enabling retail `sales`.
        Route::get('erp/settings/sales', [ErpSettingsController::class, 'sales'])
            ->middleware(['erp.module:sales,hospitality,hospitality.backend', 'erp.permission:admin.manage|admin.settings.view|admin.settings.edit']);
        Route::patch('erp/settings/sales', [ErpSettingsController::class, 'updateSales'])
            ->middleware(['erp.module:sales,hospitality,hospitality.backend', 'erp.permission:admin.manage|admin.settings.edit']);
        Route::post('erp/settings/sales/pricing-formula-preview', [ErpSettingsController::class, 'previewPricingFormula'])
            ->middleware(['erp.module:sales', 'erp.permission:admin.manage']);
        // Distribution module OR sales.mobile — loading-sheet print flags are needed for
        // backoffice/mobile picking & loading lists when Distribution ops are off.
        Route::get('erp/settings/distribution', [ErpSettingsController::class, 'distribution'])
            ->middleware(['erp.module:distribution,sales.mobile', 'erp.permission:admin.manage']);
        Route::patch('erp/settings/distribution', [ErpSettingsController::class, 'updateDistribution'])
            ->middleware(['erp.module:distribution,sales.mobile', 'erp.permission:admin.manage']);
        Route::get('erp/settings/inventory', [ErpSettingsController::class, 'inventory'])
            ->middleware(['erp.module:inventory', 'erp.permission:admin.manage']);
        Route::patch('erp/settings/inventory', [ErpSettingsController::class, 'updateInventory'])
            ->middleware(['erp.module:inventory', 'erp.permission:admin.manage']);
        Route::get('erp/settings/finance', [ErpSettingsController::class, 'finance'])
            ->middleware(['erp.module_any:accounting,payments', 'erp.permission:admin.manage']);
        Route::patch('erp/settings/finance', [ErpSettingsController::class, 'updateFinance'])
            ->middleware(['erp.module_any:accounting,payments', 'erp.permission:admin.manage']);
        Route::get('mpesa-paybill-accounts', [MpesaPaybillAccountController::class, 'index'])
            ->middleware(['erp.module_any:admin,accounting,payments,sales', 'erp.permission:admin.manage|payments.manage|accounting.view']);
        Route::post('mpesa-paybill-accounts/register-default-c2b-urls', [MpesaPaybillAccountController::class, 'registerDefaultC2bUrls'])
            ->middleware(['erp.module_any:admin,accounting,payments', 'erp.permission:admin.manage']);
        Route::post('mpesa-paybill-accounts', [MpesaPaybillAccountController::class, 'store'])
            ->middleware(['erp.module_any:admin,accounting,payments', 'erp.permission:admin.manage']);
        Route::post('mpesa-paybill-accounts/{id}/register-c2b-urls', [MpesaPaybillAccountController::class, 'registerAccountC2bUrls'])
            ->middleware(['erp.module_any:admin,accounting,payments', 'erp.permission:admin.manage'])
            ->whereNumber('id');
        Route::patch('mpesa-paybill-accounts/{id}', [MpesaPaybillAccountController::class, 'update'])
            ->middleware(['erp.module_any:admin,accounting,payments', 'erp.permission:admin.manage'])
            ->whereNumber('id');
        Route::delete('mpesa-paybill-accounts/{id}', [MpesaPaybillAccountController::class, 'destroy'])
            ->middleware(['erp.module_any:admin,accounting,payments', 'erp.permission:admin.manage'])
            ->whereNumber('id');
        Route::get('equity-bank-accounts', [EquityBankAccountController::class, 'index'])
            ->middleware(['erp.module_any:admin,accounting,payments,sales', 'erp.permission:admin.manage|payments.manage|accounting.view']);
        Route::post('equity-bank-accounts', [EquityBankAccountController::class, 'store'])
            ->middleware(['erp.module_any:admin,accounting,payments', 'erp.permission:admin.manage']);
        Route::patch('equity-bank-accounts/{id}', [EquityBankAccountController::class, 'update'])
            ->middleware(['erp.module_any:admin,accounting,payments', 'erp.permission:admin.manage'])
            ->whereNumber('id');
        Route::delete('equity-bank-accounts/{id}', [EquityBankAccountController::class, 'destroy'])
            ->middleware(['erp.module_any:admin,accounting,payments', 'erp.permission:admin.manage'])
            ->whereNumber('id');
        Route::get('erp/settings/ai', [AiSettingsController::class, 'show'])
            ->middleware(['erp.permission:admin.manage']);
        Route::patch('erp/settings/ai', [AiSettingsController::class, 'update'])
            ->middleware(['erp.permission:admin.manage']);
        Route::post('erp/settings/ai/test-credentials', [AiSettingsController::class, 'testCredentials'])
            ->middleware(['erp.permission:admin.manage']);
        Route::get('erp/settings/whatsapp', [WhatsAppSettingsController::class, 'show'])
            ->middleware(['erp.permission:admin.manage']);
        Route::patch('erp/settings/whatsapp', [WhatsAppSettingsController::class, 'update'])
            ->middleware(['erp.permission:admin.manage']);
        Route::get('erp/whatsapp/conversations', [WhatsappAdminController::class, 'conversations'])
            ->middleware(['erp.permission:sales.orders.view']);
        Route::get('erp/whatsapp/conversations/{conversation}', [WhatsappAdminController::class, 'showConversation'])
            ->middleware(['erp.permission:sales.orders.view'])
            ->whereNumber('conversation');
        Route::get('erp/whatsapp/handoffs', [WhatsappAdminController::class, 'handoffs'])
            ->middleware(['erp.permission:sales.orders.view']);
        Route::post('erp/whatsapp/handoffs/{handoff}/resolve', [WhatsappAdminController::class, 'resolveHandoff'])
            ->middleware(['erp.permission:sales.orders.view'])
            ->whereNumber('handoff');
        Route::get('erp/whatsapp/failures', [WhatsappAdminController::class, 'failures'])
            ->middleware(['erp.permission:sales.orders.view']);
        Route::get('erp/settings/general', [ErpSettingsController::class, 'general'])
            ->middleware(['erp.permission:admin.manage']);
        Route::patch('erp/settings/general', [ErpSettingsController::class, 'updateGeneral'])
            ->middleware(['erp.permission:admin.manage']);
        Route::get('erp/settings/notifications', [ErpSettingsController::class, 'notifications'])
            ->middleware(['erp.permission:admin.manage']);
        Route::patch('erp/settings/notifications', [ErpSettingsController::class, 'updateNotifications'])
            ->middleware(['erp.permission:admin.manage']);
        Route::get('erp/settings/procurement', [ErpSettingsController::class, 'procurement'])
            ->middleware(['erp.module:customers_suppliers', 'erp.permission:admin.manage']);
        Route::patch('erp/settings/procurement', [ErpSettingsController::class, 'updateProcurement'])
            ->middleware(['erp.module:customers_suppliers', 'erp.permission:admin.manage']);
        Route::get('erp/settings/hospitality', [ErpSettingsController::class, 'hospitality'])
            ->middleware(['erp.module:hospitality', 'erp.permission:admin.manage|hospitality.settings.view']);
        Route::patch('erp/settings/hospitality', [ErpSettingsController::class, 'updateHospitality'])
            ->middleware(['erp.module:hospitality', 'erp.permission:admin.manage|hospitality.settings.edit']);
        Route::get('erp/settings/security', [ErpSettingsController::class, 'security'])
            ->middleware(['erp.permission:admin.manage']);
        Route::patch('erp/settings/security', [ErpSettingsController::class, 'updateSecurity'])
            ->middleware(['erp.permission:admin.manage']);
        Route::get('erp/settings/local-printing', [ErpSettingsController::class, 'localPrinting'])
            ->middleware(['erp.permission:admin.till_printing.view|admin.manage']);
        Route::patch('erp/settings/local-printing', [ErpSettingsController::class, 'updateLocalPrinting'])
            ->middleware(['erp.permission:admin.till_printing.edit|admin.manage']);
        Route::get('erp/settings/hr', [ErpSettingsController::class, 'hr'])
            ->middleware(['erp.module:hr_payroll', 'erp.permission:admin.manage']);
        Route::patch('erp/settings/hr', [ErpSettingsController::class, 'updateHr'])
            ->middleware(['erp.module:hr_payroll', 'erp.permission:admin.manage']);

        Route::get('admin/platform-admins/permission-catalog', [PlatformAdminUserController::class, 'catalog'])
            ->middleware(['erp.super_admin:admins']);
        Route::get('admin/platform-admins', [PlatformAdminUserController::class, 'index'])
            ->middleware(['erp.super_admin:admins']);
        Route::post('admin/platform-admins', [PlatformAdminUserController::class, 'store'])
            ->middleware(['erp.super_admin:admins']);
        Route::get('admin/platform-admins/{id}', [PlatformAdminUserController::class, 'show'])
            ->middleware(['erp.super_admin:admins'])
            ->whereNumber('id');
        Route::patch('admin/platform-admins/{id}', [PlatformAdminUserController::class, 'update'])
            ->middleware(['erp.super_admin:admins'])
            ->whereNumber('id');
        Route::delete('admin/platform-admins/{id}', [PlatformAdminUserController::class, 'destroy'])
            ->middleware(['erp.super_admin:admins'])
            ->whereNumber('id');

        Route::get('admin/organizations/provision-options', [OrganizationProvisionController::class, 'options'])
            ->middleware(['erp.super_admin']);
        Route::post('admin/organizations/provision-preview', [OrganizationProvisionController::class, 'preview'])
            ->middleware(['erp.super_admin']);
        Route::get('admin/organizations/provisioning-templates', [OrganizationProvisionController::class, 'listTemplates'])
            ->middleware(['erp.super_admin']);
        Route::post('admin/organizations/provisioning-templates', [OrganizationProvisionController::class, 'storeTemplate'])
            ->middleware(['erp.super_admin']);
        Route::delete('admin/organizations/provisioning-templates/{template}', [OrganizationProvisionController::class, 'destroyTemplate'])
            ->middleware(['erp.super_admin']);
        Route::post('background-tasks/paginated-fetch', [PaginatedFetchController::class, 'store']);
        Route::post('background-tasks/report-export', [BackgroundJobDispatchController::class, 'storeReportExport']);
        Route::post('background-tasks/report-run', [BackgroundJobDispatchController::class, 'storeReportRun']);
        Route::post('background-tasks/report-builder-preview', [BackgroundJobDispatchController::class, 'storeReportBuilderPreview']);
        Route::post('background-tasks/{id}/cancel', [BackgroundTaskController::class, 'cancel']);
        Route::get('background-tasks/{id}/download', [BackgroundTaskController::class, 'download']);
        Route::get('background-tasks/{id}/data', [BackgroundTaskController::class, 'data']);
        Route::get('background-tasks/{id}', [BackgroundTaskController::class, 'show']);

        Route::get('admin/organizations', [OrganizationProvisionController::class, 'index'])
            ->middleware(['erp.super_admin']);
        Route::post('admin/organizations/provision', [OrganizationProvisionController::class, 'store'])
            ->middleware(['erp.super_admin', 'erp.org_provisioning']);
        Route::get('admin/organizations/{organization}', [OrganizationProvisionController::class, 'show'])
            ->middleware(['erp.super_admin']);
        Route::get('admin/organizations/{organization}/demo-data', [OrganizationProvisionController::class, 'organizationDemoData'])
            ->middleware(['erp.super_admin']);
        Route::post('admin/organizations/{organization}/demo-data', [OrganizationProvisionController::class, 'seedOrganizationDemoData'])
            ->middleware(['erp.super_admin']);
        Route::delete('admin/organizations/{organization}/demo-data', [OrganizationProvisionController::class, 'removeOrganizationDemoData'])
            ->middleware(['erp.super_admin']);
        Route::post('admin/organizations/{organization}/reset', [OrganizationProvisionController::class, 'resetOrganization'])
            ->middleware(['erp.super_admin']);
        Route::post('admin/organizations/{organization}/hospitality/seed-demo-data', [OrganizationProvisionController::class, 'seedHospitalityDemoData'])
            ->middleware(['erp.super_admin']);
        Route::post('admin/organizations/{organization}/hospitality/remove-demo-data', [OrganizationProvisionController::class, 'removeHospitalityDemoData'])
            ->middleware(['erp.super_admin']);
        Route::get('admin/organizations/{organization}/provision-snapshot', [OrganizationProvisionController::class, 'provisionSnapshot'])
            ->middleware(['erp.super_admin']);
        Route::patch('admin/organizations/{organization}', [OrganizationProvisionController::class, 'update'])
            ->middleware(['erp.super_admin']);
        Route::patch('admin/organizations/{organization}/company-code', [OrganizationProvisionController::class, 'renameCompanyCode'])
            ->middleware(['erp.super_admin']);
        Route::delete('admin/organizations/{organization}', [OrganizationProvisionController::class, 'destroy'])
            ->middleware(['erp.super_admin']);
        Route::get('admin/active-sessions', [PlatformActiveSessionsController::class, 'index'])
            ->middleware(['erp.super_admin']);
        Route::get('admin/platform-health', [\App\Http\Controllers\Api\V1\PlatformHealthController::class, 'show'])
            ->middleware(['erp.super_admin']);
        Route::post('admin/platform-health/reverb-test', [\App\Http\Controllers\Api\V1\PlatformHealthController::class, 'sendReverbTest'])
            ->middleware(['erp.super_admin']);
        Route::get('admin/platform-speed', [\App\Http\Controllers\Api\V1\PlatformSpeedController::class, 'show'])
            ->middleware(['erp.super_admin']);
        Route::get('admin/platform-speed/api', [\App\Http\Controllers\Api\V1\PlatformSpeedController::class, 'api'])
            ->middleware(['erp.super_admin']);
        Route::get('admin/platform-speed/database', [\App\Http\Controllers\Api\V1\PlatformSpeedController::class, 'database'])
            ->middleware(['erp.super_admin']);
        Route::get('admin/platform-speed/infrastructure', [\App\Http\Controllers\Api\V1\PlatformSpeedController::class, 'infrastructure'])
            ->middleware(['erp.super_admin']);
        Route::get('admin/platform-speed/queues', [\App\Http\Controllers\Api\V1\PlatformSpeedController::class, 'queues'])
            ->middleware(['erp.super_admin']);
        Route::get('admin/platform-speed/failed-jobs', [\App\Http\Controllers\Api\V1\PlatformSpeedController::class, 'failedJobs'])
            ->middleware(['erp.super_admin']);
        Route::delete('admin/platform-speed/failed-jobs', [\App\Http\Controllers\Api\V1\PlatformSpeedController::class, 'clearFailedJobs'])
            ->middleware(['erp.super_admin']);
        Route::get('admin/platform-speed/frontend', [\App\Http\Controllers\Api\V1\PlatformSpeedController::class, 'frontend'])
            ->middleware(['erp.super_admin']);
        Route::get('admin/platform-speed/synthetic', [\App\Http\Controllers\Api\V1\PlatformSpeedController::class, 'synthetic'])
            ->middleware(['erp.super_admin']);
        Route::post('admin/platform-speed/synthetic', [\App\Http\Controllers\Api\V1\PlatformSpeedController::class, 'storeSyntheticCheck'])
            ->middleware(['erp.super_admin']);
        Route::post('admin/platform-speed/synthetic/run', [\App\Http\Controllers\Api\V1\PlatformSpeedController::class, 'runSynthetic'])
            ->middleware(['erp.super_admin']);
        Route::get('admin/platform-speed/diagnostics', [\App\Http\Controllers\Api\V1\PlatformSpeedController::class, 'diagnostics'])
            ->middleware(['erp.super_admin']);
        Route::post('admin/platform-speed/probe-stream', [\App\Http\Controllers\Api\V1\PlatformSpeedController::class, 'probeStream'])
            ->middleware(['erp.super_admin']);
        Route::post('admin/platform-speed/advise', [\App\Http\Controllers\Api\V1\PlatformSpeedController::class, 'advise'])
            ->middleware(['erp.super_admin']);

        Route::get('admin/whats-new', [PlatformWhatsNewController::class, 'index'])
            ->middleware(['erp.super_admin']);
        Route::post('admin/whats-new', [PlatformWhatsNewController::class, 'store'])
            ->middleware(['erp.super_admin']);
        Route::get('admin/whats-new/{id}/reads', [PlatformWhatsNewController::class, 'reads'])
            ->middleware(['erp.super_admin'])
            ->whereNumber('id');
        Route::get('admin/whats-new/{id}', [PlatformWhatsNewController::class, 'show'])
            ->middleware(['erp.super_admin']);
        Route::patch('admin/whats-new/{id}', [PlatformWhatsNewController::class, 'update'])
            ->middleware(['erp.super_admin']);
        Route::post('admin/whats-new/{id}/publish', [PlatformWhatsNewController::class, 'publish'])
            ->middleware(['erp.super_admin']);
        Route::post('admin/whats-new/{id}/reshow', [PlatformWhatsNewController::class, 'reshow'])
            ->middleware(['erp.super_admin']);
        Route::delete('admin/whats-new/{id}', [PlatformWhatsNewController::class, 'destroy'])
            ->middleware(['erp.super_admin']);

        Route::get('admin/marketing-blog-categories', [\App\Http\Controllers\Api\V1\PlatformMarketingBlogCategoryController::class, 'index'])
            ->middleware(['erp.super_admin']);
        Route::post('admin/marketing-blog-categories', [\App\Http\Controllers\Api\V1\PlatformMarketingBlogCategoryController::class, 'store'])
            ->middleware(['erp.super_admin']);
        Route::get('admin/marketing-blogs', [\App\Http\Controllers\Api\V1\PlatformMarketingBlogController::class, 'index'])
            ->middleware(['erp.super_admin']);
        Route::post('admin/marketing-blogs', [\App\Http\Controllers\Api\V1\PlatformMarketingBlogController::class, 'store'])
            ->middleware(['erp.super_admin']);
        Route::post('admin/marketing-blogs/upload-image', [\App\Http\Controllers\Api\V1\PlatformMarketingBlogController::class, 'uploadImage'])
            ->middleware(['erp.super_admin']);
        Route::post('admin/marketing-blogs/purge-cache', [\App\Http\Controllers\Api\V1\PlatformMarketingBlogController::class, 'purgeCache'])
            ->middleware(['erp.super_admin']);
        Route::get('admin/marketing-blogs/{id}', [\App\Http\Controllers\Api\V1\PlatformMarketingBlogController::class, 'show'])
            ->middleware(['erp.super_admin'])
            ->whereNumber('id');
        Route::patch('admin/marketing-blogs/{id}', [\App\Http\Controllers\Api\V1\PlatformMarketingBlogController::class, 'update'])
            ->middleware(['erp.super_admin'])
            ->whereNumber('id');
        Route::post('admin/marketing-blogs/{id}/publish', [\App\Http\Controllers\Api\V1\PlatformMarketingBlogController::class, 'publish'])
            ->middleware(['erp.super_admin'])
            ->whereNumber('id');
        Route::post('admin/marketing-blogs/{id}/unpublish', [\App\Http\Controllers\Api\V1\PlatformMarketingBlogController::class, 'unpublish'])
            ->middleware(['erp.super_admin'])
            ->whereNumber('id');
        Route::delete('admin/marketing-blogs/{id}', [\App\Http\Controllers\Api\V1\PlatformMarketingBlogController::class, 'destroy'])
            ->middleware(['erp.super_admin'])
            ->whereNumber('id');
        Route::get('admin/platform-theme', [\App\Http\Controllers\Api\V1\PlatformThemeController::class, 'show'])
            ->middleware(['erp.super_admin']);
        Route::patch('admin/platform-theme', [\App\Http\Controllers\Api\V1\PlatformThemeController::class, 'update'])
            ->middleware(['erp.super_admin']);
        Route::delete('admin/active-sessions/{token}', [PlatformActiveSessionsController::class, 'destroy'])
            ->middleware(['erp.super_admin']);
        Route::post('admin/active-sessions/{token}/disable-user', [PlatformActiveSessionsController::class, 'disableUser'])
            ->middleware(['erp.super_admin']);

        Route::get('admin/database-backups', [PlatformDatabaseBackupController::class, 'index'])
            ->middleware(['erp.super_admin']);
        Route::post('admin/database-backups', [PlatformDatabaseBackupController::class, 'store'])
            ->middleware(['erp.super_admin']);
        Route::get('admin/database-backups/{filename}/download', [PlatformDatabaseBackupController::class, 'download'])
            ->middleware(['erp.super_admin']);
        // Register restore-upload before {filename}/restore so "restore-upload" is not captured as a filename.
        Route::post('admin/database-backups/restore-upload', [PlatformDatabaseBackupController::class, 'restoreUpload'])
            ->middleware(['erp.super_admin']);
        Route::post('admin/database-backups/{filename}/restore', [PlatformDatabaseBackupController::class, 'restoreFromBackup'])
            ->middleware(['erp.super_admin'])
            ->where('filename', '.+');
        Route::get('admin/database-backup-settings', [PlatformDatabaseBackupController::class, 'showSettings'])
            ->middleware(['erp.super_admin']);
        Route::put('admin/database-backup-settings', [PlatformDatabaseBackupController::class, 'updateSettings'])
            ->middleware(['erp.super_admin']);
        Route::post('admin/database-backup-settings/test-connection', [PlatformDatabaseBackupController::class, 'testR2Connection'])
            ->middleware(['erp.super_admin']);
        Route::post('admin/database-backup-settings/test-upload', [PlatformDatabaseBackupController::class, 'testR2Upload'])
            ->middleware(['erp.super_admin']);
        Route::get('admin/public-media-storage-settings', [PlatformPublicMediaStorageController::class, 'show'])
            ->middleware(['erp.super_admin']);
        Route::put('admin/public-media-storage-settings', [PlatformPublicMediaStorageController::class, 'update'])
            ->middleware(['erp.super_admin']);
        Route::post('admin/public-media-storage-settings/test-connection', [PlatformPublicMediaStorageController::class, 'testConnection'])
            ->middleware(['erp.super_admin']);
        Route::post('admin/public-media-storage-settings/test-upload', [PlatformPublicMediaStorageController::class, 'testUpload'])
            ->middleware(['erp.super_admin']);
        Route::get('admin/slow-queries', [\App\Http\Controllers\Api\V1\PlatformSlowQueryController::class, 'index'])
            ->middleware(['erp.super_admin']);
        Route::post('admin/slow-queries/reset', [\App\Http\Controllers\Api\V1\PlatformSlowQueryController::class, 'reset'])
            ->middleware(['erp.super_admin']);
        Route::post('admin/slow-queries/advise', [\App\Http\Controllers\Api\V1\PlatformSlowQueryController::class, 'advise'])
            ->middleware(['erp.super_admin']);
        Route::post('admin/slow-queries/advise-url', [\App\Http\Controllers\Api\V1\PlatformSlowQueryController::class, 'adviseUrl'])
            ->middleware(['erp.super_admin']);
        Route::post('admin/slow-queries/run-fix', [\App\Http\Controllers\Api\V1\PlatformSlowQueryController::class, 'runFix'])
            ->middleware(['erp.super_admin']);
        Route::get('admin/operational-prune', [\App\Http\Controllers\Api\V1\PlatformOperationalPruneController::class, 'show'])
            ->middleware(['erp.super_admin']);
        Route::put('admin/operational-prune/settings', [\App\Http\Controllers\Api\V1\PlatformOperationalPruneController::class, 'updateSettings'])
            ->middleware(['erp.super_admin']);
        Route::post('admin/operational-prune', [\App\Http\Controllers\Api\V1\PlatformOperationalPruneController::class, 'run'])
            ->middleware(['erp.super_admin']);
        Route::post('admin/operational-prune/stream', [\App\Http\Controllers\Api\V1\PlatformOperationalPruneController::class, 'runStream'])
            ->middleware(['erp.super_admin']);
        Route::post('admin/operational-prune/optimize', [\App\Http\Controllers\Api\V1\PlatformOperationalPruneController::class, 'optimize'])
            ->middleware(['erp.super_admin']);
        Route::get('admin/platform-invoices/billing-context', [PlatformInvoiceController::class, 'billingContext'])
            ->middleware(['erp.super_admin']);
        Route::get('admin/platform-invoices/design-templates', [PlatformInvoiceController::class, 'designTemplates'])
            ->middleware(['erp.super_admin']);
        Route::get('admin/platform-invoices/saved-templates', [PlatformInvoiceController::class, 'listSavedTemplates'])
            ->middleware(['erp.super_admin']);
        Route::post('admin/platform-invoices/saved-templates', [PlatformInvoiceController::class, 'storeSavedTemplate'])
            ->middleware(['erp.super_admin']);
        Route::delete('admin/platform-invoices/saved-templates/{template}', [PlatformInvoiceController::class, 'destroySavedTemplate'])
            ->middleware(['erp.super_admin']);
        Route::get('admin/platform-invoices', [PlatformInvoiceController::class, 'index'])
            ->middleware(['erp.super_admin']);
        Route::post('admin/platform-invoices', [PlatformInvoiceController::class, 'store'])
            ->middleware(['erp.super_admin']);
        Route::get('admin/platform-invoices/{invoice}', [PlatformInvoiceController::class, 'show'])
            ->middleware(['erp.super_admin'])
            ->whereNumber('invoice');
        Route::patch('admin/platform-invoices/{invoice}', [PlatformInvoiceController::class, 'update'])
            ->middleware(['erp.super_admin'])
            ->whereNumber('invoice');
        Route::post('admin/platform-invoices/{invoice}/email', [PlatformInvoiceController::class, 'email'])
            ->middleware(['erp.super_admin'])
            ->whereNumber('invoice');
        Route::delete('admin/platform-invoices/{invoice}', [PlatformInvoiceController::class, 'destroy'])
            ->middleware(['erp.super_admin'])
            ->whereNumber('invoice');

        Route::get('admin/setup-profiles', [SetupProfileMenuController::class, 'index'])
            ->middleware(['erp.super_admin']);
        Route::post('admin/setup-profiles', [SetupProfileMenuController::class, 'store'])
            ->middleware(['erp.super_admin']);
        Route::put('admin/setup-profiles/{profileKey}', [SetupProfileMenuController::class, 'update'])
            ->middleware(['erp.super_admin']);
        Route::delete('admin/setup-profiles/{profileKey}', [SetupProfileMenuController::class, 'destroy'])
            ->middleware(['erp.super_admin']);

        Route::get('admin/platform-paybill', [PlatformPaybillController::class, 'show'])
            ->middleware(['erp.super_admin']);
        Route::put('admin/platform-paybill', [PlatformPaybillController::class, 'update'])
            ->middleware(['erp.super_admin']);
        Route::post('admin/platform-paybill/register-c2b-urls', [PlatformPaybillController::class, 'registerC2bUrls'])
            ->middleware(['erp.super_admin']);
        Route::get('admin/platform-licence-payments', [PlatformPaybillController::class, 'payments'])
            ->middleware(['erp.super_admin']);
        Route::post('admin/platform-licence-payments/manual', [PlatformPaybillController::class, 'recordManualPayment'])
            ->middleware(['erp.super_admin']);
        Route::post('admin/platform-licence-payments/{payment}/retry', [PlatformPaybillController::class, 'retry'])
            ->middleware(['erp.super_admin']);

        Route::prefix('admin/platform-plans')
            ->middleware(['erp.super_admin'])
            ->group(function () {
                Route::get('/', [PlatformPlanController::class, 'index']);
                Route::match(['post', 'put'], 'reorder', [PlatformPlanController::class, 'reorder']);
                Route::post('compose', [PlatformPlanController::class, 'compose']);
                Route::post('{platform_plan}/compose', [PlatformPlanController::class, 'composeUpdate'])->whereNumber('platform_plan');
                Route::post('/', [PlatformPlanController::class, 'store']);
                Route::get('{platform_plan}', [PlatformPlanController::class, 'show'])->whereNumber('platform_plan');
                Route::patch('{platform_plan}', [PlatformPlanController::class, 'update'])->whereNumber('platform_plan');
                Route::delete('{platform_plan}', [PlatformPlanController::class, 'destroy'])->whereNumber('platform_plan');
            });

        Route::prefix('admin/platform-subscriptions')
            ->middleware(['erp.super_admin'])
            ->group(function () {
                Route::get('/', [PlatformSubscriptionController::class, 'index']);
                Route::post('/', [PlatformSubscriptionController::class, 'store']);
                Route::patch('{platform_subscription}', [PlatformSubscriptionController::class, 'update'])->whereNumber('platform_subscription');
                Route::delete('{platform_subscription}', [PlatformSubscriptionController::class, 'destroy'])->whereNumber('platform_subscription');
                Route::post('{platform_subscription}/extend', [PlatformSubscriptionController::class, 'extend'])->whereNumber('platform_subscription');
                Route::post('{platform_subscription}/revoke', [PlatformSubscriptionController::class, 'revoke'])->whereNumber('platform_subscription');
                Route::post('{platform_subscription}/unrevoke', [PlatformSubscriptionController::class, 'unrevoke'])->whereNumber('platform_subscription');
                Route::post('{platform_subscription}/draft-invoice', [PlatformSubscriptionController::class, 'draftInvoice'])->whereNumber('platform_subscription');
            });

        Route::get('admin/organizations/{organization}/platform-subscription', [PlatformSubscriptionController::class, 'forOrganization'])
            ->middleware(['erp.super_admin']);
        Route::get('erp/organization/subscription', [PlatformSubscriptionController::class, 'tenantSubscription']);
        Route::get('erp/organization/billing', [\App\Http\Controllers\Api\V1\OrganizationBillingController::class, 'show']);
        Route::get('admin/billing-policy', [\App\Http\Controllers\Api\V1\OrganizationBillingController::class, 'policy'])
            ->middleware(['erp.super_admin']);
        Route::put('admin/billing-policy', [\App\Http\Controllers\Api\V1\OrganizationBillingController::class, 'updatePolicy'])
            ->middleware(['erp.super_admin']);
        Route::get('admin/billing-overview', [\App\Http\Controllers\Api\V1\OrganizationBillingController::class, 'overview'])
            ->middleware(['erp.super_admin']);
        Route::post('erp/organization/licence/checkout', [PlatformPaybillController::class, 'checkout']);
        Route::post('erp/organization/licence/equity/checkout', [PlatformPaybillController::class, 'equityCheckout']);
        Route::post('erp/organization/licence/equity/verify', [PlatformPaybillController::class, 'verifyEquityCheckout']);
        Route::post('erp/organization/licence/equity/notify', [PlatformPaybillController::class, 'notifyEquityCheckout']);
        Route::post('erp/organization/licence/notify', [PlatformPaybillController::class, 'notify']);
        Route::post('erp/organization/licence/stk', [PlatformPaybillController::class, 'stk']);
        Route::get('erp/organization/licence/status', [PlatformPaybillController::class, 'status']);
        Route::post('erp/organization/licence/verify', [PlatformPaybillController::class, 'verify']);
        Route::post('erp/organization/licence/one-time-quote', [PlatformPaybillController::class, 'oneTimeQuote']);

        Route::prefix('admin/platform-contracts')
            ->middleware(['erp.super_admin'])
            ->group(function () {
                Route::get('/', [PlatformContractController::class, 'index']);
                Route::post('/', [PlatformContractController::class, 'store']);
                Route::get('{platform_contract}', [PlatformContractController::class, 'show'])->whereNumber('platform_contract');
                Route::patch('{platform_contract}', [PlatformContractController::class, 'update'])->whereNumber('platform_contract');
                Route::delete('{platform_contract}', [PlatformContractController::class, 'destroy'])->whereNumber('platform_contract');
                Route::post('{platform_contract}/accept', [PlatformContractController::class, 'accept'])->whereNumber('platform_contract');
                Route::post('{platform_contract}/provision', [PlatformContractController::class, 'provision'])->whereNumber('platform_contract');
                Route::get('{platform_contract}/pdf', [PlatformContractController::class, 'pdf'])->whereNumber('platform_contract');
                Route::post('{platform_contract}/email', [PlatformContractController::class, 'email'])->whereNumber('platform_contract');
            });

        Route::prefix('admin/platform-marketing-portfolios')
            ->middleware(['erp.super_admin'])
            ->group(function () {
                Route::get('meta', [PlatformMarketingPortfolioController::class, 'meta']);
                Route::get('/', [PlatformMarketingPortfolioController::class, 'index']);
                Route::post('/', [PlatformMarketingPortfolioController::class, 'store']);
                Route::get('{platform_marketing_portfolio}', [PlatformMarketingPortfolioController::class, 'show'])
                    ->whereNumber('platform_marketing_portfolio');
                Route::patch('{platform_marketing_portfolio}', [PlatformMarketingPortfolioController::class, 'update'])
                    ->whereNumber('platform_marketing_portfolio');
                Route::delete('{platform_marketing_portfolio}', [PlatformMarketingPortfolioController::class, 'destroy'])
                    ->whereNumber('platform_marketing_portfolio');
                Route::post('{platform_marketing_portfolio}/generate', [PlatformMarketingPortfolioController::class, 'generate'])
                    ->whereNumber('platform_marketing_portfolio');
                Route::post('{platform_marketing_portfolio}/regenerate-section', [PlatformMarketingPortfolioController::class, 'regenerateSection'])
                    ->whereNumber('platform_marketing_portfolio');
                Route::post('{platform_marketing_portfolio}/share', [PlatformMarketingPortfolioController::class, 'share'])
                    ->whereNumber('platform_marketing_portfolio');
                Route::post('{platform_marketing_portfolio}/images', [PlatformMarketingPortfolioController::class, 'uploadImage'])
                    ->whereNumber('platform_marketing_portfolio');
                Route::get('{platform_marketing_portfolio}/image', [PlatformMarketingPortfolioController::class, 'image'])
                    ->whereNumber('platform_marketing_portfolio');
                Route::get('{platform_marketing_portfolio}/pdf', [PlatformMarketingPortfolioController::class, 'pdf'])
                    ->whereNumber('platform_marketing_portfolio');
            });

        Route::get('admin/organizations/{organization}/platform-contracts', [PlatformContractController::class, 'forOrganization'])
            ->middleware(['erp.super_admin']);
        Route::get('erp/organization/contracts', [PlatformContractController::class, 'tenantContracts']);

        Route::prefix('admin/platform-mail')
            ->middleware(['erp.super_admin'])
            ->group(function () {
                Route::get('settings', [PlatformMailController::class, 'show']);
                Route::put('settings', [PlatformMailController::class, 'update']);
                Route::get('stats', [PlatformMailController::class, 'stats']);
                Route::post('test', [PlatformMailController::class, 'test']);
                Route::post('test-auth', [PlatformMailController::class, 'testAuthMail']);
                Route::post('test-renewal-reminder', [PlatformMailController::class, 'testRenewalReminder']);
                Route::post('test-imap', [PlatformMailController::class, 'testImap']);
                Route::get('messages', [PlatformMailController::class, 'messages']);
                Route::get('messages/{message}', [PlatformMailController::class, 'showMessage'])->whereNumber('message');
                Route::post('messages', [PlatformMailController::class, 'send']);
                Route::post('drafts', [PlatformMailController::class, 'saveDraft']);
                Route::delete('messages/{message}', [PlatformMailController::class, 'destroyMessage'])->whereNumber('message');
                Route::post('messages/bulk-delete', [PlatformMailController::class, 'destroyMessages']);
                Route::post('messages/{message}/reply', [PlatformMailController::class, 'reply'])->whereNumber('message');
                Route::get('messages/{message}/similar-replies', [PlatformMailController::class, 'similarReplies'])->whereNumber('message');
                Route::post('messages/{message}/save-reply-memory', [PlatformMailController::class, 'saveReplyMemory'])->whereNumber('message');
                Route::delete('messages/{message}/reply-memory', [PlatformMailController::class, 'clearReplyMemory'])->whereNumber('message');
                Route::post('messages/{message}/read', [PlatformMailController::class, 'markRead'])->whereNumber('message');
                Route::post('sync', [PlatformMailController::class, 'sync']);
                Route::get('compose-templates', [PlatformMailController::class, 'listComposeTemplates']);
                Route::post('compose-templates', [PlatformMailController::class, 'storeComposeTemplate']);
                Route::delete('compose-templates/{template}', [PlatformMailController::class, 'destroyComposeTemplate']);
            });

        Route::post('admin/ai-training/compose', [PlatformAiTrainingController::class, 'compose'])
            ->middleware(['erp.super_admin']);

        Route::get('admin/system-issue-reports/summary', [PlatformSystemIssueReportController::class, 'summary'])
            ->middleware(['erp.super_admin']);
        Route::post('admin/system-issue-reports/bulk', [PlatformSystemIssueReportController::class, 'bulkUpdate'])
            ->middleware(['erp.super_admin']);
        Route::get('admin/system-issue-alert-settings', [PlatformSystemIssueAlertSettingsController::class, 'show'])
            ->middleware(['erp.super_admin']);
        Route::put('admin/system-issue-alert-settings', [PlatformSystemIssueAlertSettingsController::class, 'update'])
            ->middleware(['erp.super_admin']);
        Route::post('admin/system-issue-alert-settings/test', [PlatformSystemIssueAlertSettingsController::class, 'test'])
            ->middleware(['erp.super_admin']);
        Route::get('admin/print-agent-msi', [PlatformPrintAgentMsiController::class, 'show'])
            ->middleware(['erp.super_admin']);
        Route::put('admin/print-agent-msi', [PlatformPrintAgentMsiController::class, 'update'])
            ->middleware(['erp.super_admin']);
        Route::post('admin/print-agent-msi/build', [PlatformPrintAgentMsiController::class, 'build'])
            ->middleware(['erp.super_admin']);
        Route::post('admin/print-agent-msi/upload', [PlatformPrintAgentMsiController::class, 'upload'])
            ->middleware(['erp.super_admin']);
        Route::get('print-agent-msi', [PlatformPrintAgentMsiController::class, 'downloadInfo']);

        // QZ Tray production signing (optional — unsigned works for development with trust prompts)
        Route::get('qz/certificate', [QzTrayController::class, 'certificate']);
        Route::post('qz/sign', [QzTrayController::class, 'sign']);

        Route::get('admin/kenya-payroll-settings', [PlatformKenyaPayrollSettingsController::class, 'show'])
            ->middleware(['erp.super_admin']);
        Route::put('admin/kenya-payroll-settings', [PlatformKenyaPayrollSettingsController::class, 'update'])
            ->middleware(['erp.super_admin']);
        Route::get('admin/payroll-schedule-settings', [PlatformPayrollScheduleSettingsController::class, 'show'])
            ->middleware(['erp.super_admin']);
        Route::put('admin/payroll-schedule-settings', [PlatformPayrollScheduleSettingsController::class, 'update'])
            ->middleware(['erp.super_admin']);
        Route::get('admin/system-issue-reports', [PlatformSystemIssueReportController::class, 'index'])
            ->middleware(['erp.super_admin']);
        Route::get('admin/system-issue-reports/{id}', [PlatformSystemIssueReportController::class, 'show'])
            ->middleware(['erp.super_admin']);
        Route::patch('admin/system-issue-reports/{id}', [PlatformSystemIssueReportController::class, 'update'])
            ->middleware(['erp.super_admin']);

        Route::post('system-issue-reports', [SystemIssueReportController::class, 'store']);

        Route::prefix('admin/ai-training')
            ->middleware(['erp.super_admin'])
            ->group(function () {
                Route::get('status', [PlatformAiTrainingController::class, 'status']);
                Route::get('settings', [PlatformAiTrainingController::class, 'settings']);
                Route::patch('settings', [PlatformAiTrainingController::class, 'updateSettings']);
                Route::post('test-credentials', [PlatformAiTrainingController::class, 'testCredentials']);
                Route::get('knowledge', [PlatformAiTrainingController::class, 'listKnowledge']);
                Route::get('knowledge/duplicates', [PlatformAiTrainingController::class, 'listKnowledgeDuplicates']);
                Route::post('knowledge/merge', [PlatformAiTrainingController::class, 'mergeKnowledge']);
                Route::post('knowledge/bulk-delete', [PlatformAiTrainingController::class, 'bulkDeleteKnowledge']);
                Route::post('knowledge/delete-all', [PlatformAiTrainingController::class, 'deleteAllKnowledge']);
                Route::post('knowledge', [PlatformAiTrainingController::class, 'teach']);
                Route::post('knowledge/bulk', [PlatformAiTrainingController::class, 'teachBulk']);
                Route::post('knowledge/install-foundation', [PlatformAiTrainingController::class, 'installFoundation']);
                Route::patch('knowledge/{entry}', [PlatformAiTrainingController::class, 'updateKnowledge']);
                Route::delete('knowledge/{entry}', [PlatformAiTrainingController::class, 'deleteKnowledge']);
                Route::post('chat', [PlatformAiTrainingController::class, 'chat']);
                Route::get('usage', [PlatformAiTrainingController::class, 'usage']);
                Route::get('usage/events', [PlatformAiTrainingController::class, 'usageEvents']);
                Route::get('usage/common-questions', [PlatformAiTrainingController::class, 'usageCommonQuestions']);
                Route::post('usage/train-from-question', [PlatformAiTrainingController::class, 'trainFromUsage']);
            });

        Route::prefix('admin/whatsapp')
            ->middleware(['erp.super_admin'])
            ->group(function () {
                Route::get('settings', [PlatformWhatsAppController::class, 'show']);
                Route::patch('settings', [PlatformWhatsAppController::class, 'update']);
                Route::get('preview/context', [PlatformWhatsAppController::class, 'previewContext']);
                Route::get('preview/catalog', [PlatformWhatsAppController::class, 'previewCatalog']);
                Route::post('preview/simulate', [PlatformWhatsAppController::class, 'previewSimulate']);

                Route::get('training', [PlatformWhatsAppTrainingController::class, 'index']);
                Route::post('training', [PlatformWhatsAppTrainingController::class, 'store']);
                Route::patch('training/{id}', [PlatformWhatsAppTrainingController::class, 'update'])
                    ->whereNumber('id');
                Route::delete('training/{id}', [PlatformWhatsAppTrainingController::class, 'destroy'])
                    ->whereNumber('id');
                Route::post('training/preview', [PlatformWhatsAppTrainingController::class, 'preview']);
            });

        Route::prefix('admin/push')
            ->middleware(['erp.super_admin'])
            ->group(function () {
                Route::get('settings', [PlatformFcmPushController::class, 'show']);
                Route::patch('settings', [PlatformFcmPushController::class, 'update']);
                Route::post('test', [PlatformFcmPushController::class, 'test']);
            });

        Route::get('admin/organizations/{organization}/cache', [PlatformOrganizationCacheController::class, 'show'])
            ->middleware(['erp.super_admin']);
        Route::post('admin/organizations/{organization}/cache/clear', [PlatformOrganizationCacheController::class, 'clear'])
            ->middleware(['erp.super_admin']);

        Route::prefix('admin/organizations/{organization}/settings')
            ->middleware(['erp.super_admin', 'erp.act_as_organization'])
            ->group(function () {
                Route::get('sales', [ErpSettingsController::class, 'sales']);
                Route::patch('sales', [ErpSettingsController::class, 'updateSales']);
                Route::post('sales/pricing-formula-preview', [ErpSettingsController::class, 'previewPricingFormula']);
                Route::get('distribution', [ErpSettingsController::class, 'distribution']);
                Route::patch('distribution', [ErpSettingsController::class, 'updateDistribution']);
                Route::get('inventory', [ErpSettingsController::class, 'inventory']);
                Route::patch('inventory', [ErpSettingsController::class, 'updateInventory']);
                Route::get('finance', [ErpSettingsController::class, 'finance']);
                Route::patch('finance', [ErpSettingsController::class, 'updateFinance']);
                Route::get('ai', [AiSettingsController::class, 'show']);
                Route::patch('ai', [AiSettingsController::class, 'update']);
                Route::post('ai/test-credentials', [AiSettingsController::class, 'testCredentials']);
                Route::get('whatsapp', [WhatsAppSettingsController::class, 'show']);
                Route::patch('whatsapp', [WhatsAppSettingsController::class, 'update']);
                Route::get('general', [ErpSettingsController::class, 'general']);
                Route::patch('general', [ErpSettingsController::class, 'updateGeneral']);
                Route::get('notifications', [ErpSettingsController::class, 'notifications']);
                Route::patch('notifications', [ErpSettingsController::class, 'updateNotifications']);
                Route::get('procurement', [ErpSettingsController::class, 'procurement']);
                Route::patch('procurement', [ErpSettingsController::class, 'updateProcurement']);
                Route::get('hospitality', [ErpSettingsController::class, 'hospitality']);
                Route::patch('hospitality', [ErpSettingsController::class, 'updateHospitality']);
                Route::get('security', [ErpSettingsController::class, 'security']);
                Route::patch('security', [ErpSettingsController::class, 'updateSecurity']);
                Route::get('local-printing', [ErpSettingsController::class, 'localPrinting']);
                Route::patch('local-printing', [ErpSettingsController::class, 'updateLocalPrinting']);
                Route::get('hr', [ErpSettingsController::class, 'hr']);
                Route::patch('hr', [ErpSettingsController::class, 'updateHr']);
            });

        Route::prefix('admin/organizations/{organization}')
            ->middleware(['erp.super_admin', 'erp.act_as_organization'])
            ->group(function () {
                Route::get('accounting/settings', [\App\Http\Controllers\Api\V1\Operations\AccountingSettingsController::class, 'show']);
                Route::patch('accounting/settings', [\App\Http\Controllers\Api\V1\Operations\AccountingSettingsController::class, 'update']);
                Route::post('accounting/seed-chart-of-accounts', [\App\Http\Controllers\Api\V1\Operations\AccountingSettingsController::class, 'seedChart']);
                Route::post('logo', [OrganizationController::class, 'uploadLogo']);
                Route::get('logo/file', [OrganizationController::class, 'logoFile']);
                Route::delete('logo', [OrganizationController::class, 'deleteLogo']);
                // Unique route names so `php artisan route:cache` can serialize (tenant admin mirrors).
                Route::apiResource('branches', BranchController::class)->names('admin.org.branches');
                Route::get('roles/permissions/matrix', [RoleController::class, 'permissionMatrix']);
                Route::get('roles/{role}/permissions', [RoleController::class, 'permissions']);
                Route::put('roles/{role}/permissions', [RoleController::class, 'syncPermissions']);
                Route::apiResource('roles', RoleController::class)->names('admin.org.roles');
                Route::apiResource('payment-methods', PaymentMethodController::class)->names('admin.org.payment-methods');
                Route::apiResource('audit-logs', AuditLogController::class)->only(['index', 'show'])->names('admin.org.audit-logs');
                Route::apiResource('users', UserController::class)->names('admin.org.users');
                Route::post('users/{user}/clear-password-lock', [UserController::class, 'clearPasswordLock']);
                Route::post('users/{user}/clear-two-factor', [UserController::class, 'clearTwoFactor']);
                Route::get('users/{user}/permissions', [UserController::class, 'permissions']);
                Route::put('users/{user}/permissions', [UserController::class, 'syncPermissions']);
                Route::apiResource('routes', RouteModelController::class)->only(['index', 'show'])->names('admin.org.routes');
                Route::apiResource('employees', EmployeeController::class)->only(['index', 'show'])->names('admin.org.employees');
                Route::apiResource('vats', VatController::class)->names('admin.org.vats');
                Route::apiResource('uoms', UomController::class)->names('admin.org.uoms');
                Route::apiResource('product-sizes', ProductSizeController::class)->names('admin.org.product-sizes');
                Route::apiResource('categories', CategoryController::class)->names('admin.org.categories');
                Route::apiResource('sub-categories', SubCategoryController::class)->names('admin.org.sub-categories');
                Route::post('vats/import-batch', [VatImportController::class, 'store']);
                Route::post('uoms/import-batch', [UomImportController::class, 'store']);
                Route::post('categories/import-batch', [CategoryImportController::class, 'store']);
                Route::post('sub-categories/import-batch', [SubCategoryImportController::class, 'store']);
                Route::apiResource('attendance-mobile-devices', AttendanceMobileDeviceController::class)
                    ->parameters(['attendance-mobile-devices' => 'id'])
                    ->names('admin.org.attendance-mobile-devices');
                Route::post(
                    'attendance-mobile-devices/{id}/reissue-pairing',
                    [AttendanceMobileDeviceController::class, 'reissuePairing']
                )->whereNumber('id');
                Route::post(
                    'attendance-clock-devices/{id}/agent-package',
                    [AttendanceClockDeviceController::class, 'issueAgentPackage']
                );
                Route::apiResource('attendance-clock-devices', AttendanceClockDeviceController::class)
                    ->parameters(['attendance-clock-devices' => 'id'])
                    ->names('admin.org.attendance-clock-devices');
                Route::prefix('attendance')->group(function () {
                    Route::get('company-premises', [CompanyPremisesController::class, 'show']);
                    Route::post('company-premises', [CompanyPremisesController::class, 'update']);
                });
                Route::apiResource('kra-responses', KraResponseController::class)->only(['index', 'show'])->names('admin.org.kra-responses');
                Route::get('kra/device-status', [KraOperationsController::class, 'deviceStatus']);
                Route::post('kra/device-health', [KraOperationsController::class, 'deviceHealth']);
                Route::post('kra/device-upload', [KraOperationsController::class, 'deviceUploadPendingInvoices']);
                Route::post('kra/device-init', [KraOperationsController::class, 'deviceInit']);
                Route::post('kra/device-restart', [KraOperationsController::class, 'deviceRestart']);
                Route::post('kra/agent-package', [KraAgentController::class, 'issueAgentPackage']);
                Route::get('kra/agent/status', [KraAgentController::class, 'status']);
                Route::post('kra-responses/{kraResponse}/retry', [KraOperationsController::class, 'retry']);
                Route::post('kra/live-replay-tasks', [KraOperationsController::class, 'queueLiveReplay'])
                    ->middleware(['erp.permission:pricing_tax.kra_invoices.credit|admin.manage']);
                Route::post(
                    'kra-responses/{kraResponse}/re-fiscalize-live',
                    [KraOperationsController::class, 'reFiscalizeLive']
                )->middleware(['erp.permission:pricing_tax.kra_invoices.credit|admin.manage']);
                Route::post('kra-responses/{kraResponse}/credit', [KraOperationsController::class, 'credit'])
                    ->middleware(['erp.permission:pricing_tax.kra_invoices.credit|admin.manage']);
            });

        Route::middleware(['erp.module:admin'])->group(function () {
            Route::apiResource('organizations', OrganizationController::class)
                ->middleware('erp.mobile_admin')
                ->middlewareFor(['index', 'show'], ['erp.permission:admin.view'])
                ->middlewareFor(['store', 'update', 'destroy'], ['erp.permission:admin.manage']);
            Route::post('organizations/{organization}/logo', [OrganizationController::class, 'uploadLogo'])
                ->middleware(['erp.mobile_admin', 'erp.permission:admin.company.edit|admin.manage']);
            Route::get('organizations/{organization}/logo/file', [OrganizationController::class, 'logoFile'])
                ->middleware(['erp.permission:admin.company.view|admin.view']);
            Route::delete('organizations/{organization}/logo', [OrganizationController::class, 'deleteLogo'])
                ->middleware(['erp.mobile_admin', 'erp.permission:admin.company.edit|admin.manage']);
            Route::apiResource('branches', BranchController::class)
                ->only(['store', 'update', 'destroy'])
                ->names('branches')
                ->middleware(['erp.permission:admin.manage']);
            Route::get('roles/permissions/matrix', [RoleController::class, 'permissionMatrix'])
                ->middleware(['erp.mobile_admin', 'erp.permission:admin.roles.view|admin.view|admin.manage']);
            Route::get('roles/{role}/permissions', [RoleController::class, 'permissions'])
                ->middleware(['erp.mobile_admin', 'erp.permission:admin.roles.view|admin.view|admin.manage']);
            Route::put('roles/{role}/permissions', [RoleController::class, 'syncPermissions'])
                ->middleware(['erp.mobile_admin', 'erp.permission:admin.roles.edit|admin.manage']);
            Route::apiResource('roles', RoleController::class)
                ->middleware('erp.mobile_admin')
                ->middlewareFor(['index', 'show'], ['erp.permission:admin.roles.view|admin.view|admin.manage'])
                ->middlewareFor(['store', 'update', 'destroy'], ['erp.permission:admin.roles.edit|admin.manage']);
            Route::apiResource('permissions', PermissionController::class)
                ->middleware(['erp.mobile_admin', 'erp.permission:admin.view']);
            Route::apiResource('audit-logs', AuditLogController::class)
                ->middleware('erp.permission:admin.view');
            Route::apiResource('system-settings', SystemSettingController::class)
                ->middlewareFor(['index', 'show'], ['erp.permission:admin.view'])
                ->middlewareFor(['store', 'update', 'destroy'], ['erp.permission:admin.manage']);
            Route::apiResource('payment-methods', PaymentMethodController::class)
                ->only(['store', 'update', 'destroy'])
                ->names('payment-methods')
                ->middleware(['erp.permission:admin.manage|admin.payment_methods.create|admin.payment_methods.edit|admin.payment_methods.delete']);
            Route::apiResource('kra-responses', KraResponseController::class)
                ->middleware('erp.permission:admin.kra_responses.view');
        });

        // List/show for checkout, collect-payment, drivers, External POS till — not admin-module-only.
        Route::apiResource('payment-methods', PaymentMethodController::class)
            ->only(['index', 'show'])
            ->names('payment-methods.picker')
            ->middleware([
                'erp.module:admin,sales,sales.pos,payments,customers_suppliers,distribution',
                'erp.permission:admin.view|admin.settings.view|admin.payment_methods.view|purchasing.view|payments.view|payments.manage|payments.sale_payments.view|payments.sale_payments.create|sales.orders.view|sales.orders.edit|pos.checkout.create|pos.till|driver.mobile|reports.view',
            ]);
        // Branch pickers (HR employee form, sales, etc.) — not admin-module-only.
        Route::apiResource('branches', BranchController::class)
            ->only(['index', 'show'])
            ->names('branches.picker')
            ->middleware([
                'erp.module:admin,hr_payroll,sales,inventory,accounting,distribution,customers_suppliers,sales.pos',
                'erp.permission:admin.view|hr.view|hr.manage|fulfillment.manage|fulfillment.view|customers.view|customers.manage|sales.view|inventory.view|accounting.view|reports.view|catalogue.view|catalogue.products.view|pos.checkout.create|pos.terminal.view|pos.till|spa.reports.view|spa.staff.view|centrix_as_mobile.reports_card.view|centrix_as_mobile.end_of_day_card.view|centrix_as_mobile.products_card.view',
            ]);
        // User pickers for HR employee linking — index/show also via hr_payroll.
        Route::apiResource('users', UserController::class)
            ->only(['index', 'show'])
            ->names('users.picker')
            ->middleware([
                'erp.mobile_admin',
                'erp.module:admin,hr_payroll',
                'erp.permission:admin.users.view|admin.view|hr.view|hr.manage',
            ]);
        Route::apiResource('users', UserController::class)
            ->only(['store', 'update', 'destroy'])
            ->middleware(['erp.mobile_admin', 'erp.module:admin'])
            ->middlewareFor(['store'], ['erp.permission:admin.users.create|admin.manage'])
            ->middlewareFor(['update'], ['erp.permission:admin.users.edit|admin.manage'])
            ->middlewareFor(['destroy'], ['erp.permission:admin.users.delete|admin.manage']);
        Route::post('users/{user}/clear-password-lock', [UserController::class, 'clearPasswordLock'])
            ->middleware(['erp.mobile_admin', 'erp.module:admin', 'erp.permission:admin.users.edit|admin.manage']);
        Route::post('users/{user}/clear-two-factor', [UserController::class, 'clearTwoFactor'])
            ->middleware(['erp.super_admin']);
        Route::get('users/{user}/permissions', [UserController::class, 'permissions'])
            ->middleware(['erp.mobile_admin', 'erp.module:admin', 'erp.permission:admin.users.view|admin.view|admin.manage']);
        Route::put('users/{user}/permissions', [UserController::class, 'syncPermissions'])
            ->middleware(['erp.mobile_admin', 'erp.module:admin', 'erp.permission:admin.users.edit|admin.manage']);
        Route::post('users/{user}/memberships', [UserController::class, 'addMembership'])
            ->middleware(['erp.mobile_admin', 'erp.module:admin', 'erp.permission:admin.manage']);

        Route::middleware('erp.till_float')->group(function () {
            Route::get('pos/catalog-pricing-revision', PosCatalogPricingController::class)
                ->middleware([
                    'erp.module:sales.pos',
                    'erp.permission:pos.till|pos.checkout.create|pos.terminal.view|mobile_sales.orders.create|sales.orders.create',
                ]);
            Route::post('tills/{till}/close', [TillController::class, 'close'])
                ->middleware('erp.permission:pos.till|pos.checkout.create|pos.terminal.view');
            Route::post('tills/{till}/reopen', [TillController::class, 'reopen'])
                ->middleware('erp.permission:pos.till|pos.checkout.create|pos.terminal.view');
            Route::apiResource('tills', TillController::class)
                ->middleware('erp.permission:pos.till|pos.checkout.create|pos.terminal.view');
            Route::apiResource('till-float-sessions', TillFloatSessionController::class)
                ->middlewareFor(['index', 'show'], ['erp.permission:pos.till|pos.checkout.create|pos.terminal.view'])
                ->middlewareFor(['update', 'destroy'], ['erp.permission:pos.till|sales.manage']);
        });

        Route::middleware(['erp.module:inventory'])->group(function () {
            Route::apiResource('vats', VatController::class)
                ->middlewareFor(['index', 'show'], ['erp.permission:catalogue.view|inventory.view|purchasing.view|pos.checkout.create|pos.terminal.view|pricing_tax.vat_rates.view|admin.vat_rates.view|spa.services.view|spa.services.create|spa.services.edit|centrix_as_mobile.products_card.view'])
                ->middlewareFor(['store', 'update', 'destroy'], ['erp.permission:products.manage|pricing_tax.vat_rates.create|pricing_tax.vat_rates.edit|pricing_tax.vat_rates.delete|admin.vat_rates.create|admin.vat_rates.edit|admin.vat_rates.delete|spa.services.create|spa.services.edit|centrix_as_mobile.products_card.create']);
            Route::apiResource('uoms', UomController::class)
                ->middlewareFor(['index', 'show'], ['erp.permission:catalogue.view|inventory.view|purchasing.view|pos.checkout.create|pos.terminal.view|spa.services.view|spa.services.create|spa.services.edit|centrix_as_mobile.products_card.view'])
                ->middlewareFor(['store', 'update', 'destroy'], ['erp.permission:products.manage|spa.services.create|spa.services.edit|centrix_as_mobile.products_card.create']);
            Route::apiResource('product-sizes', ProductSizeController::class)
                ->middlewareFor(['index', 'show'], ['erp.permission:catalogue.view|catalogue.products.view|inventory.view|purchasing.view|pos.checkout.create|pos.terminal.view'])
                ->middlewareFor(['store', 'update', 'destroy'], ['erp.permission:products.manage|catalogue.products.create|catalogue.products.edit|catalogue.products.delete']);
            Route::apiResource('categories', CategoryController::class)
                ->middlewareFor(['index', 'show'], ['erp.permission:catalogue.view|inventory.view|purchasing.view|spa.services.view|spa.services.create|spa.services.edit|centrix_as_mobile.products_card.view'])
                ->middlewareFor(['store', 'update', 'destroy'], ['erp.permission:products.manage|spa.services.create|spa.services.edit|centrix_as_mobile.products_card.create']);
            Route::apiResource('sub-categories', SubCategoryController::class)
                ->middlewareFor(['index', 'show'], ['erp.permission:catalogue.view|inventory.view|purchasing.view|reports.view|spa.services.view|spa.services.create|spa.services.edit|centrix_as_mobile.products_card.view'])
                ->middlewareFor(['store', 'update', 'destroy'], ['erp.permission:products.manage|spa.services.create|spa.services.edit|centrix_as_mobile.products_card.create']);
            Route::post('vats/import-batch', [VatImportController::class, 'store'])
                ->middleware(['erp.permission:products.manage']);
            Route::post('uoms/import-batch', [UomImportController::class, 'store'])
                ->middleware(['erp.permission:products.manage']);
            Route::post('categories/import-batch', [CategoryImportController::class, 'store'])
                ->middleware(['erp.permission:products.manage']);
            Route::post('sub-categories/import-batch', [SubCategoryImportController::class, 'store'])
                ->middleware(['erp.permission:products.manage']);
            Route::get('products/catalog-summary', [ProductController::class, 'catalogSummary'])
                ->middleware(['erp.permission:catalogue.view|catalogue.products.view|inventory.view|purchasing.view|pos.checkout.create|pos.terminal.view']);
            Route::get('product-attributes/settings', [ProductAttributeController::class, 'settings'])
                ->middleware(['erp.permission:admin.manage']);
            Route::put('product-attributes/settings', [ProductAttributeController::class, 'updateSettings'])
                ->middleware(['erp.permission:admin.manage']);
            Route::get('product-attributes', [ProductAttributeController::class, 'index'])
                ->middleware(['erp.permission:catalogue.view|catalogue.products.view|inventory.view|purchasing.view|pos.checkout.create|pos.terminal.view|spa.services.view|spa.services.create|spa.services.edit|spa.queue.view|spa.appointments.view|centrix_as_mobile.products_card.view|catalogue.products.create|catalogue.products.edit|centrix_as_mobile.products_card.create|centrix_as_mobile.products_card.edit']);
            Route::get('products/group-counts', [ProductController::class, 'groupCounts'])
                ->middleware(['erp.permission:catalogue.view|catalogue.products.view|inventory.view|purchasing.view|pos.checkout.create|pos.terminal.view']);
            Route::get('products/generate-code', [ProductController::class, 'generateCode'])
                ->middleware(['erp.permission:products.manage|catalogue.products.create|spa.services.create|spa.services.edit|centrix_as_mobile.products_card.create']);
            Route::get('product-styles/options', [ProductStyleController::class, 'options'])
                ->middleware(['erp.permission:catalogue.view|catalogue.products.view|inventory.view|purchasing.view|pos.checkout.create|pos.terminal.view|products.manage']);
            Route::get('product-styles', [ProductStyleController::class, 'index'])
                ->middleware(['erp.permission:catalogue.view|catalogue.products.view|inventory.view|purchasing.view|pos.checkout.create|pos.terminal.view|products.manage']);
            Route::post('product-styles', [ProductStyleController::class, 'store'])
                ->middleware(['erp.permission:products.manage|catalogue.products.create']);
            Route::get('product-styles/{styleCode}', [ProductStyleController::class, 'show'])
                ->where('styleCode', '[A-Za-z0-9\-_]+')
                ->middleware(['erp.permission:catalogue.view|catalogue.products.view|inventory.view|purchasing.view|pos.checkout.create|pos.terminal.view|products.manage']);
            Route::get('product-styles/{styleCode}/sizes', [ProductStyleController::class, 'sizes'])
                ->where('styleCode', '[A-Za-z0-9\-_]+')
                ->middleware(['erp.permission:catalogue.view|catalogue.products.view|inventory.view|purchasing.view|pos.checkout.create|pos.terminal.view|products.manage']);
            Route::post('product-styles/{styleCode}/sizes', [ProductStyleController::class, 'addSize'])
                ->where('styleCode', '[A-Za-z0-9\-_]+')
                ->middleware(['erp.permission:products.manage|catalogue.products.edit']);
            Route::put('product-styles/{styleCode}', [ProductStyleController::class, 'update'])
                ->where('styleCode', '[A-Za-z0-9\-_]+')
                ->middleware(['erp.permission:products.manage|catalogue.products.edit']);
            Route::delete('product-styles/{styleCode}', [ProductStyleController::class, 'destroy'])
                ->where('styleCode', '[A-Za-z0-9\-_]+')
                ->middleware(['erp.permission:products.manage|catalogue.products.delete']);
            Route::post('products/assign-unassigned-branch', [BranchStockTransferController::class, 'assignUnassignedProducts'])
                ->middleware(['erp.permission:products.manage']);
            Route::post('products/import-batch', [ProductImportController::class, 'store'])
                ->middleware(['erp.permission:products.manage']);
            Route::post('retail-package-settings/import-batch', [RetailPackageImportController::class, 'store'])
                ->middleware(['erp.permission:products.manage']);
            Route::post('products/{product}/restore', [ProductController::class, 'restore'])
                ->middleware(['erp.permission:products.manage']);
            Route::get('products/{product}/image/file', [ProductController::class, 'imageFile'])
                ->middleware(['erp.permission:catalogue.view|inventory.view|purchasing.view|pos.checkout.create|pos.terminal.view|hotel_bar_pos.terminal.view']);
            Route::post('products/{product}/image', [ProductController::class, 'uploadImage'])
                ->middleware(['erp.permission:products.manage|catalogue.products.edit']);
            Route::post('products/{product}/image/from-url', [ProductController::class, 'importImageFromUrl'])
                ->middleware(['erp.permission:products.manage|catalogue.products.edit']);
            Route::delete('products/{product}/image', [ProductController::class, 'deleteImage'])
                ->middleware(['erp.permission:products.manage|catalogue.products.edit']);
            Route::apiResource('products', ProductController::class)
                ->middlewareFor(['index', 'show'], ['erp.permission:catalogue.view|catalogue.products.view|inventory.view|purchasing.view|pos.checkout.create|pos.terminal.view|spa.services.view|spa.services.create|spa.services.edit|spa.queue.view|spa.appointments.view|centrix_as_mobile.products_card.view'])
                ->middlewareFor(['store'], ['erp.permission:products.manage|catalogue.products.create|spa.services.create|spa.services.edit|centrix_as_mobile.products_card.create'])
                ->middlewareFor(['update'], ['erp.permission:products.manage|catalogue.products.edit|spa.services.edit|centrix_as_mobile.products_card.edit'])
                ->middlewareFor(['destroy'], ['erp.permission:products.manage|catalogue.products.delete|spa.services.edit|centrix_as_mobile.products_card.delete']);
            Route::post('products/{productCode}/serialized-stock/reconcile', [SerializedInventoryController::class, 'reconcile'])
                ->middleware('erp.permission:products.manage');
            Route::apiResource('retail-package-settings', RetailPackageSettingController::class)
                ->middlewareFor(['index', 'show'], ['erp.permission:catalogue.view|inventory.view|pos.checkout.create|pos.terminal.view'])
                ->middlewareFor(['store', 'update', 'destroy'], ['erp.permission:products.manage']);
            Route::apiResource('price-history', PriceHistoryController::class)
                ->middleware('erp.permission:catalogue.view');
            Route::apiResource('current-stock', CurrentStockController::class)
                ->only(['index', 'show'])
                ->middleware('erp.permission:inventory.view');
            Route::apiResource('inventory-transactions', InventoryTransactionController::class)
                ->middleware('erp.permission:inventory.view');
            Route::get('inventory/serialized-units', [SerializedInventoryController::class, 'index'])
                ->middleware('erp.permission:inventory.view|sales.create|pos.checkout.create|centrix_as_mobile.app.access');
            Route::apiResource('damages', DamageController::class)
                ->middlewareFor(['index', 'show'], ['erp.permission:inventory.view'])
                ->middlewareFor(['store', 'update', 'destroy'], ['erp.permission:inventory.manage|inventory.damages.create']);
            Route::apiResource('stock-receipts', StockReceiptController::class)
                ->middlewareFor(['index', 'show'], ['erp.permission:inventory.view|inventory.receipts.view'])
                ->middlewareFor(['store', 'update', 'destroy'], ['erp.permission:inventory.manage|inventory.receipts.create']);
            Route::get('inventory/expiring-batches', [ExpiringBatchController::class, 'index'])
                ->middleware('erp.permission:inventory.view|inventory.receipts.view');
            Route::post('inventory/expiring-batches/{id}/clear', [ExpiringBatchController::class, 'clear'])
                ->middleware('erp.permission:inventory.manage|inventory.damages.create');
            Route::apiResource('supplier-returns', SupplierReturnController::class)
                ->middlewareFor(['index', 'show'], ['erp.permission:purchasing.view'])
                ->middlewareFor(['store', 'update', 'destroy'], ['erp.permission:purchasing.manage']);
            Route::get('supplier-return-documents', [SupplierReturnDocumentController::class, 'index'])
                ->middleware('erp.permission:purchasing.view');
            Route::post('supplier-return-documents', [SupplierReturnDocumentController::class, 'store'])
                ->middleware('erp.permission:purchasing.manage|purchasing.supplier_returns.create');
            Route::get('supplier-return-documents/{id}', [SupplierReturnDocumentController::class, 'show'])
                ->middleware('erp.permission:purchasing.view');
            Route::put('supplier-return-documents/{id}', [SupplierReturnDocumentController::class, 'update'])
                ->middleware('erp.permission:purchasing.manage|purchasing.supplier_returns.create');
            Route::delete('supplier-return-documents/{id}', [SupplierReturnDocumentController::class, 'destroy'])
                ->middleware('erp.permission:purchasing.manage|purchasing.supplier_returns.create');
            Route::post('supplier-return-documents/{id}/approve', [SupplierReturnDocumentController::class, 'approve'])
                ->middleware('erp.permission:purchasing.manage');
            Route::post('supplier-return-documents/{id}/reject', [SupplierReturnDocumentController::class, 'reject'])
                ->middleware('erp.permission:purchasing.manage');
            Route::get('supplier-return-documents/{id}/proof/file', [SupplierReturnDocumentController::class, 'proofFile'])
                ->middleware('erp.permission:purchasing.view|purchasing.manage');
            Route::post('supplier-credit-notes/{id}/approve', [SupplierCreditNoteController::class, 'approve'])
                ->middleware('erp.permission:purchasing.manage');
            Route::post('supplier-credit-notes/{id}/reject', [SupplierCreditNoteController::class, 'reject'])
                ->middleware('erp.permission:purchasing.manage');
            Route::apiResource('supplier-credit-notes', SupplierCreditNoteController::class)
                ->only(['index', 'show', 'store', 'destroy'])
                ->middlewareFor(['index', 'show'], ['erp.permission:purchasing.supplier_returns.view|purchasing.view'])
                ->middlewareFor(['store', 'destroy'], ['erp.permission:purchasing.manage|purchasing.supplier_returns.create']);
            Route::apiResource('stock-reservations', StockReservationController::class)
                ->middlewareFor(['index', 'show'], ['erp.permission:inventory.view'])
                ->middlewareFor(['store', 'update', 'destroy'], ['erp.permission:inventory.manage']);
            Route::apiResource('stock-take-sessions', StockTakeSessionController::class)
                ->middlewareFor(['index', 'show'], ['erp.permission:inventory.stock_take.view|inventory.view'])
                ->middlewareFor(['store', 'update', 'destroy'], ['erp.permission:inventory.stock_take.create|inventory.manage']);
            Route::apiResource('stock-take-lines', StockTakeLineController::class)
                ->middlewareFor(['index', 'show'], ['erp.permission:inventory.stock_take.view|inventory.view'])
                ->middlewareFor(['store', 'update', 'destroy'], ['erp.permission:inventory.stock_take.create|inventory.manage']);
            Route::get('lpo-mst/dashboard', [LpoMstController::class, 'dashboard'])
                ->middleware('erp.permission:purchasing.view');
            Route::post('lpo-mst/full', [LpoMstController::class, 'storeFull'])
                ->middleware('erp.permission:purchasing.manage');
            Route::put('lpo-mst/{lpoNo}/full', [LpoMstController::class, 'updateFull'])
                ->middleware('erp.permission:purchasing.manage');
            Route::post('lpo-mst/{lpoNo}/workflow', [LpoMstController::class, 'workflow'])
                ->middleware('erp.permission:purchasing.manage');
            Route::get('lpo-mst/{lpoNo}/summary', [LpoMstController::class, 'summary'])
                ->middleware('erp.permission:purchasing.view');
            Route::get('lpo-mst/{lpoNo}/pdf', [LpoMstController::class, 'pdf'])
                ->middleware('erp.permission:purchasing.view');
            Route::apiResource('lpo-mst', LpoMstController::class)
                ->middlewareFor(['index', 'show'], ['erp.permission:purchasing.view'])
                ->middlewareFor(['store', 'update', 'destroy'], ['erp.permission:purchasing.manage']);
            Route::apiResource('lpo-txn', LpoTxnController::class)
                ->middlewareFor(['index', 'show'], ['erp.permission:purchasing.view'])
                ->middlewareFor(['store', 'update', 'destroy'], ['erp.permission:purchasing.manage']);
            Route::get('lpo-attachments/{attachment}/file', [LpoAttachmentController::class, 'file'])
                ->middleware('erp.permission:purchasing.view');
            Route::apiResource('lpo-attachments', LpoAttachmentController::class)
                ->middlewareFor(['index', 'show'], ['erp.permission:purchasing.view'])
                ->middlewareFor(['store', 'destroy'], ['erp.permission:purchasing.manage']);
            Route::get('lpo-supplier-invoices/{lpo_supplier_invoice}/file', [LpoSupplierInvoiceController::class, 'file'])
                ->middleware('erp.permission:purchasing.view');
            Route::post('lpo-supplier-invoices/{lpo_supplier_invoice}/document', [LpoSupplierInvoiceController::class, 'uploadDocument'])
                ->middleware('erp.permission:purchasing.manage');
            Route::apiResource('lpo-supplier-invoices', LpoSupplierInvoiceController::class)
                ->middlewareFor(['index', 'show'], ['erp.permission:purchasing.view'])
                ->middlewareFor(['store', 'update', 'destroy'], ['erp.permission:purchasing.manage']);
            Route::apiResource('lpo-statuses', LpoStatusController::class)
                ->middleware('erp.permission:purchasing.view');
        });

        Route::middleware(['erp.module:customers_suppliers'])->group(function () {
            Route::get('supplier-payments', [SupplierPaymentController::class, 'index'])
                ->middleware('erp.permission:purchasing.view');
            Route::patch('supplier-payments/{supplier_payment}', [SupplierPaymentController::class, 'update'])
                ->middleware('erp.permission:purchasing.manage')
                ->whereNumber('supplier_payment');
            Route::post('supplier-payments/{supplier_payment}/reconcile', [SupplierPaymentController::class, 'reconcile'])
                ->middleware('erp.permission:purchasing.manage')
                ->whereNumber('supplier_payment');
            Route::delete('supplier-payments/{supplier_payment}', [SupplierPaymentController::class, 'destroy'])
                ->middleware('erp.permission:purchasing.manage')
                ->whereNumber('supplier_payment');

            // Static paths must register before {supplier}/{customer} resource routes.
            Route::get('suppliers/dashboard', [SupplierController::class, 'dashboard'])
                ->middleware('erp.permission:purchasing.view');
            Route::post('suppliers/recalculate-balances', [SupplierController::class, 'recalculateBalances'])
                ->middleware('erp.permission:purchasing.view');
            Route::post('suppliers/import-batch', [SupplierImportController::class, 'store'])
                ->middleware(['erp.permission:purchasing.manage']);
            Route::get('customers/summary', [CustomerController::class, 'summary'])
                ->middleware(['erp.permission:customers.view']);
            Route::post('customers/import-batch', [CustomerImportController::class, 'store'])
                ->middleware(['erp.permission:customers.manage']);
            Route::post('sales/import-batch', [SalesImportController::class, 'store'])
                ->middleware(['erp.permission:sales.manage']);

            Route::get('suppliers/{supplier}/summary', [SupplierController::class, 'summary'])
                ->middleware('erp.permission:purchasing.view')
                ->whereNumber('supplier');
            Route::post('suppliers/{supplier}/payments', [SupplierController::class, 'storePayment'])
                ->middleware('erp.permission:purchasing.manage')
                ->whereNumber('supplier');
            Route::apiResource('suppliers', SupplierController::class)
                ->middlewareFor(['index', 'show'], ['erp.permission:purchasing.view'])
                ->middlewareFor(['store', 'update', 'destroy'], ['erp.permission:purchasing.manage'])
                ->where(['supplier' => '[0-9]+']);

            Route::get('customers/{customer}/sales', [CustomerController::class, 'sales'])
                ->middleware('erp.permission:customers.view');
            Route::get('customers/{customer}/shop-image/file', [CustomerController::class, 'shopImageFile'])
                ->middleware('erp.permission:customers.view');
            Route::post('customers/{customer}/shop-image', [CustomerController::class, 'uploadShopImage'])
                ->middleware('erp.permission:customers.manage');
            Route::delete('customers/{customer}/shop-image', [CustomerController::class, 'deleteShopImage'])
                ->middleware('erp.permission:customers.manage');
            Route::post('customers/{customer}/discount', [CustomerController::class, 'applyBalanceDiscount'])
                ->middleware('erp.permission:customers.manage');
            Route::apiResource('customers', CustomerController::class)
                ->middlewareFor(['index', 'show'], ['erp.permission:customers.view'])
                ->middlewareFor(['store', 'update', 'destroy'], ['erp.permission:customers.manage']);
            Route::apiResource('routes', RouteModelController::class)
                ->middlewareFor(['index', 'show'], ['erp.permission:fulfillment.view|admin.view|sales.view|mobile_sales.routes.view|fulfillment.routes.view|reports.view'])
                ->middlewareFor(['store', 'update', 'destroy'], ['erp.permission:fulfillment.routes.create|fulfillment.routes.edit|fulfillment.routes.delete|fulfillment.manage|sales.manage']);
            Route::post('routes/import-batch', [RouteImportController::class, 'store'])
                ->middleware(['erp.permission:fulfillment.routes.create|fulfillment.manage|sales.manage']);
        });

        Route::middleware(['erp.module:sales.backend'])->group(function () {
            Route::apiResource('vouchers', VoucherController::class)
                ->middlewareFor(['index', 'show'], ['erp.permission:sales.view'])
                ->middlewareFor(['store', 'update', 'destroy'], ['erp.permission:sales.manage']);
            Route::apiResource('loyalty-cards', LoyaltyCardController::class)
                ->middlewareFor(['index', 'show'], ['erp.permission:sales.view'])
                ->middlewareFor(['store', 'update', 'destroy'], ['erp.permission:sales.manage']);
            Route::get('sales/mobile-loading-sheets', [MobileLoadingSheetController::class, 'index'])
                ->middleware('erp.permission:sales.view');
            Route::get('sales/mobile-loading-sheets/detail', [MobileLoadingSheetController::class, 'show'])
                ->middleware('erp.permission:sales.view');
            Route::get('sales/mobile-picking-sheets', [MobilePickingSheetController::class, 'index'])
                ->middleware('erp.permission:sales.view');
            Route::get('sales/mobile-picking-sheets/detail', [MobilePickingSheetController::class, 'show'])
                ->middleware('erp.permission:sales.view');
            Route::get('sales/mobile-field-attendance', [MobileFieldAttendanceController::class, 'index'])
                ->middleware('erp.permission:sales.view');
            Route::get('sales/mobile-field-attendance/{sessionId}/sign-in-photo/file', [MobileFieldAttendanceController::class, 'signInPhotoFile'])
                ->middleware('erp.permission:sales.view|hr.attendance.view|hr.view');
            Route::get('sales/mobile-field-attendance/{sessionId}/sign-out-photo/file', [MobileFieldAttendanceController::class, 'signOutPhotoFile'])
                ->middleware('erp.permission:sales.view|hr.attendance.view|hr.view');
            Route::get('sales/mobile-field-attendance/{sessionId}', [MobileFieldAttendanceController::class, 'show'])
                ->middleware('erp.permission:sales.view');
            Route::patch('sales/mobile-field-attendance/{sessionId}', [MobileFieldAttendanceController::class, 'update'])
                ->middleware('erp.permission:sales.manage');
            Route::post('sales/mobile-field-attendance/{sessionId}/reopen', [MobileFieldAttendanceController::class, 'reopen'])
                ->middleware('erp.permission:sales.manage');
            Route::apiResource('sale-items', SaleItemController::class)
                ->middleware('erp.permission:sales.view');
            Route::apiResource('temporary-carts', TemporaryCartController::class)
                ->middleware('erp.permission:sales.view');
            Route::apiResource('cart-lines', CartLineController::class)
                ->middleware('erp.permission:sales.view');
            Route::apiResource('returns', ReturnRecordController::class)
                ->middlewareFor(['index', 'show'], ['erp.permission:sales.view'])
                ->middlewareFor(['store', 'update', 'destroy'], ['erp.permission:sales.manage']);
            Route::get('sales/mobile-orders/pending-returns', [MobileOrdersQuickActionsController::class, 'pendingReturns'])
                ->middleware('erp.permission:sales.view|sales.manage');
            Route::get('sales/mobile-orders/performed-returns', [MobileOrdersQuickActionsController::class, 'performedReturns'])
                ->middleware('erp.permission:sales.view|sales.manage');
            Route::post('sales/mobile-orders/approve-returns', [MobileOrdersQuickActionsController::class, 'approveReturns'])
                ->middleware('erp.permission:sales.manage');
            Route::post('sales/mobile-orders/reject-returns', [MobileOrdersQuickActionsController::class, 'rejectReturns'])
                ->middleware('erp.permission:sales.manage');
            Route::get('sales/mobile-orders/pending-expenses', [MobileOrdersQuickActionsController::class, 'pendingExpenses'])
                ->middleware('erp.permission:sales.view|sales.manage');
            Route::get('sales/mobile-orders/performed-expenses', [MobileOrdersQuickActionsController::class, 'performedExpenses'])
                ->middleware('erp.permission:sales.view|sales.manage');
            Route::post('sales/mobile-orders/approve-expenses', [MobileOrdersQuickActionsController::class, 'approveExpenses'])
                ->middleware('erp.permission:sales.manage');
            Route::post('sales/mobile-orders/reject-expenses', [MobileOrdersQuickActionsController::class, 'rejectExpenses'])
                ->middleware('erp.permission:sales.manage');
            Route::post('sales/mobile-orders/mark-paid', [MobileOrdersQuickActionsController::class, 'markPaid'])
                ->middleware('erp.permission:sales.manage');
            Route::get('sales/{saleId}/return-lines', [CustomerReturnController::class, 'saleLines'])
                ->middleware('erp.permission:sales.view');
            Route::post('credit-notes/{id}/approve', [CreditNoteController::class, 'approve'])
                ->middleware('erp.permission:sales.manage');
            Route::post('credit-notes/{id}/reject', [CreditNoteController::class, 'reject'])
                ->middleware('erp.permission:sales.manage');
            Route::apiResource('credit-notes', CreditNoteController::class)
                ->only(['index', 'show', 'store', 'destroy'])
                ->middlewareFor(['index', 'show'], ['erp.permission:sales.view'])
                ->middlewareFor(['store', 'destroy'], ['erp.permission:sales.manage']);
            Route::post('customer-returns/{id}/approve', [CustomerReturnController::class, 'approve'])
                ->middleware('erp.permission:sales.manage');
            Route::post('customer-returns/{id}/retry-kra', [CustomerReturnController::class, 'retryKra'])
                ->middleware('erp.permission:sales.manage');
            Route::post('customer-returns/{id}/reject', [CustomerReturnController::class, 'reject'])
                ->middleware('erp.permission:sales.manage');
            Route::get('customer-returns/{id}/proof/file', [CustomerReturnController::class, 'proofFile'])
                ->middleware('erp.permission:sales.view|sales.manage');
            Route::apiResource('customer-returns', CustomerReturnController::class)
                ->middlewareFor(['index', 'show'], ['erp.permission:sales.view'])
                ->middlewareFor(['store', 'update', 'destroy'], ['erp.permission:sales.manage']);
        });

        // After specific sales/* routes above so names like mobile-loading-sheets are not
        // captured by sales/{sale}. Allow sales.pos so external POS can list held parks.
        Route::middleware([
            'erp.module:sales.backend,sales.pos,sales.mobile',
            'erp.permission:inventory.view|inventory.manage|reports.stock_transfers.view|sales.create|pos.checkout.create|centrix_as_mobile.app.access|intermediary_stock.intermediaries_card.view|intermediary_stock.my_intermediary_sales_card.view',
        ])->prefix('sales/rep-stock-allocations')->group(function () {
            Route::get('/', [SalesRepStockAllocationController::class, 'index']);
            Route::get('intermediaries', [SalesRepStockAllocationController::class, 'intermediaries']);
            Route::get('settlement-summary', [IntermediarySettlementController::class, 'summary']);
            Route::get('statement', [IntermediarySettlementController::class, 'statement']);
            Route::get('remittances', [IntermediarySettlementController::class, 'remittances']);
            Route::post('remittances', [IntermediarySettlementController::class, 'recordRemittance'])
                ->middleware('erp.permission:inventory.manage|intermediary_stock.intermediaries_card.edit');
            Route::get('balances', [SalesRepStockAllocationController::class, 'balances']);
            Route::get('pos-balances', [SalesRepStockAllocationController::class, 'posBalances']);
            Route::get('movements', [SalesRepStockAllocationController::class, 'movements']);
            Route::get('serialized-movements', [SalesRepStockAllocationController::class, 'serializedMovements']);
            Route::get('serialized-export', [SerializedInventoryController::class, 'exportAllocatedToRep']);
            Route::post('/', [SalesRepStockAllocationController::class, 'store'])
                ->middleware('erp.permission:inventory.manage|intermediary_stock.intermediaries_card.create');
            Route::post('transfer', [SalesRepStockAllocationController::class, 'transfer'])
                ->middleware('erp.permission:inventory.manage|intermediary_stock.intermediaries_card.edit');
            Route::get('serialized', [SerializedInventoryController::class, 'index'])
                ->middleware('erp.permission:inventory.manage|intermediary_stock.intermediaries_card.view|intermediary_stock.my_intermediary_sales_card.view');
            Route::post('serialized', [SerializedInventoryController::class, 'transferToRep'])
                ->middleware('erp.permission:inventory.manage|intermediary_stock.intermediaries_card.create');
            Route::post('serialized-release', [SerializedInventoryController::class, 'releaseFromRep'])
                ->middleware('erp.permission:inventory.manage|intermediary_stock.intermediaries_card.edit');
            Route::post('{allocationId}/release', [SalesRepStockAllocationController::class, 'release'])
                ->middleware('erp.permission:inventory.manage|intermediary_stock.intermediaries_card.edit');
        });

        Route::get('sales/delivery-orders', [\App\Http\Controllers\Api\V1\Operations\DeliveryOrderController::class, 'index'])
            ->middleware('erp.permission:sales.create|sales.orders.view|sales.manage|pos.checkout.create|pos.terminal.view|pos.till_management.create|centrix_as_mobile.deliveries_card.view');
        Route::post('sales/delivery-orders/{saleId}/process', [\App\Http\Controllers\Api\V1\Operations\DeliveryOrderController::class, 'process'])
            ->middleware('erp.permission:sales.create|pos.checkout.create|pos.terminal.view|pos.till_management.create|centrix_as_mobile.deliveries_card.edit');

        Route::middleware(['erp.module:sales.backend,sales.pos,hospitality.bar_pos'])->group(function () {
            Route::apiResource('sales', SaleController::class)
                ->middlewareFor(
                    ['index', 'show'],
                    ['erp.permission:sales.view|pos.checkout.create|pos.terminal.view|pos.till_management.create|centrix_as_mobile.app.access|hotel_bar_pos.terminal.view|hotel_bar_pos.checks.view'],
                )
                ->middlewareFor(['store', 'update', 'destroy'], ['erp.permission:sales.view|sales.manage'])
                ->whereNumber('sale');
        });

        Route::middleware(['erp.module:payments,accounting'])->group(function () {
            Route::apiResource('sale-payments', SalePaymentController::class)
                ->middlewareFor(['index', 'show'], ['erp.permission:payments.view|sales.view'])
                ->middlewareFor(['store', 'update', 'destroy'], ['erp.permission:payments.manage']);
            Route::apiResource('customer-invoices', CustomerInvoiceController::class)
                ->middlewareFor(['index', 'show'], ['erp.permission:payments.view|accounting.view'])
                ->middlewareFor(['store', 'update', 'destroy'], ['erp.permission:payments.manage|accounting.manage']);
            Route::apiResource('customer-invoice-payments', CustomerInvoicePaymentController::class)
                ->middlewareFor(['index', 'show'], ['erp.permission:payments.view|accounting.view'])
                ->middlewareFor(['store', 'update', 'destroy'], ['erp.permission:payments.manage|accounting.manage']);
        });
        Route::post('customers/{customer}/payments', [CustomerController::class, 'storePayment'])
            ->middleware([
                'erp.module:payments,accounting,sales',
                'erp.permission:payments.manage|accounting.manage|sales.collect_payment.create',
            ]);
        Route::get('customers/{customer}/account-credit', [CustomerController::class, 'accountCredit'])
            ->middleware('erp.permission:customers.view|sales.collect_payment.create|payments.manage|centrix_as_mobile.app.access');

        // Expenses are used by Accounting and by Hotel/Bar / AS shop (till + outlet costs)
        // even when the full Accounting application is off.
        Route::middleware([
            'erp.module:accounting,hospitality.backend,hospitality.bar_pos,sales.backend,sales.mobile',
        ])->group(function () {
            Route::apiResource('expense-groups', ExpenseGroupController::class)
                ->middlewareFor([
                    'index',
                    'show',
                ], [
                    'erp.permission:accounting.view|reports.view|hospitality.reports.view|hospitality.dashboard.view|pos.end_of_day.view|pos.till_management.view|sales.create|centrix_as_mobile.app.access',
                ])
                ->middlewareFor(['store', 'update', 'destroy'], [
                    'erp.permission:accounting.manage|hospitality.settings.edit|pos.till_management.create|pos.till_management.edit|sales.create|centrix_as_mobile.app.access',
                ]);
            Route::get('expenses/summary', [ExpenseController::class, 'summary'])
                ->middleware([
                    'erp.permission:accounting.view|reports.view|hospitality.reports.view|hospitality.dashboard.view|pos.end_of_day.view|pos.till_management.view|sales.create|centrix_as_mobile.app.access',
                ]);
            Route::apiResource('expenses', ExpenseController::class)
                ->middlewareFor([
                    'index',
                    'show',
                ], [
                    'erp.permission:accounting.view|reports.view|hospitality.reports.view|hospitality.dashboard.view|pos.end_of_day.view|pos.till_management.view|sales.create|centrix_as_mobile.app.access',
                ])
                ->middlewareFor(['store', 'update', 'destroy'], [
                    'erp.permission:accounting.manage|hospitality.settings.edit|pos.till_management.create|pos.till_management.edit|sales.create|centrix_as_mobile.app.access',
                ]);
        });

        Route::middleware(['erp.module:investors'])->prefix('investors')->group(function () {
            Route::get('/', [InvestorController::class, 'index'])
                ->middleware('erp.permission:investors.investors.view');
            Route::post('/', [InvestorController::class, 'store'])
                ->middleware('erp.permission:investors.investors.create|investors.investors.edit');
            Route::get('{id}', [InvestorController::class, 'show'])
                ->middleware('erp.permission:investors.investors.view')
                ->whereNumber('id');
            Route::patch('{id}', [InvestorController::class, 'update'])
                ->middleware('erp.permission:investors.investors.edit')
                ->whereNumber('id');
            Route::delete('{id}', [InvestorController::class, 'destroy'])
                ->middleware('erp.permission:investors.investors.delete|investors.investors.edit')
                ->whereNumber('id');
            Route::post('{id}/contributions', [InvestorController::class, 'storeContribution'])
                ->middleware('erp.permission:investors.investors.create|investors.investors.edit')
                ->whereNumber('id');
            Route::post('{id}/contributions/{contributionId}/link', [InvestorController::class, 'linkContribution'])
                ->middleware('erp.permission:investors.investors.edit')
                ->whereNumber(['id', 'contributionId']);
            Route::post('{id}/contributions/{contributionId}/allocate', [InvestorController::class, 'allocateProducts'])
                ->middleware('erp.permission:investors.investors.edit')
                ->whereNumber(['id', 'contributionId']);
            Route::post('{id}/spends', [InvestorController::class, 'storeSpend'])
                ->middleware('erp.permission:investors.investors.edit')
                ->whereNumber('id');
            Route::get('{id}/reports/sales', [InvestorController::class, 'salesReport'])
                ->middleware('erp.permission:investors.reports.view|investors.investors.view')
                ->whereNumber('id');
            Route::get('{id}/reports/stock', [InvestorController::class, 'stockReport'])
                ->middleware('erp.permission:investors.reports.view|investors.investors.view')
                ->whereNumber('id');
            Route::get('{id}/reports/money-flow', [InvestorController::class, 'moneyFlowReport'])
                ->middleware('erp.permission:investors.reports.view|investors.investors.view')
                ->whereNumber('id');
        });

        Route::middleware(['erp.module:centrix_payments'])->prefix('centrix-payments')->group(function () {
            Route::get('dashboard', [CentrixPaymentsDashboardController::class, 'show'])
                ->middleware('erp.permission:centrix_payments.dashboard.view');
            Route::get('payment-accounts', [CentrixPaymentAccountController::class, 'index'])
                ->middleware('erp.permission:centrix_payments.accounts.view');
            Route::post('payment-accounts', [CentrixPaymentAccountController::class, 'store'])
                ->middleware('erp.permission:centrix_payments.accounts.create|centrix_payments.accounts.edit');
            Route::post('payment-accounts/sync', [CentrixPaymentAccountController::class, 'sync'])
                ->middleware('erp.permission:centrix_payments.accounts.edit|centrix_payments.mpesa.manage');
            Route::get('payment-accounts/{id}', [CentrixPaymentAccountController::class, 'show'])
                ->middleware('erp.permission:centrix_payments.accounts.view')
                ->whereNumber('id');
            Route::patch('payment-accounts/{id}', [CentrixPaymentAccountController::class, 'update'])
                ->middleware('erp.permission:centrix_payments.accounts.edit')
                ->whereNumber('id');
            Route::delete('payment-accounts/{id}', [CentrixPaymentAccountController::class, 'destroy'])
                ->middleware('erp.permission:centrix_payments.accounts.delete|centrix_payments.accounts.edit')
                ->whereNumber('id');
            Route::post('payment-accounts/{id}/test', [CentrixPaymentAccountController::class, 'testConnection'])
                ->middleware('erp.permission:centrix_payments.accounts.edit|centrix_payments.mpesa.manage')
                ->whereNumber('id');
            Route::get('transactions', [CentrixPaymentTransactionController::class, 'index'])
                ->middleware('erp.permission:centrix_payments.transactions.view');
        });

        // Accounting — read vs manage
        Route::middleware('erp.module:accounting')->group(function () {
            Route::apiResource('chart-of-accounts', ChartOfAccountController::class)
                ->middlewareFor(['index', 'show'], ['erp.permission:accounting.view'])
                ->middlewareFor(['store', 'update', 'destroy'], ['erp.permission:accounting.manage']);
            Route::apiResource('journal-entries', JournalEntryController::class)
                ->except(['store'])
                ->middlewareFor(['index', 'show'], ['erp.permission:accounting.view'])
                ->middlewareFor(['update', 'destroy'], ['erp.permission:accounting.manage']);
            Route::apiResource('journal-entry-lines', JournalEntryLineController::class)
                ->only(['index', 'show'])
                ->middleware('erp.permission:accounting.view');
        });
        Route::middleware(['erp.module:hr_payroll,spa'])->group(function () {
            Route::apiResource('departments', DepartmentController::class)
                ->middlewareFor(['index', 'show'], ['erp.permission:hr.view'])
                ->middlewareFor(['store', 'update', 'destroy'], ['erp.permission:hr.manage']);
            Route::get('employees/{employee}/photo/file', [EmployeeController::class, 'photoFile'])
                ->middleware('erp.permission:hr.view');
            Route::post('employees/{employee}/photo', [EmployeeController::class, 'uploadPhoto'])
                ->middleware('erp.permission:hr.manage');
            Route::delete('employees/{employee}/photo', [EmployeeController::class, 'deletePhoto'])
                ->middleware('erp.permission:hr.manage');
            Route::get('employees/{employee}/payroll-lines', [EmployeeController::class, 'payrollLines'])
                ->middleware('erp.permission:hr.view');
            Route::get('organization-kpis', [OrganizationKpiController::class, 'index'])
                ->middleware('erp.permission:hr.kpis.view');
            Route::post('organization-kpis', [OrganizationKpiController::class, 'store'])
                ->middleware('erp.permission:hr.kpis.create');
            Route::get('organization-kpis/{organizationKpi}', [OrganizationKpiController::class, 'show'])
                ->middleware('erp.permission:hr.kpis.view');
            Route::put('organization-kpis/{organizationKpi}', [OrganizationKpiController::class, 'update'])
                ->middleware('erp.permission:hr.kpis.edit');
            Route::delete('organization-kpis/{organizationKpi}', [OrganizationKpiController::class, 'destroy'])
                ->middleware('erp.permission:hr.kpis.delete');
            Route::get('organization-kpis/{organizationKpi}/achievement', [OrganizationKpiController::class, 'achievement'])
                ->middleware('erp.permission:hr.kpis.view');
            Route::post('organization-kpis/{organizationKpi}/assign', [OrganizationKpiController::class, 'assign'])
                ->middleware('erp.permission:hr.kpis.edit');
            Route::get('employees/{employee}/kpis', [EmployeeKpiController::class, 'summary'])
                ->middleware('erp.permission:hr.view');
            Route::post('employees/{employee}/kpis', [EmployeeKpiController::class, 'store'])
                ->middleware('erp.permission:hr.manage');
            Route::put('employees/{employee}/kpis/{kpi}', [EmployeeKpiController::class, 'update'])
                ->middleware('erp.permission:hr.manage');
            Route::delete('employees/{employee}/kpis/{kpi}', [EmployeeKpiController::class, 'destroy'])
                ->middleware('erp.permission:hr.manage');
            Route::get('employees/{employee}/bank-accounts', [EmployeeBankAccountController::class, 'index'])
                ->middleware('erp.permission:hr.view');
            Route::post('employees/{employee}/bank-accounts', [EmployeeBankAccountController::class, 'store'])
                ->middleware('erp.permission:hr.manage');
            Route::put('employees/{employee}/bank-accounts/{bankAccount}', [EmployeeBankAccountController::class, 'update'])
                ->middleware('erp.permission:hr.manage');
            Route::delete('employees/{employee}/bank-accounts/{bankAccount}', [EmployeeBankAccountController::class, 'destroy'])
                ->middleware('erp.permission:hr.manage');
            Route::get('employees/{employee}/emergency-contacts', [EmployeeEmergencyContactController::class, 'index'])
                ->middleware('erp.permission:hr.view');
            Route::post('employees/{employee}/emergency-contacts', [EmployeeEmergencyContactController::class, 'store'])
                ->middleware('erp.permission:hr.manage');
            Route::put('employees/{employee}/emergency-contacts/{contact}', [EmployeeEmergencyContactController::class, 'update'])
                ->middleware('erp.permission:hr.manage');
            Route::delete('employees/{employee}/emergency-contacts/{contact}', [EmployeeEmergencyContactController::class, 'destroy'])
                ->middleware('erp.permission:hr.manage');
            Route::get('employees/{employee}/next-of-kin', [EmployeeNextOfKinController::class, 'show'])
                ->middleware('erp.permission:hr.view');
            Route::put('employees/{employee}/next-of-kin', [EmployeeNextOfKinController::class, 'upsert'])
                ->middleware('erp.permission:hr.manage');
            Route::delete('employees/{employee}/next-of-kin', [EmployeeNextOfKinController::class, 'destroy'])
                ->middleware('erp.permission:hr.manage');
            Route::get('employees/{employee}/documents', [EmployeeDocumentController::class, 'index'])
                ->middleware('erp.permission:hr.view');
            Route::post('employees/{employee}/documents', [EmployeeDocumentController::class, 'store'])
                ->middleware('erp.permission:hr.manage');
            Route::get('employees/{employee}/documents/{document}/file', [EmployeeDocumentController::class, 'file'])
                ->middleware('erp.permission:hr.view');
            Route::get('employees/{employee}/documents/{document}', [EmployeeDocumentController::class, 'show'])
                ->middleware('erp.permission:hr.view');
            Route::put('employees/{employee}/documents/{document}', [EmployeeDocumentController::class, 'update'])
                ->middleware('erp.permission:hr.manage');
            Route::delete('employees/{employee}/documents/{document}', [EmployeeDocumentController::class, 'destroy'])
                ->middleware('erp.permission:hr.manage');
            Route::get('employees/summary', [EmployeeController::class, 'summary'])
                ->middleware(['erp.permission:hr.view']);
            Route::post('employees/import-batch', [EmployeeImportController::class, 'store'])
                ->middleware(['erp.permission:hr.manage']);
            Route::apiResource('employees', EmployeeController::class)
                ->middlewareFor(['index', 'show'], ['erp.permission:hr.view'])
                ->middlewareFor(['store', 'update', 'destroy'], ['erp.permission:hr.manage']);
            Route::apiResource('positions', PositionController::class)
                ->middlewareFor(['index', 'show'], ['erp.permission:hr.view'])
                ->middlewareFor(['store', 'update', 'destroy'], ['erp.permission:hr.manage']);
            Route::apiResource('work-shifts', WorkShiftController::class)
                ->middlewareFor(['index', 'show'], ['erp.permission:hr.view'])
                ->middlewareFor(['store', 'update', 'destroy'], ['erp.permission:hr.manage']);
            Route::get('organization-leave-settings', [OrganizationLeaveSettingsController::class, 'show'])
                ->middleware('erp.permission:hr.view');
            Route::put('organization-leave-settings', [OrganizationLeaveSettingsController::class, 'update'])
                ->middleware('erp.permission:hr.manage');
            Route::get('employee-leave-balances', [EmployeeLeaveBalanceController::class, 'index'])
                ->middleware('erp.permission:hr.view');
            Route::post('employee-leave-balances/allocate-off-days', [EmployeeLeaveBalanceController::class, 'allocateOffDays'])
                ->middleware('erp.permission:hr.manage');
            Route::put('employees/{employee}/leave-balances', [EmployeeLeaveBalanceController::class, 'update'])
                ->middleware('erp.permission:hr.manage');
            Route::get('employees/{employee}/leave-balances', [EmployeeLeaveDayController::class, 'balances'])
                ->middleware('erp.permission:hr.view');
            Route::get('employee-leave-days/calculate', [EmployeeLeaveDayController::class, 'calculate'])
                ->middleware('erp.permission:hr.view');
            Route::post('employee-leave-days/{id}/approve', [EmployeeLeaveDayController::class, 'approve'])
                ->middleware('erp.permission:hr.leave.approve');
            Route::post('employee-leave-days/{id}/reject', [EmployeeLeaveDayController::class, 'reject'])
                ->middleware('erp.permission:hr.leave.approve');
            Route::apiResource('employee-leave-days', EmployeeLeaveDayController::class)
                ->middlewareFor(['index', 'show'], ['erp.permission:hr.view'])
                ->middlewareFor(['store', 'update', 'destroy'], ['erp.permission:hr.manage']);
            Route::post('attendance-clock-devices/{id}/agent-package', [AttendanceClockDeviceController::class, 'issueAgentPackage'])
                ->middleware('erp.permission:admin.attendance_clock.create|admin.attendance_clock.edit|hr.manage');
            Route::prefix('attendance-clock-devices/{id}/hikvision')->middleware('erp.permission:admin.attendance_clock.view|admin.attendance_clock.create|admin.attendance_clock.edit|admin.attendance_clock.delete|hr.manage')->group(function () {
                Route::post('test-connection', [HikvisionDeviceController::class, 'testConnection']);
                Route::post('test/live-punch', [HikvisionDeviceController::class, 'pollLivePunch']);
                Route::get('overview', [HikvisionDeviceController::class, 'overview']);
                Route::get('capabilities', [HikvisionDeviceController::class, 'capabilities']);
                Route::post('users/search', [HikvisionDeviceController::class, 'searchUsers']);
                Route::post('users', [HikvisionDeviceController::class, 'createUser']);
                Route::put('users', [HikvisionDeviceController::class, 'updateUser']);
                Route::delete('users', [HikvisionDeviceController::class, 'deleteUsers']);
                Route::post('cards/search', [HikvisionDeviceController::class, 'searchCards']);
                Route::post('cards', [HikvisionDeviceController::class, 'createCard']);
                Route::put('cards', [HikvisionDeviceController::class, 'updateCard']);
                Route::delete('cards', [HikvisionDeviceController::class, 'deleteCard']);
                Route::get('fingerprints/capabilities', [HikvisionDeviceController::class, 'fingerprintCapabilities']);
                Route::post('fingerprints/search', [HikvisionDeviceController::class, 'searchFingerprints']);
                Route::delete('fingerprints', [HikvisionDeviceController::class, 'deleteFingerprint']);
                Route::post('events/search', [HikvisionDeviceController::class, 'searchEvents']);
                Route::get('events/stored', [HikvisionDeviceController::class, 'storedEvents']);
                Route::post('sync/employees-to-device', [HikvisionDeviceController::class, 'syncEmployeesToDevice']);
                Route::get('sync/employees-from-device', [HikvisionDeviceController::class, 'syncEmployeesFromDevice']);
                Route::post('sync/employees/map', [HikvisionDeviceController::class, 'mapEmployee']);
                Route::post('sync/employees/auto-map', [HikvisionDeviceController::class, 'autoMapEmployees']);
                Route::post('sync/attendance', [HikvisionDeviceController::class, 'syncAttendance']);
                Route::post('sync/reprocess-pending', [HikvisionDeviceController::class, 'reprocessPendingAttendance']);
                Route::get('agent/status', [HikvisionDeviceController::class, 'agentStatus']);
                Route::get('agent/commands/pending', [HikvisionDeviceController::class, 'pullAgentCommands']);
                Route::post('agent/heartbeat', [HikvisionDeviceController::class, 'agentHeartbeat']);
                Route::post('agent/commands/{commandId}/result', [HikvisionDeviceController::class, 'submitAgentCommandResult']);
                Route::post('agent/ingest-events', [HikvisionDeviceController::class, 'ingestAgentEvents']);
            });
            Route::apiResource('attendance-clock-devices', AttendanceClockDeviceController::class)
                ->parameters(['attendance-clock-devices' => 'id'])
                ->middlewareFor(['index', 'show'], ['erp.permission:admin.attendance_clock.view|hr.view|hr.manage'])
                ->middlewareFor(['store', 'update', 'destroy'], ['erp.permission:admin.attendance_clock.create|admin.attendance_clock.edit|admin.attendance_clock.delete|hr.manage']);
            Route::apiResource('attendance-mobile-devices', AttendanceMobileDeviceController::class)
                ->parameters(['attendance-mobile-devices' => 'id'])
                ->middlewareFor(['index', 'show'], ['erp.permission:hr.view'])
                ->middlewareFor(['store', 'update', 'destroy'], ['erp.permission:hr.manage']);
            Route::post(
                'attendance-mobile-devices/{id}/reissue-pairing',
                [AttendanceMobileDeviceController::class, 'reissuePairing']
            )->whereNumber('id')->middleware('erp.permission:hr.manage');
            Route::apiResource('organization-holidays', OrganizationHolidayController::class)
                ->middlewareFor(['index', 'show'], ['erp.permission:hr.view'])
                ->middlewareFor(['store', 'update', 'destroy'], ['erp.permission:hr.manage']);
            Route::post('attendance/sync-from-devices', [AttendanceMissedPunchesController::class, 'syncFromDevices'])
                ->middleware('erp.permission:hr.attendance.view|hr.attendance.create|hr.manage|hr.view|admin.manage');
            Route::post('attendance/missed-punches/auto-map', [AttendanceMissedPunchesController::class, 'autoMap'])
                ->middleware('erp.permission:hr.manage|admin.manage');
            Route::post('attendance/missed-punches/events/{event}/apply', [AttendanceMissedPunchesController::class, 'applyEvent'])
                ->middleware('erp.permission:hr.manage|admin.manage');
            Route::post('attendance/missed-punches/{session}/clock-out', [AttendanceMissedPunchesController::class, 'closeClockOut'])
                ->middleware('erp.permission:hr.manage|admin.manage');
            Route::patch('attendance/clock-sessions/{session}', [AttendanceClockController::class, 'updateSession'])
                ->middleware('erp.permission:hr.manage|admin.manage');
            Route::post('attendance/clock-sessions/day-times', [AttendanceClockController::class, 'syncDayPunchTimes'])
                ->middleware('erp.permission:hr.manage|admin.manage');
            Route::post('attendance/duplicate-punches/dismiss', [AttendanceMissedPunchesController::class, 'dismissDuplicates'])
                ->middleware('erp.permission:hr.duplicate_punches.view|hr.attendance.view|hr.manage|hr.view|admin.manage');
            Route::get('employee-attendance/day-preview', [EmployeeAttendanceController::class, 'dayPreview'])
                ->middleware('erp.permission:hr.view');
            Route::post('employee-attendance/bulk', [EmployeeAttendanceController::class, 'bulkStore'])
                ->middleware('erp.permission:hr.manage');
            Route::post('employee-attendance/mark-absents', [EmployeeAttendanceController::class, 'markAbsents'])
                ->middleware('erp.permission:hr.manage');
            Route::post('employee-attendance/bulk-delete', [EmployeeAttendanceController::class, 'bulkDestroy'])
                ->middleware('erp.permission:hr.manage');
            Route::post('employee-attendance/bulk-waive-lateness', [EmployeeAttendanceController::class, 'bulkWaiveLateness'])
                ->middleware('erp.permission:hr.manage');
            Route::post('employee-attendance/{id}/waive-lateness', [EmployeeAttendanceController::class, 'waiveLateness'])
                ->middleware('erp.permission:hr.manage');
            Route::post('lateness-waiver-requests/{id}/approve', [EmployeeAttendanceController::class, 'approveWaiverRequest'])
                ->middleware('erp.permission:hr.attendance_waive.approve|hr.attendance.waive.approve|hr.manage');
            Route::post('lateness-waiver-requests/{id}/reject', [EmployeeAttendanceController::class, 'rejectWaiverRequest'])
                ->middleware('erp.permission:hr.attendance_waive.approve|hr.attendance.waive.approve|hr.manage');
            Route::apiResource('payroll-deduction-types', PayrollDeductionTypeController::class)
                ->middlewareFor(['index', 'show'], ['erp.permission:hr.view'])
                ->middlewareFor(['store', 'update', 'destroy'], ['erp.permission:hr.manage']);
            Route::apiResource('employee-deductions', EmployeeDeductionController::class)
                ->middlewareFor(['index', 'show'], ['erp.permission:hr.view'])
                ->middlewareFor(['store', 'update', 'destroy'], ['erp.permission:hr.manage']);
            Route::apiResource('employee-allowances', EmployeeAllowanceController::class)
                ->middlewareFor(['index', 'show'], ['erp.permission:hr.view'])
                ->middlewareFor(['store', 'update', 'destroy'], ['erp.permission:hr.manage']);
            Route::post('employee-overtime/{id}/approve', [EmployeeOvertimeController::class, 'approve'])
                ->middleware('erp.permission:hr.pending_overtime.approve|hr.manage');
            Route::post('employee-overtime/{id}/deny', [EmployeeOvertimeController::class, 'deny'])
                ->middleware('erp.permission:hr.pending_overtime.approve|hr.manage');
            Route::apiResource('employee-overtime', EmployeeOvertimeController::class)
                ->middlewareFor(['index', 'show'], ['erp.permission:hr.overtime.view|hr.pending_overtime.view|hr.view'])
                ->middlewareFor(['store', 'update', 'destroy'], ['erp.permission:hr.manage']);
            Route::post('employee-cash-advances/{id}/approve', [EmployeeCashAdvanceController::class, 'approve'])
                ->middleware('erp.permission:hr.cash_advances.approve');
            Route::post('employee-cash-advances/{id}/reject', [EmployeeCashAdvanceController::class, 'reject'])
                ->middleware('erp.permission:hr.cash_advances.approve');
            Route::post('employee-cash-advances/{id}/mark-repaid', [EmployeeCashAdvanceController::class, 'markRepaid'])
                ->middleware('erp.permission:hr.manage|hr.cash_advances.edit|hr.cash_advances.approve');
            Route::apiResource('employee-cash-advances', EmployeeCashAdvanceController::class)
                ->middlewareFor(['index', 'show'], ['erp.permission:hr.view'])
                ->middlewareFor(['store', 'update', 'destroy'], ['erp.permission:hr.manage']);
            Route::apiResource('employee-attendance', EmployeeAttendanceController::class)
                ->middlewareFor(['index', 'show'], ['erp.permission:hr.attendance.view|hr.attendance_history.view|hr.absents.view|hr.lateness.view|hr.view'])
                ->middlewareFor(['store', 'update', 'destroy'], ['erp.permission:hr.manage']);
            Route::post('pay-periods/ensure-runnable', [PayPeriodController::class, 'ensureRunnable'])
                ->middleware('erp.permission:hr.manage|hr.payroll.run|hr.payroll.create|spa.staff.edit');
            Route::apiResource('pay-periods', PayPeriodController::class)
                ->middlewareFor(['index', 'show'], ['erp.permission:hr.view|spa.staff.view'])
                ->middlewareFor(['store', 'update', 'destroy'], ['erp.permission:hr.manage|spa.staff.edit']);
            Route::apiResource('payroll-runs', PayrollRunController::class)
                ->middlewareFor(['index', 'show'], ['erp.permission:hr.view|spa.staff.view'])
                ->middlewareFor(['store'], ['erp.permission:hr.manage|hr.payroll.create|spa.staff.edit'])
                ->middlewareFor(['update'], ['erp.permission:hr.manage|hr.payroll.edit|spa.staff.edit'])
                ->middlewareFor(['destroy'], ['erp.permission:hr.manage|hr.payroll.delete']);
            Route::apiResource('payroll-lines', PayrollLineController::class)
                ->middleware('erp.permission:hr.view|spa.staff.view');
        });

        Route::middleware(['erp.module:distribution'])->group(function () {
            Route::get('route-schedules/for-date', [RouteScheduleController::class, 'forDate'])
                ->middleware('erp.permission:fulfillment.view');
            Route::apiResource('route-schedules', RouteScheduleController::class)
                ->middlewareFor(['index', 'show', 'forDate'], ['erp.permission:fulfillment.view'])
                ->middlewareFor(['store', 'update', 'destroy'], ['erp.permission:fulfillment.manage']);

            Route::post('dispatch-trips/merge', [DispatchTripController::class, 'merge'])
                ->middleware('erp.permission:fulfillment.manage');
            Route::post('dispatch-trips/{trip}/reorder-stops', [DispatchTripController::class, 'reorderStops'])
                ->middleware('erp.permission:fulfillment.manage');
            Route::post('dispatch-trips/{trip}/assign-orders', [DispatchTripController::class, 'assignOrders'])
                ->middleware('erp.permission:fulfillment.manage');
            Route::delete('dispatch-trips/{trip}/orders/{sale}', [DispatchTripController::class, 'removeOrder'])
                ->middleware('erp.permission:fulfillment.manage');
            Route::get('dispatch-trips/{trip}/loading-list', [DispatchTripController::class, 'loadingList'])
                ->middleware('erp.permission:fulfillment.view');
            Route::get('dispatch-trips/{trip}/picking-list', [DispatchTripController::class, 'pickingList'])
                ->middleware('erp.permission:fulfillment.view');
            Route::patch('dispatch-trips/{trip}/picking-list/lines', [DispatchTripController::class, 'updatePickingListLines'])
                ->middleware('erp.permission:fulfillment.manage');
            Route::post('dispatch-trips/{trip}/picking-list/complete', [DispatchTripController::class, 'completePickingList'])
                ->middleware('erp.permission:fulfillment.manage');
            Route::get('dispatch-trips/{trip}/reconciliation', [DispatchTripController::class, 'reconciliation'])
                ->middleware('erp.permission:fulfillment.view');
            Route::post('dispatch-trips/{trip}/loading-list/lock', [DispatchTripController::class, 'lockLoadingList'])
                ->middleware('erp.permission:fulfillment.manage');
            Route::post('dispatch-trips/{trip}/start', [DispatchTripController::class, 'start'])
                ->middleware('erp.permission:fulfillment.manage');
            Route::post('dispatch-trips/{trip}/confirm-deliveries', [DispatchTripController::class, 'confirmDeliveries'])
                ->middleware('erp.permission:fulfillment.manage');
            Route::post('dispatch-trips/{trip}/complete', [DispatchTripController::class, 'complete'])
                ->middleware('erp.permission:fulfillment.manage');
            Route::post('dispatch-trips/{trip}/settle', [DispatchTripController::class, 'settle'])
                ->middleware('erp.permission:fulfillment.manage');
            Route::post('dispatch-trips/{trip}/cancel', [DispatchTripController::class, 'cancel'])
                ->middleware('erp.permission:fulfillment.trips.edit|fulfillment.trips.delete|fulfillment.manage');
            Route::apiResource('dispatch-trips', DispatchTripController::class)
                ->middlewareFor(['index', 'show'], ['erp.permission:fulfillment.view|fulfillment.trips.view'])
                ->middlewareFor(['store', 'update'], ['erp.permission:fulfillment.trips.create|fulfillment.trips.edit|fulfillment.manage'])
                ->middlewareFor(['destroy'], ['erp.permission:fulfillment.trips.delete|fulfillment.manage']);

            Route::apiResource('pod-records', PodRecordController::class)
                ->only(['index', 'show'])
                ->middleware('erp.permission:fulfillment.view');
            Route::get('pod-records/{podRecord}/photo/file', [PodRecordController::class, 'photoFile'])
                ->middleware('erp.permission:fulfillment.view');
            Route::get('pod-records/{podRecord}/signature/file', [PodRecordController::class, 'signatureFile'])
                ->middleware('erp.permission:fulfillment.view');

        });

        Route::middleware(['erp.module:distribution,sales.mobile'])->group(function () {
            Route::get('drivers/{driver}/deliveries', [DriverController::class, 'deliveries'])
                ->middleware('erp.permission:fulfillment.view|fulfillment.drivers.view|sales.view');
            Route::apiResource('drivers', DriverController::class)
                ->middlewareFor(['index', 'show'], ['erp.permission:fulfillment.view|fulfillment.drivers.view|sales.view'])
                ->middlewareFor(['store', 'update', 'destroy'], ['erp.permission:fulfillment.manage|fulfillment.drivers.create|fulfillment.drivers.edit|fulfillment.drivers.delete|hr.manage|sales.manage']);
            Route::get('vehicles/{vehicle}/deliveries', [VehicleController::class, 'deliveries'])
                ->middleware('erp.permission:fulfillment.view|fulfillment.vehicles.view|sales.view');
            Route::apiResource('vehicles', VehicleController::class)
                ->middlewareFor(['index', 'show'], ['erp.permission:fulfillment.view|fulfillment.vehicles.view|sales.view'])
                ->middlewareFor(['store', 'update', 'destroy'], ['erp.permission:fulfillment.manage|fulfillment.vehicles.create|fulfillment.vehicles.edit|fulfillment.vehicles.delete|sales.manage']);
        });

        require __DIR__.'/api_operations.php';
    });
});
