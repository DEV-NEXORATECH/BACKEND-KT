<?php

namespace Database\Seeders;

use App\Models\Master\ChartOfAccount;
use App\Models\Master\Currency;
use App\Models\Master\Donor;
use App\Models\Master\ExpenseCategory;
use Illuminate\Database\Seeder;

/**
 * Idempotent seeder aligning Donors and Expense Categories with the client's
 * operational list for the Expense PWA and Web app.
 */
class ClientExpenseMasterSeeder extends Seeder
{
    public function run(): void
    {
        $idrId = Currency::query()->where('code', 'IDR')->value('id');

        // 1. Client Donors / Program Funding Codes
        $donors = [
            ['code' => '620001', 'name' => 'INTERNAL', 'type' => 'Internal', 'country' => 'Indonesia'],
            ['code' => '400011', 'name' => 'FCDO - UK Embassy', 'type' => 'Government', 'country' => 'United Kingdom'],
            ['code' => '440012', 'name' => 'FGMC EIA-2', 'type' => 'Foundation', 'country' => null],
            ['code' => '440013', 'name' => 'WATERLOO 2', 'type' => 'Foundation', 'country' => 'United Kingdom'],
            ['code' => '620015', 'name' => 'Samdhana - RUU', 'type' => 'Foundation', 'country' => 'Indonesia'],
            ['code' => '620016', 'name' => 'Samdhana - RKWT', 'type' => 'Foundation', 'country' => 'Indonesia'],
            ['code' => '440017', 'name' => 'Hans WildroF', 'type' => 'Foundation', 'country' => null],
        ];

        foreach ($donors as $row) {
            $donor = Donor::withoutGlobalScope('fiscal_year_context')
                ->withTrashed()
                ->where('code', $row['code'])
                ->first();

            $attributes = [
                'name' => $row['name'],
                'type' => $row['type'],
                'country' => $row['country'],
                'default_currency_id' => $donor?->default_currency_id ?: $idrId,
                'fiscal_year_id' => null,
                'status' => 'active',
                'is_active' => true,
            ];

            if ($donor) {
                if ($donor->trashed()) {
                    $donor->restore();
                }
                $donor->update($attributes);
            } else {
                Donor::withoutGlobalScope('fiscal_year_context')->create([
                    'code' => $row['code'],
                    ...$attributes,
                ]);
            }
        }

        // Deactivate legacy demo donors so dropdowns show the clean client list
        // without breaking foreign keys on existing historical transactions.
        Donor::withoutGlobalScope('fiscal_year_context')
            ->whereIn('code', ['DONOR-FORD', 'DONOR-NICFI', 'DONOR-FCDO'])
            ->update(['is_active' => false]);

        // 2. Client Expense Line Categories
        $coaByCode = ChartOfAccount::withoutGlobalScope('fiscal_year_context')
            ->whereIn('code', ['5100', '5200', '5300', '5400'])
            ->pluck('id', 'code');

        $categories = [
            ['code' => 'EXP-SUPPLIES', 'name' => 'Supplies', 'coa' => '5200', 'requires_receipt' => true],
            ['code' => 'EXP-TRANSPORT', 'name' => 'Local transportation and Airfare', 'coa' => '5300', 'requires_receipt' => true],
            ['code' => 'EXP-ACCOMMODATION', 'name' => 'Accommodation', 'coa' => '5300', 'requires_receipt' => true],
            ['code' => 'EXP-CONSUMPTION', 'name' => 'Consumption', 'coa' => '5200', 'requires_receipt' => true],
            ['code' => 'EXP-HONORARIUM', 'name' => 'Honorarium', 'coa' => '5100', 'requires_receipt' => true],
            ['code' => 'EXP-ADMIN', 'name' => 'Admin', 'coa' => '5400', 'requires_receipt' => true],
            ['code' => 'EXP-TAX', 'name' => 'Pajak', 'coa' => '5400', 'requires_receipt' => true],
        ];

        foreach ($categories as $row) {
            $category = ExpenseCategory::withTrashed()->where('code', $row['code'])->first();
            $coaId = $coaByCode[$row['coa']] ?? null;
            $attributes = [
                'name' => $row['name'],
                'cost_type' => $row['coa'],
                'default_gl_account_id' => $coaId ?: $category?->default_gl_account_id,
                'is_taxable' => $row['code'] === 'EXP-HONORARIUM',
                'requires_receipt' => $row['requires_receipt'],
                'requires_advance_settlement' => true,
                'is_active' => true,
            ];

            if ($category) {
                if ($category->trashed()) {
                    $category->restore();
                }
                $category->update($attributes);
            } else {
                ExpenseCategory::create([
                    'code' => $row['code'],
                    ...$attributes,
                ]);
            }
        }

        // Deactivate legacy demo expense categories safely.
        ExpenseCategory::query()
            ->whereIn('code', ['EXP-PERDIEM', 'EXP-HOTEL', 'EXP-AIRFARE', 'EXP-MEETING'])
            ->update(['is_active' => false]);
    }
}
