<?php

namespace App\Services\WhatsApp;

/**
 * WhatsApp W1: the fixed message templates (English, decision 2026-12-11) the app creates on every connected store's
 * WhatsApp Business account. Meta must approve a template before a business-started message can use it.
 * 2026-12-16 (user decision, option A): a fourth one, REVIEW_TEXT - the review request WITH the suggested review in the
 * message. REVIEW (link only) stays for a review request without a suggestion. A store that connected before gets the new
 * one from "Refresh" in Settings → WhatsApp (TemplateService::sync submits what Meta does not have yet).
 * The texts are fixed: a changed text needs a new template name (Meta reviews it again). Meta may change the category it
 * was submitted with (e.g. UTILITY to MARKETING); the app keeps the category Meta assigned (TemplateService).
 * The values ({{1}}, {{2}}...) are filled in when sending (W2-W4), in the order of 'examples'.
 */
class TemplateCatalog
{
    public const LANGUAGE = 'en';

    public const INVOICE = 'invoice';
    public const REVIEW = 'review';
    public const REVIEW_TEXT = 'review_text';
    public const COUPON = 'coupon';

    /** Meta's limit for a template body, also once its values are filled in (else the message fails, error 132005). */
    public const BODY_MAX_LENGTH = 1024;

    /** @return array<string, array{name: string, category: string, document_header: bool, body: string, examples: string[]}> */
    public static function all(): array
    {
        return [
            // {{1}} customer name, {{2}} shop name, {{3}} order number; the invoice PDF is the document header.
            self::INVOICE => [
                'name' => 'dukaandar_invoice',
                'category' => 'UTILITY',
                'document_header' => true,
                'body' => "Hello {{1}}, thank you for shopping at {{2}}.\n\nYour invoice for order {{3}} is attached to this message.",
                'examples' => ['Asha', 'Sharma Fashion', 'ORD-0001'],
            ],
            // {{1}} customer name, {{2}} order number, {{3}} shop name, {{4}} the shop's Google review link.
            self::REVIEW => [
                'name' => 'dukaandar_review_request',
                'category' => 'UTILITY',
                'document_header' => false,
                'body' => "Hi {{1}}, thank you for your order {{2}} from {{3}}.\n\nWe would love to hear about your experience. "
                    . "Please leave us a review here: {{4}}\n\nThank you for your support!",
                'examples' => ['Asha', 'ORD-0001', 'Sharma Fashion', 'https://g.page/r/sharma-fashion/review'],
            ],
            // {{1}} customer name, {{2}} order number, {{3}} shop name, {{4}} the suggested review (one line),
            // {{5}} the review suggestion's page (/r/{token}: copy the review, then open the Google link).
            self::REVIEW_TEXT => [
                'name' => 'dukaandar_review_with_text',
                'category' => 'UTILITY',
                'document_header' => false,
                'body' => "Hi {{1}}, thank you for your order {{2}} from {{3}}.\n\nWe would love to hear about your experience. "
                    . "Here is a short review you can use or change:\n\n\"{{4}}\"\n\nCopy it and post it here: {{5}}\n\n"
                    . "Thank you for your support!",
                'examples' => ['Asha', 'ORD-0001', 'Sharma Fashion',
                    'Really enjoyed shopping at Sharma Fashion. The Cotton Kurta looks great and the quality feels premium.',
                    'https://example.com/r/k3J9xQ2mT7vB1nZ8pL4wR6yC'],
            ],
            // {{1}} customer name, {{2}} shop name, {{3}} coupon code, {{4}} the discount, {{5}} valid until.
            self::COUPON => [
                'name' => 'dukaandar_coupon',
                'category' => 'MARKETING',
                'document_header' => false,
                'body' => "Hi {{1}}, here is a special coupon from {{2}} for your next purchase.\n\nCoupon code: {{3}}\n"
                    . "Discount: {{4}}\nValid until: {{5}}\n\nShow this code when you order. See you soon!",
                'examples' => ['Asha', 'Sharma Fashion', 'FEST10', '10% off', '31 Dec 2026'],
            ],
        ];
    }

    /** WhatsApp W2: the text the customer receives - the body with its values filled in (for the order page's preview). */
    public static function preview(string $purpose, array $params): string
    {
        $replace = [];
        foreach (array_values($params) as $i => $value) {
            $replace['{{' . ($i + 1) . '}}'] = (string) $value;
        }

        return strtr(self::all()[$purpose]['body'], $replace);
    }

    /** The Graph API body that submits a template; $headerHandle is the sample document of a document-header template. */
    public static function payload(string $purpose, ?string $headerHandle = null): array
    {
        $template = self::all()[$purpose];
        $components = [];
        if ($template['document_header']) {
            $components[] = ['type' => 'HEADER', 'format' => 'DOCUMENT', 'example' => ['header_handle' => [$headerHandle]]];
        }
        $components[] = ['type' => 'BODY', 'text' => $template['body'], 'example' => ['body_text' => [$template['examples']]]];

        return [
            'name' => $template['name'],
            'language' => self::LANGUAGE,
            'category' => $template['category'],
            'components' => $components,
        ];
    }
}
