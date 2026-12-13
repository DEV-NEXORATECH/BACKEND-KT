<?php

namespace App\Services\Master;

use App\Models\Master\Vendor;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class VendorCodeGeneratorService
{
    public const PREFIX = 'VND';
    public const NON_PT_PREFIX = 'EXCOL';

    /**
     * Generate the next unique, monotonic vendor code in a concurrency-safe manner.
     * Uses row-level database locking (lockForUpdate) inside a transaction.
     * PT vendors use VND-000001; other vendors use EXCOL-001.
     */
    public function generate(?string $vendorName = null): string
    {
        $this->ensureSequenceTableExists();
        $prefix = $this->prefixForName($vendorName);
        $padLength = $prefix === self::NON_PT_PREFIX ? 3 : 6;

        return DB::transaction(function () use ($prefix, $padLength) {
            // Lock the sequence row to serialize concurrent allocations
            $seq = DB::table('vendor_code_sequences')
                ->where('prefix', $prefix)
                ->lockForUpdate()
                ->first();

            if (! $seq) {
                $maxExisting = $this->getCurrentMaxNumber($prefix);
                DB::table('vendor_code_sequences')->updateOrInsert(
                    ['prefix' => $prefix],
                    [
                        'last_number' => $maxExisting,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]
                );

                $seq = DB::table('vendor_code_sequences')
                    ->where('prefix', $prefix)
                    ->lockForUpdate()
                    ->first();
            }

            $currentNumber = $seq ? (int) $seq->last_number : $this->getCurrentMaxNumber($prefix);

            // Find the next available number that doesn't collide with existing vendors
            do {
                $currentNumber++;
                $candidateCode = sprintf('%s-%0' . $padLength . 'd', $prefix, $currentNumber);
                $exists = Vendor::withoutGlobalScopes()
                    ->where('code', $candidateCode)
                    ->exists();
            } while ($exists);

            DB::table('vendor_code_sequences')
                ->where('prefix', $prefix)
                ->update([
                    'last_number' => $currentNumber,
                    'updated_at' => now(),
                ]);

            return $candidateCode;
        }, 5);
    }

    /**
     * Preview the next vendor code without incrementing the sequence counter.
     */
    public function previewNext(?string $vendorName = null): string
    {
        $this->ensureSequenceTableExists();
        $prefix = $this->prefixForName($vendorName);
        $padLength = $prefix === self::NON_PT_PREFIX ? 3 : 6;

        $seq = DB::table('vendor_code_sequences')
            ->where('prefix', $prefix)
            ->first();

        $lastNumber = $seq ? (int) $seq->last_number : $this->getCurrentMaxNumber($prefix);
        $nextNumber = $lastNumber;

        do {
            $nextNumber++;
            $candidateCode = sprintf('%s-%0' . $padLength . 'd', $prefix, $nextNumber);
            $exists = Vendor::withoutGlobalScopes()
                ->where('code', $candidateCode)
                ->exists();
        } while ($exists);

        return $candidateCode;
    }

    /**
     * Scan existing vendors globally (without global scopes) for the maximum suffix for a prefix.
     */
    public function getCurrentMaxNumber(string $prefix = self::PREFIX): int
    {
        if (! Schema::hasTable('vendors')) {
            return 0;
        }

        $codes = Vendor::withoutGlobalScopes()
            ->whereNotNull('code')
            ->where('code', 'LIKE', $prefix . '-%')
            ->pluck('code');

        $max = 0;
        foreach ($codes as $code) {
            if (preg_match('/^' . preg_quote($prefix, '/') . '-(\d+)$/', $code, $matches)) {
                $num = (int) $matches[1];
                if ($num > $max) {
                    $max = $num;
                }
            }
        }

        return $max;
    }

    private function prefixForName(?string $vendorName): string
    {
        if ($vendorName === null || trim($vendorName) === '') {
            return self::PREFIX;
        }

        return preg_match('/^PT(?:\.|\s|$)/i', trim((string) $vendorName))
            ? self::PREFIX
            : self::NON_PT_PREFIX;
    }

    /**
     * Ensure the vendor_code_sequences table exists in the database.
     */
    private function ensureSequenceTableExists(): void
    {
        if (! Schema::hasTable('vendor_code_sequences')) {
            Schema::create('vendor_code_sequences', function (Blueprint $table) {
                $table->id();
                $table->string('prefix', 10)->unique();
                $table->unsignedBigInteger('last_number')->default(0);
                $table->timestamps();
            });

            $maxExisting = $this->getCurrentMaxNumber();
            DB::table('vendor_code_sequences')->updateOrInsert(
                ['prefix' => self::PREFIX],
                [
                    'last_number' => $maxExisting,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]
            );
        }
    }
}
