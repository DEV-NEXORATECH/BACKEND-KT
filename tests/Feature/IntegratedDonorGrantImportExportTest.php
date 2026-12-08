<?php

namespace Tests\Feature;

use App\Models\Master\BankAccount;
use App\Models\Master\BudgetCategory;
use App\Models\Master\BudgetLine;
use App\Models\Master\ChartOfAccount;
use App\Models\Master\Currency;
use App\Models\Master\Donor;
use App\Models\Master\FiscalYear;
use App\Models\Master\FundingSource;
use App\Models\Master\GrantAgreement;
use App\Models\Master\GrantReportingDeadline;
use App\Models\Master\Project;
use App\Models\Master\ProjectLogframe;
use App\Models\Master\ProjectWorkplan;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class IntegratedDonorGrantImportExportTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Currency $idr;

    private Currency $usd;

    private FiscalYear $fy2026;

    private FiscalYear $fy2027;

    private BudgetCategory $category;

    private BankAccount $bankIdr;

    private FundingSource $fundingSource;

    protected function setUp(): void
    {
        parent::setUp();

        $role = Role::create(['name' => 'Finance', 'slug' => 'finance']);
        foreach (['master-data.view', 'master-data.manage', 'master-data.export'] as $slug) {
            $role->permissions()->attach(Permission::create(['name' => $slug, 'slug' => $slug]));
        }

        $this->user = User::factory()->create(['role_id' => $role->id]);
        $this->idr = Currency::create(['code' => 'IDR', 'name' => 'Rupiah', 'is_base_currency' => true, 'is_active' => true]);
        $this->usd = Currency::create(['code' => 'USD', 'name' => 'US Dollar', 'is_base_currency' => false, 'is_active' => true]);
        $this->fy2026 = FiscalYear::create([
            'year' => 2026,
            'name' => 'FY 2026',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'is_active' => true,
        ]);
        $this->fy2027 = FiscalYear::create([
            'year' => 2027,
            'name' => 'FY 2027',
            'start_date' => '2027-01-01',
            'end_date' => '2027-12-31',
            'is_active' => false,
        ]);
        $this->category = BudgetCategory::create(['code' => 'BCAT-100', 'name' => 'Program Cost', 'is_active' => true]);
        $bankCoa = ChartOfAccount::create([
            'code' => '1100',
            'name' => 'Cash / Bank',
            'account_type' => 'asset',
            'normal_balance' => 'debit',
            'level' => 1,
            'is_header' => false,
            'is_active' => true,
        ]);
        ChartOfAccount::create([
            'code' => '5100',
            'name' => 'Program Expense',
            'account_type' => 'expense',
            'normal_balance' => 'debit',
            'level' => 1,
            'is_header' => false,
            'is_active' => true,
        ]);
        $this->bankIdr = BankAccount::create([
            'fiscal_year_id' => $this->fy2026->id,
            'bank_name' => 'Bank Mandiri',
            'account_number' => '1821056678',
            'account_name' => 'KT Grant Account',
            'currency_id' => $this->idr->id,
            'gl_account_id' => $bankCoa->id,
            'is_active' => true,
        ]);
        $this->fundingSource = FundingSource::create([
            'code' => 'FS-GRANT',
            'name' => 'Grant',
            'funding_type' => 'Grant',
            'restriction_type' => 'temporarily_restricted',
            'is_active' => true,
        ]);

        $this->actingAs($this->user, 'sanctum');
    }

    private function writeWorkbookToUploadedFile(Spreadsheet $spreadsheet, string $filename = 'import.xlsx'): UploadedFile
    {
        $tmpPath = tempnam(sys_get_temp_dir(), 'kt_xlsx_');
        $xlsxPath = $tmpPath.'.xlsx';
        @unlink($tmpPath);
        (new Xlsx($spreadsheet))->save($xlsxPath);

        return new UploadedFile(
            $xlsxPath,
            $filename,
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            null,
            true
        );
    }

    public function test_template_download_contains_data_entry_sheets_for_all_child_modules(): void
    {
        $response = $this->get('/api/v1/master/donor-grant-integrated/template');
        $response->assertOk();

        $tmpPath = tempnam(sys_get_temp_dir(), 'kt_tpl_').'.xlsx';
        file_put_contents($tmpPath, $response->streamedContent());

        try {
            $workbook = IOFactory::load($tmpPath);
            $sheetNames = $workbook->getSheetNames();

            $this->assertContains('Input Data', $sheetNames);
            $this->assertContains('D Framework Workplan', $sheetNames);
            $this->assertContains('E Project Budget', $sheetNames);
            $this->assertContains('F Donor Reporting', $sheetNames);
            $this->assertContains('D Framework Guide', $sheetNames);
            $this->assertContains('E Budget Guide', $sheetNames);
            $this->assertContains('F Reporting Guide', $sheetNames);

            $inputHeaders = $workbook->getSheetByName('Input Data')->toArray(null, true, true, false)[0];
            $this->assertContains('bank_account_number', $inputHeaders);
            $this->assertContains('funding_source', $inputHeaders);

            $fwHeaders = $workbook->getSheetByName('D Framework Workplan')->toArray(null, true, true, false)[0];
            $this->assertSame(['relation_no', 'project_code', 'record_type', 'level', 'code', 'output_code', 'description_activity', 'indicator', 'baseline', 'target', 'start_date', 'end_date', 'workplan_status'], $fwHeaders);

            $repHeaders = $workbook->getSheetByName('F Donor Reporting')->toArray(null, true, true, false)[0];
            $this->assertSame(['relation_no', 'grant_no', 'report_type', 'period_label', 'due_date', 'status', 'reminder_days', 'notes'], $repHeaders);
        } finally {
            @unlink($tmpPath);
        }
    }

    public function test_export_xlsx_and_round_trip_reimport_preserves_multi_project_data_without_duplicate_key_error(): void
    {
        // Create 1 donor, 2 grants, and 2 projects under grant 1 with distinct frameworks, workplans, budgets, and deadlines
        $donor = Donor::create([
            'code' => '620001',
            'name' => 'Ford Foundation',
            'type' => 'Foundation',
            'status' => 'active',
            'is_active' => true,
        ]);
        $grant1 = GrantAgreement::create([
            'donor_id' => $donor->id,
            'relation_no' => 'D620001',
            'grant_no' => 'GRANT-A1',
            'agreement_no' => 'AGR-A1',
            'agreement_date' => '2026-01-10',
            'agreement_name' => 'Forest Program A1',
            'currency_id' => $this->idr->id,
            'bank_account_id' => $this->bankIdr->id,
            'funding_source_id' => $this->fundingSource->id,
            'grant_value' => 1000000000,
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'fiscal_year_id' => $this->fy2026->id,
            'status' => 'active',
            'is_active' => true,
        ]);
        $grant2 = GrantAgreement::create([
            'donor_id' => $donor->id,
            'relation_no' => 'D620001',
            'grant_no' => 'GRANT-A2',
            'agreement_no' => 'AGR-A2',
            'agreement_date' => '2026-02-01',
            'agreement_name' => 'Coastal Program A2',
            'currency_id' => $this->idr->id,
            'grant_value' => 500000000,
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'fiscal_year_id' => $this->fy2026->id,
            'status' => 'active',
            'is_active' => true,
        ]);
        $project1 = Project::create([
            'grant_agreement_id' => $grant1->id,
            'relation_no' => 'D620001',
            'code' => 'PROJECT-A1',
            'name' => 'Traceability EUDR',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'budget_currency_id' => $this->idr->id,
            'total_budget' => 600000000,
            'is_active' => true,
        ]);
        $project1->fiscalYears()->sync([$this->fy2026->id]);
        $project2 = Project::create([
            'grant_agreement_id' => $grant1->id,
            'relation_no' => 'D620001',
            'code' => 'PROJECT-A2',
            'name' => 'Smallholder Support',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'budget_currency_id' => $this->idr->id,
            'total_budget' => 400000000,
            'is_active' => true,
        ]);
        $project2->fiscalYears()->sync([$this->fy2026->id]);
        $project3 = Project::create([
            'grant_agreement_id' => $grant2->id,
            'relation_no' => 'D620001',
            'code' => 'PROJECT-B1',
            'name' => 'Mangrove Restoration',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'budget_currency_id' => $this->idr->id,
            'total_budget' => 500000000,
            'is_active' => true,
        ]);
        $project3->fiscalYears()->sync([$this->fy2026->id]);

        $lf1 = ProjectLogframe::create([
            'project_id' => $project1->id,
            'relation_no' => 'D620001',
            'level' => 'output',
            'code' => 'OUT-1',
            'description' => 'Output Project 1',
            'is_active' => true,
        ]);
        ProjectLogframe::create([
            'project_id' => $project2->id,
            'relation_no' => 'D620001',
            'level' => 'output',
            'code' => 'OUT-2',
            'description' => 'Output Project 2',
            'is_active' => true,
        ]);
        ProjectWorkplan::create([
            'project_id' => $project1->id,
            'relation_no' => 'D620001',
            'logframe_id' => $lf1->id,
            'grant_agreement_id' => $grant1->id,
            'donor_id' => $donor->id,
            'output_code' => 'OUT-1',
            'activity_code' => 'ACT-1.1',
            'activity' => 'Workshop 1',
            'start_date' => '2026-02-01',
            'end_date' => '2026-02-28',
            'status' => 'planned',
            'is_active' => true,
        ]);
        ProjectWorkplan::create([
            'project_id' => $project1->id,
            'relation_no' => 'D620001',
            'logframe_id' => $lf1->id,
            'grant_agreement_id' => $grant1->id,
            'donor_id' => $donor->id,
            'output_code' => 'OUT-1',
            'activity_code' => 'ACT-1.2',
            'activity' => 'Workshop 2',
            'start_date' => '2026-03-01',
            'end_date' => '2026-03-31',
            'status' => 'planned',
            'is_active' => true,
        ]);
        BudgetLine::create([
            'grant_agreement_id' => $grant1->id,
            'project_id' => $project1->id,
            'relation_no' => 'D620001',
            'budget_category_id' => $this->category->id,
            'line_code' => 'BL-P1',
            'description' => 'Budget Project 1',
            'currency_id' => $this->idr->id,
            'exchange_rate' => 1,
            'unit_price' => 1000000,
            'quantity' => 1,
            'total_amount' => 1000000,
            'is_active' => true,
        ]);
        BudgetLine::create([
            'grant_agreement_id' => $grant1->id,
            'project_id' => $project2->id,
            'relation_no' => 'D620001',
            'budget_category_id' => $this->category->id,
            'line_code' => 'BL-P2',
            'description' => 'Budget Project 2',
            'currency_id' => $this->idr->id,
            'exchange_rate' => 1,
            'unit_price' => 2000000,
            'quantity' => 1,
            'total_amount' => 2000000,
            'is_active' => true,
        ]);
        GrantReportingDeadline::create([
            'grant_agreement_id' => $grant1->id,
            'report_type' => 'Financial Report',
            'period_label' => 'Q1 2026',
            'due_date' => '2026-04-15',
            'status' => 'upcoming',
            'reminder_days' => 14,
        ]);
        GrantReportingDeadline::create([
            'grant_agreement_id' => $grant2->id,
            'report_type' => 'Narrative Report',
            'period_label' => 'Q2 2026',
            'due_date' => '2026-07-15',
            'status' => 'upcoming',
            'reminder_days' => 14,
        ]);

        // 1. Export XLSX
        $exportResponse = $this->get('/api/v1/master/donor-grant-integrated/export?format=xlsx');
        $exportResponse->assertOk();

        $tmpPath = tempnam(sys_get_temp_dir(), 'kt_exp_').'.xlsx';
        file_put_contents($tmpPath, $exportResponse->streamedContent());

        try {
            // Verify agreement_date formatted as YYYY-MM-DD and active sheet switch does not break import
            $exportedWorkbook = IOFactory::load($tmpPath);
            $importDataRows = $exportedWorkbook->getSheetByName('Import Data')->toArray(null, true, true, false);
            $headers = $importDataRows[0];
            $agreementDateIdx = array_search('agreement_date', $headers, true);
            $projectStatusIdx = array_search('project_status', $headers, true);
            $this->assertSame('2026-01-10', $importDataRows[1][$agreementDateIdx]);
            $this->assertSame('active', $importDataRows[1][$projectStatusIdx]);

            // Save with a non-main sheet active ('E Project Budget') to verify B2 fix
            $exportedWorkbook->setActiveSheetIndexByName('E Project Budget');
            (new Xlsx($exportedWorkbook))->save($tmpPath);

            // 2. Re-import the exact exported workbook — must succeed cleanly without 1062 or data loss
            $upload = new UploadedFile(
                $tmpPath,
                'roundtrip.xlsx',
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                null,
                true
            );
            $this->post('/api/v1/master/donor-grant-integrated/import', ['file' => $upload])
                ->assertOk()
                ->assertJsonPath('success', true)
                ->assertJsonPath('created', 3)
                ->assertJsonPath('summary.frameworks', 2)
                ->assertJsonPath('summary.workplans', 2)
                ->assertJsonPath('summary.budgets', 2)
                ->assertJsonPath('summary.deadlines', 2);

            // Verify multi-project & multi-grant isolation (B1, B3, B4)
            $this->assertSame(1, ProjectLogframe::withoutGlobalScope('fiscal_year_context')->where('project_id', $project1->id)->count());
            $this->assertSame(1, ProjectLogframe::withoutGlobalScope('fiscal_year_context')->where('project_id', $project2->id)->count());
            $this->assertSame(2, ProjectWorkplan::withoutGlobalScope('fiscal_year_context')->where('project_id', $project1->id)->count());
            $this->assertSame('OUT-1', ProjectWorkplan::withoutGlobalScope('fiscal_year_context')->where('project_id', $project1->id)->where('activity_code', 'ACT-1.1')->value('output_code'));
            $this->assertSame(1, BudgetLine::withoutGlobalScope('fiscal_year_context')->where('project_id', $project1->id)->where('line_code', 'BL-P1')->count());
            $this->assertSame(1, BudgetLine::withoutGlobalScope('fiscal_year_context')->where('project_id', $project2->id)->where('line_code', 'BL-P2')->count());
            $this->assertSame(0, BudgetLine::withoutGlobalScope('fiscal_year_context')->where('project_id', $project1->id)->where('line_code', 'BL-P2')->count());
            $this->assertSame(1, GrantReportingDeadline::where('grant_agreement_id', $grant1->id)->count());
            $this->assertSame(1, GrantReportingDeadline::where('grant_agreement_id', $grant2->id)->count());
        } finally {
            @unlink($tmpPath);
        }
    }

    public function test_export_csv_can_be_reimported_and_supports_semicolon_delimiter_and_filters(): void
    {
        $donorA = Donor::create(['code' => '620010', 'name' => 'Alpha Donor', 'type' => 'Foundation', 'status' => 'active', 'is_active' => true]);
        $grantA = GrantAgreement::create([
            'donor_id' => $donorA->id, 'relation_no' => 'D620010', 'grant_no' => 'GRT-ALPHA',
            'agreement_name' => 'Alpha Agreement', 'currency_id' => $this->idr->id, 'grant_value' => 100000,
            'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'fiscal_year_id' => $this->fy2026->id,
            'status' => 'active', 'is_active' => true,
        ]);
        $projectA = Project::create([
            'grant_agreement_id' => $grantA->id, 'relation_no' => 'D620010', 'code' => 'PRJ-ALPHA',
            'name' => 'Alpha Project', 'budget_currency_id' => $this->idr->id, 'total_budget' => 100000, 'is_active' => true,
        ]);
        $projectA->fiscalYears()->sync([$this->fy2026->id]);
        ProjectLogframe::create([
            'project_id' => $projectA->id, 'relation_no' => 'D620010', 'level' => 'output',
            'code' => 'OUT-ALPHA', 'description' => 'Must survive CSV re-import', 'is_active' => true,
        ]);

        // Second donor in 2027 + draft status
        $donorB = Donor::create(['code' => '620020', 'name' => 'Beta Draft Donor', 'type' => 'NGO', 'status' => 'inactive', 'is_active' => false, 'draft_payload' => [
            'relation_no' => 'D620020',
            'grant' => ['grant_no' => 'GRT-BETA', 'agreement_name' => 'Beta Draft Grant', 'status' => 'draft', 'start_date' => '2027-01-01', 'end_date' => '2027-12-31'],
            'project' => ['code' => 'PRJ-BETA', 'name' => 'Beta Draft Project'],
        ]]);

        // Filter by fiscal_year_id=2026 + status=active + search=Alpha -> returns only Alpha
        $jsonFiltered = $this->getJson("/api/v1/master/donor-grant-integrated/export?format=json&fiscal_year_id={$this->fy2026->id}&status=active&search=Alpha")
            ->assertOk()
            ->json('records');
        $this->assertCount(1, $jsonFiltered);
        $this->assertSame('620010', $jsonFiltered[0]['donor']['code']);

        // Unfiltered JSON export includes draft donor B too
        $jsonAll = $this->getJson('/api/v1/master/donor-grant-integrated/export?format=json')
            ->assertOk()
            ->json('records');
        $this->assertCount(2, $jsonAll);

        // Export CSV for Alpha and re-import it -> must preserve existing logframe OUT-ALPHA!
        $csvResponse = $this->get('/api/v1/master/donor-grant-integrated/export?format=csv&search=Alpha');
        $csvResponse->assertOk();
        $csvContent = $csvResponse->streamedContent();
        $this->assertStringContainsString('donor_code', $csvContent);
        $this->assertStringContainsString('PRJ-ALPHA', $csvContent);

        $tmpCsv = tempnam(sys_get_temp_dir(), 'kt_csv_').'.csv';
        file_put_contents($tmpCsv, $csvContent);
        try {
            $upload = new UploadedFile($tmpCsv, 'export.csv', 'text/csv', null, true);
            $this->post('/api/v1/master/donor-grant-integrated/import', ['file' => $upload])
                ->assertOk()
                ->assertJsonPath('created', 1);

            // Existing logframe MUST NOT be deleted by CSV-only re-import (B1)
            $this->assertDatabaseHas('project_logframes', [
                'project_id' => $projectA->id,
                'code' => 'OUT-ALPHA',
                'deleted_at' => null,
            ]);

            // Semicolon-delimited CSV with Indonesian headers must also import cleanly
            $semiCsv = tempnam(sys_get_temp_dir(), 'kt_semi_').'.csv';
            file_put_contents($semiCsv, "\xEF\xBB\xBF\"Kode Donor\";\"Nama Donor\";\"Nomor Grant\";\"Nama Agreement\";\"Nilai Grant\";\"Currency\";\"Kode Project\";\"Nama Project\"\r\n\"620030\";\"Semicolon Donor\";\"GRT-SEMI-01\";\"Semicolon Grant\";\"250000\";\"IDR\";\"PRJ-SEMI-01\";\"Semicolon Project\"\r\n");
            try {
                $semiUpload = new UploadedFile($semiCsv, 'semi.csv', 'text/csv', null, true);
                $this->post('/api/v1/master/donor-grant-integrated/import', ['file' => $semiUpload])
                    ->assertOk()
                    ->assertJsonPath('created', 1);
                $this->assertDatabaseHas('donors', ['code' => '620030', 'name' => 'Semicolon Donor']);
                $this->assertDatabaseHas('projects', ['code' => 'PRJ-SEMI-01', 'name' => 'Semicolon Project']);
            } finally {
                @unlink($semiCsv);
            }
        } finally {
            @unlink($tmpCsv);
        }
    }

    public function test_import_restores_soft_deleted_records_and_rolls_back_atomically_on_child_sheet_error(): void
    {
        // Soft-delete an existing donor/grant/project with same codes
        $donor = Donor::create(['code' => '620099', 'name' => 'Old Donor', 'type' => 'Other', 'status' => 'active', 'is_active' => true]);
        $grant = GrantAgreement::create([
            'donor_id' => $donor->id, 'relation_no' => 'D620099', 'grant_no' => 'GRT-SOFT-99',
            'agreement_name' => 'Old Grant', 'currency_id' => $this->idr->id, 'grant_value' => 1000,
            'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'status' => 'active', 'is_active' => true,
        ]);
        $project = Project::create([
            'grant_agreement_id' => $grant->id, 'relation_no' => 'D620099', 'code' => 'PRJ-SOFT-99',
            'name' => 'Old Project', 'budget_currency_id' => $this->idr->id, 'total_budget' => 1000, 'is_active' => true,
        ]);
        $project->delete();
        $grant->delete();
        $donor->delete();

        // Build workbook with valid main row + INVALID budget row (USD missing exchange_rate)
        $badWorkbook = new Spreadsheet();
        $main = $badWorkbook->getActiveSheet();
        $main->setTitle('Input Data');
        $main->fromArray([
            ['donor_code', 'donor_name', 'grant_no', 'grant_name', 'grant_value', 'currency_code', 'grant_start_date', 'grant_end_date', 'project_code', 'project_name'],
            ['620088', 'Atomic Donor', 'GRT-ATOMIC-88', 'Atomic Grant', 100000, 'IDR', '2026-01-01', '2026-12-31', 'PRJ-ATOMIC-88', 'Atomic Project'],
        ], null, 'A1');
        $budget = $badWorkbook->createSheet();
        $budget->setTitle('E Project Budget');
        $budget->fromArray([
            ['relation_no', 'project_code', 'budget_line_code', 'item_description', 'budget_category', 'unit_price', 'currency_code', 'exchange_rate'],
            ['D620088', 'PRJ-ATOMIC-88', 'BL-ERR', 'USD Item without rate', 'BCAT-100', 100, 'USD', ''],
        ], null, 'A1');

        $badUpload = $this->writeWorkbookToUploadedFile($badWorkbook, 'atomic-fail.xlsx');
        try {
            $this->post('/api/v1/master/donor-grant-integrated/import', ['file' => $badUpload])
                ->assertStatus(422);

            // Rollback must prevent partial commit of Donor/Grant/Project (B6)
            $this->assertDatabaseMissing('donors', ['code' => '620088']);
            $this->assertDatabaseMissing('grant_agreements', ['grant_no' => 'GRT-ATOMIC-88']);
            $this->assertDatabaseMissing('projects', ['code' => 'PRJ-ATOMIC-88']);
        } finally {
            @unlink($badUpload->getPathname());
        }

        // Now import soft-deleted codes -> must restore without SQL 1062 (B7)
        $restoreWorkbook = new Spreadsheet();
        $restoreSheet = $restoreWorkbook->getActiveSheet();
        $restoreSheet->setTitle('Input Data');
        $restoreSheet->fromArray([
            ['donor_code', 'donor_name', 'grant_no', 'grant_name', 'grant_value', 'currency_code', 'grant_start_date', 'grant_end_date', 'project_code', 'project_name'],
            ['620099', 'Restored Donor', 'GRT-SOFT-99', 'Restored Grant', 500000, 'IDR', '2026-01-01', '2026-12-31', 'PRJ-SOFT-99', 'Restored Project'],
        ], null, 'A1');
        $restoreUpload = $this->writeWorkbookToUploadedFile($restoreWorkbook, 'restore.xlsx');
        try {
            $this->post('/api/v1/master/donor-grant-integrated/import', ['file' => $restoreUpload])
                ->assertOk()
                ->assertJsonPath('created', 1);

            $this->assertDatabaseHas('donors', ['code' => '620099', 'name' => 'Restored Donor', 'deleted_at' => null]);
            $this->assertDatabaseHas('grant_agreements', ['grant_no' => 'GRT-SOFT-99', 'agreement_name' => 'Restored Grant', 'deleted_at' => null]);
            $this->assertDatabaseHas('projects', ['code' => 'PRJ-SOFT-99', 'name' => 'Restored Project', 'deleted_at' => null]);
        } finally {
            @unlink($restoreUpload->getPathname());
        }
    }
}
