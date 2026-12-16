<x-filament-panels::page>
    @php($aed = fn ($v) => __('admin.dashboard.aed', ['v' => number_format((float) $v, 2)]))
    <style>
        .rr-grid { display: grid; gap: 1rem; grid-template-columns: repeat(auto-fit, minmax(420px, 1fr)); }
        .rr-table { width: 100%; font-size: .85rem; border-collapse: collapse; }
        .rr-table th { text-align: start; font-weight: 600; color: rgb(107 114 128); padding: .45rem .5rem; border-bottom: 1px solid rgb(229 231 235); }
        .rr-table td { padding: .45rem .5rem; border-bottom: 1px solid rgb(243 244 246); }
        .dark .rr-table th { border-color: rgb(55 65 81); } .dark .rr-table td { border-color: rgb(31 41 55); }
        .rr-kpis { display: flex; flex-wrap: wrap; gap: .75rem; margin-bottom: .75rem; }
        .rr-kpi { flex: 1 1 120px; border: 1px solid rgb(229 231 235); border-radius: .75rem; padding: .6rem .8rem; }
        .dark .rr-kpi { border-color: rgb(55 65 81); }
        .rr-kpi b { display: block; font-size: 1.2rem; }
        .rr-kpi span { font-size: .75rem; color: rgb(107 114 128); }
        .rr-empty { color: rgb(156 163 175); font-size: .85rem; padding: .5rem 0; }
    </style>

    <div class="flex flex-wrap gap-2">
        @foreach ([7, 30, 90, 365] as $d)
            <x-filament::button size="sm" :color="$days === $d ? 'primary' : 'gray'" wire:click="setDays({{ $d }})">
                {{ __('admin.reports.last_days', ['n' => $d]) }}
            </x-filament::button>
        @endforeach
    </div>

    <x-filament::section :heading="__('admin.reports.by_service')">
        @if ($byService === [])
            <div class="rr-empty">{{ __('admin.reports.empty') }}</div>
        @else
            <table class="rr-table">
                <thead><tr>
                    <th>{{ __('admin.reports.service') }}</th><th>{{ __('admin.reports.vehicle') }}</th>
                    <th>{{ __('admin.reports.orders') }}</th><th>{{ __('admin.reports.revenue') }}</th>
                    <th>{{ __('admin.reports.net') }}</th><th>{{ __('admin.reports.drivers_pay') }}</th>
                </tr></thead>
                <tbody>
                @foreach ($byService as $r)
                    <tr>
                        <td>{{ $r['service'] }}</td><td>{{ $r['vehicle'] }}</td><td>{{ $r['orders'] }}</td>
                        <td>{{ $aed($r['revenue']) }}</td><td><b>{{ $aed($r['net']) }}</b></td><td>{{ $aed($r['drivers']) }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        @endif
    </x-filament::section>

    <div class="rr-grid">
        <x-filament::section :heading="__('admin.reports.cancellations')">
            <div class="rr-kpis">
                <div class="rr-kpi"><b>{{ $cancel['cancelled'] }} / {{ $cancel['total'] }}</b><span>{{ __('admin.reports.cancelled_of_total') }}</span></div>
                <div class="rr-kpi"><b>{{ $cancel['rate'] }}%</b><span>{{ __('admin.reports.cancel_rate') }}</span></div>
                <div class="rr-kpi"><b>{{ $cancel['no_driver'] }}</b><span>{{ __('admin.reports.no_driver') }}</span></div>
            </div>
            @if ($cancel['by_who'] !== [])
                <table class="rr-table">
                    <thead><tr><th>{{ __('admin.reports.cancelled_by') }}</th><th>{{ __('admin.reports.count') }}</th></tr></thead>
                    <tbody>@foreach ($cancel['by_who'] as $who => $n)<tr><td>{{ $who }}</td><td>{{ $n }}</td></tr>@endforeach</tbody>
                </table>
            @endif
            @if ($cancel['reasons'] !== [])
                <table class="rr-table" style="margin-top:.75rem">
                    <thead><tr><th>{{ __('admin.reports.top_reasons') }}</th><th>{{ __('admin.reports.count') }}</th></tr></thead>
                    <tbody>@foreach ($cancel['reasons'] as $r)<tr><td>{{ $r['reason'] }}</td><td>{{ $r['n'] }}</td></tr>@endforeach</tbody>
                </table>
            @endif
        </x-filament::section>

        <x-filament::section :heading="__('admin.reports.declines')">
            @if ($declines === [])
                <div class="rr-empty">{{ __('admin.reports.empty') }}</div>
            @else
                <table class="rr-table">
                    <thead><tr><th>{{ __('admin.reports.driver') }}</th><th>{{ __('admin.reports.declined') }}</th><th>{{ __('admin.reports.accepted') }}</th><th>{{ __('admin.reports.accept_rate') }}</th></tr></thead>
                    <tbody>@foreach ($declines as $r)<tr><td>{{ $r['name'] }}<br><small dir="ltr">{{ $r['phone'] }}</small></td><td>{{ $r['declined'] }}</td><td>{{ $r['accepted'] }}</td><td>{{ $r['rate'] }}%</td></tr>@endforeach</tbody>
                </table>
            @endif
        </x-filament::section>

        <x-filament::section :heading="__('admin.reports.debt')">
            <div class="rr-kpis">
                <div class="rr-kpi"><b>{{ $aed(abs($debt['total'])) }}</b><span>{{ __('admin.reports.debt_total') }}</span></div>
                <div class="rr-kpi"><b>{{ $debt['count'] }}</b><span>{{ __('admin.reports.debt_count') }}</span></div>
            </div>
            @if ($debt['rows'] === [])
                <div class="rr-empty">{{ __('admin.reports.no_debt') }}</div>
            @else
                <table class="rr-table">
                    <thead><tr><th>{{ __('admin.reports.driver') }}</th><th>{{ __('admin.reports.owes') }}</th></tr></thead>
                    <tbody>@foreach ($debt['rows'] as $r)<tr><td>{{ $r['name'] }}<br><small dir="ltr">{{ $r['phone'] }}</small></td><td style="color:rgb(220 38 38)">{{ $aed(abs($r['balance'])) }}</td></tr>@endforeach</tbody>
                </table>
            @endif
        </x-filament::section>

        <x-filament::section :heading="__('admin.reports.ratings')">
            @if ($ratings['drivers'] === [] && $ratings['recent'] === [])
                <div class="rr-empty">{{ __('admin.reports.empty') }}</div>
            @endif
            @if ($ratings['drivers'] !== [])
                <table class="rr-table">
                    <thead><tr><th>{{ __('admin.reports.lowest_drivers') }}</th><th>{{ __('admin.reports.avg') }}</th><th>{{ __('admin.reports.count') }}</th></tr></thead>
                    <tbody>@foreach ($ratings['drivers'] as $r)<tr><td>{{ $r['name'] }}</td><td>★ {{ $r['avg'] }}</td><td>{{ $r['n'] }}</td></tr>@endforeach</tbody>
                </table>
            @endif
            @if ($ratings['recent'] !== [])
                <table class="rr-table" style="margin-top:.75rem">
                    <thead><tr><th>{{ __('admin.reports.recent_low') }}</th><th>{{ __('admin.reports.driver') }}</th><th>★</th></tr></thead>
                    <tbody>@foreach ($ratings['recent'] as $r)<tr><td dir="ltr">{{ $r['order'] }}<br><small>{{ $r['comment'] }}</small></td><td>{{ $r['driver'] }}</td><td>{{ $r['rating'] }}</td></tr>@endforeach</tbody>
                </table>
            @endif
        </x-filament::section>

        <x-filament::section :heading="__('admin.reports.referrals')">
            <div class="rr-kpis">
                <div class="rr-kpi"><b>{{ number_format($referrals['issued']) }}</b><span>{{ __('admin.reports.points_issued') }}</span></div>
                <div class="rr-kpi"><b>{{ number_format($referrals['redeemed']) }}</b><span>{{ __('admin.reports.points_redeemed') }}</span></div>
            </div>
            @if ($referrals['rows'] === [])
                <div class="rr-empty">{{ __('admin.reports.empty') }}</div>
            @else
                <table class="rr-table">
                    <thead><tr><th>{{ __('admin.reports.inviter') }}</th><th>{{ __('admin.reports.invited') }}</th><th>{{ __('admin.reports.invited_ordered') }}</th></tr></thead>
                    <tbody>@foreach ($referrals['rows'] as $r)<tr><td>{{ $r['name'] }}<br><small dir="ltr">{{ $r['phone'] }}</small></td><td>{{ $r['invited'] }}</td><td>{{ $r['ordered'] }}</td></tr>@endforeach</tbody>
                </table>
            @endif
        </x-filament::section>
    </div>
</x-filament-panels::page>
