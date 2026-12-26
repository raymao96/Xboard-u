<?php

namespace App\Services;

use App\Contracts\PaymentAttemptInterface;
use App\Contracts\PaymentQuoteCurrencyInterface;
use App\Exceptions\ApiException;
use App\Models\Payment;
use App\Services\Plugin\PluginManager;
use App\Services\Plugin\HookManager;

class PaymentService
{
    public $method;
    protected $config;
    protected $payment;
    protected $pluginManager;
    protected ?string $configuredMethod = null;

    public function __construct($method, $id = NULL, $uuid = NULL)
    {
        $this->method = $method;
        $this->pluginManager = app(PluginManager::class);

        if ($method === 'temp') {
            return;
        }

        if ($id) {
            $paymentModel = Payment::find($id);
            if (!$paymentModel) {
                throw new ApiException('payment not found');
            }
            $payment = $paymentModel->makeVisible('config')->toArray();
        }
        if ($uuid) {
            $paymentModel = Payment::query()->useWritePdo()->where('uuid', $uuid)->first();
            if (!$paymentModel) {
                throw new ApiException('payment not found');
            }
            $payment = $paymentModel->makeVisible('config')->toArray();
        }

        $this->config = [];
        if (isset($payment)) {
            $this->configuredMethod = $payment['payment'];
            $this->config = is_string($payment['config']) ? json_decode($payment['config'], true) : $payment['config'];
            if (!is_array($this->config)) {
                throw new ApiException('invalid payment config');
            }
            $this->config['enable'] = $payment['enable'];
            $this->config['id'] = $payment['id'];
            $this->config['uuid'] = $payment['uuid'];
            $this->config['notify_domain'] = $payment['notify_domain'] ?? '';
        }

        $paymentMethods = $this->getAvailablePaymentMethods();
        if (isset($paymentMethods[$this->method])) {
            $pluginCode = $paymentMethods[$this->method]['plugin_code'];
            $paymentPlugins = $this->pluginManager->getEnabledPaymentPlugins();
            foreach ($paymentPlugins as $plugin) {
                if ($plugin->getPluginCode() === $pluginCode) {
                    $this->payment = clone $plugin;
                    $this->payment->setConfig($this->config);
                    return;
                }
            }
        }

        throw new ApiException('payment method is unavailable');
    }

    public function notify($params)
    {
        // Forms may preview another plugin; callbacks must use the configured verifier.
        if ($this->configuredMethod !== $this->method) {
            throw new ApiException('payment method mismatch');
        }
        return $this->payment->notify($params);
    }

    public function isEnabled(): bool
    {
        return (bool) $this->config['enable'];
    }

    public function paymentId(): int
    {
        return $this->config['id'];
    }

    public function supportsAttemptReferences(): bool
    {
        return $this->payment instanceof PaymentAttemptInterface;
    }

    public function quoteCurrency(): ?string
    {
        return $this->payment instanceof PaymentQuoteCurrencyInterface ? $this->payment->quoteCurrency() : null;
    }

    public function pay($order)
    {
        // custom notify domain name
        $notifyUrl = url("/api/v1/guest/payment/notify/{$this->method}/{$this->config['uuid']}");
        if ($this->config['notify_domain']) {
            $parseUrl = parse_url($notifyUrl);
            $notifyUrl = $this->config['notify_domain'] . $parseUrl['path'];
        }

        $origin = request()->headers->get('origin');
        if (!$origin || $origin === 'null') {
            $origin = config('v2board.app_url');
        }
        $returnUrl = $origin
            ? rtrim($origin, '/') . '/#/dashboard/checkout/' . $order['trade_no']
            : source_base_url('/#/dashboard/checkout/' . $order['trade_no']);

        $payload = [
            'notify_url' => $notifyUrl,
            'return_url' => $returnUrl,
            'trade_no' => $order['merchant_reference'] ?? $order['trade_no'],
            'order_trade_no' => $order['trade_no'],
            'total_amount' => $order['total_amount'],
            'user_id' => $order['user_id'],
            'stripe_token' => $order['stripe_token']
        ];
        if (isset($order['quote_currency'])) {
            $payload['quote_currency'] = $order['quote_currency'];
        }
        $result = $this->payment->pay($payload);
        if ((int) ($result['type'] ?? -1) === 1) {
            $url = $result['data'] ?? null;
            $parts = is_string($url) ? parse_url($url) : false;
            if (!$parts || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
                || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])
                || preg_match('/[\\x00-\\x20\\\\\\\\]/', $url)) {
                throw new ApiException(__('Invalid payment link'));
            }
        }
        return $result;
    }

    public function form()
    {
        $form = $this->payment->form();
        $result = [];
        foreach ($form as $key => $field) {
            $result[$key] = [
                'type' => $field['type'],
                'label' => $field['label'] ?? '',
                'placeholder' => $field['placeholder'] ?? '',
                'description' => $field['description'] ?? '',
                'value' => $this->config[$key] ?? $field['default'] ?? '',
                'options' => $field['select_options'] ?? $field['options'] ?? []
            ];
        }
        return $result;
    }

    /**
     * 获取所有可用的支付方式
     */
    public function getAvailablePaymentMethods(): array
    {
        $methods = [];

        $methods = HookManager::filter('available_payment_methods', $methods);

        return $methods;
    }

    /**
     * 获取所有支付方式名称列表（用于管理后台）
     */
    public static function getAllPaymentMethodNames(): array
    {
        $pluginManager = app(PluginManager::class);
        $pluginManager->initializeEnabledPlugins();

        $instance = new self('temp');
        $methods = $instance->getAvailablePaymentMethods();

        return array_keys($methods);
    }
}
