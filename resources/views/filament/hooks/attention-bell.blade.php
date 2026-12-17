{{-- Bell with live counts of items waiting for an admin; also badges the sidebar. --}}
@php($items = \App\Filament\Support\AdminAttention::items())
<div x-data="{ open: false }" class="ra-attn" style="position:relative;margin-inline-end:8px">
    <button type="button" @click="open = !open" class="ra-attn-btn"
        style="position:relative;display:flex;align-items:center;justify-content:center;width:38px;height:38px;border-radius:999px;border:1px solid #E4E4E7;background:#fff;cursor:pointer"
        aria-label="{{ __('admin.attention.title') }}">
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#3F3F46" stroke-width="1.8"><path d="M15 17h5l-1.4-1.4A2 2 0 0 1 18 14.2V11a6 6 0 1 0-12 0v3.2a2 2 0 0 1-.6 1.4L4 17h5m6 0v1a3 3 0 1 1-6 0v-1m6 0H9"/></svg>
        <span id="ra-attn-count" data-total="{{ collect($items)->sum('count') }}"
            style="position:absolute;top:-4px;inset-inline-end:-4px;min-width:18px;height:18px;padding:0 5px;border-radius:999px;background:#DC2626;color:#fff;font-size:11px;font-weight:700;line-height:18px;text-align:center;{{ collect($items)->sum('count') ? '' : 'display:none' }}">{{ collect($items)->sum('count') }}</span>
    </button>
    <div x-show="open" x-cloak @click.outside="open = false"
        style="position:absolute;top:46px;inset-inline-end:0;width:280px;background:#fff;border:1px solid #E4E4E7;border-radius:14px;box-shadow:0 10px 30px rgba(0,0,0,.12);z-index:50;padding:8px">
        <div style="font-weight:700;padding:6px 8px 8px">{{ __('admin.attention.title') }}</div>
        <div id="ra-attn-list">
            @foreach ($items as $it)
                <a href="{{ url($it['path']) }}" data-key="{{ $it['key'] }}" class="ra-attn-row"
                    style="display:{{ $it['count'] ? 'flex' : 'none' }};justify-content:space-between;align-items:center;padding:8px;border-radius:10px;color:#18181B;text-decoration:none">
                    <span>{{ $it['label'] }}</span>
                    <span class="ra-attn-n" style="background:#FEE2E2;color:#B91C1C;border-radius:999px;padding:1px 8px;font-size:12px;font-weight:700">{{ $it['count'] }}</span>
                </a>
            @endforeach
            <div id="ra-attn-none" style="padding:8px;color:#71717A;display:{{ collect($items)->sum('count') ? 'none' : 'block' }}">{{ __('admin.attention.none') }}</div>
        </div>
    </div>
</div>
<script>
(function () {
    if (window.__raAttn) return;
    window.__raAttn = true;
    const url = @json(route('admin.attention'));
    let last = @json(collect($items)->mapWithKeys(fn ($i) => [$i['path'] => $i['count']]));

    function badge(path, n) {
        document.querySelectorAll('a.fi-sidebar-item-button, .fi-sidebar-item a').forEach(function (a) {
            let href = a.getAttribute('href') || '';
            try { href = new URL(href, location.origin).pathname; } catch (e) {}
            if (href !== path) return;
            let b = a.querySelector('.ra-nav-badge');
            if (!b) {
                b = document.createElement('span');
                b.className = 'ra-nav-badge';
                b.style.cssText = 'margin-inline-start:auto;min-width:20px;height:20px;padding:0 6px;border-radius:999px;background:#DC2626;color:#fff;font-size:11px;font-weight:700;line-height:20px;text-align:center';
                a.appendChild(b);
            }
            b.textContent = n;
            b.style.display = n > 0 ? 'inline-block' : 'none';
        });
    }

    function paint(items) {
        let total = 0;
        items.forEach(function (it) {
            total += it.count;
            badge(it.path, it.count);
            const row = document.querySelector('.ra-attn-row[data-key="' + it.key + '"]');
            if (row) {
                row.style.display = it.count > 0 ? 'flex' : 'none';
                row.querySelector('.ra-attn-n').textContent = it.count;
            }
        });
        const c = document.getElementById('ra-attn-count');
        if (c) { c.textContent = total; c.style.display = total > 0 ? 'block' : 'none'; }
        const none = document.getElementById('ra-attn-none');
        if (none) none.style.display = total > 0 ? 'none' : 'block';
        document.title = document.title.replace(/^\(\d+\) /, '');
        if (total > 0) document.title = '(' + total + ') ' + document.title;
    }

    async function refresh() {
        try {
            const r = await fetch(url, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' });
            if (!r.ok) return;
            const data = await r.json();
            paint(data.items || []);
        } catch (e) {}
    }

    document.addEventListener('livewire:navigated', refresh);
    document.addEventListener('DOMContentLoaded', refresh);
    setInterval(refresh, 15000);
    setTimeout(refresh, 300);
})();
</script>
