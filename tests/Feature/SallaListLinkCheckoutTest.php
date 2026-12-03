<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Mockery;
use App\Jobs\ProcessAutoReply;
use App\Models\Bot;
use App\Models\BusinessProfile;
use App\Models\Channel;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Package;
use App\Models\User;
use App\Services\EmbeddingsService;
use Tests\TestCase;

class SallaListLinkCheckoutTest extends TestCase
{
    use RefreshDatabase;

    private const PANTS_ID = 523147668;
    private const DRESS_ID = 523147669;
    private const BLOUSE_ID = 523147670;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['services.groq.api_key' => 'test-groq-key']);

        $embeddings = Mockery::mock(EmbeddingsService::class);
        $embeddings->shouldReceive('embedChunk')->zeroOrMoreTimes()->andReturn(null);
        $this->app->instance(EmbeddingsService::class, $embeddings);

        Log::shouldReceive('info')->zeroOrMoreTimes();
        Log::shouldReceive('error')->zeroOrMoreTimes();
        Log::shouldReceive('warning')->zeroOrMoreTimes();

        Package::create([
            'name' => 'Free', 'name_ar' => 'Free', 'price_monthly' => 0, 'price_yearly' => 0,
            'ai_replies_limit' => -1, 'is_active' => true,
        ]);
    }

    /** Store, channels, bot, and one Cairo city, matching the existing Salla recovery fixture. */
    private function fixture(): array
    {
        $user = User::factory()->create();
        $business = BusinessProfile::factory()->create(['user_id' => $user->id, 'name' => 'NazBiz Clothes', 'ai_provider' => 'groq']);
        $this->activatePaidTestPlan($business);
        try { Redis::del("rate_limit:{$business->id}:{$user->id}"); } catch (\Throwable) {}

        $commerce = Channel::factory()->create([
            'user_id' => $user->id, 'business_id' => $business->id, 'type' => 'salla',
            'status' => 'connected', 'access_token' => 'valid_token',
        ]);
        $channel = Channel::factory()->create([
            'user_id' => $user->id, 'business_id' => $business->id, 'type' => 'instagram',
            'status' => 'connected', 'access_token' => 'test-instagram-token', 'ai_enabled' => true,
        ]);
        $bot = Bot::create([
            'business_profile_id' => $business->id, 'name' => 'Salla Checkout Agent',
            'status' => 'active', 'ecommerce_channel_id' => $commerce->id,
        ]);
        $bot->channels()->attach($channel->id, ['is_primary' => true]);

        DB::table('salla_city_catalogs')->insert([
            'country_code' => 'EG', 'country_id' => 1723506348, 'status' => 'synced',
            'saved_city_count' => 1, 'expected_city_count' => 1, 'synced_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('salla_city_reference_cities')->insert([
            'country_id' => 1723506348, 'salla_city_id' => 1, 'name' => 'Cairo', 'name_en' => 'Cairo',
            'name_ar' => 'القاهرة', 'normalized_name' => 'cairo', 'normalized_en' => 'cairo',
            'normalized_ar' => 'القاهرة', 'synced_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $conversation = Conversation::factory()->create([
            'channel_id' => $channel->id, 'business_id' => $business->id, 'bot_id' => $bot->id,
            'ecommerce_connection_id' => $commerce->id, 'sender_id' => '+201152879755', 'ai_enabled' => true,
        ]);

        return compact('business', 'commerce', 'channel', 'conversation');
    }

    /** Raw Salla product shape with one required variant option (Size). */
    private function rawProduct(int $id, string $name, float $price, array $sizes): array
    {
        $values = [];
        foreach ($sizes as $index => $size) {
            $values[] = ['id' => $id * 10 + $index, 'name' => $size, 'is_out_of_stock' => false];
        }

        return [
            'id' => $id,
            'name' => $name,
            'sku' => 'SKU' . $id,
            'price' => ['amount' => $price, 'currency' => 'SAR'],
            'quantity' => 10,
            'url' => 'https://store.salla.sa/p' . $id,
            'options' => [[
                'id' => $id * 100,
                'name' => 'Size',
                'purpose' => 'variant',
                'required' => true,
                'values' => $values,
            ]],
        ];
    }

    /** Salla mocks shared by every test. The Groq mock returns a marker reply that must never reach the customer. */
    private function fakeSalla(array $extra = []): void
    {
        $pants = $this->rawProduct(self::PANTS_ID, 'Cotton Pants', 74, ['S', 'M', 'L']);
        $dress = $this->rawProduct(self::DRESS_ID, 'Fancy Dress', 174, ['S', 'M']);
        $blouse = $this->rawProduct(self::BLOUSE_ID, 'Silk Blouse', 120, ['M']);

        Http::fake(array_merge([
            'api.groq.com/*' => Http::response(['choices' => [['message' => ['content' => json_encode([
                'success' => true, 'reply' => 'LLM_REPLY_MUST_NOT_BE_SENT', 'intent' => 'question',
                'needs_escalation' => false, 'confidence' => 0.99, 'escalation_reason' => 'none', 'needs_images' => false,
            ])]]]], 200),
            'graph.facebook.com/*' => Http::response(['message_id' => 'meta-msg'], 200),
            'api.salla.dev/admin/v2/products/' . self::PANTS_ID . '*' => Http::response(['data' => $pants], 200),
            'api.salla.dev/admin/v2/products/' . self::DRESS_ID . '*' => Http::response(['data' => $dress], 200),
            'api.salla.dev/admin/v2/products/' . self::BLOUSE_ID . '*' => Http::response(['data' => $blouse], 200),
            'api.salla.dev/admin/v2/products*' => Http::response([
                'data' => [$dress, $blouse, $pants],
                'pagination' => ['total' => 3, 'count' => 3, 'per_page' => 15, 'current_page' => 1, 'total_pages' => 1],
            ], 200),
            'api.salla.dev/admin/v2/countries' => Http::response(['data' => [['id' => 1723506348, 'code' => 'EG']]], 200),
            'api.salla.dev/admin/v2/countries/*/cities' => Http::response(['data' => [['id' => 1, 'name' => 'Cairo', 'name_en' => 'Cairo']]], 200),
            'api.salla.dev/admin/v2/customers*' => function ($request) {
                return $request->method() === 'POST'
                    ? Http::response(['data' => ['id' => 7711]], 200)
                    : Http::response(['data' => []], 200);
            },
            'api.salla.dev/admin/v2/shipping/companies/estimate-rate*' => Http::response(['data' => [[
                'company_id' => 5,
                'total' => ['amount' => 20, 'currency' => 'SAR'],
                'services' => [['name' => 'cod', 'amount' => ['amount' => 0]]],
            ]]], 200),
            'api.salla.dev/admin/v2/orders?*' => Http::response(['data' => []], 200),
            'api.salla.dev/admin/v2/orders' => function ($request) {
                return $request->method() === 'POST'
                    ? Http::response(['data' => ['id' => 990001, 'reference_id' => 'SAL-990001']], 200)
                    : Http::response(['data' => []], 200);
            },
        ], $extra));
    }

    /** Send one customer message through the real job and return the newest bot message. */
    private function turn(Conversation $conversation, string $content): Message
    {
        $inbound = Message::create([
            'conversation_id' => $conversation->id,
            'content' => $content,
            'direction' => 'inbound',
            'is_ai' => false,
        ]);
        (new ProcessAutoReply($inbound->id))->handle();

        return Message::where('conversation_id', $conversation->id)
            ->where('direction', 'outbound')
            ->orderByDesc('id')
            ->firstOrFail();
    }

    private function assertNoLlmCall(): void
    {
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'api.groq.com'));
    }

    /** @test */
    public function product_list_then_number_three_selects_pants_and_offers_its_size_with_price(): void
    {
        $fixture = $this->fixture();
        $this->fakeSalla();

        $list = $this->turn($fixture['conversation'], 'show me your products');
        $this->assertStringContainsString('Cotton Pants', $list->content);
        $this->assertStringContainsString('3. Cotton Pants', $list->content);

        $pick = $this->turn($fixture['conversation'], '3');
        $this->assertStringContainsString('Cotton Pants', $pick->content);
        $this->assertStringContainsString('74 SAR', $pick->content);
        $this->assertStringContainsString('Size', $pick->content);
        $this->assertStringContainsString('S', $pick->content);
        $this->assertStringContainsString('M', $pick->content);
        $this->assertStringNotContainsString('Fancy Dress', $pick->content);

        $state = $fixture['conversation']->fresh()->checkout_state;
        $this->assertSame((string) self::PANTS_ID, (string) ($state['salla_product_id'] ?? ''));
        $this->assertSame(1, $state['quantity'] ?? null);

        $this->assertNoLlmCall();
    }

    /** @test */
    public function product_link_then_size_then_details_then_confirm_creates_the_salla_order(): void
    {
        $fixture = $this->fixture();
        $this->fakeSalla();
        $conversation = $fixture['conversation'];

        // 1. A pasted product link starts checkout and asks for the size.
        $link = $this->turn($conversation, 'https://store.salla.sa/cotton-pants/p' . self::PANTS_ID);
        $this->assertStringContainsString('Cotton Pants', $link->content);
        $this->assertStringContainsString('74 SAR', $link->content);
        $this->assertSame((string) self::PANTS_ID, (string) $conversation->fresh()->checkout_state['salla_product_id']);

        // 2. Size M is chosen by name.
        $size = $this->turn($conversation, 'M');
        $state = $conversation->fresh()->checkout_state;
        $this->assertSame((string) self::PANTS_ID, (string) $state['salla_product_id']);
        $this->assertSame(1, $state['quantity'] ?? null);
        $this->assertStringNotContainsString('product list', strtolower($size->content));

        // 3. Name and phone.
        $details = $this->turn($conversation, 'My name is Mazen Hossny, phone 01152879755');
        $this->assertSame('Mazen Hossny', $conversation->fresh()->checkout_state['full_name'] ?? null);

        // 4. Address in Cairo.
        $address = $this->turn($conversation, 'Address: 12 Tahrir Street, Cairo, building 5, block 2');
        $this->assertNotSame('', (string) $address->content);

        // 5. Explicit confirmation of the summary must create the Salla order.
        $confirm = $this->turn($conversation, 'confirm order');
        $finalState = $conversation->fresh()->checkout_state;
        $this->assertSame('completed', $finalState['status'] ?? null, 'confirm order must complete the checkout: ' . $confirm->source . ' | ' . str_replace("\n", ' / ', (string) $confirm->content));
        $this->assertSame('990001', (string) ($finalState['order_id'] ?? ''));

        Http::assertSent(fn ($request) => $request->method() === 'POST'
            && str_contains($request->url(), 'api.salla.dev/admin/v2/orders'));
        $this->assertNoLlmCall();
    }

    /** @test */
    public function a_digit_resolves_only_against_the_newest_list(): void
    {
        $fixture = $this->fixture();
        $this->fakeSalla();
        $conversation = $fixture['conversation'];

        $this->turn($conversation, 'show me your products');
        $this->turn($conversation, 'show me your products');

        $older = Message::where('conversation_id', $conversation->id)->where('direction', 'outbound')->orderBy('id')->first();
        $newer = Message::where('conversation_id', $conversation->id)->where('direction', 'outbound')->orderByDesc('id')->first();
        $this->assertNull(data_get($older->fresh()->metadata, 'pending_product_choices'), 'older list must be cleared');
        $this->assertNotNull(data_get($newer->fresh()->metadata, 'pending_product_choices'), 'newest list must hold the choices');
    }
}
