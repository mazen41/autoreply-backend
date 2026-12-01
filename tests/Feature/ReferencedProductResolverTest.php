<?php

namespace Tests\Feature;

use App\Models\BusinessProfile;
use App\Models\Channel;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Product;
use App\Models\ProductMessageMap;
use App\Models\User;
use App\Services\ReferencedProductResolver;
use App\Services\OrderCheckoutService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReferencedProductResolverTest extends TestCase
{
    use RefreshDatabase;

    private function setupCommerce(): array
    {
        $user = User::forceCreate([
            'name' => 'Reference Test',
            'email' => 'reference-' . uniqid() . '@example.test',
            'password' => bcrypt('password'),
        ]);
        $business = BusinessProfile::create(['user_id' => $user->id, 'business_name' => 'Reference Store']);
        $channel = Channel::create([
            'user_id' => $user->id,
            'business_id' => $business->id,
            'type' => 'facebook',
            'access_token' => 'test-token',
            'page_id' => 'reference-page',
            'status' => 'connected',
            'ai_enabled' => true,
        ]);
        $store = Channel::create([
            'user_id' => $user->id,
            'business_id' => $business->id,
            'type' => 'salla',
            'status' => 'connected',
            'access_token' => 'test-token',
        ]);
        $conversation = Conversation::create([
            'channel_id' => $channel->id,
            'business_id' => $business->id,
            'ecommerce_connection_id' => $store->id,
            'sender_id' => 'test-customer',
            'status' => 'open',
        ]);

        return compact('user', 'business', 'channel', 'store', 'conversation');
    }

    private function addMap(Conversation $conversation, Channel $store, string $platformId, string $externalId, ?string $name = null): ProductMessageMap
    {
        return ProductMessageMap::create([
            'conversation_id' => $conversation->id,
            'channel_id' => $conversation->channel_id,
            'platform_message_id' => $platformId,
            'salla_product_id' => $externalId,
            'commerce_channel_id' => $store->id,
            'commerce_external_id' => $externalId,
            'provider' => 'facebook',
            'commerce_provider' => $store->type,
            'product_name' => $name ?? 'Product ' . $externalId,
            'product_price' => '100',
            'currency' => 'SAR',
            'image_url' => 'https://images.example.test/' . $externalId . '.jpg',
            'sent_at' => now()->subMinute(),
        ]);
    }

    public function test_resolves_named_catalog_product_even_when_out_of_stock(): void
    {
        $f = $this->setupCommerce();
        Product::create([
            'business_id' => $f['business']->id,
            'commerce_channel_id' => $f['store']->id,
            'commerce_external_id' => 'qa-shirt-100',
            'name' => 'QA TEST Blue T-Shirt',
            'price' => 100,
            'stock_quantity' => 0,
            'is_active' => true,
            'metadata' => ['currency' => 'SAR'],
        ]);
        $message = $this->inbound($f['conversation'], 'Do you have the QA TEST Blue T-Shirt? How much is it?');
        $resolver = app(ReferencedProductResolver::class);

        $result = $resolver->resolve($message, $f['conversation'], $f['store']);

        $this->assertSame('resolved', $result['resolution']);
        $this->assertSame('catalog_name', $result['match_method']);
        $this->assertSame('qa-shirt-100', $result['product']['commerce_external_id']);
        $this->assertFalse($result['product']['available']);
        $this->assertSame('question', $resolver->intentFor($message->content, $result));
    }

    public function test_resolves_english_product_category_by_explicit_price_in_store_scope(): void
    {
        $f = $this->setupCommerce();
        Product::create([
            'business_id' => $f['business']->id,
            'commerce_channel_id' => $f['store']->id,
            'commerce_external_id' => 'skirt-94',
            'name' => 'تنورة',
            'price' => 94,
            'stock_quantity' => 3,
            'is_active' => true,
        ]);
        Product::create([
            'business_id' => $f['business']->id,
            'commerce_channel_id' => $f['store']->id,
            'commerce_external_id' => 'skirt-84',
            'name' => 'تنورة',
            'price' => 84,
            'stock_quantity' => 2,
            'is_active' => true,
        ]);
        Product::create([
            'business_id' => $f['business']->id,
            'commerce_channel_id' => $f['store']->id,
            'commerce_external_id' => 'dress-94',
            'name' => 'فستان',
            'price' => 94,
            'stock_quantity' => 1,
            'is_active' => true,
        ]);
        $message = $this->inbound($f['conversation'], 'Please place the order now. Product: skirt تنورة 94 SAR qty 1. COD.');
        $resolver = app(ReferencedProductResolver::class);

        $result = $resolver->resolve($message, $f['conversation'], $f['store']);

        $this->assertSame('resolved', $result['resolution']);
        $this->assertSame('catalog_name', $result['match_method']);
        $this->assertSame('skirt-94', $result['product']['commerce_external_id']);
        $this->assertSame('place_order', $resolver->intentFor($message->content, $result));
    }

    private function inbound(Conversation $conversation, string $text, array $metadata = []): Message
    {
        return Message::create([
            'conversation_id' => $conversation->id,
            'content' => $text,
            'direction' => 'inbound',
            'status' => 'received',
            'metadata' => $metadata,
        ]);
    }

    public function test_resolves_exact_quote_with_store_scoping(): void
    {
        $f = $this->setupCommerce();
        $this->addMap($f['conversation'], $f['store'], 'provider-image-1', 'sku-1', 'Blue Shirt');
        $message = $this->inbound($f['conversation'], 'I want to order this', [
            'referenced_platform_message_id' => 'provider-image-1',
        ]);

        $result = app(ReferencedProductResolver::class)->resolve($message, $f['conversation'], $f['store']);

        $this->assertSame('resolved', $result['resolution']);
        $this->assertSame('quote', $result['match_method']);
        $this->assertSame('sku-1', $result['product']['commerce_external_id']);
        $this->assertSame('place_order', app(ReferencedProductResolver::class)->intentFor($message->content, $result));
    }

    public function test_rejects_quote_from_another_conversation_or_store(): void
    {
        $f = $this->setupCommerce();
        $other = Conversation::create([
            'channel_id' => $f['channel']->id,
            'business_id' => $f['business']->id,
            'ecommerce_connection_id' => $f['store']->id,
            'sender_id' => 'another-customer',
            'status' => 'open',
        ]);
        $this->addMap($other, $f['store'], 'foreign-image', 'foreign-sku');
        $message = $this->inbound($f['conversation'], 'this one', ['referenced_platform_message_id' => 'foreign-image']);

        $result = app(ReferencedProductResolver::class)->resolve($message, $f['conversation'], $f['store']);

        $this->assertSame('none', $result['resolution']);
        $this->assertNull($result['product']);
    }

    public function test_missing_external_product_identity_is_not_resolved(): void
    {
        $f = $this->setupCommerce();
        $map = $this->addMap($f['conversation'], $f['store'], 'legacy-image', 'legacy-sku');
        $map->update(['commerce_external_id' => null]);
        $message = $this->inbound($f['conversation'], 'I want to order this', ['referenced_platform_message_id' => 'legacy-image']);

        $result = app(ReferencedProductResolver::class)->resolve($message, $f['conversation'], $f['store']);

        $this->assertSame('ambiguous', $result['resolution']);
        $this->assertNull($result['product']);
    }

    public function test_pointer_uses_one_recent_product_but_not_as_an_order_by_itself(): void
    {
        $f = $this->setupCommerce();
        $this->addMap($f['conversation'], $f['store'], 'recent-image', 'recent-sku', 'Green Hat');
        $message = $this->inbound($f['conversation'], 'this');
        $resolver = app(ReferencedProductResolver::class);

        $result = $resolver->resolve($message, $f['conversation'], $f['store']);

        $this->assertSame('resolved_recent', $result['resolution']);
        $this->assertSame('question', $resolver->intentFor($message->content, $result));
        $this->assertSame('place_order', $resolver->intentFor('عايز اطلب ده', $result));
    }

    public function test_confirmation_of_one_recent_product_resumes_scoped_checkout(): void
    {
        $f = $this->setupCommerce();
        $this->addMap($f['conversation'], $f['store'], 'confirmation-image', 'confirmation-sku', 'Blue Shirt');
        Message::create([
            'conversation_id' => $f['conversation']->id,
            'content' => 'Do you mean Blue Shirt? Please confirm before I start the order.',
            'direction' => 'outbound',
            'status' => 'sent',
            'is_ai' => true,
            'metadata' => ['pending_product_confirmation' => [
                'commerce_channel_id' => $f['store']->id,
                'commerce_external_id' => 'confirmation-sku',
            ]],
        ]);
        $message = $this->inbound($f['conversation'], 'yes');
        $resolver = app(ReferencedProductResolver::class);

        $result = $resolver->resolve($message, $f['conversation'], $f['store']);

        $this->assertSame('resolved', $result['resolution']);
        $this->assertTrue($result['is_confirmation_followup']);
        $this->assertSame('confirmation-sku', $result['product']['commerce_external_id']);
        $this->assertSame('place_order', $resolver->intentFor($message->content, $result));
    }

    public function test_multiple_recent_products_are_ambiguous_and_no_context_is_none(): void
    {
        $f = $this->setupCommerce();
        $this->addMap($f['conversation'], $f['store'], 'recent-1', 'sku-1', 'First Product');
        $this->addMap($f['conversation'], $f['store'], 'recent-2', 'sku-2', 'Second Product');
        $resolver = app(ReferencedProductResolver::class);

        $ambiguous = $resolver->resolve($this->inbound($f['conversation'], 'ده'), $f['conversation'], $f['store']);
        $none = $resolver->resolve($this->inbound($f['conversation'], 'ده'), $f['conversation'], null);

        $this->assertSame('ambiguous', $ambiguous['resolution']);
        $this->assertCount(2, $ambiguous['candidates']);
        $this->assertSame('none', $none['resolution']);
    }

    public function test_bare_digit_reply_resolves_against_the_exact_list_just_shown(): void
    {
        // Regression test: a customer who replies with a bare "1" to a numbered
        // "which product do you mean?" clarify list must get the item that was
        // ACTUALLY at position 1 in that exact list — not a freshly re-queried
        // "recent products" set, and never a free-text AI guess at a product
        // that was never even shown (the real production bug this closes).
        $f = $this->setupCommerce();
        // Decoy: a product in product_message_map that is NOT in the clarify
        // list below. Before the fix, "recent" re-querying could surface this.
        $this->addMap($f['conversation'], $f['store'], 'decoy-image', 'decoy-sku', 'Decoy Snowboard');

        Message::create([
            'conversation_id' => $f['conversation']->id,
            'content' => "Which product do you mean? Please choose one:\n1. Liquid\n2. Hydrogen",
            'direction' => 'outbound',
            'status' => 'sent',
            'is_ai' => true,
            'metadata' => ['pending_product_choices' => [
                ['commerce_external_id' => 'liquid-sku', 'commerce_channel_id' => $f['store']->id, 'name' => 'Liquid', 'price' => '749.95', 'currency' => 'SAR'],
                ['commerce_external_id' => 'hydrogen-sku', 'commerce_channel_id' => $f['store']->id, 'name' => 'Hydrogen', 'price' => '600', 'currency' => 'SAR'],
            ]],
        ]);

        $resolver = app(ReferencedProductResolver::class);
        $result = $resolver->resolve($this->inbound($f['conversation'], '1'), $f['conversation'], $f['store']);

        $this->assertSame('resolved', $result['resolution']);
        $this->assertSame('choice_number', $result['match_method']);
        $this->assertSame('liquid-sku', $result['product']['commerce_external_id']);
        $this->assertNotSame('decoy-sku', $result['product']['commerce_external_id']);
        $this->assertSame('place_order', $resolver->intentFor('1', $result));
    }

    public function test_numbered_choice_and_salla_product_url_persist_product_and_options(): void
    {
        $f = $this->setupCommerce();
        $options = [['name' => 'Size', 'values' => [['name' => 'M'], ['name' => 'L']]]];
        Product::create([
            'business_id' => $f['business']->id,
            'commerce_channel_id' => $f['store']->id,
            'commerce_external_id' => '1295741466',
            'name' => 'بنطلون',
            'price' => 74,
            'stock_quantity' => 5,
            'is_active' => true,
            'metadata' => ['options' => $options, 'currency' => 'SAR'],
        ]);
        Message::create([
            'conversation_id' => $f['conversation']->id,
            'content' => "1. First\n2. بنطلون\n3. Third",
            'direction' => 'outbound',
            'status' => 'sent',
            'is_ai' => false,
            'source' => 'salla_product_catalog_list',
            'metadata' => ['pending_product_choices' => [
                ['display_number' => 1, 'commerce_external_id' => 'first', 'name' => 'First', 'price' => 1],
                ['display_number' => 2, 'commerce_external_id' => '1295741466', 'salla_product_id' => '1295741466', 'commerce_channel_id' => $f['store']->id, 'name' => 'بنطلون', 'price' => 74, 'currency' => 'SAR', 'options' => $options],
                ['display_number' => 3, 'commerce_external_id' => 'third', 'name' => 'Third', 'price' => 3],
            ], 'pending_product_choice_intent' => 'question'],
        ]);

        $resolver = app(ReferencedProductResolver::class);
        $choice = $resolver->resolve($this->inbound($f['conversation'], '2'), $f['conversation'], $f['store']);
        $state = app(OrderCheckoutService::class)->extractAndMergeState($f['conversation'], '2', $choice['product']);
        $f['conversation']->update(['checkout_state' => $state]);

        $this->assertSame('1295741466', $state['salla_product_id']);
        $this->assertSame('بنطلون', $state['product_name']);
        $this->assertSame(74.0, (float) $state['product_price']);
        $this->assertSame($options, $state['salla_product_options']);
        $this->assertSame(2, $state['product_choice_number']);

        $linked = $resolver->resolve(
            $this->inbound($f['conversation'], 'I want this https://demostore.salla.sa/dev-i0oq4mtdi6izeiv7/بنطلون/p1295741466'),
            $f['conversation'],
            $f['store']
        );
        $this->assertSame('resolved', $linked['resolution']);
        $this->assertSame('salla_product_url', $linked['match_method']);
        $this->assertSame('1295741466', $linked['product']['commerce_external_id']);
        $this->assertSame($options, $linked['product']['options']);
    }

    public function test_out_of_range_digit_reclarifies_instead_of_guessing(): void
    {
        $f = $this->setupCommerce();
        Message::create([
            'conversation_id' => $f['conversation']->id,
            'content' => "Which product do you mean? Please choose one:\n1. Liquid\n2. Hydrogen",
            'direction' => 'outbound',
            'status' => 'sent',
            'is_ai' => true,
            'metadata' => ['pending_product_choices' => [
                ['commerce_external_id' => 'liquid-sku', 'commerce_channel_id' => $f['store']->id, 'name' => 'Liquid', 'price' => '749.95', 'currency' => 'SAR'],
                ['commerce_external_id' => 'hydrogen-sku', 'commerce_channel_id' => $f['store']->id, 'name' => 'Hydrogen', 'price' => '600', 'currency' => 'SAR'],
            ]],
        ]);

        $resolver = app(ReferencedProductResolver::class);
        $result = $resolver->resolve($this->inbound($f['conversation'], '6'), $f['conversation'], $f['store']);

        $this->assertSame('ambiguous', $result['resolution']);
        $this->assertNull($result['product']);
        $this->assertCount(2, $result['candidates']);
    }
}
