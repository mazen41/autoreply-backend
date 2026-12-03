<?php

namespace App\Support;

/**
 * Outbound messages sent by automation rather than by a human agent.
 *
 * is_ai is not used for this: deterministic replies are written with is_ai = false so that
 * AI-context lookups (which read the previous is_ai = true message) are unaffected. Reports
 * and analytics use this list to keep those replies out of "human" and "AI" counts.
 */
final class AutomatedMessageSources
{
    /** Campaign and workflow sends. */
    public const CAMPAIGN = ['campaign', 'email_campaign', 'sequence', 'automation', 'proactive'];

    /** Deterministic replies written by ProcessAutoReply without a model call. */
    public const DETERMINISTIC = [
        'ai_hours_routing',
        'ai_product_image',
        'attachment_without_text',
        'away_message',
        'catalog_unavailable',
        'checkout_cancelled',
        'commerce_order_confirmation',
        'commerce_order_fields_required',
        'commerce_order_number_missing',
        'commerce_order_submission_unconfirmed',
        'escalation',
        'handoff_holding_reply',
        'rate_limit',
        'salla_checkout_fields_required',
        'salla_checkout_option_required',
        'salla_checkout_product_required',
        'salla_connection_unresolved',
        'salla_discount_objection',
        'salla_order_already_recorded',
        'salla_order_confirmation_disabled',
        'salla_order_status',
        'salla_order_submission_unconfirmed',
        'salla_order_summary',
        'salla_policy_not_configured',
        'salla_product_catalog_list',
        'salla_product_details_unavailable',
        'salla_product_no_exact_match',
        'salla_shipping_quote_unavailable',
        'salla_variant_price_unavailable',
        'send_failure_fallback',
    ];

    /** @return list<string> */
    public static function all(): array
    {
        return array_values(array_unique(array_merge(self::CAMPAIGN, self::DETERMINISTIC)));
    }

    public static function isAutomated(?string $source): bool
    {
        return $source !== null && $source !== '' && in_array($source, self::all(), true);
    }
}
