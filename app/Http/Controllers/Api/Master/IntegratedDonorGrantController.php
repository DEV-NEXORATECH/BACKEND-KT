<?php

namespace App\Http\Controllers\Api\Master;

use App\Http\Controllers\Controller;
use App\Models\Accounting\JournalLine;
use App\Models\Budget\BudgetCommitment;
use App\Models\Master\BudgetLine;
use App\Models\Master\Donor;
use App\Models\Master\FiscalYear;
use App\Models\Master\GrantAgreement;
use App\Models\Master\Project;
use App\Models\Master\Program;
use App\Models\Master\ProjectLogframe;
use App\Models\Master\ProjectWorkplan;
use App\Models\Master\BudgetCategory;
use App\Models\Master\ChartOfAccount;
use App\Models\Master\GrantReportingDeadline;
use App\Models\Master\BankAccount;
use App\Models\Master\Currency;
use App\Models\Master\FundingSource;
use App\Models\Master\UnitOfMeasure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\Csv as CsvReader;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;

class IntegratedDonorGrantController extends Controller
{
    private function generateIntegratedProjectCode(?string $grantNo): string
    {
        $base = Str::upper(trim((string) $grantNo));
        $base = trim((string) preg_replace('/[^A-Z0-9]+/i', '-', $base), '-');
        if ($base === '') {
            $base = Str::upper((string) Str::ulid());
        }

        $base = substr($base, 0, 26);
        $code = 'PRJ-' . $base;
        $suffixNumber = 1;
        while (Project::withoutGlobalScope('fiscal_year_context')->where('code', $code)->exists()) {
            $suffix = '-' . str_pad((string) $suffixNumber++, 2, '0', STR_PAD_LEFT);
            $code = 'PRJ-' . substr($base, 0, 26 - strlen($suffix)) . $suffix;
        }

        return $code;
    }

    private function donorRelationNo(array $donor): string
    {
        $code = strtoupper(trim((string) ($donor['code'] ?? '')));
        $name = trim((string) ($donor['name'] ?? ''));
        $code = preg_replace('/[^A-Z0-9]+/', '', $code) ?: '';

        return $code !== '' && $name !== '' ? 'D'.$code : '';
    }

    private function resolveRelationNo(array $data, ?GrantAgreement $grant = null): string
    {
        $generated = $this->donorRelationNo((array) ($data['donor'] ?? []));
        if ($generated !== '') {
            return $generated;
        }

        $relationNo = trim((string) ($data['relation_no'] ?? $grant?->relation_no ?? ''));

        return $relationNo !== '' ? Str::upper($relationNo) : '';
    }

    private function findDonorAcrossFiscalYears(int|string $donorId): Donor
    {
        return Donor::query()->withoutGlobalScope('fiscal_year_context')->findOrFail($donorId);
    }

    private function integratedRelations(): array
    {
        return [
            'grantAgreements' => fn ($query) => $query->withoutGlobalScope('fiscal_year_context'),
            'grantAgreements.fiscalYear',
            'grantAgreements.currency',
            'grantAgreements.fundingSource',
            'grantAgreements.bankAccount',
            'grantAgreements.reportingDeadlines',
            'grantAgreements.projects' => fn ($query) => $query->withoutGlobalScope('fiscal_year_context'),
            'grantAgreements.projects.fiscalYears',
            'grantAgreements.projects.program',
            'grantAgreements.projects.partners',
            'grantAgreements.projects.fundingSources',
            'grantAgreements.projects.logframes' => fn ($query) => $query->withoutGlobalScope('fiscal_year_context'),
            'grantAgreements.projects.workplans' => fn ($query) => $query->withoutGlobalScope('fiscal_year_context'),
            'grantAgreements.projects.budgetLines' => fn ($query) => $query->withoutGlobalScope('fiscal_year_context'),
            'grantAgreements.projects.budgetLines.budgetCategory',
            'grantAgreements.projects.budgetLines.unitOfMeasure',
            'grantAgreements.projects.budgetLines.currency',
            'grantAgreements.projects.budgetLines.glAccount',
        ];
    }

    public function show(int|string $donor)
    {
        $record = $this->findDonorAcrossFiscalYears($donor);

        return response()->json([
            'success' => true,
            'data' => $record->load($this->integratedRelations()),
        ]);
    }

    public function destroyProject(int|string $donor, int|string $project)
    {
        $donorModel = $this->findDonorAcrossFiscalYears($donor);
        $projectModel = Project::query()->withoutGlobalScope('fiscal_year_context')->findOrFail($project);
        $belongsToDonor = $donorModel->grantAgreements()
            ->withoutGlobalScope('fiscal_year_context')
            ->whereKey($projectModel->grant_agreement_id)
            ->exists();
        if (! $belongsToDonor) {
            return response()->json(['message' => 'Project tidak terhubung ke Funder ini.'], 404);
        }

        $projectModel->delete();
        return response()->json(['success' => true, 'message' => 'Project berhasil dihapus.']);
    }

    public function storeDraft(Request $request)
    {
        $data = $request->validate([
            'donor.id' => 'nullable|integer|exists:donors,id',
            'donor' => 'required|array',
            'donor.code' => 'required|string|max:30|unique:donors,code,' . ((int) $request->input('donor.id')),
            'donor.name' => 'required|string|max:150',
            'donor.type' => 'nullable|string|max:50',
            'donor.lead_applicant' => 'nullable|string|max:150',
            'donor.country' => 'nullable|string|max:100',
            'donor.contact_person' => 'nullable|string|max:100',
            'donor.email' => 'nullable|email|max:150',
            'donor.phone' => 'nullable|string|max:50',
        ]);

        $draftPayload = $request->except(['documents']);
        $donor = ! empty($data['donor']['id']) ? $this->findDonorAcrossFiscalYears($data['donor']['id']) : Donor::create(array_merge($data['donor'], [
            'type' => $data['donor']['type'] ?? 'Other',
            'status' => 'inactive',
            'is_active' => false,
        ]));
        $donor->update(['draft_payload' => $draftPayload, 'status' => 'inactive', 'is_active' => false]);

        return response()->json(['success' => true, 'data' => $donor, 'message' => 'Funder draft berhasil disimpan.'], 201);
    }

    private const MAIN_SPREADSHEET_HEADERS = [
        'relation_no', 'donor_code', 'donor_name', 'donor_type', 'lead_applicant',
        'donor_country', 'donor_contact_person', 'donor_email', 'donor_phone',
        'grant_no', 'agreement_no', 'agreement_date', 'grant_name', 'grant_value',
        'currency_code', 'bank_account_number', 'funding_source', 'grant_status',
        'grant_start_date', 'grant_end_date', 'reporting_period', 'donor_fiscal_calendar',
        'terms_conditions', 'programme_code', 'programme_name', 'project_code',
        'project_name', 'project_theme', 'project_manager_pic', 'project_start_date',
        'project_end_date', 'project_budget', 'project_status',
    ];

    private const FRAMEWORK_WORKPLAN_HEADERS = [
        'relation_no', 'project_code', 'record_type', 'level', 'code', 'output_code',
        'description_activity', 'indicator', 'baseline', 'target',
        'start_date', 'end_date', 'workplan_status',
    ];

    private const BUDGET_SPREADSHEET_HEADERS = [
        'relation_no', 'project_code', 'budget_line_code', 'item_description',
        'budget_category', 'loe_qty', 'loe_unit', 'quantity', 'unit', 'frequency',
        'frequency_unit', 'unit_price', 'currency_code', 'exchange_rate',
        'total_amount', 'total_idr', 'coa_code',
    ];

    private const REPORTING_SPREADSHEET_HEADERS = [
        'relation_no', 'grant_no', 'report_type', 'period_label', 'due_date',
        'status', 'reminder_days', 'notes',
    ];

    private function formatExportDate(mixed $value): ?string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }
        $raw = trim((string) ($value ?? ''));
        if ($raw === '') {
            return null;
        }

        return substr($raw, 0, 10);
    }

    private function parseSpreadsheetNumber(mixed $val): float
    {
        if (is_numeric($val)) {
            return (float) $val;
        }
        if ($val === null || trim((string) $val) === '') {
            return 0.0;
        }
        $str = preg_replace('/[^0-9,.-]/', '', (string) $val);
        if ($str === null || $str === '') {
            return 0.0;
        }
        if (str_contains($str, ',') && str_contains($str, '.')) {
            if (strrpos($str, '.') > strrpos($str, ',')) {
                $str = str_replace(',', '', $str);
            } else {
                $str = str_replace('.', '', $str);
                $str = str_replace(',', '.', $str);
            }
        } elseif (str_contains($str, ',')) {
            $str = str_replace(',', '.', $str);
        } elseif (preg_match('/^-?\d{1,3}(\.\d{3})+$/', $str)) {
            $str = str_replace('.', '', $str);
        }

        return is_numeric($str) ? (float) $str : 0.0;
    }

    private function parseSpreadsheetDate(mixed $val, ?string $default = null): ?string
    {
        if ($val === null) {
            return $default;
        }
        if ($val instanceof \DateTimeInterface) {
            return $val->format('Y-m-d');
        }
        if (is_numeric($val)) {
            $numeric = (float) $val;
            if ($numeric > 20000 && $numeric < 100000) {
                try {
                    return ExcelDate::excelToDateTimeObject($numeric)->format('Y-m-d');
                } catch (Throwable) {
                    // Fall through to string parsing.
                }
            }
        }
        $trimmed = trim((string) $val);
        if (in_array(strtolower($trimmed), ['', 'null', 'none', '-', 'contoh', 'wajib'], true)) {
            return $default;
        }
        try {
            return \Illuminate\Support\Carbon::parse($trimmed)->toDateString();
        } catch (Throwable) {
            return $default;
        }
    }

    private function normalizeHeaderKey(mixed $header): string
    {
        $clean = ltrim(trim((string) ($header ?? '')), "\xEF\xBB\xBF");
        $clean = strtolower($clean);
        $clean = preg_replace('/[^a-z0-9]+/', '_', $clean) ?? '';

        return trim($clean, '_');
    }

    private function mapSpreadsheetRow(array $headers, array $row, array $aliases = []): array
    {
        $cells = array_values($row);
        $mapped = [];
        foreach ($headers as $index => $headerKey) {
            if ($headerKey === '') {
                continue;
            }
            $canonical = $aliases[$headerKey] ?? $headerKey;
            $value = $cells[$index] ?? null;
            if (! array_key_exists($canonical, $mapped) || trim((string) ($mapped[$canonical] ?? '')) === '') {
                $mapped[$canonical] = $value;
            }
        }

        return $mapped;
    }

    private function loadSpreadsheetFile(string $realPath, string $extension): Spreadsheet
    {
        if (in_array(strtolower($extension), ['csv', 'txt'], true)) {
            $sample = '';
            $handle = @fopen($realPath, 'r');
            if ($handle !== false) {
                while (! feof($handle)) {
                    $line = fgets($handle);
                    if ($line !== false && trim($line) !== '') {
                        $sample = $line;
                        break;
                    }
                }
                fclose($handle);
            }
            $reader = new CsvReader();
            $reader->setInputEncoding('UTF-8');
            if ($sample !== '' && substr_count($sample, ';') > substr_count($sample, ',')) {
                $reader->setDelimiter(';');
            }

            return $reader->load($realPath);
        }

        return IOFactory::load($realPath);
    }

    private function isGuideSheetHeaders(array $headers): bool
    {
        $nonEmpty = array_values(array_filter($headers, static fn ($h) => $h !== ''));
        if (count($nonEmpty) < 2) {
            return false;
        }

        return in_array($nonEmpty[0], ['field', 'document_type', 'urutan'], true)
            && in_array($nonEmpty[1], ['contoh', 'contoh_nama_file', 'donor_grant_project'], true);
    }

    private function findWorksheetByNames(Spreadsheet $workbook, array $candidateNames): ?Worksheet
    {
        $targets = array_map(static fn (string $name) => strtolower(trim($name)), $candidateNames);
        foreach ($workbook->getAllSheets() as $sheet) {
            if (in_array(strtolower(trim($sheet->getTitle())), $targets, true)) {
                return $sheet;
            }
        }

        return null;
    }

    private function resolveMainWorksheet(Spreadsheet $workbook, array $headerAliases): Worksheet
    {
        $named = $this->findWorksheetByNames($workbook, ['Input Data', 'Import Data']);
        if ($named !== null) {
            return $named;
        }

        foreach ($workbook->getAllSheets() as $sheet) {
            $firstRow = $sheet->rangeToArray('A1:'.$sheet->getHighestColumn().'1', null, true, true, false)[0] ?? [];
            $normalized = array_map(
                fn ($header) => $headerAliases[$this->normalizeHeaderKey($header)] ?? $this->normalizeHeaderKey($header),
                $firstRow
            );
            if (in_array('donor_code', $normalized, true) && in_array('grant_no', $normalized, true)) {
                return $sheet;
            }
        }

        return $workbook->getActiveSheet();
    }

    private function buildFilteredExportEntries(Request $request): \Illuminate\Support\Collection
    {
        $donors = Donor::query()
            ->withoutGlobalScope('fiscal_year_context')
            ->with($this->integratedRelations())
            ->orderByDesc('id')
            ->get();

        $fiscalYearId = $request->filled('fiscal_year_id') ? $request->integer('fiscal_year_id') : null;
        $fiscalYear = $fiscalYearId
            ? FiscalYear::query()->withoutGlobalScope('fiscal_year_context')->find($fiscalYearId)
            : null;
        $statusFilter = trim((string) $request->query('status', ''));
        $search = mb_strtolower(trim((string) $request->query('search', '')));

        $entries = $donors->flatMap(function (Donor $donor) {
            if ($donor->grantAgreements->isEmpty()) {
                $draft = is_array($donor->draft_payload) ? $donor->draft_payload : null;
                $draftGrant = is_array($draft['grant'] ?? null) ? $draft['grant'] : null;
                $draftProject = is_array($draft['project'] ?? null) ? $draft['project'] : null;
                $draftRelationNo = trim((string) ($draft['relation_no'] ?? $draftProject['relation_no'] ?? $draftGrant['relation_no'] ?? $donor->relation_number ?? ''));
                $draftStatus = (string) ($draftGrant['status'] ?? ($donor->is_active ? 'active' : 'draft'));

                return [[
                    'donor' => $donor,
                    'grant' => null,
                    'project' => null,
                    'draft' => $draft,
                    'relation_no' => $draftRelationNo,
                    'status' => $draftStatus,
                    'is_draft' => true,
                ]];
            }

            return $donor->grantAgreements->flatMap(function (GrantAgreement $grant) use ($donor) {
                $projects = $grant->projects->isEmpty() ? collect([null]) : $grant->projects;

                return $projects->map(function (?Project $project) use ($donor, $grant) {
                    return [
                        'donor' => $donor,
                        'grant' => $grant,
                        'project' => $project,
                        'draft' => null,
                        'relation_no' => (string) ($project?->relation_no ?: $grant->relation_no ?: $donor->relation_number),
                        'status' => (string) ($grant->status ?: ($donor->is_active ? 'active' : 'inactive')),
                        'is_draft' => false,
                    ];
                });
            });
        });

        return $entries->filter(function (array $entry) use ($fiscalYearId, $fiscalYear, $statusFilter, $search) {
            /** @var Donor $donor */
            $donor = $entry['donor'];
            /** @var GrantAgreement|null $grant */
            $grant = $entry['grant'];
            /** @var Project|null $project */
            $project = $entry['project'];
            $draft = $entry['draft'];

            if ($fiscalYearId) {
                $matchesYear = false;
                if ($project && $project->fiscalYears->contains('id', $fiscalYearId)) {
                    $matchesYear = true;
                } elseif ($grant && (int) $grant->fiscal_year_id === $fiscalYearId) {
                    $matchesYear = true;
                } elseif ($donor->fiscal_year_id && (int) $donor->fiscal_year_id === $fiscalYearId) {
                    $matchesYear = true;
                } elseif ($fiscalYear) {
                    $start = $this->formatExportDate($project?->start_date ?? $grant?->start_date ?? ($draft['project']['start_date'] ?? $draft['grant']['start_date'] ?? null));
                    $end = $this->formatExportDate($project?->end_date ?? $grant?->end_date ?? ($draft['project']['end_date'] ?? $draft['grant']['end_date'] ?? null));
                    $fyStart = $this->formatExportDate($fiscalYear->start_date);
                    $fyEnd = $this->formatExportDate($fiscalYear->end_date);
                    if ($start && $end && $fyStart && $fyEnd && $start <= $fyEnd && $end >= $fyStart) {
                        $matchesYear = true;
                    }
                }
                if (! $matchesYear) {
                    return false;
                }
            }

            if ($statusFilter !== '' && strtoupper($statusFilter) !== 'ALL') {
                if (strtolower($entry['status']) !== strtolower($statusFilter)) {
                    return false;
                }
            }

            if ($search !== '') {
                $haystack = mb_strtolower(implode(' ', array_filter([
                    $entry['relation_no'],
                    $donor->code,
                    $donor->name,
                    $donor->type,
                    $grant?->grant_no ?? ($draft['grant']['grant_no'] ?? null),
                    $grant?->agreement_no ?? ($draft['grant']['agreement_no'] ?? null),
                    $grant?->agreement_name ?? ($draft['grant']['agreement_name'] ?? null),
                    $project?->code ?? ($draft['project']['code'] ?? null),
                    $project?->name ?? ($draft['project']['name'] ?? null),
                ], static fn ($value) => $value !== null && $value !== '')));
                if (! str_contains($haystack, $search)) {
                    return false;
                }
            }

            return true;
        })->values();
    }

    public function export(Request $request)
    {
        $entries = $this->buildFilteredExportEntries($request);
        $format = strtolower((string) $request->query('format', 'csv'));

        if ($format === 'json') {
            $payload = $entries->map(function (array $entry) {
                /** @var Donor $donor */
                $donor = $entry['donor'];
                /** @var GrantAgreement|null $grant */
                $grant = $entry['grant'];
                /** @var Project|null $project */
                $project = $entry['project'];
                $draft = $entry['draft'];

                $fiscalYears = $project?->fiscalYears?->pluck('year')->filter()->unique()->values()->all() ?? [];
                if (empty($fiscalYears) && $grant?->fiscalYear?->year) {
                    $fiscalYears = [$grant->fiscalYear->year];
                }

                $documentsCount = count((array) ($grant?->supporting_documents ?? []))
                    + ($grant?->agreement_document_path ? 1 : 0);

                return [
                    'relation_no' => $entry['relation_no'],
                    'is_draft' => $entry['is_draft'],
                    'status' => $entry['status'],
                    'fiscal_years' => $fiscalYears,
                    'documents_count' => $documentsCount,
                    'donor' => array_merge(
                        $donor->only(['id', 'code', 'name', 'type', 'lead_applicant', 'country', 'contact_person', 'email', 'phone', 'status', 'is_active'])
                    ),
                    'grant' => $grant ? array_merge(
                        $grant->only(['id', 'grant_no', 'agreement_no', 'agreement_name', 'terms_conditions', 'reporting_period', 'donor_fiscal_calendar', 'grant_value', 'status']),
                        [
                            'agreement_date' => $this->formatExportDate($grant->agreement_date),
                            'start_date' => $this->formatExportDate($grant->start_date),
                            'end_date' => $this->formatExportDate($grant->end_date),
                            'currency_id' => $grant->currency_id,
                            'currency_code' => $grant->currency?->code,
                            'funding_source_id' => $grant->funding_source_id,
                            'funding_source_name' => $grant->fundingSource?->name,
                            'bank_account_id' => $grant->bank_account_id,
                            'bank_account_number' => $grant->bankAccount?->account_number,
                        ]
                    ) : ($draft['grant'] ?? []),
                    'programme' => $project?->program?->only(['id', 'code', 'name', 'objective']) ?? ($draft['programme'] ?? []),
                    'project' => $project ? array_merge(
                        $project->only(['id', 'code', 'name', 'program_id', 'theme', 'manager_name', 'total_budget', 'is_active']),
                        [
                            'start_date' => $this->formatExportDate($project->start_date),
                            'end_date' => $this->formatExportDate($project->end_date),
                            'status' => $project->is_active ? 'active' : 'inactive',
                            'partner_ids' => $project->partners->pluck('id')->values()->all(),
                            'funding_source_ids' => $project->fundingSources->pluck('id')->values()->all(),
                        ]
                    ) : ($draft['project'] ?? []),
                    'partners' => $project?->partners?->map->only(['id', 'code', 'name'])->values() ?? [],
                    'funding_sources' => $project?->fundingSources?->map->only(['id', 'code', 'name'])->values() ?? [],
                    'frameworks' => $project?->logframes?->map->only(['relation_no', 'level', 'code', 'description', 'indicator', 'baseline', 'target'])->values() ?? ($draft['frameworks'] ?? []),
                    'workplans' => $project?->workplans?->map(fn (ProjectWorkplan $wp) => [
                        'relation_no' => $wp->relation_no,
                        'activity_code' => $wp->activity_code,
                        'output_code' => $wp->output_code,
                        'activity' => $wp->activity,
                        'start_date' => $this->formatExportDate($wp->start_date),
                        'end_date' => $this->formatExportDate($wp->end_date),
                        'status' => $wp->status,
                        'baseline' => $wp->baseline,
                    ])->values() ?? ($draft['workplans'] ?? []),
                    'budgets' => $project?->budgetLines?->map(fn (BudgetLine $budget) => array_merge(
                        $budget->only(['relation_no', 'line_code', 'description', 'budget_category_id', 'loe_qty', 'loe_unit', 'quantity', 'unit_of_measure_id', 'frequency', 'frequency_unit', 'unit_price', 'currency_id', 'exchange_rate', 'total_amount', 'base_amount']),
                        [
                            'budget_category_name' => $budget->budgetCategory?->name,
                            'unit' => $budget->unitOfMeasure?->code ?? $budget->unitOfMeasure?->name,
                            'unit_of_measure_name' => $budget->unitOfMeasure?->name,
                            'currency_code' => $budget->currency?->code ?? $grant?->currency?->code,
                            'coa_code' => $budget->glAccount?->code,
                            'total_idr' => $budget->base_amount,
                        ]
                    ))->values() ?? ($draft['budgets'] ?? []),
                    'deadlines' => $grant
                        ? $grant->reportingDeadlines->map(fn (GrantReportingDeadline $dl) => [
                            'report_type' => $dl->report_type,
                            'period_label' => $dl->period_label,
                            'due_date' => $this->formatExportDate($dl->due_date),
                            'status' => $dl->status,
                            'notes' => $dl->notes,
                            'reminder_days' => $dl->reminder_days,
                        ])->values()
                        : ($draft['deadlines'] ?? []),
                ];
            })->values();

            return response()->json([
                'template_version' => 'donor-grant-integrated-v1',
                'records' => $payload,
            ]);
        }

        $mainRowForEntry = function (array $entry): array {
            /** @var Donor $donor */
            $donor = $entry['donor'];
            /** @var GrantAgreement|null $grant */
            $grant = $entry['grant'];
            /** @var Project|null $project */
            $project = $entry['project'];
            $draft = $entry['draft'];
            $draftGrant = is_array($draft['grant'] ?? null) ? $draft['grant'] : [];
            $draftProject = is_array($draft['project'] ?? null) ? $draft['project'] : [];
            $draftProgramme = is_array($draft['programme'] ?? null) ? $draft['programme'] : [];

            return [
                $entry['relation_no'],
                $donor->code,
                $donor->name,
                $donor->type,
                $donor->lead_applicant,
                $donor->country,
                $donor->contact_person,
                $donor->email,
                $donor->phone,
                $grant?->grant_no ?? ($draftGrant['grant_no'] ?? null),
                $grant?->agreement_no ?? ($draftGrant['agreement_no'] ?? null),
                $this->formatExportDate($grant?->agreement_date ?? ($draftGrant['agreement_date'] ?? null)),
                $grant?->agreement_name ?? ($draftGrant['agreement_name'] ?? null),
                $grant?->grant_value ?? ($draftGrant['grant_value'] ?? null),
                $grant?->currency?->code ?? null,
                $grant?->bankAccount?->account_number ?? null,
                $grant?->fundingSource?->name ?? $grant?->fundingSource?->code ?? null,
                $grant?->status ?? ($draftGrant['status'] ?? ($donor->is_active ? 'active' : 'draft')),
                $this->formatExportDate($grant?->start_date ?? ($draftGrant['start_date'] ?? null)),
                $this->formatExportDate($grant?->end_date ?? ($draftGrant['end_date'] ?? null)),
                $grant?->reporting_period ?? ($draftGrant['reporting_period'] ?? null),
                $grant?->donor_fiscal_calendar ?? ($draftGrant['donor_fiscal_calendar'] ?? null),
                $grant?->terms_conditions ?? ($draftGrant['terms_conditions'] ?? null),
                $project?->program?->code ?? ($draftProgramme['code'] ?? null),
                $project?->program?->name ?? ($draftProgramme['name'] ?? null),
                $project?->code ?? ($draftProject['code'] ?? null),
                $project?->name ?? ($draftProject['name'] ?? null),
                $project?->theme ?? ($draftProject['theme'] ?? null),
                $project?->manager_name ?? ($draftProject['manager_name'] ?? null),
                $this->formatExportDate($project?->start_date ?? ($draftProject['start_date'] ?? null)),
                $this->formatExportDate($project?->end_date ?? ($draftProject['end_date'] ?? null)),
                $project?->total_budget ?? ($draftProject['total_budget'] ?? null),
                $project ? ($project->is_active ? 'active' : 'inactive') : ($entry['is_draft'] ? 'draft' : null),
            ];
        };

        if ($format === 'xlsx') {
            $workbook = new Spreadsheet();
            $sheets = [
                'Import Data' => [self::MAIN_SPREADSHEET_HEADERS],
                'A Donor' => [['relation_no', 'donor_code', 'donor_name', 'donor_type', 'lead_applicant', 'country', 'contact_person', 'email', 'phone', 'status']],
                'B Program Project' => [['relation_no', 'grant_no', 'grant_value', 'programme_code', 'programme_name', 'project_code', 'project_name', 'theme', 'manager_pic', 'project_start_date', 'project_end_date', 'project_budget', 'project_status']],
                'C Grant Agreement' => [['relation_no', 'grant_no', 'agreement_no', 'agreement_date', 'agreement_name', 'grant_start_date', 'grant_end_date', 'currency_code', 'funding_source', 'bank_account', 'reporting_period', 'donor_fiscal_calendar', 'terms_conditions', 'grant_status']],
                'D Framework Workplan' => [self::FRAMEWORK_WORKPLAN_HEADERS],
                'E Project Budget' => [self::BUDGET_SPREADSHEET_HEADERS],
                'F Donor Reporting' => [self::REPORTING_SPREADSHEET_HEADERS],
                'G Documents' => [['relation_no', 'grant_no', 'project_code', 'document_type', 'file_path', 'status']],
            ];
            $seenDonors = [];
            $seenGrants = [];
            $seenProjects = [];

            foreach ($entries as $entry) {
                /** @var Donor $donor */
                $donor = $entry['donor'];
                /** @var GrantAgreement|null $grant */
                $grant = $entry['grant'];
                /** @var Project|null $project */
                $project = $entry['project'];
                $relationNo = $entry['relation_no'];

                $sheets['Import Data'][] = $mainRowForEntry($entry);

                if (! isset($seenDonors[$donor->id])) {
                    $sheets['A Donor'][] = [
                        $relationNo, $donor->code, $donor->name, $donor->type, $donor->lead_applicant,
                        $donor->country, $donor->contact_person, $donor->email, $donor->phone,
                        $donor->status ?: ($donor->is_active ? 'active' : 'inactive'),
                    ];
                    $seenDonors[$donor->id] = true;
                }

                if ($project && ! isset($seenProjects[$project->id])) {
                    $sheets['B Program Project'][] = [
                        $relationNo, $grant?->grant_no, $grant?->grant_value,
                        $project->program?->code, $project->program?->name,
                        $project->code, $project->name, $project->theme, $project->manager_name,
                        $this->formatExportDate($project->start_date), $this->formatExportDate($project->end_date),
                        $project->total_budget, $project->is_active ? 'active' : 'inactive',
                    ];
                    foreach ($project->logframes as $framework) {
                        $sheets['D Framework Workplan'][] = [
                            $relationNo, $project->code, 'framework', $framework->level,
                            $framework->code, null, $framework->description, $framework->indicator,
                            $framework->baseline, $framework->target,
                            $this->formatExportDate($framework->period_start),
                            $this->formatExportDate($framework->period_end),
                            null,
                        ];
                    }
                    foreach ($project->workplans as $workplan) {
                        $sheets['D Framework Workplan'][] = [
                            $relationNo, $project->code, 'workplan', 'activity',
                            $workplan->activity_code, $workplan->output_code, $workplan->activity,
                            null, $workplan->baseline, null,
                            $this->formatExportDate($workplan->start_date),
                            $this->formatExportDate($workplan->end_date),
                            $workplan->status,
                        ];
                    }
                    foreach ($project->budgetLines as $budget) {
                        $sheets['E Project Budget'][] = [
                            $relationNo, $project->code, $budget->line_code, $budget->description,
                            $budget->budgetCategory?->name ?? $budget->budgetCategory?->code ?? $budget->budget_category_id,
                            $budget->loe_qty, $budget->loe_unit, $budget->quantity,
                            $budget->unitOfMeasure?->name ?? $budget->unitOfMeasure?->code,
                            $budget->frequency, $budget->frequency_unit, $budget->unit_price,
                            $budget->currency?->code ?? $grant?->currency?->code, $budget->exchange_rate,
                            $budget->total_amount, $budget->base_amount, $budget->glAccount?->code,
                        ];
                    }
                    $seenProjects[$project->id] = true;
                }

                if ($grant && ! isset($seenGrants[$grant->id])) {
                    $sheets['C Grant Agreement'][] = [
                        $relationNo, $grant->grant_no, $grant->agreement_no,
                        $this->formatExportDate($grant->agreement_date), $grant->agreement_name,
                        $this->formatExportDate($grant->start_date), $this->formatExportDate($grant->end_date),
                        $grant->currency?->code, $grant->fundingSource?->name, $grant->bankAccount?->account_number,
                        $grant->reporting_period, $grant->donor_fiscal_calendar, $grant->terms_conditions, $grant->status,
                    ];
                    foreach ($grant->reportingDeadlines as $deadline) {
                        $sheets['F Donor Reporting'][] = [
                            $relationNo, $grant->grant_no, $deadline->report_type, $deadline->period_label,
                            $this->formatExportDate($deadline->due_date), $deadline->status,
                            $deadline->reminder_days, $deadline->notes,
                        ];
                    }
                    foreach ((array) $grant->supporting_documents as $type => $path) {
                        $sheets['G Documents'][] = [$relationNo, $grant->grant_no, $project?->code, $type, $path, $path ? 'uploaded' : 'not_uploaded'];
                    }
                    if ($grant->agreement_document_path) {
                        $sheets['G Documents'][] = [$relationNo, $grant->grant_no, $project?->code, 'agreement_document', $grant->agreement_document_path, 'uploaded'];
                    }
                    $seenGrants[$grant->id] = true;
                }
            }

            foreach ($sheets as $title => $sheetRows) {
                $sheet = $title === 'Import Data' ? $workbook->getActiveSheet() : $workbook->createSheet();
                $sheet->setTitle($title);
                $sheet->fromArray($sheetRows, null, 'A1');
                $lastColumn = $sheet->getHighestColumn();
                $sheet->getStyle("A1:{$lastColumn}1")->getFont()->setBold(true)->getColor()->setARGB('FFFFFFFF');
                $sheet->getStyle("A1:{$lastColumn}1")->getFill()->setFillType('solid')->getStartColor()->setARGB('FF0F766E');
                $sheet->getStyle("A1:{$lastColumn}".$sheet->getHighestRow())->getAlignment()->setVertical('center');
                $sheet->freezePane('A2');
                $sheet->setAutoFilter("A1:{$lastColumn}1");
                for ($columnIndex = 1; $columnIndex <= Coordinate::columnIndexFromString($lastColumn); $columnIndex++) {
                    $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($columnIndex))->setAutoSize(true);
                }
            }
            $workbook->setActiveSheetIndex(0);

            return response()->streamDownload(function () use ($workbook) {
                (new Xlsx($workbook))->save('php://output');
            }, 'donor-grant-integrated-'.now()->format('Y-m-d').'.xlsx', [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ]);
        }

        // Canonical CSV export — uses the exact snake_case headers accepted by import() so CSV is round-trip safe.
        $rows = [self::MAIN_SPREADSHEET_HEADERS];
        foreach ($entries as $entry) {
            $rows[] = $mainRowForEntry($entry);
        }

        return response()->streamDownload(function () use ($rows) {
            $handle = fopen('php://output', 'w');
            fwrite($handle, "\xEF\xBB\xBF");
            foreach ($rows as $row) {
                fputcsv($handle, $row);
            }
            fclose($handle);
        }, 'donor-grant-integrated-'.now()->format('Y-m-d').'.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    public function import(Request $request)
    {
        $request->validate(['file' => 'required|file|mimes:csv,txt,xlsx,xls|max:20480']);

        $mainHeaderAliases = [
            'nomor_relasi' => 'relation_no',
            'kode_donor' => 'donor_code',
            'nama_donor' => 'donor_name',
            'tipe_donor' => 'donor_type',
            'lead_applicant_intermediary' => 'lead_applicant',
            'negara_donor' => 'donor_country',
            'kontak_donor' => 'donor_contact_person',
            'donor_contact' => 'donor_contact_person',
            'email_donor' => 'donor_email',
            'telepon_donor' => 'donor_phone',
            'nomor_grant' => 'grant_no',
            'nomor_agreement' => 'agreement_no',
            'tanggal_agreement' => 'agreement_date',
            'nama_agreement' => 'grant_name',
            'agreement_name' => 'grant_name',
            'nilai_grant' => 'grant_value',
            'currency' => 'currency_code',
            'bank_account' => 'bank_account_number',
            'status_grant' => 'grant_status',
            'grant_start' => 'grant_start_date',
            'mulai_grant' => 'grant_start_date',
            'grant_end' => 'grant_end_date',
            'selesai_grant' => 'grant_end_date',
            'periode_reporting' => 'reporting_period',
            'fiscal_calendar_donor' => 'donor_fiscal_calendar',
            'syarat_ketentuan' => 'terms_conditions',
            'kode_programme' => 'programme_code',
            'nama_programme' => 'programme_name',
            'kode_project' => 'project_code',
            'nama_project' => 'project_name',
            'tema_project' => 'project_theme',
            'project_manager_pic' => 'project_manager_pic',
            'project_start' => 'project_start_date',
            'mulai_project' => 'project_start_date',
            'project_end' => 'project_end_date',
            'selesai_project' => 'project_end_date',
            'budget_project' => 'project_budget',
            'status_project' => 'project_status',
        ];

        try {
            $uploadedFile = $request->file('file');
            $workbook = $this->loadSpreadsheetFile(
                $uploadedFile->getRealPath(),
                (string) $uploadedFile->getClientOriginalExtension()
            );
            $mainSheet = $this->resolveMainWorksheet($workbook, $mainHeaderAliases);
            $sheetRows = $mainSheet->toArray(null, true, true, false);
            $rawHeaders = array_shift($sheetRows) ?: [];
            $headers = array_map(fn ($value) => $this->normalizeHeaderKey($value), $rawHeaders);

            $decodeRows = static function ($value): array {
                if (is_array($value)) {
                    return $value;
                }
                $value = trim((string) $value);
                if ($value === '') {
                    return [];
                }
                $decoded = json_decode($value, true);

                return is_array($decoded) ? array_values(array_filter($decoded, 'is_array')) : [];
            };

            $indexedRows = function (array $values, string $prefix, array $fields, int $max = 10): array {
                $rows = [];
                for ($index = 1; $index <= $max; $index++) {
                    $row = [];
                    $hasValue = false;
                    foreach ($fields as $field => $aliases) {
                        foreach ((array) $aliases as $alias) {
                            $key = $prefix.$index.'_'.$alias;
                            if (array_key_exists($key, $values) && trim((string) $values[$key]) !== '') {
                                $row[$field] = in_array($field, ['start_date', 'end_date', 'due_date'], true)
                                    ? $this->parseSpreadsheetDate($values[$key])
                                    : trim((string) $values[$key]);
                                $hasValue = true;
                                break;
                            }
                        }
                    }
                    if ($hasValue) {
                        $rows[] = $row;
                    }
                }

                return $rows;
            };

            $ignoredDonorCodes = [
                'donor_code', 'field', 'contoh', 'urutan', 'tambah project', 'tambah grant',
                'tambah donor', 'catatan', 'document type', 'no', 'keterangan', 'wajib',
            ];

            $records = [];
            $warnings = [];

            foreach ($sheetRows as $rowOffset => $row) {
                $rowNumber = $rowOffset + 2;
                $hasAnyContent = false;
                foreach ($row as $cell) {
                    if ($cell !== null && trim((string) $cell) !== '') {
                        $hasAnyContent = true;
                        break;
                    }
                }
                if (! $hasAnyContent) {
                    continue;
                }

                $values = $this->mapSpreadsheetRow($headers, $row, $mainHeaderAliases);
                if (empty($values)) {
                    continue;
                }

                $donorCode = trim((string) ($values['donor_code'] ?? ''));
                $grantNo = trim((string) ($values['grant_no'] ?? ''));
                $projectCode = trim((string) ($values['project_code'] ?? ''));

                if (in_array(strtolower($donorCode), $ignoredDonorCodes, true)) {
                    continue;
                }
                if (in_array(strtolower($grantNo), ['grant_no', 'contoh', 'wajib'], true)) {
                    continue;
                }
                if (in_array(strtolower($projectCode), ['project_code', 'contoh', 'wajib'], true)) {
                    continue;
                }
                if (str_starts_with($donorCode, '#') || str_starts_with($donorCode, '//')) {
                    continue;
                }

                if ($donorCode === '' || $grantNo === '' || $projectCode === '') {
                    $missing = array_values(array_filter([
                        $donorCode === '' ? 'donor_code' : null,
                        $grantNo === '' ? 'grant_no' : null,
                        $projectCode === '' ? 'project_code' : null,
                    ]));
                    $warnings[] = "Sheet {$mainSheet->getTitle()} baris {$rowNumber} dilewati: kolom wajib kosong (".implode(', ', $missing).').';
                    continue;
                }

                $currencyValue = trim((string) ($values['currency_code'] ?? $values['currency_id'] ?? ''));
                $currencyCodeUpper = strtoupper($currencyValue ?: 'IDR');
                $grantStartDate = $this->parseSpreadsheetDate($values['grant_start_date'] ?? null, now()->toDateString());
                $grantEndDate = $this->parseSpreadsheetDate($values['grant_end_date'] ?? null, now()->addYear()->toDateString());
                $agreementDate = $this->parseSpreadsheetDate($values['agreement_date'] ?? null, null);
                $projectStartDate = $this->parseSpreadsheetDate($values['project_start_date'] ?? null, $grantStartDate);
                $projectEndDate = $this->parseSpreadsheetDate($values['project_end_date'] ?? null, $grantEndDate);

                $rawGrantStatus = strtolower(trim((string) ($values['grant_status'] ?? '')));
                $grantStatus = in_array($rawGrantStatus, ['draft', 'active', 'closed', 'suspended'], true) ? $rawGrantStatus : 'draft';
                $rawProjectStatus = strtolower(trim((string) ($values['project_status'] ?? '')));
                $projectActive = ! in_array($rawProjectStatus, ['inactive', 'closed', '0', 'false', 'no'], true);

                $inlineFrameworks = $decodeRows($values['framework_json'] ?? $values['framework_workplan_json'] ?? null);
                $inlineWorkplans = $indexedRows($values, 'workplan_', [
                    'activity_code' => ['activity_code', 'code'], 'activity' => ['activity'], 'output_code' => ['output_code'],
                    'start_date' => ['start_date'], 'end_date' => ['end_date'], 'status' => ['status'], 'baseline' => ['baseline'], 'notes' => ['notes'],
                ]);
                $inlineDeadlines = $indexedRows($values, 'reporting_', [
                    'report_type' => ['report_type', 'type'], 'period_label' => ['period_label', 'period'], 'due_date' => ['due_date'],
                    'status' => ['status'], 'reminder_days' => ['reminder_days'], 'notes' => ['notes'],
                ]);

                $records[] = [
                    'row_number' => $rowNumber,
                    'relation_no' => ! empty($values['relation_no']) ? trim((string) $values['relation_no']) : null,
                    'currency_value' => $currencyValue,
                    'currency_code' => $currencyCodeUpper,
                    'bank_account_number' => trim((string) ($values['bank_account_number'] ?? '')),
                    'funding_source' => trim((string) ($values['funding_source'] ?? '')),
                    'donor' => [
                        'code' => $donorCode,
                        'name' => ! empty($values['donor_name']) ? trim((string) $values['donor_name']) : $donorCode,
                        'type' => ! empty($values['donor_type']) ? trim((string) $values['donor_type']) : 'Other',
                        'lead_applicant' => ! empty($values['lead_applicant']) ? trim((string) $values['lead_applicant']) : null,
                        'country' => ! empty($values['donor_country']) ? trim((string) $values['donor_country']) : null,
                        'contact_person' => ! empty($values['donor_contact_person']) ? trim((string) $values['donor_contact_person']) : null,
                        'email' => ! empty($values['donor_email']) ? trim((string) $values['donor_email']) : null,
                        'phone' => ! empty($values['donor_phone']) ? trim((string) $values['donor_phone']) : null,
                    ],
                    'grant' => [
                        'grant_no' => $grantNo,
                        'agreement_no' => ! empty($values['agreement_no']) ? trim((string) $values['agreement_no']) : null,
                        'agreement_date' => $agreementDate,
                        'agreement_name' => ! empty($values['grant_name']) ? trim((string) $values['grant_name']) : $grantNo,
                        'terms_conditions' => ! empty($values['terms_conditions']) ? trim((string) $values['terms_conditions']) : null,
                        'reporting_period' => ! empty($values['reporting_period']) ? trim((string) $values['reporting_period']) : null,
                        'donor_fiscal_calendar' => in_array(strtoupper(trim((string) ($values['donor_fiscal_calendar'] ?? ''))), ['JAN_DEC', 'APR_MAR'], true)
                            ? strtoupper(trim((string) $values['donor_fiscal_calendar']))
                            : 'JAN_DEC',
                        'grant_value' => $this->parseSpreadsheetNumber($values['grant_value'] ?? 0),
                        'status' => $grantStatus,
                        'start_date' => $grantStartDate,
                        'end_date' => $grantEndDate,
                    ],
                    'programme' => [
                        'code' => ! empty($values['programme_code']) ? trim((string) $values['programme_code']) : null,
                        'name' => ! empty($values['programme_name']) ? trim((string) $values['programme_name']) : null,
                    ],
                    'project' => [
                        'code' => $projectCode,
                        'name' => ! empty($values['project_name']) ? trim((string) $values['project_name']) : $projectCode,
                        'theme' => ! empty($values['project_theme']) ? trim((string) $values['project_theme']) : null,
                        'manager_name' => ! empty($values['project_manager_pic']) ? trim((string) $values['project_manager_pic']) : null,
                        'start_date' => $projectStartDate,
                        'end_date' => $projectEndDate,
                        'total_budget' => $this->parseSpreadsheetNumber($values['project_budget'] ?? 0),
                        'is_active' => $projectActive,
                    ],
                    'frameworks' => $inlineFrameworks,
                    'workplans' => $inlineWorkplans,
                    'deadlines' => $inlineDeadlines,
                    'has_inline_frameworks_or_workplans' => ! empty($inlineFrameworks) || ! empty($inlineWorkplans),
                ];
            }

            if (empty($records)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Template CSV/Excel Donor & Grant Terintegrasi tidak valid atau tidak memiliki baris data (pastikan kolom donor_code, grant_no, dan project_code terisi).',
                    'warnings' => $warnings,
                ], 422);
            }

            $explicitFiscalYearId = $request->filled('fiscal_year_id')
                ? $request->integer('fiscal_year_id')
                : ($request->header('X-Fiscal-Year-Id') ? (int) $request->header('X-Fiscal-Year-Id') : null);

            $summary = DB::transaction(function () use ($records, $workbook, $request, $explicitFiscalYearId, &$warnings) {
                $stats = [
                    'records' => 0,
                    'frameworks' => 0,
                    'workplans' => 0,
                    'budgets' => 0,
                    'deadlines' => 0,
                    'skipped' => count($warnings),
                ];

                $projectsByCode = [];
                $grantsByNo = [];

                foreach ($records as $record) {
                    $currencyValue = $record['currency_value'];
                    $currencyCodeUpper = $record['currency_code'];
                    $currencyId = is_numeric($currencyValue)
                        ? (int) $currencyValue
                        : DB::table('currencies')->whereRaw('UPPER(code) = ?', [$currencyCodeUpper])->value('id');

                    if (! $currencyId && $currencyCodeUpper !== '') {
                        $currencyId = DB::table('currencies')->insertGetId([
                            'code' => $currencyCodeUpper,
                            'name' => $currencyCodeUpper,
                            'symbol' => match ($currencyCodeUpper) {
                                'GBP' => '£',
                                'USD' => '$',
                                'EUR' => '€',
                                default => $currencyCodeUpper,
                            },
                            'is_base_currency' => false,
                            'is_active' => true,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);
                    }
                    if (! $currencyId) {
                        $currencyId = DB::table('currencies')->value('id');
                    }

                    $bankAccountId = null;
                    if ($record['bank_account_number'] !== '') {
                        $bankAccount = BankAccount::withoutGlobalScope('fiscal_year_context')
                            ->where('account_number', $record['bank_account_number'])
                            ->first();
                        if (! $bankAccount) {
                            throw ValidationException::withMessages([
                                'bank_account_number' => "Baris {$record['row_number']}: Bank Account {$record['bank_account_number']} tidak ditemukan.",
                            ]);
                        }
                        if ((int) $bankAccount->currency_id !== (int) $currencyId) {
                            $bankCurrency = DB::table('currencies')->where('id', $bankAccount->currency_id)->value('code');
                            throw ValidationException::withMessages([
                                'bank_account_number' => "Baris {$record['row_number']}: Currency grant {$currencyCodeUpper} tidak cocok dengan rekening {$record['bank_account_number']} ({$bankCurrency}).",
                            ]);
                        }
                        $bankAccountId = $bankAccount->id;
                    }

                    $fundingSourceId = null;
                    if ($record['funding_source'] !== '') {
                        $fsVal = $record['funding_source'];
                        $fundingSourceId = FundingSource::withoutGlobalScope('fiscal_year_context')
                            ->where(fn ($q) => $q->whereRaw('LOWER(code) = ?', [strtolower($fsVal)])->orWhereRaw('LOWER(name) = ?', [strtolower($fsVal)]))
                            ->value('id');
                        if (! $fundingSourceId) {
                            $warnings[] = "Baris {$record['row_number']}: Funding Source '{$fsVal}' tidak ditemukan di master, dilewati pada field tersebut.";
                        }
                    }

                    // Resolve Donor including soft-deleted rows to avoid unique code collision.
                    $donor = Donor::withoutGlobalScope('fiscal_year_context')
                        ->withTrashed()
                        ->firstOrNew(['code' => $record['donor']['code']]);
                    $donor->fill(array_merge($record['donor'], ['is_active' => true, 'status' => 'active']));
                    if ($donor->trashed()) {
                        $donor->restore();
                    }
                    $donor->save();

                    // Resolve GrantAgreement by globally unique grant_no including soft-deleted rows.
                    $grant = GrantAgreement::withoutGlobalScope('fiscal_year_context')
                        ->withTrashed()
                        ->where('grant_no', $record['grant']['grant_no'])
                        ->first();
                    if ($grant && ! $grant->trashed() && (int) $grant->donor_id !== (int) $donor->id) {
                        throw ValidationException::withMessages([
                            'grant_no' => "Baris {$record['row_number']}: Grant No {$record['grant']['grant_no']} sudah digunakan oleh donor lain.",
                        ]);
                    }
                    $relationNo = $this->resolveRelationNo($record, $grant);
                    $grantPayload = array_merge($record['grant'], [
                        'donor_id' => $donor->id,
                        'relation_no' => $relationNo,
                        'currency_id' => $currencyId,
                        'bank_account_id' => $bankAccountId ?? $grant?->bank_account_id,
                        'funding_source_id' => $fundingSourceId ?? $grant?->funding_source_id,
                        'fiscal_year_id' => $grant?->fiscal_year_id ?? $explicitFiscalYearId,
                        'is_active' => true,
                    ]);
                    if ($grant) {
                        if ($grant->trashed()) {
                            $grant->restore();
                        }
                        $grant->update($grantPayload);
                    } else {
                        $grant = GrantAgreement::create($grantPayload);
                    }
                    $grantsByNo[strtoupper($grant->grant_no)] = $grant;

                    // Resolve Program including soft-deleted rows.
                    $programId = null;
                    if (! empty($record['programme']['code'])) {
                        $program = Program::withoutGlobalScope('fiscal_year_context')
                            ->withTrashed()
                            ->firstOrNew(['code' => $record['programme']['code']]);
                        $program->fill([
                            'name' => $record['programme']['name'] ?: $record['programme']['code'],
                            'is_active' => true,
                        ]);
                        if ($program->trashed()) {
                            $program->restore();
                        }
                        $program->save();
                        $programId = $program->id;
                    }

                    // Resolve Project by globally unique code including soft-deleted rows.
                    $project = Project::withoutGlobalScope('fiscal_year_context')
                        ->withTrashed()
                        ->where('code', $record['project']['code'])
                        ->first();
                    $projectPayload = array_merge($record['project'], [
                        'grant_agreement_id' => $grant->id,
                        'program_id' => $programId ?? $project?->program_id,
                        'relation_no' => $relationNo,
                        'bank_account_id' => $project?->bank_account_id ?? $grant->bank_account_id,
                        'budget_currency_id' => $grant->currency_id,
                    ]);
                    if ($project) {
                        if ($project->trashed()) {
                            $project->restore();
                        }
                        $project->update($projectPayload);
                    } else {
                        $project = Project::create($projectPayload);
                    }
                    $projectsByCode[strtoupper($project->code)] = $project;

                    $resolvedFiscalYearId = $this->syncProjectFiscalYears($project, $grant, $request);

                    // Only sync inline frameworks/workplans when explicitly present on the main sheet;
                    // otherwise preserve existing rows and let sheet 'D Framework Workplan' upsert them.
                    if ($record['has_inline_frameworks_or_workplans']) {
                        $this->syncFrameworksAndWorkplans(
                            $project,
                            $grant,
                            $donor,
                            $relationNo,
                            $record['frameworks'],
                            $record['workplans'],
                            $resolvedFiscalYearId
                        );
                        $stats['frameworks'] += count($record['frameworks']);
                        $stats['workplans'] += count($record['workplans']);
                    }

                    foreach ($record['deadlines'] as $deadline) {
                        $reportType = trim((string) ($deadline['report_type'] ?? ''));
                        $dueDate = $deadline['due_date'] ?? null;
                        if ($reportType === '' || empty($dueDate)) {
                            continue;
                        }
                        $periodLabel = ! empty($deadline['period_label']) ? trim((string) $deadline['period_label']) : null;
                        $existingDeadline = GrantReportingDeadline::withTrashed()
                            ->where('grant_agreement_id', $grant->id)
                            ->where('report_type', $reportType)
                            ->where('period_label', $periodLabel)
                            ->first();
                        $deadlinePayload = [
                            'grant_agreement_id' => $grant->id,
                            'report_type' => $reportType,
                            'period_label' => $periodLabel,
                            'due_date' => $dueDate,
                            'status' => $deadline['status'] ?? 'upcoming',
                            'notes' => $deadline['notes'] ?? null,
                            'reminder_days' => (int) ($deadline['reminder_days'] ?? 7),
                        ];
                        if ($existingDeadline) {
                            if ($existingDeadline->trashed()) {
                                $existingDeadline->restore();
                            }
                            $existingDeadline->update($deadlinePayload);
                        } else {
                            GrantReportingDeadline::create($deadlinePayload);
                        }
                        $stats['deadlines']++;
                    }
                    $stats['records']++;
                }

                // Helper to resolve a project accurately for multi-project donors.
                $resolveProject = function (string $projectCode, string $relationNo) use ($projectsByCode): ?Project {
                    if ($projectCode !== '') {
                        $key = strtoupper($projectCode);
                        if (isset($projectsByCode[$key])) {
                            return $projectsByCode[$key];
                        }

                        return Project::withoutGlobalScope('fiscal_year_context')
                            ->where('code', $projectCode)
                            ->first();
                    }
                    if ($relationNo !== '') {
                        return Project::withoutGlobalScope('fiscal_year_context')
                            ->where('relation_no', $relationNo)
                            ->first();
                    }

                    return null;
                };

                // Helper to resolve a grant accurately for multi-grant donors.
                $resolveGrant = function (string $grantNo, string $relationNo) use ($grantsByNo): ?GrantAgreement {
                    if ($grantNo !== '') {
                        $key = strtoupper($grantNo);
                        if (isset($grantsByNo[$key])) {
                            return $grantsByNo[$key];
                        }

                        return GrantAgreement::withoutGlobalScope('fiscal_year_context')
                            ->where('grant_no', $grantNo)
                            ->first();
                    }
                    if ($relationNo !== '') {
                        return GrantAgreement::withoutGlobalScope('fiscal_year_context')
                            ->where('relation_no', $relationNo)
                            ->first();
                    }

                    return null;
                };

                // Process optional Framework & Workplan sheet (non-destructive, multi-project aware).
                $frameworkSheet = $this->findWorksheetByNames($workbook, ['D Framework Workplan']);
                if ($frameworkSheet) {
                    $frameworkRows = $frameworkSheet->toArray(null, true, true, false);
                    $frameworkHeaders = array_map(fn ($value) => $this->normalizeHeaderKey($value), array_shift($frameworkRows) ?: []);
                    if (! $this->isGuideSheetHeaders($frameworkHeaders)) {
                        foreach ($frameworkRows as $rowOffset => $row) {
                            $rowNumber = $rowOffset + 2;
                            $values = $this->mapSpreadsheetRow($frameworkHeaders, $row);
                            $relation = trim((string) ($values['relation_no'] ?? ''));
                            $projectCode = trim((string) ($values['project_code'] ?? ''));
                            $recordType = strtolower(trim((string) ($values['record_type'] ?? 'framework')));
                            if ($relation === '' && $projectCode === '') {
                                continue;
                            }
                            if (in_array(strtolower($relation), ['relation_no', 'contoh', 'field'], true)) {
                                continue;
                            }

                            $project = $resolveProject($projectCode, $relation);
                            if (! $project) {
                                $warnings[] = "Sheet D Framework Workplan baris {$rowNumber} dilewati: project '{$projectCode}' / relasi '{$relation}' tidak ditemukan.";
                                $stats['skipped']++;
                                continue;
                            }
                            $effectiveRelation = $project->relation_no ?: $relation;
                            $grantForProject = $project->grantAgreementUnscoped;
                            $fiscalYearIdForRow = $explicitFiscalYearId ?? $grantForProject?->fiscal_year_id;

                            if ($recordType === 'workplan') {
                                $activity = trim((string) ($values['description_activity'] ?? $values['activity'] ?? $values['description'] ?? ''));
                                $outputCode = trim((string) ($values['output_code'] ?? $values['code_output'] ?? '')) ?: null;
                                $activityCode = trim((string) ($values['activity_code'] ?? $values['code'] ?? '')) ?: null;
                                if ($activity === '') {
                                    $warnings[] = "Sheet D Framework Workplan baris {$rowNumber} dilewati: uraian activity kosong.";
                                    $stats['skipped']++;
                                    continue;
                                }

                                $logframeId = null;
                                if ($outputCode !== null) {
                                    $logframeId = ProjectLogframe::withoutGlobalScope('fiscal_year_context')
                                        ->where('project_id', $project->id)
                                        ->whereRaw('UPPER(code) = ?', [strtoupper($outputCode)])
                                        ->value('id');
                                }

                                $wpQuery = ProjectWorkplan::withoutGlobalScope('fiscal_year_context')
                                    ->withTrashed()
                                    ->where('project_id', $project->id);
                                if ($activityCode !== null) {
                                    $wpQuery->where('activity_code', $activityCode);
                                } else {
                                    $wpQuery->where('output_code', $outputCode)->where('activity', $activity);
                                }
                                $workplan = $wpQuery->first();

                                $workplanPayload = [
                                    'project_id' => $project->id,
                                    'relation_no' => $effectiveRelation,
                                    'logframe_id' => $logframeId ?? $workplan?->logframe_id,
                                    'grant_agreement_id' => $project->grant_agreement_id,
                                    'donor_id' => $grantForProject?->donor_id,
                                    'fiscal_year_id' => $workplan?->fiscal_year_id ?? $fiscalYearIdForRow,
                                    'activity_code' => $activityCode,
                                    'output_code' => $outputCode,
                                    'activity' => $activity,
                                    'start_date' => $this->parseSpreadsheetDate($values['start_date'] ?? null),
                                    'end_date' => $this->parseSpreadsheetDate($values['end_date'] ?? null),
                                    'status' => trim((string) ($values['workplan_status'] ?? $values['status'] ?? '')) ?: 'planned',
                                    'baseline' => trim((string) ($values['baseline'] ?? '')) ?: null,
                                    'notes' => trim((string) ($values['notes'] ?? '')) ?: null,
                                    'is_active' => true,
                                ];

                                if ($workplan) {
                                    if ($workplan->trashed()) {
                                        $workplan->restore();
                                    }
                                    $workplan->update($workplanPayload);
                                } else {
                                    ProjectWorkplan::create($workplanPayload);
                                }
                                $stats['workplans']++;
                            } else {
                                $code = trim((string) ($values['code'] ?? $values['code_output'] ?? ''));
                                $description = trim((string) ($values['description_activity'] ?? $values['description'] ?? $code));
                                if ($code === '') {
                                    $warnings[] = "Sheet D Framework Workplan baris {$rowNumber} dilewati: kode framework kosong.";
                                    $stats['skipped']++;
                                    continue;
                                }
                                $rawLevel = strtolower(trim((string) ($values['level'] ?? 'output')));
                                $level = in_array($rawLevel, ['impact', 'outcome', 'output', 'activity'], true) ? $rawLevel : 'output';

                                $logframe = ProjectLogframe::withoutGlobalScope('fiscal_year_context')
                                    ->withTrashed()
                                    ->where('project_id', $project->id)
                                    ->where('code', $code)
                                    ->first();

                                $logframePayload = [
                                    'project_id' => $project->id,
                                    'code' => $code,
                                    'relation_no' => $effectiveRelation,
                                    'fiscal_year_id' => $logframe?->fiscal_year_id ?? $fiscalYearIdForRow,
                                    'level' => $level,
                                    'description' => $description,
                                    'indicator' => trim((string) ($values['indicator'] ?? '')) ?: null,
                                    'baseline' => trim((string) ($values['baseline'] ?? '')) ?: null,
                                    'target' => trim((string) ($values['target'] ?? '')) ?: null,
                                    'period_start' => $this->parseSpreadsheetDate($values['start_date'] ?? null),
                                    'period_end' => $this->parseSpreadsheetDate($values['end_date'] ?? null),
                                    'is_active' => true,
                                ];

                                if ($logframe) {
                                    if ($logframe->trashed()) {
                                        $logframe->restore();
                                    }
                                    $logframe->update($logframePayload);
                                } else {
                                    ProjectLogframe::create($logframePayload);
                                }
                                $stats['frameworks']++;
                            }
                        }
                    }
                }

                // Process optional Donor Reporting sheet (multi-grant aware, date-normalized).
                $reportingSheet = $this->findWorksheetByNames($workbook, ['F Donor Reporting']);
                if ($reportingSheet) {
                    $reportingRows = $reportingSheet->toArray(null, true, true, false);
                    $reportingHeaders = array_map(fn ($value) => $this->normalizeHeaderKey($value), array_shift($reportingRows) ?: []);
                    if (! $this->isGuideSheetHeaders($reportingHeaders)) {
                        foreach ($reportingRows as $rowOffset => $row) {
                            $rowNumber = $rowOffset + 2;
                            $values = $this->mapSpreadsheetRow($reportingHeaders, $row);
                            $relation = trim((string) ($values['relation_no'] ?? ''));
                            $grantNo = trim((string) ($values['grant_no'] ?? ''));
                            $reportType = trim((string) ($values['report_type'] ?? ''));
                            $dueDate = $this->parseSpreadsheetDate($values['due_date'] ?? null);
                            if ($relation === '' && $grantNo === '' && $reportType === '') {
                                continue;
                            }
                            if (in_array(strtolower($relation), ['relation_no', 'contoh', 'field'], true)) {
                                continue;
                            }
                            if ($reportType === '' || $dueDate === null) {
                                $warnings[] = "Sheet F Donor Reporting baris {$rowNumber} dilewati: report_type atau due_date tidak valid.";
                                $stats['skipped']++;
                                continue;
                            }

                            $grant = $resolveGrant($grantNo, $relation);
                            if (! $grant) {
                                $warnings[] = "Sheet F Donor Reporting baris {$rowNumber} dilewati: grant '{$grantNo}' / relasi '{$relation}' tidak ditemukan.";
                                $stats['skipped']++;
                                continue;
                            }

                            $periodLabel = trim((string) ($values['period_label'] ?? '')) ?: null;
                            $deadline = GrantReportingDeadline::withTrashed()
                                ->where('grant_agreement_id', $grant->id)
                                ->where('report_type', $reportType)
                                ->where('period_label', $periodLabel)
                                ->first();

                            $deadlinePayload = [
                                'grant_agreement_id' => $grant->id,
                                'report_type' => $reportType,
                                'period_label' => $periodLabel,
                                'due_date' => $dueDate,
                                'status' => trim((string) ($values['status'] ?? '')) ?: 'upcoming',
                                'notes' => trim((string) ($values['notes'] ?? '')) ?: null,
                                'reminder_days' => (int) ($values['reminder_days'] ?? 7),
                            ];
                            if ($deadline) {
                                if ($deadline->trashed()) {
                                    $deadline->restore();
                                }
                                $deadline->update($deadlinePayload);
                            } else {
                                GrantReportingDeadline::create($deadlinePayload);
                            }
                            $stats['deadlines']++;
                        }
                    }
                }

                // Process optional E Project Budget sheet (multi-project accurate, atomic rollback on error).
                $budgetSheet = $this->findWorksheetByNames($workbook, ['E Project Budget']);
                if ($budgetSheet) {
                    $budgetRows = $budgetSheet->toArray(null, true, true, false);
                    $budgetHeaders = array_map(fn ($value) => $this->normalizeHeaderKey($value), array_shift($budgetRows) ?: []);
                    if (! $this->isGuideSheetHeaders($budgetHeaders)) {
                        foreach ($budgetRows as $rowOffset => $row) {
                            $rowNumber = $rowOffset + 2;
                            $values = $this->mapSpreadsheetRow($budgetHeaders, $row);
                            $relation = trim((string) ($values['relation_no'] ?? ''));
                            $projectCode = trim((string) ($values['project_code'] ?? ''));
                            $lineCode = trim((string) ($values['budget_line_code'] ?? $values['line_code'] ?? ''));
                            if ($relation === '' && $projectCode === '' && $lineCode === '') {
                                continue;
                            }
                            if (in_array(strtolower($relation), ['relation_no', 'contoh', 'field'], true)) {
                                continue;
                            }
                            if ($lineCode === '') {
                                $warnings[] = "Sheet E Project Budget baris {$rowNumber} dilewati: budget_line_code kosong.";
                                $stats['skipped']++;
                                continue;
                            }

                            $project = $resolveProject($projectCode, $relation);
                            if (! $project) {
                                $warnings[] = "Sheet E Project Budget baris {$rowNumber} dilewati: project '{$projectCode}' / relasi '{$relation}' tidak ditemukan.";
                                $stats['skipped']++;
                                continue;
                            }

                            $grantForProject = $project->grantAgreementUnscoped;
                            $coaCode = trim((string) ($values['coa_code'] ?? ''));
                            $coaId = $coaCode !== ''
                                ? ChartOfAccount::withoutGlobalScope('fiscal_year_context')->where('code', $coaCode)->value('id')
                                : null;

                            $categoryValue = trim((string) ($values['budget_category'] ?? $values['budget_category_name'] ?? $values['budget_category_id'] ?? $values['budget_category_code'] ?? ''));
                            $categoryId = $categoryValue !== '' && is_numeric($categoryValue)
                                ? (int) $categoryValue
                                : ($categoryValue !== '' ? BudgetCategory::query()->where('code', $categoryValue)->orWhere('name', $categoryValue)->value('id') : null);

                            $currencyCode = strtoupper(trim((string) ($values['currency_code'] ?? '')));
                            $currencyId = $currencyCode !== ''
                                ? Currency::query()->whereRaw('UPPER(code) = ?', [$currencyCode])->value('id')
                                : null;
                            $currencyId = $currencyId ?: $project->budget_currency_id;

                            $unitValue = trim((string) ($values['unit'] ?? $values['unit_code'] ?? ''));
                            $unitId = $unitValue !== ''
                                ? UnitOfMeasure::query()->whereRaw('UPPER(code) = ?', [strtoupper($unitValue)])->orWhereRaw('UPPER(name) = ?', [strtoupper($unitValue)])->value('id')
                                : null;

                            $resolvedBudgetValues = $this->resolveBudgetLineMasterValues([
                                'budget_category_id' => $categoryId,
                                'budget_category_name' => $categoryId ? '' : $categoryValue,
                                'unit_of_measure_id' => $unitId,
                                'unit_of_measure_name' => $unitId ? '' : $unitValue,
                            ]);
                            $categoryId = $resolvedBudgetValues['budget_category_id'] ?? null;
                            $unitId = $resolvedBudgetValues['unit_of_measure_id'] ?? null;

                            if (! $categoryId) {
                                throw ValidationException::withMessages([
                                    'budget_category' => "Sheet E Project Budget baris {$rowNumber}: budget_category wajib diisi untuk {$lineCode}.",
                                ]);
                            }

                            $loeQty = trim((string) ($values['loe_qty'] ?? '')) === '' ? 1 : $this->parseSpreadsheetNumber($values['loe_qty']);
                            $quantity = trim((string) ($values['quantity'] ?? '')) === '' ? 1 : $this->parseSpreadsheetNumber($values['quantity']);
                            $frequency = trim((string) ($values['frequency'] ?? '')) === '' ? 1 : $this->parseSpreadsheetNumber($values['frequency']);
                            $priceValue = trim((string) ($values['unit_price'] ?? ''));
                            $unitPrice = $priceValue === '' ? null : $this->parseSpreadsheetNumber($priceValue);
                            $exchangeRateValue = trim((string) ($values['exchange_rate'] ?? ''));

                            if ($currencyCode !== '' && $currencyCode !== 'IDR' && $exchangeRateValue === '') {
                                throw ValidationException::withMessages([
                                    'exchange_rate' => "Sheet E Project Budget baris {$rowNumber}: Isi exchange_rate untuk mata uang {$currencyCode}.",
                                ]);
                            }
                            $exchangeRate = $currencyCode === 'IDR' ? 1 : ($exchangeRateValue === '' ? 1 : $this->parseSpreadsheetNumber($exchangeRateValue));
                            if ($exchangeRate <= 0) {
                                throw ValidationException::withMessages([
                                    'exchange_rate' => "Sheet E Project Budget baris {$rowNumber}: exchange_rate harus lebih besar dari 0.",
                                ]);
                            }

                            $factorTotal = $loeQty * $quantity * $frequency;
                            $totalAmount = $unitPrice === null
                                ? $this->parseSpreadsheetNumber($values['total_amount'] ?? 0)
                                : round($factorTotal * $unitPrice, 2);
                            $unitPrice ??= $factorTotal > 0 ? round($totalAmount / $factorTotal, 2) : 0;

                            $existingBudget = BudgetLine::withoutGlobalScope('fiscal_year_context')
                                ->withTrashed()
                                ->where('project_id', $project->id)
                                ->where('line_code', $lineCode)
                                ->first();

                            $budgetAttributes = [
                                'grant_agreement_id' => $project->grant_agreement_id,
                                'project_id' => $project->id,
                                'relation_no' => $project->relation_no ?: $relation,
                                'line_code' => $lineCode,
                                'description' => trim((string) ($values['item_description'] ?? $lineCode)),
                                'budget_category_id' => $categoryId,
                                'loe_qty' => $loeQty,
                                'loe_unit' => trim((string) ($values['loe_unit'] ?? '')) ?: null,
                                'quantity' => $quantity,
                                'unit_of_measure_id' => $unitId,
                                'frequency' => $frequency,
                                'frequency_unit' => trim((string) ($values['frequency_unit'] ?? '')) ?: null,
                                'unit_price' => $unitPrice,
                                'total_amount' => $totalAmount,
                                'currency_id' => $currencyId,
                                'exchange_rate' => $exchangeRate,
                                'gl_account_id' => $coaId ?: $existingBudget?->gl_account_id,
                                'fiscal_year_id' => $existingBudget?->fiscal_year_id ?? $explicitFiscalYearId ?? $grantForProject?->fiscal_year_id,
                                'is_active' => true,
                            ];

                            if ($grantForProject) {
                                $budgetAttributes = $this->budgetLineDefaults($budgetAttributes, $grantForProject, $explicitFiscalYearId);
                            }

                            if ($existingBudget) {
                                if ($existingBudget->trashed()) {
                                    $existingBudget->restore();
                                }
                                $existingBudget->update($budgetAttributes);
                            } else {
                                BudgetLine::create($budgetAttributes);
                            }
                            $stats['budgets']++;
                        }
                    }
                }

                return $stats;
            });

            return response()->json([
                'success' => true,
                'message' => "Import Donor & Grant Terintegrasi berhasil. {$summary['records']} record diproses.",
                'created' => $summary['records'],
                'summary' => $summary,
                'warnings' => $warnings,
            ]);
        } catch (ValidationException $exception) {
            $firstError = collect($exception->errors())->flatten()->first();

            return response()->json([
                'success' => false,
                'message' => $firstError ?: $exception->getMessage(),
                'errors' => $exception->errors(),
            ], 422);
        } catch (Throwable $exception) {
            Log::error('Import integrated donor grant failed: '.$exception->getMessage(), [
                'trace' => $exception->getTraceAsString(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Gagal memproses import data: '.$exception->getMessage(),
            ], 422);
        }
    }

    public function template()
    {
        $headers = [...self::MAIN_SPREADSHEET_HEADERS, 'Import Note'];
        $year = now()->year;
        $rows = [
            ['D620001', '620001', 'Ford Foundation', 'Foundation', 'Environmental Funders Network', 'United States', 'Jane Smith', 'jane.smith@example.org', '+1 202 555 0100', 'GRANT-A1', 'AGR-FF-'.$year.'-001', "{$year}-01-01", 'EUDR Traceability Programme', 1000000000, 'IDR', '', '', 'active', "{$year}-01-01", "{$year}-12-31", 'Quarterly', 'JAN_DEC', 'Financial and narrative reports required every quarter.', 'PROG-EUDR', 'Sustainable Commodities', 'PROJECT-A1', 'Traceability EUDR', 'Forest Governance', 'Denny Bhatara', "{$year}-01-01", "{$year}-12-31", 600000000, 'active', 'CONTOH DATA UTAMA: donor baru + grant baru + project pertama. Hapus baris contoh sebelum import.'],
            ['D620001', '620001', 'Ford Foundation', 'Foundation', 'Environmental Funders Network', 'United States', 'Jane Smith', 'jane.smith@example.org', '+1 202 555 0100', 'GRANT-A1', 'AGR-FF-'.$year.'-001', "{$year}-01-01", 'EUDR Traceability Programme', 1000000000, 'IDR', '', '', 'active', "{$year}-01-01", "{$year}-12-31", 'Quarterly', 'JAN_DEC', 'Financial and narrative reports required every quarter.', 'PROG-EUDR', 'Sustainable Commodities', 'PROJECT-A2', 'Smallholder Support', 'Community Capacity', 'Rika Putri', "{$year}-04-01", "{$year}-12-31", 400000000, 'active', 'CONTOH TAMBAH PROJECT: donor dan grant sama, project_code baru. Hapus baris contoh sebelum import.'],
        ];
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Input Data');
        $sheet->fromArray([$headers, ...$rows], null, 'A1');
        $lastColumn = $sheet->getHighestColumn();
        $sheet->getStyle("A1:{$lastColumn}1")->getFont()->setBold(true)->getColor()->setARGB('FFFFFFFF');
        $sheet->getStyle("A1:{$lastColumn}1")->getFill()->setFillType('solid')->getStartColor()->setARGB('FF1F4E78');
        foreach ([2 => 'FFDCE6F1', 3 => 'FFE2F0D9'] as $rowIdx => $color) {
            $sheet->getStyle("A{$rowIdx}:{$lastColumn}{$rowIdx}")->getFill()->setFillType('solid')->getStartColor()->setARGB($color);
        }
        $sheet->freezePane('A2');
        $sheet->setAutoFilter("A1:{$lastColumn}1");
        for ($columnIndex = 1; $columnIndex <= Coordinate::columnIndexFromString($lastColumn); $columnIndex++) {
            $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($columnIndex))->setAutoSize(true);
        }
        $sheet->getColumnDimension($lastColumn)->setWidth(78);
        $sheet->getStyle("{$lastColumn}1:{$lastColumn}3")->getAlignment()->setWrapText(true);

        $instructions = $spreadsheet->createSheet();
        $instructions->setTitle('Instructions');
        $instructions->fromArray([
            ['Urutan', 'Donor → Grant → Project (Sheet Input Data).'],
            ['Tambah project', 'Ulangi Donor Code dan Grant No yang sama, lalu gunakan Project Code baru.'],
            ['Tambah grant', 'Ulangi Donor Code yang sama, lalu gunakan Grant No dan Project Code baru.'],
            ['Tambah donor', 'Gunakan Donor Code, Grant No, dan Project Code baru.'],
            ['Sheet Data Anak', 'Isi detail tambahan pada sheet D Framework Workplan, E Project Budget, dan F Donor Reporting menggunakan project_code / grant_no yang sama.'],
            ['Catatan', 'Semua baris berwarna adalah contoh dummy. Hapus baris contoh sebelum import data asli.'],
        ], null, 'A1');
        $instructions->getColumnDimension('A')->setWidth(22);
        $instructions->getColumnDimension('B')->setWidth(105);
        $instructions->getStyle('A1:A6')->getFont()->setBold(true);

        $styleDataEntrySheet = static function (Worksheet $target, array $sheetHeaders, array $exampleRows): void {
            $target->fromArray([$sheetHeaders, ...$exampleRows], null, 'A1');
            $maxCol = $target->getHighestColumn();
            $maxRow = count($exampleRows) + 1;
            $target->getStyle("A1:{$maxCol}1")->getFont()->setBold(true)->getColor()->setARGB('FFFFFFFF');
            $target->getStyle("A1:{$maxCol}1")->getFill()->setFillType('solid')->getStartColor()->setARGB('FF0F766E');
            if ($maxRow >= 2) {
                $target->getStyle("A2:{$maxCol}{$maxRow}")->getFill()->setFillType('solid')->getStartColor()->setARGB('FFFFF2CC');
            }
            $target->getStyle("A1:{$maxCol}{$maxRow}")->getAlignment()->setVertical('center');
            $target->freezePane('A2');
            $target->setAutoFilter("A1:{$maxCol}1");
            for ($colIdx = 1; $colIdx <= Coordinate::columnIndexFromString($maxCol); $colIdx++) {
                $target->getColumnDimension(Coordinate::stringFromColumnIndex($colIdx))->setAutoSize(true);
            }
        };

        $frameworkDataSheet = $spreadsheet->createSheet();
        $frameworkDataSheet->setTitle('D Framework Workplan');
        $styleDataEntrySheet($frameworkDataSheet, self::FRAMEWORK_WORKPLAN_HEADERS, [
            ['D620001', 'PROJECT-A1', 'framework', 'output', 'OUT-1', '', 'Traceability system adopted by partners', '5 organizations using system', '0 organizations', '5 organizations', "{$year}-01-01", "{$year}-12-31", ''],
            ['D620001', 'PROJECT-A1', 'workplan', 'activity', 'ACT-1.1', 'OUT-1', 'Field workshop & onboarding training', '', '0 workshops', '', "{$year}-02-01", "{$year}-03-31", 'planned'],
        ]);

        $budgetDataSheet = $spreadsheet->createSheet();
        $budgetDataSheet->setTitle('E Project Budget');
        $styleDataEntrySheet($budgetDataSheet, self::BUDGET_SPREADSHEET_HEADERS, [
            ['D620001', 'PROJECT-A1', 'BL-001', 'Workshop facilitation', 'BCAT-100', 2, 'person-day', 3, '', 4, 'kali', 250000, 'IDR', 1, 6000000, 6000000, '5100'],
        ]);

        $reportingDataSheet = $spreadsheet->createSheet();
        $reportingDataSheet->setTitle('F Donor Reporting');
        $styleDataEntrySheet($reportingDataSheet, self::REPORTING_SPREADSHEET_HEADERS, [
            ['D620001', 'GRANT-A1', 'Financial Report', 'Q1 '.$year, "{$year}-04-15", 'upcoming', 14, 'Quarterly financial report'],
        ]);

        $documentSheets = [
            'A Donor' => [
                ['Field', 'Contoh', 'Wajib', 'Keterangan'],
                ['donor_code', '620001', 'Ya', 'Kode donor unik'], ['donor_name', 'Ford Foundation', 'Ya', 'Nama funder'],
                ['donor_type', 'Foundation', 'Ya', 'Tipe donor'], ['lead_applicant', 'Environmental Funders Network', 'Tidak', 'Lead applicant/intermediary'],
                ['donor_country', 'United States', 'Tidak', 'Negara'], ['donor_contact_person', 'Jane Smith', 'Tidak', 'Kontak/PIC'],
                ['donor_email', 'jane.smith@example.org', 'Tidak', 'Email'], ['donor_phone', '+1 202 555 0100', 'Tidak', 'Telepon'],
            ],
            'B Program Project' => [
                ['Field', 'Contoh', 'Wajib', 'Keterangan'],
                ['programme_code', 'PROG-EUDR', 'Tidak', 'Kode programme'], ['programme_name', 'Sustainable Commodities', 'Tidak', 'Nama programme'],
                ['project_code', 'PROJECT-A1', 'Ya', 'Kode project unik'], ['project_name', 'Traceability EUDR', 'Ya', 'Nama project'],
                ['project_theme', 'Forest Governance', 'Tidak', 'Tema project'], ['project_manager_pic', 'Denny Bhatara', 'Tidak', 'Project Manager/PIC'],
                ['project_start_date', "{$year}-01-01", 'Tidak', 'Format YYYY-MM-DD'], ['project_end_date', "{$year}-12-31", 'Tidak', 'Format YYYY-MM-DD'],
                ['project_budget', 600000000, 'Ya', 'Angka tanpa simbol mata uang'], ['project_status', 'active', 'Tidak', 'active/inactive'],
            ],
            'C Grant Agreement' => [
                ['Field', 'Contoh', 'Wajib', 'Keterangan'],
                ['grant_no', 'GRANT-A1', 'Ya', 'Nomor grant unik'], ['agreement_no', 'AGR-FF-'.$year.'-001', 'Tidak', 'Nomor agreement'],
                ['agreement_date', "{$year}-01-01", 'Tidak', 'Tanggal agreement'], ['grant_name', 'EUDR Traceability Programme', 'Ya', 'Nama agreement'],
                ['grant_value', 1000000000, 'Ya', 'Nilai hibah'], ['currency_code', 'IDR', 'Ya', 'Kode mata uang'],
                ['bank_account_number', '1821056678', 'Tidak', 'Nomor rekening bank yang currency-nya sama dengan grant'],
                ['funding_source', 'Grant', 'Tidak', 'Kode atau nama Funding Source di master'],
                ['grant_start_date', "{$year}-01-01", 'Ya', 'Tanggal mulai'], ['grant_end_date', "{$year}-12-31", 'Ya', 'Tanggal selesai'],
                ['reporting_period', 'Quarterly', 'Tidak', 'Periode pelaporan'], ['donor_fiscal_calendar', 'JAN_DEC', 'Tidak', 'JAN_DEC/APR_MAR'],
                ['terms_conditions', 'Quarterly financial and narrative reports.', 'Tidak', 'Syarat dan ketentuan'],
            ],
            'D Framework Guide' => [
                ['Field', 'Contoh', 'Wajib', 'Keterangan'], ['relation_no', 'D620001', 'Tidak', 'Relasi donor/project'],
                ['project_code', 'PROJECT-A1', 'Ya', 'Kode project sesuai sheet Input Data'],
                ['record_type', 'framework / workplan', 'Ya', 'Jenis baris: framework (logframe) atau workplan (activity)'],
                ['level', 'output', 'Ya', 'impact/outcome/output/activity'], ['code', 'OUT-1 / ACT-1.1', 'Ya (framework)', 'Kode logframe atau activity_code workplan'],
                ['output_code', 'OUT-1', 'Tidak', 'Kode output induk (khusus baris workplan)'],
                ['description_activity', 'Traceability system adopted', 'Ya', 'Deskripsi logframe atau nama activity workplan'],
                ['indicator', '5 organizations using system', 'Tidak', 'Indikator (khusus framework)'],
                ['baseline', '0 organizations', 'Tidak', 'Nilai awal'], ['target', '5 organizations', 'Tidak', 'Target (khusus framework)'],
                ['start_date', "{$year}-02-01", 'Tidak', 'Mulai (YYYY-MM-DD)'], ['end_date', "{$year}-03-31", 'Tidak', 'Selesai (YYYY-MM-DD)'],
                ['workplan_status', 'planned', 'Tidak', 'planned/in_progress/completed (khusus workplan)'],
            ],
            'E Budget Guide' => [
                ['Field', 'Contoh', 'Wajib', 'Keterangan'], ['relation_no', 'D620001', 'Tidak', 'Relasi donor/project'],
                ['project_code', 'PROJECT-A1', 'Ya', 'Kode project sesuai sheet Input Data'],
                ['budget_line_code', 'BL-001', 'Ya', 'Kode budget line'], ['item_description', 'Workshop facilitation', 'Ya', 'Uraian item belanja'],
                ['budget_category', 'BCAT-100', 'Ya', 'Nama, kode, atau ID kategori biaya'], ['loe_qty', 2, 'Tidak', 'Jumlah LoE'],
                ['loe_unit', 'person-day', 'Tidak', 'Satuan LoE'], ['quantity', 3, 'Tidak', 'Jumlah unit'],
                ['unit', 'pcs', 'Tidak', 'Kode/nama Unit of Measure'], ['frequency', 4, 'Tidak', 'Frekuensi pengulangan'],
                ['frequency_unit', 'kali', 'Tidak', 'Satuan frekuensi'], ['unit_price', 250000, 'Ya', 'Harga per unit sebelum konversi'],
                ['currency_code', 'IDR', 'Ya', 'Kode mata uang dari master currencies'], ['exchange_rate', 1, 'Ya', 'Nilai 1 unit mata uang ke IDR; wajib untuk mata uang selain IDR'],
                ['total_amount', 6000000, 'Ya', 'LoE/Qty × Qty × Frekuensi × Price; total lama digunakan jika unit_price kosong'],
                ['total_idr', 6000000, 'Tidak', 'Hasil total_amount × exchange_rate; dihitung ulang saat import'],
                ['coa_code', '5100', 'Tidak', 'Kode akun biaya'],
            ],
            'F Reporting Guide' => [
                ['Field', 'Contoh', 'Wajib', 'Keterangan'], ['relation_no', 'D620001', 'Tidak', 'Relasi donor/project'],
                ['grant_no', 'GRANT-A1', 'Ya', 'Nomor grant sesuai sheet Input Data'],
                ['report_type', 'Financial Report', 'Ya', 'Tipe laporan'], ['period_label', 'Q1 '.$year, 'Tidak', 'Label periode'],
                ['due_date', "{$year}-04-15", 'Ya', 'Jatuh tempo (YYYY-MM-DD)'], ['status', 'upcoming', 'Tidak', 'upcoming/in_progress/overdue/submitted'],
                ['reminder_days', 14, 'Tidak', 'Hari pengingat'], ['notes', 'Quarterly financial report', 'Tidak', 'Catatan'],
            ],
            'G Documents' => [
                ['Document Type', 'Contoh Nama File', 'Wajib', 'Keterangan'],
                ['Proposal', 'GRANT-A1_Proposal.pdf', 'Ya', 'Upload melalui menu Others/Documents'],
                ['Signed Agreement', 'GRANT-A1_Signed_Agreement.pdf', 'Ya', 'Dokumen bertanda tangan'],
                ['Workplan', 'PROJECT-A1_Workplan.xlsx', 'Ya', 'Versi final'],
                ['Detailed Budget', 'PROJECT-A1_Detailed_Budget.xlsx', 'Ya', 'Sesuai budget line'],
                ['Amendment', 'GRANT-A1_Amendment_01.pdf', 'Tidak', 'Jika ada perubahan kontrak'],
            ],
        ];
        foreach ($documentSheets as $title => $rowsForSheet) {
            $documentSheet = $spreadsheet->createSheet();
            $documentSheet->setTitle($title);
            $documentSheet->fromArray($rowsForSheet, null, 'A1');
            $documentSheet->getStyle('A1:D1')->getFont()->setBold(true)->getColor()->setARGB('FFFFFFFF');
            $documentSheet->getStyle('A1:D1')->getFill()->setFillType('solid')->getStartColor()->setARGB('FF0F766E');
            $documentSheet->getStyle('A1:D'.count($rowsForSheet))->getAlignment()->setWrapText(true)->setVertical('center');
            $documentSheet->freezePane('A2');
            $documentSheet->getColumnDimension('A')->setWidth(28);
            $documentSheet->getColumnDimension('B')->setWidth(42);
            $documentSheet->getColumnDimension('C')->setWidth(14);
            $documentSheet->getColumnDimension('D')->setWidth(65);
        }
        $spreadsheet->setActiveSheetIndex(0);

        return response()->streamDownload(function () use ($spreadsheet) {
            (new Xlsx($spreadsheet))->save('php://output');
        }, 'donor-grant-integrated-template.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    private function syncProjectFiscalYears(Project $project, GrantAgreement $grant, ?Request $request = null): ?int
    {
        $explicitId = $request?->input('fiscal_year_id')
            ?: $request?->query('fiscal_year_id')
            ?: $request?->header('X-Fiscal-Year-Id')
            ?: $grant->fiscal_year_id;

        $startDate = $project->start_date ?: $grant->start_date;
        $endDate = $project->end_date ?: $grant->end_date;

        $overlapIds = collect();
        if ($startDate && $endDate) {
            $overlapIds = FiscalYear::query()
                ->whereDate('start_date', '<=', $endDate)
                ->whereDate('end_date', '>=', $startDate)
                ->pluck('id');
        }

        $ids = collect([$explicitId ? (int) $explicitId : null])
            ->filter()
            ->merge($overlapIds)
            ->unique()
            ->values();

        if ($ids->isEmpty()) {
            $activeId = FiscalYear::query()->where('is_active', true)->orderByDesc('year')->value('id');
            if ($activeId) {
                $ids = collect([(int) $activeId]);
            }
        }

        if ($ids->isNotEmpty()) {
            $project->fiscalYears()->syncWithoutDetaching($ids->all());
        }

        return $explicitId ? (int) $explicitId : ($ids->first() ? (int) $ids->first() : null);
    }

    private function mergeMultipartPayload(Request $request)
    {
        if (! $request->filled('payload')) {
            return null;
        }
        $payload = json_decode((string) $request->input('payload'), true);
        if (! is_array($payload)) {
            return response()->json(['message' => 'Payload integrated record tidak valid.'], 422);
        }
        $request->merge($payload);

        return null;
    }

    private function storeUploadedDocuments(Request $request, ?GrantAgreement $grant = null): array
    {
        $documents = is_array($grant?->supporting_documents) ? $grant->supporting_documents : [];
        foreach (['proposal', 'signed_agreement', 'workplan', 'detailed_budget', 'amendment'] as $documentKey) {
            $file = $request->file("documents.{$documentKey}");
            if ($file) {
                if (! $file->isValid()) {
                    throw new \RuntimeException("Upload dokumen {$documentKey} gagal: ".$file->getErrorMessage());
                }
                $documents[$documentKey] = $file->store('donor-grant-documents', 'public');
            }
        }
        $agreementFile = $request->file('documents.agreement_document');
        if ($agreementFile && ! $agreementFile->isValid()) {
            throw new \RuntimeException('Upload Dokumen Agreement gagal: '.$agreementFile->getErrorMessage());
        }
        $agreementPath = $agreementFile
            ? $agreementFile->store('donor-grant-documents', 'public')
            : $grant?->agreement_document_path;

        return [$documents, $agreementPath];
    }

    private function syncFrameworksAndWorkplans(
        Project $project,
        GrantAgreement $grant,
        Donor $donor,
        string $relationNo,
        array $frameworks,
        array $workplans,
        ?int $fiscalYearId = null
    ): void {
        $existingLogframes = ProjectLogframe::withoutGlobalScope('fiscal_year_context')
            ->withTrashed()
            ->where('project_id', $project->id)
            ->get()
            ->keyBy(fn (ProjectLogframe $item) => strtoupper(trim((string) $item->code)));

        $logframeByCode = [];
        $keptLogframeIds = [];
        $fallbackLogframeId = null;

        foreach (collect($frameworks)->unique(fn ($item) => strtoupper(trim((string) ($item['code'] ?? ''))))->values() as $framework) {
            $codeKey = strtoupper(trim((string) ($framework['code'] ?? '')));
            $existing = $codeKey !== '' ? $existingLogframes->get($codeKey) : null;
            $attributes = array_merge($framework, [
                'project_id' => $project->id,
                'relation_no' => $relationNo,
                'fiscal_year_id' => $framework['fiscal_year_id'] ?? ($existing?->fiscal_year_id ?? $fiscalYearId),
            ]);

            if ($existing) {
                if ($existing->trashed()) {
                    $existing->restore();
                }
                $existing->update($attributes);
                $savedLogframe = $existing->fresh();
            } else {
                $savedLogframe = ProjectLogframe::create($attributes);
            }

            $keptLogframeIds[] = $savedLogframe->id;
            if ($codeKey !== '') {
                $logframeByCode[$codeKey] = $savedLogframe->id;
            }
            if ($fallbackLogframeId === null && in_array($savedLogframe->level, ['output', 'activity'], true)) {
                $fallbackLogframeId = $savedLogframe->id;
            }
        }

        ProjectLogframe::withoutGlobalScope('fiscal_year_context')
            ->where('project_id', $project->id)
            ->whereNotIn('id', $keptLogframeIds)
            ->get()
            ->each->delete();

        $existingWorkplans = ProjectWorkplan::withoutGlobalScope('fiscal_year_context')
            ->where('project_id', $project->id)
            ->get();
        $keptWorkplanIds = [];

        foreach ($workplans as $workplan) {
            $outputKey = strtoupper(trim((string) ($workplan['output_code'] ?? '')));
            $activityKey = strtolower(trim((string) ($workplan['activity'] ?? '')));
            $existingWorkplan = ! empty($workplan['id'])
                ? $existingWorkplans->firstWhere('id', (int) $workplan['id'])
                : $existingWorkplans->first(function (ProjectWorkplan $item) use ($outputKey, $activityKey, $keptWorkplanIds) {
                    return ! in_array($item->id, $keptWorkplanIds, true)
                        && strtoupper(trim((string) $item->output_code)) === $outputKey
                        && strtolower(trim((string) $item->activity)) === $activityKey;
                });

            $attributes = array_merge($workplan, [
                'project_id' => $project->id,
                'relation_no' => $relationNo,
                'grant_agreement_id' => $grant->id,
                'donor_id' => $donor->id,
                'fiscal_year_id' => $workplan['fiscal_year_id'] ?? ($existingWorkplan?->fiscal_year_id ?? $fiscalYearId),
                'logframe_id' => $workplan['logframe_id'] ?? ($logframeByCode[$outputKey] ?? $fallbackLogframeId),
            ]);

            if ($existingWorkplan) {
                $existingWorkplan->update($attributes);
                $keptWorkplanIds[] = $existingWorkplan->id;
            } else {
                $createdWorkplan = ProjectWorkplan::create($attributes);
                $keptWorkplanIds[] = $createdWorkplan->id;
            }
        }

        $existingWorkplans->whereNotIn('id', $keptWorkplanIds)->each->delete();
    }

    private function budgetLineDefaults(array $budget, GrantAgreement $grant, ?int $fiscalYearId = null): array
    {
        if (($budget['unit_price'] ?? null) !== null && ($budget['quantity'] ?? null) !== null) {
            $budget['total_amount'] = round(
                (float) ($budget['loe_qty'] ?? 1)
                * (float) $budget['quantity']
                * (float) ($budget['frequency'] ?? 1)
                * (float) $budget['unit_price'],
                2
            );
        }

        // Integrated Donor & Grant writes BudgetLine directly, so keep the same
        // automatic Cost Category -> expense CoA mapping as the normal endpoint.
        if (empty($budget['gl_account_id'])) {
            $mapping = ['BCAT-100' => '5100', 'BCAT-200' => '5200', 'BCAT-300' => '5300'];
            $categoryCode = BudgetCategory::query()->whereKey($budget['budget_category_id'] ?? null)->value('code');
            $coaCode = $mapping[$categoryCode] ?? null;
            if ($coaCode) {
                $budget['gl_account_id'] = ChartOfAccount::query()->where('code', $coaCode)->where('account_type', 'expense')->value('id');
                $budget['cost_type'] = $coaCode;
            }
        }

        return array_merge($budget, [
            'fiscal_year_id' => $budget['fiscal_year_id'] ?? $grant->fiscal_year_id ?? $fiscalYearId,
            'currency_id' => $budget['currency_id'] ?? $grant->currency_id,
            'exchange_rate' => $budget['exchange_rate'] ?? 1,
            'proposal_period' => $budget['proposal_period'] ?? 'annual',
            'loe_qty' => $budget['loe_qty'] ?? 1,
            'frequency' => $budget['frequency'] ?? 1,
            'unit_price' => $budget['unit_price'] ?? $budget['total_amount'],
            'quantity' => $budget['quantity'] ?? 1,
            'period_allocations' => $budget['period_allocations'] ?? [],
            'is_active' => true,
        ]);
    }

    private function resolveBudgetLineMasterValues(array $budget): array
    {
        $categoryName = trim((string) ($budget['budget_category_name'] ?? ''));
        if ($categoryName !== '') {
            $normalizedName = Str::lower($categoryName);
            $category = BudgetCategory::withTrashed()
                ->where(fn ($query) => $query
                    ->whereRaw('LOWER(name) = ?', [$normalizedName])
                    ->orWhereRaw('LOWER(code) = ?', [$normalizedName]))
                ->first();

            if (! $category) {
                $code = 'USR-'.Str::upper(substr(hash('sha256', $normalizedName), 0, 22));
                $category = BudgetCategory::withTrashed()->firstOrCreate(
                    ['code' => $code],
                    ['name' => $categoryName, 'is_active' => true],
                );
            }
            if ($category->trashed()) $category->restore();
            $budget['budget_category_id'] = $category->id;
        }

        $unitName = trim((string) ($budget['unit_of_measure_name'] ?? ''));
        if ($unitName !== '') {
            $normalizedName = Str::lower($unitName);
            $unit = UnitOfMeasure::withTrashed()
                ->where(fn ($query) => $query
                    ->whereRaw('LOWER(name) = ?', [$normalizedName])
                    ->orWhereRaw('LOWER(code) = ?', [$normalizedName]))
                ->first();

            if (! $unit) {
                $code = 'USR-'.Str::upper(substr(hash('sha256', $normalizedName), 0, 16));
                $unit = UnitOfMeasure::withTrashed()->firstOrCreate(
                    ['code' => $code],
                    ['name' => $unitName, 'is_active' => true],
                );
            }
            if ($unit->trashed()) $unit->restore();
            $budget['unit_of_measure_id'] = $unit->id;
        }

        unset($budget['budget_category_name'], $budget['unit_of_measure_name']);
        return $budget;
    }

    public function update(Request $request, int|string $donor)
    {
        $donor = $this->findDonorAcrossFiscalYears($donor);
        if ($invalid = $this->mergeMultipartPayload($request)) {
            return $invalid;
        }

        $targetGrantId = $request->input('grant.id');
        $targetGrantNo = $request->input('grant.grant_no');
        // Older integrated-form payloads put relation_no inside the grant
        // object. Normalize both shapes before resolving the record to edit.
        $reqRelationNo = $request->input('relation_no') ?: $request->input('grant.relation_no');

        $currentGrant = null;
        if ($targetGrantId) {
            $currentGrant = GrantAgreement::withoutGlobalScope('fiscal_year_context')->find($targetGrantId);
        }
        if (! $currentGrant && $targetGrantNo) {
            $currentGrant = $donor->grantAgreements()->withoutGlobalScope('fiscal_year_context')->where('grant_no', $targetGrantNo)->first();
        }
        if (! $currentGrant && $reqRelationNo) {
            $currentGrant = $donor->grantAgreements()->withoutGlobalScope('fiscal_year_context')->where('relation_no', $reqRelationNo)->first()
                ?: GrantAgreement::withoutGlobalScope('fiscal_year_context')->where('relation_no', $reqRelationNo)->first();
        }
        if (! $currentGrant) {
            $currentGrant = $donor->grantAgreements()->withoutGlobalScope('fiscal_year_context')->first();
        }

        // Some older edit payloads omit grant.id. Once the grant is resolved
        // from the donor/relation, inject its ID so both validation and the
        // update transaction unmistakably target the same record.
        if ($currentGrant && ! $targetGrantId) {
            $request->merge([
                'grant' => array_merge((array) $request->input('grant', []), ['id' => $currentGrant->id]),
            ]);
            $targetGrantId = $currentGrant->id;
        }

        $currentProject = $currentGrant?->projects()->withoutGlobalScope('fiscal_year_context')->first();
        $projectPayload = (array) $request->input('project', []);
        if (blank($projectPayload['code'] ?? null)) {
            $projectPayload['code'] = $currentProject?->code ?? $this->generateIntegratedProjectCode($request->input('grant.grant_no'));
            $request->merge(['project' => $projectPayload]);
        }

        $ignoreGrantId = $currentGrant?->id;
        if (! $ignoreGrantId && $reqRelationNo) {
            $ignoreGrantId = GrantAgreement::withoutGlobalScope('fiscal_year_context')->where('relation_no', $reqRelationNo)->value('id');
        }

        $data = $request->validate([
            'relation_no' => 'nullable|string|max:100',
            'donor' => 'required|array', 'donor.code' => 'required|string|max:30', 'donor.name' => 'required|string|max:150', 'donor.type' => 'required|string|max:50', 'donor.lead_applicant' => 'nullable|string|max:150', 'donor.country' => 'nullable|string|max:100', 'donor.contact_person' => 'nullable|string|max:100', 'donor.email' => 'nullable|email|max:150', 'donor.phone' => 'nullable|string|max:50',
            'grant' => 'required|array',
            'grant.id' => 'nullable|integer',
            'grant.grant_no' => ['required', 'string', 'max:50', Rule::unique('grant_agreements', 'grant_no')->ignore($ignoreGrantId)],
            'grant.agreement_no' => 'nullable|string|max:50', 'grant.agreement_date' => 'nullable|date', 'grant.agreement_name' => 'required|string|max:200', 'grant.terms_conditions' => 'nullable|string', 'grant.reporting_period' => 'nullable|string|max:30', 'grant.donor_fiscal_calendar' => 'nullable|in:JAN_DEC,APR_MAR', 'grant.currency_id' => 'required|exists:currencies,id', 'grant.funding_source_id' => 'nullable|exists:funding_sources,id', 'grant.bank_account_id' => 'nullable|exists:bank_accounts,id', 'grant.grant_value' => 'required|numeric|min:0', 'grant.start_date' => 'required|date', 'grant.end_date' => 'required|date|after_or_equal:grant.start_date', 'grant.status' => 'nullable|in:draft,active,closed,suspended',
            'project' => 'required|array',
            'project.id' => 'nullable|integer',
            'project.code' => 'required|string|max:30', 'project.name' => 'required|string|max:150', 'project.program_id' => 'nullable|exists:programs,id', 'project.theme' => 'nullable|string|max:200', 'project.manager_name' => 'nullable|string|max:100', 'project.start_date' => 'nullable|date', 'project.end_date' => 'nullable|date|after_or_equal:project.start_date', 'project.total_budget' => 'nullable|numeric|min:0', 'project.partner_ids' => 'nullable|array', 'project.partner_ids.*' => 'integer|exists:beneficiary_partners,id', 'project.funding_source_ids' => 'nullable|array', 'project.funding_source_ids.*' => 'integer|exists:funding_sources,id',
            'programme' => 'nullable|array', 'programme.id' => 'nullable|integer|exists:programs,id', 'programme.code' => 'nullable|string|max:50', 'programme.name' => 'nullable|string|max:150', 'programme.objective' => 'nullable|string',
            'frameworks' => 'array', 'frameworks.*.level' => 'required|in:impact,outcome,output,activity', 'frameworks.*.code' => 'required|string|max:50', 'frameworks.*.description' => 'required|string', 'frameworks.*.indicator' => 'nullable|string|max:255', 'frameworks.*.baseline' => 'nullable|string', 'frameworks.*.target' => 'nullable|string',
            'workplans' => 'array', 'workplans.*.activity' => 'required|string|max:255', 'workplans.*.output_code' => 'nullable|string|max:100', 'workplans.*.start_date' => 'nullable|date', 'workplans.*.end_date' => 'nullable|date', 'workplans.*.status' => 'nullable|string|max:50', 'workplans.*.baseline' => 'nullable|string',
            'budgets' => 'array', 'budgets.*.id' => 'nullable|integer', 'budgets.*.line_code' => 'required|string|max:50', 'budgets.*.description' => 'required|string|max:255', 'budgets.*.budget_category_id' => 'nullable|integer|exists:budget_categories,id', 'budgets.*.budget_category_name' => 'required_without:budgets.*.budget_category_id|string|max:150',
            'budgets.*.loe_qty' => 'nullable|numeric|min:0', 'budgets.*.loe_unit' => 'nullable|string|max:50',
            'budgets.*.quantity' => 'nullable|numeric|min:0', 'budgets.*.unit_of_measure_id' => 'nullable|integer|exists:unit_of_measures,id', 'budgets.*.unit_of_measure_name' => 'nullable|string|max:100',
            'budgets.*.frequency' => 'nullable|numeric|min:0', 'budgets.*.frequency_unit' => 'nullable|string|max:50',
            'budgets.*.unit_price' => 'nullable|numeric|min:0', 'budgets.*.currency_id' => 'nullable|integer|exists:currencies,id',
            'budgets.*.exchange_rate' => 'nullable|numeric|min:0.000001', 'budgets.*.total_amount' => 'required|numeric|min:0',
            'deadlines' => 'array', 'deadlines.*.report_type' => 'required|string|max:100', 'deadlines.*.period_label' => 'nullable|string|max:100', 'deadlines.*.due_date' => 'required|date', 'deadlines.*.status' => 'nullable|string|max:50', 'deadlines.*.notes' => 'nullable|string', 'deadlines.*.reminder_days' => 'nullable|integer',
            'documents' => 'nullable|array',
            'documents.agreement_document' => 'nullable|file|max:40960|mimes:pdf,doc,docx,xls,xlsx,csv,jpg,jpeg,png',
            'documents.proposal' => 'nullable|file|max:40960|mimes:pdf,doc,docx,xls,xlsx,csv,jpg,jpeg,png',
            'documents.signed_agreement' => 'nullable|file|max:40960|mimes:pdf,doc,docx,xls,xlsx,csv,jpg,jpeg,png',
            'documents.workplan' => 'nullable|file|max:40960|mimes:pdf,doc,docx,xls,xlsx,csv,jpg,jpeg,png',
            'documents.detailed_budget' => 'nullable|file|max:40960|mimes:pdf,doc,docx,xls,xlsx,csv,jpg,jpeg,png',
            'documents.amendment' => 'nullable|file|max:40960|mimes:pdf,doc,docx,xls,xlsx,csv,jpg,jpeg,png',
        ]);

        $result = DB::transaction(function () use ($data, $donor, $request, $currentGrant) {
            $donor->update(array_merge($data['donor'], ['draft_payload' => null, 'status' => $data['grant']['status'] ?? 'draft']));
            $grant = $currentGrant;
            if (! $grant && ! empty($data['grant']['id'])) {
                $grant = GrantAgreement::withoutGlobalScope('fiscal_year_context')->find($data['grant']['id']);
            }
            if (! $grant && ! empty($data['grant']['grant_no'])) {
                $grant = $donor->grantAgreements()->withoutGlobalScope('fiscal_year_context')->where('grant_no', $data['grant']['grant_no'])->first();
            }
            if (! $grant) {
                $grant = $donor->grantAgreements()->withoutGlobalScope('fiscal_year_context')->first();
            }

            $relationNo = $this->resolveRelationNo($data, $grant);
            [$documents, $agreementPath] = $this->storeUploadedDocuments($request, $grant);
            if ($grant) {
                $grant->update(array_merge($data['grant'], [
                    'donor_id' => $donor->id,
                    'relation_no' => $relationNo,
                    'agreement_document_path' => $agreementPath ?: $grant->agreement_document_path,
                    'supporting_documents' => $documents ?: $grant->supporting_documents,
                ]));
            } else {
                $grant = GrantAgreement::create(array_merge($data['grant'], [
                    'donor_id' => $donor->id,
                    'relation_no' => $relationNo,
                    'agreement_document_path' => $agreementPath,
                    'supporting_documents' => $documents ?: null,
                    'status' => $data['grant']['status'] ?? 'draft',
                    'is_active' => true,
                ]));
            }
            $project = null;
            if (! empty($data['project']['id'])) {
                $project = Project::withoutGlobalScope('fiscal_year_context')->find($data['project']['id']);
            }
            if (! $project && ! empty($data['project']['code'])) {
                $project = $grant->projects()->withoutGlobalScope('fiscal_year_context')->where('code', $data['project']['code'])->first();
            }
            if (! $project) {
                $project = $grant->projects()->withoutGlobalScope('fiscal_year_context')->first();
            }

            if (!empty($data['programme']['id'])) $data['project']['program_id'] = $data['programme']['id'];
            elseif (!empty($data['programme']['code']) && !empty($data['programme']['name'])) $data['project']['program_id'] = Program::firstOrCreate(['code' => $data['programme']['code']], ['name' => $data['programme']['name'], 'objective' => $data['programme']['objective'] ?? null, 'is_active' => true])->id;
            if ($project) {
                // Keep the Integrated Grant bank as the project's default bank
                // unless a project-specific account was explicitly provided.
                $project->update(array_merge($data['project'], [
                    'relation_no' => $relationNo,
                    'bank_account_id' => $data['project']['bank_account_id'] ?? $grant->bank_account_id,
                ]));
            } else {
                $project = Project::create(array_merge($data['project'], [
                    'grant_agreement_id' => $grant->id,
                    'relation_no' => $relationNo,
                    'bank_account_id' => $data['project']['bank_account_id'] ?? $grant->bank_account_id,
                    'budget_currency_id' => $data['project']['budget_currency_id'] ?? $grant->currency_id,
                    'is_active' => true,
                ]));
            }
            $project->partners()->sync(collect($data['project']['partner_ids'] ?? [])->mapWithKeys(fn ($id) => [$id => ['role' => 'implementing_partner']])->all());
            $project->fundingSources()->sync($data['project']['funding_source_ids'] ?? []);
            $fiscalYearId = $this->syncProjectFiscalYears($project, $grant, $request);

            $this->syncFrameworksAndWorkplans($project, $grant, $donor, $relationNo, $data['frameworks'] ?? [], $data['workplans'] ?? [], $fiscalYearId);

            // Preserve existing budget line IDs, Journal references, and Project Budget
            // allocations when updating from the integrated master-data modal.
            if (array_key_exists('budgets', $data)) {
                $existingLines = BudgetLine::withoutGlobalScope('fiscal_year_context')->where('project_id', $project->id)->get();
                $keptIds = [];
                foreach ($data['budgets'] ?? [] as $budget) {
                    $budget = $this->resolveBudgetLineMasterValues($budget);
                    $existing = ! empty($budget['id'])
                        ? $existingLines->firstWhere('id', (int) $budget['id'])
                        : $existingLines->firstWhere('line_code', $budget['line_code']);
                    if ($existing) {
                        $updates = $this->budgetLineDefaults(array_merge($budget, [
                            'line_code' => $budget['line_code'],
                            'description' => $budget['description'],
                            'budget_category_id' => $budget['budget_category_id'],
                            'total_amount' => $budget['total_amount'],
                            'project_id' => $project->id,
                            'relation_no' => $relationNo,
                            'grant_agreement_id' => $grant->id,
                            'fiscal_year_id' => $existing->fiscal_year_id ?? $fiscalYearId,
                            'gl_account_id' => $existing->gl_account_id,
                            'unit_price' => array_key_exists('unit_price', $budget) ? $budget['unit_price'] : (((float) ($existing->quantity ?: 1) === 1.0) ? $budget['total_amount'] : $existing->unit_price),
                            'quantity' => array_key_exists('quantity', $budget) ? $budget['quantity'] : ($existing->quantity ?: 1),
                            'loe_qty' => array_key_exists('loe_qty', $budget) ? ($budget['loe_qty'] ?? 1) : ($existing->loe_qty ?? 1),
                            'loe_unit' => array_key_exists('loe_unit', $budget) ? $budget['loe_unit'] : $existing->loe_unit,
                            'unit_of_measure_id' => array_key_exists('unit_of_measure_id', $budget) ? $budget['unit_of_measure_id'] : $existing->unit_of_measure_id,
                            'frequency' => array_key_exists('frequency', $budget) ? ($budget['frequency'] ?? 1) : ($existing->frequency ?? 1),
                            'frequency_unit' => array_key_exists('frequency_unit', $budget) ? $budget['frequency_unit'] : $existing->frequency_unit,
                            'currency_id' => $budget['currency_id'] ?? $existing->currency_id ?? $grant->currency_id,
                            'exchange_rate' => $budget['exchange_rate'] ?? $existing->exchange_rate ?? 1,
                            'period_allocations' => $existing->period_allocations ?: [],
                        ]), $grant, $fiscalYearId);
                        $existing->update($updates);
                        $keptIds[] = $existing->id;
                    } else {
                        $createdLine = BudgetLine::create($this->budgetLineDefaults(array_merge($budget, [
                            'project_id' => $project->id,
                            'relation_no' => $relationNo,
                            'grant_agreement_id' => $grant->id,
                            'document_path' => $budget['document_path'] ?? ($documents['detailed_budget'] ?? null),
                        ]), $grant, $fiscalYearId));
                        $keptIds[] = $createdLine->id;
                    }
                }
                $existingLines->whereNotIn('id', $keptIds)->each(function (BudgetLine $line) {
                    $hasTransactions = JournalLine::query()->where('budget_line_id', $line->id)->exists()
                        || BudgetCommitment::query()->where('budget_line_id', $line->id)->exists();
                    if (! $hasTransactions) {
                        $line->delete();
                    }
                });
            }

            if (isset($data['deadlines'])) {
                GrantReportingDeadline::where('grant_agreement_id', $grant->id)->get()->each->delete();
                $today = now()->toDateString();
                foreach ($data['deadlines'] as $deadline) {
                    GrantReportingDeadline::create([
                        'grant_agreement_id' => $grant->id,
                        'report_type' => $deadline['report_type'],
                        'period_label' => $deadline['period_label'] ?? null,
                        'due_date' => $deadline['due_date'],
                        'status' => $deadline['status'] ?? ($deadline['due_date'] < $today ? 'overdue' : 'upcoming'),
                        'notes' => $deadline['notes'] ?? null,
                        'reminder_days' => $deadline['reminder_days'] ?? 7,
                    ]);
                }
            }

            return $donor->fresh()->load($this->integratedRelations());
        });
        return response()->json(['success' => true, 'message' => 'Integrated Donor & Grant record updated.', 'data' => $result]);
    }

    public function destroy(int|string $donor)
    {
        $donorModel = $this->findDonorAcrossFiscalYears($donor);
        DB::transaction(function () use ($donorModel) {
            $grants = $donorModel->grantAgreements()->withoutGlobalScope('fiscal_year_context')->get();
            foreach ($grants as $grant) {
                GrantReportingDeadline::where('grant_agreement_id', $grant->id)->get()->each->delete();
                $projects = $grant->projects()->withoutGlobalScope('fiscal_year_context')->get();
                foreach ($projects as $project) {
                    ProjectLogframe::withoutGlobalScope('fiscal_year_context')->where('project_id', $project->id)->get()->each->delete();
                    ProjectWorkplan::withoutGlobalScope('fiscal_year_context')->where('project_id', $project->id)->get()->each->delete();
                    BudgetLine::withoutGlobalScope('fiscal_year_context')->where('project_id', $project->id)->get()->each->delete();
                    $project->delete();
                }
                $grant->delete();
            }
            $donorModel->delete();
        });
        return response()->json(['success' => true, 'message' => 'Integrated Donor & Grant record deleted.']);
    }

    public function downloadDocument(Request $request)
    {
        $path = (string) $request->query('path', '');
        if ($path === '' || str_contains($path, '..') || str_contains($path, '\\')) {
            return response()->json(['message' => 'Dokumen tidak valid.'], 404);
        }

        $disk = Storage::disk('public');
        if (! $disk->exists($path)) {
            return response()->json(['message' => 'Dokumen tidak ditemukan di penyimpanan server.'], 404);
        }

        $absolutePath = $disk->path($path);
        $filename = basename($path);
        return $request->boolean('download')
            ? response()->download($absolutePath, $filename)
            : response()->file($absolutePath);
    }

    public function store(Request $request)
    {
        if ($invalid = $this->mergeMultipartPayload($request)) {
            return $invalid;
        }

        $existingGrantId = $request->input('grant.id');
        if (! $existingGrantId && $request->filled('grant.grant_no')) {
            $existingGrantId = GrantAgreement::withoutGlobalScope('fiscal_year_context')
                ->where('grant_no', $request->input('grant.grant_no'))
                ->value('id');
        }
        $projectPayload = (array) $request->input('project', []);
        if (blank($projectPayload['code'] ?? null)) {
            $projectPayload['code'] = $this->generateIntegratedProjectCode($request->input('grant.grant_no'));
            $request->merge(['project' => $projectPayload]);
        }
        $data = $request->validate([
            'relation_no' => 'nullable|string|max:100',
            'donor' => 'required|array',
            'donor.id' => 'nullable|integer|exists:donors,id',
            'donor.code' => 'required|string|max:30|unique:donors,code,' . ((int) $request->input('donor.id')),
            'donor.name' => 'required|string|max:150',
            'donor.type' => 'required|string|max:50',
            'donor.lead_applicant' => 'nullable|string|max:150',
            'donor.country' => 'nullable|string|max:100',
            'donor.contact_person' => 'nullable|string|max:100',
            'donor.email' => 'nullable|email|max:150',
            'donor.phone' => 'nullable|string|max:50',
            'grant' => 'required|array',
            'grant.id' => 'nullable|integer',
            'grant.grant_no' => ['required', 'string', 'max:50', Rule::unique('grant_agreements', 'grant_no')->ignore($existingGrantId)],
            'grant.agreement_no' => 'nullable|string|max:50',
            'grant.agreement_date' => 'nullable|date',
            'grant.agreement_name' => 'required|string|max:200',
            'grant.terms_conditions' => 'nullable|string',
            'grant.reporting_period' => 'nullable|string|max:30',
            'grant.donor_fiscal_calendar' => 'nullable|in:JAN_DEC,APR_MAR',
            'grant.donor_id' => 'prohibited',
            'grant.currency_id' => 'required|exists:currencies,id',
            'grant.funding_source_id' => 'nullable|exists:funding_sources,id',
            'grant.bank_account_id' => 'nullable|exists:bank_accounts,id',
            'grant.grant_value' => 'required|numeric|min:0',
            'grant.start_date' => 'required|date',
            'grant.end_date' => 'required|date|after_or_equal:grant.start_date',
            'grant.status' => 'nullable|in:draft,active,closed,suspended',
            'project' => 'required|array',
            'project.code' => ['required', 'string', 'max:30', Rule::unique('projects', 'code')->ignore($currentProject?->id)],
            'project.name' => 'required|string|max:150',
            'project.program_id' => 'nullable|exists:programs,id',
            'project.theme' => 'nullable|string|max:200',
            'project.manager_name' => 'nullable|string|max:100',
            'project.start_date' => 'nullable|date',
            'project.end_date' => 'nullable|date|after_or_equal:project.start_date',
            'project.total_budget' => 'nullable|numeric|min:0',
            'project.partner_ids' => 'nullable|array',
            'project.partner_ids.*' => 'integer|exists:beneficiary_partners,id',
            'project.funding_source_ids' => 'nullable|array',
            'project.funding_source_ids.*' => 'integer|exists:funding_sources,id',
            'programme' => 'nullable|array',
            'programme.id' => 'nullable|integer|exists:programs,id',
            'programme.code' => 'nullable|string|max:50',
            'programme.name' => 'nullable|string|max:150',
            'programme.objective' => 'nullable|string',
            'frameworks' => 'array',
            'frameworks.*.level' => 'required|in:impact,outcome,output,activity',
            'frameworks.*.code' => 'required|string|max:50',
            'frameworks.*.description' => 'required|string',
            'frameworks.*.indicator' => 'nullable|string|max:255',
            'frameworks.*.baseline' => 'nullable|string',
            'frameworks.*.target' => 'nullable|string',
            'workplans' => 'array',
            'workplans.*.activity' => 'required|string|max:255',
            'workplans.*.output_code' => 'nullable|string|max:100',
            'workplans.*.start_date' => 'nullable|date',
            'workplans.*.end_date' => 'nullable|date',
            'workplans.*.status' => 'nullable|string|max:50',
            'workplans.*.baseline' => 'nullable|string',
            'budgets' => 'array',
            'budgets.*.line_code' => 'required|string|max:50',
            'budgets.*.description' => 'required|string|max:255',
            'budgets.*.document_path' => 'nullable|string|max:255',
            'budgets.*.budget_category_id' => 'nullable|integer|exists:budget_categories,id',
            'budgets.*.budget_category_name' => 'required_without:budgets.*.budget_category_id|string|max:150',
            'budgets.*.loe_qty' => 'nullable|numeric|min:0',
            'budgets.*.loe_unit' => 'nullable|string|max:50',
            'budgets.*.quantity' => 'nullable|numeric|min:0',
            'budgets.*.unit_of_measure_id' => 'nullable|integer|exists:unit_of_measures,id',
            'budgets.*.unit_of_measure_name' => 'nullable|string|max:100',
            'budgets.*.frequency' => 'nullable|numeric|min:0',
            'budgets.*.frequency_unit' => 'nullable|string|max:50',
            'budgets.*.unit_price' => 'nullable|numeric|min:0',
            'budgets.*.currency_id' => 'nullable|integer|exists:currencies,id',
            'budgets.*.exchange_rate' => 'nullable|numeric|min:0.000001',
            'budgets.*.total_amount' => 'required|numeric|min:0',
            'budgets.*.activity_id' => 'nullable|exists:activities,id',
            'budgets.*.sub_output_code' => 'nullable|string|max:80',
            'budgets.*.proposal_period' => 'nullable|in:monthly,quarterly,semester,annual',
            'budgets.*.period_allocations' => 'nullable|array',
            'budgets.*.period_allocations.*.period' => 'required_with:budgets.*.period_allocations|string|max:20',
            'budgets.*.period_allocations.*.amount' => 'required_with:budgets.*.period_allocations|numeric|min:0',
            'deadlines' => 'array',
            'deadlines.*.report_type' => 'required|string|max:100',
            'deadlines.*.period_label' => 'nullable|string|max:100',
            'deadlines.*.due_date' => 'required|date',
            'deadlines.*.status' => 'nullable|string|max:50',
            'deadlines.*.notes' => 'nullable|string',
            'deadlines.*.reminder_days' => 'nullable|integer',
            'documents' => 'nullable|array',
            'documents.agreement_document' => 'nullable|file|max:40960|mimes:pdf,doc,docx,xls,xlsx,csv,jpg,jpeg,png',
            'documents.proposal' => 'nullable|file|max:40960|mimes:pdf,doc,docx,xls,xlsx,csv,jpg,jpeg,png',
            'documents.signed_agreement' => 'nullable|file|max:40960|mimes:pdf,doc,docx,xls,xlsx,csv,jpg,jpeg,png',
            'documents.workplan' => 'nullable|file|max:40960|mimes:pdf,doc,docx,xls,xlsx,csv,jpg,jpeg,png',
            'documents.detailed_budget' => 'nullable|file|max:40960|mimes:pdf,doc,docx,xls,xlsx,csv,jpg,jpeg,png',
            'documents.amendment' => 'nullable|file|max:40960|mimes:pdf,doc,docx,xls,xlsx,csv,jpg,jpeg,png',
        ]);

        // MySQL rejects an empty string in nullable DATE/DECIMAL/foreign-key
        // columns. Browsers commonly submit empty optional controls as ''.
        $emptyToNull = static function (array $section, array $fields): array {
            foreach ($fields as $field) {
                if (array_key_exists($field, $section) && $section[$field] === '') {
                    $section[$field] = null;
                }
            }
            return $section;
        };
        $data['grant'] = $emptyToNull($data['grant'], [
            'agreement_no', 'agreement_date', 'funding_source_id', 'bank_account_id', 'reporting_period',
        ]);
        $data['project'] = $emptyToNull($data['project'], [
            'program_id', 'theme', 'manager_name', 'start_date', 'end_date', 'total_budget',
        ]);
        $data['workplans'] = array_map(static function (array $workplan) use ($emptyToNull): array {
            return $emptyToNull($workplan, ['output_code', 'start_date', 'end_date', 'status', 'baseline']);
        }, $data['workplans'] ?? []);
        $data['frameworks'] = array_map(static function (array $framework) use ($emptyToNull): array {
            return $emptyToNull($framework, ['indicator', 'baseline', 'target']);
        }, $data['frameworks'] ?? []);
        $data['budgets'] = array_map(static function (array $budget) use ($emptyToNull): array {
            return $emptyToNull($budget, ['document_path', 'loe_unit', 'unit_of_measure_id', 'frequency_unit', 'currency_id', 'loe_qty', 'quantity', 'frequency', 'unit_price', 'exchange_rate']);
        }, $data['budgets'] ?? []);

        try {
            $result = DB::transaction(function () use ($data, $request, $existingGrantId) {
            [$documents, $agreementPath] = $this->storeUploadedDocuments($request);
            $donor = !empty($data['donor']['id']) ? Donor::findOrFail($data['donor']['id']) : Donor::create(array_merge($data['donor'], [
                'status' => $data['donor']['status'] ?? 'active',
                'is_active' => $data['donor']['is_active'] ?? true,
            ]));
            unset($data['donor']['id']);
            if ($donor->wasRecentlyCreated === false) $donor->update(array_merge($data['donor'], ['draft_payload' => null]));
            $grant = $existingGrantId ? GrantAgreement::withoutGlobalScope('fiscal_year_context')->find($existingGrantId) : null;
            $relationNo = $this->resolveRelationNo($data, $grant);
            if ($grant) {
                $grant->update(array_merge($data['grant'], [
                    'donor_id' => $donor->id,
                    'relation_no' => $relationNo,
                    'agreement_document_path' => $agreementPath ?: $grant->agreement_document_path,
                    'supporting_documents' => $documents ?: $grant->supporting_documents,
                    'status' => $data['grant']['status'] ?? 'draft',
                    'is_active' => true,
                ]));
            } else {
                $grant = GrantAgreement::create(array_merge($data['grant'], [
                    'donor_id' => $donor->id,
                    'relation_no' => $relationNo,
                    'agreement_document_path' => $agreementPath,
                    'supporting_documents' => $documents ?: null,
                    'status' => $data['grant']['status'] ?? 'draft',
                    'is_active' => true,
                ]));
            }
            if (!empty($data['programme']['id'])) $data['project']['program_id'] = $data['programme']['id'];
            elseif (!empty($data['programme']['code']) && !empty($data['programme']['name'])) $data['project']['program_id'] = Program::firstOrCreate(['code' => $data['programme']['code']], ['name' => $data['programme']['name'], 'objective' => $data['programme']['objective'] ?? null, 'is_active' => true])->id;
            $project = Project::create(array_merge($data['project'], [
                'grant_agreement_id' => $grant->id,
                'relation_no' => $relationNo,
                'bank_account_id' => $data['project']['bank_account_id'] ?? $grant->bank_account_id,
                'budget_currency_id' => $data['project']['budget_currency_id'] ?? $grant->currency_id,
                'is_active' => true,
            ]));
            $project->partners()->sync(collect($data['project']['partner_ids'] ?? [])->mapWithKeys(fn ($id) => [$id => ['role' => 'implementing_partner']])->all());
            $project->fundingSources()->sync($data['project']['funding_source_ids'] ?? []);
            $fiscalYearId = $this->syncProjectFiscalYears($project, $grant, $request);

            $this->syncFrameworksAndWorkplans($project, $grant, $donor, $relationNo, $data['frameworks'] ?? [], $data['workplans'] ?? [], $fiscalYearId);
            foreach ($data['budgets'] ?? [] as $budget) {
                $budget = $this->resolveBudgetLineMasterValues($budget);
                BudgetLine::create($this->budgetLineDefaults(array_merge($budget, [
                    'project_id' => $project->id,
                    'relation_no' => $relationNo,
                    'grant_agreement_id' => $grant->id,
                    'proposal_period' => $budget['proposal_period'] ?? 'annual',
                    'document_path' => $budget['document_path'] ?? ($documents['detailed_budget'] ?? null),
                ]), $grant, $fiscalYearId));
            }

            $today = now()->toDateString();
            foreach ($data['deadlines'] ?? [] as $deadline) {
                GrantReportingDeadline::create([
                    'grant_agreement_id' => $grant->id,
                    'report_type' => $deadline['report_type'],
                    'period_label' => $deadline['period_label'] ?? null,
                    'due_date' => $deadline['due_date'],
                    'status' => $deadline['status'] ?? ($deadline['due_date'] < $today ? 'overdue' : 'upcoming'),
                    'notes' => $deadline['notes'] ?? null,
                    'reminder_days' => $deadline['reminder_days'] ?? 7,
                ]);
            }

                return $donor->load([
                    'grantAgreements.currency',
                    'grantAgreements.reportingDeadlines',
                    'grantAgreements.projects.logframes',
                    'grantAgreements.projects.workplans',
                    'grantAgreements.projects.budgetLines',
                ]);
            });
        } catch (Throwable $exception) {
            Log::error('Integrated Donor & Grant failed', [
                'message' => $exception->getMessage(),
                'exception' => get_class($exception),
            ]);

            return response()->json([
                'success' => false,
                'message' => app()->hasDebugModeEnabled()
                    ? 'Record Donor & Grant gagal disimpan: '.$exception->getMessage()
                    : 'Record Donor & Grant gagal disimpan. Pastikan migrasi database terbaru sudah dijalankan.',
            ], 422);
        }

        return response()->json(['success' => true, 'message' => 'Integrated Donor & Grant record created.', 'data' => $result], 201);
    }
}
