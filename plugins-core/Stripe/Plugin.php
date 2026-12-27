<?php

namespace Plugin\Stripe;

use App\Services\Plugin\AbstractPlugin;
use App\Contracts\PaymentAttemptInterface;
use App\Exceptions\ApiException;
use Illuminate\Support\Facades\Log;
use Stripe\StripeClient;
use Stripe\Webhook;
use Stripe\Exception\SignatureVerificationException;

class Plugin extends AbstractPlugin implements PaymentAttemptInterface
{
    protected $stripe;
    
    public function boot(): void
    {
        $this->filter('available_payment_methods', function ($methods) {
            if ($this->getConfig('enabled', true)) {
                $paymentMethod = $this->getConfig('payment_method', 'card_wechat_alipay');
                
                // 始终保留 'Stripe' 键名以兼容既有 v2_payment.payment = 'Stripe' 记录
                $methods['Stripe'] = [
                    'name' => $this->getConfig('display_name', 'Stripe 結帳'),
                    'icon' => $this->getConfig('icon', '💳'),
                    'plugin_code' => $this->getPluginCode(),
                    'type' => 'plugin'
                ];

                // 根据配置额外注册对应的支付方式别名
                if ($paymentMethod === 'wechat_pay') {
                    $methods['StripeWeChatPay'] = [
                        'name' => '微信支付 (WeChat Pay)',
                        'icon' => '💬',
                        'plugin_code' => $this->getPluginCode(),
                        'type' => 'plugin'
                    ];
                } elseif ($paymentMethod === 'alipay') {
                    $methods['StripeAlipay'] = [
                        'name' => '支付寶 (Alipay)',
                        'icon' => '💙',
                        'plugin_code' => $this->getPluginCode(),
                        'type' => 'plugin'
                    ];
                } elseif ($paymentMethod === 'card') {
                    $methods['StripeCard'] = [
                        'name' => '信用卡／簽帳金融卡 (Card)',
                        'icon' => '💳',
                        'plugin_code' => $this->getPluginCode(),
                        'type' => 'plugin'
                    ];
                } elseif ($paymentMethod === 'stripe_checkout') {
                    // 新增：Stripe Checkout 选项（包含所有支付方式）
                    $methods['StripeCheckout'] = [
                        'name' => 'Stripe 結帳 (Card / WeChat / Alipay / Google Pay)',
                        'icon' => '🌟',
                        'plugin_code' => $this->getPluginCode(),
                        'type' => 'plugin'
                    ];
                } elseif ($paymentMethod === 'stripe_checkout_crypto') {
                    // 新增：Stripe Checkout + 加密货币选项
                    $methods['StripeCrypto'] = [
                        'name' => 'Stripe 結帳 + 加密貨幣 (Card / WeChat / Alipay / Crypto)',
                        'icon' => '₿',
                        'plugin_code' => $this->getPluginCode(),
                        'type' => 'plugin'
                    ];
                }

                // 兼容旧的支付方式名称（向后兼容）
                if ($paymentMethod === 'card_wechat_alipay' || $paymentMethod === 'stripe_checkout' || $paymentMethod === 'stripe_checkout_crypto') {
                    // 添加旧名称作为别名，指向同一个插件
                    $methods['StripeWeChatAlipay'] = [
                        'name' => 'Stripe 結帳（相容於舊版）',
                        'icon' => '💳',
                        'plugin_code' => $this->getPluginCode(),
                        'type' => 'plugin'
                    ];
                }
            }
            return $methods;
        });

        // 注册路由
        $this->registerRoutes();

        // 注册视图
        $this->registerViews();
    }

    /**
     * 注册插件路由
     */
    private function registerRoutes(): void
    {
        // 手动加载控制器类
        $controllerFile = $this->getBasePath() . '/Controllers/PaymentController.php';
        if (file_exists($controllerFile)) {
            require_once $controllerFile;
        }
        
        $routeFile = $this->getBasePath() . '/routes/web.php';
        if (file_exists($routeFile)) {
            include $routeFile;
        }
    }

    /**
     * 注册插件视图
     */
    private function registerViews(): void
    {
        $viewPath = $this->getBasePath() . '/resources/views';
        if (is_dir($viewPath)) {
            view()->addNamespace('Stripe', $viewPath);
        }
    }

    public function form(): array
    {
        return [
            'stripe_secret_key' => [
                'label' => 'Stripe Secret Key',
                'type' => 'string',
                'required' => true,
                'description' => 'Stripe API 金鑰（sk_live_... 或 sk_test_...）',
                'placeholder' => 'sk_live_...'
            ],
            'stripe_publishable_key' => [
                'label' => 'Stripe Publishable Key',
                'type' => 'string',
                'required' => true,
                'description' => 'Stripe 公開金鑰（pk_live_... 或 pk_test_...）',
                'placeholder' => 'pk_live_...'
            ],
            'webhook_secret' => [
                'label' => 'Webhook Secret',
                'type' => 'string',
                'required' => false,
                'description' => 'Stripe Webhook 簽章金鑰（whsec_...），用於驗證回呼安全性',
                'placeholder' => 'whsec_...'
            ],
            'payment_method' => [
                'label' => '付款方式模式',
                'type' => 'select',
                'required' => true,
                'options' => [
                    ['value' => 'wechat_pay', 'label' => '微信支付 (WeChat Pay) - 傳統自訂頁面'],
                    ['value' => 'alipay', 'label' => '支付寶 (Alipay) - 傳統自訂頁面'],
                    ['value' => 'card', 'label' => '信用卡／簽帳金融卡 (Card) - 傳統自訂頁面'],
                    ['value' => 'stripe_checkout', 'label' => 'Stripe 官方結帳頁 - 支援 Card / WeChat / Alipay（建議）'],
                    ['value' => 'stripe_checkout_crypto', 'label' => 'Stripe 官方結帳頁 + 加密貨幣 - 支援 Card / WeChat / Alipay / Crypto'],
                    ['value' => 'card_wechat_alipay', 'label' => '相容模式 - 全部付款方式']
                ],
                'default' => 'stripe_checkout',
                'description' => '建議使用「Stripe 官方結帳頁」；如需支援加密貨幣，請選擇「Stripe 官方結帳頁 + 加密貨幣」。'
            ],
            'enable_crypto' => [
                'label' => '啟用加密貨幣付款',
                'type' => 'select',
                'required' => false,
                'options' => [
                    ['value' => 'true', 'label' => '是 - 啟用 USDC / USDT / Bitcoin 等加密貨幣'],
                    ['value' => 'false', 'label' => '否 - 不啟用加密貨幣']
                ],
                'default' => 'false',
                'description' => '啟用後用戶可使用 USDC、USDT、Bitcoin 等加密貨幣付款（需先於 Stripe Dashboard 啟用加密貨幣付款）。'
            ],
            'currency' => [
                'label' => '結帳幣別',
                'type' => 'select',
                'required' => true,
                'options' => [
                    ['value' => 'CNY', 'label' => '人民幣 (CNY)'],
                    ['value' => 'USD', 'label' => '美元 (USD)'],
                    ['value' => 'EUR', 'label' => '歐元 (EUR)'],
                    ['value' => 'GBP', 'label' => '英鎊 (GBP)'],
                    ['value' => 'HKD', 'label' => '港幣 (HKD)'],
                    ['value' => 'JPY', 'label' => '日圓 (JPY)'],
                    ['value' => 'SGD', 'label' => '新加坡幣 (SGD)']
                ],
                'default' => 'CNY',
                'description' => '設定主要結帳幣別（需為所選付款方式支援的幣別）'
            ],
            'product_description' => [
                'label' => '商品名稱／描述',
                'type' => 'string',
                'required' => false,
                'description' => '顯示於結帳頁面與帳單的商品名稱',
                'default' => '訂閱服務'
            ],
            'logo_url' => [
                'label' => 'Logo URL（選填）',
                'type' => 'string',
                'required' => false,
                'description' => '結帳頁面顯示的 Logo 圖片網址（須為 HTTPS 連結，建議 512x512 像素）；不填則沿用 Stripe Dashboard 設定的 Logo。',
                'placeholder' => 'https://yourdomain.com/logo.png'
            ],
            'enable_currency_conversion' => [
                'label' => '啟用多幣別切換',
                'type' => 'select',
                'required' => false,
                'options' => [
                    ['value' => 'true', 'label' => '是 - 用戶可在結帳頁面選擇幣別'],
                    ['value' => 'false', 'label' => '否 - 僅顯示單一幣別']
                ],
                'default' => 'false',
                'description' => '啟用後用戶可在結帳頁面切換付款幣別（例如頁面顯示 CN¥50 時，可改以美元結帳）。'
            ],
            'enable_invoice_creation' => [
                'label' => '啟用帳單 PDF（Invoice & Receipt）',
                'type' => 'select',
                'required' => false,
                'options' => [
                    ['value' => 'true', 'label' => '是 - 付款完成後自動產生 Invoice 與 Receipt PDF 並寄送 Email'],
                    ['value' => 'false', 'label' => '否 - 僅寄送基礎收據 Email']
                ],
                'default' => 'true',
                'description' => '啟用後用戶付款完成時，會收到附帶 Invoice 與 Receipt PDF 的 Email。'
            ],
            'auto_capture' => [
                'label' => '自動請款（確認付款）',
                'type' => 'select',
                'required' => false,
                'options' => [
                    ['value' => 'true', 'label' => '是'],
                    ['value' => 'false', 'label' => '否']
                ],
                'default' => 'true',
                'description' => '關閉後需於 Stripe Dashboard 手動確認請款'
            ],
            'statement_descriptor_suffix' => [
                'label' => '信用卡帳單後綴（選填）',
                'type' => 'string',
                'required' => false,
                'default' => '',
                'description' => '最多 22 個 ASCII 字元，至少含 1 個英文字母，不可包含 < > \\ \' "；不填則不傳送，沿用 Stripe Dashboard 預設帳單描述。',
                'placeholder' => '例如：MyService'
            ],
            'cn_origin_domain' => [
                'label' => 'CN 原始前端網域（選填）',
                'type' => 'string',
                'required' => false,
                'default' => '',
                'description' => '僅填寫主機名稱（不含 http:// 或 https://）；不填則直接取代原網址的 host。',
                'placeholder' => '例如：cn.example.com'
            ],
            'cn_callback_domain' => [
                'label' => 'CN 中轉回呼網域（選填）',
                'type' => 'string',
                'required' => false,
                'default' => '',
                'description' => '不填則 CN 環境不進行中轉網域替換。',
                'placeholder' => '例如：callback-cn.example.com'
            ],
            'tw_origin_domain' => [
                'label' => 'TW 原始前端網域（選填）',
                'type' => 'string',
                'required' => false,
                'default' => '',
                'description' => '僅填寫主機名稱（不含 http:// 或 https://）；不填則直接取代原網址的 host。',
                'placeholder' => '例如：tw.example.com'
            ],
            'tw_callback_domain' => [
                'label' => 'TW 中轉回呼網域（選填）',
                'type' => 'string',
                'required' => false,
                'default' => '',
                'description' => '不填則 TW 環境不進行中轉網域替換。',
                'placeholder' => '例如：callback-tw.example.com'
            ],
            'wechat_bridge_domain' => [
                'label' => '電腦端微信付款頁中轉網域（選填）',
                'type' => 'string',
                'required' => false,
                'default' => '',
                'description' => '僅填寫主機名稱（不含 http:// 或 https://）；不填則使用系統預設的 /plugins/stripe/payment。',
                'placeholder' => '例如：pay-bridge.example.com'
            ]
        ];
    }

    private function initializeStripe(): void
    {
        $secretKey = $this->getConfig('stripe_secret_key');
        if (empty($secretKey)) {
            throw new ApiException(__('stripe.error.secret_key_not_configured'));
        }

        $this->stripe = new StripeClient($secretKey);
    }

    public function pay($order): array
    {
        try {
            $this->initializeStripe();

            $configCurrency = strtoupper($this->getConfig('currency', 'CNY'));
            $amount = $order['total_amount']; // 订单原始金额（CNY 分）
            $paymentMethod = $this->getConfig('payment_method', 'both');

            // 检查是否启用多货币显示
            $enableCurrencyConversion = $this->getConfig('enable_currency_conversion', 'false') === 'true';

            // 决定主货币
            if ($enableCurrencyConversion) {
                // 启用多货币显示：根据用户 IP 智能选择主货币
                $currency = $this->getSmartPrimaryCurrency($order);

                // 如果智能选择的货币不是 CNY，需要转换金额
                if ($currency !== 'CNY') {
                    $exchangeRate = $this->getExchangeRate('CNY', $currency);
                    if (!$exchangeRate) {
                        throw new ApiException(__('stripe.error.currency_conversion_failed'));
                    }
                    $amount = floor($amount * $exchangeRate);
                }

                Log::info('启用多货币显示，根据用户IP智能选择主货币', [
                    'original_currency' => 'CNY',
                    'primary_currency' => $currency,
                    'amount' => $amount,
                    'user_ip' => request()->ip(),
                    'trade_no' => $order['trade_no']
                ]);
            } else {
                // 未启用多货币显示：使用配置的货币
                $currency = $configCurrency;

                // 货币转换处理
                if ($currency !== 'CNY') {
                    $exchangeRate = $this->getExchangeRate('CNY', $currency);
                    if (!$exchangeRate) {
                        throw new ApiException(__('stripe.error.currency_conversion_failed'));
                    }
                    $amount = floor($amount * $exchangeRate);
                }
            }

            // 检查最小金额限制
            $minAmount = $this->getMinimumAmount($currency);
            if ($amount < $minAmount) {
		throw new ApiException(__('stripe.error.amount_too_small') . " " . ($minAmount / 100) . " {$currency}");
            }

            Log::info('Stripe WeChat/Alipay 支付发起', [
                'trade_no' => $order['trade_no'],
                'amount' => $amount,
                'currency' => $currency,
                'payment_method' => $paymentMethod
            ]);

            // 创建支付意图
            return $this->createPaymentIntent($order, $amount, $currency, $paymentMethod);

        } catch (\Stripe\Exception\ApiErrorException $e) {
            Log::error('Stripe API 错误', [
                'error' => $e->getMessage(),
                'trade_no' => $order['trade_no'] ?? 'unknown'
            ]);
            throw new ApiException(__('stripe.error.gateway_error') . " " . $e->getMessage());
        } catch (\Exception $e) {
            Log::error('Stripe 支付错误', [
                'error' => $e->getMessage(),
                'trade_no' => $order['trade_no'] ?? 'unknown'
            ]);
            throw new ApiException(__('stripe.error.payment_failed') . " ". $e->getMessage());
        }
    }

    private function createPaymentIntent($order, $amount, $currency, $paymentMethod): array
    {
        // 如果是 stripe_checkout 或 stripe_checkout_crypto 模式，直接使用 Checkout Session
        if ($paymentMethod === 'stripe_checkout' || $paymentMethod === 'stripe_checkout_crypto') {
            return $this->createCheckoutSession($order, $amount, $currency, $paymentMethod);
        }

        // 传统模式：根据支付方式设置可用的支付方法
        $paymentMethodTypes = [];
        if ($paymentMethod === 'wechat_pay' || $paymentMethod === 'wechat_alipay' || $paymentMethod === 'card_wechat_alipay') {
            $paymentMethodTypes[] = 'wechat_pay';
        }
        if ($paymentMethod === 'alipay' || $paymentMethod === 'wechat_alipay' || $paymentMethod === 'card_wechat_alipay') {
            $paymentMethodTypes[] = 'alipay';
        }
        if ($paymentMethod === 'card' || $paymentMethod === 'card_wechat_alipay') {
            $paymentMethodTypes[] = 'card';
        }

        // 使用传统的Payment Intent + 自定义页面逻辑
        $params = [
            'amount' => $amount,
            'currency' => strtolower($currency),
            'payment_method_types' => $paymentMethodTypes,
            'confirmation_method' => 'automatic',
            'confirm' => false, // 不立即确认，让前端处理
            'description' => $this->getConfig('product_description', '訂閱服務'),
            'metadata' => [
                'user_id' => $order['user_id'],
                'out_trade_no' => $order['trade_no'],
                'order_trade_no' => $order['order_trade_no'] ?? $order['trade_no'],
                'order_amount' => $order['total_amount'],
                'charged_amount' => $amount,
                'charged_currency' => strtolower($currency),
            ]
        ];

        $statementDescriptorSuffix = $this->getSanitizedStatementDescriptorSuffix();
        if ($statementDescriptorSuffix !== null) {
            $params['statement_descriptor_suffix'] = $statementDescriptorSuffix;
        }

        // 设置捕获方式
        $params['capture_method'] = ($this->getConfig('auto_capture', 'true') === 'true') ? 'automatic' : 'manual';

        $paymentIntent = $this->stripe->paymentIntents->create($params);

        // 根据支付方式返回不同的处理方式
        if (count($paymentMethodTypes) === 1) {
            // 单一支付方式，直接确认支付
            return $this->confirmPaymentForSingleMethod($paymentIntent, $paymentMethodTypes[0], $order);
        } else {
            // 多支付方式，返回自定义页面让用户选择
	    $user        = \App\Models\User::find($order['user_id']);
            $userRemarks = $user ? $user->remarks : '';
	    $maskedReturnUrl = $this->maskReturnUrl($order['return_url'], $userRemarks);

            $paymentPageUrl = url("/plugins/stripe/payment") . '?' . http_build_query([
                'client_secret' => $paymentIntent->client_secret,
                'payment_intent_id' => $paymentIntent->id,
                'publishable_key' => $this->getConfig('stripe_publishable_key'),
                'payment_methods' => implode(',', $paymentMethodTypes),
		'return_url' => $maskedReturnUrl,
                'trade_no' => $order['trade_no'],
                'currency' => $currency,
                'amount' => $amount,
                'description' => $this->getConfig('product_description', '訂閱服務')
            ]);

            return [
                'type' => 1, // 重定向类型
                'data' => $paymentPageUrl
            ];
        }
    }

    /**
     * 创建Stripe Checkout会话（原生支付页面）
     */
    private function createCheckoutSession($order, $amount, $currency, $paymentMethod = 'card'): array
    {
        $user = \App\Models\User::find($order['user_id']);
        $userRemarks = $user ? $user->remarks : '';

        // 處理回調地址中轉（未填寫對應 callback_domain 時原樣回傳）
        $successUrl = $this->maskReturnUrl($order['return_url'], $userRemarks);

        try {
            // 根据配置的支付方式设置Checkout支持的支付方法
            $paymentMethodTypes = [];
            $currencyLower = strtolower($currency);

            // 检查是否启用加密货币
            $enableCrypto = $this->getConfig('enable_crypto', 'false') === 'true';
            $isCryptoMode = $paymentMethod === 'stripe_checkout_crypto';

            // WeChat Pay 支持的货币检查
            $wechatSupportedCurrencies = ['cny', 'usd', 'hkd', 'eur', 'gbp', 'jpy', 'sgd', 'aud', 'cad'];
            if (($paymentMethod === 'wechat_pay' || $paymentMethod === 'wechat_alipay' || $paymentMethod === 'card_wechat_alipay' || $paymentMethod === 'stripe_checkout' || $isCryptoMode)
                && in_array($currencyLower, $wechatSupportedCurrencies)) {
                $paymentMethodTypes[] = 'wechat_pay';
            }

            // Alipay 支持的货币检查
            $alipaySupportedCurrencies = ['cny', 'usd', 'hkd', 'eur', 'gbp', 'jpy', 'sgd', 'aud', 'cad', 'nzd'];
            if (($paymentMethod === 'alipay' || $paymentMethod === 'wechat_alipay' || $paymentMethod === 'card_wechat_alipay' || $paymentMethod === 'stripe_checkout' || $isCryptoMode)
                && in_array($currencyLower, $alipaySupportedCurrencies)) {
                $paymentMethodTypes[] = 'alipay';
            }

            // Card 支持所有货币
            if ($paymentMethod === 'card' || $paymentMethod === 'card_wechat_alipay' || $paymentMethod === 'stripe_checkout' || $isCryptoMode) {
                $paymentMethodTypes[] = 'card';
            }

            // 加密货币支付方式（仅在启用时添加）
            $shouldEnableCrypto = false;

            if ($enableCrypto || $isCryptoMode) {
                // 检查主货币是否支持
                if (in_array($currencyLower, ['usd', 'eur'])) {
                    $shouldEnableCrypto = true;
                    Log::info('主货币支持加密货币支付', [
                        'currency' => $currency,
                        'payment_method' => $paymentMethod
                    ]);
                } else {
                    // 检查是否启用了多货币选择，且备选货币包含 USD 或 EUR
                    $enableCurrencyConversion = $this->getConfig('enable_currency_conversion', 'false') === 'true';
                    if ($enableCurrencyConversion) {
                        // 获取备选货币
                        $currencyPairs = [
                            'CNY' => ['USD', 'EUR', 'HKD'],
                            'HKD' => ['CNY', 'USD'],
                            'GBP' => ['USD', 'EUR'],
                            'JPY' => ['USD', 'CNY'],
                            'SGD' => ['USD', 'CNY'],
                        ];

                        $primaryCurrency = strtoupper($currency);
                        if (isset($currencyPairs[$primaryCurrency])) {
                            $alternativeCurrencies = $currencyPairs[$primaryCurrency];
                            // 如果备选货币包含 USD 或 EUR，启用加密货币
                            if (array_intersect($alternativeCurrencies, ['USD', 'EUR'])) {
                                $shouldEnableCrypto = true;
                                Log::info('备选货币支持加密货币支付', [
                                    'primary_currency' => $currency,
                                    'alternative_currencies' => $alternativeCurrencies,
                                    'payment_method' => $paymentMethod
                                ]);
                            }
                        }
                    } else {
                        Log::warning('加密货币支付仅支持 USD 和 EUR 货币', [
                            'current_currency' => $currency,
                            'payment_method' => $paymentMethod
                        ]);
                    }
                }
            }

            // 注意：根据 Stripe 官方文档 (https://docs.stripe.com/payments/stablecoin-payments)
            // 稳定币支付会由 Stripe 自动检测和显示，不需要在 payment_method_types 中手动指定
            // 只要在 Stripe Dashboard 中启用了稳定币支付，Checkout 页面会自动显示 "Crypto" 选项

            if ($shouldEnableCrypto) {
                Log::info('加密货币支付已在配置中启用（将由 Stripe 自动检测）', [
                    'currency' => $currency,
                    'payment_method' => $paymentMethod,
                    'note' => 'Stripe 会根据 Dashboard 配置自动显示加密货币选项'
                ]);

                // 不需要手动添加 payment_method_type
                // Stripe 会根据以下条件自动显示 Crypto 选项：
                // 1. Dashboard 中已启用稳定币支付
                // 2. 货币为 USD（稳定币仅支持 USD）
                // 3. 客户位于支持的地区（主要是美国）
            }

            // Google Pay 会由 Stripe 自动检测并显示，无需在 payment_method_types 中指定

            // 如果没有匹配的支付方式，默认使用card
            if (empty($paymentMethodTypes)) {
                $paymentMethodTypes = ['card'];
                Log::warning('没有支持的支付方式，默认使用Card', [
                    'currency' => $currency,
                    'payment_method' => $paymentMethod
                ]);
            }

            // 获取用户邮箱信息
            $userEmail = '';
            $userName = '';
            
            if (!empty($order['user_id'])) {
                try {
                    $user = \App\Models\User::find($order['user_id']);
                    if ($user && $user->email) {
                        $userEmail = $user->email;
                        // 提取邮箱@符号前的部分作为姓名
                        $userName = strstr($userEmail, '@', true);
                    }
                } catch (\Exception $e) {
                    Log::warning('获取用户邮箱失败', [
                        'user_id' => $order['user_id'],
                        'error' => $e->getMessage()
                    ]);
                }
            }

            // 检查是否启用货币选择功能
            $enableCurrencyConversion = $this->getConfig('enable_currency_conversion', 'false') === 'true';
            $lineItem = [];

            Log::info('准备创建Checkout Session', [
                'enable_currency_conversion' => $enableCurrencyConversion,
                'currency' => $currency,
                'amount' => $amount,
                'trade_no' => $order['trade_no']
            ]);

            if ($enableCurrencyConversion) {
                // 启用多货币：需要先创建 Product 和 Price 对象
                $currencyOptions = $this->getCurrencyOptions($currency, $amount);

                Log::info('getCurrencyOptions 返回结果', [
                    'currency_options' => $currencyOptions,
                    'is_empty' => empty($currencyOptions),
                    'trade_no' => $order['trade_no']
                ]);

                if (!empty($currencyOptions)) {
                    Log::info('启用多货币选择功能', [
                        'primary_currency' => $currency,
                        'alternative_currencies' => array_keys($currencyOptions),
                        'trade_no' => $order['trade_no']
                    ]);

                    // 创建 Product（如果需要图片，在这里设置）
                    $productParams = [
                        'name' => $this->getConfig('product_description', '訂閱服務'),
                        'description' => $this->getConfig('product_description', '訂閱服務') . ' - 訂單編號：' . $order['trade_no'],
                    ];

                    $images = $this->getProductImages();
                    if (!empty($images)) {
                        $productParams['images'] = $images;
                    }

                    $product = $this->stripe->products->create($productParams);

                    // 创建 Price 对象，包含 currency_options
                    $priceParams = [
                        'product' => $product->id,
                        'currency' => strtolower($currency),
                        'unit_amount' => $amount,
                        'currency_options' => $currencyOptions,
                    ];

                    $price = $this->stripe->prices->create($priceParams);

                    Log::info('创建多货币 Price 对象成功', [
                        'price_id' => $price->id,
                        'product_id' => $product->id,
                        'trade_no' => $order['trade_no']
                    ]);

                    // 使用 Price ID
                    $lineItem = [
                        'price' => $price->id,
                        'quantity' => 1,
                    ];
                } else {
                    // 没有可用的备选货币，使用标准 price_data
                    Log::warning('getCurrencyOptions 返回空，使用标准 price_data', [
                        'currency' => $currency,
                        'amount' => $amount,
                        'trade_no' => $order['trade_no']
                    ]);

                    $lineItem = [
                        'price_data' => [
                            'currency' => strtolower($currency),
                            'product_data' => [
                                'name' => $this->getConfig('product_description', '訂閱服務'),
                                'description' => $this->getConfig('product_description', '訂閱服務') . ' - 訂單編號：' . $order['trade_no'],
                                'images' => $this->getProductImages(),
                            ],
                            'unit_amount' => $amount,
                        ],
                        'quantity' => 1,
                    ];
                }
            } else {
                // 未启用多货币：使用标准 price_data
                Log::info('未启用多货币选择，使用标准 price_data', [
                    'currency' => $currency,
                    'trade_no' => $order['trade_no']
                ]);

                $lineItem = [
                    'price_data' => [
                        'currency' => strtolower($currency),
                        'product_data' => [
                            'name' => $this->getConfig('product_description', '訂閱服務'),
                            'description' => $this->getConfig('product_description', '訂閱服務') . ' - 訂單編號：' . $order['trade_no'],
                            'images' => $this->getProductImages(),
                        ],
                        'unit_amount' => $amount,
                    ],
                    'quantity' => 1,
                ];
            }

            // 检查是否启用发票生成
            $enableInvoiceCreation = $this->getConfig('enable_invoice_creation', 'true') === 'true';

            // 构建Checkout Session参数
            $sessionParams = [
                'line_items' => [$lineItem],
                'mode' => 'payment',
                // 這裡必須同時把 success 和 cancel 都填入中轉地址
                'success_url' => $successUrl,
                'cancel_url' => $successUrl,
                'metadata' => [
                    'user_id' => $order['user_id'],
                    'out_trade_no' => $order['trade_no'],
                    'order_trade_no' => $order['order_trade_no'] ?? $order['trade_no'],
                    'order_amount' => $order['total_amount'],
                    'charged_amount' => $amount,
                    'charged_currency' => strtolower($currency),
                ],
                'payment_intent_data' => [
                    'metadata' => [
                        'user_id' => $order['user_id'],
                        'out_trade_no' => $order['trade_no'],
                        'order_trade_no' => $order['order_trade_no'] ?? $order['trade_no'],
                        'order_amount' => $order['total_amount'],
                        'charged_amount' => $amount,
                        'charged_currency' => strtolower($currency),
                    ],
                    'capture_method' => ($this->getConfig('auto_capture', 'true') === 'true') ? 'automatic' : 'manual',
                    'receipt_email' => $userEmail ?: null, // 自动发送收据到用户邮箱
                ],
                'billing_address_collection' => 'auto',
                'customer_creation' => 'always',
                'locale' => 'auto',
            ];

            $statementDescriptorSuffix = $this->getSanitizedStatementDescriptorSuffix();
            if ($statementDescriptorSuffix !== null) {
                $sessionParams['payment_intent_data']['statement_descriptor_suffix'] = $statementDescriptorSuffix;
            }

            // 根据是否启用加密货币决定支付方式配置
            if ($shouldEnableCrypto && $currencyLower === 'usd') {
                // 启用加密货币：不指定 payment_method_types，让 Stripe 自动显示所有可用方式
                Log::info('使用自动支付方式检测（支持加密货币）', [
                    'currency' => $currency,
                    'trade_no' => $order['trade_no']
                ]);
            }

            // 如果启用了发票生成功能，添加 invoice_creation 参数
            if ($enableInvoiceCreation) {
                $sessionParams['invoice_creation'] = [
                    'enabled' => true,
                    'invoice_data' => [
                        'description' => $this->getConfig('product_description', '訂閱服務') . ' - 訂單編號：' . $order['trade_no'],
                        'metadata' => [
                            'order_id' => $order['trade_no'],
                        ],
                        'footer' => '感謝您的購買！如有疑問，請透過聯絡單與我們聯繫。',
                    ]
                ];

                Log::info('已启用发票生成功能', [
                    'trade_no' => $order['trade_no'],
                    'receipt_email' => $userEmail ?: 'none'
                ]);
            }

            // 如果有用户邮箱，预填到Checkout页面
            if ($userEmail) {
                $sessionParams['customer_email'] = $userEmail;

                Log::info('Stripe Checkout 预填用户信息', [
                    'user_email' => $userEmail,
                    'user_name' => $userName,
                    'trade_no' => $order['trade_no']
                ]);
            }

            // 设置 payment_method_options
            $paymentMethodOptions = [];

            // 如果包含 WeChat Pay，需要设置 payment_method_options
            if (in_array('wechat_pay', $paymentMethodTypes)) {
                $paymentMethodOptions['wechat_pay'] = [
                    'client' => 'web' // Checkout页面只支持web客户端
                ];
            }

            if (!empty($paymentMethodOptions)) {
                $sessionParams['payment_method_options'] = $paymentMethodOptions;
            }

            // 4. 創建 Session
            $session = $this->stripe->checkout->sessions->create($sessionParams);

            $targetUrl = $session->url;

            Log::info('Stripe Checkout会话创建成功', [
                'session_id' => $session->id,
                'trade_no' => $order['trade_no'],
                'amount' => $amount,
                'currency' => $currency,
                'payment_method_types' => $paymentMethodTypes,
                'checkout_url' => $targetUrl,
                'supported_methods' => implode(', ', $paymentMethodTypes)
            ]);

            return [
                'type' => 1,
                'data' => $targetUrl
            ];

        } catch (\Exception $e) {
            Log::error('创建Stripe Checkout会话失败', [
                'error' => $e->getMessage(),
                'trade_no' => $order['trade_no'],
                'payment_method' => $paymentMethod
            ]);
            throw $e;
        }
    }

    /**
     * 确认单一支付方式的支付
     */
    private function confirmPaymentForSingleMethod($paymentIntent, $paymentMethodType, $order): array
    {
        try {
            $user        = \App\Models\User::find($order['user_id']);
            $userRemarks = $user ? $user->remarks : '';
            $maskedReturnUrl = $this->maskReturnUrl($order['return_url'], $userRemarks);

            // Card支付处理（仅在使用自定义页面时）
            if ($paymentMethodType === 'card') {
                Log::info('Card支付返回自定义支付页面URL', [
                    'payment_intent_id' => $paymentIntent->id,
                    'trade_no' => $order['trade_no']
                ]);
                
                $paymentPageUrl = url("/plugins/stripe/payment") . '?' . http_build_query([
                    'client_secret' => $paymentIntent->client_secret,
                    'payment_intent_id' => $paymentIntent->id,
                    'publishable_key' => $this->getConfig('stripe_publishable_key'),
                    'payment_methods' => 'card',
		    'return_url' => $maskedReturnUrl,
                    'trade_no' => $order['trade_no'],
                    'currency' => strtoupper($this->getConfig('currency', 'CNY')),
                    'amount' => $paymentIntent->amount,
                    'description' => $this->getConfig('product_description', '訂閱服務')
                ]);
                
                return [
                    'type' => 1, // 重定向类型，与现有前端兼容
                    'data' => $paymentPageUrl
                ];
            }
            
            // WeChat Pay和Alipay的原有逻辑
            // 创建支付方法
            $paymentMethod = $this->stripe->paymentMethods->create([
                'type' => $paymentMethodType,
            ]);

            // 将支付方法附加到支付意图
            $this->stripe->paymentIntents->update($paymentIntent->id, [
                'payment_method' => $paymentMethod->id,
            ]);

            // 构建确认参数
            $confirmParams = [
		'return_url' => $maskedReturnUrl
            ];
            
            // 为WeChat Pay添加必要的支付方式选项
            if ($paymentMethodType === 'wechat_pay') {
                // 检测客户端类型
                $userAgent = request()->header('User-Agent', '');
                $isMobile = preg_match('/(android|iphone|ipad|mobile)/i', $userAgent);
                
                $confirmParams['payment_method_options'] = [
                    'wechat_pay' => [
                        'client' => $isMobile ? 'mobile' : 'web'
                    ]
                ];
                
                Log::info('WeChat Pay 确认参数', [
                    'client_type' => $isMobile ? 'mobile' : 'web',
                    'payment_intent_id' => $paymentIntent->id,
                    'user_agent' => $userAgent
                ]);
            }

	    // 這裡是要補進去的程式碼
	    $userAgent = request()->header('User-Agent', '');
	    $isMobile = preg_match('/(android|bb\d+|meego).+mobile|avantgo|bada\/|blackberry|blazer|compal|elaine|fennec|hiptop|iemobile|ip(hone|od)/i', $userAgent);

            if ($paymentMethodType === 'wechat_pay') {
		$confirmParams['payment_method_options']['wechat_pay']['client'] = 'web';
	    }

            // 确认支付意图
            $confirmedPaymentIntent = $this->stripe->paymentIntents->confirm($paymentIntent->id, $confirmParams);

            if ($confirmedPaymentIntent->status === 'succeeded') {
                // 支付立即成功，直接返回成功
                return [
                    'type' => 1,
                    'data' => $this->appendQueryParams($order['return_url'], [
                        'payment_success' => 1,
                        'trade_no' => $order['trade_no'],
                    ])
                ];
            } elseif ($confirmedPaymentIntent->status === 'requires_action') {
                // 需要用户操作
                $nextAction = $confirmedPaymentIntent->next_action;
                
                if ($paymentMethodType === 'wechat_pay' && isset($nextAction->wechat_pay_display_qr_code)) {
                    // WeChat Pay QR码
		    $wechatData = $nextAction->wechat_pay_display_qr_code;
// 【新增：判定用戶設備】
                    $userAgent = request()->header('User-Agent', '');
                    $isMobile = preg_match('/(android|bb\d+|meego).+mobile|avantgo|bada\/|blackberry|blazer|compal|elaine|fennec|hiptop|iemobile|ip(hone|od)/i', $userAgent);

                    // 【新增：根據設備分流賦值】
                    if ($isMobile) {
			// 手機端微信：改用原始的 weixin:// 深層連結，直接強制拉起微信 App 彈出支付
			$redirectUrl = $nextAction->wechat_pay_display_qr_code->hosted_instructions_url ?? $nextAction->wechat_pay_display_qr_code->data;
                        Log::info('Stripe 微信 H5 手機端喚醒網址生成', ['trade_no' => $order['trade_no'], 'url' => $redirectUrl]);
                    } else {
                        // 電腦端微信：依設定決定是否使用中轉域名，留空則走系統預設網址
                        $wechatBridgeDomain = $this->normalizeDomain($this->getConfig('wechat_bridge_domain', ''));
                        $wechatPaymentBaseUrl = $wechatBridgeDomain !== ''
                            ? 'https://' . $wechatBridgeDomain . '/plugins/stripe/payment'
                            : url('/plugins/stripe/payment');
                        $redirectUrl = $wechatPaymentBaseUrl . '?' . http_build_query([
                            'client_secret'      => $confirmedPaymentIntent->client_secret,
                            'payment_intent_id'  => $confirmedPaymentIntent->id,
                            'publishable_key'    => $this->getConfig('stripe_publishable_key'),
                            'payment_methods'    => 'wechat_pay',
                            'return_url'         => $maskedReturnUrl,
                            'trade_no'           => $order['trade_no'],
                            'amount'             => $confirmedPaymentIntent->amount,
                            'currency'           => strtoupper($confirmedPaymentIntent->currency),
                            'description'        => $this->getConfig('product_description', '訂閱服務'),
                            'wechat_qr_image'    => $wechatData->image_url_png,
                            'wechat_deep_link'   => $wechatData->data,
                        ]);
                    }
                    return [
                        'type' => 1,
                        'data' => $redirectUrl
                    ];
                } elseif ($paymentMethodType === 'alipay' && isset($nextAction->alipay_handle_redirect)) {
                    // Alipay重定向
                    return [
                        'type' => 1, // 重定向类型
                        'data' => $nextAction->alipay_handle_redirect->url
                    ];
                } elseif ($paymentMethodType === 'card' && isset($nextAction->use_stripe_sdk)) {
                    // Card支付需要客户端确认
                    return [
                        'type' => 2, // 客户端确认类型
                        'data' => [
                            'client_secret' => $confirmedPaymentIntent->client_secret,
                            'publishable_key' => $this->getConfig('stripe_publishable_key'),
                            'payment_intent_id' => $confirmedPaymentIntent->id
                        ]
                    ];
                }
            }

            // 其他情况，返回支付页面
            $paymentPageUrl = url("/plugins/stripe/payment") . '?' . http_build_query([
                'client_secret' => $confirmedPaymentIntent->client_secret,
                'payment_intent_id' => $confirmedPaymentIntent->id,
                'publishable_key' => $this->getConfig('stripe_publishable_key'),
                'payment_methods' => $paymentMethodType,
		'return_url' => $maskedReturnUrl,
                'trade_no' => $order['trade_no'],
                'description' => $this->getConfig('product_description', '訂閱服務'),
                'status' => $confirmedPaymentIntent->status
            ]);

            return [
                'type' => 1,
                'data' => $paymentPageUrl
            ];

        } catch (\Exception $e) {
            Log::error('确认支付失败', [
                'error' => $e->getMessage(),
                'payment_intent_id' => $paymentIntent->id,
                'payment_method_type' => $paymentMethodType
            ]);
            throw $e;
        }
    }

    public function notify($params): array|bool
    {
        try {
            $request = request();
            $webhookSecret = $this->getConfig('webhook_secret');

            Log::info('Stripe WeChat/Alipay Webhook 开始处理', [
                'has_webhook_secret' => !empty($webhookSecret),
                'request_method' => $request->method(),
                'params_preview' => is_array($params) ? array_keys($params) : []
            ]);

            // 仅当显式携带 payment_intent 或 session_id 时走 URL 回调（强制向 Stripe API 反查状态）
            if (!empty($params) && is_array($params) &&
                (!empty($params['payment_intent']) || !empty($params['session_id']))) {
                Log::info('处理URL参数形式的回调', ['params' => $params]);
                return $this->processUrlCallback($params);
            }

            // 处理 Stripe Webhook（强制执行签名验证，严禁跳过验签直接信任 $params）
            if (empty($webhookSecret) || !is_string($webhookSecret)) {
                Log::error('Stripe webhook: 未配置 webhook_secret，拒绝未验签的 Webhook 请求');
                return false;
            }

            $payload = $request->getContent();
            if ($payload === '' || $payload === false) {
                Log::error('Stripe webhook: 空的请求体');
                return false;
            }

            $signatureHeader = $this->getStripeSignatureHeader();
            if ($signatureHeader === '') {
                Log::error('Stripe webhook: 缺少 Stripe-Signature 签名头');
                return false;
            }

            try {
                $event = Webhook::constructEvent(
                    $payload,
                    $signatureHeader,
                    $webhookSecret
                );
                Log::info('Stripe webhook 签名验证成功');
            } catch (SignatureVerificationException $e) {
                Log::error('Stripe webhook 签名验证失败', [
                    'error' => $e->getMessage(),
                ]);
                return false;
            } catch (\UnexpectedValueException $e) {
                Log::error('Stripe webhook: 无效的 Payload', [
                    'error' => $e->getMessage(),
                ]);
                return false;
            }

            Log::info('Stripe webhook 事件处理', [
                'event_id' => $event->id ?? 'unknown',
                'event_type' => $event->type ?? 'unknown'
            ]);

            // 处理事件
            return $this->processWebhookEvent($event);

        } catch (\Exception $e) {
            Log::error('Stripe webhook 处理错误', [
                'error' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine()
            ]);
            return false;
        }
    }

    /**
     * 处理URL参数形式的回调（用于处理前端确认的支付）
     */
    private function processUrlCallback($params): array|bool
    {
        // 检查必要的参数
        if (empty($params['payment_intent']) && empty($params['trade_no']) && empty($params['session_id'])) {
            Log::error('URL回调缺少必要参数', ['params' => $params]);
            return false;
        }

        try {
            $this->initializeStripe();

            // 处理Stripe Checkout回调
            if (!empty($params['session_id'])) {
                return $this->processCheckoutCallback($params);
            }

            // 处理Payment Intent回调
            $paymentIntentId = $params['payment_intent'] ?? null;
            $tradeNo = $params['trade_no'] ?? null;

            if ($paymentIntentId) {
                // 通过payment_intent_id获取支付信息
                $paymentIntent = $this->stripe->paymentIntents->retrieve($paymentIntentId);
                
                if ($paymentIntent->status === 'succeeded') {
                    $tradeNo = $paymentIntent->metadata->out_trade_no ?? $tradeNo;
                    
                    if (!$tradeNo) {
                        Log::error('PaymentIntent中缺少订单号', [
                            'payment_intent_id' => $paymentIntentId
                        ]);
                        return false;
                    }

                    Log::info('URL回调支付成功', [
                        'payment_intent_id' => $paymentIntentId,
                        'trade_no' => $tradeNo,
                        'amount' => $paymentIntent->amount,
                        'currency' => $paymentIntent->currency
                    ]);

                    return $this->buildVerifiedResult(
                        (string) $tradeNo,
                        (string) $paymentIntentId,
                        (int) ($paymentIntent->amount_received ?? $paymentIntent->amount ?? 0),
                        (string) ($paymentIntent->currency ?? ''),
                        $paymentIntent->metadata ?? null,
                        true
                    );
                } else {
                    Log::warning('PaymentIntent状态不是成功', [
                        'payment_intent_id' => $paymentIntentId,
                        'status' => $paymentIntent->status
                    ]);
                    return false;
                }
            }

            Log::error('无法处理URL回调', ['params' => $params]);
            return false;

        } catch (\Exception $e) {
            Log::error('URL回调处理失败', [
                'error' => $e->getMessage(),
                'params' => $params
            ]);
            return false;
        }
    }

    /**
     * 处理Stripe Checkout回调
     */
    private function processCheckoutCallback($params): array|bool
    {
        $sessionId = $params['session_id'];
        $tradeNo = $params['trade_no'] ?? null;

        try {
            // 检索Checkout Session
            $session = $this->stripe->checkout->sessions->retrieve($sessionId);

            if ($session->payment_status === 'paid') {
                $tradeNo = $session->metadata->out_trade_no ?? $tradeNo;
                
                if (!$tradeNo) {
                    Log::error('Checkout Session中缺少订单号', [
                        'session_id' => $sessionId
                    ]);
                    return false;
                }

                Log::info('Stripe Checkout支付成功', [
                    'session_id' => $sessionId,
                    'payment_intent_id' => $session->payment_intent,
                    'trade_no' => $tradeNo,
                    'amount_total' => $session->amount_total,
                    'currency' => $session->currency
                ]);

                return $this->buildVerifiedResult(
                    (string) $tradeNo,
                    (string) ($session->payment_intent ?? ''),
                    (int) ($session->amount_total ?? 0),
                    (string) ($session->currency ?? ''),
                    $session->metadata ?? null,
                    true
                );
            } else {
                Log::warning('Checkout Session支付状态不是成功', [
                    'session_id' => $sessionId,
                    'payment_status' => $session->payment_status
                ]);
                return false;
            }

        } catch (\Exception $e) {
            Log::error('处理Checkout回调失败', [
                'error' => $e->getMessage(),
                'session_id' => $sessionId,
                'trade_no' => $tradeNo
            ]);
            return false;
        }
    }

    private function processWebhookEvent($event): array|bool
    {
        $eventType = $event->type;
        $object = $event->data->object;

        Log::info('处理 Stripe webhook 事件', [
            'event_type' => $eventType,
            'object_type' => $object->object ?? 'unknown',
            'object_id' => $object->id ?? 'unknown',
            'object_status' => $object->status ?? 'unknown'
        ]);

        switch ($eventType) {
            case 'payment_intent.succeeded':
                return $this->handlePaymentIntentSucceeded($object);

            case 'payment_intent.payment_failed':
                return $this->handlePaymentIntentFailed($object);

            case 'payment_intent.requires_action':
                Log::info('支付需要额外操作', [
                    'payment_intent_id' => $object->id
                ]);
                return false;

            case 'checkout.session.completed':
                return $this->handleCheckoutSessionCompleted($object);

            default:
                Log::warning('未处理的 Stripe webhook 事件类型', [
                    'event_type' => $eventType,
                    'object_id' => $object->id ?? 'unknown'
                ]);
                return false;
        }
    }

    private function handlePaymentIntentSucceeded($object): array|bool
    {
        if ($object->status !== 'succeeded') {
            Log::warning('支付意图状态不是成功', [
                'payment_intent_id' => $object->id,
                'status' => $object->status
            ]);
            return false;
        }

        // 检查元数据中是否包含订单号
        if (empty($object->metadata) || empty($object->metadata->out_trade_no)) {
            Log::error('支付意图元数据中缺少订单号', [
                'payment_intent_id' => $object->id,
                'metadata' => $object->metadata ?? 'null'
            ]);
            return false;
        }

        $tradeNo = $object->metadata->out_trade_no;
        Log::info('支付成功', [
            'payment_intent_id' => $object->id,
            'trade_no' => $tradeNo,
            'amount' => $object->amount,
            'currency' => $object->currency,
            'payment_method_types' => $object->payment_method_types ?? [],
            'user_id' => $object->metadata->user_id ?? 'unknown'
        ]);

        return $this->buildVerifiedResult(
            (string) $tradeNo,
            (string) ($object->id ?? ''),
            (int) ($object->amount_received ?? $object->amount ?? 0),
            (string) ($object->currency ?? ''),
            $object->metadata ?? null,
            false
        );
    }

    private function handlePaymentIntentFailed($object): bool
    {
        Log::warning('支付失败', [
            'payment_intent_id' => $object->id,
            'last_payment_error' => $object->last_payment_error ?? 'unknown'
        ]);
        return false;
    }

    private function handleCheckoutSessionCompleted($object): array|bool
    {
        if ($object->payment_status !== 'paid') {
            Log::warning('Checkout会话完成但支付状态不是已付款', [
                'session_id' => $object->id,
                'payment_status' => $object->payment_status
            ]);
            return false;
        }

        // 检查元数据中是否包含订单号
        if (empty($object->metadata) || empty($object->metadata->out_trade_no)) {
            Log::error('Checkout会话元数据中缺少订单号', [
                'session_id' => $object->id,
                'metadata' => $object->metadata ?? 'null'
            ]);
            return false;
        }

        $tradeNo = $object->metadata->out_trade_no;
        Log::info('Checkout支付成功', [
            'session_id' => $object->id,
            'payment_intent_id' => $object->payment_intent,
            'trade_no' => $tradeNo,
            'amount_total' => $object->amount_total,
            'currency' => $object->currency,
            'user_id' => $object->metadata->user_id ?? 'unknown'
        ]);

        return $this->buildVerifiedResult(
            (string) $tradeNo,
            (string) ($object->payment_intent ?? ''),
            (int) ($object->amount_total ?? 0),
            (string) ($object->currency ?? ''),
            $object->metadata ?? null,
            false
        );
    }

    /**
     * 构建符合 Xboard-u PaymentAttemptInterface 规格的回调校验结果，
     * 并正确处理 CNY 与非 CNY 外币换算订单的实收金额核对。
     */
    private function buildVerifiedResult(
        string $tradeNo,
        string $paymentIntentId,
        int $paidAmount,
        string $paidCurrency,
        $metadata = null,
        bool $withCustomResult = false
    ): array|bool {
        $tradeNo = trim($tradeNo);
        $paymentIntentId = trim($paymentIntentId);
        if ($tradeNo === '' || $paymentIntentId === '') {
            Log::error('Stripe 回调缺少有效的订单号或支付流水号', [
                'trade_no' => $tradeNo,
                'payment_intent_id' => $paymentIntentId,
            ]);
            return false;
        }

        if ($paidAmount <= 0) {
            Log::warning('Stripe 回调实收金额无效', [
                'trade_no' => $tradeNo,
                'payment_intent_id' => $paymentIntentId,
                'paid_amount' => $paidAmount,
                'paid_currency' => $paidCurrency,
            ]);
            return false;
        }

        $paidCurrencyLower = strtolower(trim($paidCurrency));
        $chargedCurrency = strtolower(trim((string) ($metadata->charged_currency ?? '')));
        $chargedAmount = isset($metadata->charged_amount) && is_numeric($metadata->charged_amount)
            ? (int) $metadata->charged_amount
            : null;
        $orderAmount = isset($metadata->order_amount) && is_numeric($metadata->order_amount)
            ? (int) $metadata->order_amount
            : null;

        $result = [
            'trade_no' => $tradeNo,
            'callback_no' => $paymentIntentId,
            'transaction_no' => $paymentIntentId,
        ];

        if ($chargedAmount !== null && $chargedCurrency !== '' && $paidCurrencyLower === $chargedCurrency) {
            if ($paidAmount < $chargedAmount) {
                Log::warning('Stripe 回调实收金额低于预期扣款金额', [
                    'trade_no' => $tradeNo,
                    'payment_intent_id' => $paymentIntentId,
                    'paid_amount' => $paidAmount,
                    'expected_amount' => $chargedAmount,
                    'currency' => $paidCurrencyLower,
                ]);
                return false;
            }

            if ($orderAmount !== null && $orderAmount > 0) {
                // 非 CNY 外币换算或 CNY 单币种皆可安全回传订单原始币种金额（元）
                $result['verified_order_gross'] = number_format($orderAmount / 100, 2, '.', '');
            } elseif ($paidCurrencyLower === 'cny') {
                $result['verified_order_gross'] = number_format($paidAmount / 100, 2, '.', '');
            }
        } elseif ($paidCurrencyLower === 'cny') {
            if ($orderAmount !== null && $orderAmount > 0 && $paidAmount < $orderAmount) {
                Log::warning('Stripe CNY 回调实收金额低于订单金额', [
                    'trade_no' => $tradeNo,
                    'payment_intent_id' => $paymentIntentId,
                    'paid_amount' => $paidAmount,
                    'order_amount' => $orderAmount,
                ]);
                return false;
            }
            $result['verified_order_gross'] = number_format($paidAmount / 100, 2, '.', '');
        } else {
            // 多币种页面切换导致实收币种与预期币种不同：已通过 Stripe 验签/反查且 paidAmount > 0，
            // 不将外币金额误填为订单 CNY 金额，避免误拒合法外币付款
            Log::info('Stripe 外币实收回调（跳过 CNY verified_order_gross 覆盖）', [
                'trade_no' => $tradeNo,
                'payment_intent_id' => $paymentIntentId,
                'paid_amount' => $paidAmount,
                'paid_currency' => $paidCurrencyLower,
                'expected_currency' => $chargedCurrency,
            ]);
        }

        if ($withCustomResult) {
            $result['custom_result'] = 'success';
        }

        return $result;
    }

    private function getStripeSignatureHeader(): string
    {
        $signature = request()->header('Stripe-Signature', '');
        return is_string($signature) ? trim($signature) : '';
    }

    private function arrayToObject($array): object
    {
        $object = new \stdClass();
        foreach ($array as $key => $value) {
            if (is_array($value)) {
                $object->$key = $this->arrayToObject($value);
            } else {
                $object->$key = $value;
            }
        }
        return $object;
    }

    private function getMinimumAmount($currency): int
    {
        // Stripe最小金额限制（以最小货币单位计）
        $minimums = [
            'USD' => 50,   // $0.50
            'EUR' => 50,   // €0.50
            'GBP' => 30,   // £0.30
            'CAD' => 50,   // $0.50
            'AUD' => 50,   // $0.50
            'SGD' => 50,   // $0.50
            'HKD' => 400,  // $4.00
            'JPY' => 50,   // ¥50
            'CNY' => 350,  // ¥3.50
        ];

        return $minimums[$currency] ?? 50;
    }

    private function getExchangeRate($from, $to): ?float
    {
        $from = strtolower($from);
        $to = strtolower($to);

        // 相同货币不需要转换
        if ($from === $to) {
            return 1.0;
        }

        $cacheKey = "stripe_exchange_rate_{$from}_{$to}";

        // 先从缓存获取（5分钟缓存）
        $cachedRate = cache()->get($cacheKey);
        if ($cachedRate !== null) {
            Log::info('使用缓存的汇率', [
                'from' => $from,
                'to' => $to,
                'rate' => $cachedRate
            ]);
            return $cachedRate;
        }

        try {
            // 使用免费汇率API
            $url = "https://cdn.jsdelivr.net/npm/@fawazahmed0/currency-api@latest/v1/currencies/{$from}.min.json";
            $context = stream_context_create([
                'http' => [
                    'timeout' => 10,
                    'user_agent' => 'Xboard/1.0'
                ]
            ]);

            $result = file_get_contents($url, false, $context);
            if ($result === false) {
                throw new \Exception("获取汇率失败");
            }

            $data = json_decode($result, true);
            if (!$data || !isset($data[$from][$to])) {
                throw new \Exception("无效的汇率数据");
            }

            $rate = (float) $data[$from][$to];

            if ($rate <= 0) {
                throw new \Exception("无效的汇率: {$rate}");
            }

            // 缓存5分钟
            cache()->put($cacheKey, $rate, 300);

            Log::info('成功获取汇率', [
                'from' => $from,
                'to' => $to,
                'rate' => $rate
            ]);

            return $rate;

        } catch (\Exception $e) {
            Log::error('获取汇率失败', [
                'from' => $from,
                'to' => $to,
                'error' => $e->getMessage()
            ]);

            // 使用固定汇率作为备用
            $fixedRates = [
                'cny_usd' => 0.14,
                'cny_eur' => 0.13,
                'cny_gbp' => 0.11,
                'cny_hkd' => 1.1,
                'cny_jpy' => 20.0,
                'cny_sgd' => 0.19,
            ];

            $key = $from . '_' . $to;
            if (isset($fixedRates[$key])) {
                Log::warning('使用固定汇率', [
                    'from' => $from,
                    'to' => $to,
                    'rate' => $fixedRates[$key]
                ]);
                return $fixedRates[$key];
            }

            return null;
        }
    }

    /**
     * 統一判定 TW 環境（對齊 Xboard-u PlanService::isTWUser 之 TW／TW-* 規則並保留 RAYFISH）
     */
    private function isTwEnvironment(?string $userRemarks): bool
    {
        if ($userRemarks === null || $userRemarks === '') {
            return false;
        }

        $remark = strtoupper(trim($userRemarks));

        return $remark === 'TW'
            || $remark === 'RAYFISH'
            || str_starts_with($remark, 'TW-');
    }

    /**
     * 安全地將查詢參數附加至 URL（正確處理已含 ? 與 #fragment 之情況）
     */
    private function appendQueryParams(string $url, array $params): string
    {
        if (empty($params)) {
            return $url;
        }

        $hashPos = strpos($url, '#');
        $fragment = $hashPos !== false ? substr($url, $hashPos) : '';
        $base = $hashPos !== false ? substr($url, 0, $hashPos) : $url;
        $queryString = http_build_query($params);

        if (str_contains($base, '?')) {
            $separator = (str_ends_with($base, '?') || str_ends_with($base, '&')) ? '' : '&';
        } else {
            $separator = '?';
        }

        return $base . $separator . $queryString . $fragment;
    }

    /**
     * 正規化域名設定：移除前後空白、HTTP/HTTPS 協議前綴、路徑與尾部斜線
     */
    private function normalizeDomain(?string $domain): string
    {
        $domain = trim((string) $domain);
        if ($domain === '') {
            return '';
        }

        $domain = preg_replace('#^https?://#i', '', $domain);
        $domain = explode('/', $domain, 2)[0];
        $domain = explode('?', $domain, 2)[0];
        $domain = explode('#', $domain, 2)[0];
        $domain = trim($domain, " \t\n\r\0\x0B/");

        return strtolower($domain);
    }

    /**
     * 取得淨化後的信用卡帳單後綴（符合 Stripe 規則：<=22 ASCII 字元、至少含 1 個英文字母、不含 < > \ ' "）
     */
    private function getSanitizedStatementDescriptorSuffix(): ?string
    {
        $raw = trim((string) $this->getConfig('statement_descriptor_suffix', ''));
        if ($raw === '') {
            return null;
        }

        $sanitized = preg_replace('/[^\x20-\x7E]/', '', $raw);
        $sanitized = str_replace(['<', '>', '\\', "'", '"'], '', (string) $sanitized);
        $sanitized = trim((string) preg_replace('/\s+/', ' ', $sanitized));
        $sanitized = trim(substr($sanitized, 0, 22));

        if ($sanitized === '' || !preg_match('/[A-Za-z]/', $sanitized)) {
            return null;
        }

        return $sanitized;
    }

    /**
     * 將 return_url 的前端域名替換為 callback 域名；未填寫對應 callback_domain 時原樣回傳
     */
    private function maskReturnUrl(string $rawUrl, ?string $userRemarks = null): string
    {
        $isTw = $this->isTwEnvironment($userRemarks);
        $originDomain = $this->normalizeDomain(
            $this->getConfig($isTw ? 'tw_origin_domain' : 'cn_origin_domain', '')
        );
        $callbackDomain = $this->normalizeDomain(
            $this->getConfig($isTw ? 'tw_callback_domain' : 'cn_callback_domain', '')
        );

        if ($callbackDomain === '') {
            return $rawUrl;
        }

        if ($originDomain !== '') {
            $maskedUrl = str_ireplace($originDomain, $callbackDomain, $rawUrl);
            if ($maskedUrl !== $rawUrl) {
                return $maskedUrl;
            }
        }

        $urlData  = parse_url($rawUrl);
        $path     = $urlData['path']     ?? '';
        $query    = isset($urlData['query'])    ? '?' . $urlData['query']    : '';
        $fragment = isset($urlData['fragment']) ? '#' . $urlData['fragment'] : '';

        return 'https://' . $callbackDomain . $path . $query . $fragment;
    }    

    /**
     * 获取商品图片（用于 Checkout 页面显示）
     *
     * @return array
     */
    private function getProductImages(): array
    {
        $logoUrl = $this->getConfig('logo_url');

        // 验证 Logo URL 是否有效
        if (!empty($logoUrl) && filter_var($logoUrl, FILTER_VALIDATE_URL) && strpos($logoUrl, 'https://') === 0) {
            return [$logoUrl];  // Stripe 要求是数组格式，最多支持 8 张图片
        }

        // 如果没有配置或无效，返回空数组（使用 Stripe Dashboard 中的默认设置）
        return [];
    }

    /**
     * 根据用户 IP 智能选择主货币
     *
     * @param array $order 订单信息
     * @return string 主货币代码（CNY, USD, HKD 等）
     */
    private function getSmartPrimaryCurrency(array $order): string
    {
        // 获取用户 IP
        $userIp = request()->ip();

        try {
            // 使用 Laravel 的 geoip 辅助函数（如果可用）
            if (function_exists('geoip')) {
                $geoData = geoip($userIp);
                $countryCode = $geoData->iso_code ?? null;
            } else {
                // 备用方案：通过简单的 IP 段判断（不准确但能用）
                $countryCode = $this->getCountryByIp($userIp);
            }

            // 根据国家代码选择主货币
            $currencyMap = [
                'CN' => 'CNY',  // 中国 → 人民币
                'HK' => 'HKD',  // 香港 → 港币
                'MO' => 'HKD',  // 澳门 → 港币
                'TW' => 'CNY',  // 台湾 → 人民币
                'US' => 'USD',  // 美国 → 美元
                'GB' => 'GBP',  // 英国 → 英镑
                'JP' => 'JPY',  // 日本 → 日元
                'SG' => 'SGD',  // 新加坡 → 新币
                'EU' => 'EUR',  // 欧盟 → 欧元
                'DE' => 'EUR',  // 德国 → 欧元
                'FR' => 'EUR',  // 法国 → 欧元
            ];

            $primaryCurrency = $currencyMap[$countryCode] ?? 'CNY'; // 默认人民币

            Log::info('根据用户地理位置选择主货币', [
                'user_ip' => $userIp,
                'country_code' => $countryCode,
                'primary_currency' => $primaryCurrency,
                'trade_no' => $order['trade_no'] ?? 'unknown'
            ]);

            return $primaryCurrency;

        } catch (\Exception $e) {
            Log::warning('地理位置检测失败，使用默认货币', [
                'error' => $e->getMessage(),
                'user_ip' => $userIp
            ]);

            // 默认返回人民币
            return 'CNY';
        }
    }

    /**
     * 通过 IP 地址简单判断国家（备用方案）
     *
     * @param string $ip IP 地址
     * @return string|null 国家代码
     */
    private function getCountryByIp(string $ip): ?string
    {
        // 中国 IP 段（示例，实际应该用更完整的数据库）
        $chinaRanges = [
            ['1.0.1.0', '1.0.3.255'],
            ['1.0.8.0', '1.0.15.255'],
            // 可以添加更多中国 IP 段
        ];

        $ipLong = ip2long($ip);
        if ($ipLong === false) {
            return null;
        }

        foreach ($chinaRanges as $range) {
            $start = ip2long($range[0]);
            $end = ip2long($range[1]);
            if ($ipLong >= $start && $ipLong <= $end) {
                return 'CN';
            }
        }

        // 私有 IP 或本地测试，默认中国
        if ($this->isPrivateIp($ip)) {
            return 'CN';
        }

        return null;
    }

    /**
     * 判断是否是私有 IP
     *
     * @param string $ip IP 地址
     * @return bool
     */
    private function isPrivateIp(string $ip): bool
    {
        $privateRanges = [
            '127.0.0.0/8',
            '10.0.0.0/8',
            '172.16.0.0/12',
            '192.168.0.0/16',
        ];

        foreach ($privateRanges as $range) {
            if ($this->ipInRange($ip, $range)) {
                return true;
            }
        }

        return false;
    }

    /**
     * 判断 IP 是否在指定范围内
     *
     * @param string $ip IP 地址
     * @param string $range CIDR 格式的 IP 范围
     * @return bool
     */
    private function ipInRange(string $ip, string $range): bool
    {
        list($subnet, $bits) = explode('/', $range);
        $ip = ip2long($ip);
        $subnet = ip2long($subnet);
        $mask = -1 << (32 - $bits);
        $subnet &= $mask;
        return ($ip & $mask) == $subnet;
    }

    /**
     * 获取货币选项（用于多货币显示功能）
     *
     * @param string $primaryCurrency 主货币（网站显示的货币）
     * @param int $primaryAmount 主货币金额（最小单位）
     * @return array
     */
    private function getCurrencyOptions(string $primaryCurrency, int $primaryAmount): array
    {
        $primaryCurrency = strtoupper($primaryCurrency);
        $currencyOptions = [];

        // 定义货币组合：主货币 => 备选货币列表
        // 策略：人民币总是作为备选货币（如果主货币不是人民币），美元作为通用备选货币
        $currencyPairs = [
            'CNY' => ['USD', 'HKD', 'EUR'],   // 人民币可选美元、港币、欧元
            'USD' => ['CNY', 'EUR', 'HKD'],   // 美元可选人民币、欧元、港币
            'EUR' => ['CNY', 'USD', 'GBP'],   // 欧元可选人民币、美元、英镑
            'HKD' => ['CNY', 'USD', 'EUR'],   // 港币可选人民币、美元、欧元
            'GBP' => ['CNY', 'USD', 'EUR'],   // 英镑可选人民币、美元、欧元
            'JPY' => ['CNY', 'USD', 'HKD'],   // 日元可选人民币、美元、港币
            'SGD' => ['CNY', 'USD', 'HKD'],   // 新币可选人民币、美元、港币
        ];

        // 如果主货币不在支持列表中，返回空
        if (!isset($currencyPairs[$primaryCurrency])) {
            Log::warning('货币不支持多货币选择功能', [
                'currency' => $primaryCurrency
            ]);
            return [];
        }

        // 获取备选货币列表
        $alternativeCurrencies = $currencyPairs[$primaryCurrency];

        // 为每个备选货币计算转换后的金额
        foreach ($alternativeCurrencies as $altCurrency) {
            try {
                // 获取汇率
                $rate = $this->getExchangeRate(strtolower($primaryCurrency), strtolower($altCurrency));

                if ($rate && $rate > 0) {
                    // 计算转换后的金额（四舍五入到最小单位）
                    $convertedAmount = (int) round($primaryAmount * $rate);

                    // 检查是否符合目标货币的最小金额要求
                    $minAmount = $this->getMinimumAmount($altCurrency);
                    if ($convertedAmount >= $minAmount) {
                        $currencyOptions[strtolower($altCurrency)] = [
                            'unit_amount' => $convertedAmount
                        ];

                        Log::info('添加备选货币', [
                            'from' => $primaryCurrency,
                            'to' => $altCurrency,
                            'from_amount' => $primaryAmount,
                            'to_amount' => $convertedAmount,
                            'rate' => $rate
                        ]);
                    } else {
                        Log::warning('转换后金额低于最小限制', [
                            'currency' => $altCurrency,
                            'converted_amount' => $convertedAmount,
                            'min_amount' => $minAmount
                        ]);
                    }
                }
            } catch (\Exception $e) {
                Log::error('货币转换失败', [
                    'from' => $primaryCurrency,
                    'to' => $altCurrency,
                    'error' => $e->getMessage()
                ]);
            }
        }

        return $currencyOptions;
    }
}