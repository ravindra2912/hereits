<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Business;
use App\Models\BusinessSetting;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class WhatsAppInquiryLoginSettingTest extends TestCase
{
    use DatabaseTransactions;

    private function createBusinessWithOwner(): array
    {
        $owner = User::create([
            'first_name'        => 'Owner',
            'last_name'         => 'Test',
            'email'             => 'owner_' . uniqid() . '@example.com',
            'contact'           => '98' . rand(10000000, 99999999),
            'password'          => bcrypt('password'),
            'role'              => 'Business',
            'is_contact_verify' => true,
        ]);

        $business = Business::create([
            'name'                 => 'Storefront Test Business',
            'slug'                 => 'storefront-test-business-' . uniqid(),
            'owner_id'             => $owner->id,
            'business_type'        => 'Product',
            'business_category_id' => 1,
            'city_id'              => 1,
            'state_id'             => 1,
            'address'              => 'Test Address',
            'area'                 => 'Test Area',
            'pincode'              => '123456',
            'contact'              => '99' . rand(10000000, 99999999),
            'is_contact_verify'    => true,
            'status'               => 'active',
        ]);

        $owner->business_id = $business->id;
        $owner->save();

        $setting = BusinessSetting::create([
            'business_id'               => $business->id,
            'is_ecommerce_system'       => true,
            'is_order_place_on_website' => true,
            'accept_cash_on_delivery'   => true,
        ]);

        return [$owner, $business, $setting];
    }

    public function test_removed_columns_do_not_exist_in_business_settings_table(): void
    {
        $this->assertFalse(Schema::hasColumn('business_settings', 'is_create_quotation_on_inquiry'));
        $this->assertFalse(Schema::hasColumn('business_settings', 'is_login_required'));
    }

    public function test_business_configuration_view_does_not_render_removed_switches(): void
    {
        [$owner] = $this->createBusinessWithOwner();

        $response = $this->actingAs($owner)->get(route('business.setting.business.configuration'));

        $response->assertStatus(200);
        $response->assertDontSee('name="is_login_required"', false);
        $response->assertDontSee('name="is_create_quotation_on_inquiry"', false);
    }

    public function test_admin_business_edit_does_not_render_removed_switches(): void
    {
        [$owner, $business] = $this->createBusinessWithOwner();

        $admin = Admin::create([
            'first_name' => 'Admin',
            'last_name'  => 'User',
            'email'      => 'admin_' . uniqid() . '@example.com',
            'contact'    => '97' . rand(10000000, 99999999),
            'password'   => bcrypt('password'),
            'role'       => 'admin',
        ]);

        $response = $this->actingAs($admin, 'admin')->get(route('admin.business.edit', $business->id));
        $response->assertStatus(200);
        $response->assertDontSee('name="is_login_required"', false);
        $response->assertDontSee('name="is_create_quotation_on_inquiry"', false);
    }

    public function test_storefront_does_not_render_removed_meta_tags_and_shows_login_prompt_for_guests(): void
    {
        [$owner, $business] = $this->createBusinessWithOwner();

        $response = $this->get(route('business-details', $business->slug));
        $response->assertStatus(200);
        $response->assertDontSee('name="is-login-required"', false);
        $response->assertDontSee('name="is-create-quotation-on-inquiry"', false);
        $response->assertSee('Login to Send Inquiry');
    }

    public function test_checkout_and_place_order_always_require_login_for_guests(): void
    {
        [$owner, $business] = $this->createBusinessWithOwner();

        $product = Product::create([
            'business_id' => $business->id,
            'name'        => 'Test Product',
            'slug'        => 'test-product-' . uniqid(),
            'sell_price'  => 100,
            'price_type'  => 'FixPrice',
            'quantity'    => 10,
            'status'      => 'active',
        ]);

        $cartCookieName = 'brandbatao_cart_' . $business->slug;
        $cartData = json_encode([
            ['id' => $product->id, 'name' => $product->name, 'price' => 100, 'qty' => 1, 'priceType' => 'FixPrice'],
        ]);
        $_COOKIE[$cartCookieName] = $cartData;

        // 1. Guest checkout GET redirects to business details with login_required=1
        $guestCheckoutResponse = $this->withCookies([$cartCookieName => $cartData])
            ->get(route('checkout', $business->slug));
        $guestCheckoutResponse->assertStatus(302);
        $guestCheckoutResponse->assertRedirect(route('business-details', ['business_slug' => $business->slug, 'login_required' => 1]));

        // 2. Guest JSON place-order returns 401 requires_login
        $guestPlaceOrderJson = $this->postJson(route('place-order', $business->slug), [
            'customer_name'    => 'Guest User',
            'customer_contact' => '9876543210',
            'state'            => 1,
            'city'             => 'Surat',
            'pincode'          => '123456',
            'address'          => 'Test Address',
            'payment_method'   => 'cash',
        ]);
        $guestPlaceOrderJson->assertStatus(401)
            ->assertJson([
                'status'         => 'error',
                'requires_login' => true,
            ]);

        // 3. Guest web place-order redirects with login_required=1
        $guestPlaceOrderWeb = $this->post(route('place-order', $business->slug), [
            'customer_name'    => 'Guest User',
            'customer_contact' => '9876543210',
            'state'            => 1,
            'city'             => 'Surat',
            'pincode'          => '123456',
            'address'          => 'Test Address',
            'payment_method'   => 'cash',
        ]);
        $guestPlaceOrderWeb->assertStatus(302);
        $guestPlaceOrderWeb->assertRedirect(route('business-details', ['business_slug' => $business->slug, 'login_required' => 1]));

        // 4. Logged-in user can access checkout and place an order
        $customer = User::create([
            'first_name'        => 'Customer',
            'last_name'         => 'Test',
            'email'             => 'customer_checkout_' . uniqid() . '@example.com',
            'contact'           => '98' . rand(10000000, 99999999),
            'password'          => bcrypt('password'),
            'role'              => 'User',
            'is_contact_verify' => true,
        ]);

        $authCheckoutResponse = $this->actingAs($customer)
            ->withCookies([$cartCookieName => $cartData])
            ->get(route('checkout', $business->slug));
        $authCheckoutResponse->assertStatus(200);

        $authPlaceOrderResponse = $this->actingAs($customer)
            ->withCookies([$cartCookieName => $cartData])
            ->post(route('place-order', $business->slug), [
                'customer_name'    => 'Customer Test',
                'customer_contact' => '9876543210',
                'state'            => 1,
                'city'             => 'Surat',
                'pincode'          => '123456',
                'address'          => 'Test Address',
                'payment_method'   => 'cash',
            ]);
        unset($_COOKIE[$cartCookieName]);

        $authPlaceOrderResponse->assertStatus(302);
        $this->assertDatabaseHas('orders', [
            'business_id' => $business->id,
            'customer_id' => $customer->id,
        ]);
    }

    public function test_inquiry_always_requires_login_for_guests_and_allows_logged_in_users(): void
    {
        [$owner, $business] = $this->createBusinessWithOwner();

        $guestResponse = $this->postJson(route('business.inquiry.store', $business->slug), [
            'name'         => 'Guest User',
            'contact'      => '9876543210',
            'inquiry_type' => 'contact_us',
        ]);

        $guestResponse->assertStatus(401)
            ->assertJson([
                'status'         => 'error',
                'requires_login' => true,
            ]);

        $customer = User::create([
            'first_name'        => 'Customer',
            'last_name'         => 'User',
            'email'             => 'customer_' . uniqid() . '@example.com',
            'contact'           => '96' . rand(10000000, 99999999),
            'password'          => bcrypt('password'),
            'role'              => 'User',
            'is_contact_verify' => true,
        ]);

        $authResponse = $this->actingAs($customer, 'web')->postJson(route('business.inquiry.store', $business->slug), [
            'name'         => 'Customer User',
            'contact'      => '9876543210',
            'inquiry_type' => 'contact_us',
            'message'      => 'Inquiry after login',
        ]);

        $authResponse->assertStatus(200)
            ->assertJson(['status' => 'success']);
    }
}
