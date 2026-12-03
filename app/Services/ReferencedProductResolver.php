<?php

namespace App\Services;

use App\Models\Channel;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Product;
use App\Models\ProductMessageMap;
use Illuminate\Support\Facades\Log;

class ReferencedProductResolver
{
    /** Resolve a product only from a map in this conversation and its active commerce connection. */
    public function resolve(Message $message, Conversation $conversation, ?Channel $commerceConnection): array
    {
        $content = (string) $message->content;
        $pointer = $this->hasPointer($content);
        $metadata = $message->metadata ?? [];
        $referenceId = $metadata['referenced_platform_message_id'] ?? $metadata['quoted_message_id'] ?? null;
        $channelType = $message->source === 'web_chat'
            ? 'web_chat'
            : (string) ($conversation->channel?->type ?? 'unknown');

        if ($channelType === 'telegram' && $referenceId !== null && !str_contains((string) $referenceId, ':')) {
            $referenceId = (string) $conversation->sender_id . ':' . (string) $referenceId;
        }

        $eligibleConnection = $commerceConnection
            && (int) $commerceConnection->business_id === (int) $conversation->business_id
            && in_array($commerceConnection->type, ['salla', 'shopify', 'woocommerce'], true)
            && $commerceConnection->status === 'connected'
            ? $commerceConnection
            : null;

        $base = [
            'resolution' => 'none',
            'match_method' => $referenceId ? 'quote' : ($channelType === 'gmail' ? 'thread' : 'none'),
            'referenced_platform_message_id' => $referenceId ? (string) $referenceId : null,
            'product' => null,
            'candidates' => [],
            'is_pointer' => $pointer,
            'platform_id_normalized' => false,
        ];

        if (!$eligibleConnection) {
            return $base;
        }

        $query = ProductMessageMap::query()
            ->where('conversation_id', $conversation->id)
            ->where('channel_id', $conversation->channel_id)
            ->where('commerce_channel_id', $eligibleConnection->id)
            ->where('commerce_provider', $eligibleConnection->type);

        $pendingConfirmationMessage = Message::query()
            ->where('conversation_id', $conversation->id)
            ->where('direction', 'outbound')
            ->where(function ($query): void {
                $query->where('is_ai', true)
                    ->orWhereIn('source', [
                        'salla_product_no_exact_match',
                        'salla_product_catalog_list',
                        'salla_checkout_product_required',
                    ]);
            })
            ->where('id', '<', $message->id)
            ->whereNotNull('metadata')
            // Only a message that actually carries pending product state may be
            // the reference point. Otherwise an unrelated AI reply sent after a
            // numbered list hides the list, and a bare "3" falls through to the LLM.
            ->where(function ($query): void {
                $query->whereJsonContainsKey('metadata->pending_product_choices')
                    ->orWhereJsonContainsKey('metadata->pending_product_confirmation');
            })
            ->orderByDesc('id')
            ->first();
        $pendingConfirmation = data_get($pendingConfirmationMessage?->metadata, 'pending_product_confirmation');
        if (is_array($pendingConfirmation)
            && (int) ($pendingConfirmation['commerce_channel_id'] ?? 0) === (int) $eligibleConnection->id) {
            if ($this->matchesPhrase($content, config('referenced_products.negative_phrases', []))) {
                $this->clearPendingConfirmation($pendingConfirmationMessage);
            } elseif ($this->matchesPhrase($content, config('referenced_products.affirmative_phrases', []))) {
                $confirmedMap = (clone $query)
                    ->where('commerce_external_id', (string) ($pendingConfirmation['commerce_external_id'] ?? ''))
                    ->where('created_at', '>=', now()->subMinutes(10))
                    ->latest('id')
                    ->first();
                if ($confirmedMap && $this->mapIsResolvable($confirmedMap)) {
                    $this->clearPendingConfirmation($pendingConfirmationMessage);
                    $base['resolution'] = 'resolved';
                    $base['match_method'] = 'recent';
                    $base['product'] = $this->toProduct($confirmedMap);
                    $base['is_pointer'] = true;
                    $base['is_confirmation_followup'] = true;
                    return $base;
                }
            }
        }

        // A bare "1" / "2" reply right after we showed a numbered "which product
        // do you mean?" list must map to THAT exact list, never to a freshly
        // re-queried "recent products" set and never to a free-text AI guess.
        // This is checked before quote/thread resolution: a plain digit has no
        // reply-to reference of its own, and if the customer DID genuinely quote
        // a specific message, that still resolves correctly below since this
        // block only fires when the content is nothing but a bare number.
        // Only the newest numbered list in this conversation may answer a digit or a
        // list link. Older lists are ignored, and a newer list without a stored map
        // never falls back to an older one.
        $latestList = $this->latestNumberedListMessage($conversation, $message);
        $pendingChoices = data_get($latestList?->metadata, 'pending_product_choices');
        $pendingChoiceIntent = data_get($latestList?->metadata, 'pending_product_choice_intent', 'place_order');
        if ($latestList && !is_array($pendingChoices) && $this->extractBareDigit($content) !== null) {
            $base['resolution'] = 'ambiguous';
            $base['match_method'] = 'choice_number';
            return $base;
        }
        // Product links sent by our own Salla catalog list contain the numeric
        // product ID as the final `p{id}` path segment. Resolve only inside the
        // active business/store scope, preferring the exact list map we sent.
        if ($eligibleConnection->type === 'salla'
            && preg_match('~https?://(?:[a-z0-9-]+\\.)*salla\\.sa/[^\\s?#]*?/p([0-9]+)(?:[/?#\\s]|$)~iu', $content, $urlProductMatch)) {
            $externalId = (string) $urlProductMatch[1];
            $listedChoice = collect(is_array($pendingChoices) ? $pendingChoices : [])
                ->first(fn ($choice) => is_array($choice)
                    && (string) ($choice['salla_product_id'] ?? $choice['commerce_external_id'] ?? $choice['id'] ?? '') === $externalId);
            if (is_array($listedChoice)) {
                $base['resolution'] = 'resolved';
                $base['match_method'] = 'salla_product_url';
                $base['product'] = $listedChoice;
                $base['is_pointer'] = true;
                return $base;
            }

            $catalogProduct = Product::query()
                ->where('business_id', $conversation->business_id)
                ->where('commerce_channel_id', $eligibleConnection->id)
                ->where('commerce_external_id', $externalId)
                ->where('is_active', true)
                ->first();
            if ($catalogProduct) {
                $productMetadata = (array) ($catalogProduct->metadata ?? []);
                $base['resolution'] = 'resolved';
                $base['match_method'] = 'salla_product_url';
                $base['product'] = [
                    'id' => $externalId,
                    'salla_product_id' => $externalId,
                    'commerce_external_id' => $externalId,
                    'commerce_channel_id' => (int) $eligibleConnection->id,
                    'provider' => 'salla',
                    'name' => (string) $catalogProduct->name,
                    'price' => is_numeric($catalogProduct->price) ? (float) $catalogProduct->price : null,
                    'currency' => (string) ($productMetadata['currency'] ?? 'SAR'),
                    'sku' => $catalogProduct->sku,
                    'available' => (int) $catalogProduct->stock_quantity > 0,
                    'stock_quantity' => (int) $catalogProduct->stock_quantity,
                    'options' => (array) ($productMetadata['options'] ?? []),
                ];
                $base['is_pointer'] = true;
                return $base;
            }

            $catalogMap = (clone $query)
                ->where('commerce_external_id', $externalId)
                ->latest('id')
                ->first();
            if ($catalogMap && $this->mapIsResolvable($catalogMap)) {
                $base['resolution'] = 'resolved';
                $base['match_method'] = 'salla_product_url';
                $base['product'] = $this->toProduct($catalogMap);
                $base['is_pointer'] = true;
                return $base;
            }

            // Not in the local catalog cache: read the product from this store's own
            // Salla account (scoped to the connection) so a pasted link is not lost.
            try {
                $remote = app(\App\Services\SallaService::class)->getProductDetailsForChannel($eligibleConnection, $externalId);
            } catch (\Throwable $remoteException) {
                $remote = [];
            }
            if (!empty($remote['name']) && is_numeric($remote['price'] ?? null)) {
                $base['resolution'] = 'resolved';
                $base['match_method'] = 'salla_product_url';
                $base['product'] = [
                    'id' => $externalId,
                    'salla_product_id' => $externalId,
                    'commerce_external_id' => $externalId,
                    'commerce_channel_id' => (int) $eligibleConnection->id,
                    'provider' => 'salla',
                    'name' => (string) $remote['name'],
                    'price' => (float) $remote['price'],
                    'currency' => (string) ($remote['currency'] ?? 'SAR'),
                    'sku' => $remote['sku'] ?? null,
                    'available' => (int) ($remote['quantity'] ?? 1) > 0,
                    'stock_quantity' => (int) ($remote['quantity'] ?? 0),
                    'options' => (array) ($remote['options'] ?? []),
                ];
                $base['is_pointer'] = true;
                Log::info('Salla product link resolved from store API', [
                    'conversation_id' => $conversation->id,
                    'message_id' => $message->id,
                    'product_id' => $externalId,
                ]);
                return $base;
            }
        }
        if (is_array($pendingChoices) && $pendingChoices !== [] && ($digit = $this->extractBareDigit($content)) !== null) {
            $selectedChoice = collect($pendingChoices)->first(fn ($choice, $index) => is_array($choice)
                && (int) ($choice['display_number'] ?? ($index + 1)) === $digit);
            if (is_array($selectedChoice)) {
                $base['resolution'] = 'resolved';
                $base['match_method'] = 'choice_number';
                $base['product'] = $selectedChoice;
                Log::info('Product list pick resolved', [
                    'conversation_id' => $conversation->id,
                    'message_id' => $message->id,
                    'list_message_id' => $latestList?->id,
                    'product_id' => (string) ($selectedChoice['salla_product_id'] ?? $selectedChoice['commerce_external_id'] ?? ''),
                    'choice_number' => $digit,
                ]);
                $base['is_pointer'] = true;
                $base['choice_intent'] = $pendingChoiceIntent === 'question' ? 'question' : 'place_order';
                return $base;
            }

            // Out-of-range digit (e.g. "6" against a 5-item list): re-show the
            // SAME list rather than falling through to an AI free-text guess.
            $base['resolution'] = 'ambiguous';
            $base['match_method'] = 'choice_number';
            $base['candidates'] = $pendingChoices;
            return $base;
        }

        // Quoting our own pending order summary is a confirmation reference, not a product reference.
$checkoutForRef = is_array($conversation->checkout_state) ? $conversation->checkout_state : [];
$summaryRow = !empty($checkoutForRef['confirmation_summary_message_id'])
    ? \App\Models\Message::query()->find((int) $checkoutForRef['confirmation_summary_message_id'])
    : null;
$summaryReferences = array_filter([
    (string) ($checkoutForRef['confirmation_summary_message_id'] ?? ''),
    (string) ($summaryRow?->metadata['platform_message_id'] ?? ''),
]);
if ($referenceId !== null && in_array((string) $referenceId, $summaryReferences, true)) {
    $referenceId = null;
}
if ($referenceId !== null && $referenceId !== '') {
            $mapQuery = clone $query;
            if ($channelType === 'web_chat' && str_starts_with((string) $referenceId, 'internal:')) {
                $mapQuery->where('internal_message_id', (int) substr((string) $referenceId, 9));
            } else {
                $mapQuery->where('platform_message_id', (string) $referenceId);
            }
            $map = $mapQuery->latest('id')->first();
            if (!$map && $channelType === 'instagram') {
                // Instagram's reply webhook uses a `new_ig_dm_item` ID while
                // the send API returns `ig_dm_item` for the same message. The
                // opaque wrappers differ, but the decoded Meta payload has a
                // stable binary body. Compare that body only when the raw
                // exact lookup misses, and only accept one authorized map in
                // this conversation/channel.
                $referenceFingerprint = $this->metaMessageIdFingerprint((string) $referenceId);
                if ($referenceFingerprint !== null) {
                    $normalizedMatches = (clone $query)
                        ->whereNotNull('platform_message_id')
                        ->get()
                        ->filter(function (ProductMessageMap $candidate) use ($referenceFingerprint): bool {
                            $candidateFingerprint = $this->metaMessageIdFingerprint((string) $candidate->platform_message_id);
                            return $candidateFingerprint !== null
                                && hash_equals($referenceFingerprint, $candidateFingerprint);
                        })
                        ->values();

                    if ($normalizedMatches->count() === 1) {
                        $map = $normalizedMatches->first();
                        $base['platform_id_normalized'] = true;
                        Log::info('Referenced Instagram product image matched after Meta ID normalization', [
                            'message_id' => $message->id,
                            'conversation_id' => $conversation->id,
                            'map_id' => $map->id,
                            'commerce_connection_id' => $map->commerce_channel_id,
                        ]);
                    } elseif ($normalizedMatches->count() > 1) {
                        Log::warning('Referenced Instagram product image ID normalization was ambiguous', [
                            'message_id' => $message->id,
                            'conversation_id' => $conversation->id,
                            'candidate_count' => $normalizedMatches->count(),
                        ]);
                    }
                }
            }

            if ($map) {
                if ($this->mapIsResolvable($map)) {
                    $base['resolution'] = 'resolved';
                    $base['product'] = $this->toProduct($map);
                    return $base;
                }

                Log::warning('Referenced product map missing required store or external product identity', [
                    'message_id' => $message->id,
                    'conversation_id' => $conversation->id,
                    'map_id' => $map->id,
                    'store_id' => $map->commerce_channel_id,
                ]);
                $base['resolution'] = 'ambiguous';
            } else {
                // Exact lookup missed entirely: the id the platform sent back in
                // its reply event doesn't match anything we stored when we sent
                // the product image. Log both sides so a real occurrence shows
                // the actual format mismatch instead of forcing a guess later.
                Log::warning('Referenced product exact lookup missed — no stored map has this platform_message_id', [
                    'message_id' => $message->id,
                    'conversation_id' => $conversation->id,
                    'channel_type' => $channelType,
                    'incoming_reference_id' => $referenceId,
                    'recent_stored_platform_message_ids' => (clone $query)
                        ->where('created_at', '>=', now()->subMinutes(10))
                        ->orderByDesc('created_at')
                        ->limit(10)
                        ->pluck('platform_message_id')
                        ->all(),
                ]);
            }
        }

        // A quote that misses exact lookup can show recent scoped choices, but
        // must never auto-resolve to one of them.
        // Gmail replies are associated by Gmail thread. Resolve only a single
        // most-recent product map in that same thread/store; otherwise clarify.
        if ($channelType === 'gmail') {
            $threadMap = (clone $query)
                ->where('created_at', '>=', now()->subMinutes(10))
                ->whereNotNull('platform_message_id')
                ->orderByDesc('created_at')
                ->first();
            if ($threadMap && $this->mapIsResolvable($threadMap)) {
                $base['resolution'] = 'resolved';
                $base['match_method'] = 'thread';
                $base['product'] = $this->toProduct($threadMap);
                return $base;
            }
        }

        $catalogResolution = $this->resolveCatalogMention($content, $eligibleConnection, (int) $conversation->business_id);
        if ($catalogResolution !== null) {
            return array_merge($base, $catalogResolution);
        }

        if (!$pointer && empty($referenceId)) {
            return $base;
        }

        $recent = (clone $query)
            ->where('created_at', '>=', now()->subMinutes(10))
            ->orderByDesc('created_at')
            ->limit(20)
            ->get()
            ->filter(fn (ProductMessageMap $map) => $this->mapIsResolvable($map))
            ->unique('commerce_external_id')
            ->values();

        $base['match_method'] = $referenceId ? 'quote' : 'recent';
        $base['candidates'] = $recent->map(fn (ProductMessageMap $map) => $this->toProduct($map))->all();

        if ($recent->count() === 1 && empty($referenceId)) {
            $base['resolution'] = 'resolved_recent';
            $base['product'] = $this->toProduct($recent->first());
        } elseif ($recent->count() > 1 || ($referenceId !== null && $recent->count() > 0)) {
            $base['resolution'] = 'ambiguous';
        }

        return $base;
    }

    public function intentFor(string $text, array $resolution): ?string
    {
        if (!empty($resolution['is_confirmation_followup'])) {
            return 'place_order';
        }

        // The ambiguous-clarify list is only ever shown within an order-oriented
        // flow (never plain product browsing — see the caller's isProductBrowseMessage
        // guard), so picking a number from it always means "I want this one," the
        // same as confirming a pointer reference. The reply text itself ("1") has
        // no ordering words of its own, so this can't fall through to hasOrderingLanguage().
        if (($resolution['match_method'] ?? null) === 'choice_number' && ($resolution['resolution'] ?? null) === 'resolved') {
            return ($resolution['choice_intent'] ?? 'place_order') === 'question' ? 'question' : 'place_order';
        }

        $hasDirectReference = in_array($resolution['match_method'] ?? 'none', [
            'quote', 'thread', 'choice_number', 'catalog_name', 'catalog_sku', 'catalog_alias_price', 'salla_product_url',
        ], true);
        if (empty($resolution['is_pointer']) && !$hasDirectReference) {
            return null;
        }
        if (!in_array($resolution['resolution'] ?? 'none', ['resolved', 'resolved_recent'], true)) {
            return null;
        }

        return $this->hasOrderingLanguage($text) ? 'place_order' : 'question';
    }

    public function hasPointer(string $text): bool
    {
        return $this->matchesPhrase($text, config('referenced_products.pointers', []));
    }

    /** "1", "2.", "٣" (Arabic-Indic), optionally with trailing punctuation — nothing else. */
    private function extractBareDigit(string $text): ?int
    {
        $translit = strtr(trim($text), [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ]);
        if (preg_match('/^(\d{1,2})[\.\)\-]?$/u', $translit, $m)) {
            return (int) $m[1];
        }
        return null;
    }

    public function hasOrderingLanguage(string $text): bool
    {
        return $this->matchesPhrase($text, config('referenced_products.ordering_phrases', []));
    }

    private function matchesPhrase(string $text, array $phrases): bool
    {
        foreach ($phrases as $phrase) {
            $quoted = preg_quote((string) $phrase, '/');
            if (preg_match('/(?<![\p{L}\p{N}])' . $quoted . '(?![\p{L}\p{N}])/iu', $text)) {
                return true;
            }
        }
        return false;
    }

    /** The newest outbound list before this inbound message: stored choices or numbered content. */
    private function latestNumberedListMessage(Conversation $conversation, Message $message): ?Message
    {
        return Message::query()
            ->where('conversation_id', $conversation->id)
            ->where('direction', 'outbound')
            ->where('id', '<', $message->id)
            ->orderByDesc('id')
            ->limit(30)
            ->get()
            ->first(fn (Message $candidate): bool => is_array(data_get($candidate->metadata, 'pending_product_choices'))
                || is_array(data_get($candidate->metadata, 'pending_option_choices'))
                || preg_match_all('/^\s*\d{1,2}[.)]\s+\S/mu', (string) $candidate->content) >= 2
                // Option prompts (size/color) are often one line: "1. 42-L 2. 40-M".
                // Count them as a list so an older catalog list can never answer.
                || preg_match_all('/(?:^|\s)\d{1,2}[.)]\s+\S/u', (string) $candidate->content) >= 2);
    }

    private function clearPendingConfirmation(?Message $message): void
    {
        if (!$message) {
            return;
        }
        $metadata = $message->metadata ?? [];
        unset($metadata['pending_product_confirmation']);
        $message->update(['metadata' => $metadata ?: null]);
    }

    private function mapIsResolvable(ProductMessageMap $map): bool
    {
        return !empty($map->commerce_channel_id) && !empty($map->commerce_external_id);
    }

    /**
     * Stable payload key for the two Instagram MID wrappers seen in production:
     * webhook `new_ig_dm_item` and send response `ig_dm_item`.
     */
    private function metaMessageIdFingerprint(string $messageId): ?string
    {
        if (str_starts_with($messageId, 'bmV3X2lnX2RtX2l0')) {
            $trailingBytes = 2;
        } elseif (str_starts_with($messageId, 'aWdfZAG1faXRlbT')) {
            $trailingBytes = 4;
        } else {
            return null;
        }

        $decoded = base64_decode($messageId, true);
        if (!is_string($decoded)) {
            return null;
        }

        $payloadMarker = hex2bin('9443a313');
        $payloadOffset = strpos($decoded, $payloadMarker);
        if ($payloadOffset === false) {
            return null;
        }

        $payloadLength = strlen($decoded) - $payloadOffset - $trailingBytes;
        if ($payloadLength < 80) {
            return null;
        }

        return hash('sha256', substr($decoded, $payloadOffset, $payloadLength));
    }

    private function toProduct(ProductMessageMap $map): array
    {
        return [
            'id' => (string) $map->commerce_external_id,
            'salla_product_id' => $map->salla_product_id ?: (string) $map->commerce_external_id,
            'internal_product_id' => $map->internal_product_id,
            'commerce_external_id' => (string) $map->commerce_external_id,
            'commerce_channel_id' => (int) $map->commerce_channel_id,
            'provider' => $map->commerce_provider,
            'message_provider' => $map->provider,
            'sku' => $map->sku,
            'name' => $map->product_name ?: 'Product',
            'price' => $map->product_price,
            'currency' => $map->currency ?: 'SAR',
            'image' => $map->image_url,
        ];
    }

    /** Resolve explicit product names/SKUs against this conversation's connected store only. */
    private function resolveCatalogMention(string $text, Channel $connection, int $businessId): ?array
    {
        $message = $this->normalizeCatalogText($text);
        if ($message === '') {
            return null;
        }

        $price = $this->explicitPrice($text);
        $aliases = [
            'تنورة' => ['skirt'],
            'فستان' => ['dress'],
            'بنطلون' => ['pants', 'trousers'],
            'جاكيت' => ['jacket'],
            'بلوزة' => ['blouse', 'top'],
        ];
        $stopWords = ['the', 'please', 'order', 'product', 'products', 'item', 'items', 'name', 'price', 'how', 'much', 'you', 'have', 'with', 'want', 'now', 'qty', 'cash', 'delivery', 'sar', 'sr', 'city', 'address', 'first'];
        $terms = array_values(array_filter(
            explode(' ', $message),
            fn (string $term) => mb_strlen($term) >= 3 && !in_array($term, $stopWords, true)
        ));
        foreach ($aliases as $canonical => $englishTerms) {
            $normalizedCanonical = $this->normalizeCatalogText($canonical);
            if (str_contains(' ' . $message . ' ', ' ' . $normalizedCanonical . ' ')
                || str_contains(' ' . $message . ' ', ' ال' . $normalizedCanonical . ' ')) {
                $terms[] = $normalizedCanonical;
            }
            foreach ($englishTerms as $englishTerm) {
                if (in_array($englishTerm, $terms, true)) {
                    $terms[] = $normalizedCanonical;
                    break;
                }
            }
        }
        $terms = array_values(array_unique($terms));
        $productsQuery = Product::query()
            ->where('business_id', $businessId)
            ->where('commerce_channel_id', $connection->id)
            ->where('is_active', true);
        if ($terms === []) {
            return null;
        }
        $products = $productsQuery
            ->where(function ($query) use ($terms): void {
                foreach ($terms as $term) {
                    $query->orWhere('name', 'like', '%' . $term . '%')
                        ->orWhere('sku', 'like', '%' . $term . '%');
                }
            })
            ->limit(500)
            ->get();

        $exact = $products->filter(function (Product $product) use ($message): bool {
            $name = $this->normalizeCatalogText((string) $product->name);
            $sku = $this->normalizeCatalogText((string) $product->sku);

            return ($name !== '' && str_contains(' ' . $message . ' ', ' ' . $name . ' '))
                || ($name !== '' && str_contains(' ' . $message . ' ', ' ال' . $name . ' '))
                || ($sku !== '' && str_contains(' ' . $message . ' ', ' ' . $sku . ' '));
        })->values();

        $matchMethod = 'catalog_name';
        $matches = $exact;
        if ($exact->isEmpty()) {
            $matches = $products->filter(function (Product $product) use ($message, $price, $aliases): bool {
                $name = $this->normalizeCatalogText((string) $product->name);
                $categoryMentioned = false;
                foreach ($aliases as $canonical => $terms) {
                    if (str_contains($name, $this->normalizeCatalogText($canonical))) {
                        foreach ($terms as $term) {
                            if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($term, '/') . '(?![\p{L}\p{N}])/u', $message)) {
                                $categoryMentioned = true;
                                break 2;
                            }
                        }
                    }
                }

                return $categoryMentioned && $price !== null && abs((float) $product->price - $price) < 0.005;
            })->values();
            $matchMethod = 'catalog_alias_price';
        }

        if ($price !== null && $matches->count() > 1) {
            $matches = $matches->filter(fn (Product $product) => abs((float) $product->price - $price) < 0.005)->values();
        }

        // If the customer names a size as well as a duplicated product name,
        // use the store-synced option values to identify which exact catalog
        // item supports that size (e.g. XL / 44). Do not ask them to choose
        // between identical names when the variant itself disambiguates it.
        $requestedSizes = $this->requestedSizeTokens($text);
        if ($requestedSizes !== [] && $matches->count() > 1) {
            $sizeMatches = $matches->filter(fn (Product $product): bool =>
                $this->productHasRequestedSize($product, $requestedSizes)
            )->values();
            if ($sizeMatches->isNotEmpty()) {
                $matches = $sizeMatches;
            }
        }

        if ($matches->isEmpty()) {
            return null;
        }

        $toCandidate = function (Product $product) use ($connection): array {
            $metadata = $product->metadata ?? [];
            $externalId = (string) $product->commerce_external_id;

            return [
                'id' => $externalId,
                'salla_product_id' => $connection->type === 'salla' ? $externalId : null,
                'commerce_external_id' => $externalId,
                'commerce_channel_id' => (int) $connection->id,
                'provider' => $connection->type,
                'name' => (string) $product->name,
                'price' => (float) $product->price,
                'currency' => $metadata['currency'] ?? 'SAR',
                'sku' => $product->sku,
                'available' => (int) $product->stock_quantity > 0,
                'stock_quantity' => (int) $product->stock_quantity,
                'image' => $metadata['image_url'] ?? null,
                'options' => (array) ($metadata['options'] ?? []),
            ];
        };

        if ($matches->count() > 1) {
            return [
                'resolution' => 'ambiguous',
                'match_method' => $matchMethod,
                'candidates' => $matches->map($toCandidate)->all(),
            ];
        }

        $product = $matches->first();
        $name = $this->normalizeCatalogText((string) $product->name);
        $sku = $this->normalizeCatalogText((string) $product->sku);
        if ($sku !== '' && str_contains(' ' . $message . ' ', ' ' . $sku . ' ')) {
            $matchMethod = 'catalog_sku';
        } elseif ($exact->isEmpty()) {
            $matchMethod = 'catalog_alias_price';
        }

        return [
            'resolution' => 'resolved',
            'match_method' => $matchMethod,
            'product' => $toCandidate($product),
        ];
    }

    private function normalizeCatalogText(string $text): string
    {
        $text = mb_strtolower($text);
        $text = preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}]/u', '', $text) ?? $text;
        $text = strtr($text, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ى' => 'ي']);
        $text = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text) ?? $text;
        return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    }

    /** @return string[] */
    private function requestedSizeTokens(string $text): array
    {
        $normalized = $this->normalizeCatalogText($text);
        $tokens = [];
        if (preg_match('/\b(?:size|مقاس|المقاس)\s*[:=-]?\s*(xxxl|xxl|xl|xs|xxs|[sml]|[3-4][0-9])\b/iu', $text, $match)) {
            $tokens[] = $this->normalizeCatalogText((string) $match[1]);
        }
        if (preg_match('/\b(3[6-9]|4[0-4])\b/u', $normalized, $match)) {
            $tokens[] = $match[1];
        }
        return array_values(array_unique($tokens));
    }

    private function productHasRequestedSize(Product $product, array $requestedSizes): bool
    {
        $options = (array) data_get($product->metadata, 'options', []);
        foreach ($options as $option) {
            if (!is_array($option)) continue;
            $rawOptionName = data_get($option, 'name', '');
            if (is_array($rawOptionName)) $rawOptionName = $rawOptionName['en'] ?? $rawOptionName['ar'] ?? '';
            $optionName = $this->normalizeCatalogText((string) $rawOptionName);
            $values = (array) data_get($option, 'values', []);
            foreach ($values as $value) {
                $label = is_array($value) ? data_get($value, 'name', '') : $value;
                if (is_array($label)) $label = $label['en'] ?? $label['ar'] ?? '';
                $label = (string) $label;
                $normalized = $this->normalizeCatalogText($label);
                if ($normalized === '') continue;
                $isSizeOption = str_contains($optionName, 'size')
                    || str_contains($optionName, 'مقاس')
                    || preg_match('/\b(?:xxxl|xxl|xl|xs|xxs|[sml]|[3-4][0-9])\b/iu', $normalized);
                if (!$isSizeOption) continue;
                foreach ($requestedSizes as $size) {
                    if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote((string) $size, '/') . '(?![\p{L}\p{N}])/iu', $normalized)) {
                        return true;
                    }
                    // XL/44 and L/42 are common paired labels. A match on
                    // either component is enough once the value is a size.
                    if (in_array($size, ['xs', 's', 'm', 'l', 'xl', 'xxl', 'xxxl'], true)
                        && preg_match('/\b(?:36|37|38|39|40|41|42|43|44)\s+' . preg_quote($size, '/') . '\b/iu', $normalized)) {
                        return true;
                    }
                }
            }
        }
        return false;
    }

    private function explicitPrice(string $text): ?float
    {
        if (!preg_match('/(?:\b(?:sar|sr)\b|ريال)\s*([0-9]+(?:\.[0-9]{1,2})?)|([0-9]+(?:\.[0-9]{1,2})?)\s*(?:\b(?:sar|sr)\b|ريال)/iu', $text, $match)) {
            return null;
        }

        return (float) (($match[1] ?? '') !== '' ? $match[1] : $match[2]);
    }
}
