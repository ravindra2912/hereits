<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('business_settings', function (Blueprint $table) {
            $columns = [];
            if (Schema::hasColumn('business_settings', 'is_create_quotation_on_inquiry')) {
                $columns[] = 'is_create_quotation_on_inquiry';
            }
            if (Schema::hasColumn('business_settings', 'is_login_required')) {
                $columns[] = 'is_login_required';
            }
            if (!empty($columns)) {
                $table->dropColumn($columns);
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('business_settings', function (Blueprint $table) {
            if (!Schema::hasColumn('business_settings', 'is_create_quotation_on_inquiry')) {
                $table->boolean('is_create_quotation_on_inquiry')->default(false)->after('is_quotation_charge_manual');
            }
            if (!Schema::hasColumn('business_settings', 'is_login_required')) {
                $table->boolean('is_login_required')->default(false)->after('is_private');
            }
        });
    }
};
