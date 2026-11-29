<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void { Schema::table('vendor_quotations', function (Blueprint $table) { $table->string('attachment_name')->nullable()->after('notes'); $table->string('attachment_path')->nullable()->after('attachment_name'); }); }
    public function down(): void { Schema::table('vendor_quotations', function (Blueprint $table) { $table->dropColumn(['attachment_name', 'attachment_path']); }); }
};
