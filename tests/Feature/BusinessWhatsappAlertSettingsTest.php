<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessCategory;
use App\Models\BusinessSetting;
use App\Models\BusinessUser;
use App\Models\Role;
use App\Models\SiteSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class BusinessWhatsappAlertSettingsTest extends TestCase
{
    use DatabaseTransactions;

    private function createBusinessSetup(): array
    {
        $category = new BusinessCategory();
        $category->forceFill([
            'name' => 'WA Alert Cat ' . uniqid(),
            'slug' => 'wa-alert-cat-' . uniqid(),
            'status' => 'active',
        ])->save();

        $owner = User::create([
            'first_name' => 'Store',
            'last_name' => 'Owner',
            'email' => 'owner_wa_' . uniqid() . '@example.com',
            'contact' => '98' . rand(10000000, 99999999),
            'password' => bcrypt('password'),
            'role' => 'Business',
            'is_contact_verify' => true,
            'status' => 'active',
        ]);

        $business = new Business();
        $business->forceFill([
            'name' => 'WA Alert Store',
            'slug' => 'wa-alert-store-' . uniqid(),
            'owner_id' => $owner->id,
            'business_type' => 'Product',
            'business_category_id' => $category->id,
            'city_id' => 1,
            'state_id' => 1,
            'address' => '123 Test Ave',
            'area' => 'Central',
            'pincode' => '395001',
            'contact' => '99' . rand(10000000, 99999999),
            'is_contact_verify' => true,
            'status' => 'active',
        ])->save();

        $owner->business_id = $business->id;
        $owner->save();

        $setting = BusinessSetting::create([
            'business_id' => $business->id,
            'credit' => 50,
            'is_ecommerce_system' => true,
        ]);

        return [$owner, $business, $setting];
    }

    public function test_business_settings_table_has_whatsapp_alert_columns(): void
    {
        $this->assertTrue(Schema::hasColumn('business_settings', 'order_whatsapp_alert'));
        $this->assertTrue(Schema::hasColumn('business_settings', 'appointment_whatsapp_alert'));
        $this->assertTrue(Schema::hasColumn('business_settings', 'inquiry_whatsapp_alert'));
    }

    public function test_business_owner_can_view_whatsapp_alert_tab_with_prices_info_and_switches(): void
    {
        [$owner] = $this->createBusinessSetup();

        $siteSetting = SiteSetting::first() ?? new SiteSetting();
        $siteSetting->per_credit_price = 2;
        $siteSetting->whatsapp_message_charge_for_per_order = 1.50;
        $siteSetting->whatsapp_message_charge_for_per_appointment = 0.75;
        $siteSetting->whatsapp_message_charge_for_per_inquiry = 0.25;
        $siteSetting->save();
        Cache::forget('site_setting');

        $response = $this->actingAs($owner)
            ->get(route('business.setting.business.whatsapp_alert'));

        $response->assertStatus(200)
            ->assertSee('WhatsApp Alert')
            ->assertSee('Order WhatsApp Alert')
            ->assertSee('Appointment WhatsApp Alert')
            ->assertSee('Inquiry WhatsApp Alert')
            ->assertSee('1.50 Credits / msg')
            ->assertSee('0.75 Credits / msg')
            ->assertSee('0.25 Credits / msg')
            ->assertDontSee('₹')
            ->assertSee('name="order_whatsapp_alert"', false)
            ->assertSee('name="appointment_whatsapp_alert"', false)
            ->assertSee('name="inquiry_whatsapp_alert"', false);
    }

    public function test_business_owner_can_toggle_and_save_whatsapp_alert_settings(): void
    {
        [$owner, $business] = $this->createBusinessSetup();

        $enableResponse = $this->actingAs($owner)
            ->postJson(route('business.setting.business.whatsapp_alert.update'), [
                'order_whatsapp_alert' => '1',
                'appointment_whatsapp_alert' => '1',
                'inquiry_whatsapp_alert' => '1',
            ]);

        $enableResponse->assertStatus(200)->assertJson(['success' => true]);

        $this->assertDatabaseHas('business_settings', [
            'business_id' => $business->id,
            'order_whatsapp_alert' => 1,
            'appointment_whatsapp_alert' => 1,
            'inquiry_whatsapp_alert' => 1,
        ]);

        $settingsObj = getBusinessSettings($business->id, true);
        $this->assertTrue($settingsObj->order_whatsapp_alert);
        $this->assertTrue($settingsObj->appointment_whatsapp_alert);
        $this->assertTrue($settingsObj->inquiry_whatsapp_alert);

        // Disable two switches and keep one enabled
        $partialResponse = $this->actingAs($owner)
            ->postJson(route('business.setting.business.whatsapp_alert.update'), [
                'order_whatsapp_alert' => '1',
            ]);

        $partialResponse->assertStatus(200)->assertJson(['success' => true]);

        $this->assertDatabaseHas('business_settings', [
            'business_id' => $business->id,
            'order_whatsapp_alert' => 1,
            'appointment_whatsapp_alert' => 0,
            'inquiry_whatsapp_alert' => 0,
        ]);
    }

    public function test_staff_user_cannot_access_owner_only_whatsapp_alert_settings(): void
    {
        [$owner, $business] = $this->createBusinessSetup();

        $role = Role::create([
            'business_id' => $business->id,
            'name' => 'Staff Manager',
            'permissions' => [
                'business_access' => true,
                'business_permission' => [],
            ],
        ]);

        $staff = User::create([
            'first_name' => 'Staff',
            'last_name' => 'Member',
            'email' => 'staff_wa_' . uniqid() . '@example.com',
            'contact' => '97' . rand(10000000, 99999999),
            'password' => bcrypt('password'),
            'role' => 'User',
            'business_id' => $business->id,
            'is_contact_verify' => true,
            'status' => 'active',
        ]);

        BusinessUser::create([
            'business_id' => $business->id,
            'user_id' => $staff->id,
            'role_id' => $role->id,
        ]);

        $this->actingAs($staff)
            ->get(route('business.setting.business.whatsapp_alert'))
            ->assertStatus(403);
    }
}
