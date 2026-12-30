<?php

namespace Tests\Feature;

use App\Http\Controllers\V1\User\UserController;
use App\Models\Plan;
use App\Models\User;
use App\Services\DeviceStateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Mockery;
use Tests\TestCase;

class UserSubscribeOnlineCountTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_get_subscribe_includes_realtime_online_count_from_device_state_service(): void
    {
        $plan = Plan::create([
            'group_id' => 1,
            'transfer_enable' => 100,
            'name' => 'Traveler Pro',
            'show' => true,
            'sell' => true,
            'device_limit' => 5,
            'prices' => ['monthly' => 1000],
        ]);

        $user = User::create([
            'email' => 'online-test@example.test',
            'password' => password_hash('secret123', PASSWORD_DEFAULT),
            'token' => 'tok_' . uniqid(),
            'uuid' => (string) \Illuminate\Support\Str::uuid(),
            'plan_id' => $plan->id,
            'device_limit' => 5,
            'online_count' => 1,
            'transfer_enable' => 107374182400,
        ]);

        $mock = Mockery::mock(DeviceStateService::class);
        $mock->shouldReceive('getDeviceCount')
            ->once()
            ->with((int) $user->id)
            ->andReturn(2);
        $this->app->instance(DeviceStateService::class, $mock);

        $request = Request::create('/api/v1/user/getSubscribe', 'GET');
        $request->setUserResolver(fn () => $user);

        $response = app(UserController::class)->getSubscribe($request);
        $payload = $response->getData(true);

        $this->assertSame(2, $payload['data']['online_count']);
        $this->assertSame(5, $payload['data']['device_limit']);
    }
}
