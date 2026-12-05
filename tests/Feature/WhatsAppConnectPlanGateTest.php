<?php

namespace Tests\Feature;

use App\Http\Middleware\PlanEnforcement;
use App\Models\BusinessProfile;
use App\Models\Package;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

class WhatsAppConnectPlanGateTest extends TestCase
{
    use RefreshDatabase;

    private function createWorkspace(string $subscriptionStatus = 'none', ?string $endsAt = null): array
    {
        $user = User::factory()->create();
        $business = BusinessProfile::create([
            'user_id' => $user->id,
            'business_name' => 'Test Workspace',
        ]);
        $user->business_id = $business->id;
        $user->save();

        if ($subscriptionStatus !== 'none') {
            $package = Package::create([
                'name' => 'Starter',
                'slug' => 'starter-' . uniqid(),
                'price' => 49,
                'channels_limit' => 5,
                'outbound_messages_limit' => 1000,
                'max_bots' => 2,
                'max_team_members' => 3,
            ]);

            Subscription::create([
                'user_id' => $user->id,
                'business_id' => $business->id,
                'package_id' => $package->id,
                'status' => $subscriptionStatus,
                'starts_at' => now()->subDays(10),
                'ends_at' => $endsAt ? \Carbon\Carbon::parse($endsAt) : now()->addDays(14),
            ]);
        }

        return [$user, $business];
    }

    public function test_whatsapp_channel_connect_is_allowed_on_trial_workspace(): void
    {
        [$user, $business] = $this->createWorkspace('trial');

        $request = Request::create('/api/channels/whatsapp/cloud', 'POST');
        $request->setUserResolver(fn () => $user);

        $middleware = new PlanEnforcement();
        $response = $middleware->handle($request, fn () => response()->json(['ok' => true], 200), 'max_channels');

        $this->assertEquals(200, $response->getStatusCode());
    }

    public function test_whatsapp_channel_connect_is_allowed_on_expired_workspace(): void
    {
        [$user, $business] = $this->createWorkspace('expired', now()->subDay()->toDateTimeString());

        $request = Request::create('/api/channels/whatsapp/cloud', 'POST');
        $request->setUserResolver(fn () => $user);

        $middleware = new PlanEnforcement();
        $response = $middleware->handle($request, fn () => response()->json(['ok' => true], 200), 'max_channels');

        $this->assertEquals(200, $response->getStatusCode());
    }

    public function test_outbound_messages_still_require_active_plan_on_expired_workspace(): void
    {
        [$user, $business] = $this->createWorkspace('expired', now()->subDay()->toDateTimeString());

        $request = Request::create('/api/whatsapp/send', 'POST');
        $request->setUserResolver(fn () => $user);

        $middleware = new PlanEnforcement();
        $response = $middleware->handle($request, fn () => response()->json(['ok' => true], 200), 'max_monthly_messages');

        $this->assertEquals(402, $response->getStatusCode());
        $data = json_decode($response->getContent(), true);
        $this->assertEquals('PLAN_REQUIRED', $data['error_code']);
        $this->assertEquals('max_monthly_messages', $data['limit_type']);
        $this->assertStringContainsString('monthly messages', $data['message']);
    }
}
