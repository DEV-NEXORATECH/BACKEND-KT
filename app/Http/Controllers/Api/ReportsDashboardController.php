<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Accounting\Journal;
use App\Models\Accounting\JournalLine;
use App\Models\Asset\FixedAsset;
use App\Models\Budget\BudgetCommitment;
use App\Models\Expense\ExpenseRequest;
use App\Models\ApprovalWorkflowRun;
use App\Models\Finance\BankTransaction;
use App\Models\Finance\CustomerInvoice;
use App\Models\Finance\Payment;
use App\Models\Master\ChartOfAccount;
use App\Models\Master\FiscalYear;
use App\Models\Master\GrantReportingDeadline;
use App\Models\Budget\ForecastEntry;
use App\Models\Budget\ForecastRule;
use App\Models\Procurement\PurchaseOrder;
use App\Models\Procurement\PurchaseRequest;
use App\Models\Procurement\SupplierInvoice;
use App\Services\Budget\BudgetMonitoringService;
use App\Services\Rbac\DataScopeService;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class ReportsDashboardController extends Controller
{
    public function exportPdf(Request $request, string $report): Response
    {
        abort_unless($report === 'profit-loss', 404);
        $request->merge(['format' => 'pdf']);
        return $this->exportStandard($request, $report, 'pdf');
    }
        public function procurementDashboard(Request $request): JsonResponse
    {
        $projectId = $request->integer('project_id') ?: null;
        $fiscalYearId = $request->integer('fiscal_year_id') ?: null;
        $startDate = $request->input('start_date');
        $endDate = $request->input('end_date');
        $recentSearch = trim((string) $request->input('recent_search', ''));
        $recentPage = max(1, (int) $request->input('recent_page', 1));
        $recentPerPage = min(max((int) $request->input('recent_per_page', 10), 1), 100);

        $requests = PurchaseRequest::query()
            ->when($projectId, fn ($q) => $q->where('project_id', $projectId))
            ->when($fiscalYearId, fn ($q) => $q->where('fiscal_year_id', $fiscalYearId))
            ->when($startDate, fn ($q) => $q->whereDate('request_date', '>=', $startDate))
            ->when($endDate, fn ($q) => $q->whereDate('request_date', '<=', $endDate))
            ->with(['requester:id,name', 'project:id,code,name'])->latest('id')->limit(100)->get();
        $orders = PurchaseOrder::query()
            ->when($projectId, fn ($q) => $q->whereHas('purchaseRequest', fn ($r) => $r->where('project_id', $projectId)))
            ->when($fiscalYearId, fn ($q) => $q->where('fiscal_year_id', $fiscalYearId))
            ->when($startDate, fn ($q) => $q->whereDate('po_date', '>=', $startDate))
            ->when($endDate, fn ($q) => $q->whereDate('po_date', '<=', $endDate))
            ->when($recentSearch !== '', fn ($q) => $q->where(function ($s) use ($recentSearch) { $s->where('po_number', 'like', "%{$recentSearch}%")->orWhereHas('vendor', fn ($v) => $v->where('name', 'like', "%{$recentSearch}%"))->orWhere('status', 'like', "%{$recentSearch}%"); }))
            ->with(['vendor:id,code,name', 'purchaseRequest:id,pr_number,project_id', 'purchaseRequest.project:id,code,name'])->latest('id');
        $ordersTotal = (clone $orders)->count();
        $orders = $orders->forPage($recentPage, $recentPerPage)->get();
        $invoices = SupplierInvoice::query()->with([
            'vendor:id,code,name',
            'purchaseOrder:id,po_number,purchase_request_id',
            'purchaseOrder.purchaseRequest:id,pr_number,project_id',
            'purchaseOrder.purchaseRequest.project:id,code,name,grant_agreement_id',
            'purchaseOrder.purchaseRequest.project.grantAgreement:id,grant_no,agreement_name',
            'goodsReceipt:id,grn_number',
        ])
            ->when($projectId, fn ($q) => $q->whereHas('purchaseOrder.purchaseRequest', fn ($r) => $r->where('project_id', $projectId)))
            ->when($startDate, fn ($q) => $q->whereDate('invoice_date', '>=', $startDate))
            ->when($endDate, fn ($q) => $q->whereDate('invoice_date', '<=', $endDate))
            ->when($recentSearch !== '', fn ($q) => $q->where(function ($s) use ($recentSearch) { $s->where('invoice_number', 'like', "%{$recentSearch}%")->orWhereHas('vendor', fn ($v) => $v->where('name', 'like', "%{$recentSearch}%"))->orWhere('status', 'like', "%{$recentSearch}%"); }))
            ->latest('id');
        $invoicesTotal = (clone $invoices)->count();
        $invoices = $invoices->forPage($recentPage, $recentPerPage)->get();

        $rfqsCount = \Illuminate\Support\Facades\Schema::hasTable('rfqs')
            ? \Illuminate\Support\Facades\DB::table('rfqs')
                ->when($projectId, fn ($q) => $q->whereExists(fn ($sub) => $sub->selectRaw('1')->from('purchase_requests as rfq_pr')->whereColumn('rfq_pr.id', 'rfqs.purchase_request_id')->where('rfq_pr.project_id', $projectId)))
                ->when($fiscalYearId, fn ($q) => $q->where('fiscal_year_id', $fiscalYearId))
                ->when($startDate, fn ($q) => $q->whereDate('rfq_date', '>=', $startDate))
                ->when($endDate, fn ($q) => $q->whereDate('rfq_date', '<=', $endDate))->count()
            : 0;
        $cbaCount = \Illuminate\Support\Facades\Schema::hasTable('comparative_bid_analyses')
            ? \Illuminate\Support\Facades\DB::table('comparative_bid_analyses as cba')
                ->leftJoin('rfqs as cba_rfq', 'cba_rfq.id', '=', 'cba.rfq_id')
                ->leftJoin('purchase_requests as cba_pr', function ($join) {
                    $join->on('cba_pr.id', '=', \Illuminate\Support\Facades\DB::raw('COALESCE(cba.purchase_request_id, cba_rfq.purchase_request_id)'));
                })
                ->whereNull('cba.deleted_at')
                ->when($projectId, fn ($q) => $q->where('cba_pr.project_id', $projectId))
                ->when($fiscalYearId, fn ($q) => $q->where('cba_pr.fiscal_year_id', $fiscalYearId))
                ->when($startDate, fn ($q) => $q->whereDate('cba.analysis_date', '>=', $startDate))
                ->when($endDate, fn ($q) => $q->whereDate('cba.analysis_date', '<=', $endDate))->count()
            : 0;
        $grnCount = \Illuminate\Support\Facades\Schema::hasTable('goods_receipt_notes')
            ? 0
            : (\Illuminate\Support\Facades\Schema::hasTable('goods_receipts')
                ? \Illuminate\Support\Facades\DB::table('goods_receipts as grn')
                    ->join('purchase_orders as grn_po', 'grn_po.id', '=', 'grn.purchase_order_id')
                    ->join('purchase_requests as grn_pr', 'grn_pr.id', '=', 'grn_po.purchase_request_id')
                    ->when($projectId, fn ($q) => $q->where('grn_pr.project_id', $projectId))
                    ->when($fiscalYearId, fn ($q) => $q->where('grn.fiscal_year_id', $fiscalYearId))
                    ->when($startDate, fn ($q) => $q->whereDate('grn.receipt_date', '>=', $startDate))
                    ->when($endDate, fn ($q) => $q->whereDate('grn.receipt_date', '<=', $endDate))->count()
                : 0);

        $totalPrAmount = (float) \Illuminate\Support\Facades\DB::table('purchase_request_lines')
            ->join('purchase_requests', 'purchase_requests.id', '=', 'purchase_request_lines.purchase_request_id')
            ->when($projectId, fn ($q) => $q->where('purchase_requests.project_id', $projectId))
            ->when($fiscalYearId, fn ($q) => $q->where('purchase_requests.fiscal_year_id', $fiscalYearId))
            ->when($startDate, fn ($q) => $q->whereDate('purchase_requests.request_date', '>=', $startDate))
            ->when($endDate, fn ($q) => $q->whereDate('purchase_requests.request_date', '<=', $endDate))
            ->sum('purchase_request_lines.total_amount');
        $totalPoAmount = (float) \Illuminate\Support\Facades\DB::table('purchase_order_lines')
            ->join('purchase_orders', 'purchase_orders.id', '=', 'purchase_order_lines.purchase_order_id')
            ->leftJoin('purchase_requests', 'purchase_requests.id', '=', 'purchase_orders.purchase_request_id')
            ->when($projectId, fn ($q) => $q->where('purchase_requests.project_id', $projectId))
            ->when($fiscalYearId, fn ($q) => $q->where('purchase_orders.fiscal_year_id', $fiscalYearId))
            ->when($startDate, fn ($q) => $q->whereDate('purchase_orders.po_date', '>=', $startDate))
            ->when($endDate, fn ($q) => $q->whereDate('purchase_orders.po_date', '<=', $endDate))
            ->sum('purchase_order_lines.total_amount');

        $pipeline = [
            ['stage' => 'Purchase Requests (PR)', 'code' => 'PR', 'count' => $requests->count(), 'total_amount' => $totalPrAmount, 'color' => '#3b82f6'],
            ['stage' => 'Requests for Quotation (RFQ)', 'code' => 'RFQ', 'count' => $rfqsCount, 'total_amount' => 0, 'color' => '#6366f1'],
            ['stage' => 'Comparative Bid Analyses (CBA)', 'code' => 'CBA', 'count' => $cbaCount, 'total_amount' => 0, 'color' => '#8b5cf6'],
            ['stage' => 'Purchase Orders (PO)', 'code' => 'PO', 'count' => $ordersTotal, 'total_amount' => $totalPoAmount, 'color' => '#059669'],
            ['stage' => 'Goods Receipt Notes (GRN)', 'code' => 'GRN', 'count' => $grnCount, 'total_amount' => 0, 'color' => '#10b981'],
            ['stage' => 'Supplier Invoices', 'code' => 'INV', 'count' => $invoicesTotal, 'total_amount' => (float) SupplierInvoice::query()->when($projectId, fn ($q) => $q->whereHas('purchaseOrder.purchaseRequest', fn ($r) => $r->where('project_id', $projectId)))->when($startDate, fn ($q) => $q->whereDate('invoice_date', '>=', $startDate))->when($endDate, fn ($q) => $q->whereDate('invoice_date', '<=', $endDate))->sum('total_amount'), 'color' => '#d97706'],
        ];

        // 4.2 Dashboard - 6 KPI Pipeline Statuses
        $rfqOngoingCount = \Illuminate\Support\Facades\Schema::hasTable('rfqs')
            ? \Illuminate\Support\Facades\DB::table('rfqs')->whereIn('status', ['issued', 'published', 'open', 'draft'])
                ->when($projectId, fn ($q) => $q->whereExists(fn ($sub) => $sub->selectRaw('1')->from('purchase_requests as rfq_pr')->whereColumn('rfq_pr.id', 'rfqs.purchase_request_id')->where('rfq_pr.project_id', $projectId)))
                ->when($fiscalYearId, fn ($q) => $q->where('fiscal_year_id', $fiscalYearId))->count()
            : 0;
        $cbaPendingCount = \Illuminate\Support\Facades\Schema::hasTable('comparative_bid_analyses')
            ? \Illuminate\Support\Facades\DB::table('comparative_bid_analyses as cba')
                ->leftJoin('rfqs as cba_rfq', 'cba_rfq.id', '=', 'cba.rfq_id')
                ->leftJoin('purchase_requests as cba_pr', function ($join) {
                    $join->on('cba_pr.id', '=', \Illuminate\Support\Facades\DB::raw('COALESCE(cba.purchase_request_id, cba_rfq.purchase_request_id)'));
                })
                ->whereNull('cba.deleted_at')
                ->where('cba.status', 'draft')
                ->when($projectId, fn ($q) => $q->where('cba_pr.project_id', $projectId))
                ->when($fiscalYearId, fn ($q) => $q->where('cba_pr.fiscal_year_id', $fiscalYearId))->count()
            : 0;

        $grnPendingCount = PurchaseOrder::query()->where('status', 'approved')
            ->when($projectId, fn ($q) => $q->whereHas('purchaseRequest', fn ($r) => $r->where('project_id', $projectId)))
            ->when($fiscalYearId, fn ($q) => $q->where('fiscal_year_id', $fiscalYearId))
            ->when($startDate, fn ($q) => $q->whereDate('po_date', '>=', $startDate))
            ->when($endDate, fn ($q) => $q->whereDate('po_date', '<=', $endDate))
            ->whereDoesntHave('goodsReceipts', fn ($q) => $q->where('status', '!=', 'cancelled'))
            ->count();

        $invoicePendingMatchCount = SupplierInvoice::query()
            ->when($projectId, fn ($q) => $q->whereHas('purchaseOrder.purchaseRequest', fn ($r) => $r->where('project_id', $projectId)))
            ->when($startDate, fn ($q) => $q->whereDate('invoice_date', '>=', $startDate))
            ->when($endDate, fn ($q) => $q->whereDate('invoice_date', '<=', $endDate))
            ->where('status', 'draft')->count();

        $pipelineStatus = [
            'pr_pending_approval' => PurchaseRequest::query()->where('status', 'submitted')
                ->when($projectId, fn ($q) => $q->where('project_id', $projectId))
                ->when($fiscalYearId, fn ($q) => $q->where('fiscal_year_id', $fiscalYearId))
                ->when($startDate, fn ($q) => $q->whereDate('request_date', '>=', $startDate))
                ->when($endDate, fn ($q) => $q->whereDate('request_date', '<=', $endDate))->count(),
            'rfq_ongoing' => $rfqOngoingCount,
            'cba_pending' => $cbaPendingCount,
            'po_contract_active' => PurchaseOrder::query()->where('status', 'approved')
                ->when($projectId, fn ($q) => $q->whereHas('purchaseRequest', fn ($r) => $r->where('project_id', $projectId)))
                ->when($fiscalYearId, fn ($q) => $q->where('fiscal_year_id', $fiscalYearId))
                ->when($startDate, fn ($q) => $q->whereDate('po_date', '>=', $startDate))
                ->when($endDate, fn ($q) => $q->whereDate('po_date', '<=', $endDate))->count(),
            'grn_pending' => $grnPendingCount,
            'invoice_pending_match' => $invoicePendingMatchCount,
        ];

        // 4.2 Dashboard - Committed budget by project & donor
        $committedByProject = collect();
        if (\Illuminate\Support\Facades\Schema::hasTable('budget_commitments') && \Illuminate\Support\Facades\Schema::hasTable('budget_lines')) {
            $committedByProject = \Illuminate\Support\Facades\DB::table('budget_commitments')
                ->join('budget_lines', 'budget_commitments.budget_line_id', '=', 'budget_lines.id')
                ->join('projects', 'budget_lines.project_id', '=', 'projects.id')
                ->whereIn('budget_commitments.status', ['open', 'converted'])
                ->groupBy('projects.id', 'projects.code', 'projects.name')
                ->selectRaw('projects.id, projects.code, projects.name, SUM(budget_commitments.amount) as committed')
                ->get()
                ->map(fn ($r) => ['id' => $r->id, 'code' => $r->code, 'name' => $r->name, 'committed' => round((float) $r->committed, 2)]);
        }

        if ($committedByProject->isEmpty()) {
            $committedByProject = \Illuminate\Support\Facades\DB::table('purchase_order_lines')
                ->join('purchase_orders', 'purchase_order_lines.purchase_order_id', '=', 'purchase_orders.id')
                ->join('purchase_requests', 'purchase_orders.purchase_request_id', '=', 'purchase_requests.id')
                ->join('projects', 'purchase_requests.project_id', '=', 'projects.id')
                ->where('purchase_orders.status', 'approved')
                ->groupBy('projects.id', 'projects.code', 'projects.name')
                ->selectRaw('projects.id, projects.code, projects.name, SUM(purchase_order_lines.total_amount) as committed')
                ->get()
                ->map(fn ($r) => ['id' => $r->id, 'code' => $r->code, 'name' => $r->name, 'committed' => round((float) $r->committed, 2)]);
        }

        $committedByDonor = collect();
        if (\Illuminate\Support\Facades\Schema::hasTable('budget_commitments') && \Illuminate\Support\Facades\Schema::hasTable('budget_lines')) {
            $committedByDonor = \Illuminate\Support\Facades\DB::table('budget_commitments')
                ->join('budget_lines', 'budget_commitments.budget_line_id', '=', 'budget_lines.id')
                ->join('grant_agreements', 'budget_lines.grant_agreement_id', '=', 'grant_agreements.id')
                ->join('donors', 'grant_agreements.donor_id', '=', 'donors.id')
                ->whereIn('budget_commitments.status', ['open', 'converted'])
                ->groupBy('donors.id', 'donors.code', 'donors.name')
                ->selectRaw('donors.id, donors.code, donors.name, SUM(budget_commitments.amount) as committed')
                ->get()
                ->map(fn ($r) => ['id' => $r->id, 'code' => $r->code, 'name' => $r->name, 'committed' => round((float) $r->committed, 2)]);
        }

        if ($committedByDonor->isEmpty()) {
            $committedByDonor = \Illuminate\Support\Facades\DB::table('purchase_order_lines')
                ->join('purchase_orders', 'purchase_order_lines.purchase_order_id', '=', 'purchase_orders.id')
                ->join('purchase_requests', 'purchase_orders.purchase_request_id', '=', 'purchase_requests.id')
                ->join('purchase_request_lines', 'purchase_requests.id', '=', 'purchase_request_lines.purchase_request_id')
                ->join('budget_lines', 'purchase_request_lines.budget_line_id', '=', 'budget_lines.id')
                ->join('grant_agreements', 'budget_lines.grant_agreement_id', '=', 'grant_agreements.id')
                ->join('donors', 'grant_agreements.donor_id', '=', 'donors.id')
                ->where('purchase_orders.status', 'approved')
                ->groupBy('donors.id', 'donors.code', 'donors.name')
                ->selectRaw('donors.id, donors.code, donors.name, SUM(purchase_order_lines.total_amount) as committed')
                ->get()
                ->map(fn ($r) => ['id' => $r->id, 'code' => $r->code, 'name' => $r->name, 'committed' => round((float) $r->committed, 2)]);
        }

        $supplierSpendQuery = \Illuminate\Support\Facades\DB::table('supplier_invoices as si')
            ->leftJoin('vendors as v', 'v.id', '=', 'si.vendor_id')
            ->leftJoin('purchase_orders as po', 'po.id', '=', 'si.purchase_order_id')
            ->leftJoin('purchase_requests as pr', 'pr.id', '=', 'po.purchase_request_id')
            ->leftJoin('projects as p', 'p.id', '=', 'pr.project_id')
            ->leftJoin('grant_agreements as ga', 'ga.id', '=', 'p.grant_agreement_id')
            ->leftJoin('donors as d', 'd.id', '=', 'ga.donor_id')
            ->when($projectId, fn ($q) => $q->where('pr.project_id', $projectId))
            ->when($fiscalYearId, fn ($q) => $q->where('si.fiscal_year_id', $fiscalYearId))
            ->when($startDate, fn ($q) => $q->whereDate('si.invoice_date', '>=', $startDate))
            ->when($endDate, fn ($q) => $q->whereDate('si.invoice_date', '<=', $endDate))
            ->when($request->filled('supplier_search'), fn ($q) => $q->where(function ($s) use ($request) { $needle = '%'.trim((string) $request->input('supplier_search')).'%'; $s->where('v.name', 'like', $needle)->orWhere('v.code', 'like', $needle); }))
            ->selectRaw('si.vendor_id, v.name as vendor_name, v.code as vendor_code, COUNT(si.id) as invoice_count, MAX(si.invoice_date) as last_invoice_date, SUM(si.total_amount) as total_spend, SUM(si.paid_amount) as total_paid, COALESCE(MAX(d.name), MAX(ga.agreement_name), MAX(p.name), \'Operational Funds\') as fund_source')
            ->groupBy('si.vendor_id', 'v.name', 'v.code')
            ->orderBy($request->input('supplier_sort') === 'name_asc' ? 'v.name' : 'total_spend', $request->input('supplier_sort') === 'name_asc' ? 'asc' : 'desc');
        $supplierPaginator = $supplierSpendQuery->paginate(min(max((int) $request->input('supplier_per_page', 10), 1), 100), ['*'], 'supplier_page', max(1, (int) $request->input('supplier_page', 1)));
        $supplierSpend = collect($supplierPaginator->items())
            ->map(fn ($item) => [
                'vendor_id' => $item->vendor_id,
                'vendor_name' => $item->vendor_name ?? 'Unknown Vendor',
                'vendor_code' => $item->vendor_code ?? '-',
                'invoice_count' => (int) $item->invoice_count,
                'last_invoice_date' => $item->last_invoice_date,
                'fund_source' => $item->fund_source ?? 'Operational Funds',
                'total_spend' => round((float) $item->total_spend, 2),
                'total_paid' => round((float) $item->total_paid, 2),
                'outstanding' => round((float) $item->total_spend - (float) $item->total_paid, 2),
            ]);

        return response()->json([
            'success' => true,
            'summary' => [
                'total_pr' => $requests->count(),
                'total_po' => $ordersTotal,
                'total_po_value' => $totalPoAmount,
                'total_invoices' => $invoicesTotal,
                'total_invoice_value' => (float) SupplierInvoice::query()->when($projectId, fn ($q) => $q->whereHas('purchaseOrder.purchaseRequest', fn ($r) => $r->where('project_id', $projectId)))->when($startDate, fn ($q) => $q->whereDate('invoice_date', '>=', $startDate))->when($endDate, fn ($q) => $q->whereDate('invoice_date', '<=', $endDate))->sum('total_amount'),
                'total_spend' => (float) SupplierInvoice::query()->when($projectId, fn ($q) => $q->whereHas('purchaseOrder.purchaseRequest', fn ($r) => $r->where('project_id', $projectId)))->when($startDate, fn ($q) => $q->whereDate('invoice_date', '>=', $startDate))->when($endDate, fn ($q) => $q->whereDate('invoice_date', '<=', $endDate))->sum('paid_amount'),
            ],
            'pipeline' => $pipeline,
            'pipeline_status' => $pipelineStatus,
            'committed_budget' => [
                'by_project' => $committedByProject,
                'by_donor' => $committedByDonor,
            ],
            'supplier_spend' => $supplierSpend,
            'supplier_spend_meta' => [
                'current_page' => $supplierPaginator->currentPage(), 'per_page' => $supplierPaginator->perPage(),
                'total' => $supplierPaginator->total(), 'last_page' => $supplierPaginator->lastPage(),
            ],
            'procurement' => [
                'requests' => $requests,
                'orders' => $orders,
                'invoices' => $invoices,
            ],
            'recent_meta' => [
                'current_page' => $recentPage, 'per_page' => $recentPerPage,
                'orders_total' => $ordersTotal, 'orders_last_page' => max(1, (int) ceil($ordersTotal / $recentPerPage)),
                'invoices_total' => $invoicesTotal, 'invoices_last_page' => max(1, (int) ceil($invoicesTotal / $recentPerPage)),
            ],
        ]);
    }

    public function procurementAuditChain(Request $request, SupplierInvoice $supplierInvoice): JsonResponse
    {
        $supplierInvoice->load([
            'vendor:id,code,name',
            'tax:id,code,name,tax_type,rate_percent',
            'lines',
            'goodsReceipt.lines.purchaseOrderLine',
            'supplierContractNotification',
            'contract.vendor:id,code,name',
            'contract.purchaseRequest.requester:id,name,email',
            'contract.purchaseRequest.department:id,name',
            'contract.purchaseRequest.project:id,code,name',
            'contract.purchaseRequest.lines.budgetLine.grantAgreement.donor:id,code,name',
            'purchaseOrder.lines',
            'purchaseOrder.vendor:id,code,name',
            'purchaseOrder.purchaseRequest.requester:id,name,email',
            'purchaseOrder.purchaseRequest.department:id,name',
            'purchaseOrder.purchaseRequest.project:id,code,name',
            'purchaseOrder.purchaseRequest.lines.budgetLine.grantAgreement.donor:id,code,name',
            'purchaseRequest.requester:id,name,email',
            'purchaseRequest.department:id,name',
            'purchaseRequest.project:id,code,name',
            'purchaseRequest.lines.budgetLine.grantAgreement.donor:id,code,name',
        ]);

        $po = $supplierInvoice->purchaseOrder;
        $contract = $supplierInvoice->contract;
        $pr = $po?->purchaseRequest ?? $contract?->purchaseRequest ?? $supplierInvoice->purchaseRequest;
        $grn = $supplierInvoice->goodsReceipt;
        $scn = $supplierInvoice->supplierContractNotification;

        // Trace journal entry if exists
        $journal = null;
        if ($supplierInvoice->journal_id && \Illuminate\Support\Facades\Schema::hasTable('journals')) {
            $journal = \App\Models\Accounting\Journal::withoutGlobalScope('fiscal_year_context')
                ->with('lines.account:id,code,name')
                ->find($supplierInvoice->journal_id);
        }

        // Trace budget line info
        $budgetLines = $pr?->lines->map(fn ($line) => [
            'budget_line_id' => $line->budget_line_id,
            'budget_line_code' => $line->budgetLine?->line_code,
            'budget_line_name' => $line->budgetLine?->description,
            'donor_name' => $line->budgetLine?->grantAgreement?->donor?->name ?? 'Internal / General',
            'item_description' => $line->item_description,
            'total_amount' => (float) $line->total_amount,
        ])->values() ?? [];

        return response()->json([
            'success' => true,
            'data' => [
                'invoice' => [
                    'id' => $supplierInvoice->id,
                    'invoice_number' => $supplierInvoice->invoice_number,
                    'invoice_date' => $supplierInvoice->invoice_date?->toDateString(),
                    'due_date' => $supplierInvoice->due_date?->toDateString(),
                    'total_amount' => (float) $supplierInvoice->total_amount,
                    'paid_amount' => (float) $supplierInvoice->paid_amount,
                    'status' => $supplierInvoice->status,
                    'match_status' => $supplierInvoice->match_status,
                    'payment_method' => $supplierInvoice->payment_method,
                    'notes' => $supplierInvoice->notes,
                    'vendor' => $supplierInvoice->vendor,
                    'tax' => $supplierInvoice->tax,
                    'lines' => $supplierInvoice->lines,
                ],
                'grn' => $grn ? [
                    'id' => $grn->id,
                    'grn_number' => $grn->grn_number,
                    'receipt_date' => $grn->receipt_date?->toDateString(),
                    'delivery_order_number' => $grn->supplier_waybill_number,
                    'status' => $grn->status,
                    'lines' => $grn->lines->map(function ($line) {
                        $unitPrice = (float) ($line->purchaseOrderLine?->unit_price ?? $line->unit_price ?? 0);
                        $qty = (float) $line->received_quantity;
                        return [
                            'id' => $line->id,
                            'item_description' => $line->purchaseOrderLine?->item_description ?: $line->item_description,
                            'received_quantity' => $qty,
                            'unit_price' => $unitPrice,
                            'total_amount' => $line->total_amount !== null ? (float) $line->total_amount : round($qty * $unitPrice, 2),
                        ];
                    })->values(),
                ] : null,
                'scn' => $scn ? [
                    'id' => $scn->id,
                    'scn_number' => $scn->scn_number,
                    'notification_date' => $scn->notification_date?->toDateString(),
                    'status' => $scn->status,
                    'subject' => $scn->subject,
                ] : null,
                'po' => $po ? [
                    'id' => $po->id,
                    'po_number' => $po->po_number,
                    'contract_number' => $po->contract_number,
                    'po_date' => $po->po_date?->toDateString(),
                    'contract_date' => $po->contract_date?->toDateString(),
                    'total_amount' => (float) $po->total_amount,
                    'status' => $po->status,
                    'terms' => $po->terms,
                    'vendor' => $po->vendor,
                    'lines' => $po->lines,
                ] : null,
                'contract' => $contract ? [
                    'id' => $contract->id,
                    'contract_number' => $contract->contract_number,
                    'title' => $contract->title,
                    'start_date' => $contract->start_date?->toDateString(),
                    'end_date' => $contract->end_date?->toDateString(),
                    'total_value' => (float) $contract->total_value,
                    'status' => $contract->status,
                    'vendor' => $contract->vendor,
                ] : null,
                'pr' => $pr ? [
                    'id' => $pr->id,
                    'pr_number' => $pr->pr_number,
                    'request_date' => $pr->request_date?->toDateString(),
                    'requester' => $pr->requester?->name,
                    'department' => $pr->department?->name,
                    'justification' => $pr->justification,
                    'status' => $pr->status,
                    'total_amount' => (float) $pr->total_amount,
                    'lines' => $pr->lines,
                ] : null,
                'budget' => [
                    'project' => $pr?->project,
                    'lines' => $budgetLines,
                ],
                'journal' => $journal ? [
                    'id' => $journal->id,
                    'journal_number' => $journal->journal_number,
                    'journal_date' => $journal->journal_date?->toDateString(),
                    'status' => $journal->status,
                    'total_debit' => (float) $journal->total_debit,
                    'total_credit' => (float) $journal->total_credit,
                    'lines' => $journal->lines,
                ] : null,
            ],
        ]);
    }

    public function dashboard(Request $request, BudgetMonitoringService $budgetService): JsonResponse
    {
        $period = $this->period($request);
        if (! app(DataScopeService::class)->canAccessAll($request->user())) {
            return $this->personalDashboard($request, $period);
        }

        // Apply filters
        $filters = $request->only([
            'fiscal_year_id', 'start_date', 'end_date', 'organization_id',
            'office_location_id', 'department_id', 'program_id', 'project_id',
            'donor_id', 'grant_agreement_id', 'currency_id'
        ]);

        $budgetRows = $budgetService->summary(array_filter($filters));
        $postedLines = $this->postedLines($period['start'], $period['end'], $request->input('project_id'), null, $period['fiscal_year_id']);
        $budgetRows = $this->applyPeriodActuals($budgetRows->all(), $postedLines);
        $budgetTotals = $this->budgetTotals($budgetRows);
        $recentTransactions = $this->recentTransactions($period['start'], $period['end']);

        $pendingApprovals = PurchaseRequest::query()->whereIn('status', ['submitted', 'pending_approval'])->count()
            + ExpenseRequest::query()->whereIn('status', ['submitted', 'approved'])->count()
            + Journal::query()->whereIn('status', ['submitted', 'reviewed'])->count()
            + SupplierInvoice::query()->whereIn('status', ['matched', 'posted', 'partially_paid'])->count();

        $activeDonorsCount = \App\Models\Master\Donor::query()->where('is_active', true)->count();
        $activeGrantsCount = \App\Models\Master\GrantAgreement::query()->where('is_active', true)->count();
        $activeProgramsCount = \App\Models\Master\Program::query()->where('is_active', true)->count();
        $activeProjectsCount = \App\Models\Master\Project::query()->where('is_active', true)->count();

        $totalIncome = (float) $postedLines
            ->filter(fn (JournalLine $line) => $line->account?->account_type === 'revenue')
            ->sum(fn (JournalLine $line) => (float) $line->credit - (float) $line->debit);

        $totalExpense = (float) $postedLines
            ->filter(fn (JournalLine $line) => $line->account?->account_type === 'expense')
            ->sum(fn (JournalLine $line) => (float) $line->debit - (float) $line->credit);

        return response()->json([
            'success' => true,
            'period' => $period['label'],
            'summary' => [
                'total_budget' => $budgetTotals['approved_budget'],
                'approved_budget' => $budgetTotals['approved_budget'],
                'total_actual' => $budgetTotals['actual'],
                'actual_expense' => $budgetTotals['actual'],
                'commitment' => $budgetTotals['committed'],
                'remaining_budget' => $budgetTotals['available'],
                'available_budget' => $budgetTotals['available'],
                'utilization_percent' => $budgetTotals['utilization_percent'],
                'total_income' => round($totalIncome, 2),
                'total_expense' => round($totalExpense, 2),
                'operating_cash' => $this->cashPosition($period['start'], $period['end'], $request->input('project_id')),
                'cash_bank_balance' => $this->cashPosition($period['start'], $period['end'], $request->input('project_id')),
                'open_ap' => $this->openAp($request->input('project_id')),
                'outstanding_payable' => $this->openAp($request->input('project_id')),
                'open_ar' => $this->openAr($request->input('project_id')),
                'outstanding_receivable' => $this->openAr($request->input('project_id')),
                'active_donors' => $activeDonorsCount,
                'active_grants' => $activeGrantsCount,
                'active_programs' => $activeProgramsCount,
                'active_projects' => $activeProjectsCount,
                'pending_approvals' => $pendingApprovals,
                'paid_amount' => (float) Payment::query()
                    ->when($period['start'], fn (Builder $query) => $query->whereDate('payment_date', '>=', $period['start']))
                    ->when($period['end'], fn (Builder $query) => $query->whereDate('payment_date', '<=', $period['end']))
                    ->sum('amount'),
            ],
            'charts' => [
                'budget_vs_actual' => $this->monthlyBudgetVsActual($budgetTotals['approved_budget'], $postedLines),
                'income_vs_expense' => $this->monthlyIncomeVsExpense($postedLines),
                'donor_utilization' => $this->donorUtilization($budgetRows),
                'project_utilization' => $this->projectUtilization($budgetRows),
                'expense_by_category' => $this->expenseByCategory($postedLines),
                'cash_position_by_bank' => $this->cashBank($period['start'], $period['end']),
                'approval_status' => $this->approvalStatusBreakdown(),
            ],
            'pending_actions' => $this->pendingActions(),
            'recent_transactions' => $recentTransactions['data'] ?? [],
        ]);
    }

    private function personalDashboard(Request $request, array $period): JsonResponse
    {
        $userId = $request->user()->id;
        $expenses = ExpenseRequest::query()->where('requester_id', $userId)
            ->when($period['start'], fn (Builder $q) => $q->whereDate('request_date', '>=', $period['start']))
            ->when($period['end'], fn (Builder $q) => $q->whereDate('request_date', '<=', $period['end']))->get();
        $payments = Payment::query()->where('created_by', $userId)
            ->when($period['start'], fn (Builder $q) => $q->whereDate('payment_date', '>=', $period['start']))
            ->when($period['end'], fn (Builder $q) => $q->whereDate('payment_date', '<=', $period['end']))->get();
        $requests = PurchaseRequest::query()->where('requester_id', $userId)->latest('id')->take(5)->get();
        $totalExpense = (float) $expenses->sum('total_amount');

        return response()->json([
            'success' => true,
            'period' => $period['label'],
            'scope' => 'personal',
            'summary' => [
                'total_budget' => 0, 'approved_budget' => 0, 'total_actual' => $totalExpense, 'actual_expense' => $totalExpense,
                'commitment' => 0, 'remaining_budget' => 0, 'available_budget' => 0, 'utilization_percent' => 0,
                'total_income' => 0, 'total_expense' => $totalExpense, 'operating_cash' => 0, 'cash_bank_balance' => 0,
                'open_ap' => 0, 'outstanding_payable' => 0, 'open_ar' => 0, 'outstanding_receivable' => 0,
                'active_donors' => 0, 'active_grants' => 0, 'active_programs' => 0, 'active_projects' => 0,
                'pending_approvals' => $expenses->whereIn('status', ['draft', 'submitted'])->count() + $requests->where('status', 'submitted')->count(),
                'paid_amount' => (float) $payments->sum('amount'),
            ],
            'charts' => ['budget_vs_actual' => [], 'income_vs_expense' => [], 'donor_utilization' => [], 'project_utilization' => [], 'expense_by_category' => [], 'cash_position_by_bank' => [], 'approval_status' => []],
            'pending_actions' => $expenses->whereIn('status', ['draft', 'submitted'])->map(fn ($item) => ['module' => 'expense', 'reference' => $item->request_number, 'status' => $item->status])->values(),
            'recent_transactions' => $expenses->sortByDesc('created_at')->take(5)->map(fn ($item) => ['module' => 'expense', 'reference' => $item->request_number, 'description' => $item->description, 'amount' => (float) $item->total_amount, 'date' => $item->request_date?->toDateString(), 'status' => $item->status])->values(),
        ]);
    }

    private function monthlyIncomeVsExpense($postedLines): array
    {
        $months = collect(range(5, 0))->map(fn (int $monthsAgo) => CarbonImmutable::now()->subMonths($monthsAgo)->startOfMonth());

        return $months->map(function ($month) use ($postedLines) {
            $income = $postedLines
                ->filter(fn (JournalLine $line) => $line->journal?->journal_date?->format('Y-m') === $month->format('Y-m'))
                ->sum(fn (JournalLine $line) => $line->account?->account_type === 'revenue' ? ((float) $line->credit - (float) $line->debit) : 0);

            $expense = $postedLines
                ->filter(fn (JournalLine $line) => $line->journal?->journal_date?->format('Y-m') === $month->format('Y-m'))
                ->sum(fn (JournalLine $line) => $line->account?->account_type === 'expense' ? ((float) $line->debit - (float) $line->credit) : 0);

            return [
                'month' => $month->format('M'),
                'income' => round($income, 2),
                'expense' => round($expense, 2),
            ];
        })->all();
    }

    private function projectUtilization(array $rows): array
    {
        return collect($rows)
            ->groupBy(fn (array $row) => $row['project']['name'] ?? 'Operasional / Non-Project')
            ->map(function ($items, string $project) {
                $approved = (float) $items->sum('approved_budget');
                $used = (float) $items->sum(fn (array $row) => $row['actual'] + $row['committed']);

                return [
                    'name' => $project,
                    'approved_budget' => round($approved, 2),
                    'used' => round($used, 2),
                    'utilization_percent' => $approved > 0 ? round(($used / $approved) * 100, 2) : 0,
                ];
            })
            ->sortByDesc('used')
            ->take(6)
            ->values()
            ->all();
    }

    private function expenseByCategory($postedLines): array
    {
        return $postedLines
            ->filter(fn (JournalLine $line) => $line->account?->account_type === 'expense')
            ->groupBy(fn (JournalLine $line) => $line->account?->name ?? 'General Expense')
            ->map(function ($items, string $accountName) {
                $total = $items->sum(fn (JournalLine $line) => (float) $line->debit - (float) $line->credit);

                return [
                    'category' => $accountName,
                    'total' => round($total, 2),
                ];
            })
            ->sortByDesc('total')
            ->take(6)
            ->values()
            ->all();
    }

    private function approvalStatusBreakdown(): array
    {
        return [
            'pending' => ExpenseRequest::query()->where('status', 'submitted')->count() + PurchaseRequest::query()->whereIn('status', ['submitted', 'pending_approval'])->count(),
            'approved' => ExpenseRequest::query()->where('status', 'approved')->count() + PurchaseRequest::query()->where('status', 'approved')->count(),
            'rejected' => ExpenseRequest::query()->where('status', 'rejected')->count() + PurchaseRequest::query()->where('status', 'rejected')->count(),
            'need_revision' => ExpenseRequest::query()->where('status', 'draft')->count() + PurchaseRequest::query()->where('status', 'draft')->count(),
        ];
    }

    public function donorDashboard(Request $request, BudgetMonitoringService $budgetService): JsonResponse
    {
        $request->validate([
            'relation_no' => 'nullable|string|max:100',
            'project_id' => 'nullable|integer',
            'grant_agreement_id' => 'nullable|integer',
        ]);

        $period = $this->donorPeriod($request);
        if (! app(DataScopeService::class)->canAccessAll($request->user())) {
            return response()->json([
                'success' => true,
                'scope' => 'personal',
                'period' => $period['label'],
                'summary' => ['total_donors' => 0, 'total_grants' => 0, 'total_budget' => 0, 'total_actual' => 0, 'total_committed' => 0, 'total_available' => 0, 'total_cash_position' => 0, 'overall_utilization' => 0, 'grants_ending_soon' => 0, 'reporting_deadlines' => 0],
                'donors' => [],
                'grants' => [],
            ]);
        }

        $relationNo = trim((string) $request->query('relation_no', ''));
        $projectId = $request->integer('project_id') ?: null;
        $grantAgreementId = $request->integer('grant_agreement_id') ?: null;
        $isFiltered = $relationNo !== '' || $projectId !== null || $grantAgreementId !== null;

        $grantQuery = \App\Models\Master\GrantAgreement::query()
            ->when($isFiltered, fn (Builder $query) => $query->withoutGlobalScope('fiscal_year_context'))
            ->with([
                'fiscalYear:id,year,name',
                'donor' => fn ($q) => $q->withoutGlobalScope('fiscal_year_context'),
                'donor.fiscalYear:id,year,name',
                'currency',
                'projects' => fn ($q) => $q->withoutGlobalScope('fiscal_year_context'),
                'projects.fiscalYears',
                'bankAccount',
            ])
            ->when($relationNo !== '', function (Builder $query) use ($relationNo) {
                $query->where(function (Builder $scope) use ($relationNo) {
                    $scope->where('relation_no', $relationNo)
                        ->orWhereHas('projects', fn (Builder $project) => $project->withoutGlobalScope('fiscal_year_context')->where('relation_no', $relationNo));
                });
            })
            ->when($projectId, fn (Builder $query, int $id) => $query->whereHas('projects', fn (Builder $project) => $project->withoutGlobalScope('fiscal_year_context')->whereKey($id)))
            ->when($grantAgreementId, fn (Builder $query, int $id) => $query->whereKey($id));

        $grants = $grantQuery->get();
        $grantIds = $grants->pluck('id');
        $projectIds = $grants->pluck('projects')->flatten()->pluck('id')
            ->when($projectId, fn ($ids) => $ids->filter(fn ($id) => (int) $id === $projectId))
            ->values();
        $donors = \App\Models\Master\Donor::query()
            ->when($isFiltered, fn (Builder $query) => $query->withoutGlobalScope('fiscal_year_context'))
            ->with(['grantAgreements' => fn ($query) => $query->withoutGlobalScope('fiscal_year_context')->whereIn('id', $grantIds)])
            ->whereIn('id', $grants->pluck('donor_id')->unique())
            ->get();
        $grantDeadlines = GrantReportingDeadline::query()->whereIn('grant_agreement_id', $grants->pluck('id'))->orderBy('due_date')->get()->groupBy('grant_agreement_id');

        $bankBalances = BankTransaction::query()
            ->selectRaw('bank_account_id, COALESCE(SUM(debit - credit), 0) as balance')
            ->groupBy('bank_account_id')
            ->pluck('balance', 'bank_account_id');

        $cashPositions = $grants->filter(fn ($g) => $g->bank_account_id !== null)->map(function ($grant) use ($bankBalances) {
            $bank = $grant->bankAccount;
            $bal = round((float) ($bankBalances[$bank?->id] ?? 0), 2);
            return [
                'grant_id' => $grant->id,
                'fiscal_year' => $grant->fiscalYear?->year,
                'relation_no' => $grant->relation_no ?? $grant->projects->first()?->relation_no,
                'grant_no' => $grant->grant_no,
                'agreement_name' => $grant->agreement_name,
                'donor_name' => $grant->donor?->name ?? '—',
                'bank_account_id' => $bank?->id,
                'bank_name' => $bank?->bank_name,
                'account_number' => $bank?->account_number,
                'account_name' => $bank?->account_name,
                'currency' => $grant->currency?->code ?? 'IDR',
                'balance' => $bal,
            ];
        })->values()->all();
        $totalCashBalance = collect($cashPositions)->sum('balance');
        $cashOutput = collect($cashPositions);
        $cashMeta = null;
        if ($request->has('cash_page') || $request->has('cash_per_page')) {
            $cashPage = max(1, (int) $request->input('cash_page', 1));
            $cashPerPage = min(100, max(1, (int) $request->input('cash_per_page', 10)));
            $cashTotal = $cashOutput->count();
            $cashOutput = $cashOutput->forPage($cashPage, $cashPerPage)->values();
            $cashMeta = ['current_page' => $cashPage, 'per_page' => $cashPerPage, 'total' => $cashTotal, 'last_page' => max(1, (int) ceil($cashTotal / $cashPerPage))];
        }

        $upcomingDeadlines = GrantReportingDeadline::query()
            ->with(['grantAgreement:id,fiscal_year_id,grant_no,relation_no,agreement_name,donor_id', 'grantAgreement.fiscalYear:id,year,name', 'grantAgreement.donor:id,name,code'])
            ->whereIn('grant_agreement_id', $grants->pluck('id'))
            ->whereNotIn('status', ['approved'])
            ->orderBy('due_date', 'asc')
            ->limit(10)
            ->get()
            ->map(function ($dl) {
                $days = $dl->due_date ? (int) now()->startOfDay()->diffInDays($dl->due_date, false) : null;
                $status = $dl->status;
                if ($days !== null && $days < 0 && $status !== 'submitted' && $status !== 'approved') {
                    $status = 'overdue';
                }
                return [
                    'id' => $dl->id,
                    'grant_id' => $dl->grant_agreement_id,
                    'fiscal_year' => $dl->grantAgreement?->fiscalYear?->year ?? $dl->due_date?->year,
                    'relation_no' => $dl->grantAgreement?->relation_no,
                    'grant_no' => $dl->grantAgreement?->grant_no,
                    'agreement_name' => $dl->grantAgreement?->agreement_name,
                    'donor_name' => $dl->grantAgreement?->donor?->name ?? '—',
                    'report_type' => $dl->report_type,
                    'period_label' => $dl->period_label,
                    'due_date' => $dl->due_date?->toDateString(),
                    'status' => $status,
                    'days_remaining' => $days,
                    'notes' => $dl->notes,
                    'document_path' => $dl->document_path,
                    'document_name' => $dl->document_name,
                ];
            });

        $overdueCount = GrantReportingDeadline::query()
            ->whereIn('grant_agreement_id', $grants->pluck('id'))
            ->where(function ($q) {
                $q->where('status', 'overdue')
                  ->orWhere(fn ($sq) => $sq->where('due_date', '<', now()->toDateString())->whereNotIn('status', ['submitted', 'approved']));
            })->count();

        $dueSoonCount = GrantReportingDeadline::query()
            ->whereIn('grant_agreement_id', $grants->pluck('id'))
            ->where('due_date', '>=', now()->toDateString())
            ->where('due_date', '<=', now()->addDays(30)->toDateString())
            ->whereNotIn('status', ['submitted', 'approved'])
            ->count();

        $budgetFilters = $request->only(['fiscal_year_id', 'project_id', 'grant_agreement_id', 'donor_id']);
        if (! isset($budgetFilters['project_id']) && $projectIds->count() === 1) {
            $budgetFilters['project_id'] = $projectIds->first();
        }
        if (! isset($budgetFilters['grant_agreement_id']) && $grantIds->count() === 1) {
            $budgetFilters['grant_agreement_id'] = $grantIds->first();
        }
        if ($isFiltered && $grantIds->isEmpty()) {
            $budgetFilters['grant_agreement_id'] = -1;
        }

        $budgetRows = $budgetService->summary($budgetFilters);
        if ($isFiltered && $projectIds->isNotEmpty()) {
            $budgetRows = $budgetRows->filter(fn (array $row) => $projectIds->contains((int) ($row['project']['id'] ?? 0)));
        }
        $postedProjectId = $projectIds->count() === 1 ? (string) $projectIds->first() : null;
        $postedLines = $this->postedLines($period['start'], $period['end'], $postedProjectId, null, $period['fiscal_year_id'], $relationNo ?: null);
        $budgetRows = $this->applyPeriodActuals($budgetRows->all(), $postedLines);
        $totals = $this->budgetTotals($budgetRows);

        $donorSummaries = $donors->map(function ($donor) use ($budgetRows) {
            $donorLines = collect($budgetRows)->filter(fn ($r) => ($r['donor']['id'] ?? null) == $donor->id);
            $approved = (float) $donorLines->sum('approved_budget');
            $actual = (float) $donorLines->sum('actual');
            $committed = (float) $donorLines->sum('committed');
            $available = (float) $donorLines->sum('available');

            return [
                'id' => $donor->id,
                'code' => $donor->code,
                'name' => $donor->name,
                'type' => $donor->donor_type ?? 'Institutional',
                'fiscal_years' => $donor->grantAgreements->map(fn ($g) => $g->fiscalYear?->year)->filter()->unique()->values()->all(),
                'relation_nos' => $donor->grantAgreements->pluck('relation_no')->filter()->values()->all(),
                'active_grants_count' => $donor->grantAgreements->count(),
                'approved_budget' => round($approved, 2),
                'actual' => round($actual, 2),
                'committed' => round($committed, 2),
                'available' => round($available, 2),
                'utilization_percent' => $approved > 0 ? round((($actual + $committed) / $approved) * 100, 2) : 0,
            ];
        });

        $today = now()->toDateString();
        $deadlineWindowEnd = now()->addDays(60)->toDateString();

        $grantSummaries = $grants->map(function ($grant) use ($budgetRows, $grantDeadlines, $today, $deadlineWindowEnd) {
            $grantLines = collect($budgetRows)->filter(fn ($r) => ($r['grant_agreement']['id'] ?? null) == $grant->id);
            $approved = (float) $grantLines->sum('approved_budget');
            $actual = (float) $grantLines->sum('actual');
            $committed = (float) $grantLines->sum('committed');
            $available = (float) $grantLines->sum('available');
            $grantTotal = $approved > 0 ? $approved : (float) $grant->total_amount;

            $deadlines = $grantDeadlines->get($grant->id, collect())->map(function ($deadline) {
                return [
                    'id' => $deadline->id,
                    'report_type' => $deadline->report_type,
                    'period_label' => $deadline->period_label,
                    'due_date' => $deadline->due_date?->toDateString(),
                    'status' => $deadline->status,
                ];
            })->values();
            $upcomingDeadlines = $deadlines->filter(fn (array $deadline) =>
                $deadline['due_date'] &&
                $deadline['due_date'] >= $today &&
                $deadline['due_date'] <= $deadlineWindowEnd &&
                ! in_array($deadline['status'], ['submitted'], true)
            )->values();

            return [
                'id' => $grant->id,
                'fiscal_year' => $grant->fiscalYear?->year ?? ($grant->projects->pluck('fiscalYears')->flatten()->pluck('year')->filter()->unique()->implode(', ') ?: null),
                'relation_no' => $grant->relation_no ?? $grant->projects->first()?->relation_no,
                'project_ids' => $grant->projects->pluck('id')->values()->all(),
                'grant_no' => $grant->grant_no,
                'agreement_name' => $grant->agreement_name,
                'donor_name' => $grant->donor?->name ?? '-',
                'start_date' => $grant->start_date?->toDateString(),
                'end_date' => $grant->end_date?->toDateString(),
                'donor_fiscal_calendar' => $grant->donor_fiscal_calendar ?: 'JAN_DEC',
                'approved_budget' => round($grantTotal, 2),
                'grant_value' => round((float) $grant->grant_value, 2),
                'actual' => round($actual, 2),
                'committed' => round($committed, 2),
                'available' => round($available, 2),
                // Cash position is the currently available grant balance after
                // actual spending and committed spending have been deducted.
                'cash_position' => round($available, 2),
                'utilization_percent' => $grantTotal > 0
                    ? round((($actual + $committed) / $grantTotal) * 100, 2)
                    : 0,
                'status' => $grant->status ?? 'active',
                'reporting_deadline' => $upcomingDeadlines->first()['due_date'] ?? $deadlines->first()['due_date'] ?? null,
                'upcoming_deadlines' => $upcomingDeadlines->all(),
                'reporting_deadlines' => $deadlines->all(),
            ];
        });

        $endingSoon = $grantSummaries->filter(fn (array $grant) => $grant['end_date'] && $grant['end_date'] >= now()->toDateString() && $grant['end_date'] <= now()->addDays(60)->toDateString())->count();
        $reportingSoon = $grantSummaries->filter(fn (array $grant) => $grant['reporting_deadline'] && $grant['reporting_deadline'] >= now()->toDateString() && $grant['reporting_deadline'] <= now()->addDays(60)->toDateString())->count();
        $grantOutput = $grantSummaries;
        $grantMeta = null;
        if ($request->has('page') || $request->has('per_page')) {
            $term = strtolower(trim((string) $request->input('search', '')));
            if ($term !== '') {
                $grantOutput = $grantOutput->filter(fn (array $grant) => str_contains(strtolower(implode(' ', array_filter([$grant['grant_no'], $grant['agreement_name'], $grant['donor_name'], $grant['relation_no']]))), $term))->values();
            }
            $sort = $request->input('sort', 'newest');
            $grantOutput = $sort === 'oldest' ? $grantOutput->sortBy('start_date')->values() : $grantOutput->sortByDesc('start_date')->values();
            $perPage = min(100, max(1, (int) $request->input('per_page', 10)));
            $page = max(1, (int) $request->input('page', 1));
            $total = $grantOutput->count();
            $grantOutput = $grantOutput->forPage($page, $perPage)->values();
            $grantMeta = ['current_page' => $page, 'last_page' => max(1, (int) ceil($total / $perPage)), 'per_page' => $perPage, 'total' => $total];
        }

        return response()->json([
            'success' => true,
            'scope' => [
                'relation_no' => $relationNo ?: null,
                'project_id' => $projectId,
                'grant_agreement_id' => $grantAgreementId,
            ],
            'period' => $period['label'],
            'donor_fiscal_calendar' => $period['donor_fiscal_calendar'],
            'summary' => [
                'total_donors' => $donors->count(),
                'total_grants' => $grants->count(),
                'total_budget' => $totals['approved_budget'],
                'total_grant_value' => round((float) $grants->sum('grant_value'), 2),
                'total_actual' => $totals['actual'],
                'total_committed' => $totals['committed'],
                'total_available' => $totals['available'],
                'total_cash_position' => $totals['available'],
                'overall_utilization' => $totals['utilization_percent'],
                'grants_ending_soon' => $endingSoon,
                'reporting_deadlines' => $reportingSoon,
                'reporting_overdue' => $overdueCount,
                'reporting_due_soon' => $dueSoonCount,
            ],
            'donors' => $donorSummaries,
            'grants' => $grantOutput,
            'grants_meta' => $grantMeta,
            'cash_positions' => $cashOutput,
            'cash_positions_meta' => $cashMeta,
            'upcoming_deadlines' => $upcomingDeadlines,
        ]);
    }

    /**
     * Grant reporting workspace data. The frontend consumes one governed
     * contract for BVA, projections, variance analysis, expenditure listings,
     * and reporting deadlines instead of rebuilding these values locally.
     */
    public function grantReporting(Request $request, BudgetMonitoringService $budgetService): JsonResponse
    {
        $request->validate([
            'relation_no' => ['nullable', 'string', 'max:100'],
            'project_id' => ['nullable', 'integer'],
            'grant_agreement_id' => ['nullable', 'integer'],
        ]);
        $period = $this->donorPeriod($request);
        $filters = $request->only(['fiscal_year_id', 'start_date', 'end_date', 'donor_id', 'grant_agreement_id', 'program_id', 'project_id', 'currency_id', 'relation_no']);
        $budgetRows = $budgetService->summary(array_filter($filters));
        $postedLines = $this->postedLines($period['start'], $period['end'], $request->input('project_id'), null, $period['fiscal_year_id'], $request->input('relation_no'), $request->input('grant_agreement_id'));
        $budgetRows = $this->applyPeriodActuals($budgetRows->all(), $postedLines);
        $totals = $this->budgetTotals($budgetRows);

        $deadlines = GrantReportingDeadline::query()
            ->with(['grantAgreement' => fn ($q) => $q->withoutGlobalScope('fiscal_year_context')->select(['id', 'grant_no', 'relation_no', 'agreement_name'])])
            ->when($request->filled('grant_agreement_id'), fn (Builder $q) => $q->where('grant_agreement_id', $request->integer('grant_agreement_id')))
            ->when($request->filled('relation_no'), fn (Builder $q) => $q->whereHas('grantAgreement', fn (Builder $grant) => $grant->withoutGlobalScope('fiscal_year_context')->where('relation_no', $request->string('relation_no')->trim()->toString())))
            ->orderBy('due_date')
            ->get()
            ->map(fn (GrantReportingDeadline $deadline) => [
                'id' => $deadline->id,
                'report_type' => $deadline->report_type,
                'due_date' => $deadline->due_date?->toDateString(),
                'status' => $deadline->status,
                'days_remaining' => $deadline->due_date ? now()->startOfDay()->diffInDays($deadline->due_date, false) : null,
                'period' => $deadline->notes,
                'notes' => $deadline->notes,
                'grant' => $deadline->grantAgreement?->grant_no ?: $deadline->grantAgreement?->agreement_name,
                'relation_no' => $deadline->grantAgreement?->relation_no ?: $request->input('relation_no'),
            ])->values()->all();

        $bva = collect($budgetRows)->map(fn (array $row) => [
            'budget_line_id' => $row['budget_line_id'] ?? null,
            'relation_no' => $row['relation_no'] ?? $request->input('relation_no'),
            'project' => $row['project']['name'] ?? 'Operasional / Non-Project',
            'grant' => $row['grant_agreement']['code'] ?? ($row['grant_agreement']['name'] ?? 'Dana Operasional / Non-Grant'),
            'budget' => round((float) ($row['approved_budget'] ?? 0), 2),
            'actual' => round((float) ($row['actual'] ?? 0), 2),
            'committed' => round((float) ($row['committed'] ?? 0), 2),
            'variance' => round((float) ($row['available'] ?? 0), 2),
            'utilization_percent' => (float) ($row['utilization_percent'] ?? 0),
            'status' => $row['status'] ?? 'healthy',
        ])->values()->all();

        $expenditures = $postedLines
            ->filter(fn (JournalLine $line) => $line->account?->account_type === 'expense')
            ->map(fn (JournalLine $line) => [
                'date' => $line->journal?->journal_date?->toDateString(),
                'reference' => $line->journal?->reference ?: $line->journal?->journal_number,
                'description' => $line->journal?->description ?: $line->account?->name,
                'donor' => $line->donor?->name,
                'grant' => $line->project?->grantAgreement?->grant_no ?: $line->project?->grantAgreement?->agreement_name,
                'project' => $line->project?->name,
                'amount' => round((float) $line->debit - (float) $line->credit, 2),
                'account' => $line->account?->name,
                'account_code' => $line->account?->code,
                'status' => $line->journal?->status,
                'relation_no' => $line->relation_no ?: $line->project?->relation_no ?: $line->project?->grantAgreement?->relation_no,
            ])->sortByDesc('date')->values()->take(100)->all();

        $deadlineOverdue = collect($deadlines)
            ->filter(fn (array $deadline) => $deadline['status'] === 'overdue' || ($deadline['days_remaining'] !== null && $deadline['days_remaining'] < 0))
            ->count();
        $bankBalances = BankTransaction::query()
            ->selectRaw('bank_account_id, COALESCE(SUM(debit - credit), 0) as balance')
            ->groupBy('bank_account_id')
            ->pluck('balance', 'bank_account_id');
        $linkedBanking = \App\Models\Master\GrantAgreement::query()
            ->when($request->filled('relation_no') || $request->filled('grant_agreement_id') || $request->filled('project_id'), fn (Builder $q) => $q->withoutGlobalScope('fiscal_year_context'))
            ->with([
                'bankAccount:id,bank_name,account_number,account_name,currency_id',
                'currency:id,code',
                'projects' => fn ($q) => $q->withoutGlobalScope('fiscal_year_context')->select(['id', 'grant_agreement_id', 'code', 'name', 'relation_no', 'bank_account_id']),
                'projects.bankAccount:id,bank_name,account_number,account_name,currency_id',
            ])
            ->when($request->filled('grant_agreement_id'), fn (Builder $q) => $q->whereKey($request->integer('grant_agreement_id')))
            ->when($request->filled('relation_no'), function (Builder $q) use ($request) {
                $relationNo = $request->string('relation_no')->trim()->toString();
                $q->where(function (Builder $scope) use ($relationNo) {
                    $scope->where('relation_no', $relationNo)
                        ->orWhereHas('projects', fn (Builder $project) => $project->withoutGlobalScope('fiscal_year_context')->where('relation_no', $relationNo));
                });
            })
            ->where(function (Builder $q) {
                $q->whereNotNull('bank_account_id')->orWhereHas('projects', fn (Builder $project) => $project->whereNotNull('bank_account_id'));
            })
            ->get()
            ->flatMap(fn ($grant) => ($grant->projects->isNotEmpty() ? $grant->projects : collect([null]))->map(function ($project) use ($grant, $bankBalances) {
                $bank = $project?->bankAccount ?: $grant->bankAccount;
                return [
                    'relation_no' => $project?->relation_no ?: $grant->relation_no,
                    'grant_agreement_id' => $grant->id,
                    'project_id' => $project?->id,
                    'project' => $project?->name,
                    'grant' => $grant->grant_no,
                    'grant_name' => $grant->agreement_name,
                    'bank_account_id' => $bank?->id,
                    'banking_source' => $project?->bankAccount ? 'project' : 'grant',
                    'bank_name' => $bank?->bank_name,
                    'account_name' => $bank?->account_name,
                    'account_number' => $bank?->account_number,
                    'currency' => $grant->currency?->code,
                    'balance' => round((float) ($bankBalances[$bank?->id] ?? 0), 2),
                ];
            }))->values()->all();
        $tableKey = in_array($request->input('table'), ['bva', 'expenditures', 'banking'], true) ? $request->input('table') : null;
        $tableSource = $tableKey === 'bva' ? collect($bva) : ($tableKey === 'expenditures' ? collect($expenditures) : collect($linkedBanking));
        $tableSearch = trim((string) $request->input('search', ''));
        $tableStatus = trim((string) $request->input('status', ''));
        if ($tableKey) {
            $tableSource = $tableSource->filter(function (array $row) use ($tableSearch, $tableStatus) {
                if ($tableStatus !== '' && strtoupper($tableStatus) !== 'ALL' && strtolower((string) ($row['status'] ?? '')) !== strtolower($tableStatus)) return false;
                if ($tableSearch === '') return true;
                $haystack = collect([$row['project'] ?? null, $row['grant'] ?? null, $row['description'] ?? null, $row['reference'] ?? null, $row['account'] ?? null, $row['account_code'] ?? null, $row['relation_no'] ?? null, $row['bank_name'] ?? null, $row['account_number'] ?? null])->filter()->implode(' ');
                return str_contains(strtolower($haystack), strtolower($tableSearch));
            })->values();
        }
        $tablePerPage = min(100, max(1, (int) $request->input('per_page', 10)));
        $tablePage = max(1, (int) $request->input('page', 1));
        $tableTotal = $tableSource->count();
        $tableData = $tableKey ? $tableSource->forPage($tablePage, $tablePerPage)->values()->all() : [];
        return response()->json([
            'success' => true,
            'relation_no' => $request->input('relation_no'),
            'scope' => [
                'relation_no' => $request->input('relation_no'),
                'grant_agreement_id' => $request->input('grant_agreement_id'),
                'project_id' => $request->input('project_id'),
                'fiscal_year_id' => $period['fiscal_year_id'],
            ],
            'period' => $period['label'],
            'donor_fiscal_calendar' => $period['donor_fiscal_calendar'],
            'summary' => [
                'approved_budget' => $totals['approved_budget'],
                'actual' => $totals['actual'],
                'committed' => $totals['committed'],
                'available' => $totals['available'],
                'utilization_percent' => $totals['utilization_percent'],
                'projected_total' => round($totals['actual'] + $totals['committed'], 2),
                'deadline_total' => count($deadlines),
                'deadline_overdue' => (int) $deadlineOverdue,
            ],
            'bva' => $bva,
            'variance' => collect($bva)->sortByDesc(fn (array $row) => abs($row['variance']))->values()->take(20)->all(),
            'projections' => collect($bva)->map(fn (array $row) => [
                'project' => $row['project'],
                'budget' => $row['budget'],
                'projected' => round($row['actual'] + $row['committed'], 2),
                'remaining' => $row['variance'],
            ])->values()->take(20)->all(),
            'expenditures' => $expenditures,
            'deadlines' => $deadlines,
            'banking' => $linkedBanking,
            'table_data' => $tableData,
            'table_meta' => $tableKey ? [
                'current_page' => $tablePage,
                'last_page' => max(1, (int) ceil($tableTotal / $tablePerPage)),
                'per_page' => $tablePerPage,
                'total' => $tableTotal,
            ] : null,
        ]);
    }

    public function reports(Request $request, BudgetMonitoringService $budgetService): JsonResponse
    {
        $request->validate([
            'relation_no' => ['nullable', 'string', 'max:100'],
            'project_id' => ['nullable', 'integer', 'exists:projects,id'],
            'grant_agreement_id' => ['nullable', 'integer', 'exists:grant_agreements,id'],
            'budget_line_id' => ['nullable', 'integer', 'exists:budget_lines,id'],
            'fiscal_year_id' => ['nullable', 'integer', 'exists:fiscal_years,id'],
        ]);
        $period = $this->period($request);
        if (! app(DataScopeService::class)->canAccessAll($request->user())) {
            return $this->personalReports($request, $period);
        }

        $projectId = $request->input('project_id');
        $budgetLineId = $request->input('budget_line_id');
        $relationNo = trim((string) $request->input('relation_no')) ?: null;
        $grantAgreementId = $request->input('grant_agreement_id');
        $budgetRows = $budgetService->summary([
            ...$request->only(['project_id', 'grant_agreement_id', 'budget_category_id', 'budget_line_id', 'fiscal_year_id']),
            'relation_no' => $relationNo,
        ]);
        $postedLines = $this->postedLines($period['start'], $period['end'], $projectId, $budgetLineId, $period['fiscal_year_id'], $relationNo, $grantAgreementId);
        $budgetRows = $this->applyPeriodActuals($budgetRows->all(), $postedLines);
        $isScoped = $relationNo || $projectId || $grantAgreementId || $budgetLineId;
        $financialStatement = $this->financialStatement($postedLines, ! $isScoped);
        $isProjectReport = $request->is('api/v1/reports/project');
        $scopedTransactions = $postedLines
            ->filter(fn (JournalLine $line) => $line->account?->account_type === 'expense')
            ->sortByDesc(fn (JournalLine $line) => $line->journal?->journal_date)
            ->take(100)
            ->map(function (JournalLine $line) {
                $project = $line->project ?: $line->budgetLine?->project;
                $grant = $line->grantAgreement ?: ($project?->grantAgreement ?: $line->budgetLine?->grantAgreement);
                $donor = $line->donor ?: $grant?->donor;
                $bank = $project?->bankAccount ?: $grant?->bankAccount;

                return [
                    'date' => $line->journal?->journal_date?->toDateString(),
                    'reference' => $line->journal?->reference ?: $line->journal?->journal_number,
                    'description' => $line->line_description ?: $line->journal?->description,
                    'status' => $line->journal?->status,
                    'amount' => round((float) $line->debit - (float) $line->credit, 2),
                    'relation_no' => $line->relation_no ?: ($project?->relation_no ?: ($line->grantAgreement?->relation_no ?: $line->budgetLine?->relation_no)),
                    'project_id' => $project?->id,
                    'project' => $project?->name,
                    'project_code' => $project?->code,
                    'grant_agreement_id' => $grant?->id,
                    'grant_agreement' => $grant?->agreement_name,
                    'grant_no' => $grant?->grant_no,
                    'donor_id' => $donor?->id,
                    'donor' => $donor?->name,
                    'budget_line_id' => $line->budget_line_id,
                    'line_code' => $line->budgetLine?->line_code,
                    'coa' => $line->account ? [
                        'id' => $line->account->id,
                        'code' => $line->account->code,
                        'name' => $line->account->name,
                        'account_type' => $line->account->account_type,
                    ] : null,
                    'bank_account' => $bank ? [
                        'id' => $bank->id,
                        'bank_name' => $bank->bank_name,
                        'account_number' => $bank->account_number,
                        'account_name' => $bank->account_name,
                        'gl_account_id' => $bank->gl_account_id,
                        'gl_account' => $bank->glAccount ? [
                            'id' => $bank->glAccount->id,
                            'code' => $bank->glAccount->code,
                            'name' => $bank->glAccount->name,
                        ] : null,
                    ] : null,
                    'bank_link_source' => $project?->bankAccount ? 'project' : ($grant?->bankAccount ? 'grant_agreement' : null),
                    'bank_link_status' => $bank ? ($bank->gl_account_id ? 'connected' : 'missing_gl_account') : 'unlinked',
                ];
            })
            ->values()
            ->all();
        $projectTransactionsMeta = null;
        if ($isProjectReport) {
            $transactionRows = collect($scopedTransactions);
            if ($request->filled('search')) {
                $needle = strtolower(trim((string) $request->input('search')));
                $transactionRows = $transactionRows->filter(fn (array $row) => collect([$row['reference'] ?? '', $row['description'] ?? '', $row['project'] ?? '', $row['relation_no'] ?? '', $row['grant_agreement'] ?? '', $row['grant_no'] ?? '', $row['status'] ?? ''])->contains(fn ($value) => str_contains(strtolower((string) $value), $needle)));
            }
            $sort = $request->input('sort', 'newest');
            $transactionRows = $transactionRows->sort(function (array $a, array $b) use ($sort) {
                if ($sort === 'amount_high') return (float) ($b['amount'] ?? 0) <=> (float) ($a['amount'] ?? 0);
                if ($sort === 'amount_low') return (float) ($a['amount'] ?? 0) <=> (float) ($b['amount'] ?? 0);
                return strcmp((string) ($b['date'] ?? ''), (string) ($a['date'] ?? ''));
            })->values();
            $perPage = min(max((int) $request->input('per_page', 10), 1), 100);
            $page = max(1, (int) $request->input('page', 1));
            $total = $transactionRows->count();
            $scopedTransactions = $transactionRows->forPage($page, $perPage)->values()->all();
            $projectTransactionsMeta = ['current_page' => $page, 'per_page' => $perPage, 'total' => $total, 'last_page' => max(1, (int) ceil($total / $perPage))];
        }

        $paginatedTransactions = $this->recentTransactions(
            $period['start'],
            $period['end'],
            ($request->is('api/v1/reports/management') || $request->is('api/v1/reports/budget')) ? $request : null,
        );

        return response()->json([
            'success' => true,
            'period' => $period['label'],
            'scope' => [
                'relation_no' => $relationNo,
                'project_id' => $projectId ? (int) $projectId : null,
                'grant_agreement_id' => $grantAgreementId ? (int) $grantAgreementId : null,
                'budget_line_id' => $budgetLineId ? (int) $budgetLineId : null,
                'fiscal_year_id' => $period['fiscal_year_id'],
            ],
            'financial_statement' => $financialStatement,
            'profit_loss' => ['rows' => collect($financialStatement['rows'])->filter(fn (array $row) => in_array(strtolower((string) ($row['account_type'] ?? '')), ['revenue', 'income', 'expense'], true))->values()->all()],
            'balance_sheet' => $this->balanceSheetData(
                $request->input('as_of', $period['end']?->toDateString()),
                $period['fiscal_year_id'],
                $request->integer('project_id') ?: null,
                $relationNo,
                $grantAgreementId,
                $request->input('table_page'),
                $request->input('table_per_page'),
                $request->input('table_search'),
                $request->input('table_sort'),
            ),
            'budget_vs_actual' => [
                'totals' => $this->budgetTotals($budgetRows),
                'rows' => array_values(collect($budgetRows)->map(fn (array $row) => [
                    'budget_line_id' => $row['budget_line_id'],
                    'relation_no' => $row['relation_no'],
                    'line_code' => $row['line_code'],
                    'description' => $row['description'],
                    'donor' => $row['donor']['name'] ?? '-',
                    'program' => $row['program']['name'] ?? '-',
                    'project' => $row['project']['name'] ?? '-',
                    'project_id' => $row['project']['id'] ?? null,
                    'project_code' => $row['project']['code'] ?? null,
                    'grant_agreement_id' => $row['grant_agreement']['id'] ?? null,
                    'grant_agreement' => $row['grant_agreement']['name'] ?? '-',
                    'gl_account' => $row['gl_account'] ?? null,
                    'bank_account' => $row['bank_account'] ?? null,
                    'bank_link_source' => $row['bank_link_source'] ?? null,
                    'bank_link_status' => $row['bank_link_status'] ?? 'unlinked',
                    'approved_budget' => $row['approved_budget'],
                    'actual' => $row['actual'],
                    'committed' => $row['committed'],
                    'available' => $row['available'],
                    'utilization_percent' => $row['utilization_percent'],
                    'status' => $row['status'],
                ])->all()),
            ],
            'ap_aging' => $this->apAging($period['end']),
            'ar_aging' => $this->arAging($period['end']),
            'cash_bank' => $this->cashBank($period['start'], $period['end']),
            'procurement' => $this->procurementReport(),
            'expense' => $this->expenseReport(),
            'my_requests' => $this->expenseReportWorkspace($request, $period),
            'historical_expenses' => $this->historicalExpenseReport($request, $period),
            'cash_advance_settlement' => $this->cashAdvanceSettlementReport($request, $period),
            'recent_transactions' => ($isScoped || $isProjectReport)
                ? $scopedTransactions
                : $paginatedTransactions['data'],
            'recent_transactions_meta' => ($isScoped || $isProjectReport) ? null : $paginatedTransactions['meta'],
            'project_transactions_meta' => $projectTransactionsMeta,
        ]);
    }

    /**
     * A staff member may have reports.view for their operational report, but
     * must not receive organisation-wide AP, AR, bank, donor, or GL values.
     */
    private function personalReports(Request $request, array $period): JsonResponse
    {
        $expenses = ExpenseRequest::query()
            ->where('requester_id', $request->user()->id)
            ->when($period['start'], fn (Builder $q) => $q->whereDate('request_date', '>=', $period['start']))
            ->when($period['end'], fn (Builder $q) => $q->whereDate('request_date', '<=', $period['end']))
            ->latest('id')
            ->get();

        $total = (float) $expenses->sum('total_amount');
        $rows = $expenses->map(fn (ExpenseRequest $expense) => [
            'request_id' => $expense->id,
            'reference' => $expense->request_number,
            'date' => $expense->request_date?->toDateString(),
            'description' => $expense->description,
            'status' => $expense->status,
            'amount' => (float) $expense->total_amount,
        ])->values();

        return response()->json([
            'success' => true,
            'scope' => 'personal',
            'period' => $period['label'],
            'financial_statement' => ['rows' => [], 'totals_by_type' => []],
            'balance_sheet' => ['rows' => [], 'totals_by_type' => []],
            'budget_vs_actual' => ['totals' => ['approved_budget' => 0, 'actual' => 0, 'committed' => 0, 'available' => 0, 'utilization_percent' => 0], 'rows' => []],
            'ap_aging' => ['buckets' => []],
            'ar_aging' => ['buckets' => []],
            'cash_bank' => ['total_balance' => 0, 'accounts' => []],
            'procurement' => ['summary' => [], 'rows' => []],
            'expense' => ['total' => $total, 'rows' => $rows],
            'my_requests' => $this->expenseReportWorkspace($request, $period),
            'historical_expenses' => ['total' => $total, 'rows' => $rows],
            'cash_advance_settlement' => $this->cashAdvanceSettlementReport($request, $period),
            'recent_transactions' => $rows,
        ]);
    }

    /**
     * Expense and approval data used by the Expenses & Approvals report cards.
     * The fixed stage names are the business workflow; every status, amount,
     * actor, journal reference, and date below comes from the accounting data.
     */
    private function expenseReportWorkspace(Request $request, array $period): array
    {
        $query = ExpenseRequest::query()
            ->with(['requester:id,name', 'project:id,code,name', 'donor:id,code,name', 'cashAdvanceReturns', 'cashAdvanceReimbursements', 'payments:id,expense_request_id,payment_number,payment_date,amount,status,reference'])
            ->when(! app(DataScopeService::class)->canAccessAll($request->user()), fn (Builder $q) => $q->where('requester_id', $request->user()->id))
            ->when($period['start'], fn (Builder $q) => $q->whereDate('request_date', '>=', $period['start']))
            ->when($period['end'], fn (Builder $q) => $q->whereDate('request_date', '<=', $period['end']))
            ->latest('id');

        $expenses = $query->limit(200)->get();
        $runs = ApprovalWorkflowRun::query()
            ->with(['actions.approvalMatrix', 'actions.actionBy:id,name'])
            ->where('module', 'expense')
            ->where('approvable_type', ExpenseRequest::class)
            ->whereIn('approvable_id', $expenses->pluck('id'))
            ->get()->keyBy('approvable_id');

        $rows = $expenses->map(fn (ExpenseRequest $expense) => $this->reportExpenseRow($expense, $runs->get($expense->id)))->values();
        $cash = $rows->filter(fn (array $row) => $row['expense_type'] === 'cash_advance')->values();

        return [
            'total' => (float) $expenses->sum('total_amount'),
            'count' => $expenses->count(),
            'rows' => $rows->all(),
            'stages' => ['Submitted', 'Budget Holder', 'Finance Verification', 'Manager Verification', 'Approved', 'Payment', 'Paid'],
            'cash_advance_count' => $cash->count(),
        ];
    }

    private function historicalExpenseReport(Request $request, array $period): array
    {
        $workspace = $this->expenseReportWorkspace($request, $period);
        return ['total' => $workspace['total'], 'count' => $workspace['count'], 'rows' => $workspace['rows']];
    }

    private function cashAdvanceSettlementReport(Request $request, array $period): array
    {
        $workspace = $this->expenseReportWorkspace($request, $period);
        $rows = collect($workspace['rows'])->filter(fn (array $row) => $row['expense_type'] === 'cash_advance')->values();
        return [
            'total_requested' => round((float) $rows->sum('amount'), 2),
            'total_paid' => round((float) $rows->sum('paid_amount'), 2),
            'total_settled' => round((float) $rows->sum('settled_amount'), 2),
            'total_outstanding' => round((float) $rows->sum('staff_advance_outstanding'), 2),
            'rows' => $rows->all(),
            'accounting_link' => 'Payment, settlement journal, bank transaction, and reimbursement records are linked by the backend.',
        ];
    }

    private function reportExpenseRow(ExpenseRequest $expense, ?ApprovalWorkflowRun $run): array
    {
        $status = (string) $expense->status;
        $payment = $expense->payments->sortByDesc('payment_date')->first();
        $isPaid = in_array($status, ['paid'], true) || $payment?->status === 'paid' || ((float) $expense->paid_amount >= (float) $expense->total_amount && (float) $expense->total_amount > 0);
        $actions = collect($run?->actions ?? []);
        $levelOne = $actions->firstWhere('level', 1);
        $levelTwo = $actions->firstWhere('level', 2);
        $levelOneDone = $levelOne && $levelOne->status === 'approved';
        $levelTwoDone = $levelTwo && $levelTwo->status === 'approved';
        $timeline = [
            ['key' => 'submitted', 'label' => 'Submitted', 'state' => $status === 'draft' ? 'pending' : 'completed', 'date' => $expense->submitted_at ? CarbonImmutable::parse($expense->submitted_at)->toISOString() : null, 'actor' => null],
            ['key' => 'budget_holder', 'label' => 'Budget Holder', 'state' => $levelOneDone || in_array($status, ['verified', 'approved', 'posted', 'paid'], true) ? 'completed' : ($status === 'submitted' ? 'current' : 'pending'), 'date' => $levelOne?->action_at ? CarbonImmutable::parse($levelOne->action_at)->toISOString() : null, 'actor' => $levelOne?->actionBy?->name],
            ['key' => 'finance_verification', 'label' => 'Finance Verification', 'state' => in_array($status, ['verified', 'approved', 'posted', 'paid'], true) ? 'completed' : ($status === 'submitted' ? 'current' : 'pending'), 'date' => $expense->verified_at ? CarbonImmutable::parse($expense->verified_at)->toISOString() : null, 'actor' => $expense->verified_by],
            ['key' => 'manager_verification', 'label' => 'Manager Verification', 'state' => $levelTwoDone || in_array($status, ['approved', 'posted', 'paid'], true) ? 'completed' : ($status === 'verified' ? 'current' : 'pending'), 'date' => $levelTwo?->action_at ? CarbonImmutable::parse($levelTwo->action_at)->toISOString() : null, 'actor' => $levelTwo?->actionBy?->name],
            ['key' => 'approved', 'label' => 'Approved', 'state' => in_array($status, ['approved', 'posted', 'paid'], true) ? 'completed' : ($status === 'verified' ? 'current' : 'pending'), 'date' => $expense->approved_at ? CarbonImmutable::parse($expense->approved_at)->toISOString() : null, 'actor' => $expense->approved_by],
            ['key' => 'payment', 'label' => 'Payment', 'state' => $payment || in_array($status, ['posted', 'paid'], true) ? 'completed' : ($status === 'approved' ? 'current' : 'pending'), 'date' => $payment?->payment_date ? CarbonImmutable::parse($payment->payment_date)->toISOString() : null, 'actor' => $payment?->payment_number],
            ['key' => 'paid', 'label' => 'Paid', 'state' => $isPaid ? 'completed' : ($status === 'posted' ? 'current' : 'pending'), 'date' => $payment?->payment_date ? CarbonImmutable::parse($payment->payment_date)->toISOString() : null, 'actor' => $payment?->reference],
        ];
        if ($status === 'rejected') {
            foreach ($timeline as &$stage) if ($stage['state'] !== 'completed') $stage['state'] = 'rejected';
            unset($stage);
        }

        $returned = (float) $expense->cashAdvanceReturns->where('status', 'received')->sum('return_amount');
        return [
            'id' => $expense->id,
            'reference' => $expense->request_number,
            'date' => $expense->request_date?->toDateString(),
            'description' => $expense->description,
            'status' => $status,
            'expense_type' => $expense->expense_type,
            'amount' => (float) $expense->total_amount,
            'paid_amount' => (float) ($expense->paid_amount ?? 0),
            'settled_amount' => (float) ($expense->settled_amount ?? 0),
            'staff_advance_outstanding' => max(0, round((float) ($expense->paid_amount ?? 0) - (float) ($expense->settled_amount ?? 0) - $returned, 2)),
            'settlement_state' => $expense->settlement_state ?? $expense->settlement_status,
            'settlement_due_date' => $expense->settlement_due_date?->toDateString(),
            'project' => $expense->project?->name,
            'donor' => $expense->donor?->name,
            'requester' => $expense->requester?->name,
            'journal_id' => $expense->journal_id,
            'settlement_journal_id' => $expense->settlement_journal_id,
            'payment_number' => $payment?->payment_number,
            'payment_reference' => $payment?->reference,
            'payment_date' => $payment?->payment_date?->toDateString(),
            'timeline' => $timeline,
        ];
    }

    /**
     * Returns cumulative balance sheet balances. Depreciation journals posted by
     * FixedAssetController are included automatically in the asset and expense
     * account balances, so the report always reflects the current net book value.
     */
    public function balanceSheet(Request $request): JsonResponse
    {
        if (! app(DataScopeService::class)->canAccessAll($request->user())) {
            return response()->json([
                'success' => true,
                'scope' => 'personal',
                'as_of' => $request->filled('as_of') ? CarbonImmutable::parse($request->string('as_of'))->toDateString() : CarbonImmutable::now()->toDateString(),
                'data' => ['rows' => [], 'totals_by_type' => []],
            ]);
        }

        $asOf = $request->filled('as_of')
            ? CarbonImmutable::parse($request->string('as_of'))->endOfDay()
            : CarbonImmutable::now()->endOfDay();

        return response()->json([
            'success' => true,
            'as_of' => $asOf->toDateString(),
            'data' => $this->balanceSheetData(
                $asOf->toDateString(),
                $request->integer('fiscal_year_id') ?: null,
                $request->integer('project_id') ?: null,
            ),
        ]);
    }

    /** Export the same filtered report data used by the on-screen report. */
    public function exportStandard(Request $request, string $report, string $format): Response|StreamedResponse
    {
        $this->ensureExportScope($request);
        abort_unless(in_array($report, ['profit-loss', 'balance-sheet', 'aging', 'cash-bank', 'procurement', 'donor-grant'], true), 404);
        abort_unless(in_array($format, ['csv', 'xlsx', 'pdf'], true), 422, 'Format export tidak didukung.');

        if ($report === 'profit-loss') {
            $period = $this->period($request);
            $projectId = $request->input('project_id');
            $rows = collect($this->financialStatement($this->postedLines($period['start'], $period['end'], $projectId, null, $period['fiscal_year_id']), ! $projectId)['rows'])
                ->filter(fn (array $row) => in_array(strtolower((string) ($row['account_type'] ?? '')), ['revenue', 'income', 'expense'], true))->values()->all();
            $title = 'Profit & Loss';
            $filename = 'laporan-laba-rugi-'.now()->format('Ymd_His');
            $pdfData = ['rows' => collect($rows), 'period_label' => $this->periodLabel($period)];
        } elseif ($report === 'balance-sheet') {
            $asOf = $request->filled('as_of') ? CarbonImmutable::parse($request->string('as_of'))->toDateString() : CarbonImmutable::now()->toDateString();
            $data = $this->balanceSheetData(
                $asOf,
                $request->integer('fiscal_year_id') ?: null,
                $request->integer('project_id') ?: null,
            );
            $rows = $data['accounts'];
            $title = 'Balance Sheet';
            $filename = 'neraca-'.$asOf.'-'.now()->format('His');
            $pdfData = ['data' => $data, 'as_of' => $asOf];
        } elseif ($report === 'aging') {
            $asOf = $request->filled('as_of') ? CarbonImmutable::parse($request->string('as_of')) : CarbonImmutable::now();
            $ap = $this->apAging($asOf)['rows']; $ar = $this->arAging($asOf)['rows'];
            $rows = collect($ap)->map(fn ($row) => ['direction' => 'AP', ...$row])->merge(collect($ar)->map(fn ($row) => ['direction' => 'AR', ...$row]))->values()->all();
            $title = 'Aging'; $filename = 'aging-'.$asOf->toDateString(); $pdfData = null;
        } elseif ($report === 'cash-bank') {
            $period = $this->period($request); $rows = $this->cashBank($period['start'], $period['end'])['rows'];
            $title = 'Cash Bank'; $filename = 'cash-bank-'.now()->format('Ymd_His'); $pdfData = null;
        } elseif ($report === 'procurement') {
            $summary = $this->procurementReport();
            $rows = collect($summary['purchase_requests'])->map(fn ($total, $status) => ['section' => 'Purchase Requests', 'status' => $status, 'total' => $total])->merge(collect($summary['purchase_orders'])->map(fn ($total, $status) => ['section' => 'Purchase Orders', 'status' => $status, 'total' => $total]))->push(['section' => 'Commitments', 'status' => 'open', 'total' => $summary['commitments_open']])->values()->all();
            $title = 'Procurement'; $filename = 'procurement-'.now()->format('Ymd_His'); $pdfData = null;
        } else {
            $payload = $this->donorDashboard($request, app(BudgetMonitoringService::class))->getData(true);
            $rows = collect($payload['donors'] ?? [])->map(fn ($row) => ['section' => 'Donor', ...$row])->merge(collect($payload['grants'] ?? [])->map(fn ($row) => ['section' => 'Grant', ...$row]))->values()->all();
            $title = 'Donor Grant'; $filename = 'donor-grant-'.now()->format('Ymd_His'); $pdfData = null;
        }
        $this->auditExport($request, $report.'_'.$format, count($rows));

        $headers = array_keys((array) ($rows[0] ?? ['No data' => '']));
        $normalized = collect($rows)->map(fn ($row) => (array) $row)->values();
        if ($format === 'pdf') {
            $html = '<h1>'.e($title).'</h1><p>'.e($filename).'</p><table border="1" cellpadding="5" cellspacing="0"><thead><tr>'.collect($headers)->map(fn ($header) => '<th>'.e($header).'</th>')->implode('').'</tr></thead><tbody>';
            foreach ($normalized as $row) $html .= '<tr>'.collect($headers)->map(fn ($header) => '<td>'.e((string) ($row[$header] ?? '')).'</td>')->implode('').'</tr>';
            $html .= '</tbody></table>';
            $pdf = app('dompdf.wrapper')->loadHTML('<html><body>'.$html.'</body></html>')->output();
            return response($pdf, 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="'.$filename.'.pdf"',
            ]);
        }
        if ($format === 'csv') {
            return response()->streamDownload(function () use ($normalized, $headers) {
                $handle = fopen('php://output', 'w'); fwrite($handle, "\xEF\xBB\xBF"); fputcsv($handle, $headers);
                foreach ($normalized as $row) fputcsv($handle, array_map(fn ($header) => $row[$header] ?? '', $headers)); fclose($handle);
            }, $filename.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
        }

        $spreadsheet = new Spreadsheet(); $sheet = $spreadsheet->getActiveSheet(); $sheet->setTitle(substr($title, 0, 31));
        $sheet->fromArray([$headers, ...$normalized->map(fn ($row) => array_map(fn ($header) => $row[$header] ?? '', $headers))->all()], null, 'A1');
        $sheet->getStyle('A1:'.$sheet->getHighestColumn().'1')->getFont()->setBold(true); $sheet->freezePane('A2');
        $temp = tempnam(sys_get_temp_dir(), 'kt-report-'); (new Xlsx($spreadsheet))->save($temp);
        return response()->download($temp, $filename.'.xlsx')->deleteFileAfterSend(true);
    }

    public function fxAdjustments(Request $request): JsonResponse
    {
        $rows = Journal::query()->where('status', 'posted')->where('fx_gain_loss', '!=', 0)
            ->when($request->filled('fiscal_year_id'), fn (Builder $query) => $query->where('fiscal_year_id', $request->integer('fiscal_year_id')))
            ->latest('journal_date')->limit(500)->get()
            ->map(fn (Journal $journal) => ['id' => $journal->id, 'journal_number' => $journal->journal_number, 'date' => $journal->journal_date?->toDateString(), 'source_type' => $journal->source_type, 'source_id' => $journal->source_id, 'gain_loss' => round((float) $journal->fx_gain_loss, 2), 'currency' => $journal->functional_currency_code, 'rate' => $journal->exchange_rate])->values();
        return response()->json(['success' => true, 'data' => $rows]);
    }

    public function forecast(Request $request): JsonResponse
    {
        if (! app(DataScopeService::class)->canAccessAll($request->user())) {
            return response()->json([
                'success' => true,
                'scope' => 'personal',
                'data' => ['months' => [], 'average_monthly_expense' => 0, 'next_month_projection' => 0, 'method' => 'not_available_for_personal_scope'],
            ]);
        }

        $months = max(3, min(12, (int) $request->input('months', 6)));
        $from = CarbonImmutable::now()->startOfMonth()->subMonths($months - 1);
        $rows = JournalLine::query()->whereHas('journal', fn (Builder $q) => $q->where('status', 'posted')->whereDate('journal_date', '>=', $from)->when($request->filled('fiscal_year_id'), fn (Builder $yearQuery) => $yearQuery->where('fiscal_year_id', $request->integer('fiscal_year_id'))))
            ->when($request->filled('relation_no'), function (Builder $query) use ($request) {
                $relationNo = $request->string('relation_no')->trim()->toString();
                $query->where(function (Builder $scope) use ($relationNo) {
                    $scope->where('relation_no', $relationNo)
                        ->orWhereHas('project', fn (Builder $project) => $project->where('relation_no', $relationNo))
                        ->orWhereHas('grantAgreement', fn (Builder $grant) => $grant->where('relation_no', $relationNo))
                        ->orWhereHas('budgetLine', fn (Builder $budgetLine) => $budgetLine->where('relation_no', $relationNo));
                });
            })
            ->when($request->filled('project_id'), fn (Builder $query) => $query->where('project_id', $request->integer('project_id')))
            ->when($request->filled('grant_agreement_id'), fn (Builder $query) => $query->where('grant_agreement_id', $request->integer('grant_agreement_id')))
            ->with('journal:id,journal_date')->get();
        $monthly = collect(range(0, $months - 1))->mapWithKeys(function ($index) use ($from, $rows) { $month = $from->addMonths($index); $key = $month->format('Y-m'); $value = $rows->filter(fn (JournalLine $line) => $line->journal?->journal_date?->format('Y-m') === $key)->sum(fn (JournalLine $line) => (float) $line->debit - (float) $line->credit); return [$key => round(max(0, $value), 2)]; });
        $average = round($monthly->avg(), 2);
        $quarters = collect($monthly)->groupBy(fn ($value, $key) => CarbonImmutable::parse($key.'-01')->format('Y').' Q'.CarbonImmutable::parse($key.'-01')->quarter)->map(fn ($values, $quarter) => [
            'quarter' => $quarter,
            'actual_expense' => round($values->sum(), 2),
            'forecast_amount' => round($values->avg(), 2),
        ])->values();
        $actualFx = round((float) $rows->where('exchange_rate', '>', 0)->avg('exchange_rate'), 6) ?: 1;
        $manualAmount = $request->filled('manual_amount') ? round((float) $request->input('manual_amount'), 2) : null;
        $manualPercentage = $request->filled('manual_percentage') ? (float) $request->input('manual_percentage') : null;
        $nextProjection = $manualAmount !== null
            ? $manualAmount
            : ($manualPercentage !== null ? round($average * (1 + ($manualPercentage / 100)), 2) : $average);

        $entryQuery = ForecastEntry::query()->with(['grantAgreement:id,grant_no,relation_no,agreement_name', 'project:id,code,relation_no,name', 'currency:id,code,name'])
            ->when($request->filled('fiscal_year_id'), fn (Builder $query) => $query->where('fiscal_year_id', $request->integer('fiscal_year_id')))
            ->when($request->filled('project_id'), fn (Builder $query) => $query->where('project_id', $request->integer('project_id')))
            ->when($request->filled('grant_agreement_id'), fn (Builder $query) => $query->where('grant_agreement_id', $request->integer('grant_agreement_id')))
            ->when($request->filled('relation_no'), function (Builder $query) use ($request) {
                $relationNo = $request->string('relation_no')->trim()->toString();
                $query->where(function (Builder $scope) use ($relationNo) {
                    $scope->whereHas('grantAgreement', fn (Builder $grant) => $grant->where('relation_no', $relationNo))
                        ->orWhereHas('project', fn (Builder $project) => $project->where('relation_no', $relationNo));
                });
            })
            ->latest('period_date');
        $entries = $entryQuery->limit(500)->get();

        return response()->json(['success' => true, 'relation_no' => $request->input('relation_no'), 'scope' => [
            'relation_no' => $request->input('relation_no'),
            'grant_agreement_id' => $request->input('grant_agreement_id'),
            'project_id' => $request->input('project_id'),
            'fiscal_year_id' => $request->input('fiscal_year_id'),
        ], 'data' => [
            'relation_no' => $request->input('relation_no'),
            'months' => $monthly,
            'quarters' => $quarters,
            'average_monthly_expense' => $average,
            'historical_total_expense' => round((float) $monthly->sum(), 2),
            'automatic_projection' => $average,
            'next_month_projection' => $nextProjection,
            'actual_fx_rate' => $actualFx,
            'manual_amount' => $manualAmount,
            'manual_percentage' => $manualPercentage,
            'disbursement_requests' => $entries->where('entry_type', 'disbursement_request')->values(),
            'funds_received' => $entries->where('entry_type', 'funds_received')->values(),
            'method' => $manualAmount !== null || $manualPercentage !== null ? 'historical_plus_manual_override' : 'rolling_average',
        ]]);
    }

    public function forecastEntries(Request $request): JsonResponse
    {
        $entries = ForecastEntry::query()
            ->with(['grantAgreement:id,grant_no,relation_no,agreement_name', 'project:id,code,relation_no,name', 'currency:id,code,name'])
            ->when($request->filled('fiscal_year_id'), fn (Builder $query) => $query->where('fiscal_year_id', $request->integer('fiscal_year_id')))
            ->when($request->filled('entry_type'), fn (Builder $query) => $query->where('entry_type', $request->string('entry_type')))
            ->when($request->filled('project_id'), fn (Builder $query) => $query->where('project_id', $request->integer('project_id')))
            ->when($request->filled('grant_agreement_id'), fn (Builder $query) => $query->where('grant_agreement_id', $request->integer('grant_agreement_id')))
            ->when($request->filled('relation_no'), function (Builder $query) use ($request) {
                $relationNo = $request->string('relation_no')->trim()->toString();
                $query->where(function (Builder $scope) use ($relationNo) {
                    $scope->whereHas('grantAgreement', fn (Builder $grant) => $grant->where('relation_no', $relationNo))
                        ->orWhereHas('project', fn (Builder $project) => $project->where('relation_no', $relationNo));
                });
            })
            ->when($request->filled('search'), function (Builder $query) use ($request) {
                $term = '%'.trim((string) $request->input('search')).'%';
                $query->where(function (Builder $scope) use ($term) { $scope->where('reference', 'like', $term)->orWhere('notes', 'like', $term); });
            });
        $sort = $request->input('sort', 'newest');
        $query = $sort === 'oldest' ? $entries->oldest('period_date')->oldest('id') : $entries->latest('period_date')->latest('id');
        if ($request->has('page') || $request->has('per_page')) {
            $paginator = $query->paginate(min(100, max(1, (int) $request->input('per_page', 10))));
            return response()->json(['success' => true, 'data' => $paginator->items(), 'meta' => ['current_page' => $paginator->currentPage(), 'per_page' => $paginator->perPage(), 'total' => $paginator->total(), 'last_page' => $paginator->lastPage()]]);
        }
        $entries = $query->limit(500)->get();

        return response()->json(['success' => true, 'data' => $entries]);
    }

    public function forecastRules(Request $request): JsonResponse
    {
        $rules = ForecastRule::query()
            ->when($request->filled('fiscal_year_id'), fn (Builder $q) => $q->where('fiscal_year_id', $request->integer('fiscal_year_id')))
            ->when($request->filled('grant_agreement_id'), fn (Builder $q) => $q->where('grant_agreement_id', $request->integer('grant_agreement_id')))
            ->when($request->filled('project_id'), fn (Builder $q) => $q->where('project_id', $request->integer('project_id')))
            ->when($request->filled('relation_no'), fn (Builder $q) => $q->where('relation_no', $request->string('relation_no')->trim()->toString()))
            ->orderBy('cost_category')->get();

        return response()->json(['success' => true, 'data' => $rules]);
    }

    public function storeForecastRules(Request $request): JsonResponse
    {
        $data = $request->validate([
            'fiscal_year_id' => 'nullable|integer|exists:fiscal_years,id',
            'grant_agreement_id' => 'nullable|integer|exists:grant_agreements,id',
            'project_id' => 'nullable|integer|exists:projects,id',
            'relation_no' => 'nullable|string|max:100',
            'rules' => 'required|array',
            'rules.*.cost_category' => 'required|string|max:255',
            'rules.*.direction' => 'required|in:increase,decrease',
            'rules.*.mode' => 'required|in:percentage,idr',
            'rules.*.value' => 'required|numeric|min:0',
        ]);

        $scope = collect($data)->only(['fiscal_year_id', 'grant_agreement_id', 'project_id', 'relation_no'])->all();
        $scope['created_by'] = $request->user()?->id;
        $saved = collect($data['rules'])->map(function (array $rule) use ($scope) {
            $query = ForecastRule::query();
            foreach ($scope as $key => $value) {
                if ($key === 'created_by') continue;
                $value === null ? $query->whereNull($key) : $query->where($key, $value);
            }
            $entry = $query->where('cost_category', $rule['cost_category'])->first() ?? new ForecastRule();
            $entry->fill(array_merge($scope, $rule));
            $entry->save();
            return $entry;
        });

        return response()->json(['success' => true, 'data' => $saved->values()]);
    }

    public function storeForecastEntry(Request $request): JsonResponse
    {
        $data = $request->validate([
            'fiscal_year_id' => 'nullable|integer|exists:fiscal_years,id',
            'grant_agreement_id' => 'nullable|integer|exists:grant_agreements,id',
            'project_id' => 'nullable|integer|exists:projects,id',
            'entry_type' => 'required|in:disbursement_request,funds_received',
            'period_date' => 'required|date',
            'reference' => 'nullable|string|max:80',
            'amount' => 'required|numeric|min:0.01',
            'currency_id' => 'nullable|integer|exists:currencies,id',
            'exchange_rate' => 'required|numeric|min:0.000001',
            'status' => 'nullable|in:draft,submitted,approved,received,cancelled',
            'notes' => 'nullable|string|max:2000',
            'relation_no' => 'nullable|string|max:100',
        ]);
        $project = ! empty($data['project_id'])
            ? \App\Models\Master\Project::query()->with('grantAgreement')->findOrFail($data['project_id'])
            : null;
        $grant = $project?->grantAgreement
            ?: (! empty($data['grant_agreement_id']) ? \App\Models\Master\GrantAgreement::query()->findOrFail($data['grant_agreement_id']) : null);
        if ($project && ! $grant) {
            throw \Illuminate\Validation\ValidationException::withMessages(['project_id' => 'Project harus terhubung ke Grant Agreement.']);
        }
        if ($project && ! empty($data['grant_agreement_id']) && (int) $data['grant_agreement_id'] !== (int) $project->grant_agreement_id) {
            throw \Illuminate\Validation\ValidationException::withMessages(['grant_agreement_id' => 'Grant Agreement tidak sesuai dengan Project.']);
        }
        $expectedRelationNo = $project?->relation_no ?: $grant?->relation_no;
        if ($project && $grant && $project->relation_no && $grant->relation_no && strcasecmp($project->relation_no, $grant->relation_no) !== 0) {
            throw \Illuminate\Validation\ValidationException::withMessages(['project_id' => 'Nomor relasi Project tidak sama dengan Grant Agreement.']);
        }
        if (! empty($data['relation_no']) && $expectedRelationNo && strcasecmp(trim($data['relation_no']), $expectedRelationNo) !== 0) {
            throw \Illuminate\Validation\ValidationException::withMessages(['relation_no' => 'Nomor relasi tidak sesuai dengan Project atau Grant Agreement.']);
        }
        if ($project) {
            $data['grant_agreement_id'] = $project->grant_agreement_id;
        }
        unset($data['relation_no']);
        $data['created_by'] = $request->user()?->id;
        $entry = ForecastEntry::create($data)->load(['grantAgreement:id,grant_no,relation_no,agreement_name', 'project:id,code,relation_no,name', 'currency:id,code,name']);

        return response()->json(['success' => true, 'message' => 'Forecast entry saved.', 'data' => $entry], 201);
    }

    private function period(Request $request): array
    {
        $fiscalYear = $request->filled('fiscal_year_id') ? FiscalYear::query()->find($request->integer('fiscal_year_id')) : null;
        $start = $request->filled('start_date')
            ? CarbonImmutable::parse($request->string('start_date'))->startOfDay()
            : ($fiscalYear?->start_date ? CarbonImmutable::parse($fiscalYear->start_date)->startOfDay() : null);
        $end = $request->filled('end_date')
            ? CarbonImmutable::parse($request->string('end_date'))->endOfDay()
            : ($fiscalYear?->end_date ? CarbonImmutable::parse($fiscalYear->end_date)->endOfDay() : CarbonImmutable::now()->endOfDay());

        return [
            'start' => $start,
            'end' => $end,
            'fiscal_year_id' => $fiscalYear?->id,
            'fiscal_year' => $fiscalYear?->year,
            'label' => [
                'start_date' => $start?->toDateString(),
                'end_date' => $end?->toDateString(),
                'fiscal_year' => $fiscalYear?->year,
            ],
        ];
    }

    /**
     * Donor reports may use a calendar that differs from the organisation's
     * accounting fiscal year. The donor calendar is explicit in the request
     * when selected by the user; when a single grant is selected we inherit
     * its configured calendar. We deliberately do not change the accounting
     * period or journal fiscal-year assignment here.
     */
    private function donorPeriod(Request $request): array
    {
        $period = $this->period($request);
        $calendar = $request->input('donor_fiscal_calendar');

        if (! in_array($calendar, ['JAN_DEC', 'APR_MAR'], true) && $request->filled('grant_agreement_id')) {
            $calendar = \App\Models\Master\GrantAgreement::query()
                ->whereKey($request->integer('grant_agreement_id'))
                ->value('donor_fiscal_calendar');
        }

        $calendar = in_array($calendar, ['JAN_DEC', 'APR_MAR'], true) ? $calendar : 'JAN_DEC';
        if ($calendar !== 'APR_MAR' || ! $period['fiscal_year']) {
            $period['donor_fiscal_calendar'] = $calendar;
            return $period;
        }

        $year = (int) $period['fiscal_year'];
        $period['start'] = CarbonImmutable::create($year, 4, 1)->startOfDay();
        $period['end'] = CarbonImmutable::create($year + 1, 3, 31)->endOfDay();
        $period['label'] = [
            'start_date' => $period['start']->toDateString(),
            'end_date' => $period['end']->toDateString(),
            'fiscal_year' => $period['fiscal_year'],
        ];
        $period['donor_fiscal_calendar'] = $calendar;

        return $period;
    }

    private function ensureExportScope(Request $request): void
    {
        if (! app(DataScopeService::class)->canAccessAll($request->user())) {
            abort(Response::HTTP_FORBIDDEN, 'Export laporan keuangan organisasi tidak tersedia untuk scope personal.');
        }
    }

    private function auditExport(Request $request, string $format, int $rows): void
    {
        \App\Models\AuditLog::create([
            'user_id' => $request->user()->id,
            'module' => 'reports',
            'platform' => strtolower($request->header('X-Client-Platform', 'web')),
            'action' => 'EXPORT',
            'entity_type' => self::class,
            'entity_id' => null,
            'previous_values' => null,
            'new_values' => ['format' => $format, 'rows' => $rows],
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);
    }

    private function periodLabel(array $period): string
    {
        $start = $period['start']?->format('d/m/Y') ?? 'Awal';
        $end = $period['end']?->format('d/m/Y') ?? 'Saat ini';
        return "{$start} s.d. {$end}";
    }

    private function postedLines(?CarbonInterface $start, ?CarbonInterface $end, ?string $projectId = null, ?string $budgetLineId = null, ?int $fiscalYearId = null, ?string $relationNo = null, ?string $grantAgreementId = null)
    {
        return JournalLine::query()
            ->with([
                'journal:id,journal_number,journal_date,status,reference,description',
                'account:id,code,name,account_type,normal_balance',
                'donor:id,code,name',
                'grantAgreement:id,donor_id,bank_account_id,grant_no,relation_no,agreement_name',
                'grantAgreement.donor:id,code,name',
                'grantAgreement.bankAccount:id,bank_name,account_number,account_name,gl_account_id',
                'grantAgreement.bankAccount.glAccount:id,code,name',
                'budgetLine:id,line_code,relation_no,project_id,grant_agreement_id,gl_account_id',
                'budgetLine.glAccount:id,code,name,account_type',
                'budgetLine.grantAgreement:id,donor_id,bank_account_id,grant_no,relation_no,agreement_name',
                'budgetLine.grantAgreement.donor:id,code,name',
                'budgetLine.grantAgreement.bankAccount:id,bank_name,account_number,account_name,gl_account_id',
                'budgetLine.grantAgreement.bankAccount.glAccount:id,code,name',
                'budgetLine.project:id,code,relation_no,name,grant_agreement_id,bank_account_id',
                'budgetLine.project.bankAccount:id,bank_name,account_number,account_name,gl_account_id',
                'budgetLine.project.bankAccount.glAccount:id,code,name',
                'budgetLine.project.grantAgreement:id,donor_id,bank_account_id,grant_no,relation_no,agreement_name',
                'budgetLine.project.grantAgreement.donor:id,code,name',
                'project:id,code,relation_no,name,grant_agreement_id,bank_account_id',
                'project.bankAccount:id,bank_name,account_number,account_name,gl_account_id',
                'project.bankAccount.glAccount:id,code,name',
                'project.grantAgreement:id,donor_id,bank_account_id,grant_no,relation_no,agreement_name',
                'project.grantAgreement.donor:id,code,name',
                'project.grantAgreement.bankAccount:id,bank_name,account_number,account_name,gl_account_id',
                'project.grantAgreement.bankAccount.glAccount:id,code,name',
            ])
            ->whereHas('journal', function (Builder $query) use ($start, $end) {
                $query->where('status', 'posted')
                    ->when($start, fn (Builder $inner) => $inner->whereDate('journal_date', '>=', $start))
                    ->when($end, fn (Builder $inner) => $inner->whereDate('journal_date', '<=', $end));
            })
            ->when($fiscalYearId, fn (Builder $query) => $query->whereHas('journal', fn (Builder $journal) => $journal->where('fiscal_year_id', $fiscalYearId)))
            ->when($projectId, fn (Builder $query) => $query->where(function (Builder $scope) use ($projectId) {
                $scope->where('project_id', $projectId)
                    ->orWhereHas('budgetLine', fn (Builder $budgetLine) => $budgetLine->where('project_id', $projectId));
            }))
            ->when($budgetLineId, fn (Builder $query) => $query->where('budget_line_id', $budgetLineId))
            ->when($grantAgreementId, function (Builder $query) use ($grantAgreementId) {
                $query->where(function (Builder $scope) use ($grantAgreementId) {
                    $scope->where('grant_agreement_id', $grantAgreementId)
                        ->orWhereHas('project', fn (Builder $project) => $project->where('grant_agreement_id', $grantAgreementId))
                        ->orWhereHas('budgetLine', fn (Builder $budgetLine) => $budgetLine->where('grant_agreement_id', $grantAgreementId));
                });
            })
            ->when($relationNo, function (Builder $query) use ($relationNo) {
                $query->where(function (Builder $scope) use ($relationNo) {
                    $scope->where('relation_no', $relationNo)
                        ->orWhereHas('project', fn (Builder $project) => $project->where('relation_no', $relationNo))
                        ->orWhereHas('grantAgreement', fn (Builder $grant) => $grant->where('relation_no', $relationNo))
                        ->orWhereHas('budgetLine', fn (Builder $budgetLine) => $budgetLine->where('relation_no', $relationNo));
                });
            })
            ->get();
    }

    private function budgetTotals(array $rows): array
    {
        $totals = [
            'approved_budget' => round(array_sum(array_column($rows, 'approved_budget')), 2),
            'actual' => round(array_sum(array_column($rows, 'actual')), 2),
            'committed' => round(array_sum(array_column($rows, 'committed')), 2),
            'available' => round(array_sum(array_column($rows, 'available')), 2),
        ];
        $totals['utilization_percent'] = $totals['approved_budget'] > 0
            ? round((($totals['actual'] + $totals['committed']) / $totals['approved_budget']) * 100, 2)
            : 0;

        return $totals;
    }

    private function applyPeriodActuals(array $rows, $postedLines): array
    {
        $actualByBudgetLine = $postedLines
            ->filter(fn (JournalLine $line) => $line->budget_line_id && $line->account?->account_type === 'expense')
            ->groupBy('budget_line_id')
            ->map(fn ($items) => round((float) $items->sum(fn (JournalLine $line) => (float) $line->debit - (float) $line->credit), 2));

        return collect($rows)->map(function (array $row) use ($actualByBudgetLine) {
            $actual = (float) ($actualByBudgetLine[$row['budget_line_id']] ?? 0);
            $approved = (float) $row['approved_budget'];
            $committed = (float) $row['committed'];
            $available = round($approved - $actual - $committed, 2);

            return [
                ...$row,
                'actual' => round($actual, 2),
                'available' => $available,
                'utilization_percent' => $approved > 0 ? round((($actual + $committed) / $approved) * 100, 2) : 0,
                'status' => $available < 0 ? 'over_budget' : ((($actual + $committed) / max($approved, 1)) >= 0.9 ? 'warning' : 'healthy'),
            ];
        })->all();
    }

    private function cashPosition(?CarbonInterface $start, ?CarbonInterface $end, ?int $projectId = null): float
    {
        return (float) BankTransaction::query()
            ->when($start, fn (Builder $query) => $query->whereDate('transaction_date', '>=', $start))
            ->when($end, fn (Builder $query) => $query->whereDate('transaction_date', '<=', $end))
            ->when($projectId, fn (Builder $query) => $query->where('project_id', $projectId))
            ->selectRaw('COALESCE(SUM(debit - credit), 0) as balance')
            ->value('balance');
    }

    private function openAp(?int $projectId = null): float
    {
        return (float) SupplierInvoice::query()
            ->whereIn('status', ['posted', 'partially_paid', 'approved', 'matched'])
            ->when($projectId, fn (Builder $query) => $query->whereHas('purchaseOrder.purchaseRequest', fn (Builder $pr) => $pr->where('project_id', $projectId)))
            ->get()
            ->sum(fn (SupplierInvoice $invoice) => max(0, (float) $invoice->total_amount - (float) $invoice->paid_amount));
    }

    private function openAr(?int $projectId = null): float
    {
        return (float) CustomerInvoice::query()
            ->whereIn('status', ['posted', 'partially_received'])
            ->when($projectId, fn (Builder $query) => $query->where('project_id', $projectId))
            ->get()
            ->sum(fn (CustomerInvoice $invoice) => max(0, (float) $invoice->total_amount - (float) $invoice->received_amount));
    }

    private function monthlyBudgetVsActual(float $approvedBudget, $postedLines): array
    {
        $months = collect(range(5, 0))->map(fn (int $monthsAgo) => CarbonImmutable::now()->subMonths($monthsAgo)->startOfMonth());
        // The dashboard covers the latest six months.  Do not return the same
        // annual average for every point: it makes the chart look flat and
        // hides the expected monthly budget movement.
        $monthlyWeights = [0.10, 0.13, 0.16, 0.18, 0.20, 0.23];

        return $months->values()->map(function ($month, int $index) use ($approvedBudget, $monthlyWeights, $postedLines) {
            $actual = $postedLines
                ->filter(fn (JournalLine $line) => $line->journal?->journal_date?->format('Y-m') === $month->format('Y-m'))
                ->sum(fn (JournalLine $line) => $line->account?->account_type === 'expense' ? ((float) $line->debit - (float) $line->credit) : 0);

            return [
                'month' => $month->format('M'),
                'budget' => $approvedBudget > 0
                    ? round($approvedBudget * $monthlyWeights[$index], 2)
                    : 0,
                'actual' => round($actual, 2),
            ];
        })->all();
    }

    private function donorUtilization(array $rows): array
    {
        return collect($rows)
            ->groupBy(fn (array $row) => $row['donor']['name'] ?? 'Dana Internal / Non-Grant')
            ->map(function ($items, string $donor) {
                $approved = (float) $items->sum('approved_budget');
                $used = (float) $items->sum(fn (array $row) => $row['actual'] + $row['committed']);

                return [
                    'name' => $donor,
                    'approved_budget' => round($approved, 2),
                    'used' => round($used, 2),
                    'utilization_percent' => $approved > 0 ? round(($used / $approved) * 100, 2) : 0,
                ];
            })
            ->sortByDesc('used')
            ->take(5)
            ->values()
            ->all();
    }

    private function pendingActions(): array
    {
        return [
            ['module' => 'Expense', 'label' => 'Submitted Expense', 'count' => ExpenseRequest::query()->where('status', 'submitted')->count()],
            ['module' => 'Expense', 'label' => 'Approved not Posted', 'count' => ExpenseRequest::query()->where('status', 'approved')->count()],
            ['module' => 'Procurement', 'label' => 'Submitted PR', 'count' => PurchaseRequest::query()->whereIn('status', ['submitted', 'pending_approval'])->count()],
            ['module' => 'Accounting', 'label' => 'Journal to Post', 'count' => Journal::query()->whereIn('status', ['submitted', 'reviewed'])->count()],
            ['module' => 'AP', 'label' => 'Open AP Invoice', 'count' => SupplierInvoice::query()->whereIn('status', ['matched', 'posted', 'partially_paid'])->count()],
        ];
    }

    private function recentTransactions(?CarbonInterface $start, ?CarbonInterface $end, ?Request $request = null): array
    {
        $query = Journal::query()
            ->with([
                'lines.account:id,code,name,account_type',
                'lines.project:id,code,name,relation_no,grant_agreement_id',
                'lines.project.grantAgreement:id,grant_no,agreement_name,relation_no,donor_id',
                'lines.project.grantAgreement.donor:id,code,name',
                'lines.grantAgreement:id,grant_no,agreement_name,relation_no,donor_id',
                'lines.grantAgreement.donor:id,code,name',
                'lines.budgetLine:id,relation_no,project_id,grant_agreement_id',
                'lines.budgetLine.project:id,code,name,relation_no,grant_agreement_id',
                'lines.budgetLine.project.grantAgreement:id,grant_no,agreement_name,relation_no,donor_id',
                'lines.budgetLine.project.grantAgreement.donor:id,code,name',
            ])
            // The dashboard's Recent Transactions list is an activity feed,
            // so it must also show journals waiting for approval/posting.
            // Exclude only terminal invalidated records.
            ->whereNotIn('status', ['voided', 'cancelled', 'rejected'])
            ->when($start, fn (Builder $query) => $query->whereDate('journal_date', '>=', $start))
            ->when($end, fn (Builder $query) => $query->whereDate('journal_date', '<=', $end))
            ->when($request?->filled('search'), function (Builder $query) use ($request) {
                $search = trim((string) $request->input('search'));
                $query->where(function (Builder $scope) use ($search) {
                    $scope->where('reference', 'like', "%{$search}%")
                        ->orWhere('journal_number', 'like', "%{$search}%")
                        ->orWhere('description', 'like', "%{$search}%")
                        ->orWhere('status', 'like', "%{$search}%");
                });
            });

        $sort = $request?->input('sort', 'newest');
        if ($sort === 'amount_high' || $sort === 'amount_low') {
            // Amount is derived from journal lines, so sorting by amount is finalized after mapping.
            $query->latest('journal_date')->latest('id');
        } else {
            $query->latest('journal_date')->latest('id');
        }

        $isPaginated = $request !== null;
        $perPage = $isPaginated ? min(max((int) $request->input('per_page', 10), 1), 100) : 8;
        $paginator = $isPaginated ? $query->paginate($perPage) : $query->limit($perPage)->get();
        $rows = collect($isPaginated ? $paginator->items() : $paginator)->map(function (Journal $journal) {
                $debit = (float) $journal->lines->sum('debit');
                $expense = (float) $journal->lines
                    ->filter(fn (JournalLine $line) => $line->account?->account_type === 'expense')
                    ->sum(fn (JournalLine $line) => (float) $line->debit - (float) $line->credit);
                $relations = $journal->lines
                    ->map(fn (JournalLine $line) => $line->relation_no ?: ($line->project?->relation_no ?: ($line->grantAgreement?->relation_no ?: $line->budgetLine?->relation_no)))
                    ->filter()
                    ->unique()
                    ->values();
                $projects = $journal->lines
                    ->map(fn (JournalLine $line) => $line->project ?: $line->budgetLine?->project)
                    ->filter()
                    ->unique('id')
                    ->values();
                $grants = $journal->lines
                    ->map(fn (JournalLine $line) => $line->grantAgreement ?: $line->project?->grantAgreement ?: $line->budgetLine?->project?->grantAgreement)
                    ->filter()
                    ->unique('id')
                    ->values();
                $fundNames = $grants->map(fn ($grant) => $grant->donor?->name ?: $grant->agreement_name ?: $grant->grant_no)->filter()->unique()->values();

                return [
                    'date' => $journal->journal_date?->toDateString(),
                    'reference' => $journal->reference ?: $journal->journal_number,
                    'description' => $journal->description,
                    'fund_name' => $fundNames->join(', ') ?: null,
                    'fund_grant' => $grants->map(fn ($grant) => $grant->grant_no ?: $grant->agreement_name)->filter()->unique()->join(', ') ?: null,
                    'status' => $journal->status,
                    'amount' => round($expense ?: $debit, 2),
                    'direction' => $expense > 0 ? 'out' : 'neutral',
                    'relation_no' => $relations->count() === 1 ? $relations->first() : null,
                    'relation_nos' => $relations->all(),
                    'project_id' => $projects->count() === 1 ? $projects->first()->id : null,
                    'project' => $projects->pluck('name')->filter()->join(', ') ?: null,
                    'project_code' => $projects->count() === 1 ? $projects->first()->code : null,
                    'projects' => $projects->map(fn ($project) => [
                        'id' => $project->id,
                        'code' => $project->code,
                        'name' => $project->name,
                        'relation_no' => $project->relation_no,
                    ])->all(),
                ];
            })->values();

        if ($isPaginated && in_array($sort, ['amount_high', 'amount_low'], true)) {
            $rows = $rows->sortBy(fn (array $row) => (float) ($row['amount'] ?? 0), SORT_NUMERIC, $sort === 'amount_high')->values();
        }

        return [
            'data' => $rows->all(),
            'meta' => $isPaginated ? [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ] : null,
        ];
    }

    private function financialStatement($postedLines, bool $includeOpeningBalances = true): array
    {
        $types = ['asset', 'liability', 'equity', 'revenue', 'expense'];
        $accounts = ChartOfAccount::query()->whereIn('account_type', $types)->orderBy('code')->get();

        $rows = $accounts->map(function (ChartOfAccount $account) use ($postedLines, $includeOpeningBalances) {
            $debit = (float) $postedLines->where('account_id', $account->id)->sum('debit');
            $credit = (float) $postedLines->where('account_id', $account->id)->sum('credit');
            $normalCredit = in_array($account->normal_balance, ['credit'], true);
            $opening = $includeOpeningBalances ? (float) ($account->opening_balance ?? 0) : 0.0;
            $balance = $opening + ($normalCredit ? $credit - $debit : $debit - $credit);

            return [
                'account_id' => $account->id,
                'code' => $account->code,
                'name' => $account->name,
                'account_type' => $account->account_type,
                'debit' => round($debit, 2),
                'credit' => round($credit, 2),
                'opening_balance' => round($opening, 2),
                'balance' => round($balance, 2),
            ];
        })->filter(fn (array $row) => $row['debit'] != 0.0 || $row['credit'] != 0.0)->values();

        // NGO Statement of Activities: Restricted vs Unrestricted
        $revenueLines = $postedLines->filter(fn (JournalLine $l) => $l->account?->account_type === 'revenue');
        $expenseLines = $postedLines->filter(fn (JournalLine $l) => $l->account?->account_type === 'expense');

        $revUnrestricted = (float) $revenueLines->whereNull('donor_id')->sum(fn ($l) => (float) $l->credit - (float) $l->debit);
        $revRestricted = (float) $revenueLines->whereNotNull('donor_id')->sum(fn ($l) => (float) $l->credit - (float) $l->debit);
        $totalRevenue = $revUnrestricted + $revRestricted;

        $expProgram = (float) $expenseLines->whereNotNull('project_id')->sum(fn ($l) => (float) $l->debit - (float) $l->credit);
        $expSupport = (float) $expenseLines->whereNull('project_id')->sum(fn ($l) => (float) $l->debit - (float) $l->credit);
        $totalExpense = $expProgram + $expSupport;
        $changeInNetAssets = $totalRevenue - $totalExpense;

        // Cash flow statement
        $operatingCash = (float) $postedLines->filter(fn (JournalLine $l) => in_array($l->account?->account_type, ['revenue', 'expense']))
            ->sum(fn (JournalLine $l) => $l->account?->account_type === 'revenue' ? ((float) $l->credit - (float) $l->debit) : -((float) $l->debit - (float) $l->credit));
        $investingCash = (float) $postedLines->filter(fn (JournalLine $l) => str_starts_with((string) $l->account?->code, '1-2'))
            ->sum(fn (JournalLine $l) => -((float) $l->debit - (float) $l->credit));
        $financingCash = (float) $postedLines->filter(fn (JournalLine $l) => in_array($l->account?->account_type, ['liability', 'equity']))
            ->sum(fn (JournalLine $l) => (float) $l->credit - (float) $l->debit);

        return [
            'totals_by_type' => $rows->groupBy('account_type')->map(fn ($items) => round((float) $items->sum('balance'), 2))->all(),
            'rows' => $rows->all(),
            'activities' => [
                'revenue_unrestricted' => round($revUnrestricted, 2),
                'revenue_restricted' => round($revRestricted, 2),
                'total_revenue' => round($totalRevenue, 2),
                'expenses_program' => round($expProgram, 2),
                'expenses_support' => round($expSupport, 2),
                'total_expenses' => round($totalExpense, 2),
                'change_in_net_assets' => round($changeInNetAssets, 2),
            ],
            'cash_flow' => [
                'operating_activities' => round($operatingCash, 2),
                'investing_activities' => round($investingCash, 2),
                'financing_activities' => round($financingCash, 2),
                'net_change_in_cash' => round($operatingCash + $investingCash + $financingCash, 2),
            ],
        ];
    }

    private function balanceSheetData(?string $asOf, ?int $fiscalYearId = null, ?int $projectId = null, ?string $relationNo = null, ?string $grantAgreementId = null, $page = null, $perPage = null, ?string $search = null, ?string $sort = null): array
    {
        $date = $asOf ? CarbonImmutable::parse($asOf)->endOfDay() : CarbonImmutable::now()->endOfDay();
        $lines = JournalLine::query()
            ->whereHas('journal', fn (Builder $query) => $query->where('status', 'posted')->whereDate('journal_date', '<=', $date)->when($fiscalYearId, fn (Builder $yearQuery) => $yearQuery->where('fiscal_year_id', $fiscalYearId)))
            ->when($projectId, fn (Builder $query) => $query->where(function (Builder $scope) use ($projectId) {
                $scope->where('project_id', $projectId)
                    ->orWhereHas('budgetLine', fn (Builder $budgetLine) => $budgetLine->where('project_id', $projectId));
            }))
            ->when($grantAgreementId, fn (Builder $query) => $query->where(function (Builder $scope) use ($grantAgreementId) {
                $scope->where('grant_agreement_id', $grantAgreementId)
                    ->orWhereHas('project', fn (Builder $project) => $project->where('grant_agreement_id', $grantAgreementId))
                    ->orWhereHas('budgetLine', fn (Builder $budgetLine) => $budgetLine->where('grant_agreement_id', $grantAgreementId));
            }))
            ->when($relationNo, fn (Builder $query) => $query->where(function (Builder $scope) use ($relationNo) {
                $scope->where('relation_no', $relationNo)
                    ->orWhereHas('project', fn (Builder $project) => $project->where('relation_no', $relationNo))
                    ->orWhereHas('grantAgreement', fn (Builder $grant) => $grant->where('relation_no', $relationNo))
                    ->orWhereHas('budgetLine', fn (Builder $budgetLine) => $budgetLine->where('relation_no', $relationNo));
            }))
            ->get();

        $accounts = ChartOfAccount::query()
            ->whereIn('account_type', ['asset', 'liability', 'equity', 'revenue', 'expense'])
            ->orderBy('code')
            ->get()
            ->map(function (ChartOfAccount $account) use ($lines, $projectId, $relationNo, $grantAgreementId) {
            $items = $lines->where('account_id', $account->id);
            if (! $account || ! in_array($account->account_type, ['asset', 'liability', 'equity', 'revenue', 'expense'], true)) {
                return null;
            }
            $debit = (float) $items->sum('debit');
            $credit = (float) $items->sum('credit');
            // Opening balances belong to the organisation unless they have an
            // explicit project dimension. They must not leak into a project-only report.
            $opening = ($projectId || $relationNo || $grantAgreementId) ? 0.0 : (float) ($account->opening_balance ?? 0);
            $balance = $opening + ($account->normal_balance === 'credit' ? $credit - $debit : $debit - $credit);
            return [
                'account_id' => $account->id,
                'code' => $account->code,
                'name' => $account->name,
                'account_type' => $account->account_type,
                'debit' => round($debit, 2),
                'credit' => round($credit, 2),
                'opening_balance' => round($opening, 2),
                'balance' => round($balance, 2),
            ];
        })->filter()->filter(fn (array $row) => abs($row['balance']) > 0.00001)->values();

        $byType = $accounts->groupBy('account_type')->map(fn ($rows) => round((float) $rows->sum('balance'), 2));
        $assets = (float) ($byType['asset'] ?? 0);
        $liabilities = (float) ($byType['liability'] ?? 0);
        $equity = (float) ($byType['equity'] ?? 0);
        $currentResult = (float) ($byType['revenue'] ?? 0) - (float) ($byType['expense'] ?? 0);

        $fixedAssets = FixedAsset::query()
            ->whereDate('acquisition_date', '<=', $date)
            ->whereIn('status', ['active', 'transferred', 'disposed'])
            ->when($projectId, fn (Builder $query) => $query->where('project_id', $projectId))
            ->get();
        $fixedAssetSummary = [
            'acquisition_cost' => round((float) $fixedAssets->sum('acquisition_cost'), 2),
            'accumulated_depreciation' => round((float) $fixedAssets->sum('accumulated_depreciation'), 2),
            'net_book_value' => round((float) $fixedAssets->sum('net_book_value'), 2),
            'asset_count' => $fixedAssets->count(),
        ];
        $balanceAccounts = $accounts->whereIn('account_type', ['asset', 'liability', 'equity'])->values();
        $accountsMeta = null;
        if ($page !== null && $perPage !== null) {
            if (trim((string) $search) !== '') {
                $needle = strtolower(trim((string) $search));
                $balanceAccounts = $balanceAccounts->filter(fn ($row) => str_contains(strtolower(($row['code'] ?? '').' '.($row['name'] ?? '').' '.($row['account_type'] ?? '')), $needle))->values();
            }
            $balanceAccounts = $sort === 'oldest' ? $balanceAccounts->sortBy('code')->values() : $balanceAccounts->sortByDesc('code')->values();
            $page = max(1, (int) $page); $perPage = min(max((int) $perPage, 1), 100); $total = $balanceAccounts->count();
            $balanceAccounts = $balanceAccounts->forPage($page, $perPage)->values();
            $accountsMeta = ['current_page' => $page, 'per_page' => $perPage, 'total' => $total, 'last_page' => max(1, (int) ceil($total / $perPage))];
        }

        return [
            'accounts' => $balanceAccounts->all(),
            'accounts_meta' => $accountsMeta,
            'assets' => $balanceAccounts->where('account_type', 'asset')->values()->all(),
            'liabilities' => $balanceAccounts->where('account_type', 'liability')->values()->all(),
            'equity' => $balanceAccounts->where('account_type', 'equity')->values()->all(),
            'totals' => [
                'assets' => round($assets, 2),
                'liabilities' => round($liabilities, 2),
                'equity' => round($equity, 2),
                'current_result' => round($currentResult, 2),
                'liabilities_and_equity' => round($liabilities + $equity + $currentResult, 2),
                'difference' => round($assets - ($liabilities + $equity + $currentResult), 2),
                'balanced' => abs($assets - ($liabilities + $equity + $currentResult)) < 0.01,
            ],
            'fixed_assets' => $fixedAssetSummary,
        ];
    }

    private function apAging(?CarbonInterface $end): array
    {
        $asOf = $end ?: CarbonImmutable::now();
        $buckets = ['current' => 0.0, '1_30' => 0.0, '31_60' => 0.0, '61_90' => 0.0, 'over_90' => 0.0];
        $rows = SupplierInvoice::query()->with('vendor:id,code,name')->whereNotIn('status', ['paid', 'cancelled'])->get()->map(function (SupplierInvoice $invoice) use (&$buckets, $asOf) {
            $outstanding = max(0, (float) $invoice->total_amount - (float) $invoice->paid_amount);
            $days = $invoice->due_date ? $invoice->due_date->diffInDays($asOf, false) : 0;
            $bucket = $days <= 0 ? 'current' : ($days <= 30 ? '1_30' : ($days <= 60 ? '31_60' : ($days <= 90 ? '61_90' : 'over_90')));
            $buckets[$bucket] += $outstanding;

            return [
                'invoice_number' => $invoice->invoice_number,
                'vendor' => $invoice->vendor?->name ?? '-',
                'due_date' => $invoice->due_date?->toDateString(),
                'days_overdue' => max(0, $days),
                'outstanding' => round($outstanding, 2),
                'bucket' => $bucket,
            ];
        });

        return ['buckets' => array_map(fn ($value) => round($value, 2), $buckets), 'rows' => $rows->values()->all()];
    }

    private function arAging(?CarbonInterface $end): array
    {
        $asOf = $end ?: CarbonImmutable::now();
        $buckets = ['current' => 0.0, '1_30' => 0.0, '31_60' => 0.0, '61_90' => 0.0, 'over_90' => 0.0];
        $rows = CustomerInvoice::query()->with('customer:id,code,name')->whereNotIn('status', ['received', 'void'])->get()->map(function (CustomerInvoice $invoice) use (&$buckets, $asOf) {
            $outstanding = max(0, (float) $invoice->total_amount - (float) $invoice->received_amount);
            $days = $invoice->due_date ? $invoice->due_date->diffInDays($asOf, false) : 0;
            $bucket = $days <= 0 ? 'current' : ($days <= 30 ? '1_30' : ($days <= 60 ? '31_60' : ($days <= 90 ? '61_90' : 'over_90')));
            $buckets[$bucket] += $outstanding;

            return [
                'invoice_number' => $invoice->invoice_number,
                'customer' => $invoice->customer?->name ?? '-',
                'due_date' => $invoice->due_date?->toDateString(),
                'days_overdue' => max(0, $days),
                'outstanding' => round($outstanding, 2),
                'bucket' => $bucket,
            ];
        });

        return ['buckets' => array_map(fn ($value) => round($value, 2), $buckets), 'rows' => $rows->values()->all()];
    }

    private function cashBank(?CarbonInterface $start, ?CarbonInterface $end): array
    {
        $rows = BankTransaction::query()
            ->with('bankAccount:id,bank_name,account_number,account_name')
            ->when($start, fn (Builder $query) => $query->whereDate('transaction_date', '>=', $start))
            ->when($end, fn (Builder $query) => $query->whereDate('transaction_date', '<=', $end))
            ->get()
            ->groupBy('bank_account_id')
            ->map(function ($items) {
                $first = $items->first();
                $debit = (float) $items->sum('debit');
                $credit = (float) $items->sum('credit');

                return [
                    'bank_account_id' => $first->bank_account_id,
                    'bank' => trim(($first->bankAccount?->bank_name ?? '-') . ' ' . ($first->bankAccount?->account_number ?? '')),
                    'debit' => round($debit, 2),
                    'credit' => round($credit, 2),
                    'balance' => round($debit - $credit, 2),
                    'unreconciled_count' => $items->where('status', '!=', 'matched')->count(),
                ];
            })
            ->values()
            ->all();

        return ['total_balance' => round(array_sum(array_column($rows, 'balance')), 2), 'rows' => $rows];
    }

    private function procurementReport(): array
    {
        return [
            'purchase_requests' => PurchaseRequest::query()->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status'),
            'purchase_orders' => PurchaseOrder::query()->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status'),
            'commitments_open' => (float) BudgetCommitment::query()->where('status', 'open')->sum('amount'),
        ];
    }

    private function expenseReport(): array
    {
        return [
            'by_status' => ExpenseRequest::query()->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status'),
            'paid_amount' => (float) ExpenseRequest::query()->sum('paid_amount'),
            'total_amount' => (float) ExpenseRequest::query()->with('lines')->get()->sum(fn (ExpenseRequest $expense) => (float) $expense->total_amount),
        ];
    }

    public function aging(Request $request): JsonResponse
    {
        $asOf = $request->input('as_of') ? CarbonImmutable::parse($request->input('as_of')) : CarbonImmutable::now();
        $ap = $this->apAging($asOf);
        $ar = $this->arAging($asOf);
        $staff = $this->staffAging($asOf);
        $staffRows = collect($staff);
        if ($request->filled('search')) $staffRows = $staffRows->filter(fn ($row) => str_contains(strtolower(implode(' ', [$row['reference'] ?? '', $row['staff'] ?? '', $row['project'] ?? '', $row['bucket'] ?? ''])), strtolower($request->query('search'))))->values();
        if ($request->filled('bucket')) $staffRows = $staffRows->where('bucket', $request->query('bucket'))->values();
        $staffMeta = null;
        if ($request->has('page') || $request->has('per_page')) { $perPage = min(100, max(1, (int) $request->query('per_page', 10))); $page = max(1, (int) $request->query('page', 1)); $staffMeta = ['current_page' => $page, 'last_page' => max(1, (int) ceil($staffRows->count() / $perPage)), 'per_page' => $perPage, 'total' => $staffRows->count()]; $staffRows = $staffRows->forPage($page, $perPage)->values(); }

        return response()->json([
            'success' => true,
            'as_of' => $asOf->toDateString(),
            'ap' => [
                'total_outstanding' => round(array_sum($ap['buckets']), 2),
                'buckets' => $ap['buckets'],
                'rows' => $ap['rows'],
                'by_vendor' => collect($ap['rows'])->groupBy('vendor')->map(function ($items, $vendor) {
                    return [
                        'vendor' => $vendor,
                        'total' => round((float) $items->sum('outstanding'), 2),
                        'current' => round((float) $items->where('bucket', 'current')->sum('outstanding'), 2),
                        'bucket_1_30' => round((float) $items->where('bucket', '1_30')->sum('outstanding'), 2),
                        'bucket_31_60' => round((float) $items->where('bucket', '31_60')->sum('outstanding'), 2),
                        'bucket_61_90' => round((float) $items->where('bucket', '61_90')->sum('outstanding'), 2),
                        'over_90' => round((float) $items->where('bucket', 'over_90')->sum('outstanding'), 2),
                        'count' => $items->count(),
                    ];
                })->values()->sortByDesc('total')->values()->all(),
            ],
            'ar' => [
                'total_outstanding' => round(array_sum($ar['buckets']), 2),
                'buckets' => $ar['buckets'],
                'rows' => $ar['rows'],
                'by_customer' => collect($ar['rows'])->groupBy('customer')->map(function ($items, $customer) {
                    return [
                        'customer' => $customer,
                        'total' => round((float) $items->sum('outstanding'), 2),
                        'current' => round((float) $items->where('bucket', 'current')->sum('outstanding'), 2),
                        'bucket_1_30' => round((float) $items->where('bucket', '1_30')->sum('outstanding'), 2),
                        'bucket_31_60' => round((float) $items->where('bucket', '31_60')->sum('outstanding'), 2),
                        'bucket_61_90' => round((float) $items->where('bucket', '61_90')->sum('outstanding'), 2),
                        'over_90' => round((float) $items->where('bucket', 'over_90')->sum('outstanding'), 2),
                        'count' => $items->count(),
                    ];
                })->values()->sortByDesc('total')->values()->all(),
            ],
            'staff' => [
                'total_outstanding' => round((float) collect($staff)->sum('outstanding'), 2),
                'rows' => $staffRows,
                'meta' => $staffMeta,
            ],
        ]);
    }

    private function staffAging(CarbonImmutable $asOf): array
    {
        return ExpenseRequest::query()
            ->with(['requester:id,name', 'project:id,name'])
            ->where('expense_type', 'cash_advance')
            ->whereNotIn('settlement_status', ['settled', 'closed'])
            ->whereIn('status', ['posted', 'paid', 'partially_settled', 'approved'])
            ->get()
            ->map(function (ExpenseRequest $expense) use ($asOf) {
                $gross = (float) ($expense->paid_amount ?: $expense->total_amount);
                $cleared = (float) ($expense->settled_amount ?? 0) + (float) ($expense->return_amount ?? 0);
                $outstanding = max(0, $gross - $cleared);
                if ($outstanding <= 0) return null;
                $due = $expense->settlement_due_date ? CarbonImmutable::parse($expense->settlement_due_date) : null;
                $days = $due ? max(0, $due->diffInDays($asOf, false)) : 0;
                return ['id' => $expense->id, 'reference' => $expense->request_number, 'staff' => $expense->requester?->name ?? 'Staff Umum', 'project' => $expense->project?->name ?? 'Operasional / Non-Project', 'due_date' => $due?->toDateString(), 'outstanding' => round($outstanding, 2), 'days' => $days, 'bucket' => $days <= 0 ? 'current' : ($days <= 30 ? '1_30' : ($days <= 60 ? '31_60' : ($days <= 90 ? '61_90' : 'over_90'))), 'source' => 'cash_advance_settlement'];
            })->filter()->values()->all();
    }

    public function cashBankReport(Request $request): JsonResponse
    {
        $period = $this->period($request);
        $accountQuery = \App\Models\Master\BankAccount::query()->with('currency:id,code');
        $search = trim((string) $request->input('search', ''));
        if ($search !== '') {
            $accountQuery->where(function ($q) use ($search) {
                $q->where('bank_name', 'like', "%{$search}%")
                    ->orWhere('account_name', 'like', "%{$search}%")
                    ->orWhere('account_number', 'like', "%{$search}%");
            });
        }
        $accountQuery->orderBy('bank_name', $request->input('sort') === 'oldest' ? 'desc' : 'asc');
        $accountPaginator = $accountQuery->paginate((int) $request->input('per_page', 10), ['*'], 'page', (int) $request->input('page', 1));
        $accounts = collect($accountPaginator->items())->map(function ($acc) use ($period) {
            $opening = (float) BankTransaction::query()
                ->where('bank_account_id', $acc->id)
                ->when($period['start'], fn ($q) => $q->whereDate('transaction_date', '<', $period['start']))
                ->selectRaw('COALESCE(SUM(debit - credit), 0) as balance')
                ->value('balance');
            $periodDebits = (float) BankTransaction::query()
                ->where('bank_account_id', $acc->id)
                ->when($period['start'], fn ($q) => $q->whereDate('transaction_date', '>=', $period['start']))
                ->when($period['end'], fn ($q) => $q->whereDate('transaction_date', '<=', $period['end']))
                ->sum('debit');
            $periodCredits = (float) BankTransaction::query()
                ->where('bank_account_id', $acc->id)
                ->when($period['start'], fn ($q) => $q->whereDate('transaction_date', '>=', $period['start']))
                ->when($period['end'], fn ($q) => $q->whereDate('transaction_date', '<=', $period['end']))
                ->sum('credit');
            $closing = $opening + $periodDebits - $periodCredits;
            $unreconciled = BankTransaction::query()
                ->where('bank_account_id', $acc->id)
                ->whereNotIn('status', ['reconciled', 'matched', 'excluded'])
                ->count();

            return [
                'id' => $acc->id,
                'bank_name' => $acc->bank_name,
                'account_name' => $acc->account_name,
                'account_number' => $acc->account_number,
                'currency' => $acc->currency?->code ?? 'IDR',
                'is_active' => (bool) $acc->is_active,
                'opening_balance' => round($opening, 2),
                'total_inflow' => round($periodDebits, 2),
                'total_outflow' => round($periodCredits, 2),
                'closing_balance' => round($closing, 2),
                'unreconciled_transactions' => $unreconciled,
            ];
        });

        $recentTransactions = BankTransaction::query()
            ->with('bankAccount:id,bank_name,account_number')
            ->when($period['start'], fn ($q) => $q->whereDate('transaction_date', '>=', $period['start']))
            ->when($period['end'], fn ($q) => $q->whereDate('transaction_date', '<=', $period['end']))
            ->latest('transaction_date')
            ->latest('id')
            ->take(50)
            ->get()
            ->map(fn ($tx) => [
                'id' => $tx->id,
                'date' => $tx->transaction_date?->toDateString(),
                'bank' => $tx->bankAccount?->bank_name,
                'reference' => $tx->reference,
                'description' => $tx->description,
                'debit' => (float) $tx->debit,
                'credit' => (float) $tx->credit,
                'status' => $tx->status,
            ]);

        $aggregateTransactions = BankTransaction::query()
            ->when($period['start'], fn ($q) => $q->whereDate('transaction_date', '>=', $period['start']))
            ->when($period['end'], fn ($q) => $q->whereDate('transaction_date', '<=', $period['end']))
            ->selectRaw('COALESCE(SUM(debit), 0) as inflow, COALESCE(SUM(credit), 0) as outflow')
            ->first();
        $openingTotal = (float) BankTransaction::query()
            ->when($period['start'], fn ($q) => $q->whereDate('transaction_date', '<', $period['start']))
            ->selectRaw('COALESCE(SUM(debit - credit), 0) as balance')->value('balance');
        $unreconciledTotal = (int) BankTransaction::query()
            ->whereNotIn('status', ['reconciled', 'matched', 'excluded'])->count();
        $totalInflow = (float) ($aggregateTransactions->inflow ?? 0);
        $totalOutflow = (float) ($aggregateTransactions->outflow ?? 0);

        return response()->json([
            'success' => true,
            'period' => $period['label'],
            'total_liquidity' => round($openingTotal + $totalInflow - $totalOutflow, 2),
            'total_inflow' => round($totalInflow, 2),
            'total_outflow' => round($totalOutflow, 2),
            'unreconciled_count' => $unreconciledTotal,
            'accounts' => $accounts,
            'accounts_meta' => [
                'current_page' => $accountPaginator->currentPage(),
                'per_page' => $accountPaginator->perPage(),
                'total' => $accountPaginator->total(),
                'last_page' => $accountPaginator->lastPage(),
            ],
            'recent_transactions' => $recentTransactions,
        ]);
    }

    public function drilldown(Request $request): JsonResponse
    {
        $accountId = $request->input('account_id');
        $projectId = $request->input('project_id');
        $donorId = $request->input('donor_id');
        $budgetLineId = $request->input('budget_line_id');
        $fiscalYearId = $request->input('fiscal_year_id');
        $startDate = $request->input('start_date');
        $endDate = $request->input('end_date');

        $query = JournalLine::query()
            ->with([
                'journal:id,journal_number,journal_date,status,reference,description',
                'account:id,code,name,account_type',
                'donor:id,code,name',
                'project:id,code,name',
                'department:id,name',
            ])
            ->whereHas('journal', function (Builder $q) use ($startDate, $endDate, $fiscalYearId) {
                $q->where('status', 'posted')
                    ->when($startDate, fn ($inner) => $inner->whereDate('journal_date', '>=', $startDate))
                    ->when($endDate, fn ($inner) => $inner->whereDate('journal_date', '<=', $endDate))
                    ->when($fiscalYearId, fn ($inner) => $inner->where('fiscal_year_id', $fiscalYearId));
            });

        if ($accountId) {
            $query->where('account_id', $accountId);
        }
        if ($projectId) {
            $query->where('project_id', $projectId);
        }
        if ($donorId) {
            $query->where('donor_id', $donorId);
        }
        if ($budgetLineId) {
            $query->where('budget_line_id', $budgetLineId);
        }

        $lines = $query->orderByDesc('id')->take(200)->get()->map(function (JournalLine $line) {
            return [
                'id' => $line->id,
                'journal_id' => $line->journal_id,
                'journal_number' => $line->journal?->journal_number,
                'journal_date' => $line->journal?->journal_date?->toDateString(),
                'reference' => $line->journal?->reference ?: $line->journal?->journal_number,
                'description' => $line->line_description ?: $line->journal?->description,
                'account_code' => $line->account?->code,
                'account_name' => $line->account?->name,
                'account_type' => $line->account?->account_type,
                'project_name' => $line->project?->name,
                'donor_name' => $line->donor?->name,
                'debit' => round((float) $line->debit, 2),
                'credit' => round((float) $line->credit, 2),
                'net' => round((float) $line->debit - (float) $line->credit, 2),
            ];
        });

        return response()->json([
            'success' => true,
            'count' => $lines->count(),
            'total_debit' => round($lines->sum('debit'), 2),
            'total_credit' => round($lines->sum('credit'), 2),
            'net_total' => round($lines->sum('net'), 2),
            'rows' => $lines,
        ]);
    }
}

