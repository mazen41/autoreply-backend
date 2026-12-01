<?php

namespace Tests\Unit;

use App\Models\Conversation;
use App\Services\ConfirmationGuard;
use App\Services\OrderClaimGuard;
use Tests\TestCase;

class CheckoutGuardRegressionTest extends TestCase
{
    /** @test */
    public function item_added_claim_is_blocked_when_the_product_is_not_saved()
    {
        $reply = ConfirmationGuard::blockUnsavedItemClaim(
            'Great, I have added it to your order.',
            false,
            'english'
        );

        $this->assertStringNotContainsString('have added it to your order', $reply);
        $this->assertStringContainsString("haven't added", $reply);
    }

    /** @test */
    public function item_added_claim_passes_through_when_the_product_is_saved()
    {
        $original = 'Great, I have added it to your order.';

        $this->assertSame(
            $original,
            ConfirmationGuard::blockUnsavedItemClaim($original, true, 'english')
        );
    }

    /** @test */
    public function unrelated_replies_are_not_changed_by_the_unsaved_item_guard()
    {
        $original = 'Which size would you like? We have S, M and L.';

        $this->assertSame(
            $original,
            ConfirmationGuard::blockUnsavedItemClaim($original, false, 'english')
        );
    }

    /** @test */
    public function completion_claim_without_an_order_attempt_does_not_request_handoff()
    {
        $guard = new OrderClaimGuard();

        $result = $guard->inspect(
            new Conversation(),
            'Your order has been placed successfully.',
            ['salla_product_id' => '123', 'commerce_channel_id' => 5, 'phone' => '0551234567', 'address' => 'Riyadh'],
            ['full_name'],
            'english'
        );

        $this->assertFalse($result['allowed']);
        $this->assertFalse($result['requires_handoff']);
        $this->assertStringContainsString('not submitted', $result['replacement']);
        $this->assertStringNotContainsString("can't verify", $result['replacement']);
        $this->assertStringNotContainsString('verify', strtolower($result['replacement']));
    }

    /** @test */
    public function completion_claim_with_all_fields_known_recovers_with_the_summary_and_no_handoff()
    {
        $guard = new OrderClaimGuard();

        $result = $guard->inspect(
            new Conversation(),
            'Your order has been placed successfully.',
            ['salla_product_id' => '123', 'commerce_channel_id' => 5, 'phone' => '0551234567', 'address' => 'Riyadh'],
            [],
            'english'
        );

        $this->assertFalse($result['requires_handoff']);
        $this->assertTrue($result['should_send_order_summary']);
        $this->assertStringContainsString('confirm order', $result['replacement']);
    }
}
