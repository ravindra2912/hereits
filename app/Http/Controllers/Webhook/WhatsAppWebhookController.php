<?php

namespace App\Http\Controllers\Webhook;

use App\Http\Controllers\Controller;
use App\Http\Requests\Webhook\WhatsAppWebhookRequest;
use App\Models\WhatsappContact;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class WhatsAppWebhookController extends Controller
{
    private const IGNORED_MESSAGE_TYPES = [
        'system',
        'unsupported',
        'errors',
    ];

    /**
     * Handle Meta WhatsApp webhook subscription verification (GET).
     */
    public function verify(Request $request): Response
    {
        $mode = (string) ($request->query('hub_mode') ?? $request->query('hub.mode', ''));
        $token = (string) ($request->query('hub_verify_token') ?? $request->query('hub.verify_token', ''));
        $challenge = (string) ($request->query('hub_challenge') ?? $request->query('hub.challenge', ''));
        $verifyToken = (string) config('services.whatsapp.verify_token', '');

        if (
            $mode !== 'subscribe'
            || $verifyToken === ''
            || $challenge === ''
            || !hash_equals($verifyToken, $token)
        ) {
            return response('Forbidden', 403);
        }

        return response($challenge, 200)->header('Content-Type', 'text/plain');
    }

    /**
     * Process incoming Meta WhatsApp webhook events to open or reset 24-hour contact windows.
     */
    public function handle(WhatsAppWebhookRequest $request): JsonResponse
    {
        $entries = $request->validated('entry', []);
        $rawMessages = $this->extractInboundMessages($entries);

        if ($rawMessages === []) {
            return response()->json([
                'status' => 'ok',
                'processed' => 0,
            ]);
        }

        $latestPerContact = $this->collapseLatestInboundPerContact($rawMessages);

        $processed = 0;
        foreach ($latestPerContact as $event) {
            if ($this->recordInboundMessage($event)) {
                $processed++;
            }
        }

        return response()->json([
            'status' => 'ok',
            'processed' => $processed,
        ]);
    }

    /**
     * Extract only valid customer inbound messages from Meta webhook entries.
     * Outgoing events and delivery/read status updates are ignored.
     *
     * @param array<int, array<string, mixed>> $entries
     * @return array<int, array{wa_id: string, message_id: ?string, inbound_at: Carbon}>
     */
    private function extractInboundMessages(array $entries): array
    {
        $configuredPhoneNumberId = trim((string) config('services.whatsapp.phone_number_id', ''));
        $inbound = [];

        foreach ($entries as $entry) {
            $changes = $entry['changes'] ?? [];
            if (!is_array($changes)) {
                continue;
            }

            foreach ($changes as $change) {
                if (($change['field'] ?? null) !== 'messages') {
                    continue;
                }

                $value = $change['value'] ?? null;
                if (!is_array($value) || ($value['messaging_product'] ?? null) !== 'whatsapp') {
                    continue;
                }

                // Ignore status-only webhooks (sent, delivered, read, failed)
                $messages = $value['messages'] ?? null;
                if (!is_array($messages) || $messages === []) {
                    continue;
                }

                $phoneNumberId = trim((string) ($value['metadata']['phone_number_id'] ?? ''));
                if ($phoneNumberId === '') {
                    continue;
                }

                if ($configuredPhoneNumberId !== '' && $phoneNumberId !== $configuredPhoneNumberId) {
                    Log::warning('WhatsApp webhook ignored due to mismatched phone_number_id', [
                        'phone_number_id' => $phoneNumberId,
                    ]);
                    continue;
                }

                $businessDisplayDigits = $this->normalizeDigits((string) ($value['metadata']['display_phone_number'] ?? ''));
                $contactWaIds = $this->extractContactWaIds($value['contacts'] ?? []);

                foreach ($messages as $message) {
                    if (!is_array($message)) {
                        continue;
                    }

                    $messageType = strtolower((string) ($message['type'] ?? ''));
                    if ($messageType !== '' && in_array($messageType, self::IGNORED_MESSAGE_TYPES, true)) {
                        continue;
                    }

                    $fromDigits = $this->normalizeDigits((string) ($message['from'] ?? ''));
                    if ($fromDigits === '' || ($businessDisplayDigits !== '' && $fromDigits === $businessDisplayDigits)) {
                        continue;
                    }

                    $timestampRaw = $message['timestamp'] ?? null;
                    if (!is_numeric($timestampRaw) || (int) $timestampRaw <= 0) {
                        continue;
                    }

                    $waId = $this->matchWaId($fromDigits, $contactWaIds);
                    $messageId = isset($message['id']) && trim((string) $message['id']) !== ''
                        ? trim((string) $message['id'])
                        : null;

                    $inbound[] = [
                        'wa_id' => $waId,
                        'message_id' => $messageId,
                        'inbound_at' => Carbon::createFromTimestampUTC((int) $timestampRaw),
                    ];
                }
            }
        }

        return $inbound;
    }

    /**
     * Keep the latest inbound message timestamp per wa_id to handle batch payloads atomically.
     *
     * @param array<int, array{wa_id: string, message_id: ?string, inbound_at: Carbon}> $rawMessages
     * @return array<string, array{wa_id: string, message_id: ?string, inbound_at: Carbon}>
     */
    private function collapseLatestInboundPerContact(array $rawMessages): array
    {
        $collapsed = [];

        foreach ($rawMessages as $item) {
            $waId = $item['wa_id'];

            if (
                !isset($collapsed[$waId])
                || $item['inbound_at']->greaterThan($collapsed[$waId]['inbound_at'])
            ) {
                $collapsed[$waId] = $item;
            }
        }

        return $collapsed;
    }

    /**
     * Persist or update the 24-hour WhatsApp window by contact WhatsApp number safely inside a transaction.
     *
     * @param array{wa_id: string, message_id: ?string, inbound_at: Carbon} $event
     */
    private function recordInboundMessage(array $event): bool
    {
        $waId = $event['wa_id'];
        $messageId = $event['message_id'];
        $inboundAt = $event['inbound_at']->copy()->utc();
        $expiresAt = $inboundAt->copy()->addHours(24);

        try {
            return DB::transaction(function () use ($waId, $messageId, $inboundAt, $expiresAt): bool {
                $contact = WhatsappContact::query()
                    ->where('wa_id', $waId)
                    ->lockForUpdate()
                    ->first();

                if ($contact === null) {
                    try {
                        WhatsappContact::create([
                            'wa_id' => $waId,
                            'last_message_id' => $messageId,
                            'last_inbound_message_at' => $inboundAt,
                            'window_expires_at' => $expiresAt,
                        ]);

                        return true;
                    } catch (QueryException $e) {
                        // Handle concurrent webhook delivery inserting the same wa_id
                        if ($this->isDuplicateKeyException($e)) {
                            $contact = WhatsappContact::query()
                                ->where('wa_id', $waId)
                                ->lockForUpdate()
                                ->first();

                            if ($contact === null) {
                                throw $e;
                            }
                        } else {
                            throw $e;
                        }
                    }
                }

                // Deduplicate identical Meta message IDs
                if ($messageId !== null && $contact->last_message_id === $messageId) {
                    return false;
                }

                // Ignore out-of-order older messages so they cannot shrink a newer window
                $existingInboundAt = $contact->last_inbound_message_at;
                if ($existingInboundAt !== null && $inboundAt->lt($existingInboundAt)) {
                    return false;
                }

                $contact->update([
                    'last_message_id' => $messageId ?? $contact->last_message_id,
                    'last_inbound_message_at' => $inboundAt,
                    'window_expires_at' => $expiresAt,
                ]);

                return true;
            });
        } catch (\Throwable $e) {
            Log::error('Failed to process incoming WhatsApp webhook message', [
                'wa_id' => $waId,
                'message_id' => $messageId,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * @param mixed $contacts
     * @return array<int, string>
     */
    private function extractContactWaIds(mixed $contacts): array
    {
        if (!is_array($contacts)) {
            return [];
        }

        $waIds = [];
        foreach ($contacts as $contact) {
            if (is_array($contact) && !empty($contact['wa_id'])) {
                $digits = $this->normalizeDigits((string) $contact['wa_id']);
                if ($digits !== '') {
                    $waIds[] = $digits;
                }
            }
        }

        return array_values(array_unique($waIds));
    }

    /**
     * Match incoming sender digits to the webhook contacts[].wa_id when present.
     *
     * @param array<int, string> $contactWaIds
     */
    private function matchWaId(string $fromDigits, array $contactWaIds): string
    {
        if (in_array($fromDigits, $contactWaIds, true)) {
            return $fromDigits;
        }

        if (strlen($fromDigits) >= 10) {
            $fromSuffix = substr($fromDigits, -10);
            foreach ($contactWaIds as $waId) {
                if (strlen($waId) >= 10 && substr($waId, -10) === $fromSuffix) {
                    return $waId;
                }
            }
        }

        return $fromDigits;
    }

    private function normalizeDigits(string $value): string
    {
        return (string) preg_replace('/\D+/', '', $value);
    }

    private function isDuplicateKeyException(QueryException $e): bool
    {
        return (string) $e->getCode() === '23000'
            || (isset($e->errorInfo[1]) && (int) $e->errorInfo[1] === 1062);
    }
}
