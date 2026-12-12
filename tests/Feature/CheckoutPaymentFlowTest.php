<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessCategory;
use App\Models\BusinessSetting;
use App\Models\Order;
use App\Models\Product;
use App\Models\State;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

class CheckoutPaymentFlowTest extends TestCase
{
    use DatabaseTransactions;

    private function createSetup(bool $acceptCod, bool $acceptOnline): array
    {
        $category = new BusinessCategory();
        $category->forceFill([
            'name' => 'Checkout Test Cat ' . uniqid(),
            'slug' => 'checkout-test-cat-' . uniqid(),
            'status' => 'active',
        ])->save();

        $stateId = State::value('id') ?? 1;

        $owner = User::create([
            'first_name' => 'Store',
            'last_name' => 'Owner',
            'email' => 'owner_cod_' . uniqid() . '@example.com',
            'contact' => '98' . rand(10000000, 99999999),
            'password' => bcrypt('password'),
            'role' => 'Business',
            'is_contact_verify' => true,
            'status' => 'active',
        ]);

        $business = new Business();
        $business->forceFill([
            'name' => 'COD Checkout Store',
            'slug' => 'cod-checkout-' . uniqid(),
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

        $setting = BusinessSetting::create([
            'business_id' => $business->id,
            'credit' => 100,
            'is_ecommerce_system' => true,
            'is_order_place_on_website' => true,
            'accept_cash_on_delivery' => $acceptCod,
            'accept_online_payments' => $acceptOnline,
        ]);

        $customer = User::create([
            'first_name' => 'Buyer',
            'last_name' => 'Test',
            'email' => 'buyer_' . uniqid() . '@example.com',
            'contact' => '98' . rand(10000000, 99999999),
            'password' => bcrypt('password'),
            'role' => 'User',
            'is_contact_verify' => true,
            'status' => 'active',
        ]);

        $product = Product::create([
            'business_id' => $business->id,
            'name' => 'COD Widget',
            'slug' => 'cod-widget-' . uniqid(),
            'price' => 150.00,
            'sell_price' => 150.00,
            'price_type' => 'FixPrice',
            'quantity' => 25,
            'status' => 'active',
        ]);

        return compact('owner', 'business', 'setting', 'customer', 'product', 'stateId');
    }

    private function placeWebOrder(array $setup, string $paymentMethod)
    {
        $business = $setup['business'];
        $customer = $setup['customer'];
        $product = $setup['product'];

        $cartCookie = json_encode([[
            'id' => $product->id,
            'name' => $product->name,
            'qty' => 1,
            'price' => 150,
        ]]);

        $_COOKIE['brandbatao_cart_' . $business->slug] = $cartCookie;
        try {
            return $this->actingAs($customer, 'web')
                ->withCookie('brandbatao_cart_' . $business->slug, $cartCookie)
                ->post(route('place-order', $business->slug), [
                    'customer_name' => 'Buyer Test',
                    'customer_contact' => $customer->contact,
                    'state' => $setup['stateId'],
                    'city' => 'Surat',
                    'pincode' => '395001',
                    'address' => '45 Main Street',
                    'payment_method' => $paymentMethod,
                ]);
        } finally {
            unset($_COOKIE['brandbatao_cart_' . $business->slug]);
        }
    }

    private function assertRedirectsToOrderSuccess($response, Order $order): string
    {
        $response->assertRedirect();
        $location = (string) $response->headers->get('Location');
        $path = parse_url($location, PHP_URL_PATH) ?: '';
        $this->assertMatchesRegularExpression('#^/payment/order/([^/]+)/success$#', $path);
        preg_match('#^/payment/order/([^/]+)/success$#', $path, $matches);
        $this->assertSame((string) $order->id, (string) decryptId(urldecode($matches[1])));
        return urldecode($matches[1]);
    }

    private function assertRedirectsToPaymentShow($response, Order $order): string
    {
        $response->assertRedirect();
        $location = (string) $response->headers->get('Location');
        $path = parse_url($location, PHP_URL_PATH) ?: '';
        $this->assertMatchesRegularExpression('#^/payment/order/([^/]+)$#', $path);
        preg_match('#^/payment/order/([^/]+)$#', $path, $matches);
        $this->assertSame((string) $order->id, (string) decryptId(urldecode($matches[1])));
        return urldecode($matches[1]);
    }

    public function test_cod_only_business_places_order_directly_to_success_and_blocks_payment_page(): void
    {
        Bus::fake();
        $setup = $this->createSetup(acceptCod: true, acceptOnline: false);
        $business = $setup['business'];
        $customer = $setup['customer'];

        $response = $this->placeWebOrder($setup, 'cash');
        $response->assertCookieExpired('brandbatao_cart_' . $business->slug);
        $response->assertSessionHas('clear_cart_slug', $business->slug);

        $order = Order::where('business_id', $business->id)->latest('id')->firstOrFail();
        $encryptedId = $this->assertRedirectsToOrderSuccess($response, $order);

        // Direct hit to payment.show should also redirect to order-success when online payment is disabled
        $showResponse = $this->actingAs($customer, 'web')
            ->get(route('payment.show', ['type' => 'order', 'source_id' => $encryptedId]));
        $this->assertRedirectsToOrderSuccess($showResponse, $order);

        // Order success page should show Order Placed Successfully, Cash on Delivery, clear cart storage, and initialize Firebase notifications
        $successPage = $this->actingAs($customer, 'web')
            ->get(route('payment.order-success', ['type' => 'order', 'source_id' => $encryptedId]));
        $successPage->assertStatus(200)
            ->assertSee('Order Placed Successfully!')
            ->assertSee('Cash on Delivery')
            ->assertSee($order->invoice_number)
            ->assertSee("localStorage.removeItem(cartKey)", false)
            ->assertSee($business->slug, false)
            ->assertSee('toastr.min.js', false);

        // Customer order details page should not show Make Payment button when online payments are disabled
        $detailsPage = $this->actingAs($customer, 'web')
            ->get(route('account.order.details', $order->id));
        $detailsPage->assertStatus(200)
            ->assertDontSee('Make Payment');
    }

    public function test_when_both_enabled_cash_goes_to_success_and_online_goes_to_payment_page(): void
    {
        Bus::fake();
        $setup = $this->createSetup(acceptCod: true, acceptOnline: true);
        $business = $setup['business'];
        $customer = $setup['customer'];

        // 1. Selecting cash skips payment.show
        $cashResponse = $this->placeWebOrder($setup, 'cash');
        $cashOrder = Order::where('business_id', $business->id)->latest('id')->firstOrFail();
        $this->assertRedirectsToOrderSuccess($cashResponse, $cashOrder);

        // 2. Selecting online goes to payment.show
        $onlineResponse = $this->placeWebOrder($setup, 'online');
        $onlineResponse->assertCookieExpired('brandbatao_cart_' . $business->slug);
        $onlineResponse->assertSessionHas('clear_cart_slug', $business->slug);
        $onlineOrder = Order::where('business_id', $business->id)->latest('id')->firstOrFail();
        $onlineEncryptedId = $this->assertRedirectsToPaymentShow($onlineResponse, $onlineOrder);

        // Payment page also clears cart localStorage/cookie immediately and loads toastr for foreground notifications
        $this->actingAs($customer, 'web')
            ->get(route('payment.show', ['type' => 'order', 'source_id' => $onlineEncryptedId]))
            ->assertStatus(200)
            ->assertSee('localStorage.removeItem(cartKey)', false)
            ->assertSee($business->slug, false)
            ->assertSee('toastr.min.js', false);

        // Customer order details shows Make Payment button for online-enabled store
        $this->actingAs($customer, 'web')
            ->get(route('account.order.details', $onlineOrder->id))
            ->assertStatus(200)
            ->assertSee('Make Payment');
    }
}
