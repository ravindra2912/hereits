<?php

namespace Tests\Feature;

use App\Jobs\SendFirebaseNotificationJob;
use App\Models\AppointmentBooking;
use App\Models\Business;
use App\Models\BusinessCategory;
use App\Models\BusinessSetting;
use App\Models\CreditHistory;
use App\Models\Expert;
use App\Models\Order;
use App\Models\SiteSetting;
use App\Models\User;
use App\Services\WhatsAppService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Mockery;
use Tests\TestCase;

class OrderAppointmentWhatsappAlertTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake([SendFirebaseNotificationJob::class]);
    }

    private function createTenantSetup(array $settingOverrides = [], array $siteCharges = []): array
    {
        $category = new BusinessCategory();
        $category->forceFill([
            'name' => 'WA Flow Cat ' . uniqid(),
            'slug' => 'wa-flow-cat-' . uniqid(),
            'status' => 'active',
        ])->save();

        $owner = User::create([
            'first_name' => 'Store',
            'last_name' => 'Owner',
            'email' => 'owner_wa_flow_' . uniqid() . '@example.com',
            'contact' => '98' . rand(10000000, 99999999),
            'password' => bcrypt('password'),
            'role' => 'Business',
            'is_contact_verify' => true,
            'status' => 'active',
        ]);

        $business = new Business();
        $business->forceFill([
            'name' => 'WA Flow Store',
            'slug' => 'wa-flow-store-' . uniqid(),
            'owner_id' => $owner->id,
            'business_type' => 'Product',
            'business_category_id' => $category->id,
            'city_id' => 1,
            'state_id' => 1,
            'address' => '123 Market Road',
            'area' => 'Central',
            'pincode' => '395001',
            'contact' => '9911002200',
            'is_contact_verify' => true,
            'status' => 'active',
        ])->save();

        $setting = BusinessSetting::create(array_merge([
            'business_id' => $business->id,
            'credit' => 20.00,
            'is_ecommerce_system' => true,
            'is_appointment_system' => true,
            'order_whatsapp_alert' => false,
            'appointment_whatsapp_alert' => false,
        ], $settingOverrides));

        $siteSetting = SiteSetting::first() ?? new SiteSetting();
        $siteSetting->whatsapp_message_charge_for_per_order = $siteCharges['order'] ?? 1.50;
        $siteSetting->whatsapp_message_charge_for_per_appointment = $siteCharges['appointment'] ?? 2.00;
        $siteSetting->save();
        Cache::forget('site_setting');

        $customer = User::create([
            'first_name' => 'Buyer',
            'last_name' => 'One',
            'email' => 'cust_wa_flow_' . uniqid() . '@example.com',
            'contact' => '9876543210',
            'password' => bcrypt('password'),
            'role' => 'User',
            'is_contact_verify' => true,
            'status' => 'active',
        ]);

        $expertUser = User::create([
            'first_name' => 'Dr',
            'last_name' => 'Expert',
            'email' => 'expert_wa_flow_' . uniqid() . '@example.com',
            'contact' => '9765432109',
            'password' => bcrypt('password'),
            'role' => 'Business',
            'is_contact_verify' => true,
            'status' => 'active',
        ]);

        $expert = new Expert();
        $expert->forceFill([
            'business_id' => $business->id,
            'user_id' => $expertUser->id,
            'title' => 'Senior Specialist',
            'slug' => 'dr-expert-' . uniqid(),
            'is_appointment_book_with_time_slot' => true,
            'status' => 'active',
        ])->save();

        return compact('owner', 'business', 'setting', 'customer', 'expert');
    }

    public function test_order_create_sends_both_sides_deducts_once_and_status_change_checks_only_order_flag(): void
    {
        $setup = $this->createTenantSetup(
            ['order_whatsapp_alert' => true, 'credit' => 10.00],
            ['order' => 1.50]
        );
        $business = $setup['business'];
        $setting = $setup['setting'];
        $customer = $setup['customer'];

        $mockWhatsApp = Mockery::mock(WhatsAppService::class);
        // 1st call pair: Order Created (Business = open window CTA, Customer = closed window template)
        $mockWhatsApp->shouldReceive('isWhatsAppWindowOpen')
            ->once()
            ->with($business->contact)
            ->andReturn(true);
        $mockWhatsApp->shouldReceive('sendInteractiveCtaUrl')
            ->once()
            ->withArgs(function (string $phone, string $body, string $btn, string $url, ?string $footer) use ($business) {
                return $phone === $business->contact
                    && str_contains($body, 'New Order Received')
                    && $btn === 'View Order'
                    && str_contains($url, 'order_id=')
                    && $footer === 'Powered by Hereits';
            })
            ->andReturn(['success' => true, 'message' => 'Sent']);

        $mockWhatsApp->shouldReceive('isWhatsAppWindowOpen')
            ->once()
            ->with($customer->contact)
            ->andReturn(false);
        $mockWhatsApp->shouldReceive('sendTemplate')
            ->once()
            ->withArgs(function (string $phone, ?string $tpl, string $lang, array $components) use ($customer) {
                $params = array_column($components[0]['parameters'], 'text');
                return $phone === $customer->contact
                    && $tpl === config('whatsappTemplate.order_customer_alert.name')
                    && $lang === config('whatsappTemplate.order_customer_alert.language')
                    && str_contains($params[0], 'Order Placed Successfully');
            })
            ->andReturn(['success' => true, 'message' => 'Sent']);

        // 2nd call pair: Order Status Updated (after disabling setting & zeroing credit!)
        $mockWhatsApp->shouldReceive('isWhatsAppWindowOpen')
            ->once()
            ->with($business->contact)
            ->andReturn(false);
        $mockWhatsApp->shouldReceive('sendTemplate')
            ->once()
            ->withArgs(function (string $phone, ?string $tpl, string $lang, array $components) use ($business) {
                $params = array_column($components[0]['parameters'], 'text');
                return $phone === $business->contact
                    && $tpl === config('whatsappTemplate.order_business_alert.name')
                    && str_contains($params[0], 'Order Status Updated')
                    && $params[6] === 'Confirmed';
            })
            ->andReturn(['success' => true, 'message' => 'Sent']);

        $mockWhatsApp->shouldReceive('isWhatsAppWindowOpen')
            ->once()
            ->with($customer->contact)
            ->andReturn(true);
        $mockWhatsApp->shouldReceive('sendInteractiveCtaUrl')
            ->once()
            ->withArgs(function (string $phone, string $body, string $btn) use ($customer) {
                return $phone === $customer->contact
                    && str_contains($body, 'Order Status Updated')
                    && str_contains($body, 'Confirmed')
                    && $btn === 'View Order';
            })
            ->andReturn(['success' => true, 'message' => 'Sent']);

        $this->app->instance(WhatsAppService::class, $mockWhatsApp);

        $order = Order::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'invoice_number' => 'INV-WA-101',
            'order_source' => 'web',
            'order_type' => 'delivery',
            'customer_name' => 'Buyer One',
            'customer_contact' => $customer->contact,
            'total' => 500.00,
            'payment_status' => 'pending',
            'order_status' => 'pending',
        ]);

        // Flag stored on orders table & credit deducted ONCE
        $this->assertTrue((bool) $order->is_whatsapp_alert);
        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'is_whatsapp_alert' => 1,
        ]);
        $this->assertDatabaseHas('business_settings', [
            'business_id' => $business->id,
            'credit' => 8.50,
        ]);
        $this->assertSame(
            1,
            CreditHistory::where('business_id', $business->id)
                ->where('type', 'order')
                ->where('reference_id', (string) $order->id)
                ->count()
        );

        // Turn OFF setting and set credit to 0 -> status update MUST still send using only orders.is_whatsapp_alert, with NO deduction
        $setting->update(['order_whatsapp_alert' => false, 'credit' => 0.00]);

        $order->update(['order_status' => 'confirmed']);

        $this->assertDatabaseHas('business_settings', [
            'business_id' => $business->id,
            'credit' => 0.00,
        ]);
        $this->assertSame(
            1,
            CreditHistory::where('business_id', $business->id)
                ->where('type', 'order')
                ->where('reference_id', (string) $order->id)
                ->count()
        );
    }

    public function test_order_without_is_whatsapp_alert_does_not_send_on_status_change(): void
    {
        $setup = $this->createTenantSetup(
            ['order_whatsapp_alert' => false, 'credit' => 10.00],
            ['order' => 1.50]
        );
        $business = $setup['business'];
        $setting = $setup['setting'];
        $customer = $setup['customer'];

        $mockWhatsApp = Mockery::mock(WhatsAppService::class);
        $mockWhatsApp->shouldNotReceive('isWhatsAppWindowOpen');
        $mockWhatsApp->shouldNotReceive('sendInteractiveCtaUrl');
        $mockWhatsApp->shouldNotReceive('sendTemplate');
        $this->app->instance(WhatsAppService::class, $mockWhatsApp);

        $order = Order::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'invoice_number' => 'INV-WA-102',
            'order_source' => 'web',
            'order_type' => 'delivery',
            'customer_name' => 'Buyer One',
            'customer_contact' => $customer->contact,
            'total' => 300.00,
            'payment_status' => 'pending',
            'order_status' => 'pending',
        ]);

        $this->assertFalse((bool) $order->is_whatsapp_alert);

        // Even if business enables alert later, this order has is_whatsapp_alert = false -> no alert on update
        $setting->update(['order_whatsapp_alert' => true]);
        $order->update(['order_status' => 'confirmed']);

        $this->assertDatabaseHas('business_settings', [
            'business_id' => $business->id,
            'credit' => 10.00,
        ]);
    }

    public function test_appointment_create_sends_both_sides_deducts_once_and_status_change_checks_only_appointment_flag(): void
    {
        $setup = $this->createTenantSetup(
            ['appointment_whatsapp_alert' => true, 'credit' => 15.00],
            ['appointment' => 2.00]
        );
        $business = $setup['business'];
        $setting = $setup['setting'];
        $customer = $setup['customer'];
        $expert = $setup['expert'];

        $mockWhatsApp = Mockery::mock(WhatsAppService::class);
        // Create: Business + Customer
        $mockWhatsApp->shouldReceive('isWhatsAppWindowOpen')
            ->times(4)
            ->andReturn(true, false, false, true);

        $mockWhatsApp->shouldReceive('sendInteractiveCtaUrl')
            ->once()
            ->withArgs(function (string $phone, string $body, string $btn) use ($business) {
                return $phone === $business->contact
                    && str_contains($body, 'New Appointment Booking')
                    && $btn === 'View Booking';
            })
            ->andReturn(['success' => true, 'message' => 'Sent']);

        $mockWhatsApp->shouldReceive('sendTemplate')
            ->once()
            ->withArgs(function (string $phone, ?string $tpl, string $lang, array $components) use ($customer) {
                $params = array_column($components[0]['parameters'], 'text');
                return $phone === $customer->contact
                    && $tpl === config('whatsappTemplate.appointment_customer_alert.name')
                    && str_contains($params[0], 'Appointment Booked');
            })
            ->andReturn(['success' => true, 'message' => 'Sent']);

        // Status Update: Business + Customer
        $mockWhatsApp->shouldReceive('sendTemplate')
            ->once()
            ->withArgs(function (string $phone, ?string $tpl, string $lang, array $components) use ($business) {
                $params = array_column($components[0]['parameters'], 'text');
                return $phone === $business->contact
                    && $tpl === config('whatsappTemplate.appointment_business_alert.name')
                    && str_contains($params[0], 'Appointment Status Updated')
                    && $params[6] === 'Confirmed';
            })
            ->andReturn(['success' => true, 'message' => 'Sent']);

        $mockWhatsApp->shouldReceive('sendInteractiveCtaUrl')
            ->once()
            ->withArgs(function (string $phone, string $body, string $btn) use ($customer) {
                return $phone === $customer->contact
                    && str_contains($body, 'Appointment Status Updated')
                    && str_contains($body, 'Confirmed')
                    && $btn === 'View Booking';
            })
            ->andReturn(['success' => true, 'message' => 'Sent']);

        $this->app->instance(WhatsAppService::class, $mockWhatsApp);

        $appointment = new AppointmentBooking();
        $appointment->forceFill([
            'token_number' => 101,
            'business_id' => $business->id,
            'expert_id' => $expert->id,
            'user_id' => $customer->id,
            'user_name' => 'Buyer One',
            'user_contact' => $customer->contact,
            'booking_date' => '2026-12-22',
            'slot_start_time' => '2026-12-22 10:30:00',
            'status' => 'pending',
        ])->save();

        $this->assertTrue((bool) $appointment->is_whatsapp_alert);
        $this->assertDatabaseHas('appointment_bookings', [
            'id' => $appointment->id,
            'is_whatsapp_alert' => 1,
        ]);
        $this->assertDatabaseHas('business_settings', [
            'business_id' => $business->id,
            'credit' => 13.00,
        ]);
        $this->assertSame(
            1,
            CreditHistory::where('business_id', $business->id)
                ->where('type', 'appointment')
                ->where('reference_id', (string) $appointment->id)
                ->count()
        );

        // Disable setting & zero balance -> status update still sends using only appointment_bookings.is_whatsapp_alert
        $setting->update(['appointment_whatsapp_alert' => false, 'credit' => 0.00]);

        $appointment->status = 'confirmed';
        $appointment->save();

        $this->assertDatabaseHas('business_settings', [
            'business_id' => $business->id,
            'credit' => 0.00,
        ]);
        $this->assertSame(
            1,
            CreditHistory::where('business_id', $business->id)
                ->where('type', 'appointment')
                ->where('reference_id', (string) $appointment->id)
                ->count()
        );
    }

    public function test_insufficient_credits_prevents_order_and_appointment_whatsapp_alerts_without_failing_creation(): void
    {
        $setup = $this->createTenantSetup(
            ['order_whatsapp_alert' => true, 'appointment_whatsapp_alert' => true, 'credit' => 0.50],
            ['order' => 1.50, 'appointment' => 2.00]
        );
        $business = $setup['business'];
        $customer = $setup['customer'];
        $expert = $setup['expert'];

        $mockWhatsApp = Mockery::mock(WhatsAppService::class);
        $mockWhatsApp->shouldNotReceive('isWhatsAppWindowOpen');
        $mockWhatsApp->shouldNotReceive('sendInteractiveCtaUrl');
        $mockWhatsApp->shouldNotReceive('sendTemplate');
        $this->app->instance(WhatsAppService::class, $mockWhatsApp);

        $order = Order::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'invoice_number' => 'INV-WA-LOW',
            'order_source' => 'web',
            'order_type' => 'delivery',
            'customer_name' => 'Buyer One',
            'customer_contact' => $customer->contact,
            'total' => 200.00,
            'payment_status' => 'pending',
            'order_status' => 'pending',
        ]);

        $appointment = new AppointmentBooking();
        $appointment->forceFill([
            'token_number' => 102,
            'business_id' => $business->id,
            'expert_id' => $expert->id,
            'user_id' => $customer->id,
            'user_name' => 'Buyer One',
            'user_contact' => $customer->contact,
            'booking_date' => '2026-12-22',
            'status' => 'pending',
        ])->save();

        $this->assertFalse((bool) $order->is_whatsapp_alert);
        $this->assertFalse((bool) $appointment->is_whatsapp_alert);
        $this->assertDatabaseHas('business_settings', [
            'business_id' => $business->id,
            'credit' => 0.50,
        ]);
    }
}
