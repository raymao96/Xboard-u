<?php

namespace Tests\Feature\Order;

use App\Models\Knowledge;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\User;
use App\Services\OrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OrderAdminFilterAndCancelTest extends TestCase
{
    use RefreshDatabase;

    private string $adminBase;
    private User $admin;
    private Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();
        $this->adminBase = '/api/v2/' . hash('crc32b', config('app.key'));
        $this->admin = User::create([
            'email' => 'admin-' . Str::random(6) . '@example.test',
            'password' => 'fixture',
            'token' => Str::random(32),
            'uuid' => (string) Str::uuid(),
            'is_admin' => true,
        ]);
        $this->plan = Plan::create([
            'name' => 'Starter',
            'group_id' => 1,
            'transfer_enable' => 100,
            'prices' => ['monthly' => 50],
            'show' => true,
            'sell' => true,
        ]);
    }

    private function makeUser(array $attrs = []): User
    {
        return User::create($attrs + [
            'email' => Str::random(8) . '@example.test',
            'password' => 'fixture',
            'token' => Str::random(32),
            'uuid' => (string) Str::uuid(),
        ]);
    }

    private function makeOrder(User $user, array $attrs = []): Order
    {
        return Order::create($attrs + [
            'user_id' => $user->id,
            'plan_id' => $this->plan->id,
            'period' => Plan::PERIOD_MONTHLY,
            'type' => Order::TYPE_NEW_PURCHASE,
            'trade_no' => 'T' . Str::random(16),
            'total_amount' => 1000,
            'status' => Order::STATUS_PENDING,
        ]);
    }

    public function test_admin_order_fetch_returns_options_and_filters_remarks_and_payment_categories(): void
    {
        $vip = $this->makeUser(['remarks' => 'VIP']);
        $plain = $this->makeUser(['remarks' => null]);

        $payment = Payment::create([
            'payment' => 'EPay',
            'uuid' => bin2hex(random_bytes(16)),
            'name' => 'Gateway A',
            'enable' => true,
            'config' => ['url' => 'https://gateway.invalid', 'pid' => '1', 'key' => 'secret'],
        ]);

        $paidByGateway = $this->makeOrder($vip, [
            'payment_id' => $payment->id,
            'status' => Order::STATUS_COMPLETED,
            'total_amount' => 1000,
        ]);
        $orphaned = $this->makeOrder($vip, [
            'payment_id' => 99999,
            'status' => Order::STATUS_COMPLETED,
            'total_amount' => 1000,
        ]);
        $manual = $this->makeOrder($plain, [
            'callback_no' => 'manual_operation',
            'status' => Order::STATUS_COMPLETED,
            'total_amount' => 1000,
        ]);
        $free = $this->makeOrder($plain, [
            'payment_id' => null,
            'status' => Order::STATUS_COMPLETED,
            'total_amount' => 0,
        ]);
        $unpaid = $this->makeOrder($plain, [
            'payment_id' => null,
            'status' => Order::STATUS_PENDING,
            'total_amount' => 1000,
        ]);

        Sanctum::actingAs($this->admin);

        $all = $this->postJson($this->adminBase . '/order/fetch', ['pageSize' => 50])
            ->assertOk()
            ->assertJsonPath('remarks_options', ['VIP'])
            ->assertJsonPath('payment_options.0.id', $payment->id)
            ->assertJsonPath('payment_options.1.id', 99999)
            ->assertJsonPath('payment_options.1.deleted', true);

        $this->assertCount(5, $all->json('data'));

        $this->postJson($this->adminBase . '/order/fetch', [
            'filter' => [['id' => 'user_remarks', 'value' => ['VIP']]],
        ])->assertOk()->assertJsonCount(2, 'data');

        $this->postJson($this->adminBase . '/order/fetch', [
            'filter' => [['id' => 'user_remarks', 'value' => ['__EMPTY__']]],
        ])->assertOk()->assertJsonCount(3, 'data');

        $manualRes = $this->postJson($this->adminBase . '/order/fetch', [
            'filter' => [['id' => 'payment_id', 'value' => ['__MANUAL__']]],
        ])->assertOk()->assertJsonCount(1, 'data');
        $this->assertSame($manual->id, $manualRes->json('data.0.id'));

        $freeRes = $this->postJson($this->adminBase . '/order/fetch', [
            'filter' => [['id' => 'payment_id', 'value' => ['__FREE__']]],
        ])->assertOk()->assertJsonCount(1, 'data');
        $this->assertSame($free->id, $freeRes->json('data.0.id'));

        $emptyRes = $this->postJson($this->adminBase . '/order/fetch', [
            'filter' => [['id' => 'payment_id', 'value' => ['__EMPTY__']]],
        ])->assertOk()->assertJsonCount(1, 'data');
        $this->assertSame($unpaid->id, $emptyRes->json('data.0.id'));

        $gatewayRes = $this->postJson($this->adminBase . '/order/fetch', [
            'filter' => [['id' => 'payment_id', 'value' => [(string) $payment->id]]],
        ])->assertOk()->assertJsonCount(1, 'data');
        $this->assertSame($paidByGateway->id, $gatewayRes->json('data.0.id'));

        $orphanRes = $this->postJson($this->adminBase . '/order/fetch', [
            'filter' => [['id' => 'payment_id', 'value' => [99999]]],
        ])->assertOk()->assertJsonCount(1, 'data');
        $this->assertSame($orphaned->id, $orphanRes->json('data.0.id'));
    }

    public function test_cancel_does_not_restore_discounted_surplus_orders(): void
    {
        $owner = $this->makeUser();
        $other = $this->makeUser();

        $ownSource = $this->makeOrder($owner, ['status' => Order::STATUS_DISCOUNTED]);
        $otherSource = $this->makeOrder($other, ['status' => Order::STATUS_DISCOUNTED]);

        $pending = $this->makeOrder($owner, [
            'status' => Order::STATUS_PENDING,
            'surplus_order_ids' => [$ownSource->id, $otherSource->id],
        ]);

        $this->assertTrue((new OrderService($pending))->cancel());
        $this->assertSame(Order::STATUS_CANCELLED, $pending->fresh()->status);
        $this->assertSame(Order::STATUS_DISCOUNTED, $ownSource->fresh()->status);
        $this->assertSame(Order::STATUS_DISCOUNTED, $otherSource->fresh()->status);
    }

    public function test_admin_user_balance_filter_uses_cents(): void
    {
        $rich = $this->makeUser(['balance' => 1500]);
        $this->makeUser(['balance' => 500]);

        Sanctum::actingAs($this->admin);
        $res = $this->postJson($this->adminBase . '/user/fetch', [
            'filter' => [['id' => 'balance', 'value' => 'gte:1000']],
        ])->assertOk()->assertJsonCount(1, 'data');

        $this->assertSame($rich->id, $res->json('data.0.id'));
    }

    public function test_admin_knowledge_fetch_includes_language_column(): void
    {
        Knowledge::create([
            'language' => 'zh-TW',
            'category' => 'Guide',
            'title' => 'Test Doc',
            'body' => 'Body',
            'show' => true,
            'sort' => 1,
        ]);

        Sanctum::actingAs($this->admin);
        $this->getJson($this->adminBase . '/knowledge/fetch')
            ->assertOk()
            ->assertJsonPath('data.0.language', 'zh-TW');
    }
}
