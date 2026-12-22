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
        if (Schema::hasTable('business_inquiries') && !Schema::hasColumn('business_inquiries', 'is_whatsapp_alert')) {
            Schema::table('business_inquiries', function (Blueprint $table) {
                $table->boolean('is_whatsapp_alert')->default(false)->after('credit_deducted_id');
            });
        }

        if (Schema::hasTable('orders') && !Schema::hasColumn('orders', 'is_whatsapp_alert')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->boolean('is_whatsapp_alert')->default(false)->after('order_status');
            });
        }

        if (Schema::hasTable('appointment_bookings') && !Schema::hasColumn('appointment_bookings', 'is_whatsapp_alert')) {
            Schema::table('appointment_bookings', function (Blueprint $table) {
                $table->boolean('is_whatsapp_alert')->default(false)->after('status');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('business_inquiries') && Schema::hasColumn('business_inquiries', 'is_whatsapp_alert')) {
            Schema::table('business_inquiries', function (Blueprint $table) {
                $table->dropColumn('is_whatsapp_alert');
            });
        }

        if (Schema::hasTable('orders') && Schema::hasColumn('orders', 'is_whatsapp_alert')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->dropColumn('is_whatsapp_alert');
            });
        }

        if (Schema::hasTable('appointment_bookings') && Schema::hasColumn('appointment_bookings', 'is_whatsapp_alert')) {
            Schema::table('appointment_bookings', function (Blueprint $table) {
                $table->dropColumn('is_whatsapp_alert');
            });
        }
    }
};
