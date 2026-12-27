<?php

namespace Plugin\Stripe\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use Illuminate\Http\Request;
use Illuminate\View\View;

class PaymentController extends Controller
{
    private const ALLOWED_PAYMENT_METHODS = ['wechat_pay', 'alipay', 'card'];
    private const TRUSTED_STRIPE_IMAGE_HOST_PATTERN = '/(?:^|\.)(?:stripe\.com|stripecdn\.com)$/i';
    private const TRUSTED_WECHAT_LINK_HOST_PATTERN = '/(?:^|\.)(?:stripe\.com|weixin\.qq\.com)$/i';

    public function show(Request $request): View
    {
        $rawPaymentMethods = $request->input('payment_methods', []);
        if (is_string($rawPaymentMethods)) {
            $rawPaymentMethods = explode(',', $rawPaymentMethods);
        }
        $paymentMethods = is_array($rawPaymentMethods)
            ? array_values(array_intersect(
                array_map(static fn ($m) => is_string($m) ? trim($m) : '', $rawPaymentMethods),
                self::ALLOWED_PAYMENT_METHODS
            ))
            : [];

        $rawAmount = $request->input('amount', 0);
        $amount = is_numeric($rawAmount) ? max(0, (int) $rawAmount) : 0;

        $rawTradeNo = $request->input('trade_no');
        $tradeNo = is_string($rawTradeNo) && trim($rawTradeNo) !== ''
            ? mb_substr(trim($rawTradeNo), 0, 128)
            : 'unknown';

        $rawCurrency = $request->input('currency');
        $currency = is_string($rawCurrency) && preg_match('/^[A-Za-z]{3,10}$/', trim($rawCurrency))
            ? strtoupper(trim($rawCurrency))
            : 'CNY';

        $rawDescription = $request->input('description');
        $description = is_string($rawDescription) && trim($rawDescription) !== ''
            ? mb_substr(trim($rawDescription), 0, 255)
            : '訂閱服務';

        $rawPublishableKey = $request->input('publishable_key');
        $publishableKey = is_string($rawPublishableKey)
            && preg_match('/^pk_(?:live|test)_[A-Za-z0-9_]+$/', trim($rawPublishableKey))
            ? trim($rawPublishableKey)
            : '';

        $rawClientSecret = $request->input('client_secret');
        $clientSecret = is_string($rawClientSecret)
            && preg_match('/^pi_[A-Za-z0-9]+_secret_[A-Za-z0-9]+$/', trim($rawClientSecret))
            ? trim($rawClientSecret)
            : '';

        $order = [
            'trade_no' => $tradeNo,
            'total_amount' => $amount,
        ];

        $paymentData = [
            'publishable_key' => $publishableKey,
            'client_secret' => $clientSecret,
            'payment_methods' => $paymentMethods,
            'return_url' => $this->sanitizeReturnUrl($request->input('return_url'), $request),
            'currency' => $currency,
            'description' => $description,
            'wechat_qr_image' => $this->sanitizeTrustedHttpsUrl(
                $request->input('wechat_qr_image'),
                self::TRUSTED_STRIPE_IMAGE_HOST_PATTERN
            ),
            'wechat_deep_link' => $this->sanitizeWechatDeepLink($request->input('wechat_deep_link')),
        ];

        return view('Stripe::payment', [
            'order' => $order,
            'paymentData' => $paymentData,
        ]);
    }

    private function sanitizeReturnUrl(mixed $raw, Request $request): string
    {
        if (!is_string($raw)) {
            return '';
        }
        $url = trim($raw);
        if ($url === '' || preg_match('/[\x00-\x1F\x7F]/', $url)) {
            return '';
        }
        if (str_starts_with($url, '/')) {
            return (str_starts_with($url, '//') || str_starts_with($url, '/\\')) ? '' : $url;
        }

        $parts = parse_url($url);
        if (!is_array($parts)) {
            return '';
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            return '';
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return '';
        }

        return in_array($host, $this->allowedReturnHosts($request), true) ? $url : '';
    }

    private function sanitizeTrustedHttpsUrl(mixed $raw, string $hostPattern): string
    {
        if (!is_string($raw)) {
            return '';
        }
        $url = trim($raw);
        if ($url === '' || preg_match('/[\x00-\x1F\x7F]/', $url)) {
            return '';
        }

        $parts = parse_url($url);
        if (!is_array($parts)) {
            return '';
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($scheme !== 'https' || $host === '' || isset($parts['user']) || isset($parts['pass'])) {
            return '';
        }

        return preg_match($hostPattern, $host) === 1 ? $url : '';
    }

    private function sanitizeWechatDeepLink(mixed $raw): string
    {
        if (!is_string($raw)) {
            return '';
        }
        $url = trim($raw);
        if ($url === '' || preg_match('/[\x00-\x1F\x7F]/', $url)) {
            return '';
        }
        if (stripos($url, 'weixin://') === 0) {
            return $url;
        }

        return $this->sanitizeTrustedHttpsUrl($url, self::TRUSTED_WECHAT_LINK_HOST_PATTERN);
    }

    /**
     * @return array<int, string>
     */
    private function allowedReturnHosts(Request $request): array
    {
        $candidates = [
            $request->getHost(),
            admin_setting('app_url', ''),
            admin_setting('frontend_url_tw', ''),
            admin_setting('frontend_url_cn', ''),
            config('v2board.app_url', ''),
            config('app.url', ''),
        ];

        try {
            $payments = Payment::where('payment', 'Stripe')->get(['config']);
            foreach ($payments as $payment) {
                $cfg = is_array($payment->config) ? $payment->config : [];
                foreach (['cn_origin_domain', 'cn_callback_domain', 'tw_origin_domain', 'tw_callback_domain', 'wechat_bridge_domain'] as $key) {
                    if (!empty($cfg[$key]) && is_string($cfg[$key])) {
                        $candidates[] = $cfg[$key];
                    }
                }
            }
        } catch (\Throwable) {
            // Keep baseline hosts if database is unavailable.
        }

        $hosts = [];
        foreach ($candidates as $candidate) {
            $host = $this->extractHost($candidate);
            if ($host !== '') {
                $hosts[$host] = true;
            }
        }

        return array_keys($hosts);
    }

    private function extractHost(mixed $value): string
    {
        if (!is_string($value)) {
            return '';
        }
        $trimmed = trim($value);
        if ($trimmed === '') {
            return '';
        }
        $parsedHost = str_contains($trimmed, '://')
            ? parse_url($trimmed, PHP_URL_HOST)
            : parse_url('https://' . ltrim($trimmed, '/'), PHP_URL_HOST);

        return is_string($parsedHost) ? strtolower(trim($parsedHost)) : '';
    }
}