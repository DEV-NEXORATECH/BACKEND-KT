<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const SLUG = 'procurement-consultant-deliverables';

    public function up(): void
    {
        if (! Schema::hasTable('menus')) {
            return;
        }

        $parent = DB::table('menus')->where('slug', 'procurement')->first();
        if (! $parent) {
            return;
        }

        $values = [
            'parent_id' => $parent->id,
            'title' => 'CONSULTANT DELIVERABLES FORM',
            'path' => '/procurement/consultant-deliverables',
            'icon' => 'file',
            'sort_order' => 500,
            'is_active' => true,
            'updated_at' => now(),
        ];
        $menu = DB::table('menus')->where('slug', self::SLUG)->first();
        if ($menu) {
            DB::table('menus')->where('id', $menu->id)->update($values);
            $menuId = (int) $menu->id;
        } else {
            $menuId = (int) DB::table('menus')->insertGetId($values + ['slug' => self::SLUG, 'created_at' => now()]);
        }

        $scnMenuId = DB::table('menus')->where('slug', 'procurement-scn')->value('id');
        if ($scnMenuId && Schema::hasTable('menu_role')) {
            $roleIds = DB::table('menu_role')->where('menu_id', $scnMenuId)->pluck('role_id');
            foreach ($roleIds as $roleId) {
                DB::table('menu_role')->insertOrIgnore(['role_id' => $roleId, 'menu_id' => $menuId]);
            }
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('menus')) {
            return;
        }

        $menuId = DB::table('menus')->where('slug', self::SLUG)->value('id');
        if ($menuId) {
            if (Schema::hasTable('menu_role')) {
                DB::table('menu_role')->where('menu_id', $menuId)->delete();
            }
            DB::table('menus')->where('id', $menuId)->delete();
        }
    }
};
