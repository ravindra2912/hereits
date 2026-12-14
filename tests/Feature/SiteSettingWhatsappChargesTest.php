<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\SiteSetting;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SiteSettingWhatsappChargesTest extends TestCase
{
    use DatabaseTransactions;

    private function createAdmin(): Admin
    {
        return Admin::create([
            'first_name' => 'Admin',
            'last_name' => 'Tester',
            'email' => 'admin_ss_' . uniqid() . '@example.com',
            'contact' => '97' . rand(10000000, 99999999),
            'password' => bcrypt('password'),
            'role' => 'admin',
        ]);
    }

    public function test_site_settings_table_has_whatsapp_message_charge_columns(): void
    {
        $this->assertTrue(Schema::hasColumn('site_settings', 'whatsapp_message_charge_for_per_order'));
        $this->assertTrue(Schema::hasColumn('site_settings', 'whatsapp_message_charge_for_per_appointment'));
        $this->assertTrue(Schema::hasColumn('site_settings', 'whatsapp_message_charge_for_per_inquiry'));
    }

    public function test_admin_can_view_and_update_whatsapp_message_charges(): void
    {
        $admin = $this->createAdmin();

        $indexResponse = $this->actingAs($admin, 'admin')
            ->get(route('admin.site-setting.index'));

        $indexResponse->assertStatus(200)
            ->assertSee('name="whatsapp_message_charge_for_per_order"', false)
            ->assertSee('name="whatsapp_message_charge_for_per_appointment"', false)
            ->assertSee('name="whatsapp_message_charge_for_per_inquiry"', false);

        $existing = SiteSetting::first();
        $gateway = $existing->payment_gateway ?? config('const.payment_gateway')[0];

        $updateResponse = $this->actingAs($admin, 'admin')
            ->postJson(route('admin.site-setting.update'), [
                'per_credit_price' => 2.50,
                'free_credit' => 25,
                'charge_place_order_on_website' => 0.25,
                'charge_place_order_on_pos' => 0.15,
                'draw_credit_per_scratch' => 2,
                'charge_per_quotation' => 0.50,
                'whatsapp_message_charge_for_per_order' => 1.25,
                'whatsapp_message_charge_for_per_appointment' => 0.75,
                'whatsapp_message_charge_for_per_inquiry' => 0.50,
                'payment_gateway' => $gateway,
            ]);

        $updateResponse->assertStatus(200)->assertJson(['success' => true]);

        $this->assertDatabaseHas('site_settings', [
            'whatsapp_message_charge_for_per_order' => 1.25,
            'whatsapp_message_charge_for_per_appointment' => 0.75,
            'whatsapp_message_charge_for_per_inquiry' => 0.50,
        ]);

        Cache::forget('site_setting');
        $cached = getSiteSetting();
        $this->assertEquals(1.25, (float) $cached->whatsapp_message_charge_for_per_order);
        $this->assertEquals(0.75, (float) $cached->whatsapp_message_charge_for_per_appointment);
        $this->assertEquals(0.50, (float) $cached->whatsapp_message_charge_for_per_inquiry);
    }

    public function test_negative_whatsapp_message_charges_fail_validation(): void
    {
        $admin = $this->createAdmin();
        $gateway = config('const.payment_gateway')[0];

        $response = $this->actingAs($admin, 'admin')
            ->postJson(route('admin.site-setting.update'), [
                'per_credit_price' => 1,
                'free_credit' => 30,
                'charge_place_order_on_website' => 0.10,
                'charge_place_order_on_pos' => 0.05,
                'draw_credit_per_scratch' => 1,
                'charge_per_quotation' => 0.10,
                'whatsapp_message_charge_for_per_order' => -1,
                'whatsapp_message_charge_for_per_appointment' => -0.5,
                'whatsapp_message_charge_for_per_inquiry' => -2,
                'payment_gateway' => $gateway,
            ]);

        $response->assertStatus(200)->assertJson(['success' => false]);
    }
}
