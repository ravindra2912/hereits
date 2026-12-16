<?php

namespace App\Http\Requests\Webhook;

use Illuminate\Foundation\Http\FormRequest;

class WhatsAppWebhookRequest extends FormRequest
{
    /**
     * Validate Meta X-Hub-Signature-256 header when an app secret is configured.
     */
    public function authorize(): bool
    {
        $appSecret = (string) config('services.whatsapp.app_secret', '');

        if ($appSecret === '') {
            return true;
        }

        $signature = (string) $this->header('X-Hub-Signature-256', '');
        if ($signature === '') {
            return false;
        }

        $expectedSignature = 'sha256=' . hash_hmac('sha256', $this->getContent(), $appSecret);

        return hash_equals($expectedSignature, $signature);
    }

    /**
     * Get the validation rules that apply to the incoming Meta webhook payload.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'object' => ['required', 'string', 'in:whatsapp_business_account'],
            'entry' => ['required', 'array', 'min:1'],
            'entry.*.changes' => ['required', 'array'],
            'entry.*.changes.*.field' => ['required', 'string'],
            'entry.*.changes.*.value' => ['required', 'array'],
        ];
    }
}
