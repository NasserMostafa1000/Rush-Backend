@php
    $ar = request()->query('lang') === 'ar';
    $t = $ar ? [
        'title' => 'صديقك يدعوك إلى Rush',
        'step1' => 'نزّل التطبيق.',
        'step2' => 'ارجع إلى هذه الصفحة واضغط «فتح التطبيق» ليُضاف رمز الدعوة تلقائياً عند التسجيل.',
        'download' => 'تنزيل التطبيق',
        'open' => 'فتح التطبيق',
        'switch' => 'English',
    ] : [
        'title' => 'Your friend invited you to Rush',
        'step1' => 'Download the app.',
        'step2' => 'Come back to this page and tap “Open app”. Your invite code is added automatically when you sign up.',
        'download' => 'Download app',
        'open' => 'Open app',
        'switch' => 'العربية',
    ];
@endphp
<!doctype html>
<html lang="{{ $ar ? 'ar' : 'en' }}" dir="{{ $ar ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $t['title'] }}</title>
    <style>
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; background: #f7f7f5; color: #1a1a1a; font-family: system-ui, sans-serif; }
        main { width: min(420px, calc(100% - 32px)); box-sizing: border-box; background: #fff; border: 1px solid #e4e4e7; border-radius: 20px; padding: 20px 28px 28px; text-align: center; }
        .lang { display: block; width: fit-content; margin-inline-start: auto; padding: 8px; color: #557a06; font-weight: 700; }
        img { height: 72px; }
        h1 { font-size: 22px; margin: 16px 0 10px; }
        ol { color: #52525b; line-height: 1.6; margin: 0 0 18px; padding-inline-start: 22px; text-align: start; }
        .code { direction: ltr; font-size: 24px; font-weight: 800; letter-spacing: 3px; background: #f1f6e3; border-radius: 12px; padding: 12px; margin-bottom: 18px; }
        .button { display: block; padding: 15px; border-radius: 14px; font-weight: 700; text-decoration: none; margin-top: 10px; border: 2px solid #557a06; color: #557a06; }
        .primary { background: #557a06; color: #fff; }
    </style>
</head>
<body>
<main>
    <a class="lang" lang="{{ $ar ? 'en' : 'ar' }}" href="?lang={{ $ar ? 'en' : 'ar' }}">{{ $t['switch'] }}</a>
    <img src="/images/rush-logo.png" alt="Rush">
    <h1>{{ $t['title'] }}</h1>
    <ol>
        <li>{{ $t['step1'] }}</li>
        <li>{{ $t['step2'] }}</li>
    </ol>
    <div class="code">{{ $code }}</div>
    @if ($downloadUrl)
        <a class="button primary" href="{{ $downloadUrl }}">{{ $t['download'] }}</a>
    @endif
    <a class="button" href="rush://app/invite/{{ $code }}">{{ $t['open'] }}</a>
</main>
</body>
</html>
