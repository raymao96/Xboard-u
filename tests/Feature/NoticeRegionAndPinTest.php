<?php

namespace Tests\Feature;

use App\Http\Controllers\V1\User\NoticeController;
use App\Models\Notice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class NoticeRegionAndPinTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(string $email, ?string $remarks = null): User
    {
        $id = DB::table('v2_user')->insertGetId([
            'email' => $email,
            'password' => 'test',
            'token' => bin2hex(random_bytes(16)),
            'uuid' => (string) Str::uuid(),
            'remarks' => $remarks,
            'created_at' => time(),
            'updated_at' => time(),
        ]);

        return User::findOrFail($id);
    }

    private function createNotice(array $attributes): Notice
    {
        return Notice::create(array_merge([
            'title' => 'Notice',
            'content' => 'Content',
            'show' => true,
            'tags' => [],
            'sort' => 10,
        ], $attributes));
    }

    private function setSetting(string $name, string $value): void
    {
        \App\Models\Setting::createOrUpdate($name, $value);
        app(\App\Support\Setting::class)->flush();
    }

    private function fetchFor(
        User $user,
        array $query = [],
        string $host = 'tw.example.test',
        array $headers = []
    ): array {
        $request = Request::create("https://{$host}/api/v1/user/notice/fetch", 'GET', $query);
        foreach ($headers as $key => $value) {
            $request->headers->set($key, $value);
        }
        $request->setUserResolver(static fn (): User => $user);
        $response = app(NoticeController::class)->fetch($request);

        return json_decode($response->getContent(), true);
    }

    public function test_notices_are_filtered_by_matching_host_and_user_remarks(): void
    {
        $this->setSetting('frontend_url_tw', 'https://tw.example.test');
        $this->setSetting('frontend_url_cn', 'https://cn.example.test');

        $twUser = $this->createUser('tw@example.test', 'TW-vip');
        $cnUser = $this->createUser('cn@example.test', 'CN');
        $otherRemarkUser = $this->createUser('other@example.test', 'VIP-custom');

        $allNotice = $this->createNotice([
            'title' => 'All Users',
            'tags' => ['維護'],
            'sort' => 1,
        ]);
        $twNotice = $this->createNotice([
            'title' => 'TW Only',
            'tags' => ['TW', '活動'],
            'sort' => 2,
        ]);
        $cnNotice = $this->createNotice([
            'title' => 'CN Only',
            'tags' => ['CN', '更新'],
            'sort' => 3,
        ]);
        $mismatchNotice = $this->createNotice([
            'title' => 'Region Mismatch Notice',
            'tags' => ['MISMATCH', 'pin', 'popup', '重要'],
            'sort' => 4,
        ]);
        $this->createNotice([
            'title' => 'Hidden TW',
            'show' => false,
            'tags' => ['TW'],
            'sort' => 0,
        ]);

        // Consistent TW host + TW remark -> sees All + TW (not CN, not MISMATCH)
        $twRes = $this->fetchFor($twUser, [], 'tw.example.test');
        $this->assertSame(2, $twRes['total']);
        $this->assertSame([$allNotice->id, $twNotice->id], array_column($twRes['data'], 'id'));
        $this->assertSame(['活動'], $twRes['data'][1]['tags']);

        // Separated frontend (CORS): API host differs from TW frontend, Origin identifies TW frontend
        $twCorsRes = $this->fetchFor($twUser, [], 'api.example.test', [
            'Origin' => 'https://tw.example.test',
        ]);
        $this->assertSame(2, $twCorsRes['total']);
        $this->assertSame([$allNotice->id, $twNotice->id], array_column($twCorsRes['data'], 'id'));

        // Consistent CN host + CN remark -> sees All + CN (not TW, not MISMATCH)
        $cnRes = $this->fetchFor($cnUser, [], 'cn.example.test');
        $this->assertSame(2, $cnRes['total']);
        $this->assertSame([$allNotice->id, $cnNotice->id], array_column($cnRes['data'], 'id'));
        $this->assertSame(['更新'], $cnRes['data'][1]['tags']);

        // Mismatch: TW host + CN remark -> sees ONLY MISMATCH (not All, not TW, not CN)
        $twHostCnUser = $this->fetchFor($cnUser, [], 'tw.example.test');
        $this->assertSame(1, $twHostCnUser['total']);
        $this->assertSame([$mismatchNotice->id], array_column($twHostCnUser['data'], 'id'));
        $this->assertSame(['重要'], $twHostCnUser['data'][0]['tags']);
        $this->assertTrue($twHostCnUser['data'][0]['is_pinned']);
        $this->assertTrue($twHostCnUser['data'][0]['is_popup']);

        // Mismatch: Separated TW frontend (Origin) + arbitrary non-TW remark -> sees ONLY MISMATCH (not CN)
        $twOriginOtherUser = $this->fetchFor($otherRemarkUser, [], 'api.example.test', [
            'Origin' => 'https://tw.example.test',
        ]);
        $this->assertSame(1, $twOriginOtherUser['total']);
        $this->assertSame([$mismatchNotice->id], array_column($twOriginOtherUser['data'], 'id'));

        // Mismatch: CN host + TW remark -> sees ONLY MISMATCH (not All, not TW, not CN)
        $cnHostTwUser = $this->fetchFor($twUser, [], 'cn.example.test');
        $this->assertSame(1, $cnHostTwUser['total']);
        $this->assertSame([$mismatchNotice->id], array_column($cnHostTwUser['data'], 'id'));
    }

    public function test_tw_and_cn_have_independent_multi_pin_ordering_and_control_flags(): void
    {
        $this->setSetting('frontend_url_tw', 'https://tw.example.test');
        $this->setSetting('frontend_url_cn', 'https://cn.example.test');

        $twUser = $this->createUser('tw2@example.test', 'TW');
        $cnUser = $this->createUser('cn2@example.test', null);

        $twRegular = $this->createNotice([
            'title' => 'TW Regular',
            'tags' => ['TW'],
            'sort' => 1,
        ]);
        $twPinSecond = $this->createNotice([
            'title' => 'TW Pin 2',
            'tags' => ['TW', 'pin', '重要'],
            'sort' => 5,
        ]);
        $twPinFirst = $this->createNotice([
            'title' => 'TW Pin 1',
            'tags' => ['tw', 'PIN', 'popup', '活動'],
            'sort' => 2,
        ]);
        $cnPin = $this->createNotice([
            'title' => 'CN Pin',
            'tags' => ['CN', 'pin', 'popup'],
            'sort' => 1,
        ]);
        $cnRegular = $this->createNotice([
            'title' => 'CN Regular',
            'tags' => ['CN'],
            'sort' => 2,
        ]);

        $twRes = $this->fetchFor($twUser, [], 'tw.example.test');
        $this->assertSame([$twPinFirst->id, $twPinSecond->id, $twRegular->id], array_column($twRes['data'], 'id'));
        $this->assertTrue($twRes['data'][0]['is_pinned']);
        $this->assertTrue($twRes['data'][0]['is_popup']);
        $this->assertSame(['活動'], $twRes['data'][0]['tags']);
        $this->assertTrue($twRes['data'][1]['is_pinned']);
        $this->assertFalse($twRes['data'][1]['is_popup']);
        $this->assertFalse($twRes['data'][2]['is_pinned']);

        $cnRes = $this->fetchFor($cnUser, [], 'cn.example.test');
        $this->assertSame([$cnPin->id, $cnRegular->id], array_column($cnRes['data'], 'id'));
        $this->assertTrue($cnRes['data'][0]['is_pinned']);
        $this->assertTrue($cnRes['data'][0]['is_popup']);
        $this->assertSame([], $cnRes['data'][0]['tags']);
    }

    public function test_pagination_supports_custom_page_size(): void
    {
        $this->setSetting('frontend_url_tw', 'https://tw.example.test');

        $twUser = $this->createUser('tw3@example.test', 'TW');
        for ($i = 1; $i <= 7; $i++) {
            $this->createNotice([
                'title' => "Notice {$i}",
                'tags' => ['TW'],
                'sort' => $i,
            ]);
        }

        $defaultRes = $this->fetchFor($twUser, [], 'tw.example.test');
        $this->assertSame(7, $defaultRes['total']);
        $this->assertCount(7, $defaultRes['data']);

        $pagedRes = $this->fetchFor($twUser, ['current' => 2, 'page_size' => 3], 'tw.example.test');
        $this->assertSame(7, $pagedRes['total']);
        $this->assertCount(3, $pagedRes['data']);
        $this->assertSame('Notice 4', $pagedRes['data'][0]['title']);
    }

    public function test_notice_can_be_created_and_updated_with_custom_publish_date(): void
    {
        $customTs = strtotime('2025-05-01 12:00:00 UTC');
        $updatedTs = strtotime('2024-12-15 12:00:00 UTC');

        $saveController = app(\App\Http\Controllers\V2\Admin\NoticeController::class);

        $createRequest = \App\Http\Requests\Admin\NoticeSave::create('/api/v2/admin/notice/save', 'POST', [
            'title' => 'Backdated Notice',
            'content' => "- item 1\n- item 2",
            'show' => true,
            'created_at' => $customTs,
        ]);
        $createRequest->setContainer(app());
        $saveController->save($createRequest);

        $notice = Notice::where('title', 'Backdated Notice')->firstOrFail();
        $this->assertSame($customTs, (int) $notice->getRawOriginal('created_at'));

        $updateRequest = \App\Http\Requests\Admin\NoticeSave::create('/api/v2/admin/notice/save', 'POST', [
            'id' => $notice->id,
            'title' => 'Backdated Notice',
            'content' => "- item 1\n- item 2",
            'show' => true,
            'created_at' => $updatedTs,
        ]);
        $updateRequest->setContainer(app());
        $saveController->save($updateRequest);

        $notice->refresh();
        $this->assertSame($updatedTs, (int) $notice->getRawOriginal('created_at'));
    }
}
