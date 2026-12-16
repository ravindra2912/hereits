<?php

namespace App\Models;

use Carbon\Carbon;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;

class WhatsappContact extends Model
{
    protected $fillable = [
        'wa_id',
        'last_message_id',
        'last_inbound_message_at',
        'window_expires_at',
    ];

    /**
     * Determine whether the 24-hour WhatsApp customer service window is currently open in UTC.
     */
    public function isWindowOpen(): bool
    {
        $expiresAt = $this->window_expires_at;

        if ($expiresAt === null) {
            return false;
        }

        return Carbon::now('UTC')->lt($expiresAt->copy()->utc());
    }

    /**
     * Build normalized WhatsApp number candidates for lookup from a raw phone/contact input.
     *
     * @return array<int, string>
     */
    public static function buildWaIdCandidates(string $contact): array
    {
        $digits = (string) preg_replace('/\D+/', '', $contact);
        if ($digits === '') {
            return [];
        }

        $candidates = [$digits];

        if (strlen($digits) === 11 && str_starts_with($digits, '0')) {
            $tenDigit = substr($digits, 1);
            $candidates[] = $tenDigit;
            $candidates[] = '91' . $tenDigit;
        } elseif (strlen($digits) === 10) {
            $candidates[] = '91' . $digits;
        } elseif (strlen($digits) > 10) {
            $candidates[] = substr($digits, -10);
        }

        return array_values(array_unique($candidates));
    }

    protected function lastInboundMessageAt(): Attribute
    {
        return Attribute::make(
            get: fn (?string $value): ?Carbon => $value !== null ? Carbon::parse($value, 'UTC')->utc() : null,
            set: fn (mixed $value): ?string => $this->serializeUtcDatetime($value),
        );
    }

    protected function windowExpiresAt(): Attribute
    {
        return Attribute::make(
            get: fn (?string $value): ?Carbon => $value !== null ? Carbon::parse($value, 'UTC')->utc() : null,
            set: fn (mixed $value): ?string => $this->serializeUtcDatetime($value),
        );
    }

    private function serializeUtcDatetime(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof DateTimeInterface) {
            return Carbon::instance($value)->utc()->format('Y-m-d H:i:s');
        }

        if (is_numeric($value)) {
            return Carbon::createFromTimestampUTC((int) $value)->format('Y-m-d H:i:s');
        }

        return Carbon::parse((string) $value, 'UTC')->utc()->format('Y-m-d H:i:s');
    }
}
