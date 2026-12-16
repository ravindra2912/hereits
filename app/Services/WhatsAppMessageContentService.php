<?php

namespace App\Services;

use App\Models\Business;
use App\Models\BusinessInquiry;

class WhatsAppMessageContentService
{
    /**
     * Build formatted WhatsApp content and Meta template payload for a business inquiry alert.
     *
     * @return array{
     *     template_name: string,
     *     template_language: string,
     *     text_body: string,
     *     template_components: array<int, array<string, mixed>>
     * }
     */
    public function buildInquiryAlert(BusinessInquiry $inquiry, Business $business): array
    {
        $inquiry->loadMissing([
            'sources:id,inquiry_id,source_id,source_type',
            'sources.product:id,name',
            'sources.service:id,name',
        ]);

        $itemNames = $inquiry->sources->map(function ($source) {
            return $source->product?->name ?? $source->service?->name;
        })->filter()->values()->all();

        $typeLabel = match ($inquiry->inquiry_type) {
            BusinessInquiry::TYPE_PRODUCT => 'Product Inquiry',
            BusinessInquiry::TYPE_SERVICE => 'Service Inquiry',
            default => 'Contact Inquiry',
        };

        $customerName = $this->sanitizeParam(
            (string) ($inquiry->isAccepted() ? $inquiry->name : $inquiry->masked_name)
        );
        $customerContact = $this->sanitizeParam(
            (string) ($inquiry->isAccepted() ? $inquiry->contact : $inquiry->masked_contact)
        );

        [$subjectText, $messageText] = $this->extractSubjectAndMessage($inquiry->message);

        $inquiryTitle = $this->sanitizeParam("{$typeLabel} (#{$inquiry->id})");
        $businessName = $this->sanitizeParam((string) $business->name);
        $itemsSummary = $this->sanitizeParam(!empty($itemNames) ? implode(', ', $itemNames) : 'N/A');
        $subjectSummary = $this->sanitizeParam($subjectText);
        $messageSummary = $this->sanitizeParam($messageText);
        $manageUrl = $this->sanitizeParam(route('business.inquiries.index'));

        $textBody = implode("\n", [
            "📩 *New {$inquiryTitle}*",
            "🏪 *Business:* {$businessName}",
            '',
            "👤 *Customer:* {$customerName}",
            "📞 *Contact:* {$customerContact}",
            "🛍️ *Items:* {$itemsSummary}",
            "📌 *Subject:* {$subjectSummary}",
            "💬 *Message:* {$messageSummary}",
            '',
            '🔗 *Manage Inquiry:*',
            $manageUrl,
            '',
            $this->footer(),
        ]);

        $template = config('whatsappTemplate.inquiry_alert', []);

        return [
            'template_name' => (string) ($template['name'] ?? ''),
            'template_language' => (string) ($template['language'] ?? 'en_US'),
            'text_body' => $textBody,
            'template_components' => $this->buildBodyComponents([
                $inquiryTitle,
                $businessName,
                $customerName,
                $customerContact,
                $itemsSummary,
                $subjectSummary,
                $messageSummary,
                $manageUrl,
            ]),
        ];
    }

    /**
     * Build standard Meta Cloud API body component parameters from an ordered list of values.
     *
     * @param array<int, string> $values
     * @return array<int, array<string, mixed>>
     */
    public function buildBodyComponents(array $values): array
    {
        $parameters = array_map(
            fn (string $value): array => [
                'type' => 'text',
                'text' => $this->sanitizeParam($value),
            ],
            array_values($values)
        );

        return [
            [
                'type' => 'body',
                'parameters' => $parameters,
            ],
        ];
    }

    /**
     * Separate an optional "Subject: ..." header line from the inquiry message body.
     *
     * @return array{0: string, 1: string}
     */
    public function extractSubjectAndMessage(?string $rawMessage): array
    {
        $trimmed = trim((string) $rawMessage);
        if ($trimmed === '') {
            return ['N/A', 'N/A'];
        }

        $lines = preg_split('/\r\n|\r|\n/', $trimmed) ?: [];
        $firstLine = trim((string) ($lines[0] ?? ''));

        if (stripos($firstLine, 'Subject:') === 0) {
            $subject = trim(substr($firstLine, strlen('Subject:')));
            $remaining = trim(implode(' ', array_slice($lines, 1)));

            return [
                $subject !== '' ? $subject : 'N/A',
                $remaining !== '' ? $remaining : 'N/A',
            ];
        }

        return ['N/A', $trimmed];
    }

    /**
     * Normalize whitespace so Meta template parameters avoid validation errors
     * and the rendered template matches the text message output.
     */
    public function sanitizeParam(?string $value, string $fallback = 'N/A'): string
    {
        $normalized = trim((string) preg_replace('/\s+/', ' ', (string) $value));

        return $normalized !== '' ? $normalized : $fallback;
    }

    /**
     * Standard Hereits WhatsApp message footer.
     */
    public function footer(): string
    {
        $brandName = (string) config('const.site_setting.name', 'Hereits');

        return "_Powered by {$brandName}_";
    }
}
