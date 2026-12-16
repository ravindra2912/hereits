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
        if (!Schema::hasTable('whatsapp_contacts')) {
            Schema::create('whatsapp_contacts', function (Blueprint $table) {
                $table->id();
                $table->string('wa_id', 32)->unique();
                $table->string('last_message_id', 191)->nullable();
                $table->dateTime('last_inbound_message_at')->nullable()->comment('Stored in UTC');
                $table->dateTime('window_expires_at')->nullable()->comment('Stored in UTC (last_inbound_message_at + 24 hours)');
                $table->timestamps();

                $table->index('window_expires_at', 'whatsapp_contacts_expires_idx');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('whatsapp_contacts');
    }
};
