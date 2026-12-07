<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        $now = now();

        DB::table('menus')
            ->where('slug', 'settings-users')
            ->update([
                'title' => 'Users & Access',
                'path' => '/settings/users',
                'sort_order' => 701,
                'is_active' => true,
                'updated_at' => $now,
            ]);

        DB::table('menus')
            ->where('slug', 'settings-approval-workflow')
            ->update([
                'sort_order' => 702,
                'is_active' => true,
                'updated_at' => $now,
            ]);

        DB::table('menus')
            ->where('slug', 'settings-system')
            ->update([
                'sort_order' => 703,
                'is_active' => true,
                'updated_at' => $now,
            ]);

        DB::table('menus')
            ->whereIn('slug', [
                'settings-roles-permissions',
                'settings-integrations',
                'settings-notifications',
            ])
            ->update([
                'is_active' => false,
                'updated_at' => $now,
            ]);
    }

    public function down(): void
    {
        $now = now();

        DB::table('menus')
            ->where('slug', 'settings-users')
            ->update([
                'title' => 'Users',
                'sort_order' => 701,
                'updated_at' => $now,
            ]);

        DB::table('menus')
            ->where('slug', 'settings-approval-workflow')
            ->update([
                'sort_order' => 703,
                'updated_at' => $now,
            ]);

        DB::table('menus')
            ->where('slug', 'settings-system')
            ->update([
                'sort_order' => 704,
                'updated_at' => $now,
            ]);

        DB::table('menus')
            ->whereIn('slug', [
                'settings-roles-permissions',
                'settings-integrations',
                'settings-notifications',
            ])
            ->update([
                'is_active' => true,
                'updated_at' => $now,
            ]);
    }
};
