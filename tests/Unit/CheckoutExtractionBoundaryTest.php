<?php

namespace Tests\Unit;

use App\Models\Conversation;
use App\Services\OrderCheckoutService;
use PHPUnit\Framework\TestCase;

/**
 * Regression: a single-sentence checkout message must not leak the next
 * labelled field into the address ("Cairo. My phone is ...") or leave a
 * sentence-final period on the phone number.
 */
class CheckoutExtractionBoundaryTest extends TestCase
{
    private const MESSAGE = 'My name is Mazen Hossny. My address is Cairo. My phone is 01152879755. Email is mazen@example.com, postal code 11511, building number 123, block 5, district Nasr City, coordinates 30.0444,31.2357.';

    private function extract(): array
    {
        $conversation = new Conversation();
        $conversation->id = 1;
        $conversation->checkout_state = ['salla_product_id' => '523147668', 'product_name' => 'Fancy Dress'];

        return (new OrderCheckoutService())->extractAndMergeState($conversation, self::MESSAGE, null, false);
    }

    public function test_address_stops_before_the_next_labelled_field(): void
    {
        $this->assertSame('Cairo', $this->extract()['address']);
    }

    public function test_phone_has_no_trailing_sentence_period(): void
    {
        $this->assertSame('01152879755', $this->extract()['phone']);
    }

    public function test_confirmation_and_chat_text_never_become_a_delivery_city(): void
    {
        foreach (['Yes, please confirm', 'I want this one', 'confirm order'] as $text) {
            $conversation = new Conversation();
            $conversation->id = 1;
            $conversation->checkout_state = ['salla_product_id' => '523147668', 'delivery_city' => '1'];
            $state = (new OrderCheckoutService())->extractAndMergeState($conversation, $text, null, false);
            $this->assertSame('1', $state['delivery_city'] ?? null, "'{$text}' must not overwrite the resolved city");
        }
    }
}
