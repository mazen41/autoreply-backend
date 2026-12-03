<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use App\Models\User;
use App\Models\BusinessProfile;
use App\Models\Bot;
use App\Models\Channel;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\ProductMessageMap;
use App\Models\Package;
use App\Jobs\ProcessAutoReply;
use App\Services\EmbeddingsService;
use Mockery;

/**
 * End-to-end checkout: product choice (turn 1), customer details with the
 * deterministic order summary (turn 2), and explicit confirmation (turn 3).
 * The order must be placed exactly once, with the values the summary showed.
 */
class SallaOrderPlacedSequenceTest extends TestCase
{
    use RefreshDatabase;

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
            'name' => 'Free',
            'name_ar' => 'Free',
            'price_monthly' => 0,
            'price_yearly' => 0,
            'ai_replies_limit' => -1,
            'is_active' => true,
        ]);
    }

    /** @test */
    public function turn_one_to_three_places_the_order_once_with_the_summarised_details()
    {
        $user = User::factory()->create();
        $business = BusinessProfile::factory()->create([
            'user_id' => $user->id,
            'name' => 'NazBiz Clothes',
            'ai_provider' => 'groq',
        ]);
        $this->activatePaidTestPlan($business);
        try { Redis::del("rate_limit:{$business->id}:{$user->id}"); } catch (\Throwable) {}

        $commerceChannel = Channel::factory()->create([
            'user_id' => $user->id,
            'business_id' => $business->id,
            'type' => 'salla',
            'status' => 'connected',
            'access_token' => 'valid_token',
        ]);
        $channel = Channel::factory()->create([
            'user_id' => $user->id,
            'business_id' => $business->id,
            'type' => 'instagram',
            'status' => 'connected',
            'access_token' => 'test-instagram-token',
            'ai_enabled' => true,
        ]);
        $bot = Bot::create([
            'business_profile_id' => $business->id,
            'name' => 'Salla Order Sequence Agent',
            'status' => 'active',
            'ecommerce_channel_id' => $commerceChannel->id,
        ]);
        $bot->channels()->attach($channel->id, ['is_primary' => true]);
        DB::table('salla_city_catalogs')->insert([
            'country_code' => 'EG',
            'country_id' => 1723506348,
            'status' => 'synced',
            'saved_city_count' => 1,
            'expected_city_count' => 1,
            'synced_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('salla_city_reference_cities')->insert([
            'country_id' => 1723506348,
            'salla_city_id' => 1,
            'name' => 'Cairo',
            'name_en' => 'Cairo',
            'name_ar' => 'القاهرة',
            'normalized_name' => 'cairo',
            'normalized_en' => 'cairo',
            'normalized_ar' => 'القاهرة',
            'synced_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $conversation = Conversation::factory()->create([
            'channel_id' => $channel->id,
            'business_id' => $business->id,
            'bot_id' => $bot->id,
            'ecommerce_connection_id' => $commerceChannel->id,
            'sender_id' => '+201152879755',
            'ai_enabled' => true,
        ]);

        $quotedMessageId = 'WHATSAPP_MSG_ID_SEQ_1';
        ProductMessageMap::create([
            'conversation_id' => $conversation->id,
            'channel_id' => $channel->id,
            'platform_message_id' => $quotedMessageId,
            'salla_product_id' => '523147668',
            'commerce_channel_id' => $commerceChannel->id,
            'commerce_external_id' => '523147668',
            'provider' => 'instagram',
            'commerce_provider' => 'salla',
            'product_name' => 'Fancy Dress',
            'product_price' => 174,
            'currency' => 'SAR',
            'image_url' => 'https://example.com/dress.jpg',
        ]);

        Http::fake([
            'graph.facebook.com/*' => Http::response(['message_id' => 'meta-order-sequence'], 200),
            'api.groq.com/*' => Http::sequence()
                ->push(['choices' => [['message' => ['content' => json_encode([
                    'success' => true,
                    'reply' => 'Great choice! Can I get your full name and address for delivery?',
                    'intent' => 'place_order',
                    'needs_escalation' => false,
                    'confidence' => 0.99,
                    'escalation_reason' => 'none',
                    'needs_images' => false,
                ])]]]], 200)
                ->push(['choices' => [['message' => ['content' => json_encode([
                    'success' => true,
                    'reply' => 'Thanks! Shall I confirm this order?',
                    'intent' => 'place_order',
                    'needs_escalation' => false,
                    'confidence' => 0.99,
                    'escalation_reason' => 'none',
                    'needs_images' => false,
                ])]]]], 200),
            'api.salla.dev/admin/v2/products*' => Http::response([
                'data' => [['id' => 523147668, 'name' => 'Fancy Dress', 'price' => ['amount' => 174, 'currency' => 'SAR']]],
                'pagination' => ['total' => 1, 'count' => 1, 'per_page' => 10, 'current_page' => 1],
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
            'api.salla.dev/admin/v2/orders' => Http::response(['data' => ['id' => 523147668, 'reference_id' => 'SAL-523147668']], 200),
        ]);

        // TURN 1: product choice.
        $msg1 = Message::create([
            'conversation_id' => $conversation->id,
            'content' => 'I want this one',
            'direction' => 'inbound',
            'is_ai' => false,
            'metadata' => ['quoted_message_id' => $quotedMessageId],
        ]);
        (new ProcessAutoReply($msg1->id))->handle();

        // TURN 2: all delivery details in one message; the deterministic summary follows.
        $msg2 = Message::create([
            'conversation_id' => $conversation->id,
            'content' => 'My name is Mazen Hossny. My address is Cairo. My phone is 01152879755. Email is mazen@example.com, postal code 11511, building number 123, block 5, district Nasr City, coordinates 30.0444,31.2357.',
            'direction' => 'inbound',
            'is_ai' => false,
        ]);
        (new ProcessAutoReply($msg2->id))->handle();

        $conversation->refresh();
        $summary = Message::where('conversation_id', $conversation->id)
            ->where('direction', 'outbound')
            ->where('source', 'salla_order_summary')
            ->latest('id')
            ->first();
        $this->assertNotNull($summary, 'turn 2 must send the order summary');
        $this->assertSame((int) $summary->id, (int) $conversation->checkout_state['confirmation_summary_message_id']);

        // TURN 3: explicit confirmation of that summary.
        $msg3 = Message::create([
            'conversation_id' => $conversation->id,
            'content' => 'Yes, please confirm',
            'direction' => 'inbound',
            'is_ai' => false,
            'metadata' => ['quoted_message_id' => (string) $summary->id],
        ]);
        (new ProcessAutoReply($msg3->id))->handle();

        $conversation->refresh();
        $this->assertSame('completed', $conversation->checkout_state['status']);
        $this->assertNotEmpty($conversation->checkout_state['order_id']);
        $this->assertSame('Cairo', $conversation->checkout_state['address']);

        // Exactly one order request, carrying the values the summary showed.
        $orderPosts = Http::recorded(fn ($request) => $request->method() === 'POST'
            && str_contains($request->url(), 'api.salla.dev/admin/v2/orders'));
        $this->assertCount(1, $orderPosts);
        $body = json_encode($orderPosts->first()[0]->data());
        $this->assertStringContainsString('01152879755', $body);
        $this->assertStringContainsString('Cairo', $body);
    }
}
