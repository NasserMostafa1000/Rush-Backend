<?php

use App\Data\Models\AppSetting;
use App\Data\Models\User;
use App\Http\Controllers\AdminLocaleController;
use App\Presentation\Http\Controllers\Dindex\AgentChatController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return redirect('/docs');
});

Route::get('/admin/locale/{locale}', AdminLocaleController::class)
    ->whereIn('locale', ['en', 'ar'])
    ->name('admin.locale')
    ->middleware('web');

// Personal invite link shared by customers.
Route::get('/i/{code}', function (string $code) {
    $code = strtoupper($code);
    abort_unless(User::query()->where('invite_code', $code)->exists(), 404);

    return view('invite', [
        'code' => $code,
        'downloadUrl' => AppSetting::getValue('app.download_url'),
    ]);
})->where('code', '[A-Za-z0-9]{4,16}')->middleware('throttle:60,1')->name('invite');

Route::get('/docs', function () {
    return view('swagger');
});

Route::get('/docs/openapi.yaml', function () {
    $path = base_path('docs/openapi.yaml');
    abort_unless(is_file($path), 404);

    return response()->file($path, [
        'Content-Type' => 'application/yaml; charset=UTF-8',
        'Cache-Control' => 'no-store',
    ]);
});

// The dashboard's AI agent page (D-INDEX). The API key stays on this server.
Route::middleware(['web', 'auth', 'throttle:60,1'])
    ->prefix('admin/agent')
    ->controller(AgentChatController::class)
    ->group(function () {
        Route::post('chat', 'chat')->name('admin.agent.chat');
        Route::post('voice', 'voice')->name('admin.agent.voice');
        Route::get('conversations', 'conversations')->name('admin.agent.conversations');
        Route::get('conversations/{conversation}/messages', 'messages')
            ->where('conversation', '[A-Za-z0-9-]+')
            ->name('admin.agent.messages');
        Route::get('inbox', 'inbox')->name('admin.agent.inbox');
        Route::post('inbox/ack', 'ackInbox')->name('admin.agent.inbox.ack');
    });

// Printable order receipt opened from the apps and the dashboard (signed link).
Route::get('/receipts/{order}', function (string $order, \Illuminate\Http\Request $request) {
    return response(app(\App\Business\Services\ReceiptService::class)->html(strtoupper($order), (string) $request->query('lang', 'en')))
        ->header('Content-Type', 'text/html; charset=UTF-8');
})->middleware(['signed:relative', 'throttle:60,1'])->name('receipt.show');

// Live counts for the dashboard bell and sidebar badges (polled by the panel).
Route::middleware(['web', 'auth', 'throttle:120,1'])
    ->get('/admin/attention', function () {
        abort_unless(auth()->user()?->isAdmin(), 403);

        return response()->json(['items' => \App\Filament\Support\AdminAttention::items()]);
    })->name('admin.attention');
