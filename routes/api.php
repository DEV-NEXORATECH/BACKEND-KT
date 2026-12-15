<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\MenuController;
use App\Http\Controllers\RbacController;
use App\Http\Controllers\RoleMenuController;
use Illuminate\Support\Facades\Route;

use App\Http\Controllers\Api\Accounting\JournalController;
use App\Http\Controllers\Api\Accounting\AccountingDashboardController;
use App\Http\Controllers\Api\Accounting\GeneralLedgerController;
use App\Http\Controllers\Api\Accounting\RecurringJournalController;
use App\Http\Controllers\Api\Accounting\PrepaidExpenseController;
use App\Http\Controllers\Api\Budget\BudgetMonitoringController;
use App\Http\Controllers\Api\Budget\BudgetReallocationController;
use App\Http\Controllers\Api\Procurement\PurchaseRequestController;
use App\Http\Controllers\Api\Procurement\ProcurementFulfillmentController;
use App\Http\Controllers\Api\Procurement\AdvancedProcurementController;
use App\Http\Controllers\Api\Procurement\SupplierContractNotificationController;
use App\Http\Controllers\Api\Procurement\ContractController;
use App\Http\Controllers\Api\Procurement\ProcurementWaiverController;
use App\Http\Controllers\Api\Finance\AccountsPayableController;
use App\Http\Controllers\Api\Finance\AccountsReceivableController;
use App\Http\Controllers\Api\Finance\TaxTransactionController;
use App\Http\Controllers\Api\Expense\ExpenseRequestController;
use App\Http\Controllers\Api\Timesheet\TimesheetEntryController;
use App\Http\Controllers\Api\Asset\FixedAssetController;
use App\Http\Controllers\Api\ReportsDashboardController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\AiMonitoringController;
use App\Http\Controllers\Api\ProfileController;
use App\Http\Controllers\Api\SystemSettingsController;
use App\Http\Controllers\Api\CustomReportController;
use App\Http\Controllers\Api\AutomationController;
use App\Http\Controllers\Api\SavedReportController;
use App\Http\Controllers\Api\ApprovalCenterController;
use App\Http\Controllers\Api\AttachmentController;
use App\Http\Controllers\Api\ProjectAssignmentController;
use App\Http\Controllers\Api\UserSecurityController;

// Master Controllers
use App\Http\Controllers\Api\Master\OrganizationController;
use App\Http\Controllers\Api\Master\OfficeLocationController;
use App\Http\Controllers\Api\Master\DepartmentController;
use App\Http\Controllers\Api\Master\CostCenterController;
use App\Http\Controllers\Api\Master\CurrencyController;
use App\Http\Controllers\Api\Master\ExchangeRateController;
use App\Http\Controllers\Api\Master\FiscalYearController;
use App\Http\Controllers\Api\Master\AccountingPeriodController;
use App\Http\Controllers\Api\Master\ChartOfAccountController;
use App\Http\Controllers\Api\Master\HolidayCalendarController;
use App\Http\Controllers\Api\Master\AccountCategoryController;
use App\Http\Controllers\Api\Master\TaxController;
use App\Http\Controllers\Api\Master\CustomerController;
use App\Http\Controllers\Api\Master\BankAccountController;
use App\Http\Controllers\Api\Master\PettyCashController;
use App\Http\Controllers\Api\Master\PaymentMethodController;
use App\Http\Controllers\Api\Master\ProcurementOptionController;
use App\Http\Controllers\Api\Master\FundingSourceController;
use App\Http\Controllers\Api\Master\DonorController;
use App\Http\Controllers\Api\Master\DonorTypeController;
use App\Http\Controllers\Api\Master\GrantAgreementController;
use App\Http\Controllers\Api\Master\ProgramController;
use App\Http\Controllers\Api\Master\ProjectController;
use App\Http\Controllers\Api\Master\ActivityController;
use App\Http\Controllers\Api\Master\BeneficiaryPartnerController;
use App\Http\Controllers\Api\Master\ReportingDimensionController;
use App\Http\Controllers\Api\Master\ReportingCategoryController;
use App\Http\Controllers\Api\Master\UnitOfMeasureController;
use App\Http\Controllers\Api\Master\BudgetCategoryController;
use App\Http\Controllers\Api\Master\BudgetLineController;
use App\Http\Controllers\Api\Master\ExpenseClassController;
use App\Http\Controllers\Api\Master\EmployeeController;
use App\Http\Controllers\Api\Master\VendorController;
use App\Http\Controllers\Api\Master\ExpenseCategoryController;
use App\Http\Controllers\Api\Master\DocumentTypeController;
use App\Http\Controllers\Api\Master\AssetCategoryController;
use App\Http\Controllers\Api\Master\ApprovalMatrixController;
use App\Http\Controllers\Api\Master\VendorCategoryController;
use App\Http\Controllers\Api\Master\ProcurementCategoryController;
use App\Http\Controllers\Api\Master\ProcurementItemController;
use App\Http\Controllers\Api\Master\PositionController;
use App\Http\Controllers\Api\Master\ProjectLogframeController;
use App\Http\Controllers\Api\Master\ProjectWorkplanController;
use App\Http\Controllers\Api\Master\IntegratedDonorGrantController;
use App\Http\Controllers\Api\Master\GrantReportingDeadlineController;
use App\Http\Controllers\Api\Master\GrantDisbursementRequestController;
use App\Http\Controllers\Api\Master\OrganizationStructureController;
use App\Http\Controllers\Api\Master\MembershipDueController;

Route::get('/health', function () {
    $healthy = true;
    try {
        \Illuminate\Support\Facades\DB::connection()->getPdo();
    } catch (\Throwable $e) {
        $healthy = false;
        report($e);
    }

    return response()->json([
        'status' => $healthy ? 'healthy' : 'unhealthy',
        'timestamp' => now()->toIso8601String(),
    ], $healthy ? 200 : 503);
});

Route::post('/login', [AuthController::class, 'login'])->name('login');

Route::options('/{any}', function () {
    return response()->noContent();
})->where('any', '.*');

Route::middleware('auth:sanctum')->group(function () {
    Route::get('/me', [AuthController::class, 'me']);
    Route::get('/me/profile', [ProfileController::class, 'show']);
    Route::put('/me/profile', [ProfileController::class, 'update']);
    Route::put('/me/password', [ProfileController::class, 'changePassword']);
    Route::get('/users', [UserSecurityController::class, 'users'])->middleware('permission:user.manage');
    Route::get('/users/roles', [UserSecurityController::class, 'roles'])->middleware('permission:user.manage');
    Route::post('/users', [UserSecurityController::class, 'store'])->middleware('permission:user.manage');
    Route::put('/users/{user}/classification', [UserSecurityController::class, 'updateClassification'])->middleware('permission:user.manage');
    Route::post('/users/{user}/profile', [UserSecurityController::class, 'updateProfile'])->middleware('permission:user.manage');
    Route::get('/me/sessions', [UserSecurityController::class, 'sessions']);
    Route::delete('/me/sessions/{tokenId}', [UserSecurityController::class, 'revokeSession']);
    Route::get('/users/{user}/sessions', [UserSecurityController::class, 'sessions'])->middleware('permission:user.manage');
    Route::delete('/users/{user}/sessions/{tokenId}', [UserSecurityController::class, 'revokeSession'])->middleware('permission:user.manage');
    Route::put('/users/{user}/password', [UserSecurityController::class, 'resetPassword'])->middleware('permission:user.manage');
    Route::post('/users/{user}/password/generate', [UserSecurityController::class, 'generatePassword'])->middleware('permission:user.manage');
    Route::put('/users/{user}/active', [UserSecurityController::class, 'setActive'])->middleware('permission:user.manage');
    Route::get('/v1/settings', [SystemSettingsController::class, 'show'])->middleware('permission:settings.manage');
    Route::put('/v1/settings', [SystemSettingsController::class, 'update'])->middleware('permission:settings.manage');
    Route::get('/rbac/me', [RbacController::class, 'me']);
    Route::get('/menus', [MenuController::class, 'index'])->middleware('permission:master-menu.view');
    Route::apiResource('/menus', MenuController::class)->except(['show'])->middleware('permission:master-menu.manage');
    Route::get('/roles', [RoleMenuController::class, 'options'])->middleware('permission:master-data.view');
    Route::get('/permissions', [RoleMenuController::class, 'permissionOptions'])->middleware('permission:role-access.view');
    Route::get('/roles/menus', [RoleMenuController::class, 'index'])->middleware('permission:role-access.view');
    Route::put('/roles/{role}/menus', [RoleMenuController::class, 'sync'])->middleware('permission:role-access.manage');
    Route::put('/roles/{role}/permissions', [RoleMenuController::class, 'syncPermissions'])->middleware('permission:role-access.manage');
    Route::get('/audit-logs', [AuditLogController::class, 'index'])->middleware('permission:audit.view');
    Route::post('/logout', [AuthController::class, 'logout']);

    Route::get('/v1/dashboard/overview', [ReportsDashboardController::class, 'dashboard'])->middleware('permission:dashboard.view');
    Route::get('/v1/reports/summary', [ReportsDashboardController::class, 'reports'])->middleware('permission:reports.view');
    // Dedicated report dashboards. They reuse the governed report services so every
    // page has a stable API contract while respecting the same filters and scope.
    Route::get('/v1/reports/financial', [ReportsDashboardController::class, 'reports'])->middleware('permission:reports.view');
    Route::get('/v1/reports/budget', [ReportsDashboardController::class, 'reports'])->middleware('permission:reports.view');
    Route::get('/v1/reports/project', [ReportsDashboardController::class, 'reports'])->middleware('permission:reports.view');
    Route::get('/v1/reports/procurement', [ReportsDashboardController::class, 'procurementDashboard'])->middleware('permission:reports.view');
    Route::get('/v1/reports/procurement/audit-chain/{supplierInvoice}', [ReportsDashboardController::class, 'procurementAuditChain'])->middleware('permission:reports.view');
    Route::get('/v1/reports/management', [ReportsDashboardController::class, 'reports'])->middleware('permission:reports.view');
    Route::get('/v1/reports/balance-sheet', [ReportsDashboardController::class, 'balanceSheet'])->middleware('permission:reports.view');
    Route::get('/v1/reports/aging', [ReportsDashboardController::class, 'aging'])->middleware('permission:reports.view');
    Route::get('/v1/reports/cash-bank', [ReportsDashboardController::class, 'cashBankReport'])->middleware('permission:reports.view');
    Route::get('/v1/reports/drilldown', [ReportsDashboardController::class, 'drilldown'])->middleware('permission:reports.view');
    Route::get('/v1/reports/export/{report}/{format}', [ReportsDashboardController::class, 'exportStandard'])->middleware('permission:reports.export');
    Route::get('/v1/reports/{report}/pdf', [ReportsDashboardController::class, 'exportPdf'])->middleware('permission:reports.export');
    Route::get('/v1/reports/fx-adjustments', [ReportsDashboardController::class, 'fxAdjustments'])->middleware('permission:reports.view');
    Route::get('/v1/reports/forecast', [ReportsDashboardController::class, 'forecast'])->middleware('permission:reports.view');
    Route::get('/v1/reports/forecast/rules', [ReportsDashboardController::class, 'forecastRules'])->middleware('permission:reports.view');
    Route::put('/v1/reports/forecast/rules', [ReportsDashboardController::class, 'storeForecastRules'])->middleware('permission:reports.manage');
    Route::get('/v1/reports/forecast/entries', [ReportsDashboardController::class, 'forecastEntries'])->middleware('permission:reports.view');
    Route::post('/v1/reports/forecast/entries', [ReportsDashboardController::class, 'storeForecastEntry'])->middleware('permission:reports.manage');
    Route::get('/v1/reports/custom/options', [CustomReportController::class, 'options'])->middleware('permission:reports.view');
    Route::post('/v1/reports/custom', [CustomReportController::class, 'build'])->middleware('permission:reports.view');
    Route::post('/v1/reports/custom/export', [CustomReportController::class, 'export'])->middleware('permission:reports.export');
    Route::get('/v1/reports/custom/saved', [SavedReportController::class, 'index'])->middleware('permission:reports.view');
    Route::post('/v1/reports/custom/saved', [SavedReportController::class, 'store'])->middleware('permission:reports.manage');
    Route::delete('/v1/reports/custom/saved/{savedReport}', [SavedReportController::class, 'destroy'])->middleware('permission:reports.manage');
    Route::post('/v1/automation/run', [AutomationController::class, 'run'])->middleware('permission:reports.manage');
    Route::get('/v1/donors/dashboard', [ReportsDashboardController::class, 'donorDashboard'])->middleware('permission:reports.view');
    Route::get('/v1/reports/donor-grant', [ReportsDashboardController::class, 'donorDashboard'])->middleware('permission:reports.view');
    Route::get('/v1/reports/grant-reporting', [ReportsDashboardController::class, 'grantReporting'])->middleware('permission:reports.view');
    Route::get('/v1/reports/tax', [TaxTransactionController::class, 'report'])->middleware('permission:tax.view');
    Route::get('/v1/project-assignments', [ProjectAssignmentController::class, 'index'])->middleware('permission:master-data.view');
    Route::get('/v1/project-assignment-users', [ProjectAssignmentController::class, 'users'])->middleware('permission:master-data.view');
    Route::post('/v1/project-assignments', [ProjectAssignmentController::class, 'store'])->middleware('permission:master-data.manage');
    Route::delete('/v1/project-assignments/{projectAssignment}', [ProjectAssignmentController::class, 'destroy'])->middleware('permission:master-data.manage');

    Route::prefix('v1/approval-center')->group(function () {
        Route::get('/history/{module}/{id}', [ApprovalCenterController::class, 'history']);
        Route::get('/pending', [ApprovalCenterController::class, 'pending'])->middleware('approval-center');
        Route::get('/my-submissions', [ApprovalCenterController::class, 'mySubmissions']);
        Route::post('/batch-action', [ApprovalCenterController::class, 'batchAction'])->middleware('approval-center');
        Route::post('/return-for-revision', [ApprovalCenterController::class, 'returnForRevision'])->middleware('approval-center');
    });

    Route::prefix('v1/attachments')->group(function () {
        Route::post('/upload', [AttachmentController::class, 'upload']);
        Route::get('/{module}/{id}/{index}', [AttachmentController::class, 'download']);
    });

    Route::prefix('v1/notifications')->group(function () {
        Route::get('/', [NotificationController::class, 'index']);
        Route::get('/unread-count', [NotificationController::class, 'unreadCount']);
        Route::post('/{notification}/read', [NotificationController::class, 'markAsRead']);
        Route::post('/read-all', [NotificationController::class, 'markAllAsRead']);
        Route::delete('/{notification}', [NotificationController::class, 'destroy']);
    });

    Route::get('/v1/ai-monitoring', [AiMonitoringController::class, 'index']);

    Route::prefix('v1/accounting')->group(function () {
        Route::get('prepaid-expenses', [PrepaidExpenseController::class, 'index'])->middleware('permission:accounting.prepaid.view');
        Route::get('prepaid-expenses/options', [PrepaidExpenseController::class, 'options'])->middleware('permission:accounting.prepaid.view');
        Route::post('prepaid-expenses', [PrepaidExpenseController::class, 'store'])->middleware('permission:accounting.prepaid.create');
        Route::put('prepaid-expenses/{prepaidExpense}', [PrepaidExpenseController::class, 'update'])->middleware('permission:accounting.prepaid.update');
        Route::delete('prepaid-expenses/{prepaidExpense}', [PrepaidExpenseController::class, 'destroy'])->middleware('permission:accounting.prepaid.delete');
        Route::get('prepaid-expenses/{prepaidExpense}/schedule', [PrepaidExpenseController::class, 'schedule'])->middleware('permission:accounting.prepaid.view');
        Route::post('prepaid-expenses/{prepaidExpense}/recognize', [PrepaidExpenseController::class, 'recognize'])->middleware('permission:accounting.prepaid.update');
        Route::post('prepaid-expenses/{prepaidExpense}/amortize', [PrepaidExpenseController::class, 'amortize'])->middleware('permission:accounting.prepaid.update');
        Route::get('dashboard', [AccountingDashboardController::class, 'index'])->middleware('permission:accounting.view');
        Route::get('general-ledger', [GeneralLedgerController::class, 'index'])->middleware('permission:accounting.view');
        Route::post('recurring-journals/{recurringJournal}/generate', [RecurringJournalController::class, 'generate'])
            ->middleware('permission:accounting.journal.create');
        Route::apiResource('recurring-journals', RecurringJournalController::class)
            ->only(['index', 'store', 'update', 'destroy'])
            ->middleware('permission:accounting.journal.create');
        Route::get('journals', [JournalController::class, 'index'])->middleware('permission:accounting.journal.view');
        Route::post('journals', [JournalController::class, 'store'])->middleware('permission:accounting.journal.create');
        Route::post('journals/import', [JournalController::class, 'import'])->middleware('permission:accounting.journal.create');
        Route::get('journals/{journal}', [JournalController::class, 'show'])->middleware('permission:accounting.journal.view');
        Route::put('journals/{journal}', [JournalController::class, 'update'])->middleware('permission:accounting.journal.update');
        Route::delete('journals/{journal}', [JournalController::class, 'destroy'])->middleware('permission:accounting.journal.delete');
        Route::post('journals/{journal}/submit', [JournalController::class, 'submit'])->middleware('permission:accounting.journal.submit');
        Route::post('journals/{journal}/review', [JournalController::class, 'review'])->middleware('permission:accounting.journal.review');
        Route::post('journals/{journal}/post', [JournalController::class, 'post'])->middleware('permission:accounting.journal.post');
        Route::post('journals/{journal}/post-to-ap', [JournalController::class, 'postToAp'])->middleware('permission:accounting.journal.post');
        Route::post('journals/{journal}/post-to-ar', [JournalController::class, 'postToAr'])->middleware('permission:accounting.journal.post');
        Route::post('journals/{journal}/reverse', [JournalController::class, 'reverse'])->middleware('permission:accounting.journal.reverse');
    });

    Route::prefix('v1/budget')->group(function () {
        Route::get('monitoring', [BudgetMonitoringController::class, 'index'])->middleware('permission:budget.view');
        Route::get('monitoring/bva', [BudgetMonitoringController::class, 'bva'])->middleware('permission:budget.view');
        Route::post('validate', [BudgetMonitoringController::class, 'validateBudget'])->middleware('permission:budget.validate');
        Route::get('reallocations', [BudgetReallocationController::class, 'index'])->middleware('permission:budget.view');
        Route::post('reallocations', [BudgetReallocationController::class, 'store'])->middleware('permission:budget.update');
        Route::post('reallocations/{budgetReallocation}/submit', [BudgetReallocationController::class, 'submit'])->middleware('permission:budget.update');
        Route::post('reallocations/{budgetReallocation}/approve', [BudgetReallocationController::class, 'approve'])->middleware('permission:budget.approve');
    });

    Route::prefix('v1/procurement')->group(function () {
        Route::post('vendors/quick', [ProcurementFulfillmentController::class, 'quickVendor'])->middleware('permission:procurement.pr.create');
        Route::get('processes/options', [ProcurementFulfillmentController::class, 'processOptions'])->middleware('permission:procurement.po.view');
        Route::get('workflow-review', [ProcurementFulfillmentController::class, 'workflowReview'])->middleware('permission:procurement.po.view');
        Route::get('goods-receipts', [ProcurementFulfillmentController::class, 'goodsReceipts'])->middleware('permission:procurement.grn.view');
        Route::get('goods-receipts/{goodsReceipt}', [ProcurementFulfillmentController::class, 'showGoodsReceipt'])->middleware('permission:procurement.grn.view');
        Route::put('goods-receipts/{goodsReceipt}', [ProcurementFulfillmentController::class, 'updateGoodsReceipt'])->middleware('permission:procurement.grn.create');
        Route::post('goods-receipts/{goodsReceipt}/cancel', [ProcurementFulfillmentController::class, 'cancelGoodsReceipt'])->middleware('permission:procurement.grn.create');
        Route::get('supplier-invoices', [ProcurementFulfillmentController::class, 'supplierInvoices'])->middleware('permission:procurement.invoice.view');
        Route::get('supplier-invoices/{supplierInvoice}', [ProcurementFulfillmentController::class, 'showSupplierInvoice'])->middleware('permission:procurement.invoice.view');
        Route::put('supplier-invoices/{supplierInvoice}', [ProcurementFulfillmentController::class, 'updateSupplierInvoice'])->middleware('permission:procurement.invoice.create');
        Route::post('supplier-invoices/{supplierInvoice}/cancel', [ProcurementFulfillmentController::class, 'cancelSupplierInvoice'])->middleware('permission:procurement.invoice.create');
        Route::get('purchase-requests', [PurchaseRequestController::class, 'index'])->middleware('permission:procurement.pr.view');
        Route::post('purchase-requests', [PurchaseRequestController::class, 'store'])->middleware('permission:procurement.pr.create');
        Route::get('purchase-requests/{purchaseRequest}', [PurchaseRequestController::class, 'show'])->middleware('permission:procurement.pr.view');
        Route::get('purchase-requests/{purchaseRequest}/pdf', [PurchaseRequestController::class, 'pdf'])->middleware('permission:procurement.pr.view');
        Route::put('purchase-requests/{purchaseRequest}', [PurchaseRequestController::class, 'update'])->middleware('permission:procurement.pr.update');
        Route::delete('purchase-requests/{purchaseRequest}', [PurchaseRequestController::class, 'destroy'])->middleware('permission:procurement.pr.delete');
        Route::post('purchase-requests/{purchaseRequest}/submit', [PurchaseRequestController::class, 'submit'])->middleware('permission:procurement.pr.submit');
        // The approval workflow assignment is the source of truth for the
        // current approver. The controller/workflow still rejects users who
        // are not assigned to the active approval stage.
        Route::post('purchase-requests/{purchaseRequest}/approve', [PurchaseRequestController::class, 'approve']);
        Route::post('purchase-requests/{purchaseRequest}/reject', [PurchaseRequestController::class, 'reject']);
        Route::post('purchase-requests/{purchaseRequest}/cancel', [PurchaseRequestController::class, 'cancel'])->middleware('permission:procurement.pr.update');
        Route::get('purchase-orders', [ProcurementFulfillmentController::class, 'purchaseOrders'])->middleware('permission:procurement.po.view');
        Route::get('purchase-orders/{purchaseOrder}', [ProcurementFulfillmentController::class, 'showPurchaseOrder'])->middleware('permission:procurement.po.view');
        Route::put('purchase-orders/{purchaseOrder}', [ProcurementFulfillmentController::class, 'updatePurchaseOrder'])->middleware('permission:procurement.po.create');
        Route::post('purchase-orders/{purchaseOrder}/cancel', [ProcurementFulfillmentController::class, 'cancelPurchaseOrder'])->middleware('permission:procurement.po.approve');
        Route::post('purchase-requests/{purchaseRequest}/purchase-orders', [ProcurementFulfillmentController::class, 'createPoFromPr'])->middleware('permission:procurement.po.create');
        Route::post('purchase-orders/{purchaseOrder}/submit', [ProcurementFulfillmentController::class, 'submitPo'])->middleware('permission:procurement.po.create');
        // Workflow-assigned approvers may approve their active PO stage without broad procurement.po.approve; controller enforces permission when unmanaged.
        Route::post('purchase-orders/{purchaseOrder}/approve', [ProcurementFulfillmentController::class, 'approvePo']);
        Route::get('purchase-orders/{purchaseOrder}/amendments', [ProcurementFulfillmentController::class, 'amendments'])->middleware('permission:procurement.po.view');
        Route::post('purchase-orders/{purchaseOrder}/amendments', [ProcurementFulfillmentController::class, 'createAmendment'])->middleware('permission:procurement.po.create');
        Route::post('po-amendments/{poAmendment}/approve', [ProcurementFulfillmentController::class, 'approveAmendment'])->middleware('permission:procurement.po.approve');
        Route::post('purchase-orders/{purchaseOrder}/vendor-evaluations', [ProcurementFulfillmentController::class, 'evaluateVendor'])->middleware('permission:procurement.po.approve');
        Route::post('purchase-orders/{purchaseOrder}/goods-receipts', [ProcurementFulfillmentController::class, 'createGrn'])->middleware('permission:procurement.grn.create');
        Route::post('contracts/{contract}/goods-receipts', [ProcurementFulfillmentController::class, 'createGrnForContract'])->middleware('permission:procurement.grn.create');
        Route::post('purchase-orders/{purchaseOrder}/supplier-invoices', [ProcurementFulfillmentController::class, 'createInvoice'])->middleware('permission:procurement.invoice.create');
        Route::post('contracts/{contract}/supplier-invoices', [ProcurementFulfillmentController::class, 'createInvoiceForContract'])->middleware('permission:procurement.invoice.create');
        Route::post('direct-invoices', [ProcurementFulfillmentController::class, 'createStandaloneDirectInvoice'])->middleware('permission:procurement.invoice.create');
        Route::post('purchase-requests/{purchaseRequest}/direct-invoice', [ProcurementFulfillmentController::class, 'createDirectInvoice'])->middleware('permission:procurement.invoice.create');
        Route::get('rfqs', [AdvancedProcurementController::class, 'rfqs'])->middleware('permission:procurement.rfq.view');
        Route::get('rfqs/{rfq}', [AdvancedProcurementController::class, 'showRfq'])->middleware('permission:procurement.rfq.view');
        // Allow CBA viewers, assigned panelists, or active workflow-assigned CBA approvers; controller enforces scope.
        Route::get('cba', [AdvancedProcurementController::class, 'cbas']);
        Route::get('cba/{cba}', [AdvancedProcurementController::class, 'showCba']);
        Route::post('purchase-requests/{purchaseRequest}/rfqs', [AdvancedProcurementController::class, 'createRfq'])->middleware('permission:procurement.rfq.create');
        Route::post('rfqs/{rfq}/quotations', [AdvancedProcurementController::class, 'submitQuotation'])->middleware('permission:procurement.rfq.create');
        Route::post('rfqs/{rfq}/close', [AdvancedProcurementController::class, 'closeRfq'])->middleware('permission:procurement.rfq.create');
        Route::post('rfqs/{rfq}/cancel', [AdvancedProcurementController::class, 'cancelRfq'])->middleware('permission:procurement.rfq.create');
        Route::post('rfqs/{rfq}/cba', [AdvancedProcurementController::class, 'createCba'])->middleware('permission:procurement.cba.create');
        Route::post('purchase-requests/{purchaseRequest}/cba', [AdvancedProcurementController::class, 'createCbaFromPurchaseRequest'])->middleware('permission:procurement.cba.create');
        Route::post('cba/{cba}/quotations', [AdvancedProcurementController::class, 'submitCbaQuotation'])->middleware('permission:procurement.cba.create');
        Route::put('cba/{cba}/panelists', [AdvancedProcurementController::class, 'updatePanelistAssignments'])->middleware('permission:procurement.cba.create');
        Route::put('cba/{cba}/panelist-scores', [AdvancedProcurementController::class, 'savePanelistScores']);
        Route::post('cba/{cba}/finalize', [AdvancedProcurementController::class, 'finalizeCba'])->middleware('permission:procurement.cba.create');
        Route::post('cba/{cba}/submit', [AdvancedProcurementController::class, 'submitCba'])->middleware('permission:procurement.cba.create');
        Route::post('cba/{cba}/approve', [AdvancedProcurementController::class, 'approveCba']);
        Route::post('cba/{cba}/reject', [AdvancedProcurementController::class, 'rejectCba']);
        Route::post('cba/{cba}/rfqs', [AdvancedProcurementController::class, 'createRfqFromCba'])->middleware('permission:procurement.rfq.create');
        Route::post('cba/{cba}/purchase-orders', [AdvancedProcurementController::class, 'createPoFromCba'])->middleware('permission:procurement.po.create');
        Route::post('rfqs/{rfq}/purchase-orders', [AdvancedProcurementController::class, 'createPoFromRfq'])->middleware('permission:procurement.po.create');
        Route::get('scns', [SupplierContractNotificationController::class, 'index'])->middleware('permission:procurement.pr.view');
        Route::get('scns/{supplierContractNotification}', [SupplierContractNotificationController::class, 'show'])->middleware('permission:procurement.pr.view');
        Route::put('scns/{supplierContractNotification}', [SupplierContractNotificationController::class, 'update'])->middleware('permission:procurement.pr.create');
        Route::post('scns', [SupplierContractNotificationController::class, 'store'])->middleware('permission:procurement.pr.create');
        Route::post('scns/{supplierContractNotification}/submit', [SupplierContractNotificationController::class, 'submit'])->middleware('permission:procurement.pr.create');
        Route::post('scns/{supplierContractNotification}/issue', [SupplierContractNotificationController::class, 'issue']);
        Route::post('scns/{supplierContractNotification}/cancel', [SupplierContractNotificationController::class, 'cancel'])->middleware('permission:procurement.pr.approve');

        // Contracts
        Route::get('contracts', [ContractController::class, 'index'])->middleware('permission:procurement.po.view');
        Route::post('contracts', [ContractController::class, 'store'])->middleware('permission:procurement.po.create');
        Route::get('contracts/{contract}', [ContractController::class, 'show'])->middleware('permission:procurement.po.view');
        Route::put('contracts/{contract}', [ContractController::class, 'update'])->middleware('permission:procurement.po.create');
        Route::delete('contracts/{contract}', [ContractController::class, 'destroy'])->middleware('permission:procurement.po.create');
        Route::post('contracts/{contract}/activate', [ContractController::class, 'activate'])->middleware('permission:procurement.po.approve');
        Route::post('contracts/{contract}/submit', [ContractController::class, 'submit'])->middleware('permission:procurement.po.create');
        Route::post('contracts/{contract}/approve', [ContractController::class, 'approve']);
        Route::post('contracts/{contract}/ongoing', [ContractController::class, 'ongoing'])->middleware('permission:procurement.po.approve');
        Route::post('contracts/{contract}/completed', [ContractController::class, 'completed'])->middleware('permission:procurement.po.approve');
        Route::post('contracts/{contract}/terminate', [ContractController::class, 'terminate'])->middleware('permission:procurement.po.approve');

        // Waivers
        Route::get('waivers', [ProcurementWaiverController::class, 'index'])->middleware('permission:procurement.pr.view');
        Route::post('waivers', [ProcurementWaiverController::class, 'store'])->middleware('permission:procurement.pr.create');
        Route::get('waivers/{waiver}', [ProcurementWaiverController::class, 'show'])->middleware('permission:procurement.pr.view');
        Route::put('waivers/{waiver}', [ProcurementWaiverController::class, 'update'])->middleware('permission:procurement.pr.create');
        Route::delete('waivers/{waiver}', [ProcurementWaiverController::class, 'destroy'])->middleware('permission:procurement.pr.delete');
        Route::post('waivers/{waiver}/approve', [ProcurementWaiverController::class, 'approve']);
        Route::post('waivers/{waiver}/reject', [ProcurementWaiverController::class, 'reject']);
    });

    Route::prefix('v1/finance')->group(function () {
        Route::get('ap/invoices', [AccountsPayableController::class, 'invoices'])->middleware('permission:ap.view');
        Route::post('ap/invoices', [AccountsPayableController::class, 'createInvoice'])->middleware('permission:ap.post');
        Route::post('ap/invoices/import', [AccountsPayableController::class, 'importInvoices'])->middleware('permission:ap.post');
        Route::put('ap/invoices/{supplierInvoice}', [AccountsPayableController::class, 'updateInvoice'])->middleware('permission:ap.post');
        // Procurement Officers (procurement.invoice.create) and AP Officers (ap.post) may submit a supplier invoice to AP Approval Matrix; controller enforces hasAnyPermission.
        Route::post('ap/invoices/{supplierInvoice}/submit', [AccountsPayableController::class, 'submitInvoice']);
        // Workflow-assigned approvers may approve/reject their active AP stage
        // even when their role does not carry the broad ap.post permission.
        // Controller enforces ap.post when no active AP approval stage applies.
        Route::post('ap/invoices/{supplierInvoice}/reject', [AccountsPayableController::class, 'rejectInvoice']);
        Route::post('ap/invoices/{supplierInvoice}/post', [AccountsPayableController::class, 'postInvoice']);
        Route::post('ap/invoices/{supplierInvoice}/payments', [AccountsPayableController::class, 'payInvoice'])->middleware('permission:ap.pay');
        Route::get('ar/customers', [AccountsReceivableController::class, 'customers'])->middleware('permission:ar.view');
        Route::post('ar/customers', [AccountsReceivableController::class, 'storeCustomer'])->middleware('permission:ar.create');
        Route::get('ar/invoices', [AccountsReceivableController::class, 'invoices'])->middleware('permission:ar.view');
        Route::post('ar/invoices', [AccountsReceivableController::class, 'storeInvoice'])->middleware('permission:ar.create');
        Route::post('ar/invoices/import', [AccountsReceivableController::class, 'importInvoices'])->middleware('permission:ar.create');
        Route::post('ar/invoices/{customerInvoice}/submit', [AccountsReceivableController::class, 'submitInvoice'])->middleware('permission:ar.post');
        Route::post('ar/invoices/{customerInvoice}/reject', [AccountsReceivableController::class, 'rejectInvoice'])->middleware('permission:ar.post');
        Route::post('ar/invoices/{customerInvoice}/post', [AccountsReceivableController::class, 'postInvoice'])->middleware('permission:ar.post');
        Route::post('ar/invoices/{customerInvoice}/receipts', [AccountsReceivableController::class, 'receivePayment'])->middleware('permission:ar.receive');
        Route::get('payments', [AccountsPayableController::class, 'payments'])->middleware('permission:payments.view');
        Route::get('bank-transactions', [AccountsPayableController::class, 'bankTransactions'])->middleware('permission:banking.view');
        Route::get('bank-transactions/exceptions', [AccountsPayableController::class, 'bankExceptions'])->middleware('permission:banking.view');
        Route::post('bank-transactions/import', [AccountsPayableController::class, 'importBankTransactions'])->middleware('permission:banking.manage');
        Route::post('bank-transactions/{bankTransaction}/auto-match', [AccountsPayableController::class, 'autoMatchBankTransaction'])->middleware('permission:banking.manage');
        Route::post('bank-transactions/{bankTransaction}/match', [AccountsPayableController::class, 'matchBankTransaction'])->middleware('permission:banking.manage');
        Route::post('bank-transactions/{bankTransaction}/reconcile', [AccountsPayableController::class, 'reconcileBankTransaction'])->middleware('permission:banking.manage');
        Route::post('bank-transactions/{bankTransaction}/unmatch', [AccountsPayableController::class, 'unmatchBankTransaction'])->middleware('permission:banking.manage');
    });

    Route::prefix('v1/tax')->group(function () {
        Route::get('taxes', [TaxTransactionController::class, 'taxes'])->middleware('permission:tax.view');
        Route::post('calculate', [TaxTransactionController::class, 'calculate'])->middleware('permission:tax.view');
        Route::get('transactions', [TaxTransactionController::class, 'index'])->middleware('permission:tax.view');
        Route::post('transactions', [TaxTransactionController::class, 'store'])->middleware('permission:tax.manage');
        Route::get('export/djp', [TaxTransactionController::class, 'exportDjp'])->middleware('permission:tax.manage');
        Route::post('transactions/{taxTransaction}/report', [TaxTransactionController::class, 'markReported'])->middleware('permission:tax.manage');
        Route::get('report', [TaxTransactionController::class, 'report'])->middleware('permission:tax.view');
        Route::get('calendar', [TaxTransactionController::class, 'calendar'])->middleware('permission:tax.view');
        Route::get('calendar/reminders', [TaxTransactionController::class, 'reminders'])->middleware('permission:tax.view');
        Route::post('calendar/reminders', [TaxTransactionController::class, 'toggleReminder'])->middleware('permission:tax.manage');
    });

    Route::prefix('v1/timesheets')->group(function () {
        Route::get('entries', [TimesheetEntryController::class, 'index'])->middleware('permission:timesheet.view');
        Route::post('entries', [TimesheetEntryController::class, 'store'])->middleware('permission:timesheet.create');
        Route::post('external-invoices', [TimesheetEntryController::class, 'createExternalInvoice'])->middleware('permission:timesheet.approve');
        Route::post('entries/post-labor-cost', [TimesheetEntryController::class, 'postLaborCost'])->middleware('permission:timesheet.approve');
        Route::put('entries/{timesheetEntry}', [TimesheetEntryController::class, 'update'])->middleware('permission:timesheet.update');
        Route::delete('entries/{timesheetEntry}', [TimesheetEntryController::class, 'destroy'])->middleware('permission:timesheet.update');
        Route::post('entries/{timesheetEntry}/submit', [TimesheetEntryController::class, 'submit'])->middleware('permission:timesheet.submit');
        Route::post('entries/{timesheetEntry}/approve', [TimesheetEntryController::class, 'approve'])->middleware('permission:timesheet.approve');
        Route::post('entries/{timesheetEntry}/reject', [TimesheetEntryController::class, 'reject'])->middleware('permission:timesheet.approve');
    });

    Route::prefix('v1/assets')->group(function () {
        Route::get('fixed-assets', [FixedAssetController::class, 'index'])->middleware('permission:asset.view');
        Route::get('fixed-assets/export', [FixedAssetController::class, 'export'])->middleware('permission:asset.view');
        Route::post('fixed-assets', [FixedAssetController::class, 'store'])->middleware('permission:asset.create');
        Route::post('fixed-assets/import', [FixedAssetController::class, 'import'])->middleware('permission:asset.create');
        Route::put('fixed-assets/{fixedAsset}', [FixedAssetController::class, 'update'])->middleware('permission:asset.create');
        Route::post('fixed-assets/bulk-depreciate', [FixedAssetController::class, 'bulkDepreciate'])->middleware('permission:asset.depreciate');
        Route::post('fixed-assets/stock-opname', [FixedAssetController::class, 'stockOpname'])->middleware('permission:asset.create');
        Route::post('fixed-assets/{fixedAsset}/submit-capitalization', [FixedAssetController::class, 'submitCapitalization'])->middleware('permission:asset.capitalize');
        Route::post('fixed-assets/{fixedAsset}/capitalize', [FixedAssetController::class, 'capitalize'])->middleware('permission:asset.capitalize');
        Route::post('fixed-assets/{fixedAsset}/depreciate', [FixedAssetController::class, 'depreciate'])->middleware('permission:asset.depreciate');
        Route::post('fixed-assets/{fixedAsset}/impair', [FixedAssetController::class, 'impair'])->middleware('permission:asset.depreciate');
        Route::post('fixed-assets/{fixedAsset}/transfer', [FixedAssetController::class, 'transfer'])->middleware('permission:asset.transfer');
        Route::post('fixed-assets/{fixedAsset}/submit-disposal', [FixedAssetController::class, 'submitDisposal'])->middleware('permission:asset.dispose');
        Route::post('fixed-assets/{fixedAsset}/dispose', [FixedAssetController::class, 'dispose'])->middleware('permission:asset.dispose');
        Route::get('fixed-assets/reconciliation', [FixedAssetController::class, 'reconciliation'])->middleware('permission:asset.view');
    });

    Route::prefix('v1/expenses')->group(function () {
        Route::get('payment-types', [ExpenseRequestController::class, 'paymentTypes'])->middleware('permission:expense.view');
        Route::post('quick-donors', [ExpenseRequestController::class, 'quickCreateDonor'])->middleware('permission:expense.create');
        Route::get('template', [ExpenseRequestController::class, 'template'])->middleware('permission:expense.view');
        Route::post('import', [ExpenseRequestController::class, 'import'])->middleware('permission:expense.create');
        Route::get('requests/template', [ExpenseRequestController::class, 'template'])->middleware('permission:expense.view');
        Route::post('requests/import', [ExpenseRequestController::class, 'import'])->middleware('permission:expense.create');
        Route::get('dashboard', [ExpenseRequestController::class, 'dashboard'])->middleware('permission:expense.view');
        Route::get('monitoring', [ExpenseRequestController::class, 'monitoring'])->middleware('permission:expense.view');
        Route::get('requests', [ExpenseRequestController::class, 'index'])->middleware('permission:expense.view');
        Route::post('requests/approval-preview', [ExpenseRequestController::class, 'approvalPreview'])->middleware('permission:expense.create');
        Route::post('requests', [ExpenseRequestController::class, 'store'])->middleware('permission:expense.create');
        Route::get('requests/{expenseRequest}', [ExpenseRequestController::class, 'show'])->middleware('permission:expense.view');
        Route::put('requests/{expenseRequest}', [ExpenseRequestController::class, 'updateDraft'])->middleware('permission:expense.create');
        Route::delete('requests/{expenseRequest}', [ExpenseRequestController::class, 'destroy'])->middleware('permission:expense.create');
        Route::post('requests/{expenseRequest}/attachments', [ExpenseRequestController::class, 'uploadAttachment'])->middleware('permission:expense.create');
        Route::get('requests/{expenseRequest}/attachments/{index}', [ExpenseRequestController::class, 'downloadAttachment'])->middleware('permission:expense.view');
        Route::post('requests/{expenseRequest}/submit', [ExpenseRequestController::class, 'submit'])->middleware('permission:expense.submit');
        Route::post('requests/{expenseRequest}/settlement-due-date/override', [ExpenseRequestController::class, 'overrideSettlementDueDate'])->middleware('permission:expense.verify');
        Route::post('requests/{expenseRequest}/verify', [ExpenseRequestController::class, 'verify'])->middleware('permission:expense.verify');
        Route::post('requests/{expenseRequest}/acknowledge-finance', [ExpenseRequestController::class, 'acknowledgeFinance'])->middleware('permission:expense.approve');
        Route::post('requests/{expenseRequest}/return-for-revision', [ExpenseRequestController::class, 'returnForRevision'])->middleware('permission:expense.verify');
        Route::post('requests/{expenseRequest}/approve', [ExpenseRequestController::class, 'approve'])->middleware('permission:expense.approve');
        Route::post('requests/{expenseRequest}/reject', [ExpenseRequestController::class, 'reject'])->middleware('permission:expense.approve');
        Route::post('requests/{expenseRequest}/resubmit', [ExpenseRequestController::class, 'resubmit'])->middleware('permission:expense.submit');
        Route::post('requests/{expenseRequest}/post', [ExpenseRequestController::class, 'post'])->middleware('permission:expense.post');
        Route::post('requests/{expenseRequest}/pay', [ExpenseRequestController::class, 'pay'])->middleware('permission:expense.pay');
        Route::post('requests/{expenseRequest}/settle', [ExpenseRequestController::class, 'settle'])->middleware('permission:expense.submit');
        Route::post('requests/{expenseRequest}/return', [ExpenseRequestController::class, 'returnAdvance'])->middleware('permission:expense.submit');
        Route::post('requests/{expenseRequest}/reimbursement/pay', [ExpenseRequestController::class, 'payReimbursement'])->middleware('permission:expense.pay');
    });

    // -------------------------------------------------------------
    // V1 MASTER DATA ROUTES (30 Entities + Export + Toggle Status)
    // -------------------------------------------------------------
    Route::prefix('v1/master')->group(function () {
        Route::post('donor-grant-integrated', [IntegratedDonorGrantController::class, 'store'])->middleware('permission:master-data.manage');
        Route::post('donor-grant-integrated/draft', [IntegratedDonorGrantController::class, 'storeDraft'])->middleware('permission:master-data.manage');
        Route::post('donor-grant-integrated/import', [IntegratedDonorGrantController::class, 'import'])->middleware('permission:master-data.manage');
        Route::get('donor-grant-integrated/template', [IntegratedDonorGrantController::class, 'template'])->middleware('permission:master-data.view');
        Route::get('donor-grant-integrated/export', [IntegratedDonorGrantController::class, 'export'])->middleware('permission:master-data.export');
        Route::get('donor-grant-integrated/{donor}', [IntegratedDonorGrantController::class, 'show'])->middleware('permission:master-data.view');
        Route::put('donor-grant-integrated/{donor}', [IntegratedDonorGrantController::class, 'update'])->middleware('permission:master-data.manage');
        Route::delete('donor-grant-integrated/{donor}/projects/{project}', [IntegratedDonorGrantController::class, 'destroyProject'])->middleware('permission:master-data.manage');
        Route::delete('donor-grant-integrated/{donor}', [IntegratedDonorGrantController::class, 'destroy'])->middleware('permission:master-data.manage');
        Route::get('donor-grant-documents/download', [IntegratedDonorGrantController::class, 'downloadDocument'])->middleware('permission:master-data.view');
        Route::get('organization-structure', [OrganizationStructureController::class, 'index'])->middleware('permission:master-data.view');
        Route::apiResource('project-logframes', ProjectLogframeController::class)->middleware('permission:master-data');
        Route::post('project-logframes/generate-activities', [ProjectLogframeController::class, 'generateActivities'])->middleware('permission:master-data.manage');
        Route::post('project-logframes/import', [ProjectLogframeController::class, 'import'])->middleware('permission:master-data.manage');
        Route::post('project-workplans/import', [ProjectWorkplanController::class, 'import'])->middleware('permission:master-data.manage');
        Route::apiResource('project-workplans', ProjectWorkplanController::class)->middleware('permission:master-data');
        Route::get('grant-reporting-deadlines/summary', [GrantReportingDeadlineController::class, 'summary'])->middleware('permission:master-data.view');
        Route::get('grant-reporting-deadlines/calendar', [GrantReportingDeadlineController::class, 'calendar'])->middleware('permission:master-data.view');
        Route::get('grant-reporting-deadlines/download-document', [GrantReportingDeadlineController::class, 'downloadDocument'])->middleware('permission:master-data.view');
        Route::post('grant-reporting-deadlines/generate-schedule', [GrantReportingDeadlineController::class, 'generateSchedule'])->middleware('permission:master-data.manage');
        Route::post('grant-reporting-deadlines/{grantReportingDeadline}/submit', [GrantReportingDeadlineController::class, 'submitReport'])->middleware('permission:master-data.manage');
        Route::apiResource('grant-reporting-deadlines', GrantReportingDeadlineController::class)->middleware('permission:master-data');
        Route::get('grant-disbursements/baseline', [GrantDisbursementRequestController::class, 'baseline'])->middleware('permission:master-data.view');
        Route::post('grant-disbursements/{grantDisbursement}/submit', [GrantDisbursementRequestController::class, 'submit'])->middleware('permission:master-data.manage');
        Route::post('grant-disbursements/{grantDisbursement}/approve', [GrantDisbursementRequestController::class, 'approve'])->middleware('permission:master-data.manage');
        Route::post('grant-disbursements/{grantDisbursement}/receive', [GrantDisbursementRequestController::class, 'receiveFunds'])->middleware('permission:master-data.manage');
        Route::get('grant-disbursements/relations', [GrantDisbursementRequestController::class, 'relations'])->middleware('permission:master-data.view');
        Route::apiResource('grant-disbursements', GrantDisbursementRequestController::class)->middleware('permission:master-data');
        Route::get('roles', [RoleMenuController::class, 'options'])->middleware('permission:master-data.view');
        Route::get('exchange-rates/resolve', [ExchangeRateController::class, 'resolve'])->middleware('permission:master-data.view');
        Route::get('holidays', [HolidayCalendarController::class, 'index'])->middleware('permission:master-data.view');
        Route::post('holidays', [HolidayCalendarController::class, 'store'])->middleware('permission:master-data.manage');
        Route::patch('holidays/{holiday}', [HolidayCalendarController::class, 'update'])->middleware('permission:master-data.manage');
        Route::put('holidays/{holiday}', [HolidayCalendarController::class, 'update'])->middleware('permission:master-data.manage');
        Route::patch('holidays/{holiday}/toggle-status', [HolidayCalendarController::class, 'toggleStatus'])->middleware('permission:master-data.manage');
        Route::delete('holidays/{holiday}', [HolidayCalendarController::class, 'destroy'])->middleware('permission:master-data.manage');
        Route::post('bank-accounts/{bankAccount}/post-opening-balance', [BankAccountController::class, 'postOpeningBalance'])->middleware('permission:master-data.manage');
        $masterResources = [
            'organizations' => OrganizationController::class,
            'office-locations' => OfficeLocationController::class,
            'departments' => DepartmentController::class,
            'cost-centers' => CostCenterController::class,
            'currencies' => CurrencyController::class,
            'exchange-rates' => ExchangeRateController::class,
            'fiscal-years' => FiscalYearController::class,
            'accounting-periods' => AccountingPeriodController::class,
            'chart-of-accounts' => ChartOfAccountController::class,
            'account-categories' => AccountCategoryController::class,
            'taxes' => TaxController::class,
            'customers' => CustomerController::class,
            'membership-dues' => MembershipDueController::class,
            'bank-accounts' => BankAccountController::class,
            'petty-cashes' => PettyCashController::class,
            'payment-methods' => PaymentMethodController::class,
            'delivery-methods' => ProcurementOptionController::class,
            'payment-terms' => ProcurementOptionController::class,
            'funding-sources' => FundingSourceController::class,
            'donors' => DonorController::class,
            'donor-types' => DonorTypeController::class,
            'grant-agreements' => GrantAgreementController::class,
            'programs' => ProgramController::class,
            'projects' => ProjectController::class,
            'activities' => ActivityController::class,
            'beneficiary-partners' => BeneficiaryPartnerController::class,
            'reporting-dimensions' => ReportingDimensionController::class,
            'reporting-categories' => ReportingCategoryController::class,
            'unit-of-measures' => UnitOfMeasureController::class,
            'budget-categories' => BudgetCategoryController::class,
            'budget-lines' => BudgetLineController::class,
            'expense-classes' => ExpenseClassController::class,
            'employees' => EmployeeController::class,
            'positions' => PositionController::class,
            'vendors' => VendorController::class,
            'vendor-categories' => VendorCategoryController::class,
            'procurement-categories' => ProcurementCategoryController::class,
            'procurement-items' => ProcurementItemController::class,
            'expense-categories' => ExpenseCategoryController::class,
            'document-types' => DocumentTypeController::class,
            'asset-categories' => AssetCategoryController::class,
            'approval-matrices' => ApprovalMatrixController::class,
        ];
        Route::post('accounting-periods/{id}/close', [AccountingPeriodController::class, 'close'])->middleware('permission:settings.manage');
        Route::post('accounting-periods/{id}/reopen', [AccountingPeriodController::class, 'reopen'])->middleware('permission:settings.manage');
        Route::get('accounting-periods/{id}/readiness', [AccountingPeriodController::class, 'readiness'])->middleware('permission:master-data.view');
        Route::get('employees/quality', [EmployeeController::class, 'quality'])->middleware('permission:master-data.view');
        Route::get('chart-of-accounts/{id}/transactions', [ChartOfAccountController::class, 'transactions'])->middleware('permission:master-data.view');
        Route::get('approval-matrices/approvers', [ApprovalMatrixController::class, 'approvers'])->middleware('permission:master-data.view');
        Route::get('vendors/next-code', [VendorController::class, 'nextCode'])->middleware('permission:master-data.view');
        Route::get('budget-lines/relations', [BudgetLineController::class, 'relations'])->middleware('permission:master-data.view');

        // Procurement PR forms need to read budget lines. Budget owners have
        // budget.view but should not need full master-data access just to load
        // selectable budget lines.
        Route::get('budget-lines', [BudgetLineController::class, 'index'])->middleware('permission:budget.view');

        foreach ($masterResources as $uri => $controller) {
            Route::get("{$uri}/template", [$controller, 'template'])->middleware('permission:master-data.view');
            Route::get("{$uri}/export", [$controller, 'export'])->middleware('permission:master-data.export');
            Route::post("{$uri}/export/email", [$controller, 'emailExport'])->middleware('permission:master-data.export');
            Route::post("{$uri}/import", [$controller, 'import'])->middleware('permission:master-data.manage');
            Route::post("{$uri}/{id}/delete", [$controller, 'destroy'])->middleware('permission:master-data.manage');
            Route::patch("{$uri}/{id}/toggle-status", [$controller, 'toggleStatus'])->middleware('permission:master-data.manage');
            Route::apiResource($uri, $controller)
                ->parameters([$uri => 'id'])
                ->middleware('permission:master-data');
        }
    });
});

