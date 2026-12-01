<?php

namespace App\Services;

/**
 * Keeps the customer's confirmation path consistent with the order summary.
 * The model may not ask for a "YES" of its own while a summary is pending,
 * and a placeholder phone is never silently accepted.
 */
class ConfirmationGuard
{
    public const CONFIRM_INSTRUCTION = 'Reply "confirm order" to place your order, or "cancel" to stop.';

    public static function replaceModelConfirmation(string $reply, ?string $confirmationState, bool $customerConfirmed, bool $summarySent = true, string $language = 'other'): string
    {
        if ($confirmationState !== 'confirmation_pending' || $customerConfirmed) {
            return $reply;
        }

        // Our own deterministic summary is left alone.
        if (stripos($reply, 'order summary') !== false) {
            return $reply;
        }

        if (preg_match('/\b(?:yes|confirm|submit)\b/i', $reply) === 1) {
            // The confirm line is only valid after a summary was actually delivered.
            if (!$summarySent) {
                return $language === 'arabic'
                    ? 'من فضلك أرسل تفاصيل الطلب الناقصة أولاً، وبعدها أعرض عليك ملخص الطلب للتأكيد.'
                    : 'Please send the missing order details first, and I will show you the order summary to confirm.';
            }
            return self::CONFIRM_INSTRUCTION;
        }

        return $reply;
    }

    public static function placeholderPhoneReply(string $customerText): ?string
    {
        if (preg_match('/\[\s*phone\s*\]/i', $customerText) === 1) {
            return 'Please send your phone number (digits only, with country code if you can) so I can complete your order summary.';
        }

        return null;
    }

    /** Reply for an attachment the bot cannot read (no text, no media stored). */
    public static function attachmentWithoutTextReply(bool $arabic): string
    {
        return $arabic
            ? 'وصلتني الصورة أو المرفق لكن مش قادر أقرأه. اكتبلي طلبك أو التفاصيل اللي محتاجها من فضلك.'
            : "I received your attachment, but I can't read it. Please type your request or the details you need.";
    }

    /**
     * Prevent the model from claiming a completed action (order placed, booking
     * confirmed, refund issued, etc.) unless a real backend action succeeded in
     * this same turn.
     *
     * @param string   $reply          The model's reply before sending.
     * @param bool     $hasRealOrderId   True only when this turn received a provider order ID.
     * @param string   $language       'arabic' or anything else for English.
     * @param string[] $successfulActions Action types that completed in this turn.
     * @return string  Original reply, or a safe fallback.
     */
    public static function blockUngroundedActionClaim(
        string $reply,
        bool $hasRealOrderId,
        string $language = 'other',
        array $successfulActions = []
    ): string {
        $lower = mb_strtolower($reply);
        // A negative status statement is evidence that the action did NOT
        // happen, not a claim that it did. Mask only the negated action phrase
        // before checking completion patterns, so a separate positive claim in
        // the same reply still gets caught.
        $lower = preg_replace([
            '/\b(?:your\s+|the\s+)?(?:order|purchase)\b[^.!?\n]{0,90}\b(?:has\s+)?(?:not|hasn\x27t|hasn’t|wasn\x27t|wasn’t|was\s+not)\s+(?:yet\s+)?(?:been\s+)?(?:placed|created|submitted|confirmed|processed|completed)\b/iu',
            '/\b(?:i|we)\s+(?:(?:have|has)\s+)?(?:not|haven\x27t|hasn\x27t|haven’t|hasn’t)\s+(?:yet\s+)?(?:placed|created|submitted|confirmed|processed|completed)\b[^.!?\n]{0,35}\b(?:your\s+|the\s+)?(?:order|purchase)\b/iu',
            '/\b(?:not|never)\s+(?:yet\s+)?(?:placed|created|submitted|confirmed|processed|completed)\s+(?:your\s+|the\s+)?(?:order|purchase)\b/iu',
            '/لم\s+يتم\s+(?:إرسال|ارسال|تأكيد|تاكيد|إنشاء|انشاء|تسجيل|تجهيز|إتمام|اتمام)\s*(?:ال)?(?:طلب|الطلب)/u',
            '/لم\s+(?:أ|ا)(?:رسل|كد|كد|نشئ|سجل|جهز|تمم)\s*(?:ال)?(?:طلب|الطلب)/u',
        ], ' ', $lower) ?? $lower;

        $claimTypes = [
            'order' => '/(?:\border\s*(?:number|no\.?|id)\s*(?:is|:)?\s*#?\d{5,}|awaiting review|waiting for review|\b(?:order|purchase)\b[^.!?\n]{0,70}\b(?:placed|created|submitted|confirmed|processed|completed|done)\b|\b(?:placed|created|submitted)\b[^.!?\n]{0,30}\border\b|تم\s*(?:تأكيد|إنشاء|تسجيل|استلام|تجهيز|إتمام)\s*(?:ال)?(?:طلب|الطلب)?|(?:طلبك|الطلب)\s*(?:اتأكد|تأكد|اتسجل|اتعمل|تم))/u',
            // Only match an assertion that cancellation is already complete.
            // Requests, offers, and instructions containing “cancel” are not claims.
            'cancel' => '/(?:\b(?:(?:your|the)\s+)?(?:order|booking|appointment|subscription)\s+(?:(?:has\s+been|has\s+now\s+been|was|is(?:\s+now)?)\s+cancel(?:led|ed))\b|\b(?:cancelled|canceled)\s+(?:(?:your|the)\s+)?(?:order|booking|appointment|subscription)\b|\bi\s+(?:have\s+)?cancelled\s+(?:(?:your|the)\s+)?(?:order|booking|appointment|subscription)\b|تم\s*(?:إلغاء|الغاء)\s*(?:ال)?(?:طلب|حجز|موعد)|(?:اتلغى|أُلغي)\s*(?:ال)?(?:طلب|حجز|موعد))/u',
            'refund' => '/(?:\b(?:refund|refunded|money back)\b|تم\s*(?:استرداد|رد)\s*(?:المبلغ|الفلوس)?)/u',
            // Match explicit completed changes, not questions/prompts about updating.
            'update' => '/(?:\b(?:(?:your|the)\s+)?(?:order|address|account|profile|record|details)\s+(?:has\s+been|have\s+been|was|were)\s+(?:updated|changed|saved)\b|\b(?:i\s+(?:have\s+)?|we\s+(?:have\s+)?)?(?:updated|changed|saved)\s+(?:(?:your|the)\s+)?(?:order|address|account|profile|record|details)\b|تم\s*(?:تحديث|تعديل|حفظ)\s*(?:بيانات|عنوان|حساب|ملف)(?:ك|ك\s+)?)/u',
            'booking' => '/(?:\b(?:booking|appointment|reservation)\b[^.!?\n]{0,50}\b(?:booked|confirmed|created|scheduled|done|complete)\b|\b(?:booked|confirmed|scheduled)\b[^.!?\n]{0,30}\b(?:appointment|reservation)\b|تم\s*(?:تأكيد|إنشاء|حجز)\s*(?:الموعد|الحجز))/u',
            'create' => '/(?:\b(?:i(?:\s+have|\x27ve)?\s+)?(?:successfully\s+)?created\s+(?:it|that|this|your|the)\b|\bcreated\s+successfully\b|تم\s*(?:إنشاء|تجهيز|إعداد)\s*(?:لك|بنـجاح)?)/u',
            'confirm' => '/(?:\b(?:is|has been|was)\s+confirmed\b|\bconfirmed\s+(?:successfully|for you|it|that)\b|تم\s*تأكيد\b)/u',
            'generic' => '/(?:\b(?:successfully completed|has been completed|is now complete|done successfully|all done|that\x27s done|it\x27s done)\b|تم\s*(?:بنجاح|اكتمال))/u',
        ];

        foreach ($claimTypes as $action => $pattern) {
            if (!preg_match($pattern, $lower)) continue;

            $grounded = $action === 'order' && $hasRealOrderId;
            $matchingAction = match ($action) {
                'order' => ['create_order', 'place_order'],
                'cancel' => ['cancel_order', 'cancel_booking'],
                'refund' => ['refund_order', 'issue_refund'],
                'update' => ['update_customer', 'update_address', 'update_order'],
                'booking' => ['book_appointment', 'create_booking'],
                'create' => ['create_order', 'create_booking', 'create_ticket', 'create_record'],
                'confirm' => ['confirm_order', 'confirm_booking', 'book_appointment'],
                'generic' => [],
                default => [],
            };
            $grounded = $grounded || (bool) array_intersect($matchingAction, $successfulActions);
            if ($grounded) continue;

            \Illuminate\Support\Facades\Log::warning(
                'ConfirmationGuard: blocked ungrounded action claim in model reply',
                ['claim_type' => $action]
            );
            return $language === 'arabic'
                ? 'عذراً، لم أتمكن من إتمام الإجراء بعد. لم يتم تغيير أي شيء. أقدر أساعدك تجرّب مرة تانية أو أوصلك بفريق الدعم.'
                : 'Sorry, I could not complete that action yet, so nothing has been changed. I can help you try again or connect you with the support team.';
        }

        return $reply;
    }

    /**
     * Block any claim that an item was added to the order when the saved
     * checkout state does not hold that product for this store.
     */
    public static function blockUnsavedItemClaim(string $reply, bool $itemSaved, string $language = 'other'): string
    {
        if ($itemSaved) {
            return $reply;
        }

        $claimsAdded = preg_match(
            '/\badded\b[^.!?\n]{0,50}\b(?:to\s+(?:your|the)\s+(?:order|cart|basket))\b|\bi\s+(?:have\s+)?added\b[^.!?\n]{0,40}\b(?:order|cart|basket)\b|تم\s*(?:إضافة|اضافة)[^.!?\n]{0,40}(?:الطلب|السلة)|أضفت[^.!?\n]{0,40}(?:الطلب|السلة)|اضفت[^.!?\n]{0,40}(?:الطلب|السلة)/iu',
            $reply
        ) === 1;

        if (!$claimsAdded) {
            return $reply;
        }

        \Illuminate\Support\Facades\Log::warning('ConfirmationGuard: blocked unsaved item claim', [
            'claim_type' => 'item_added',
        ]);

        return $language === 'arabic'
            ? 'لم أضف المنتج إلى طلبك بعد. أرسل رقم المنتج من القائمة أو اسمه بالضبط حتى أختاره لك.'
            : "I haven't added that item to your order yet. Please reply with its list number or exact name so I can select it.";
    }

    /** Block order-progress promises unless this turn created a real order. */
    public static function blockUngroundedOrderProgressClaim(string $reply, bool $orderCreatedThisTurn, string $language = 'other'): string
    {
        if ($orderCreatedThisTurn) {
            return $reply;
        }

        $claimsProgress = preg_match(
            "~\\b(?:finali[sz]e|process|submit|complete)\\s+(?:your|the)\\s+order\\b|"
            . "\\bwe(?:'ll|\\s+will)\\s+keep\\s+you\\s+updated\\b|"
            . "\\bi(?:'ll|\\s+will)\\s+keep\\s+you\\s+updated\\b|"
            . "\\bwe(?:'ll|\\s+will)\\s+(?:contact|update)\\s+you\\s+(?:shortly|soon|once)\\b|"
            . "(?:سنوافيك|سنبقيك|راح\\s+نوافيك|هنبقيك|هنتابع\\s+معاك).{0,30}(?:الطلب|طلبك|المستجدات|التفاصيل)|"
            . "(?:جار[ٍي]?|يتم)\\s*(?:تجهيز|معالجة|إتمام|انهاء|إنهاء)\\s*(?:ال)?طلبك~iu",
            $reply
        ) === 1;

        if (!$claimsProgress) {
            return $reply;
        }

        \Illuminate\Support\Facades\Log::warning('ConfirmationGuard: blocked ungrounded order progress promise');
        return $language === 'arabic'
            ? 'لم يتم إرسال الطلب بعد. أقدر أساعدك في إكماله؛ راجع ملخص الطلب وأرسل «تأكيد الطلب» عندما تكون جاهزًا.'
            : 'Your order has not been submitted yet. Please review the order summary and reply “confirm order” when you are ready.';
    }
}
