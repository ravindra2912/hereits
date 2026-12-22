<?php

namespace App\Services;

use App\Models\AppointmentBooking;
use App\Models\Business;
use App\Models\BusinessInquiry;
use App\Models\Order;
use Carbon\Carbon;

class WhatsAppMessageContentService
{
    /**
     * Build formatted WhatsApp interactive CTA URL content and matching Meta template payload
     * for a business inquiry alert.
     *
     * @return array{
     *     template_name: string,
     *     template_language: string,
     *     body_text: string,
     *     footer_text: string,
     *     button_text: string,
     *     button_url: string,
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

        $bodyText = implode("\n", [
            "📩 *New {$inquiryTitle}*",
            "🏪 *Business:* {$businessName}",
            '',
            "👤 *Customer:* {$customerName}",
            "📞 *Contact:* {$customerContact}",
            "🛍️ *Items:* {$itemsSummary}",
            "📌 *Subject:* {$subjectSummary}",
            "💬 *Message:* {$messageSummary}",
            '',
            'Tap below to view & manage this inquiry.',
        ]);

        return $this->buildTemplatePayload(
            templateKey: 'inquiry_alert',
            defaultButtonText: 'Manage Inquiry',
            bodyText: $bodyText,
            buttonUrl: route('business.inquiries.index'),
            bodyParameters: [
                $inquiryTitle,
                $businessName,
                $customerName,
                $customerContact,
                $itemsSummary,
                $subjectSummary,
                $messageSummary,
            ],
            buttonUrlParam: (string) $inquiry->id
        );
    }

    /**
     * Build formatted WhatsApp content for a Business-side order alert (creation or status change).
     *
     * @return array<string, mixed>
     */
    public function buildOrderBusinessAlert(Order $order, Business $business, string $event, string $buttonUrl): array
    {
        $orderRef = $this->sanitizeParam((string) ($order->invoice_number ?: $order->id));
        $heading = $event === 'status_updated'
            ? "Order Status Updated (#{$orderRef})"
            : "New Order Received (#{$orderRef})";

        $businessName = $this->sanitizeParam((string) $business->name);
        $customerName = $this->sanitizeParam((string) ($order->customer_name ?: 'Customer'));
        $customerContact = $this->sanitizeParam((string) ($order->customer_contact ?: 'N/A'));
        $orderType = $this->sanitizeParam($this->formatStatusLabel((string) ($order->order_type ?: 'store')));
        $totalAmount = $this->sanitizeParam('₹' . number_format((float) $order->total, 2));
        $statusLabel = $this->sanitizeParam($this->formatStatusLabel((string) $order->order_status));

        $bodyText = implode("\n", [
            "🛒 *{$heading}*",
            "🏪 *Business:* {$businessName}",
            '',
            "👤 *Customer:* {$customerName}",
            "📞 *Contact:* {$customerContact}",
            "📦 *Order Type:* {$orderType}",
            "💰 *Total Amount:* {$totalAmount}",
            "📌 *Status:* {$statusLabel}",
            '',
            'Tap below to view & manage this order.',
        ]);

        return $this->buildTemplatePayload(
            templateKey: 'order_business_alert',
            defaultButtonText: 'View Order',
            bodyText: $bodyText,
            buttonUrl: $buttonUrl,
            bodyParameters: [
                $heading,
                $businessName,
                $customerName,
                $customerContact,
                $orderType,
                $totalAmount,
                $statusLabel,
            ],
            buttonUrlParam: (string) $order->id
        );
    }

    /**
     * Build formatted WhatsApp content for a Customer-side order alert (creation or status change).
     *
     * @return array<string, mixed>
     */
    public function buildOrderCustomerAlert(Order $order, Business $business, string $event, string $buttonUrl): array
    {
        $orderRef = $this->sanitizeParam((string) ($order->invoice_number ?: $order->id));
        $heading = $event === 'status_updated'
            ? "Order Status Updated (#{$orderRef})"
            : "Order Placed Successfully (#{$orderRef})";

        $businessName = $this->sanitizeParam((string) $business->name);
        $customerName = $this->sanitizeParam((string) ($order->customer_name ?: 'Customer'));
        $orderType = $this->sanitizeParam($this->formatStatusLabel((string) ($order->order_type ?: 'store')));
        $totalAmount = $this->sanitizeParam('₹' . number_format((float) $order->total, 2));
        $statusLabel = $this->sanitizeParam($this->formatStatusLabel((string) $order->order_status));

        $bodyText = implode("\n", [
            "🛍️ *{$heading}*",
            "🏪 *Store:* {$businessName}",
            '',
            "👤 *Customer:* {$customerName}",
            "📦 *Order Type:* {$orderType}",
            "💰 *Total Amount:* {$totalAmount}",
            "📌 *Status:* {$statusLabel}",
            '',
            'Tap below to track your order.',
        ]);

        return $this->buildTemplatePayload(
            templateKey: 'order_customer_alert',
            defaultButtonText: 'View Order',
            bodyText: $bodyText,
            buttonUrl: $buttonUrl,
            bodyParameters: [
                $heading,
                $businessName,
                $customerName,
                $orderType,
                $totalAmount,
                $statusLabel,
            ],
            buttonUrlParam: (string) $order->id
        );
    }

    /**
     * Build formatted WhatsApp content for a Business-side appointment alert (creation or status change).
     *
     * @return array<string, mixed>
     */
    public function buildAppointmentBusinessAlert(
        AppointmentBooking $appointment,
        Business $business,
        string $event,
        string $buttonUrl
    ): array {
        $tokenRef = $this->sanitizeParam((string) ($appointment->token_number ?: $appointment->id));
        $heading = $event === 'status_updated'
            ? "Appointment Status Updated (#{$tokenRef})"
            : "New Appointment Booking (#{$tokenRef})";

        $businessName = $this->sanitizeParam((string) $business->name);
        $customerName = $this->sanitizeParam((string) ($appointment->user_name ?: $appointment->user?->first_name ?: 'Customer'));
        $customerContact = $this->sanitizeParam((string) ($appointment->user_contact ?: $appointment->user?->contact ?: 'N/A'));
        $expertName = $this->sanitizeParam((string) ($appointment->expert?->user?->name ?: 'Assigned Expert'));
        $schedule = $this->formatAppointmentSchedule($appointment);
        $statusLabel = $this->sanitizeParam($this->formatStatusLabel((string) $appointment->status));

        $bodyText = implode("\n", [
            "📅 *{$heading}*",
            "🏪 *Business:* {$businessName}",
            '',
            "👤 *Customer:* {$customerName}",
            "📞 *Contact:* {$customerContact}",
            "👨‍⚕️ *Expert:* {$expertName}",
            "🕒 *Schedule:* {$schedule}",
            "📌 *Status:* {$statusLabel}",
            '',
            'Tap below to view booking details.',
        ]);

        return $this->buildTemplatePayload(
            templateKey: 'appointment_business_alert',
            defaultButtonText: 'View Booking',
            bodyText: $bodyText,
            buttonUrl: $buttonUrl,
            bodyParameters: [
                $heading,
                $businessName,
                $customerName,
                $customerContact,
                $expertName,
                $schedule,
                $statusLabel,
            ],
            buttonUrlParam: (string) $appointment->id
        );
    }

    /**
     * Build formatted WhatsApp content for a Customer-side appointment alert (creation or status change).
     *
     * @return array<string, mixed>
     */
    public function buildAppointmentCustomerAlert(
        AppointmentBooking $appointment,
        Business $business,
        string $event,
        string $buttonUrl
    ): array {
        $tokenRef = $this->sanitizeParam((string) ($appointment->token_number ?: $appointment->id));
        $heading = $event === 'status_updated'
            ? "Appointment Status Updated (#{$tokenRef})"
            : "Appointment Booked (#{$tokenRef})";

        $businessName = $this->sanitizeParam((string) $business->name);
        $customerName = $this->sanitizeParam((string) ($appointment->user_name ?: $appointment->user?->first_name ?: 'Customer'));
        $expertName = $this->sanitizeParam((string) ($appointment->expert?->user?->name ?: 'Our Specialist'));
        $schedule = $this->formatAppointmentSchedule($appointment);
        $statusLabel = $this->sanitizeParam($this->formatStatusLabel((string) $appointment->status));

        $bodyText = implode("\n", [
            "📅 *{$heading}*",
            "🏪 *Business:* {$businessName}",
            '',
            "👤 *Customer:* {$customerName}",
            "👨‍⚕️ *Expert:* {$expertName}",
            "🕒 *Schedule:* {$schedule}",
            "📌 *Status:* {$statusLabel}",
            '',
            'Tap below to view your booking.',
        ]);

        return $this->buildTemplatePayload(
            templateKey: 'appointment_customer_alert',
            defaultButtonText: 'View Booking',
            bodyText: $bodyText,
            buttonUrl: $buttonUrl,
            bodyParameters: [
                $heading,
                $businessName,
                $customerName,
                $expertName,
                $schedule,
                $statusLabel,
            ],
            buttonUrlParam: (string) $appointment->id
        );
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

        return "Powered by {$brandName}";
    }

    /**
     * Shared payload builder ensuring interactive CTA URL messages and Meta templates stay aligned.
     *
     * @param array<int, string> $bodyParameters
     * @return array{
     *     template_name: string,
     *     template_language: string,
     *     body_text: string,
     *     footer_text: string,
     *     button_text: string,
     *     button_url: string,
     *     template_components: array<int, array<string, mixed>>
     * }
     */
    private function buildTemplatePayload(
        string $templateKey,
        string $defaultButtonText,
        string $bodyText,
        string $buttonUrl,
        array $bodyParameters,
        string $buttonUrlParam
    ): array {
        $template = config("whatsappTemplate.{$templateKey}", []);
        $templateComponents = $this->buildBodyComponents($bodyParameters);

        if (($template['button_type'] ?? null) === 'url') {
            $templateComponents[] = [
                'type' => 'button',
                'sub_type' => 'url',
                'index' => '0',
                'parameters' => [
                    ['type' => 'text', 'text' => $this->sanitizeParam($buttonUrlParam)],
                ],
            ];
        }

        return [
            'template_name' => (string) ($template['name'] ?? ''),
            'template_language' => (string) ($template['language'] ?? 'en_in'),
            'body_text' => $bodyText,
            'footer_text' => $this->footer(),
            'button_text' => (string) ($template['button_text'] ?? $defaultButtonText),
            'button_url' => $buttonUrl,
            'template_components' => $templateComponents,
        ];
    }

    private function formatAppointmentSchedule(AppointmentBooking $appointment): string
    {
        $datePart = !empty($appointment->booking_date)
            ? Carbon::parse($appointment->booking_date)->format('d M Y')
            : 'N/A';

        if (!empty($appointment->slot_start_time)) {
            $timePart = Carbon::parse($appointment->slot_start_time)->format('h:i A');
            return $this->sanitizeParam("{$datePart}, {$timePart}");
        }

        return $this->sanitizeParam("{$datePart} (Token #{$appointment->token_number})");
    }

    private function formatStatusLabel(string $status): string
    {
        return match (strtolower(trim($status))) {
            'cancel', 'canceled' => 'Cancelled',
            'cancel_by_user', 'canceled_by_user' => 'Cancelled by Customer',
            default => ucwords(str_replace('_', ' ', strtolower(trim($status)))),
        };
    }
}
