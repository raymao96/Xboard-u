<?php

namespace Tests\Feature\Admin;

use App\Http\Controllers\V2\Admin\TicketController;
use App\Models\Ticket;
use App\Models\User;
use App\Models\UserLoginLog;
use App\Support\ClientIp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class TicketLatestLoginTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(string $email): User
    {
        $id = DB::table('v2_user')->insertGetId([
            'email' => $email,
            'password' => 'test',
            'token' => bin2hex(random_bytes(16)),
            'uuid' => (string) Str::uuid(),
            'is_admin' => false,
            'created_at' => time(),
            'updated_at' => time(),
        ]);

        return User::findOrFail($id);
    }

    private function createTicket(User $user, string $subject = 'Source IP check'): Ticket
    {
        return Ticket::create([
            'user_id' => $user->id,
            'subject' => $subject,
            'level' => 1,
            'status' => 0,
            'reply_status' => 0,
        ]);
    }

    public function test_detail_returns_latest_login_with_non_sensitive_fields_only(): void
    {
        $user = $this->createUser('login-ip@example.test');
        $ticket = $this->createTicket($user);

        UserLoginLog::query()->create([
            'user_id' => $user->id,
            'ip' => '203.0.113.10',
            'ip_subnet' => '203.0.113.0/24',
            'ip_location' => '广东联通',
            'user_agent' => 'Mozilla/5.0 Older Browser',
            'device_summary' => 'Windows / Chrome',
            'login_type' => UserLoginLog::TYPE_PASSWORD,
            'created_at' => 1700000100,
        ]);

        UserLoginLog::query()->create([
            'user_id' => $user->id,
            'ip' => '115.60.12.34',
            'ip_subnet' => '115.60.12.0/24',
            'ip_location' => '河南电信',
            'user_agent' => 'Mozilla/5.0 Same Second First',
            'device_summary' => 'macOS / Safari',
            'login_type' => UserLoginLog::TYPE_PASSWORD,
            'created_at' => 1700000200,
        ]);

        UserLoginLog::query()->create([
            'user_id' => $user->id,
            'ip' => '115.60.12.99',
            'ip_subnet' => '115.60.12.0/24',
            'ip_location' => '河南电信',
            'user_agent' => 'Mozilla/5.0 Sensitive UA',
            'device_summary' => 'iOS / Safari',
            'login_type' => UserLoginLog::TYPE_QUICK_LOGIN,
            'created_at' => 1700000200,
        ]);

        $response = app(TicketController::class)->fetch(
            Request::create('/ticket/fetch?id=' . $ticket->id, 'GET', ['id' => $ticket->id])
        );
        $payload = json_decode($response->getContent(), true);

        $this->assertSame([
            'ip' => '115.60.12.99',
            'ip_subnet' => '115.60.12.0/24',
            'ip_location' => '河南电信',
            'device_summary' => 'iOS / Safari',
            'created_at' => 1700000200,
        ], $payload['data']['latest_login']);
        $this->assertArrayNotHasKey('user_agent', $payload['data']['latest_login']);
        $this->assertArrayNotHasKey('login_type', $payload['data']['latest_login']);
    }

    public function test_detail_returns_null_when_no_login_log_and_list_omits_latest_login(): void
    {
        $user = $this->createUser('no-login@example.test');
        $ticket = $this->createTicket($user, 'No login history');

        $detailResponse = app(TicketController::class)->fetch(
            Request::create('/ticket/fetch?id=' . $ticket->id, 'GET', ['id' => $ticket->id])
        );
        $detailPayload = json_decode($detailResponse->getContent(), true);

        $this->assertArrayHasKey('latest_login', $detailPayload['data']);
        $this->assertNull($detailPayload['data']['latest_login']);

        $listResponse = app(TicketController::class)->fetch(
            Request::create('/ticket/fetch', 'POST', ['current' => 1, 'pageSize' => 10])
        );
        $listPayload = json_decode($listResponse->getContent(), true);

        $this->assertCount(1, $listPayload['data']);
        $this->assertArrayNotHasKey('latest_login', $listPayload['data'][0]);
    }

    public function test_detail_localizes_latest_login_location_by_lang_query_param(): void
    {
        $user = $this->createUser('ticket-i18n@example.test');
        $ticket = $this->createTicket($user, 'Localized IP');

        UserLoginLog::query()->create([
            'user_id' => $user->id,
            'ip' => '203.0.113.42',
            'ip_subnet' => '203.0.113.0/24',
            'ip_location' => '河南联通',
            'user_agent' => 'ua',
            'device_summary' => 'macOS / Chrome',
            'login_type' => UserLoginLog::TYPE_PASSWORD,
            'created_at' => 1700000300,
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

            $enResponse = app(TicketController::class)->fetch(
                Request::create('/ticket/fetch?id=' . $ticket->id . '&lang=en-US', 'GET', ['id' => $ticket->id, 'lang' => 'en-US'])
            );
            $enPayload = json_decode($enResponse->getContent(), true);
            $this->assertSame('China, Henan (China Unicom)', $enPayload['data']['latest_login']['ip_location']);

            $zhResponse = app(TicketController::class)->fetch(
                Request::create('/ticket/fetch?id=' . $ticket->id . '&lang=zh-TW', 'GET', ['id' => $ticket->id, 'lang' => 'zh-TW'])
            );
            $zhPayload = json_decode($zhResponse->getContent(), true);
            $this->assertSame('河南联通', $zhPayload['data']['latest_login']['ip_location']);
        } finally {
            ClientIp::resetGeoIpReaders();
        }
    }

    public function test_ticket_creation_captures_client_ip_without_login_log(): void
    {
        $user = $this->createUser('session-only@example.test');

        $createRequest = Request::create('/api/v1/user/ticket/save', 'POST', [], [], [], [
            'REMOTE_ADDR' => '172.16.0.10',
            'HTTP_CF_CONNECTING_IP' => '203.0.113.77',
            'HTTP_USER_AGENT' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 Chrome/131.0.0.0 Safari/537.36',
        ]);

        $ticket = (new \App\Services\TicketService())->createTicket(
            $user->id,
            'Session user ticket',
            1,
            'Hello from existing session',
            [],
            $createRequest
        );

        $detailResponse = app(TicketController::class)->fetch(
            Request::create('/ticket/fetch?id=' . $ticket->id, 'GET', ['id' => $ticket->id])
        );
        $detailPayload = json_decode($detailResponse->getContent(), true);

        $this->assertSame('203.0.113.77', $detailPayload['data']['latest_login']['ip']);
        $this->assertSame('203.0.113.0/24', $detailPayload['data']['latest_login']['ip_subnet']);
        $this->assertSame('macOS / Chrome', $detailPayload['data']['latest_login']['device_summary']);
        $this->assertIsInt($detailPayload['data']['latest_login']['created_at']);
        $this->assertArrayNotHasKey('client_ip', $detailPayload['data']);

        $listResponse = app(TicketController::class)->fetch(
            Request::create('/ticket/fetch', 'POST', ['current' => 1, 'pageSize' => 10])
        );
        $listPayload = json_decode($listResponse->getContent(), true);
        $this->assertArrayNotHasKey('latest_login', $listPayload['data'][0]);
        $this->assertArrayNotHasKey('client_ip', $listPayload['data'][0]);
    }

    public function test_ticket_ip_overrides_login_log_updates_on_user_reply_and_ignores_admin_reply(): void
    {
        $user = $this->createUser('multi-ip@example.test');
        $admin = $this->createUser('admin@example.test');
        DB::table('v2_user')->where('id', $admin->id)->update(['is_admin' => true]);

        UserLoginLog::query()->create([
            'user_id' => $user->id,
            'ip' => '198.51.100.10',
            'ip_subnet' => '198.51.100.0/24',
            'ip_location' => '旧登录地',
            'user_agent' => 'Mozilla/5.0 Windows',
            'device_summary' => 'Windows / Chrome',
            'login_type' => UserLoginLog::TYPE_PASSWORD,
            'created_at' => 1700000100,
        ]);

        $ticketService = new \App\Services\TicketService();
        $createRequest = Request::create('/api/v1/user/ticket/save', 'POST', [], [], [], [
            'REMOTE_ADDR' => '172.16.0.10',
            'HTTP_CF_CONNECTING_IP' => '203.0.113.55',
            'HTTP_USER_AGENT' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) Safari/604.1',
        ]);
        $ticket = $ticketService->createTicket($user->id, 'IP override check', 1, 'First message', [], $createRequest);

        $detailAfterCreate = json_decode(
            app(TicketController::class)->fetch(Request::create('/ticket/fetch?id=' . $ticket->id, 'GET', ['id' => $ticket->id]))->getContent(),
            true
        );
        $this->assertSame('203.0.113.55', $detailAfterCreate['data']['latest_login']['ip']);
        $this->assertSame('iOS / Safari', $detailAfterCreate['data']['latest_login']['device_summary']);

        $userReplyRequest = Request::create('/api/v1/user/ticket/reply', 'POST', [], [], [], [
            'REMOTE_ADDR' => '172.16.0.10',
            'HTTP_CF_CONNECTING_IP' => '203.0.113.88',
            'HTTP_USER_AGENT' => 'Mozilla/5.0 (Linux; Android 15; Pixel 9) Chrome/131.0.0.0 Mobile Safari/537.36',
        ]);
        $this->assertNotFalse($ticketService->reply($ticket, 'User follow-up', $user->id, [], false, $userReplyRequest));

        $detailAfterUserReply = json_decode(
            app(TicketController::class)->fetch(Request::create('/ticket/fetch?id=' . $ticket->id, 'GET', ['id' => $ticket->id]))->getContent(),
            true
        );
        $this->assertSame('203.0.113.88', $detailAfterUserReply['data']['latest_login']['ip']);
        $this->assertSame('Android / Chrome', $detailAfterUserReply['data']['latest_login']['device_summary']);

        $adminReplyRequest = Request::create('/api/v2/admin/ticket/reply', 'POST', [], [], [], [
            'REMOTE_ADDR' => '172.16.0.10',
            'HTTP_CF_CONNECTING_IP' => '192.0.2.99',
            'HTTP_USER_AGENT' => 'Mozilla/5.0 (X11; Linux x86_64) Firefox/133.0',
        ]);
        $this->assertNotFalse($ticketService->reply($ticket, 'Admin response', $admin->id, [], false, $adminReplyRequest));

        $detailAfterAdminReply = json_decode(
            app(TicketController::class)->fetch(Request::create('/ticket/fetch?id=' . $ticket->id, 'GET', ['id' => $ticket->id]))->getContent(),
            true
        );
        $this->assertSame('203.0.113.88', $detailAfterAdminReply['data']['latest_login']['ip']);
        $this->assertSame('Android / Chrome', $detailAfterAdminReply['data']['latest_login']['device_summary']);
    }
}
