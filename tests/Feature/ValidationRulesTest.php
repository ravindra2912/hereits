<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessCategory;
use App\Models\BusinessHomePopup;
use App\Models\BusinessSetting;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class ValidationRulesTest extends TestCase
{
    use DatabaseTransactions;

    private function createBusinessSetup(): array
    {
        $category = new BusinessCategory();
        $category->forceFill([
            'name'   => 'Validation Cat ' . uniqid(),
            'slug'   => 'val-cat-' . uniqid(),
            'status' => 'active',
        ])->save();

        $owner = User::create([
            'first_name'        => 'Owner',
            'last_name'         => 'User',
            'email'             => 'val_owner_' . uniqid() . '@example.com',
            'contact'           => '98' . rand(10000000, 99999999),
            'password'          => bcrypt('password'),
            'role'              => 'Business',
            'is_contact_verify' => true,
            'status'            => 'active',
        ]);

        $business = new Business();
        $business->forceFill([
            'name'                 => 'Validation Business',
            'slug'                 => 'val-biz-' . uniqid(),
            'owner_id'             => $owner->id,
            'business_type'        => 'Product',
            'business_category_id' => $category->id,
            'city_id'              => 1,
            'state_id'             => 1,
            'address'              => '123 Market Road',
            'area'                 => 'Central',
            'pincode'              => '395001',
            'contact'              => '99' . rand(10000000, 99999999),
            'is_contact_verify'    => true,
            'status'               => 'active',
        ])->save();

        $owner->business_id = $business->id;
        $owner->save();

        $setting = BusinessSetting::create([
            'business_id'               => $business->id,
            'credit'                    => 100,
            'is_ecommerce_system'       => true,
            'is_order_place_on_website' => true,
            'accept_cash_on_delivery'   => true,
            'is_show_contact'           => true,
        ]);

        return [$business, $owner, $setting];
    }

    private function createCustomerUser(): User
    {
        return User::create([
            'first_name'        => 'Test',
            'last_name'         => 'Customer',
            'email'             => 'val_cust_' . uniqid() . '@example.com',
            'contact'           => '98' . rand(10000000, 99999999),
            'password'          => bcrypt('password'),
            'role'              => 'User',
            'is_contact_verify' => true,
            'status'            => 'active',
        ]);
    }

    public function test_inquiry_rejects_invalid_phone_numbers(): void
    {
        [$business] = $this->createBusinessSetup();
        $customer = $this->createCustomerUser();

        $invalidContacts = [
            'abcdefghij',
            '98765abcde',
            '987654321',
            '98765432100',
            '1234567890',
            '5876543210',
            '+919876543210',
        ];

        foreach ($invalidContacts as $badContact) {
            $response = $this->actingAs($customer, 'web')->postJson(route('business.inquiry.store', $business->slug), [
                'name'         => 'Valid Customer',
                'contact'      => $badContact,
                'inquiry_type' => 'contact_us',
            ]);

            $response->assertStatus(422)
                ->assertJsonPath('status', 'error')
                ->assertJsonValidationErrors(['contact']);
        }
    }

    public function test_inquiry_rejects_invalid_emails_and_short_or_blank_names(): void
    {
        [$business] = $this->createBusinessSetup();
        $customer = $this->createCustomerUser();

        foreach (['test@localhost', 'invalid-email', 'a@b.c', 'user name@example.com'] as $badEmail) {
            $response = $this->actingAs($customer, 'web')->postJson(route('business.inquiry.store', $business->slug), [
                'name'         => 'Valid Customer',
                'contact'      => '9876543210',
                'email'        => $badEmail,
                'inquiry_type' => 'contact_us',
            ]);

            $response->assertStatus(422)
                ->assertJsonValidationErrors(['email']);
        }

        foreach (['   ', 'A'] as $badName) {
            $response = $this->actingAs($customer, 'web')->postJson(route('business.inquiry.store', $business->slug), [
                'name'         => $badName,
                'contact'      => '9876543210',
                'inquiry_type' => 'contact_us',
            ]);

            $response->assertStatus(422)
                ->assertJsonValidationErrors(['name']);
        }
    }

    public function test_inquiry_accepts_valid_trimmed_inputs_and_optional_email(): void
    {
        [$business] = $this->createBusinessSetup();
        $customer = $this->createCustomerUser();

        $response = $this->actingAs($customer, 'web')->postJson(route('business.inquiry.store', $business->slug), [
            'name'         => '  Alice Tester  ',
            'contact'      => ' 6789012345 ',
            'email'        => ' alice.tester+1@example.co.in ',
            'subject'      => '  Product details  ',
            'message'      => '  Please share quote  ',
            'inquiry_type' => 'contact_us',
        ]);

        $response->assertStatus(200)
            ->assertJson(['status' => 'success']);

        $this->assertDatabaseHas('business_inquiries', [
            'id'      => $response->json('inquiry_id'),
            'name'    => 'Alice Tester',
            'contact' => '6789012345',
            'email'   => 'alice.tester+1@example.co.in',
        ]);
    }

    public function test_campaign_lead_validates_phone_and_email(): void
    {
        [$business] = $this->createBusinessSetup();

        $popup = BusinessHomePopup::create([
            'business_id'           => $business->id,
            'title'                 => 'Lead Popup',
            'popup_type'            => 'input_form',
            'trigger_delay_seconds' => 0,
            'display_frequency'     => 'daily',
            'status'                => 'active',
        ]);

        $badPhone = $this->postJson(route('business.campaign-lead.submit', $business->slug), [
            'popup_id' => $popup->id,
            'contact'  => '1234567890',
        ]);
        $badPhone->assertStatus(422)->assertJsonValidationErrors(['contact']);

        $badEmail = $this->postJson(route('business.campaign-lead.submit', $business->slug), [
            'popup_id' => $popup->id,
            'contact'  => '9876543210',
            'email'    => 'user@localhost',
        ]);
        $badEmail->assertStatus(422)->assertJsonValidationErrors(['email']);

        $valid = $this->postJson(route('business.campaign-lead.submit', $business->slug), [
            'popup_id' => $popup->id,
            'contact'  => '9876543210',
            'email'    => 'lead@example.com',
        ]);
        $valid->assertStatus(200);
    }

    public function test_checkout_place_order_validates_contact_and_pincode(): void
    {
        [$business] = $this->createBusinessSetup();
        $customer = $this->createCustomerUser();

        $product = Product::create([
            'business_id' => $business->id,
            'name'        => 'Checkout Product',
            'slug'        => 'checkout-prod-' . uniqid(),
            'sell_price'  => 100,
            'price'       => 120,
            'price_type'  => 'FixPrice',
            'quantity'    => 10,
            'status'      => 'active',
        ]);

        $cookieName = 'brandbatao_cart_' . $business->slug;
        $cartJson = json_encode([
            ['id' => $product->id, 'name' => $product->name, 'price' => 100, 'qty' => 1, 'priceType' => 'FixPrice'],
        ]);

        $response = $this->actingAs($customer, 'web')
            ->withCookies([$cookieName => $cartJson])
            ->postJson(route('place-order', $business->slug), [
                'customer_name'    => 'John Doe',
                'customer_contact' => 'invalid123',
                'state'            => 1,
                'city'             => 'Surat',
                'pincode'          => 'abcde',
                'address'          => '123 Street',
                'payment_method'   => 'cash',
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['customer_contact', 'pincode']);
    }

    public function test_account_profile_update_validates_email_and_10_digit_contact(): void
    {
        $user = User::create([
            'first_name'        => 'Profile',
            'last_name'         => 'User',
            'email'             => 'profile_' . uniqid() . '@example.com',
            'contact'           => '98' . rand(10000000, 99999999),
            'password'          => bcrypt('password'),
            'role'              => 'User',
            'is_contact_verify' => true,
            'status'            => 'active',
        ]);

        $response = $this->actingAs($user, 'web')->postJson(route('account.userprofile.update', $user->id), [
            'first_name' => 'Profile',
            'last_name'  => 'User',
            'email'      => 'bad@domain',
            'contact'    => '12345',
        ]);

        $response->assertStatus(200)
            ->assertJson(['success' => false]);
        $this->assertArrayHasKey('email', $response->json('message'));
        $this->assertArrayHasKey('contact', $response->json('message'));
    }

    public function test_book_appointment_returns_validation_error_instead_of_crashing_on_missing_expert(): void
    {
        [$business] = $this->createBusinessSetup();

        $response = $this->postJson(route('book.appointment', $business->slug), [
            'booking_date' => now()->subDay()->format('Y-m-d'),
        ]);

        $response->assertStatus(200)
            ->assertJson(['success' => false]);
        $this->assertArrayHasKey('expert_id', $response->json('message'));
        $this->assertArrayHasKey('booking_date', $response->json('message'));
    }
}
