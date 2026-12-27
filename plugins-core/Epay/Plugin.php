<?php

namespace Plugin\Epay;

use App\Services\Plugin\AbstractPlugin;
use App\Contracts\PaymentAttemptInterface;

class Plugin extends AbstractPlugin implements PaymentAttemptInterface
{
    public function boot(): void
    {
        $this->filter('available_payment_methods', function ($methods) {
            if ($this->getConfig('enabled', true)) {
                $methods['EPay'] = [
                    'name' => $this->getConfig('display_name', '易支付'),
                    'icon' => $this->getConfig('icon', '💳'),
                    'plugin_code' => $this->getPluginCode(),
                    'type' => 'plugin'
                ];
            }
            return $methods;
        });
    }

    public function form(): array
    {
        return [
            'url' => [
                'label' => '付款閘道網址',
                'type' => 'string',
                'required' => true,
                'description' => '請填寫完整的付款閘道網址，包含協定（http 或 https）'
            ],
            'pid' => [
                'label' => '商户ID',
                'type' => 'string',
                'description' => '请填写商户ID',
                'required' => true
            ],
            'key' => [
                'label' => '通信密钥',
                'type' => 'string',
                'required' => true,
                'description' => '请填写通信密钥'
            ],
            'type' => [
                'label' => '付款類型',
                'type' => 'string',
                'description' => '付款類型，如：alipay、wxpay、qqpay 等，可自訂'
            ],
        ];
    }

    public function pay($order): array
    {
        $params = [
            'money' => $order['total_amount'] / 100,
            'name' => $order['trade_no'],
            'notify_url' => $order['notify_url'],
            'return_url' => $order['return_url'],
            'out_trade_no' => $order['trade_no'],
            'pid' => $this->getConfig('pid')
        ];

        if ($paymentType = $this->getConfig('type')) {
            $params['type'] = $paymentType;
        }

        ksort($params);
        $str = stripslashes(urldecode(http_build_query($params))) . $this->getConfig('key');
        $params['sign'] = md5($str);
        $params['sign_type'] = 'MD5';

        return [
            'type' => 1,
            'data' => $this->getConfig('url') . '/submit.php?' . http_build_query($params)
        ];
    }

    public function notify($params): array|bool
    {
        $secret = $this->getConfig('key');
        if (!is_string($secret) || trim($secret) === '' || !is_array($params)) {
            return false;
        }
        foreach ($params as $key => $value) {
            if ($value === null || $value === '') {
                unset($params[$key]);
            } elseif (!is_string($value) && !is_int($value)) {
                return false;
            }
        }
        if (!isset($params['money']) || !is_string($params['sign'] ?? null)
            || !is_string($params['out_trade_no'] ?? null) || trim($params['out_trade_no']) === ''
            || !is_string($params['trade_no'] ?? null) || trim($params['trade_no']) === '') {
            return false;
        }
        $pid = $this->getConfig('pid');
        if ((!is_string($pid) && !is_int($pid)) || trim((string) $pid) === ''
            || (string) ($params['pid'] ?? '') !== (string) $pid
            || ($params['trade_status'] ?? null) !== 'TRADE_SUCCESS'
            || ($params['sign_type'] ?? 'MD5') !== 'MD5') {
            return false;
        }

        $sign = $params['sign'];
        unset($params['sign'], $params['sign_type']);
        ksort($params);
        $str = stripslashes(urldecode(http_build_query($params))) . $secret;

        if (!hash_equals(md5($str), $sign)) {
            return false;
        }

        return [
            'trade_no' => $params['out_trade_no'],
            'callback_no' => $params['trade_no'],
            'transaction_no' => $params['trade_no'],
            'verified_order_gross' => $params['money'],
        ];
    }
}
