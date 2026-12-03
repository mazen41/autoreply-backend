<?php

namespace Tests\Feature;

use App\Jobs\ProcessAutoReply;
use App\Models\Bot;
use App\Models\BusinessProfile;
use App\Models\Channel;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Package;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * The checkout summary reads salla_variant_price, product_price and salla_product_id.
 * A checkout state that lacks those keys must degrade to the named
 * "product details unavailable" clarification, not a fatal undefined-index error.
 */
class SallaSummaryMissingKeysTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['services.groq.api_key' => 'test-groq-key']);
        Http::fake(['*' => Http::response([], 200)]);
        Log::shouldReceive('info')->zeroOrMoreTimes();
        Log::shouldReceive('error')->zeroOrMoreTimes();
        Log::shouldReceive('warning')->zeroOrMoreTimes();

        Package::create([
            'name' => 'Free', 'name_ar' => 'Free', 'price_monthly' => 0, 'price_yearly' => 0,
            'ai_replies_limit' => -1, 'is_active' => true,
        ]);
    }

    public function test_summary_with_missing_product_keys_degrades_to_named_clarification(): void
    {
        $user = \App\Models\User::factory()->create();
        $business = BusinessProfile::factory()->create([
            'user_id' => $user->id, 'ai_provider' => 'groq', 'auto_order_confirmation_enabled' => false,
        ]);
        $store = Channel::factory()->create([
            'user_id' => $user->id, 'business_id' => $business->id, 'type' => 'salla',
            'status' => 'connected', 'access_token' => 'test-store-token',
        ]);
        $channel = Channel::factory()->create([
            'user_id' => $user->id, 'business_id' => $business->id, 'type' => 'instagram', 'ai_enabled' => true,
        ]);
        $bot = Bot::create([
            'business_profile_id' => $business->id, 'name' => 'Missing Keys Agent',
            'status' => 'active', 'ai_provider' => 'groq', 'ecommerce_channel_id' => $store->id,
        ]);
        $bot->channels()->attach($channel->id, ['is_primary' => true]);

        // Deliberately no salla_product_id, product_name, product_price or salla_variant_price.
        $conversation = Conversation::factory()->create([
            'business_id' => $business->id, 'channel_id' => $channel->id, 'bot_id' => $bot->id,
            'ecommerce_connection_id' => $store->id, 'ai_enabled' => true,
            'checkout_state' => ['confirmation_state' => 'collecting_info'],
        ]);

        $checkoutState = [
            'full_name' => 'Test Customer',
            'phone' => '+966501234567',
            'address' => 'Test Street 1',
            'delivery_city' => 'Riyadh',
        ];
        $fieldStatus = ['is_complete' => true, 'missing_fields' => []];

        $job = new ProcessAutoReply(0);
        $method = new \ReflectionMethod($job, 'handleSallaCheckoutWithoutAi');
        $method->setAccessible(true);

        // Must not throw an undefined-index error.
        $handled = $method->invoke(
            $job, $channel, $conversation, $store, $checkoutState, $fieldStatus, false, null, 'english', false
        );

        $this->assertTrue($handled);

        $conversation->refresh();
        $this->assertSame('selecting_product', $conversation->checkout_state['confirmation_state'] ?? null);

        $clarification = Message::query()
            ->where('conversation_id', $conversation->id)
            ->where('source', 'salla_product_details_unavailable')
            ->first();
        $this->assertNotNull($clarification, 'The missing-product state should send the named clarification.');
        $this->assertStringContainsString('product', strtolower((string) $clarification->content));
    }
}
