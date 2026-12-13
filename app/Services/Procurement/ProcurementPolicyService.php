<?php

namespace App\Services\Procurement;

use Illuminate\Support\Carbon;

class ProcurementPolicyService
{
    public const TIER_1_MAX = 2000000.0;
    public const TIER_2_MAX = 10000000.0;
    public const TIER_3_MAX = 50000000.0;
    public const TIER_4_MAX = 150000000.0;
    public const TIER_5_MAX = 250000000.0;

    /**
     * Resolve procurement policy strictly from the Procurement Threshold table.
     *
     * @param  array<int, string>  $itemTypes
     */
    public function resolve(
        float $amount,
        array $itemTypes = [],
        mixed $referenceDate = null,
        bool $isCompleted = false,
    ): array {
        $normalizedTypes = collect($itemTypes)
            ->map(fn ($type) => strtolower(trim((string) $type)))
            ->filter()
            ->unique()
            ->values();

        $fulfillment = $normalizedTypes->contains(fn ($type) => in_array($type, ['service', 'hotel'], true))
            ? 'SCN'
            : 'GRN';

        $tierSpec = match (true) {
            $amount <= self::TIER_1_MAX => [
                'tier' => 1,
                'code' => 'direct_receipt',
                'route' => 'direct_receipt',
                'process' => 'direct',
                'process_label' => 'Direct',
                'requires_pr' => false,
                'requires_rfq' => false,
                'min_quotes' => 0,
                'max_quotes' => 0,
                'requires_cba' => false,
                'requires_justification' => false,
                'tender_committee_size' => 0,
                'time_process_label' => '3 Days',
                'time_process_min_days' => 3,
                'time_process_max_days' => 3,
                'allowed_payment_methods' => ['cash', 'ebt'],
                'payment_method_label' => 'Cash / EBT',
                'documents' => [
                    'Receipt/Invoice',
                ],
                'requirement' => 'Receipt/Invoice · Cash / EBT',
            ],
            $amount <= self::TIER_2_MAX => [
                'tier' => 2,
                'code' => 'direct_single_quote',
                'route' => 'direct_single_quote',
                'process' => 'direct',
                'process_label' => 'Direct',
                'requires_pr' => true,
                'requires_rfq' => true,
                'min_quotes' => 1,
                'max_quotes' => 1,
                'requires_cba' => false,
                'requires_justification' => false,
                'tender_committee_size' => 0,
                'time_process_label' => '1 Week',
                'time_process_min_days' => 7,
                'time_process_max_days' => 7,
                'allowed_payment_methods' => ['ebt'],
                'payment_method_label' => 'EBT',
                'documents' => [
                    'Purchase Request',
                    'Single Quote',
                    'PO / Contract',
                    'Receipt/Invoice',
                    'GRN / SCN',
                ],
                'requirement' => 'Purchase Request · Single Quote · PO/Contract · Receipt/Invoice · GRN/SCN',
            ],
            $amount <= self::TIER_3_MAX => [
                'tier' => 3,
                'code' => 'rfq_three_quotations_cba',
                'route' => 'rfq_three_quotations_cba',
                'process' => 'limited_tender',
                'process_label' => 'Limited Tender',
                'requires_pr' => true,
                'requires_rfq' => true,
                'min_quotes' => 3,
                'max_quotes' => null,
                'requires_cba' => true,
                'requires_justification' => true,
                'tender_committee_size' => 0,
                'time_process_label' => '2 Weeks',
                'time_process_min_days' => 14,
                'time_process_max_days' => 14,
                'allowed_payment_methods' => ['ebt'],
                'payment_method_label' => 'EBT',
                'documents' => [
                    'Purchase Request',
                    'Minimum 3 Vendor Quotations',
                    'Competitive Bid Analysis (CBA)',
                    'Justification of decision',
                    'PO / Contract',
                    'Receipt/Invoice',
                    'GRN / SCN',
                ],
                'requirement' => 'Purchase Request · Minimum 3 Vendor Quotations · Justification of decision · PO/Contract · Receipt/Invoice · GRN/SCN',
            ],
            $amount <= self::TIER_4_MAX => [
                'tier' => 4,
                'code' => 'rfq_three_quotations_cba',
                'route' => 'rfq_three_quotations_cba',
                'process' => 'limited_tender',
                'process_label' => 'Limited Tender',
                'requires_pr' => true,
                'requires_rfq' => true,
                'min_quotes' => 3,
                'max_quotes' => null,
                'requires_cba' => true,
                'requires_justification' => true,
                'tender_committee_size' => 0,
                'time_process_label' => '3 Weeks',
                'time_process_min_days' => 21,
                'time_process_max_days' => 21,
                'allowed_payment_methods' => ['ebt'],
                'payment_method_label' => 'EBT',
                'documents' => [
                    'Purchase Request',
                    'Minimum 3 Vendor Quotations',
                    'Competitive Bid Analysis (CBA)',
                    'Justification of decision',
                    'PO / Contract',
                    'Receipt/Invoice',
                    'GRN / SCN',
                ],
                'requirement' => 'Purchase Request · Minimum 3 Vendor Quotations · CBA · Justification of decision · PO/Contract · Receipt/Invoice · GRN/SCN',
            ],
            $amount <= self::TIER_5_MAX => [
                'tier' => 5,
                'code' => 'rfq_five_quotations_cba',
                'route' => 'rfq_five_quotations_cba',
                'process' => 'limited_tender',
                'process_label' => 'Limited Tender',
                'requires_pr' => true,
                'requires_rfq' => true,
                'min_quotes' => 5,
                'max_quotes' => null,
                'requires_cba' => true,
                'requires_justification' => true,
                'tender_committee_size' => 0,
                'time_process_label' => '4-8 Weeks',
                'time_process_min_days' => 28,
                'time_process_max_days' => 56,
                'allowed_payment_methods' => ['ebt'],
                'payment_method_label' => 'EBT',
                'documents' => [
                    'Purchase Request',
                    'Minimum 5 Vendor Quotations',
                    'Competitive Bid Analysis (CBA)',
                    'Justification of decision',
                    'PO / Contract',
                    'Receipt/Invoice',
                    'GRN / SCN',
                ],
                'requirement' => 'Purchase Request · Minimum 5 Vendor Quotations · CBA · Justification of decision · PO/Contract · Receipt/Invoice · GRN/SCN',
            ],
            default => [
                'tier' => 6,
                'code' => 'open_tender_cba',
                'route' => 'open_tender_cba',
                'process' => 'open_tender',
                'process_label' => 'Open Tender',
                'requires_pr' => true,
                'requires_rfq' => true,
                'min_quotes' => 5,
                'max_quotes' => null,
                'requires_cba' => true,
                'requires_justification' => true,
                'tender_committee_size' => 5,
                'time_process_label' => '4-8 Weeks',
                'time_process_min_days' => 28,
                'time_process_max_days' => 56,
                'allowed_payment_methods' => ['ebt'],
                'payment_method_label' => 'EBT',
                'documents' => [
                    'Open Tender with 5 Tender Committee',
                    'Purchase Request',
                    'Minimum 5 Vendor Quotations',
                    'Competitive Bid Analysis (CBA)',
                    'Justification of decision',
                    'PO / Contract',
                    'Receipt/Invoice',
                    'GRN / SCN',
                ],
                'requirement' => 'Open Tender · 5 Tender Committee · Minimum 5 Vendor Quotations · CBA · Justification of decision · PO/Contract · Receipt/Invoice · GRN/SCN',
            ],
        };

        if ($tierSpec['tier'] === 3) {
            $tierSpec['requirement'] = 'Purchase Request / Minimum 3 Vendor Quotations / CBA / Justification of decision / PO/Contract / Receipt/Invoice / GRN/SCN';
        }

        $sla = $this->computeSla(
            $referenceDate,
            (int) $tierSpec['time_process_min_days'],
            (int) $tierSpec['time_process_max_days'],
            $isCompleted,
        );

        return [
            ...$tierSpec,
            'total_amount' => round($amount, 2),
            'item_types' => $normalizedTypes->all(),
            'fulfillment' => $fulfillment,
            ...$sla,
        ];
    }

    /**
     * Allowed payment methods for a given amount.
     *
     * @return array<int, string>
     */
    public function allowedPaymentMethods(float $amount): array
    {
        return $amount <= self::TIER_1_MAX ? ['cash', 'ebt'] : ['ebt'];
    }

    /**
     * Distribute winning quotation total across PR lines proportionally.
     * Any rounding remainder is applied to the last line so sum(lines.total_amount)
     * matches the winning quotation total exactly.
     *
     * @param  array<int, array{quantity: float|int|string, total_amount?: float|int|string, unit_price?: float|int|string}>  $lines
     * @return array<int, array{quantity: float, unit_price: float, total_amount: float}>
     */
    public function distributeQuotationAmount(array $lines, float $quotationTotal): array
    {
        $count = count($lines);
        if ($count === 0) {
            return [];
        }

        $targetTotal = round($quotationTotal, 2);
        $estimates = [];
        $estimatedSum = 0.0;

        foreach ($lines as $line) {
            $qty = max(0.01, (float) ($line['quantity'] ?? 1));
            $est = isset($line['total_amount'])
                ? (float) $line['total_amount']
                : ($qty * (float) ($line['unit_price'] ?? 0));
            $est = max(0.0, round($est, 2));
            $estimates[] = ['quantity' => $qty, 'estimate' => $est];
            $estimatedSum += $est;
        }

        $allocated = [];
        $runningTotal = 0.0;

        foreach ($estimates as $index => $item) {
            $qty = $item['quantity'];
            $isLast = ($index === $count - 1);

            if ($isLast) {
                $lineTotal = round($targetTotal - $runningTotal, 2);
            } else {
                $weight = $estimatedSum > 0
                    ? ($item['estimate'] / $estimatedSum)
                    : (1 / $count);
                $lineTotal = round($targetTotal * $weight, 2);
                $runningTotal = round($runningTotal + $lineTotal, 2);
            }

            $unitPrice = $qty > 0 ? round($lineTotal / $qty, 2) : $lineTotal;

            $allocated[] = [
                'quantity' => $qty,
                'unit_price' => $unitPrice,
                'total_amount' => $lineTotal,
            ];
        }

        return $allocated;
    }

    private function computeSla(
        mixed $referenceDate,
        int $minDays,
        int $maxDays,
        bool $isCompleted,
    ): array {
        $start = null;
        if ($referenceDate instanceof Carbon) {
            $start = $referenceDate->copy()->startOfDay();
        } elseif (is_string($referenceDate) && trim($referenceDate) !== '') {
            try {
                $start = Carbon::parse($referenceDate)->startOfDay();
            } catch (\Throwable) {
                $start = null;
            }
        }

        if (! $start) {
            return [
                'sla_start_date' => null,
                'sla_min_target_date' => null,
                'sla_target_date' => null,
                'sla_status' => $isCompleted ? 'completed' : 'on_track',
                'sla_days_remaining' => null,
                'sla_days_overdue' => 0,
            ];
        }

        $minTarget = $start->copy()->addDays($minDays);
        $maxTarget = $start->copy()->addDays($maxDays);
        $today = now()->startOfDay();
        $daysDiff = (int) $today->diffInDays($maxTarget, false);

        $status = 'on_track';
        if ($isCompleted) {
            $status = 'completed';
        } elseif ($daysDiff < 0) {
            $status = 'overdue';
        }

        return [
            'sla_start_date' => $start->toDateString(),
            'sla_min_target_date' => $minTarget->toDateString(),
            'sla_target_date' => $maxTarget->toDateString(),
            'sla_status' => $status,
            'sla_days_remaining' => $daysDiff >= 0 ? $daysDiff : 0,
            'sla_days_overdue' => $daysDiff < 0 ? abs($daysDiff) : 0,
        ];
    }
}
