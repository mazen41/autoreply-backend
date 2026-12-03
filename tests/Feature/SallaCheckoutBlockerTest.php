<?php

namespace Tests\Feature;

use App\Models\Channel;
use App\Services\SallaService;
use App\Support\OrderFlowLog;
use Tests\TestCase;

/**
 * Regression: when a Salla order payload cannot be built, the blocker must be the
 * field that actually failed, with its value. Previously every null was reported
 * as 'delivery_city', so a rejected phone looked like a city problem forever.
 */
class SallaCheckoutBlockerTest extends TestCase
{
    private function diagnose(string $phone, string $address = '12 Tahrir Street, Cairo', string $cityHint = 'Cairo'): array
    {
        $service = app(SallaService::class);
        $method = new \ReflectionMethod($service, 'diagnoseCanonicalPayloadBlocker');
        $method->setAccessible(true);

        // Phone checks run before any database lookup, so an unsaved channel is enough.
        return $method->invoke($service, new Channel(['id' => 1]), $phone, $address, $cityHint);
    }

    /** @test */
    public function a_saudi_prefixed_number_the_checkout_stores_but_salla_rejects_is_reported_as_phone(): void
    {
        // Passes OrderCheckoutService's phone extraction, fails SallaPhoneHelper's mobile check.
        $result = $this->diagnose('+966 12345678');

        $this->assertSame('phone', $result['field']);
        $this->assertSame('+966 12345678', $result['value']);
        $this->assertSame('phone_invalid_format', $result['reason']);
    }

    /** @test */
    public function a_phone_whose_country_cannot_be_determined_is_reported_as_phone(): void
    {
        $result = $this->diagnose('0115287975');

        $this->assertSame('phone', $result['field']);
        $this->assertSame('0115287975', $result['value']);
        $this->assertSame('phone_country_not_determined', $result['reason']);
    }

    /** @test */
    public function an_empty_address_is_reported_as_address_not_city(): void
    {
        $result = $this->diagnose('01152879755', '   ', 'Cairo');

        $this->assertSame('address', $result['field']);
        $this->assertSame('address_empty', $result['reason']);
    }

    /** @test */
    public function the_order_flow_log_records_the_failed_check_and_value(): void
    {
        $path = storage_path('logs/order-flow.log');
        @unlink($path);

        OrderFlowLog::write('payload_null', ['failed_check' => 'phone', 'value' => '+966 12345678']);

        $this->assertFileExists($path);
        $line = trim(file_get_contents($path));
        $this->assertStringContainsString('"event":"payload_null"', $line);
        $this->assertStringContainsString('"failed_check":"phone"', $line);
        $this->assertStringContainsString('+966 12345678', $line);
        @unlink($path);
    }

    /** @test */
    public function a_name_and_phone_message_is_not_taken_as_the_delivery_address(): void
    {
        $checkout = app(\App\Services\OrderCheckoutService::class);

        // The phone's digits used to satisfy the "multiple components" address rule.
        $this->assertFalse($checkout->isAcceptableAddressValue('My name is Mazen Hossny, phone 01152879755', false));
        $this->assertTrue($checkout->isAcceptableAddressValue('12 Tahrir Street, Cairo, building 5, block 2', false));
    }
}