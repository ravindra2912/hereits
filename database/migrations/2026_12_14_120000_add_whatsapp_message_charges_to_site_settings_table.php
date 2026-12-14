<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::hasTable('site_settings')) {
            Schema::table('site_settings', function (Blueprint $table) {
                $afterColumn = Schema::hasColumn('site_settings', 'charge_per_inquiry')
                    ? 'charge_per_inquiry'
                    : 'charge_per_quotation';

                if (!Schema::hasColumn('site_settings', 'whatsapp_message_charge_for_per_order')) {
                    $table->double('whatsapp_message_charge_for_per_order', 10, 2)
                        ->default(0)
                        ->after($afterColumn)
                        ->comment('WhatsApp message charge per order');
                }

                if (!Schema::hasColumn('site_settings', 'whatsapp_message_charge_for_per_appointment')) {
                    $table->double('whatsapp_message_charge_for_per_appointment', 10, 2)
                        ->default(0)
                        ->after('whatsapp_message_charge_for_per_order')
                        ->comment('WhatsApp message charge per appointment');
                }

                if (!Schema::hasColumn('site_settings', 'whatsapp_message_charge_for_per_inquiry')) {
                    $table->double('whatsapp_message_charge_for_per_inquiry', 10, 2)
                        ->default(0)
                        ->after('whatsapp_message_charge_for_per_appointment')
                        ->comment('WhatsApp message charge per inquiry');
                }
            });

            Cache::forget('site_setting');
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('site_settings')) {
            Schema::table('site_settings', function (Blueprint $table) {
                $columns = array_values(array_filter([
                    'whatsapp_message_charge_for_per_order',
                    'whatsapp_message_charge_for_per_appointment',
                    'whatsapp_message_charge_for_per_inquiry',
                ], fn ($column) => Schema::hasColumn('site_settings', $column)));

                if (!empty($columns)) {
                    $table->dropColumn($columns);
                }
            });

            Cache::forget('site_setting');
        }
    }
};
