<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\WhatsappContact;
use App\Services\WhatsAppService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class WhatsAppWindowWebhookTest extends TestCase
{
    use DatabaseTransactions;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function buildInboundMessagePayload(
        string $phoneNumberId,
        string $waId,
        int $timestamp,
        string $messageId,
        string $displayPhoneNumber = '15551234567'
    ): array {
        return [
            'object' => 'whatsapp_business_account',
            'entry' => [
                [
                    'id' => 'WABA_123456',
                    'changes' => [
                        [
                            'field' => 'messages',
                            'value' => [
                                'messaging_product' => 'whatsapp',
                                'metadata' => [
                                    'display_phone_number' => $displayPhoneNumber,
                                    'phone_number_id' => $phoneNumberId,
                                ],
                                'contacts' => [
                                    [
                                        'profile' => ['name' => 'Test Customer'],
                                        'wa_id' => $waId,
                                    ],
                                ],
                                'messages' => [
                                    [
                                        'from' => $waId,
                                        'id' => $messageId,
                                        'timestamp' => (string) $timestamp,
                                        'type' => 'text',
                                        'text' => ['body' => 'Hello support'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }

    private function postSignedWebhook(array $payload, ?string $secret = null): \Illuminate\Testing\TestResponse
    {
        $rawBody = json_encode($payload, JSON_THROW_ON_ERROR);
        $headers = [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ];

        if ($secret !== null && $secret !== '') {
            $headers['HTTP_X_HUB_SIGNATURE_256'] = 'sha256=' . hash_hmac('sha256', $rawBody, $secret);
        }

        return $this->call('POST', '/webhook/whatsapp', [], [], [], $headers, $rawBody);
    }

    public function test_webhook_verification_validates_verify_token(): void
    {
        config(['services.whatsapp.verify_token' => 'my_secret_verify_token']);

        $response = $this->get('/webhook/whatsapp?hub.mode=subscribe&hub.verify_token=my_secret_verify_token&hub.challenge=challenge_12345');
        $response->assertOk();
        $this->assertSame('challenge_12345', $response->getContent());

        $badResponse = $this->get('/webhook/whatsapp?hub.mode=subscribe&hub.verify_token=wrong_token&hub.challenge=challenge_12345');
        $badResponse->assertStatus(403);
    }

    public function test_webhook_rejects_invalid_signature_and_invalid_payload(): void
    {
        config(['services.whatsapp.app_secret' => 'meta_app_secret_123']);

        $payload = $this->buildInboundMessagePayload('1000111222', '919876543210', 1734240000, 'wamid.sig1');

        // Missing / wrong signature
        $this->postJson('/webhook/whatsapp', $payload)->assertStatus(403);
        $this->postSignedWebhook($payload, 'wrong_secret')->assertStatus(403);

        // Valid signature but invalid Meta payload
        $this->postSignedWebhook(['object' => 'invalid', 'entry' => []], 'meta_app_secret_123')->assertStatus(422);
    }

    public function test_incoming_message_opens_24_hour_window_by_contact_in_utc(): void
    {
        $phoneNumberId = '104856382273296';
        config([
            'services.whatsapp.app_secret' => 'test_secret_abc',
            'services.whatsapp.phone_number_id' => $phoneNumberId,
        ]);

        $tenDigitContact = '9876501234';
        $waId = '91' . $tenDigitContact;

        $customer = User::create([
            'first_name' => 'Customer',
            'last_name' => 'One',
            'email' => 'cust_wa_' . uniqid() . '@example.com',
            'contact' => $tenDigitContact,
            'password' => bcrypt('password'),
            'role' => 'User',
            'is_contact_verify' => true,
            'status' => 'active',
        ]);

        // Window is closed before any inbound message
        $whatsAppService = app(WhatsAppService::class);
        $this->assertFalse(function_exists('isWhatsAppWindowOpen'));
        $this->assertFalse($whatsAppService->isWhatsAppWindowOpen($waId));
        $this->assertFalse($whatsAppService->isWhatsAppWindowOpen($tenDigitContact));
        $this->assertFalse($whatsAppService->isWhatsAppWindowOpen($customer->id));

        $inboundTime = Carbon::create(2026, 12, 15, 6, 0, 0, 'UTC');
        Carbon::setTestNow($inboundTime->copy()->addMinutes(5));

        $payload = $this->buildInboundMessagePayload(
            $phoneNumberId,
            $waId,
            $inboundTime->timestamp,
            'wamid.open1'
        );

        $this->postSignedWebhook($payload, 'test_secret_abc')
            ->assertOk()
            ->assertJson(['status' => 'ok', 'processed' => 1]);

        $contact = WhatsappContact::where('wa_id', $waId)->first();

        $this->assertNotNull($contact);
        $this->assertSame('wamid.open1', $contact->last_message_id);
        $this->assertSame('2026-12-15 06:00:00', $contact->getRawOriginal('last_inbound_message_at'));
        $this->assertSame('2026-12-16 06:00:00', $contact->getRawOriginal('window_expires_at'));
        $this->assertSame('UTC', $contact->window_expires_at->timezoneName);

        $this->assertTrue($whatsAppService->isWhatsAppWindowOpen($waId));
        $this->assertTrue($whatsAppService->isWhatsAppWindowOpen($tenDigitContact));
        $this->assertTrue($whatsAppService->isWhatsAppWindowOpen('+91 ' . $tenDigitContact));
        $this->assertTrue($whatsAppService->isWhatsAppWindowOpen($customer->id));
    }

    public function test_new_incoming_message_resets_24_hour_window_without_duplicating_contact(): void
    {
        $phoneNumberId = '104856382273296';
        config([
            'services.whatsapp.app_secret' => null,
            'services.whatsapp.phone_number_id' => $phoneNumberId,
        ]);

        $waId = '919876501235';

        $firstTime = Carbon::create(2026, 12, 15, 6, 0, 0, 'UTC');
        $this->postSignedWebhook(
            $this->buildInboundMessagePayload($phoneNumberId, $waId, $firstTime->timestamp, 'wamid.reset1')
        )->assertOk();

        // 10 hours later customer sends a second message -> resets expiry to +24h from second message
        $secondTime = $firstTime->copy()->addHours(10);
        Carbon::setTestNow($secondTime->copy()->addHours(20));

        $this->postSignedWebhook(
            $this->buildInboundMessagePayload($phoneNumberId, $waId, $secondTime->timestamp, 'wamid.reset2')
        )->assertOk()->assertJson(['processed' => 1]);

        $this->assertSame(1, WhatsappContact::where('wa_id', $waId)->count());

        $contact = WhatsappContact::where('wa_id', $waId)->firstOrFail();
        $this->assertSame('wamid.reset2', $contact->last_message_id);
        $this->assertSame('2026-12-15 16:00:00', $contact->getRawOriginal('last_inbound_message_at'));
        $this->assertSame('2026-12-16 16:00:00', $contact->getRawOriginal('window_expires_at'));

        $this->assertTrue(app(WhatsAppService::class)->isWhatsAppWindowOpen($waId));
    }

    public function test_window_closes_at_and_after_24_hour_expiration(): void
    {
        $phoneNumberId = '104856382273296';
        config([
            'services.whatsapp.app_secret' => null,
            'services.whatsapp.phone_number_id' => $phoneNumberId,
        ]);

        $waId = '919876501236';

        $inboundTime = Carbon::create(2026, 12, 15, 6, 0, 0, 'UTC');
        $expiresAt = $inboundTime->copy()->addHours(24);

        $this->postSignedWebhook(
            $this->buildInboundMessagePayload($phoneNumberId, $waId, $inboundTime->timestamp, 'wamid.exp1')
        )->assertOk();

        $whatsAppService = app(WhatsAppService::class);

        // 1 second before expiry -> OPEN
        Carbon::setTestNow($expiresAt->copy()->subSecond());
        $this->assertTrue($whatsAppService->isWhatsAppWindowOpen($waId));

        // Exactly at expiry -> CLOSED (must be strictly before window_expires_at)
        Carbon::setTestNow($expiresAt);
        $this->assertFalse($whatsAppService->isWhatsAppWindowOpen($waId));

        // After expiry -> CLOSED
        Carbon::setTestNow($expiresAt->copy()->addMinute());
        $this->assertFalse($whatsAppService->isWhatsAppWindowOpen($waId));
    }

    public function test_status_webhooks_mismatched_phone_id_and_duplicate_or_older_events_do_not_open_or_regress_window(): void
    {
        $phoneNumberId = '104856382273296';
        config([
            'services.whatsapp.app_secret' => null,
            'services.whatsapp.phone_number_id' => $phoneNumberId,
        ]);

        $waId = '919876501237';

        // 1. Delivery/read status webhook on closed window must NOT open it
        $statusPayload = [
            'object' => 'whatsapp_business_account',
            'entry' => [
                [
                    'id' => 'WABA_123456',
                    'changes' => [
                        [
                            'field' => 'messages',
                            'value' => [
                                'messaging_product' => 'whatsapp',
                                'metadata' => [
                                    'display_phone_number' => '15551234567',
                                    'phone_number_id' => $phoneNumberId,
                                ],
                                'statuses' => [
                                    [
                                        'id' => 'wamid.outbound_tpl_1',
                                        'status' => 'delivered',
                                        'timestamp' => (string) Carbon::create(2026, 12, 15, 8, 0, 0, 'UTC')->timestamp,
                                        'recipient_id' => $waId,
                                    ],
                                    [
                                        'id' => 'wamid.outbound_tpl_1',
                                        'status' => 'read',
                                        'timestamp' => (string) Carbon::create(2026, 12, 15, 8, 1, 0, 'UTC')->timestamp,
                                        'recipient_id' => $waId,
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $this->postSignedWebhook($statusPayload)->assertOk()->assertJson(['processed' => 0]);
        $this->assertNull(WhatsappContact::where('wa_id', $waId)->first());
        $this->assertFalse(app(WhatsAppService::class)->isWhatsAppWindowOpen($waId));

        // 2. Mismatched phone_number_id is ignored
        $inboundTime = Carbon::create(2026, 12, 15, 10, 0, 0, 'UTC');
        Carbon::setTestNow($inboundTime->copy()->addHour());

        $this->postSignedWebhook(
            $this->buildInboundMessagePayload('999999999999', $waId, $inboundTime->timestamp, 'wamid.wrong_pn')
        )->assertOk()->assertJson(['processed' => 0]);
        $this->assertNull(WhatsappContact::where('wa_id', $waId)->first());

        // 3. Valid inbound message opens window
        $this->postSignedWebhook(
            $this->buildInboundMessagePayload($phoneNumberId, $waId, $inboundTime->timestamp, 'wamid.dup1')
        )->assertOk()->assertJson(['processed' => 1]);

        // Duplicate wamid should be safely ignored
        $this->postSignedWebhook(
            $this->buildInboundMessagePayload($phoneNumberId, $waId, $inboundTime->timestamp, 'wamid.dup1')
        )->assertOk()->assertJson(['processed' => 0]);

        // Older out-of-order inbound message should NOT regress existing window
        $olderTime = $inboundTime->copy()->subHours(3);
        $this->postSignedWebhook(
            $this->buildInboundMessagePayload($phoneNumberId, $waId, $olderTime->timestamp, 'wamid.old1')
        )->assertOk()->assertJson(['processed' => 0]);

        // Delivery status later must NOT alter existing timestamps
        $this->postSignedWebhook($statusPayload)->assertOk()->assertJson(['processed' => 0]);

        $contact = WhatsappContact::where('wa_id', $waId)->firstOrFail();
        $this->assertSame('wamid.dup1', $contact->last_message_id);
        $this->assertSame('2026-12-15 10:00:00', $contact->getRawOriginal('last_inbound_message_at'));
        $this->assertSame('2026-12-16 10:00:00', $contact->getRawOriginal('window_expires_at'));
    }
}
