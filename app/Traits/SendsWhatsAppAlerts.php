<?php

namespace App\Traits;

use App\Services\WhatsAppService;
use Illuminate\Support\Facades\Log;

trait SendsWhatsAppAlerts
{
    /**
     * Dispatch a formatted alert payload via interactive CTA URL when the 24-hour window is open,
     * otherwise via the configured approved Meta template.
     *
     * @param array{
     *     template_name: string,
     *     template_language: string,
     *     body_text: string,
     *     footer_text: string,
     *     button_text: string,
     *     button_url: string,
     *     template_components: array<int, array<string, mixed>>
     * } $content
     * @return array<string, mixed>
     */
    protected function dispatchWhatsAppAlertContent(
        WhatsAppService $whatsAppService,
        string $recipientPhone,
        array $content
    ): array {
        if ($whatsAppService->isWhatsAppWindowOpen($recipientPhone)) {
            return $whatsAppService->sendInteractiveCtaUrl(
                $recipientPhone,
                $content['body_text'],
                $content['button_text'],
                $content['button_url'],
                $content['footer_text']
            );
        }

        return $whatsAppService->sendTemplate(
            $recipientPhone,
            $content['template_name'],
            $content['template_language'],
            $content['template_components']
        );
    }

    /**
     * Send both business-side and customer-side WhatsApp alerts safely.
     * Returns true if at least one side succeeded.
     *
     * @param array<string, mixed>|null $businessContent
     * @param array<string, mixed>|null $customerContent
     * @param array<string, mixed> $logContext
     */
    protected function dispatchTwoSidedWhatsAppAlerts(
        WhatsAppService $whatsAppService,
        string $businessPhone,
        ?array $businessContent,
        string $customerPhone,
        ?array $customerContent,
        array $logContext = []
    ): bool {
        $targets = [
            'business' => ['phone' => trim($businessPhone), 'content' => $businessContent],
            'customer' => ['phone' => trim($customerPhone), 'content' => $customerContent],
        ];

        $anySent = false;

        foreach ($targets as $side => $target) {
            if ($target['phone'] === '' || empty($target['content'])) {
                continue;
            }

            try {
                $result = $this->dispatchWhatsAppAlertContent(
                    $whatsAppService,
                    $target['phone'],
                    $target['content']
                );

                if (!empty($result['success'])) {
                    $anySent = true;
                } else {
                    Log::warning("WhatsApp {$side} alert failed to send.", array_merge($logContext, [
                        'side' => $side,
                        'recipient' => $target['phone'],
                        'response' => $result,
                    ]));
                }
            } catch (\Throwable $e) {
                Log::error("Error sending WhatsApp {$side} alert: " . $e->getMessage(), array_merge($logContext, [
                    'side' => $side,
                    'recipient' => $target['phone'],
                    'exception' => $e,
                ]));
            }
        }

        return $anySent;
    }
}
