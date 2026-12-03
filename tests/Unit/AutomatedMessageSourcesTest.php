<?php

namespace Tests\Unit;

use App\Support\AutomatedMessageSources;
use PHPUnit\Framework\TestCase;

class AutomatedMessageSourcesTest extends TestCase
{
    public function test_deterministic_checkout_replies_are_automated(): void
    {
        $this->assertTrue(AutomatedMessageSources::isAutomated('salla_order_summary'));
        $this->assertTrue(AutomatedMessageSources::isAutomated('handoff_holding_reply'));
        $this->assertTrue(AutomatedMessageSources::isAutomated('salla_product_details_unavailable'));
    }

    public function test_campaign_sources_remain_automated(): void
    {
        foreach (AutomatedMessageSources::CAMPAIGN as $source) {
            $this->assertTrue(AutomatedMessageSources::isAutomated($source), $source);
        }
    }

    public function test_human_and_unknown_sources_are_not_automated(): void
    {
        $this->assertFalse(AutomatedMessageSources::isAutomated('manual'));
        $this->assertFalse(AutomatedMessageSources::isAutomated(null));
        $this->assertFalse(AutomatedMessageSources::isAutomated(''));
        // AI replies are is_ai = true and are counted as AI, not as automated.
        $this->assertFalse(AutomatedMessageSources::isAutomated('ai'));
    }

    public function test_list_has_no_duplicates(): void
    {
        $all = AutomatedMessageSources::all();
        $this->assertSame(count($all), count(array_unique($all)));
    }
}
