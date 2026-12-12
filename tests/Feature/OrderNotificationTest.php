<?php

namespace Tests\Feature;

use App\Jobs\SendFirebaseNotificationJob;
use App\Models\Business;
use App\Models\BusinessCategory;
use App\Models\BusinessSetting;
use App\Models\BusinessUser;
use App\Models\Notification;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Models\Role;
use App\Models\State;
use App\Models\User;
use App\Repositories\Eloquent\QuotationRepository;
use App\Services\BusinessTransactionService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

class OrderNotificationTest extends TestCase
{
    use DatabaseTransactions;

    private function createOrderTestSetup(): array
    {
        $category = new BusinessCategory();
        $category->forceFill([
            'name' => 'Order Test Cat ' . uniqid(),
            'slug' => 'order-test-cat-' . uniqid(),
            'status' => 'active',
        ])->save();

        $stateId = State::value('id') ?? 1;

        $owner = User::create([
            'first_name' => 'Store',
            'last_name' => 'Owner',
            'email' => 'owner_' . uniqid() . '@example.com',
            'contact' => '98' . rand(10000000, 99999999),
            'password' => bcrypt('password'),
            'role' => 'Business',
            'is_contact_verify' => true,
            'status' => 'active',
            'fcm_token' => 'owner_fcm_' . uniqid(),
        ]);

        $business = new Business();
        $business->forceFill([
            'name' => 'Order Notify Store',
            'slug' => 'order-notify-' . uniqid(),
            'owner_id' => $owner->id,
            'business_type' => 'Product',
            'business_category_id' => $category->id,
            'city_id' => 1,
            'state_id' => $stateId,
            'address' => '123 Commerce Road',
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
            'credit' => 100,
            'is_ecommerce_system' => true,
            'is_order_place_on_website' => true,
            'is_pos_access' => true,
            'accept_cash_on_delivery' => true,
            'accept_online_payments' => true,
        ]);

        $posManagerRole = Role::create([
            'business_id' => $business->id,
            'name' => 'POS Manager',
            'permissions' => [
                'pos_access' => true,
                'pos_permission' => [
                    'create_order' => '1',
                    'view_orders' => '1',
                    'view_all_orders' => '1',
                    'update_order' => '1',
                    'view_transactions' => '1',
                    'edit_transactions' => '1',
                    'pos_order_statuses' => ['all'],
                ],
                'business_access' => false,
                'business_permission' => [],
            ],
        ]);

        $posStaff = User::create([
            'first_name' => 'POS',
            'last_name' => 'Manager',
            'email' => 'pos_staff_' . uniqid() . '@example.com',
            'contact' => '97' . rand(10000000, 99999999),
            'password' => bcrypt('password'),
            'role' => 'User',
            'business_id' => $business->id,
            'is_contact_verify' => true,
            'status' => 'active',
            'fcm_token' => 'staff_fcm_' . uniqid(),
        ]);

        BusinessUser::create([
            'business_id' => $business->id,
            'user_id' => $posStaff->id,
            'role_id' => $posManagerRole->id,
        ]);

        $limitedRole = Role::create([
            'business_id' => $business->id,
            'name' => 'Limited POS Staff',
            'permissions' => [
                'pos_access' => true,
                'pos_permission' => [
                    'view_orders' => '1',
                    'pos_order_statuses' => ['confirmed'],
                ],
                'business_access' => false,
                'business_permission' => [],
            ],
        ]);

        $limitedStaff = User::create([
            'first_name' => 'Limited',
            'last_name' => 'Staff',
            'email' => 'limited_staff_' . uniqid() . '@example.com',
            'contact' => '96' . rand(10000000, 99999999),
            'password' => bcrypt('password'),
            'role' => 'User',
            'business_id' => $business->id,
            'is_contact_verify' => true,
            'status' => 'active',
        ]);

        BusinessUser::create([
            'business_id' => $business->id,
            'user_id' => $limitedStaff->id,
            'role_id' => $limitedRole->id,
        ]);

        $customer = User::create([
            'first_name' => 'Jane',
            'last_name' => 'Customer',
            'email' => 'customer_' . uniqid() . '@example.com',
            'contact' => '98' . rand(10000000, 99999999),
            'password' => bcrypt('password'),
            'role' => 'User',
            'is_contact_verify' => true,
            'status' => 'active',
            'fcm_token' => 'customer_fcm_' . uniqid(),
        ]);

        $product = Product::create([
            'business_id' => $business->id,
            'name' => 'Test Widget',
            'slug' => 'test-widget-' . uniqid(),
            'price' => 250.00,
            'sell_price' => 200.00,
            'price_type' => 'FixPrice',
            'quantity' => 50,
            'status' => 'active',
        ]);

        return compact('owner', 'business', 'setting', 'posStaff', 'limitedStaff', 'customer', 'product', 'stateId');
    }

    public function test_web_order_creation_notifies_customer_owner_and_eligible_pos_staff(): void
    {
        Bus::fake();
        $setup = $this->createOrderTestSetup();
        $owner = $setup['owner'];
        $business = $setup['business'];
        $posStaff = $setup['posStaff'];
        $limitedStaff = $setup['limitedStaff'];
        $customer = $setup['customer'];
        $product = $setup['product'];

        $cartCookie = json_encode([[
            'id' => $product->id,
            'name' => $product->name,
            'qty' => 2,
            'price' => 200,
        ]]);

        $_COOKIE['brandbatao_cart_' . $business->slug] = $cartCookie;
        try {
            $response = $this->actingAs($customer, 'web')
                ->withCookie('brandbatao_cart_' . $business->slug, $cartCookie)
                ->post(route('place-order', $business->slug), [
                    'customer_name' => 'Jane Customer',
                    'customer_contact' => $customer->contact,
                    'state' => $setup['stateId'],
                    'city' => 'Surat',
                    'pincode' => '395001',
                    'address' => '45 Main Street',
                    'payment_method' => 'cash',
                ]);
        } finally {
            unset($_COOKIE['brandbatao_cart_' . $business->slug]);
        }

        $response->assertRedirect();
        $response->assertSessionHasNoErrors();

        $order = Order::where('business_id', $business->id)->latest('id')->firstOrFail();

        // Customer notified
        $this->assertDatabaseHas('notifications', [
            'user_id' => $customer->id,
            'business_id' => $business->id,
            'type' => 'order_created',
            'title' => 'Order Placed Successfully',
        ]);

        // Business Owner notified
        $this->assertDatabaseHas('notifications', [
            'user_id' => $owner->id,
            'business_id' => $business->id,
            'type' => 'order_created',
            'title' => 'New Order Received',
        ]);

        // POS Manager (view_all_orders) notified
        $this->assertDatabaseHas('notifications', [
            'user_id' => $posStaff->id,
            'business_id' => $business->id,
            'type' => 'order_created',
            'title' => 'New Order Received',
        ]);

        // Limited staff without view_all_orders and not assigned is not notified
        $this->assertDatabaseMissing('notifications', [
            'user_id' => $limitedStaff->id,
            'business_id' => $business->id,
            'type' => 'order_created',
        ]);

        Bus::assertDispatched(SendFirebaseNotificationJob::class);
    }

    public function test_pos_sale_links_customer_and_notifies_all_sides_without_false_upi_alert(): void
    {
        Bus::fake();
        $setup = $this->createOrderTestSetup();
        $owner = $setup['owner'];
        $business = $setup['business'];
        $posStaff = $setup['posStaff'];
        $customer = $setup['customer'];
        $product = $setup['product'];

        $response = $this->actingAs($posStaff, 'pos')
            ->withSession([
                'pos_business_id' => $business->id,
                'pos_permissions' => ['all_access' => true],
            ])
            ->postJson(route('pos.sale.store'), [
                'customer_name' => 'Jane Customer',
                'customer_contact' => $customer->contact,
                'order_type' => 'in_store',
                'payment_status' => 'paid',
                'payment_method' => 'cash',
                'cart' => [[
                    'id' => $product->id,
                    'name' => $product->name,
                    'qty' => 1,
                    'price' => 200,
                ]],
            ]);

        $response->assertStatus(200)->assertJson(['success' => true]);

        $orderId = $response->json('order_id');
        $this->assertDatabaseHas('orders', [
            'id' => $orderId,
            'customer_id' => $customer->id,
        ]);

        // Customer notified
        $this->assertDatabaseHas('notifications', [
            'user_id' => $customer->id,
            'business_id' => $business->id,
            'type' => 'order_created',
        ]);

        // Business Owner notified
        $this->assertDatabaseHas('notifications', [
            'user_id' => $owner->id,
            'business_id' => $business->id,
            'type' => 'order_created',
        ]);

        // POS Staff creator should not get self-notification
        $this->assertDatabaseMissing('notifications', [
            'user_id' => $posStaff->id,
            'business_id' => $business->id,
            'type' => 'order_created',
        ]);

        // Paid cash POS sale must not fire pending UPI notification
        $this->assertDatabaseMissing('notifications', [
            'business_id' => $business->id,
            'type' => 'order_payment_submitted',
        ]);
    }

    public function test_business_owner_order_status_change_notifies_customer_and_pos_staff(): void
    {
        Bus::fake();
        $setup = $this->createOrderTestSetup();
        $owner = $setup['owner'];
        $business = $setup['business'];
        $posStaff = $setup['posStaff'];
        $customer = $setup['customer'];

        $order = Order::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'invoice_number' => 'INV-STATUS-1',
            'order_source' => 'web',
            'order_type' => 'delivery',
            'customer_name' => $customer->first_name,
            'customer_contact' => $customer->contact,
            'subtotal' => 200,
            'total' => 200,
            'payment_status' => 'pending',
            'order_status' => 'pending',
        ]);

        Notification::query()->delete();

        $response = $this->actingAs($owner, 'web')
            ->postJson(route('business.order.update-status', $order->id), [
                'order_status' => 'confirmed',
                'payment_status' => 'pending',
                'remark' => 'Accepted by store',
            ]);

        $response->assertStatus(200)->assertJson(['success' => true]);

        $this->assertDatabaseHas('notifications', [
            'user_id' => $customer->id,
            'business_id' => $business->id,
            'type' => 'order_status_updated',
            'title' => 'Order Confirmed',
        ]);

        $this->assertDatabaseHas('notifications', [
            'user_id' => $posStaff->id,
            'business_id' => $business->id,
            'type' => 'order_status_updated',
            'title' => 'Order Status Updated',
        ]);

        // Owner should not receive self-notification for their own update
        $this->assertDatabaseMissing('notifications', [
            'user_id' => $owner->id,
            'type' => 'order_status_updated',
        ]);
    }

    public function test_pos_staff_status_change_notifies_customer_and_business_owner(): void
    {
        Bus::fake();
        $setup = $this->createOrderTestSetup();
        $owner = $setup['owner'];
        $business = $setup['business'];
        $posStaff = $setup['posStaff'];
        $customer = $setup['customer'];

        $order = Order::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'invoice_number' => 'INV-POS-STAT-1',
            'order_source' => 'web',
            'order_type' => 'delivery',
            'customer_name' => $customer->first_name,
            'customer_contact' => $customer->contact,
            'subtotal' => 300,
            'total' => 300,
            'payment_status' => 'paid',
            'order_status' => 'confirmed',
        ]);

        Notification::query()->delete();

        $response = $this->actingAs($posStaff, 'pos')
            ->withSession([
                'pos_business_id' => $business->id,
                'pos_permissions' => ['all_access' => true],
            ])
            ->postJson(route('pos.order.update-status', $order->id), [
                'status' => 'ready_to_deliver',
            ]);

        $response->assertStatus(200)->assertJson(['success' => true]);

        $this->assertDatabaseHas('notifications', [
            'user_id' => $customer->id,
            'business_id' => $business->id,
            'type' => 'order_status_updated',
            'title' => 'Order Ready for Delivery',
        ]);

        $this->assertDatabaseHas('notifications', [
            'user_id' => $owner->id,
            'business_id' => $business->id,
            'type' => 'order_status_updated',
            'title' => 'Order Status Updated',
        ]);

        $this->assertDatabaseMissing('notifications', [
            'user_id' => $posStaff->id,
            'type' => 'order_status_updated',
        ]);
    }

    public function test_manual_upi_submission_and_payment_confirmation_notify_all_sides(): void
    {
        Bus::fake();
        $setup = $this->createOrderTestSetup();
        $owner = $setup['owner'];
        $business = $setup['business'];
        $posStaff = $setup['posStaff'];
        $customer = $setup['customer'];

        $order = Order::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'invoice_number' => 'INV-PAY-1',
            'order_source' => 'web',
            'order_type' => 'delivery',
            'customer_name' => $customer->first_name,
            'customer_contact' => $customer->contact,
            'subtotal' => 450,
            'total' => 450,
            'payment_status' => 'pending',
            'order_status' => 'pending',
        ]);

        Notification::query()->delete();

        $transactionService = app(BusinessTransactionService::class);
        $this->actingAs($customer, 'web');
        $transactionService->recordManualUpiPayment($business->id, $order, 'UTR' . uniqid(), null);

        $this->assertDatabaseHas('notifications', [
            'user_id' => $customer->id,
            'type' => 'order_payment_submitted',
            'title' => 'Payment Details Submitted',
        ]);

        $this->assertDatabaseHas('notifications', [
            'user_id' => $owner->id,
            'type' => 'order_payment_submitted',
            'title' => 'Payment Verification Pending',
        ]);

        $this->assertDatabaseHas('notifications', [
            'user_id' => $posStaff->id,
            'type' => 'order_payment_submitted',
            'title' => 'Payment Verification Pending',
        ]);

        Notification::query()->delete();

        // Now POS staff marks payment paid via order status/payment update
        $this->actingAs($posStaff, 'pos');
        $order->update(['payment_status' => 'paid']);

        $this->assertDatabaseHas('notifications', [
            'user_id' => $customer->id,
            'type' => 'order_payment_updated',
            'title' => 'Payment Confirmed',
        ]);

        $this->assertDatabaseHas('notifications', [
            'user_id' => $owner->id,
            'type' => 'order_payment_updated',
            'title' => 'Order Payment Received',
        ]);
    }

    public function test_pos_assign_staff_and_customer_cancellation_notify_expected_sides(): void
    {
        Bus::fake();
        $setup = $this->createOrderTestSetup();
        $owner = $setup['owner'];
        $business = $setup['business'];
        $posStaff = $setup['posStaff'];
        $limitedStaff = $setup['limitedStaff'];
        $customer = $setup['customer'];

        $order = Order::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'invoice_number' => 'INV-ASSIGN-1',
            'order_source' => 'web',
            'order_type' => 'delivery',
            'customer_name' => $customer->first_name,
            'customer_contact' => $customer->contact,
            'subtotal' => 500,
            'total' => 500,
            'payment_status' => 'pending',
            'order_status' => 'confirmed',
        ]);

        OrderItem::create([
            'business_id' => $business->id,
            'order_id' => $order->id,
            'item_id' => $setup['product']->id,
            'item_name' => $setup['product']->name,
            'quantity' => 1,
            'price' => 500,
        ]);

        Notification::query()->delete();

        $response = $this->actingAs($posStaff, 'pos')
            ->withSession([
                'pos_business_id' => $business->id,
                'pos_permissions' => ['all_access' => true],
            ])
            ->postJson(route('pos.order.update-assign-to', $order->id), [
                'assign_to' => $limitedStaff->id,
            ]);

        $response->assertStatus(200)->assertJson(['success' => true]);

        $this->assertDatabaseHas('notifications', [
            'user_id' => $limitedStaff->id,
            'business_id' => $business->id,
            'type' => 'order_assigned',
            'title' => 'New Order Assigned',
        ]);

        $this->assertDatabaseHas('notifications', [
            'user_id' => $owner->id,
            'business_id' => $business->id,
            'type' => 'order_assigned',
            'title' => 'Order Assignment Updated',
        ]);

        Notification::query()->delete();

        // Simulate customer cancellation
        $this->actingAs($customer, 'web');
        $order->update(['order_status' => 'canceled_by_user']);

        $this->assertDatabaseHas('notifications', [
            'user_id' => $owner->id,
            'type' => 'order_status_updated',
            'title' => 'Order Cancelled by Customer',
        ]);

        $this->assertDatabaseHas('notifications', [
            'user_id' => $limitedStaff->id,
            'type' => 'order_status_updated',
            'title' => 'Order Cancelled by Customer',
        ]);

        $this->assertDatabaseHas('notifications', [
            'user_id' => $customer->id,
            'type' => 'order_status_updated',
            'title' => 'Order Cancelled',
        ]);
    }

    public function test_firebase_init_component_marks_pos_guard_as_authenticated(): void
    {
        $setup = $this->createOrderTestSetup();
        $posStaff = $setup['posStaff'];

        $this->actingAs($posStaff, 'pos');
        $html = view('components.firebase-init')->render();

        $this->assertStringContainsString('isAuthenticated: true', $html);
        $this->assertStringContainsString('authId: "' . $posStaff->id . '"', $html);
    }

    public function test_quotation_conversion_links_customer_and_notifies_all_sides(): void
    {
        Bus::fake();
        $setup = $this->createOrderTestSetup();
        $owner = $setup['owner'];
        $business = $setup['business'];
        $posStaff = $setup['posStaff'];
        $customer = $setup['customer'];
        $product = $setup['product'];

        $quotation = Quotation::create([
            'business_id' => $business->id,
            'quotation_no' => 'QT-' . strtoupper(uniqid()),
            'customer_name' => 'Jane Customer',
            'customer_contact' => $customer->contact,
            'subtotal' => 400,
            'discount' => 0,
            'shipping_charge' => 0,
            'total' => 400,
            'status' => Quotation::STATUS_PENDING,
        ]);

        QuotationItem::create([
            'quotation_id' => $quotation->id,
            'item_id' => $product->id,
            'item_name' => $product->name,
            'price' => 200,
            'qty' => 2,
        ]);

        $this->actingAs($posStaff, 'pos');
        $order = app(QuotationRepository::class)->convertToOrder($quotation->id, $business->id, $posStaff->id);

        $this->assertSame($customer->id, $order->customer_id);

        $this->assertDatabaseHas('notifications', [
            'user_id' => $customer->id,
            'business_id' => $business->id,
            'type' => 'order_created',
            'title' => 'Order Placed Successfully',
        ]);

        $this->assertDatabaseHas('notifications', [
            'user_id' => $owner->id,
            'business_id' => $business->id,
            'type' => 'order_created',
            'title' => 'New Order Received',
        ]);
    }

    public function test_pos_order_amount_update_notifies_customer_owner_and_assigned_staff(): void
    {
        Bus::fake();
        $setup = $this->createOrderTestSetup();
        $owner = $setup['owner'];
        $business = $setup['business'];
        $posStaff = $setup['posStaff'];
        $limitedStaff = $setup['limitedStaff'];
        $customer = $setup['customer'];
        $product = $setup['product'];

        $order = Order::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'assign_to' => $limitedStaff->id,
            'invoice_number' => 'INV-EDIT-1',
            'order_source' => 'pos',
            'order_type' => 'delivery',
            'customer_name' => $customer->first_name,
            'customer_contact' => $customer->contact,
            'subtotal' => 200,
            'total' => 200,
            'payment_status' => 'pending',
            'order_status' => 'confirmed',
        ]);

        $item = OrderItem::create([
            'business_id' => $business->id,
            'order_id' => $order->id,
            'item_id' => $product->id,
            'item_name' => $product->name,
            'quantity' => 1,
            'price' => 200,
        ]);

        Notification::query()->delete();

        $response = $this->actingAs($posStaff, 'pos')
            ->withSession([
                'pos_business_id' => $business->id,
                'pos_permissions' => ['all_access' => true],
            ])
            ->putJson(route('pos.order.update', $order->id), [
                'customer_name' => $customer->first_name,
                'customer_contact' => $customer->contact,
                'assign_to' => $limitedStaff->id,
                'order_status' => 'confirmed',
                'payment_status' => 'pending',
                'discount' => 0,
                'shipping_charge' => 50,
                'items' => [[
                    'id' => $item->id,
                    'item_id' => $product->id,
                    'item_name' => $product->name,
                    'price' => 200,
                    'quantity' => 2,
                ]],
            ]);

        $response->assertStatus(200)->assertJson(['success' => true]);

        $this->assertDatabaseHas('notifications', [
            'user_id' => $customer->id,
            'business_id' => $business->id,
            'type' => 'order_updated',
            'title' => 'Order Updated',
        ]);

        $this->assertDatabaseHas('notifications', [
            'user_id' => $owner->id,
            'business_id' => $business->id,
            'type' => 'order_updated',
            'title' => 'Order Updated',
        ]);

        $this->assertDatabaseHas('notifications', [
            'user_id' => $limitedStaff->id,
            'business_id' => $business->id,
            'type' => 'order_updated',
            'title' => 'Order Updated',
        ]);
    }

    public function test_pos_login_persists_fcm_token_and_user_device(): void
    {
        $setup = $this->createOrderTestSetup();
        $posStaff = $setup['posStaff'];
        $token = 'pos_login_fcm_' . uniqid();

        $response = $this->postJson(route('pos.login.submit'), [
            'email' => $posStaff->email,
            'password' => 'password',
            'fcm_token' => $token,
            'device_id' => 'pos-browser-1',
            'device_name' => 'Chrome Desktop',
            'platform' => 'web',
        ]);

        $response->assertStatus(200)->assertJson(['success' => true]);

        $this->assertDatabaseHas('users', [
            'id' => $posStaff->id,
            'fcm_token' => $token,
            'notification_token' => $token,
        ]);

        $this->assertDatabaseHas('user_devices', [
            'user_id' => $posStaff->id,
            'device_id' => 'pos-browser-1',
            'fcm_token' => $token,
            'is_active' => 1,
        ]);
    }
}
