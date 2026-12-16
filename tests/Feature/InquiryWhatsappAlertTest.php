<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessCategory;
use App\Models\BusinessSetting;
use App\Models\CreditHistory;
use App\Models\Product;
use App\Models\SiteSetting;
use App\Models\User;
use App\Services\WhatsAppService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Mockery;
use Tests\TestCase;

class InquiryWhatsappAlertTest extends TestCase
{
    use DatabaseTransactions;

    private function createSetup(bool $alertEnabled, float $creditBalance, float $whatsappCharge): array
    {
        $category = new BusinessCategory();
        $category->forceFill([
            'name' => 'WA Inquiry Cat ' . uniqid(),
            'slug' => 'wa-inquiry-cat-' . uniqid(),
            'status' => 'active',
        ])->save();

        $owner = User::create([
            'first_name' => 'Store',
            'last_name' => 'Owner',
            'email' => 'owner_wi_' . uniqid() . '@example.com',
            'contact' => '98' . rand(10000000, 99999999),
            'password' => bcrypt('password'),
            'role' => 'Business',
            'is_contact_verify' => true,
            'status' => 'active',
        ]);

        $business = new Business();
        $business->forceFill([
            'name' => 'WA Inquiry Store',
            'slug' => 'wa-inquiry-store-' . uniqid(),
            'owner_id' => $owner->id,
            'business_type' => 'Product',
            'business_category_id' => $category->id,
            'city_id' => 1,
            'state_id' => 1,
            'address' => '123 Market Road',
            'area' => 'Central',
            'pincode' => '395001',
            'contact' => '9911223344',
            'is_contact_verify' => true,
            'status' => 'active',
        ])->save();

        $setting = BusinessSetting::create([
            'business_id' => $business->id,
            'credit' => $creditBalance,
            'is_ecommerce_system' => true,
            'inquiry_whatsapp_alert' => $alertEnabled,
        ]);

        $siteSetting = SiteSetting::first() ?? new SiteSetting();
        $siteSetting->whatsapp_message_charge_for_per_inquiry = $whatsappCharge;
        $siteSetting->save();
        Cache::forget('site_setting');

        $customer = User::create([
            'first_name' => 'Buyer',
            'last_name' => 'User',
            'email' => 'buyer_wi_' . uniqid() . '@example.com',
            'contact' => '98' . rand(10000000, 99999999),
            'password' => bcrypt('password'),
            'role' => 'User',
            'is_contact_verify' => true,
            'status' => 'active',
        ]);

        $product = Product::create([
            'business_id' => $business->id,
            'name' => 'Premium Camera',
            'slug' => 'premium-camera-' . uniqid(),
            'sell_price' => 1500.00,
            'price_type' => 'FixPrice',
            'quantity' => 5,
            'status' => 'active',
        ]);

        return compact('owner', 'business', 'setting', 'customer', 'product');
    }

    public function test_enabled_inquiry_whatsapp_alert_sends_whatsapp_and_deducts_charge(): void
    {
        $setup = $this->createSetup(alertEnabled: true, creditBalance: 10.00, whatsappCharge: 0.75);
        $business = $setup['business'];
        $customer = $setup['customer'];
        $product = $setup['product'];

        $mockWhatsApp = Mockery::mock(WhatsAppService::class);
        $mockWhatsApp->shouldReceive('isWhatsAppWindowOpen')
            ->once()
            ->with($business->contact)
            ->andReturn(true);
        $mockWhatsApp->shouldReceive('sendTextMessage')
            ->once()
            ->withArgs(function (string $phone, string $message) use ($business) {
                $this->assertSame($business->contact, $phone);
                $this->assertStringContainsString('📩 *New Product Inquiry (#', $message);
                $this->assertStringContainsString("🏪 *Business:* {$business->name}", $message);
                $this->assertStringContainsString('👤 *Customer:* ', $message);
                $this->assertStringContainsString('📞 *Contact:* ', $message);
                $this->assertStringContainsString('🛍️ *Items:* Premium Camera', $message);
                $this->assertStringContainsString('📌 *Subject:* Bulk quote', $message);
                $this->assertStringContainsString('💬 *Message:* Please share price for 10 units', $message);
                $this->assertStringContainsString("🔗 *Manage Inquiry:*\n" . route('business.inquiries.index'), $message);
                $this->assertStringEndsWith('_Powered by Hereits_', $message);
                // Must keep customer contact masked before inquiry acceptance
                $this->assertStringNotContainsString('9876543210', $message);
                $this->assertStringContainsString('******3210', $message);
                return true;
            })
            ->andReturn(['success' => true, 'message' => 'Sent']);
        $mockWhatsApp->shouldNotReceive('sendTemplate');
        $this->app->instance(WhatsAppService::class, $mockWhatsApp);

        $response = $this->actingAs($customer, 'web')
            ->postJson(route('business.inquiry.store', $business->slug), [
                'name' => 'Alice Wonder',
                'contact' => '9876543210',
                'email' => 'alice@example.com',
                'subject' => 'Bulk quote',
                'message' => 'Please share price for 10 units',
                'inquiry_type' => 'product',
                'source_id' => $product->id,
            ]);

        $response->assertStatus(200)->assertJson(['status' => 'success']);
        $inquiryId = $response->json('inquiry_id');

        $this->assertDatabaseHas('business_settings', [
            'business_id' => $business->id,
            'credit' => 9.25,
        ]);

        $this->assertDatabaseHas('credit_histories', [
            'business_id' => $business->id,
            'transaction_type' => 'debit',
            'type' => 'inquiry',
            'amount' => 0.75,
            'balance_after' => 9.25,
            'reference_id' => (string) $inquiryId,
        ]);
    }

    public function test_disabled_inquiry_whatsapp_alert_does_not_send_or_deduct_charge(): void
    {
        $setup = $this->createSetup(alertEnabled: false, creditBalance: 10.00, whatsappCharge: 0.75);
        $business = $setup['business'];
        $customer = $setup['customer'];

        $mockWhatsApp = Mockery::mock(WhatsAppService::class);
        $mockWhatsApp->shouldNotReceive('isWhatsAppWindowOpen');
        $mockWhatsApp->shouldNotReceive('sendTextMessage');
        $mockWhatsApp->shouldNotReceive('sendTemplate');
        $this->app->instance(WhatsAppService::class, $mockWhatsApp);

        $response = $this->actingAs($customer, 'web')
            ->postJson(route('business.inquiry.store', $business->slug), [
                'name' => 'Bob Builder',
                'contact' => '9876543211',
                'message' => 'General question',
                'inquiry_type' => 'contact_us',
            ]);

        $response->assertStatus(200)->assertJson(['status' => 'success']);

        $this->assertDatabaseHas('business_settings', [
            'business_id' => $business->id,
            'credit' => 10.00,
        ]);
        $this->assertSame(0, CreditHistory::where('business_id', $business->id)->count());
    }

    public function test_failed_whatsapp_send_does_not_deduct_credit_or_fail_inquiry(): void
    {
        $setup = $this->createSetup(alertEnabled: true, creditBalance: 10.00, whatsappCharge: 0.75);
        $business = $setup['business'];
        $customer = $setup['customer'];

        $mockWhatsApp = Mockery::mock(WhatsAppService::class);
        $mockWhatsApp->shouldReceive('isWhatsAppWindowOpen')
            ->once()
            ->with($business->contact)
            ->andReturn(false);
        $mockWhatsApp->shouldNotReceive('sendTextMessage');
        $mockWhatsApp->shouldReceive('sendTemplate')
            ->once()
            ->andReturn(['success' => false, 'message' => 'API error']);
        $this->app->instance(WhatsAppService::class, $mockWhatsApp);

        $response = $this->actingAs($customer, 'web')
            ->postJson(route('business.inquiry.store', $business->slug), [
                'name' => 'Charlie',
                'contact' => '9876543212',
                'message' => 'Need help',
                'inquiry_type' => 'contact_us',
            ]);

        $response->assertStatus(200)->assertJson(['status' => 'success']);

        $this->assertDatabaseHas('business_settings', [
            'business_id' => $business->id,
            'credit' => 10.00,
        ]);
    }

    public function test_insufficient_credits_skips_whatsapp_without_failing_inquiry(): void
    {
        $setup = $this->createSetup(alertEnabled: true, creditBalance: 0.25, whatsappCharge: 0.75);
        $business = $setup['business'];
        $customer = $setup['customer'];

        $mockWhatsApp = Mockery::mock(WhatsAppService::class);
        $mockWhatsApp->shouldNotReceive('isWhatsAppWindowOpen');
        $mockWhatsApp->shouldNotReceive('sendTextMessage');
        $mockWhatsApp->shouldNotReceive('sendTemplate');
        $this->app->instance(WhatsAppService::class, $mockWhatsApp);

        $response = $this->actingAs($customer, 'web')
            ->postJson(route('business.inquiry.store', $business->slug), [
                'name' => 'Diana',
                'contact' => '9876543213',
                'message' => 'Hello',
                'inquiry_type' => 'contact_us',
            ]);

        $response->assertStatus(200)->assertJson(['status' => 'success']);

        $this->assertDatabaseHas('business_settings', [
            'business_id' => $business->id,
            'credit' => 0.25,
        ]);
    }

    public function test_closed_window_sends_template_matching_text_format_and_deducts_charge(): void
    {
        $this->assertNull(config('services.whatsapp.template_name'));
        $this->assertNull(config('services.whatsapp.inquiry_template_name'));

        $expectedTemplate = config('whatsappTemplate.inquiry_alert.name');
        $expectedLang = config('whatsappTemplate.inquiry_alert.language');

        $setup = $this->createSetup(alertEnabled: true, creditBalance: 10.00, whatsappCharge: 0.75);
        $business = $setup['business'];
        $customer = $setup['customer'];
        $product = $setup['product'];

        $mockWhatsApp = Mockery::mock(WhatsAppService::class);
        $mockWhatsApp->shouldReceive('isWhatsAppWindowOpen')
            ->once()
            ->with($business->contact)
            ->andReturn(false);
        $mockWhatsApp->shouldNotReceive('sendTextMessage');
        $mockWhatsApp->shouldReceive('sendTemplate')
            ->once()
            ->withArgs(function (string $phone, ?string $template, string $lang, array $components) use ($business, $expectedTemplate, $expectedLang) {
                $this->assertSame($business->contact, $phone);
                $this->assertSame($expectedTemplate, $template);
                $this->assertSame($expectedLang, $lang);
                $this->assertCount(1, $components);
                $this->assertSame('body', $components[0]['type']);

                $params = array_column($components[0]['parameters'], 'text');
                $this->assertCount(8, $params);
                $this->assertStringStartsWith('Product Inquiry (#', $params[0]);
                $this->assertSame($business->name, $params[1]);
                $this->assertStringNotContainsString('Alice Wonder', $params[2]);
                $this->assertStringContainsString('******3210', $params[3]);
                $this->assertStringNotContainsString('9876543210', $params[3]);
                $this->assertSame('Premium Camera', $params[4]);
                $this->assertSame('N/A', $params[5]);
                $this->assertSame('Need price list', $params[6]);
                $this->assertSame(route('business.inquiries.index'), $params[7]);

                $renderedTemplate = implode("\n", [
                    "📩 *New {$params[0]}*",
                    "🏪 *Business:* {$params[1]}",
                    '',
                    "👤 *Customer:* {$params[2]}",
                    "📞 *Contact:* {$params[3]}",
                    "🛍️ *Items:* {$params[4]}",
                    "📌 *Subject:* {$params[5]}",
                    "💬 *Message:* {$params[6]}",
                    '',
                    "🔗 *Manage Inquiry:*",
                    $params[7],
                    '',
                    '_Powered by Hereits_',
                ]);
                $this->assertStringContainsString("🛍️ *Items:* Premium Camera\n📌 *Subject:* N/A\n💬 *Message:* Need price list", $renderedTemplate);

                return true;
            })
            ->andReturn(['success' => true, 'message' => 'Sent']);
        $this->app->instance(WhatsAppService::class, $mockWhatsApp);

        $response = $this->actingAs($customer, 'web')
            ->postJson(route('business.inquiry.store', $business->slug), [
                'name' => 'Alice Wonder',
                'contact' => '9876543210',
                'email' => 'alice@example.com',
                'message' => "Need   price\nlist",
                'inquiry_type' => 'product',
                'source_id' => $product->id,
            ]);

        $response->assertStatus(200)->assertJson(['status' => 'success']);

        $this->assertDatabaseHas('business_settings', [
            'business_id' => $business->id,
            'credit' => 9.25,
        ]);
    }
}
