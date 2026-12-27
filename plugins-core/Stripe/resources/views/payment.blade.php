<!DOCTYPE html>
<html lang="zh-TW">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Stripe 結帳 - 微信支付／支付寶／信用卡／簽帳金融卡</title>
    <script src="https://js.stripe.com/v3/"></script>
    <style>
        body {
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
            margin: 0;
            padding: 20px;
            background-color: #f6f9fc;
        }
        .container {
            max-width: 600px;
            margin: 0 auto;
            background: white;
            border-radius: 8px;
            box-shadow: 0 4px 6px rgba(0, 0, 0, 0.1);
            padding: 40px;
            text-align: center;
        }
        .payment-methods {
            display: flex;
            gap: 20px;
            justify-content: center;
            margin: 30px 0;
        }
        .payment-button {
            padding: 15px 30px;
            border: 2px solid #0570de;
            background: white;
            color: #0570de;
            border-radius: 6px;
            cursor: pointer;
            font-size: 16px;
            font-weight: 500;
            transition: all 0.2s;
            text-decoration: none;
            display: inline-block;
        }
        .payment-button:hover {
            background: #0570de;
            color: white;
        }
        .payment-button.wechat {
            border-color: #00c800;
            color: #00c800;
        }
        .payment-button.wechat:hover {
            background: #00c800;
            color: white;
        }
        .payment-button.alipay {
            border-color: #1677ff;
            color: #1677ff;
        }
        .payment-button.alipay:hover {
            background: #1677ff;
            color: white;
        }
        .payment-button.card {
            border-color: #6772e5;
            color: #6772e5;
        }
        .payment-button.card:hover {
            background: #6772e5;
            color: white;
        }
        .status {
            margin-top: 20px;
            padding: 15px;
            border-radius: 6px;
            display: none;
        }
        .status.success {
            background: #d1edff;
            color: #0969da;
            border: 1px solid #b6e3ff;
        }
        .status.error {
            background: #ffe6e6;
            color: #d1242f;
            border: 1px solid #ffcccc;
        }
        .status.processing {
            background: #fff3cd;
            color: #856404;
            border: 1px solid #ffeaa7;
        }
        .loading {
            display: none;
            margin: 20px 0;
        }
        .spinner {
            border: 4px solid #f3f3f3;
            border-top: 4px solid #0570de;
            border-radius: 50%;
            width: 40px;
            height: 40px;
            animation: spin 1s linear infinite;
            margin: 0 auto;
        }
        @keyframes spin {
            0% { transform: rotate(0deg); }
            100% { transform: rotate(360deg); }
        }
        .order-info {
            background: #f8f9fa;
            padding: 20px;
            border-radius: 6px;
            margin: 20px 0;
            text-align: left;
        }
        .qr-container {
            display: none;
            margin: 20px 0;
            padding: 20px;
            background: #f8f9fa;
            border-radius: 6px;
        }
        #qr-code {
            margin: 20px auto;
            max-width: 300px;
        }
        .card-form {
            display: none;
            margin: 20px 0;
            padding: 20px;
            background: #f8f9fa;
            border-radius: 6px;
            text-align: left;
        }
        #card-element {
            padding: 15px;
            border: 1px solid #ddd;
            border-radius: 6px;
            margin: 10px 0;
            background: white;
        }
        #card-errors {
            color: #d1242f;
            margin-top: 10px;
            font-size: 14px;
        }
        .pay-button {
            width: 100%;
            padding: 15px;
            background: #6772e5;
            color: white;
            border: none;
            border-radius: 6px;
            font-size: 16px;
            cursor: pointer;
            margin-top: 15px;
        }
        .pay-button:hover {
            background: #5469d4;
        }
        .pay-button:disabled {
            background: #ccc;
            cursor: not-allowed;
        }
    </style>
</head>
<body>
    <div class="container">
        <h1>選擇付款方式</h1>
        
        <div class="order-info">
            <h3>訂單資訊</h3>
            <p><strong>訂單編號：</strong><span id="order-id">{{ $order['trade_no'] ?? '' }}</span></p>
            <p><strong>金額：</strong><span id="amount">{{ number_format(($order['total_amount'] ?? 0) / 100, 2) }}</span> <span id="currency">{{ $paymentData['currency'] ?? 'CNY' }}</span></p>
            <p><strong>商品：</strong><span id="description">{{ $paymentData['description'] ?? '訂閱服務' }}</span></p>
        </div>

        <div class="payment-methods" id="payment-methods">
            @if(in_array('wechat_pay', $paymentData['payment_methods'] ?? []))
            <button class="payment-button wechat" onclick="processPayment('wechat_pay')">
                💬 微信支付
            </button>
            @endif
            
            @if(in_array('alipay', $paymentData['payment_methods'] ?? []))
            <button class="payment-button alipay" onclick="processPayment('alipay')">
                💙 支付寶
            </button>
            @endif
            
            @if(in_array('card', $paymentData['payment_methods'] ?? []))
            <button class="payment-button card" onclick="showCardForm()">
                💳 信用卡／簽帳金融卡
            </button>
            @endif
        </div>

        <div class="loading" id="loading">
            <div class="spinner"></div>
            <p>正在處理付款...</p>
        </div>

        <div class="qr-container" id="qr-container">
            <h3>請使用手機掃描 QR Code 付款</h3>
            <div id="qr-code"></div>
            <p>掃碼後請依畫面提示完成付款</p>
        </div>
        
        <div class="card-form" id="card-form">
            <h3>💳 信用卡／簽帳金融卡付款</h3>
            <p>請輸入您的卡片資訊：</p>
            <div id="card-element">
                <!-- Stripe Elements will create form elements here -->
            </div>
            <div id="card-errors" role="alert"></div>
            <button class="pay-button" id="card-pay-button" onclick="processCardPayment()">
                立即付款
            </button>
            <button class="payment-button" onclick="hideCardForm()" style="margin-top: 10px; background: #6c757d; color: white; border: none;">
                返回選擇其他付款方式
            </button>
        </div>

        <div class="status" id="status"></div>
    </div>

    <script>
        const stripePublishableKey = @json($paymentData['publishable_key'] ?? '');
        const clientSecret = @json($paymentData['client_secret'] ?? '');
        const returnUrl = @json($paymentData['return_url'] ?? '');
        const wechatQrImage = @json($paymentData['wechat_qr_image'] ?? '');
        const wechatDeepLink = @json($paymentData['wechat_deep_link'] ?? '');

        const stripe = stripePublishableKey ? Stripe(stripePublishableKey) : null;

        // 初始化Stripe Elements
        const elements = stripe ? stripe.elements() : null;
        const cardElement = elements ? elements.create('card', {
            style: {
                base: {
                    fontSize: '16px',
                    color: '#424770',
                    '::placeholder': {
                        color: '#aab7c4',
                    },
                },
            },
        }) : null;

        function isSafeHttpsUrl(url) {
            if (typeof url !== 'string' || !url) {
                return false;
            }
            try {
                const parsed = new URL(url, window.location.origin);
                return parsed.protocol === 'https:';
            } catch {
                return false;
            }
        }

        function isSafeReturnUrl(url) {
            if (typeof url !== 'string' || !url) {
                return false;
            }
            if (url.startsWith('/')) {
                return !url.startsWith('//') && !url.startsWith('/\\');
            }
            try {
                const parsed = new URL(url);
                return parsed.protocol === 'https:' || parsed.protocol === 'http:';
            } catch {
                return false;
            }
        }

        function isSafeWechatDeepLink(url) {
            if (typeof url !== 'string' || !url) {
                return false;
            }
            if (url.toLowerCase().startsWith('weixin://')) {
                return true;
            }
            try {
                const parsed = new URL(url);
                return parsed.protocol === 'https:' && /(?:^|\.)(?:stripe\.com|weixin\.qq\.com)$/i.test(parsed.hostname);
            } catch {
                return false;
            }
        }

        function safeRedirect(url) {
            if (isSafeReturnUrl(url)) {
                window.location.href = url;
            }
        }

        function renderQrImage(url) {
            if (!isSafeHttpsUrl(url)) {
                return false;
            }
            const qrCodeDiv = document.getElementById('qr-code');
            qrCodeDiv.textContent = '';
            const img = document.createElement('img');
            img.src = url;
            img.alt = 'QR Code';
            img.style.maxWidth = '300px';
            qrCodeDiv.appendChild(img);
            document.getElementById('qr-container').style.display = 'block';
            return true;
        }

        function showStatus(message, type) {
            const statusDiv = document.getElementById('status');
            statusDiv.textContent = message;
            statusDiv.className = `status ${type}`;
            statusDiv.style.display = 'block';
        }

        function showLoading(show) {
            document.getElementById('loading').style.display = show ? 'block' : 'none';
            document.getElementById('payment-methods').style.display = show ? 'none' : 'flex';
        }

        async function processPayment(paymentMethodType) {
            showLoading(true);
            showStatus('正在初始化付款...', 'processing');

	    // ==================== 【手機端微信支付特殊處理】 ====================
            const isMobile = /android|iphone|ipad|mobile/i.test(navigator.userAgent);
            if (paymentMethodType === 'wechat_pay' && isMobile) {
                showStatus('正在呼叫微信支付，請稍候...', 'processing');
                
                // 由於你後端 confirmPaymentForSingleMethod 已經處理好手機端跳轉 URL
                // 這裡我們直接將頁面導向後端，讓後端去 confirm 並執行重定向。
                // 構造請求後端的 URL (帶上當前的 client_secret 和 order 相關識別)
                const urlParams = new URLSearchParams(window.location.search);
                const tradeNo = document.getElementById('order-id').textContent;
                
                // 這裡我們利用 Stripe 官方推薦的手機端中轉：直接將當前頁面導向包含 client_secret 的確認鏈接
                // 或者是你後端路由如果支持傳入參數直接觸發 confirm，可以直接 fetch 它。
                // 如果你要最穩妥地讓 Stripe 託管頁引導拉起，我們直接呼叫 stripe.confirmPayment，但改用 Stripe 託管跳轉：
                try {
                    await stripe.confirmPayment({
                        clientSecret: clientSecret,
                        confirmParams: {
                            return_url: returnUrl,
                            payment_method_data: {
                                type: 'wechat_pay'
                            },
                            payment_method_options: {
                                wechat_pay: {
                                    // 強制引導 Stripe.js 在前端使用手機端拉起模式
                                    client: /iPhone|iPad|iPod/i.test(navigator.userAgent) ? 'ios' : 'android',
                                }
                            }
                        },
                    });
                    // 注意：stripe.confirmPayment 在配置了手機端 client 後，
                    // 如果成功，它會直接引導瀏覽器重定向離開此頁面，前往 Stripe 的微信中轉引導頁，進而喚醒微信 App。
                } catch (error) {
                    console.error('Payment confirmation error:', error);
                    showStatus('無法完成付款：' + error.message, 'error');
                    showLoading(false);
                }
                return;
            }
            // ======================================================	    

            try {
                // 确认支付意图
                const result = await stripe.confirmPayment({
                    clientSecret: clientSecret,
                    payment_method: {
                        type: paymentMethodType,
                    },
                    return_url: returnUrl,
                    confirmation_method: 'automatic',
                });

                if (result.error) {
                    console.error('Payment confirmation error:', result.error);
                    showStatus('無法完成付款：' + result.error.message, 'error');
                    showLoading(false);
                } else {
                    // 付款完成或需要進一步操作
                    const paymentIntent = result.paymentIntent;
                    
                    if (paymentIntent.status === 'succeeded') {
                        showStatus('付款完成！正在跳轉...', 'success');
                        setTimeout(() => {
                            safeRedirect(returnUrl);
                        }, 2000);
                    } else if (paymentIntent.status === 'requires_action') {
                        // 需要用戶操作（如掃描 QR Code）
                        showStatus('請依畫面提示完成付款操作', 'processing');
                        
                        // 處理下一步操作
                        if (paymentIntent.next_action) {
                            handleNextAction(paymentIntent.next_action, paymentMethodType);
                        }
                    } else {
                        showStatus('付款狀態：' + paymentIntent.status, 'processing');
                    }
                    
                    showLoading(false);
                }
            } catch (error) {
                console.error('Payment processing error:', error);
                showStatus('無法完成付款：' + error.message, 'error');
                showLoading(false);
            }
        }

        function handleNextAction(nextAction, paymentMethodType) {
            if (paymentMethodType === 'wechat_pay' && nextAction.wechat_pay_display_qr_code) {
                const qrData = nextAction.wechat_pay_display_qr_code;
                if (renderQrImage(qrData.image_url_png)) {
                    showStatus('請使用微信掃描 QR Code 完成付款', 'processing');
                    // 輪詢付款狀態
                    pollPaymentStatus();
                } else {
                    showStatus('無法載入付款 QR Code，請稍後再試', 'error');
                }
            } else if (paymentMethodType === 'alipay' && nextAction.alipay_handle_redirect) {
                // Alipay 重導向
                const alipayUrl = nextAction.alipay_handle_redirect.url;
                if (isSafeHttpsUrl(alipayUrl)) {
                    showStatus('正在跳轉至支付寶...', 'processing');
                    window.location.href = alipayUrl;
                } else {
                    showStatus('付款跳轉網址無效，請稍後再試', 'error');
                }
            }
        }

        async function pollPaymentStatus() {
            // 每 3 秒檢查一次付款狀態
            const interval = setInterval(async () => {
                try {
                    const result = await stripe.retrievePaymentIntent(clientSecret);
                    const paymentIntent = result.paymentIntent;
                    
                    if (paymentIntent.status === 'succeeded') {
                        clearInterval(interval);
                        showStatus('付款完成！正在跳轉...', 'success');
                        setTimeout(() => {
                            safeRedirect(returnUrl);
                        }, 2000);
                    } else if (paymentIntent.status === 'canceled' || paymentIntent.status === 'payment_failed') {
                        clearInterval(interval);
                        showStatus('無法完成付款或已取消', 'error');
                    }
                } catch (error) {
                    console.error('Status polling error:', error);
                }
            }, 3000);
            
            // 10分钟后停止轮询
            setTimeout(() => {
                clearInterval(interval);
            }, 600000);
        }

        // Card支付相关函数
        function showCardForm() {
            document.getElementById('payment-methods').style.display = 'none';
            document.getElementById('card-form').style.display = 'block';
            
            // 挂载card element
            cardElement.mount('#card-element');
            
            // 监听卡片输入错误
            cardElement.on('change', function(event) {
                const displayError = document.getElementById('card-errors');
                if (event.error) {
                    displayError.textContent = event.error.message;
                } else {
                    displayError.textContent = '';
                }
            });
        }
        
        function hideCardForm() {
            document.getElementById('card-form').style.display = 'none';
            document.getElementById('payment-methods').style.display = 'flex';
            cardElement.unmount();
        }
        
        function appendQueryParam(url, key, value) {
            const hashIndex = url.indexOf('#');
            const hash = hashIndex >= 0 ? url.slice(hashIndex) : '';
            const base = hashIndex >= 0 ? url.slice(0, hashIndex) : url;
            const separator = base.includes('?') ? (base.endsWith('?') || base.endsWith('&') ? '' : '&') : '?';
            return base + separator + encodeURIComponent(key) + '=' + encodeURIComponent(value) + hash;
        }

        async function processCardPayment() {
            const payButton = document.getElementById('card-pay-button');
            payButton.disabled = true;
            payButton.textContent = '正在處理...';
            
            showStatus('正在處理信用卡付款...', 'processing');
            
            try {
                const result = await stripe.confirmCardPayment(clientSecret, {
                    payment_method: {
                        card: cardElement,
                        billing_details: {
                            name: 'Customer', // 可以根据需要动态设置
                        },
                    },
                    return_url: returnUrl,
                });
                
                if (result.error) {
                    console.error('Card payment error:', result.error);
                    showStatus('無法完成付款：' + result.error.message, 'error');
                    payButton.disabled = false;
                    payButton.textContent = '立即付款';
                } else {
                    const paymentIntent = result.paymentIntent;
                    
                    if (paymentIntent.status === 'succeeded') {
                        showStatus('付款完成！正在跳轉...', 'success');
                        setTimeout(() => {
                            safeRedirect(appendQueryParam(returnUrl, 'payment_intent', paymentIntent.id));
                        }, 2000);
                    } else if (paymentIntent.status === 'requires_action') {
                        showStatus('需要進一步驗證，請依畫面提示操作', 'processing');
                        // Stripe 將自動處理 3D Secure 等額外驗證
                    } else {
                        showStatus('付款狀態：' + paymentIntent.status, 'processing');
                        payButton.disabled = false;
                        payButton.textContent = '立即付款';
                    }
                }
            } catch (error) {
                console.error('Card payment processing error:', error);
                showStatus('無法完成付款：' + error.message, 'error');
                payButton.disabled = false;
                payButton.textContent = '立即付款';
            }
        }
        
        // 頁面載入時檢查付款參數
        document.addEventListener('DOMContentLoaded', function() {
            const urlParams = new URLSearchParams(window.location.search);

            if (wechatQrImage && wechatDeepLink) {
                document.getElementById('payment-methods').style.display = 'none';

                const isMobile = /android|iphone|ipad|mobile/i.test(navigator.userAgent);
                if (isMobile && isSafeWechatDeepLink(wechatDeepLink)) {
                    // 手機：直接拉起微信
                    const link = document.createElement('a');
                    link.href = wechatDeepLink;
                    document.body.appendChild(link);
                    link.click();
                    document.body.removeChild(link);
                } else {
                    // 電腦：顯示 QR Code
                    renderQrImage(wechatQrImage);
                }
                showStatus('請使用微信掃描 QR Code 完成付款', 'processing');
                pollPaymentStatus();
                return;
            }

            if (stripe && clientSecret && urlParams.get('payment_intent')) {
                showStatus('正在驗證付款結果...', 'processing');

                stripe.retrievePaymentIntent(clientSecret).then(function(result) {
                    const paymentIntent = result.paymentIntent;

                    if (paymentIntent && paymentIntent.status === 'succeeded') {
                        showStatus('付款完成！', 'success');
                        setTimeout(() => {
                            safeRedirect(returnUrl);
                        }, 2000);
                    } else {
                        showStatus('付款未完成，狀態：' + (paymentIntent ? paymentIntent.status : 'unknown'), 'error');
                    }
                });
            }
        });
    </script>
</body>
</html>