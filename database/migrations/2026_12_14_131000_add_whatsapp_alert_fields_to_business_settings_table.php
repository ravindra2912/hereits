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
        if (Schema::hasTable('business_settings')) {
            Schema::table('business_settings', function (Blueprint $table) {
                if (!Schema::hasColumn('business_settings', 'order_whatsapp_alert')) {
                    $table->boolean('order_whatsapp_alert')
                        ->default(false)
                        ->after('accept_cash_on_delivery');
                }

                if (!Schema::hasColumn('business_settings', 'appointment_whatsapp_alert')) {
                    $table->boolean('appointment_whatsapp_alert')
                        ->default(false)
                        ->after('order_whatsapp_alert');
                }

                if (!Schema::hasColumn('business_settings', 'inquiry_whatsapp_alert')) {
                    $table->boolean('inquiry_whatsapp_alert')
                        ->default(false)
                        ->after('appointment_whatsapp_alert');
                }
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('business_settings')) {
            Schema::table('business_settings', function (Blueprint $table) {
                $columns = array_values(array_filter([
                    'order_whatsapp_alert',
                    'appointment_whatsapp_alert',
                    'inquiry_whatsapp_alert',
                ], fn ($column) => Schema::hasColumn('business_settings', $column)));

                if (!empty($columns)) {
                    $table->dropColumn($columns);
                }
            });
        }
    }
};
