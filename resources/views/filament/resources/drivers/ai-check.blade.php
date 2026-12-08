@php
    /** @var \App\Data\Models\DriverProfile|null $profile */
    $check = $profile?->ai_check;
    $decision = $check['decision'] ?? null;
    $tone = ['accept' => ['#16a34a', '✅'], 'reject' => ['#dc2626', '⛔'], 'review' => ['#d97706', '🔎']][$decision] ?? ['#64748b', '•'];
@endphp

@if (! $check)
    <p style="color:#64748b">{{ __('admin.ai_check.never') }}</p>
@else
    <div style="display:flex;flex-direction:column;gap:14px">
        <div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap">
            <span style="background:{{ $tone[0] }}1a;color:{{ $tone[0] }};border:1px solid {{ $tone[0] }}55;border-radius:999px;padding:6px 14px;font-weight:800">
                {{ $tone[1] }} {{ __('admin.ai_check.result_'.$decision) }}
            </span>
            <span style="color:#64748b;font-size:13px">
                {{ __('admin.ai_check.checked_on') }}: {{ $profile->ai_checked_at?->timezone('Asia/Dubai')->format('Y-m-d H:i') }}
            </span>
        </div>

        @if (! empty($check['reasons']))
            <ul style="list-style:disc;padding-inline-start:20px;margin:0">
                @foreach ($check['reasons'] as $reason)
                    <li dir="auto">{{ is_string($reason) ? $reason : json_encode($reason, JSON_UNESCAPED_UNICODE) }}</li>
                @endforeach
            </ul>
        @endif

        <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(260px,1fr));gap:12px">
            @foreach ($check['documents'] ?? [] as $doc)
                <div style="border:1px solid rgba(148,163,184,.35);border-radius:14px;padding:12px">
                    <div style="display:flex;justify-content:space-between;font-weight:700">
                        <span>{{ str_replace('_', ' ', $doc['type'] ?? '') }}</span>
                        <span style="color:{{ ($doc['expired'] ?? false) ? '#dc2626' : '#16a34a' }}">
                            {{ $doc['readable'] ?? true ? '' : '⚠️' }}
                            @if (! empty($doc['expiresOn'])) {{ __('admin.ai_check.expires') }} {{ $doc['expiresOn'] }} @endif
                        </span>
                    </div>
                    @foreach ($doc['checks'] ?? [] as $c)
                        @php($color = ['match' => '#16a34a', 'mismatch' => '#dc2626'][$c['result'] ?? ''] ?? '#64748b')
                        <div style="font-size:13px;margin-top:6px;display:flex;justify-content:space-between;gap:8px">
                            <span>{{ $c['field'] ?? '' }}: <b dir="auto">{{ $c['found'] ?? '—' }}</b></span>
                            <span style="color:{{ $color }}">{{ __('admin.ai_check.'.($c['result'] ?? 'not_found')) }}</span>
                        </div>
                    @endforeach
                    @if (! empty($doc['issues']))
                        <div style="margin-top:8px;font-size:12.5px;color:#d97706">{{ __('admin.ai_check.issues') }}: {{ implode('، ', array_map(fn ($i) => is_string($i) ? $i : json_encode($i, JSON_UNESCAPED_UNICODE), (array) $doc['issues'])) }}</div>
                    @endif
                </div>
            @endforeach
        </div>
    </div>
@endif
