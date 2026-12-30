<?php

namespace Tests\Feature\Admin;

use App\Http\Controllers\V1\User\OrderController as UserOrderController;
use App\Http\Controllers\V2\Admin\OrderController as AdminOrderController;
use App\Http\Resources\OrderResource;
use App\Models\Order;
use App\Models\Plan;
use App\Models\User;
use App\Services\OrderService;
use App\Support\ClientIp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Tests\TestCase;

class OrderSourceIpTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(array $fields = []): User
    {
        return User::withoutEvents(fn () => User::create($fields + [
            'uuid' => (string) Str::uuid(),
            'email' => Str::random(12) . '@example.test',
            'password' => 'fixture',
            'token' => Str::random(22),
            'balance' => 0,
        ]));
    }

    private function createPlan(array $prices = ['monthly' => 5]): Plan
    {
        return Plan::create([
            'name' => 'Starter',
            'group_id' => 1,
            'transfer_enable' => 100,
            'prices' => $prices,
            'show' => true,
            'sell' => true,
            'renew' => true,
        ]);
    }

    public function test_order_creation_captures_client_ip_and_exposes_source_ip_only_in_admin_detail(): void
    {
        $user = $this->createUser();
        $plan = $this->createPlan();

        $createRequest = Request::create('/api/v1/user/order/save', 'POST', [], [], [], [
            'REMOTE_ADDR' => '172.16.0.10',
            'HTTP_CF_CONNECTING_IP' => '203.0.113.77',
            'HTTP_USER_AGENT' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 Chrome/131.0.0.0 Safari/537.36',
        ]);

        $order = OrderService::createFromRequest($user, $plan, 'monthly', null, $createRequest);

        $detailResponse = app(AdminOrderController::class)->detail(
            Request::create('/order/detail', 'POST', ['id' => $order->id])
        );
        $detailPayload = json_decode($detailResponse->getContent(), true);

        $this->assertSame('203.0.113.77', $detailPayload['data']['source_ip']['ip']);
        $this->assertSame('203.0.113.0/24', $detailPayload['data']['source_ip']['ip_subnet']);
        $this->assertSame('macOS / Chrome', $detailPayload['data']['source_ip']['device_summary']);
        $this->assertIsInt($detailPayload['data']['source_ip']['created_at']);
        $this->assertArrayNotHasKey('client_ip', $detailPayload['data']);
        $this->assertArrayNotHasKey('client_ip_subnet', $detailPayload['data']);
        $this->assertArrayNotHasKey('client_ip_location', $detailPayload['data']);
        $this->assertArrayNotHasKey('client_device_summary', $detailPayload['data']);
        $this->assertArrayNotHasKey('client_ip_recorded_at', $detailPayload['data']);

        $listResponse = app(AdminOrderController::class)->fetch(
            Request::create('/order/fetch', 'POST', ['current' => 1, 'pageSize' => 10])
        );
        $listPayload = json_decode($listResponse->getContent(), true);
        $this->assertCount(1, $listPayload['data']);
        $this->assertArrayNotHasKey('source_ip', $listPayload['data'][0]);
        $this->assertArrayNotHasKey('client_ip', $listPayload['data'][0]);

        $userResource = OrderResource::make($order->fresh()->load('plan'))->resolve();
        $this->assertArrayNotHasKey('source_ip', $userResource);
        $this->assertArrayNotHasKey('client_ip', $userResource);
    }

    public function test_admin_assign_does_not_capture_admin_ip_and_detail_returns_null_source_ip(): void
    {
        $user = $this->createUser();
        $plan = $this->createPlan();

        $assignRequest = \App\Http\Requests\Admin\OrderAssign::create('/order/assign', 'POST', [
            'email' => $user->email,
            'plan_id' => $plan->id,
            'period' => 'monthly',
            'total_amount' => 500,
        ], [], [], [
            'REMOTE_ADDR' => '172.16.0.10',
            'HTTP_CF_CONNECTING_IP' => '192.0.2.99',
            'HTTP_USER_AGENT' => 'Mozilla/5.0 (X11; Linux x86_64) Firefox/133.0',
        ]);

        $assignResponse = app(AdminOrderController::class)->assign($assignRequest);
        $tradeNo = json_decode($assignResponse->getContent(), true)['data'];
        $order = Order::where('trade_no', $tradeNo)->firstOrFail();

        $this->assertNull($order->client_ip);

        $detailResponse = app(AdminOrderController::class)->detail(
            Request::create('/order/detail', 'POST', ['id' => $order->id])
        );
        $detailPayload = json_decode($detailResponse->getContent(), true);

        $this->assertArrayHasKey('source_ip', $detailPayload['data']);
        $this->assertNull($detailPayload['data']['source_ip']);
    }

    public function test_user_checkout_backfills_client_ip_only_when_missing(): void
    {
        $plan = $this->createPlan(['monthly' => 5]);

        // Case 1: Admin-assigned zero-amount order has no client_ip; user checkout backfills it.
        $userA = $this->createUser();
        $assignedOrder = Order::create([
            'user_id' => $userA->id,
            'plan_id' => $plan->id,
            'trade_no' => 'assigned-zero-' . Str::random(8),
            'status' => Order::STATUS_PENDING,
            'type' => Order::TYPE_NEW_PURCHASE,
            'period' => 'monthly',
            'total_amount' => 0,
        ]);

        $checkoutReqA = Request::create('/api/v1/user/order/checkout', 'POST', [
            'trade_no' => $assignedOrder->trade_no,
        ], [], [], [
            'REMOTE_ADDR' => '172.16.0.10',
            'HTTP_CF_CONNECTING_IP' => '203.0.113.45',
            'HTTP_USER_AGENT' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) Safari/604.1',
        ]);
        $checkoutReqA->setUserResolver(fn () => $userA);

        $resA = app(UserOrderController::class)->checkout($checkoutReqA);
        $this->assertSame(200, $resA->getStatusCode());

        $assignedOrder->refresh();
        $this->assertSame('203.0.113.45', $assignedOrder->client_ip);
        $this->assertSame('203.0.113.0/24', $assignedOrder->client_ip_subnet);
        $this->assertSame('iOS / Safari', $assignedOrder->client_device_summary);

        // Case 2: Order already has client_ip from creation; user checkout from another IP preserves it.
        $userB = $this->createUser(['balance' => 500]);
        $createReqB = Request::create('/api/v1/user/order/save', 'POST', [], [], [], [
            'REMOTE_ADDR' => '172.16.0.10',
            'HTTP_CF_CONNECTING_IP' => '203.0.113.10',
            'HTTP_USER_AGENT' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) Chrome/131.0.0.0 Safari/537.36',
        ]);
        $createdOrder = OrderService::createFromRequest($userB, $plan, 'monthly', null, $createReqB);

        $checkoutReqB = Request::create('/api/v1/user/order/checkout', 'POST', [
            'trade_no' => $createdOrder->trade_no,
        ], [], [], [
            'REMOTE_ADDR' => '172.16.0.10',
            'HTTP_CF_CONNECTING_IP' => '198.51.100.20',
            'HTTP_USER_AGENT' => 'Mozilla/5.0 (Linux; Android 15; Pixel 9) Chrome/131.0.0.0 Mobile Safari/537.36',
        ]);
        $checkoutReqB->setUserResolver(fn () => $userB);

        $resB = app(UserOrderController::class)->checkout($checkoutReqB);
        $this->assertSame(200, $resB->getStatusCode());

        $createdOrder->refresh();
        $this->assertSame('203.0.113.10', $createdOrder->client_ip);
        $this->assertSame('macOS / Chrome', $createdOrder->client_device_summary);
    }

    public function test_detail_localizes_source_ip_location_by_lang_query_param(): void
    {
        $user = $this->createUser();
        $plan = $this->createPlan();

        $order = Order::create([
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'trade_no' => 'i18n-order-' . Str::random(8),
            'status' => Order::STATUS_PENDING,
            'type' => Order::TYPE_NEW_PURCHASE,
            'period' => 'monthly',
            'total_amount' => 500,
            'client_ip' => '203.0.113.42',
            'client_ip_subnet' => '203.0.113.0/24',
            'client_ip_location' => '河南联通',
            'client_device_summary' => 'macOS / Chrome',
            'client_ip_recorded_at' => 1700000300,
        ]);

        $cityReader = new class {
            public function city(string $ip): object
            {
                return (object) [
                    'country' => (object) ['names' => ['en' => 'China', 'ru' => 'Китай']],
                    'subdivisions' => [(object) ['names' => ['en' => 'Henan', 'ru' => 'Хэнань']]],
                    'city' => (object) ['names' => []],
                ];
            }
        };
        $asnReader = new class {
            public function asn(string $ip): object
            {
                return (object) ['autonomousSystemOrganization' => 'China Unicom'];
            }
        };

        try {
            ClientIp::setGeoIpReaders($cityReader, $asnReader);

            $enResponse = app(AdminOrderController::class)->detail(
                Request::create('/order/detail?lang=en-US', 'POST', ['id' => $order->id])
            );
            $enPayload = json_decode($enResponse->getContent(), true);
            $this->assertSame('China, Henan (China Unicom)', $enPayload['data']['source_ip']['ip_location']);

            $zhResponse = app(AdminOrderController::class)->detail(
                Request::create('/order/detail?lang=zh-TW', 'POST', ['id' => $order->id])
            );
            $zhPayload = json_decode($zhResponse->getContent(), true);
            $this->assertSame('河南联通', $zhPayload['data']['source_ip']['ip_location']);
        } finally {
            ClientIp::resetGeoIpReaders();
        }
    }

    public function test_region_normalization_strips_china_prefix_from_taiwan_hong_kong_and_macau(): void
    {
        $this->assertSame('台湾中华电信', ClientIp::normalizeTaiwanLabel('中国台湾省中华电信'));
        $this->assertSame('香港电讯盈科', ClientIp::normalizeTaiwanLabel('中国香港电讯盈科'));
        $this->assertSame('香港 电讯盈科', ClientIp::normalizeTaiwanLabel('中國香港特別行政區 电讯盈科'));
        $this->assertSame('澳门电讯', ClientIp::normalizeTaiwanLabel('中国澳门电讯'));
        $this->assertSame('澳门 電訊', ClientIp::normalizeTaiwanLabel('中國澳門特別行政區 電訊'));
    }
}
