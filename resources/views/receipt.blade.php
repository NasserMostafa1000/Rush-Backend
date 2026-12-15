@php($t = fn (string $k) => __('receipt.'.$k))
@php($money = fn ($v) => number_format((float) $v, 2).' '.$r['currency'])
<!DOCTYPE html>
<html lang="{{ $r['lang'] }}" dir="{{ $r['lang'] === 'ar' ? 'rtl' : 'ltr' }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ $t('title') }} {{ $r['order_id'] }}</title>
<style>
  * { box-sizing: border-box; }
  body { margin: 0; background: #f3f4f6; font-family: -apple-system, "Segoe UI", Tahoma, Arial, sans-serif; color: #111827; }
  .page { max-width: 720px; margin: 24px auto; background: #fff; border-radius: 16px; overflow: hidden; box-shadow: 0 4px 24px rgba(0,0,0,.06); }
  .head { display: flex; align-items: center; justify-content: space-between; padding: 24px 28px; border-bottom: 1px solid #e5e7eb; }
  .head img { height: 48px; }
  .head h1 { margin: 0; font-size: 22px; }
  .muted { color: #6b7280; font-size: 13px; }
  .badge { display: inline-block; padding: 4px 12px; border-radius: 999px; font-weight: 700; font-size: 13px; }
  .ok { background: #dcfce7; color: #166534; }
  .warn { background: #fef3c7; color: #92400e; }
  .bad { background: #fee2e2; color: #991b1b; }
  section { padding: 18px 28px; border-bottom: 1px solid #f3f4f6; }
  h2 { font-size: 15px; margin: 0 0 10px; color: #374151; }
  .grid { display: grid; grid-template-columns: 1fr 1fr; gap: 8px 24px; }
  .row { display: flex; justify-content: space-between; gap: 12px; padding: 6px 0; font-size: 14px; }
  .row span:first-child { color: #6b7280; }
  .row span:last-child { font-weight: 600; text-align: end; }
  .stop { border: 1px solid #e5e7eb; border-radius: 12px; padding: 12px 14px; margin-bottom: 10px; font-size: 14px; }
  .stop b { display: block; margin-bottom: 4px; }
  .total { font-size: 18px; border-top: 2px solid #111827; margin-top: 6px; padding-top: 10px; }
  .total span { color: #111827 !important; font-weight: 800 !important; }
  .foot { padding: 18px 28px; text-align: center; }
  button { background: #111827; color: #fff; border: 0; border-radius: 10px; padding: 12px 22px; font-size: 15px; cursor: pointer; }
  @media (max-width: 560px) { .grid { grid-template-columns: 1fr; } .page { margin: 0; border-radius: 0; } }
  @media print { body { background: #fff; } .page { box-shadow: none; margin: 0; } .noprint { display: none; } }
</style>
</head>
<body>
<div class="page">
  <div class="head">
    <div>
      <h1>{{ $t('title') }}</h1>
      <div class="muted">{{ $t('number') }}: {{ $r['receipt_number'] }}</div>
      <div class="muted">{{ $t('issued') }}: {{ $r['issued_at'] }}</div>
    </div>
    @if ($r['logo'])<img src="{{ $r['logo'] }}" alt="Rush">@endif
  </div>

  <section>
    <div class="grid">
      <div class="row"><span>{{ $t('order') }}</span><span>{{ $r['order_id'] }}</span></div>
      <div class="row"><span>{{ $t('service') }}</span><span>{{ $r['service'] }}</span></div>
      <div class="row"><span>{{ $t('ordered') }}</span><span>{{ $r['ordered_at'] }}</span></div>
      <div class="row"><span>{{ $t('order_status') }}</span><span>{{ $r['status'] }}</span></div>
      @if ($r['delivered_at'])<div class="row"><span>{{ $t('delivered') }}</span><span>{{ $r['delivered_at'] }}</span></div>@endif
      <div class="row"><span>{{ $t('customer') }}</span><span>{{ $r['customer'] }}</span></div>
      @if ($r['driver'])<div class="row"><span>{{ $t('driver') }}</span><span>{{ $r['driver'] }}</span></div>@endif
    </div>
  </section>

  <section>
    <h2>{{ $t('payment') }}</h2>
    <div class="grid">
      <div class="row"><span>{{ $t('payment_status') }}</span><span><span class="badge {{ $r['pay_class'] }}">{{ $r['pay_status'] }}</span></span></div>
      <div class="row"><span>{{ $t('payment_method') }}</span><span>{{ $r['method'] }}</span></div>
      <div class="row"><span>{{ $t('payer') }}</span><span>{{ $r['payer'] }}</span></div>
      @if ($r['paid_at'])<div class="row"><span>{{ $t('paid_at') }}</span><span>{{ $r['paid_at'] }}</span></div>@endif
      @if ($r['transaction'])<div class="row"><span>{{ $t('transaction') }}</span><span style="font-size:12px">{{ $r['transaction'] }}</span></div>@endif
    </div>
  </section>

  @if (count($r['stops']))
  <section>
    <h2>{{ $t('route') }}@if ($r['distance']) · {{ $r['distance'] }} {{ $t('km') }}@endif</h2>
    @foreach ($r['stops'] as $s)
      <div class="stop">
        <b>{{ $t('pickup') }}</b>{{ $s['pickup'] }}
        @if ($s['sender'])<div class="muted">{{ $t('sender') }}: {{ $s['sender'] }}</div>@endif
        <b style="margin-top:8px">{{ $t('dropoff') }}</b>{{ $s['dropoff'] }}
        @if ($s['receiver'])<div class="muted">{{ $t('receiver') }}: {{ $s['receiver'] }}</div>@endif
        @if ($s['package'])<div class="muted">{{ $t('package') }}: {{ $s['package'] }}</div>@endif
        @if ($s['collect'] > 0)<div class="row"><span>{{ $t('collect_goods') }}</span><span>{{ $money($s['collect']) }}</span></div>@endif
      </div>
    @endforeach
  </section>
  @endif

  <section>
    <h2>{{ $t('charges') }}</h2>
    @foreach ($r['charges'] as $key => $value)
      <div class="row"><span>{{ $t($key) }}</span><span>{{ $money($value) }}</span></div>
    @endforeach
    <div class="row"><span>{{ $t('subtotal') }}</span><span>{{ $money($r['subtotal']) }}</span></div>
    @if ($r['discount'] > 0)<div class="row"><span>{{ $t('discount') }}@if ($r['promo']) ({{ $r['promo'] }})@endif</span><span>- {{ $money($r['discount']) }}</span></div>@endif
    @if ($r['loyalty'] > 0)<div class="row"><span>{{ $t('loyalty') }}</span><span>- {{ $money($r['loyalty']) }}</span></div>@endif
    @if ($r['tip'] > 0)<div class="row"><span>{{ $t('tip') }}</span><span>{{ $money($r['tip']) }}</span></div>@endif
    <div class="row total"><span>{{ $t('total') }}</span><span>{{ $money($r['total']) }}</span></div>
  </section>

  <div class="foot">
    <p class="muted">{{ $t('thanks') }}</p>
    <button class="noprint" onclick="window.print()">{{ $t('print') }}</button>
  </div>
</div>
</body>
</html>
