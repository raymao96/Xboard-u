<?php

namespace Tests\Feature;

use App\Exceptions\ApiException;
use App\Http\Middleware\Staff;
use App\Http\Middleware\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Tests\TestCase;

class MiddlewareAuthLocaleTest extends TestCase
{
    public static function localeProvider(): array
    {
        return [
            'zh-TW' => ['zh-TW', '尚未登入或登入已過期'],
            'zh-CN' => ['zh-CN', '未登录或登录已过期'],
            'en-US' => ['en-US', 'Not logged in or login has expired'],
            'ru-RU' => ['ru-RU', 'Вы не вошли в систему или сессия истекла'],
        ];
    }

    /**
     * @dataProvider localeProvider
     */
    public function test_user_middleware_returns_localized_message_when_unauthenticated(string $locale, string $expected): void
    {
        App::setLocale($locale);
        $request = Request::create('/api/v1/user/info', 'GET');
        $middleware = new User();

        try {
            $middleware->handle($request, fn () => response('ok'));
            $this->fail('Expected ApiException was not thrown.');
        } catch (ApiException $e) {
            $this->assertSame(403, $e->getCode());
            $this->assertSame($expected, $e->getMessage());
        }
    }

    /**
     * @dataProvider localeProvider
     */
    public function test_staff_middleware_returns_localized_message_when_unauthenticated(string $locale, string $expected): void
    {
        App::setLocale($locale);
        $request = Request::create('/api/v2/admin/config/fetch', 'GET');
        $middleware = new Staff();

        try {
            $middleware->handle($request, fn () => response('ok'));
            $this->fail('Expected ApiException was not thrown.');
        } catch (ApiException $e) {
            $this->assertSame(403, $e->getCode());
            $this->assertSame($expected, $e->getMessage());
        }
    }

    /**
     * @dataProvider localeProvider
     */
    public function test_staff_middleware_returns_localized_message_when_token_invalid(string $locale, string $expected): void
    {
        App::setLocale($locale);
        $request = Request::create('/api/v2/admin/config/fetch', 'GET');
        $request->headers->set('authorization', 'invalid-token');
        $middleware = new Staff();

        try {
            $middleware->handle($request, fn () => response('ok'));
            $this->fail('Expected ApiException was not thrown.');
        } catch (ApiException $e) {
            $this->assertSame(403, $e->getCode());
            $this->assertSame($expected, $e->getMessage());
        }
    }

    /**
     * @dataProvider localeProvider
     */
    public function test_protected_user_route_respects_content_language_header(string $locale, string $expected): void
    {
        $response = $this->withHeaders([
            'Content-Language' => $locale,
        ])->getJson('/api/v1/user/info');

        $response->assertStatus(403);
        $this->assertSame($expected, $response->json('message'));
    }
}
