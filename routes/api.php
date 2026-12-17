<?php

use App\Http\Middleware\EnsureAdmin;
use App\Http\Middleware\EnsureDriver;
use App\Presentation\Http\Controllers\Api\Address\SavedAddressController;
use App\Presentation\Http\Controllers\Api\Admin\CacheMetricsController;
use App\Presentation\Http\Controllers\Api\Admin\DriverEarningsController;
use App\Presentation\Http\Controllers\Api\Admin\DriverVerificationController;
use App\Presentation\Http\Controllers\Api\Admin\PayoutController;
use App\Presentation\Http\Controllers\Api\Admin\PromoCodeController;
use App\Presentation\Http\Controllers\Api\Auth\AccountController;
use App\Presentation\Http\Controllers\Api\Auth\AuthController;
use App\Presentation\Http\Controllers\Api\Auth\DeviceTokenController;
use App\Presentation\Http\Controllers\Api\Catalog\CatalogController;
use App\Presentation\Http\Controllers\Api\Driver\DriverController;
use App\Presentation\Http\Controllers\Api\Driver\DriverOrderController;
use App\Presentation\Http\Controllers\Api\Driver\DriverWalletController;
use App\Presentation\Http\Controllers\Api\Driver\TransportationController;
use App\Presentation\Http\Controllers\Api\Legal\LegalContentController;
use App\Presentation\Http\Controllers\Api\App\AppVersionController;
use App\Presentation\Http\Controllers\Api\Loyalty\LoyaltyController;
use App\Presentation\Http\Controllers\Api\Notification\NotificationController;
use App\Presentation\Http\Controllers\Api\Order\OrderController;
use App\Presentation\Http\Controllers\Api\Order\ReceiptController;
use App\Presentation\Http\Controllers\Api\Payment\SavedCardController;
use App\Presentation\Http\Controllers\Api\Payment\StripeWebhookController;
use App\Presentation\Http\Controllers\Api\Support\SupportTicketController;
use App\Presentation\Http\Controllers\Dindex\McpController;
use App\Presentation\Http\Controllers\Dindex\WebhookController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Route;

// D-INDEX agent → Rush dashboard tools (protected by DINDEX_MCP_TOKEN).
Route::match(['get', 'post'], 'dindex/mcp', McpController::class)->middleware('throttle:240,1');

// D-INDEX Automation → scheduled-task / agent message webhooks (HMAC signing secret).
Route::post('dindex/webhook', WebhookController::class)->middleware('throttle:120,1');

Route::prefix('v1')->group(function () {
    Route::post('/webhooks/stripe', StripeWebhookController::class);

    // Public catalog — Flutter computes order totals from these prices.
    Route::get('/services', [CatalogController::class, 'services']);
    Route::get('/delivery-preferences', [CatalogController::class, 'deliveryPreferences']);
    Route::get('/delivery-speeds', [CatalogController::class, 'deliverySpeeds']);
    Route::get('/transportations', [TransportationController::class, 'index']);
    Route::get('/app-version/{app}', [AppVersionController::class, 'show'])->middleware('throttle:60,1');

    Route::prefix('auth')->group(function () {
        Route::post('/register', [AuthController::class, 'register']);
        Route::post('/login', [AuthController::class, 'login']);
        Route::post('/phone/check', [AuthController::class, 'checkPhone']);
        Route::post('/recovery/options', [AccountController::class, 'recoveryOptions'])->middleware('throttle:10,1');
        Route::post('/recovery/email-code', [AccountController::class, 'recoveryEmailCode'])->middleware('throttle:5,1');
        Route::post('/recovery', [AccountController::class, 'submitRecovery'])->middleware('throttle:5,1');
        Route::post('/recovery/status', [AccountController::class, 'recoveryStatus'])->middleware('throttle:30,1');

        Route::middleware('auth:sanctum')->group(function () {
            Route::get('/me', [AuthController::class, 'me']);
            Route::get('/account/deletion-summary', [AccountController::class, 'deletionSummary']);
            Route::post('/account/delete', [AccountController::class, 'destroy'])->middleware('throttle:5,1');
            Route::post('/broadcasting/auth', function (Request $request) {
                return Broadcast::auth($request);
            });
            Route::get('/realtime', function (Request $request) {
                $key = (string) config('broadcasting.connections.reverb.key', '');

                return response()->json([
                    'ok' => true,
                    'realtime' => [
                        'enabled' => $key !== '',
                        'key' => $key,
                        'host' => $request->getHost(),
                        'port' => (int) (config('services.reverb_client.port') ?: config('broadcasting.connections.reverb.options.port', 8080)),
                        'scheme' => (string) (config('services.reverb_client.scheme') ?: config('broadcasting.connections.reverb.options.scheme', 'http')) === 'https' ? 'wss' : 'ws',
                    ],
                ]);
            });
            Route::post('/logout', [AuthController::class, 'logout']);
            Route::patch('/language', [AuthController::class, 'updateLanguage']);
            Route::match(['patch', 'post'], '/profile', [AuthController::class, 'updateProfile']);
            Route::match(['put', 'patch', 'post'], '/password', [AuthController::class, 'updatePassword']);
            Route::patch('/location', [AuthController::class, 'updateLocation']);
            Route::post('/device-tokens', [DeviceTokenController::class, 'store']);
            Route::delete('/device-tokens', [DeviceTokenController::class, 'destroy']);
            Route::post('/terms/accept', [AuthController::class, 'acceptTerms']);
        });
    });

    Route::get('/loyalty', [LoyaltyController::class, 'info']);
    Route::get('/legal/{audience}/{doc}', [LegalContentController::class, 'show']);

    Route::middleware('auth:sanctum')->group(function () {
        Route::get('/loyalty/history', [LoyaltyController::class, 'history']);
        Route::post('/loyalty/redeem', [LoyaltyController::class, 'redeem'])->middleware('throttle:10,1');

        // Customer balance (goods value collected by drivers on their behalf).
        Route::get('/wallet', [DriverWalletController::class, 'show']);
        Route::post('/wallet/payouts', [DriverWalletController::class, 'requestPayout']);

        Route::post('/routes/preview', \App\Presentation\Http\Controllers\Api\Maps\RoutePreviewController::class)->middleware('throttle:120,1');

        Route::get('/orders', [OrderController::class, 'index']);
        Route::post('/orders', [OrderController::class, 'store']);
        Route::get('/orders/{order}', [OrderController::class, 'show']);
        Route::get('/orders/{order}/tracking', [OrderController::class, 'tracking']);
        Route::get('/orders/{order}/receipt', [ReceiptController::class, 'show']);
        Route::get('/orders/{order}/receipt.html', [ReceiptController::class, 'html']);
        Route::get('/orders/{order}/payment-status', [OrderController::class, 'paymentStatus']);
        Route::post('/orders/{order}/cancel', [OrderController::class, 'cancel']);
        Route::patch('/orders/{order}/dropoff', [OrderController::class, 'changeDropoff']);
        Route::post('/orders/{order}/rate', [OrderController::class, 'rate']);

        // AI assistant (D-INDEX) for the signed-in customer.
        Route::post('/agent/messages', [\App\Presentation\Http\Controllers\Api\Agent\CustomerAgentController::class, 'chat'])->middleware('throttle:30,1');
        Route::get('/agent/conversations', [\App\Presentation\Http\Controllers\Api\Agent\CustomerAgentController::class, 'conversations']);
        Route::get('/agent/conversations/{conversation}/messages', [\App\Presentation\Http\Controllers\Api\Agent\CustomerAgentController::class, 'messages']);

        Route::get('/payment-methods', [SavedCardController::class, 'index']);
        Route::post('/payment-methods/setup-intent', [SavedCardController::class, 'setupIntent'])->middleware('throttle:10,1');
        Route::post('/payment-methods', [SavedCardController::class, 'store'])->middleware('throttle:20,1');
        Route::post('/payment-methods/{card}/default', [SavedCardController::class, 'makeDefault']);
        Route::delete('/payment-methods/{card}', [SavedCardController::class, 'destroy']);
        Route::get('/addresses', [SavedAddressController::class, 'index']);
        Route::post('/addresses', [SavedAddressController::class, 'store']);
        Route::patch('/addresses/{address}', [SavedAddressController::class, 'update']);
        Route::delete('/addresses/{address}', [SavedAddressController::class, 'destroy']);

        Route::get('/notifications', [NotificationController::class, 'index']);
        Route::post('/notifications/read-all', [NotificationController::class, 'markAllRead']);
        Route::post('/notifications/{notification}/read', [NotificationController::class, 'markRead']);

        Route::get('/support/tickets', [SupportTicketController::class, 'index']);
        Route::post('/support/tickets', [SupportTicketController::class, 'store']);
        Route::get('/support/tickets/{ticket}', [SupportTicketController::class, 'show']);

        Route::middleware(EnsureDriver::class)->prefix('driver')->group(function () {
            Route::get('/profile', [DriverController::class, 'show']);
            Route::get('/ratings', [DriverController::class, 'ratings']);
            Route::patch('/profile', [DriverController::class, 'updateProfile']);
            Route::post('/documents', [DriverController::class, 'uploadDocuments']);
            Route::match(['put', 'post'], '/vehicle', [DriverController::class, 'upsertVehicle']);
            Route::post('/submit', [DriverController::class, 'submit']);

            Route::patch('/online', [DriverOrderController::class, 'setOnline']);
            Route::get('/orders/available', [DriverOrderController::class, 'available']);
            Route::get('/orders', [DriverOrderController::class, 'index']);
            Route::get('/orders/{order}', [DriverOrderController::class, 'show']);
            Route::post('/orders/{order}/accept', [DriverOrderController::class, 'accept']);
            Route::post('/orders/{order}/reject', [DriverOrderController::class, 'reject']);
            Route::post('/orders/{order}/arrive', [DriverOrderController::class, 'arrive']);
            Route::post('/orders/{order}/cancel', [DriverOrderController::class, 'cancel']);
            Route::post('/orders/{order}/picked-up', [DriverOrderController::class, 'pickedUp']);
            Route::post('/orders/{order}/delivered', [DriverOrderController::class, 'delivered']);
            Route::get('/earnings', [DriverOrderController::class, 'earnings']);
            Route::get('/wallet', [DriverWalletController::class, 'show']);
            Route::post('/wallet/payouts', [DriverWalletController::class, 'requestPayout']);
            Route::get('/cod', [DriverWalletController::class, 'cod']);
        });

        Route::middleware(EnsureAdmin::class)->prefix('admin')->group(function () {
            Route::get('/promo-codes', [PromoCodeController::class, 'index']);
            Route::post('/promo-codes', [PromoCodeController::class, 'store']);
            Route::put('/loyalty', [LoyaltyController::class, 'update']);
            Route::put('/legal/{audience}/{doc}', [LegalContentController::class, 'update']);
            Route::post('/drivers/{user}/verify', [DriverVerificationController::class, 'update']);
            Route::get('/driver-earnings', [DriverEarningsController::class, 'show']);
            Route::put('/driver-earnings', [DriverEarningsController::class, 'update']);
            Route::get('/cache/metrics', [CacheMetricsController::class, 'show']);
            Route::patch('/services/{service}', [CatalogController::class, 'updateService']);
            Route::patch('/transportations/{transportation}', [TransportationController::class, 'update']);
            Route::get('/support/tickets', [SupportTicketController::class, 'adminIndex']);
            Route::patch('/support/tickets/{ticket}', [SupportTicketController::class, 'adminUpdate']);
            Route::get('/payouts', [PayoutController::class, 'index']);
            Route::patch('/payouts/{payout}', [PayoutController::class, 'update']);
            Route::post('/orders/{order}/settle-cod', [PayoutController::class, 'settleCod']);
        });
    });
});
