<?php

namespace App\Services;

use App\Models\CommerceOrderAttempt;
use App\Models\Conversation;
use Carbon\Carbon;

class OrderClaimGuard
{
    /** Validate any completion claim against the current, confirmed checkout. */
    public function inspect(Conversation $conversation, string $reply, array $checkoutState, array $missingFields, string $language = 'english'): array
    {
        $claimsCompletion = (bool) preg_match(
            '/\b(?:your\s+|the\s+)?order(?:\s+for\b[^\r\n.!?]{0,120})?\s+(?:(?:has|was)\s+been\s+|(?:is|was)\s+)?(?:now\s+)?(?:being\s+)?(?:placed|submitted|confirmed|processed|processing|created)\b|\bplaced\s+(?:your|the)\s+order\b|\bsuccessfully\s+placed\b|\border\s+(?:is\s+)?complete\b|(?:تم\s+(?:تسجيل|إنشاء|انشاء|تأكيد|تاكيد|طلب)|طلبك\s+(?:اتسجل|تسجل|تم))\s*(?:طلبك|الطلب)?/ui',
            $reply
        );

        $askedKnownField = $this->askedForKnownField($reply, $checkoutState);
        $attempt = $claimsCompletion ? $this->matchingCompletedAttempt($conversation, $checkoutState) : null;
        $orderPresent = $attempt !== null;

        if ($claimsCompletion && !$orderPresent) {
            // No order attempt exists, so the claim is unsupported. Say the order
            // has not been submitted and ask for what is missing, or review the
            // summary. Never escalate for an order that was not attempted.
            return [
                'allowed' => false,
                'blocked' => true,
                'requires_handoff' => false,
                'decision' => 'blocked',
                'claims_completion' => true,
                'order_record_present' => false,
                'reason' => $missingFields ? 'missing_' . $missingFields[0] : 'no_matching_completed_order',
                'should_send_order_summary' => $missingFields === [],
                'replacement' => $this->replacement($missingFields, $language),
            ];
        }

        if ($askedKnownField !== null) {
            return [
                'allowed' => false,
                'blocked' => true,
                'requires_handoff' => false,
                'decision' => 'replaced',
                'claims_completion' => false,
                'order_record_present' => $orderPresent,
                'reason' => 'asks_known_' . $askedKnownField,
                // With no missing checkout fields, the right recovery is to
                // show the deterministic summary again, not claim that an
                // order submission failed before it was attempted.
                'should_send_order_summary' => $missingFields === [],
                'replacement' => $this->replacement($missingFields, $language),
            ];
        }

        return [
            'allowed' => true,
            'blocked' => false,
            'requires_handoff' => false,
            'decision' => 'allowed',
            'claims_completion' => $claimsCompletion,
            'order_record_present' => $orderPresent,
            'reason' => $claimsCompletion ? 'matching_completed_order' : 'no_completion_claim',
            'replacement' => null,
        ];
    }

    private function matchingCompletedAttempt(Conversation $conversation, array $state): ?CommerceOrderAttempt
    {
        $connectionId = (int) ($state['commerce_channel_id'] ?? $state['order_connection_id'] ?? 0);
        $productId = (string) ($state['commerce_external_id'] ?? $state['salla_product_id'] ?? '');
        $variantId = (string) ($state['commerce_variant_id'] ?? '');
        $sallaOptions = $state['salla_options'] ?? [];
        $optionsFingerprint = json_encode(
            is_array($sallaOptions) ? $sallaOptions : [],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        ) ?: '[]';
        $phone = preg_replace('/\D+/', '', (string) ($state['phone'] ?? $state['customer_phone'] ?? ''));
        $address = mb_strtolower(trim((string) ($state['address'] ?? $state['customer_address'] ?? '')));
        $summarySentAt = $state['confirmation_summary_sent_at'] ?? null;

        if ($connectionId < 1 || $productId === '' || $phone === '' || $address === '' || !$summarySentAt) {
            return null;
        }

        try {
            $summaryTime = Carbon::parse($summarySentAt);
        } catch (\Throwable) {
            return null;
        }

        $fingerprints = [hash('sha256', implode('|', [
            $connectionId,
            $productId,
            $variantId,
            $optionsFingerprint,
            $phone,
            $address,
        ]))];

        // Keep orders created before option-aware fingerprints readable. Do
        // not use these fallbacks when this checkout selected options: doing
        // so could match a different product size/variant order.
        if ($sallaOptions === [] || $sallaOptions === null) {
            $fingerprints[] = hash('sha256', implode('|', [$connectionId, $productId, $variantId, $phone, $address]));
            if ($variantId === '') {
                $fingerprints[] = hash('sha256', implode('|', [$connectionId, $productId, $phone, $address]));
            }
        }

        return CommerceOrderAttempt::query()
            ->where('business_id', $conversation->business_id)
            ->where('conversation_id', $conversation->id)
            ->where('connection_id', $connectionId)
            ->whereIn('checkout_fingerprint', $fingerprints)
            ->where('status', 'completed')
            ->whereNotNull('external_order_id')
            ->where('external_order_id', '!=', '')
            ->where('created_at', '>=', $summaryTime)
            ->latest('created_at')
            ->first();
    }

    private function askedForKnownField(string $reply, array $state): ?string
    {
        $patterns = [
            'full_name' => '/\b(?:what\s+(?:is|\x27s)|could\s+you|can\s+you|please|kindly|provide|share|send|tell\s+me)\b.{0,35}\b(?:your\s+)?(?:full\s+)?name\b\s*[?\x{061F}]?|\bwho\s+should\s+(?:i|we)\s+(?:address|put)\b|(?:اسمك\s*\x{061F}?|الاسم الكامل)/ui',
            'phone' => '/\b(?:what\s+(?:is|\x27s)|could\s+you|can\s+you|please|kindly|provide|share|send|tell\s+me)\b.{0,35}\b(?:phone|mobile|telephone)(?:\s+number)?\b|\bwhat\s+is\s+your\s+(?:phone|mobile)\b|(?:رقم هاتفك|رقم جوالك)/ui',
            'address' => '/\b(?:what\s+(?:is|\x27s)|could\s+you|can\s+you|please|kindly|provide|share|send|tell\s+me)\b.{0,35}\b(?:delivery\s+)?address\b|\bwhere\s+should\s+(?:i|we)\s+(?:deliver|send)\b|(?:عنوانك|عنوان التوصيل)/ui',
        ];

        foreach ($patterns as $field => $pattern) {
            $value = $state[$field] ?? ($field === 'phone' ? ($state['customer_phone'] ?? null) : null);
            if (empty($value) || !preg_match($pattern, $reply)) {
                continue;
            }

            // A reply that already restates the known value (for example an
            // order summary listing "Name: Mazen Hossny" before asking the
            // customer to confirm) is NOT the AI asking for that field again —
            // it is confirming/echoing it. Only flag a genuine re-ask.
            if ($this->replyRestatesValue($reply, $value)) {
                continue;
            }

            return $field;
        }

        return null;
    }

    /** Whether the known field value (or its core text) already appears in the reply. */
    private function replyRestatesValue(string $reply, mixed $value): bool
    {
        if (is_array($value)) {
            return false;
        }

        $needle = trim((string) $value);
        if ($needle === '') {
            return false;
        }

        // Compare loosely: strip spacing/punctuation differences (phone
        // formatting, Arabic/English digit variants) so a reformatted but
        // equivalent value still counts as a restatement.
        $normalize = static function (string $text): string {
            $text = mb_strtolower($text);
            return preg_replace('/[\s\-()+.,\x{060C}]+/u', '', $text) ?? $text;
        };

        $normalizedNeedle = $normalize($needle);
        if ($normalizedNeedle === '') {
            return false;
        }

        return mb_stripos($normalize($reply), $normalizedNeedle) !== false;
    }

    private function replacement(array $missingFields, string $language): string
    {
        $labels = [
            'full_name' => 'full name',
            'phone' => 'phone number',
            'address' => 'delivery address',
            'email' => 'email address',
            'postal_code' => 'postal code',
            'geo_coordinates' => 'delivery address details',
            'building_number' => 'building number',
            'block' => 'block number/name',
            'district' => 'district/neighborhood',
            'short_address' => 'short address code',
            'additional_number' => 'additional address number',
            'po_box' => 'P.O. Box number',
        ];

        if ($missingFields !== []) {
            $missing = array_map(fn ($field) => $labels[$field] ?? str_replace('_', ' ', $field), $missingFields);
            if ($language === 'arabic') {
                $arabic = [
                    'full_name' => 'الاسم الكامل', 'phone' => 'رقم الهاتف', 'address' => 'عنوان التوصيل',
                    'email' => 'البريد الإلكتروني', 'postal_code' => 'الرمز البريدي',
                    'geo_coordinates' => 'تفاصيل عنوان التوصيل', 'building_number' => 'رقم المبنى',
                    'block' => 'رقم/اسم البلوك', 'district' => 'الحي',
                    'short_address' => 'العنوان المختصر', 'additional_number' => 'الرقم الإضافي',
                    'po_box' => 'رقم صندوق البريد',
                ];
                $missing = array_map(fn ($field) => $arabic[$field] ?? $field, $missingFields);
                return 'لم يتم إرسال الطلب بعد. من فضلك أرسل: ' . implode('، ', $missing) . '.';
            }
            return 'I have not submitted the order yet. Please send: ' . implode(', ', $missing) . '.';
        }

        if ($language === 'arabic') {
            return 'لم يتم إرسال الطلب بعد. راجع ملخص الطلب وأرسل «تأكيد الطلب» عندما تكون جاهزًا.';
        }
        return 'The order has not been submitted yet. Please review the order summary and reply "confirm order" when you are ready.';
    }
}
