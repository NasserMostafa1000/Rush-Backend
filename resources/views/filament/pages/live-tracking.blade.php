<x-filament-panels::page>
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" crossorigin="">
    <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" crossorigin=""></script>

    @php
        $t = [
            'phone' => __('admin.fields.phone'),
            'email' => __('admin.fields.email'),
            'vehicle' => __('admin.live.vehicle'),
            'online' => __('admin.live.online'),
            'offline' => __('admin.live.offline'),
            'last_seen' => __('admin.live.last_seen'),
            'orders' => __('admin.live.orders'),
            'no_orders' => __('admin.live.no_orders'),
            'current' => __('admin.live.current'),
            'queued' => __('admin.live.queued'),
            'customer' => __('admin.live.customer'),
            'payment' => __('admin.fields.payment_method'),
            'payer' => __('admin.fields.payer'),
            'total' => __('admin.fields.total'),
            'cash' => __('admin.live.cash'),
            'goods' => __('admin.live.goods'),
            'pickup' => __('admin.live.pickup'),
            'dropoff' => __('admin.live.dropoff'),
            'sender' => __('admin.live.sender'),
            'receiver' => __('admin.live.receiver'),
            'package' => __('admin.live.package'),
            'notes' => __('admin.live.notes'),
            'delivered' => __('admin.live.delivered'),
            'open_order' => __('admin.live.open_order'),
            'notify' => __('admin.live.notify'),
            'notify_title' => __('admin.live.notify_title'),
            'notify_body' => __('admin.live.notify_body'),
            'send' => __('admin.live.send'),
            'km_left' => __('admin.live.km_left'),
            'pick_driver' => __('admin.live.pick_driver'),
            'updated' => __('admin.live.updated'),
            'drivers' => __('admin.live.drivers'),
        ];
    @endphp

    <div x-data="liveTracking(@js($t))" x-init="init()" class="grid gap-4 lg:grid-cols-3">
        <div class="lg:col-span-2 rounded-xl overflow-hidden border border-gray-200 dark:border-gray-700">
            <div wire:ignore x-ref="map" style="height: 70vh; min-height: 420px;"></div>
        </div>

        <div class="rounded-xl border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-900 p-4 overflow-y-auto" style="max-height: 70vh;">
            <div class="flex items-center justify-between text-xs text-gray-500 mb-3">
                <span x-text="t.drivers + ': ' + drivers.length"></span>
                <span x-text="t.updated + ' ' + at"></span>
            </div>

            <template x-if="!selected">
                <div>
                    <p class="text-sm text-gray-500 mb-3" x-text="t.pick_driver"></p>
                    <template x-for="d in drivers" :key="d.id">
                        <button type="button" @click="select(d.id)" class="w-full text-start flex items-center gap-2 p-2 rounded-lg hover:bg-gray-50 dark:hover:bg-gray-800">
                            <span x-text="d.vehicle === 'car' ? '🚗' : '🏍️'"></span>
                            <span class="font-medium" x-text="d.name"></span>
                            <span class="ms-auto text-xs" :class="d.online ? 'text-success-600' : 'text-gray-400'" x-text="d.orders.length + ' ' + t.orders"></span>
                        </button>
                    </template>
                </div>
            </template>

            <template x-if="selected">
                <div class="space-y-3 text-sm">
                    <button type="button" class="text-xs text-primary-600" @click="selectedId = null">←</button>
                    <div>
                        <div class="text-lg font-bold" x-text="selected.name"></div>
                        <div :class="selected.online ? 'text-success-600' : 'text-gray-500'" x-text="(selected.online ? t.online : t.offline) + (selected.last_seen ? ' · ' + t.last_seen + ' ' + selected.last_seen : '')"></div>
                    </div>
                    <div class="grid gap-1">
                        <div><span class="text-gray-500" x-text="t.phone + ': '"></span><a class="text-primary-600" :href="'tel:+' + selected.phone" x-text="selected.phone"></a></div>
                        <div><span class="text-gray-500" x-text="t.email + ': '"></span><a class="text-primary-600" :href="'mailto:' + selected.email" x-text="selected.email"></a></div>
                        <div><span class="text-gray-500" x-text="t.vehicle + ': '"></span><span x-text="selected.vehicle_label + (selected.vehicle_text ? ' · ' + selected.vehicle_text : '')"></span></div>
                        <div x-show="selected.route && selected.route.km"><span class="text-gray-500" x-text="t.km_left + ': '"></span><span x-text="selected.route ? selected.route.km + ' km' : ''"></span></div>
                    </div>

                    <details class="rounded-lg border border-gray-200 dark:border-gray-700 p-2">
                        <summary class="cursor-pointer font-medium" x-text="t.notify"></summary>
                        <div class="mt-2 space-y-2">
                            <input type="text" x-model="msgTitle" :placeholder="t.notify_title" class="w-full rounded-lg border-gray-300 dark:bg-gray-800 text-sm">
                            <textarea x-model="msgBody" :placeholder="t.notify_body" rows="2" class="w-full rounded-lg border-gray-300 dark:bg-gray-800 text-sm"></textarea>
                            <x-filament::button size="sm" x-on:click="$wire.notifyDriver(selected.id, msgTitle, msgBody).then(() => { msgTitle = ''; msgBody = ''; })" x-text="t.send"></x-filament::button>
                        </div>
                    </details>

                    <div class="font-semibold" x-text="t.orders + ' (' + selected.orders.length + ')'"></div>
                    <p x-show="!selected.orders.length" class="text-gray-500" x-text="t.no_orders"></p>
                    <template x-for="o in selected.orders" :key="o.id">
                        <div class="rounded-lg border p-3 space-y-1" :class="o.current ? 'border-success-500' : 'border-gray-200 dark:border-gray-700'">
                            <div class="flex items-center justify-between">
                                <a :href="o.url" class="font-bold text-primary-600" x-text="o.id"></a>
                                <span class="text-xs rounded-full px-2 py-0.5" :class="o.current ? 'bg-success-100 text-success-700' : 'bg-gray-100 text-gray-600'" x-text="(o.current ? t.current : t.queued) + ' · ' + o.status"></span>
                            </div>
                            <div><span class="text-gray-500" x-text="t.customer + ': '"></span><span x-text="o.customer"></span></div>
                            <div><span class="text-gray-500" x-text="t.payment + ': '"></span><span x-text="o.payment + ' · ' + t.payer + ': ' + o.payer"></span></div>
                            <div><span class="text-gray-500" x-text="t.total + ': '"></span><span x-text="o.total"></span></div>
                            <div x-show="o.cash"><span class="text-gray-500" x-text="t.cash + ': '"></span><span class="font-semibold" x-text="o.cash"></span></div>
                            <div x-show="o.goods"><span class="text-gray-500" x-text="t.goods + ': '"></span><span class="font-semibold" x-text="o.goods"></span></div>
                            <template x-for="(s, i) in o.stops" :key="i">
                                <div class="mt-2 rounded-md bg-gray-50 dark:bg-gray-800 p-2 space-y-0.5">
                                    <div><span class="text-gray-500" x-text="t.pickup + ': '"></span><span x-text="s.pickup"></span></div>
                                    <div><span class="text-gray-500" x-text="t.sender + ': '"></span><span x-text="s.sender"></span></div>
                                    <div><span class="text-gray-500" x-text="t.dropoff + ': '"></span><span x-text="s.dropoff"></span></div>
                                    <div><span class="text-gray-500" x-text="t.receiver + ': '"></span><span x-text="s.receiver"></span></div>
                                    <div><span class="text-gray-500" x-text="t.package + ': '"></span><span x-text="s.package"></span></div>
                                    <div x-show="s.collect"><span class="text-gray-500" x-text="t.goods + ': '"></span><span x-text="s.collect"></span></div>
                                    <div x-show="s.pickup_notes || s.dropoff_notes"><span class="text-gray-500" x-text="t.notes + ': '"></span><span x-text="[s.pickup_notes, s.dropoff_notes].filter(Boolean).join(' · ')"></span></div>
                                    <div x-show="s.delivered" class="text-success-600" x-text="'✓ ' + t.delivered"></div>
                                </div>
                            </template>
                            <a :href="o.url" class="inline-block mt-1 text-xs text-primary-600" x-text="t.open_order + ' →'"></a>
                        </div>
                    </template>
                </div>
            </template>
        </div>
    </div>

    <script>
        function liveTracking(t) {
            return {
                t, drivers: [], at: '', selectedId: null, msgTitle: '', msgBody: '',
                map: null, layers: {},
                get selected() { return this.drivers.find(d => d.id === this.selectedId) || null; },
                init() {
                    const boot = () => {
                        if (!window.L) { return setTimeout(boot, 200); }
                        this.map = L.map(this.$refs.map).setView([25.2048, 55.2708], 11);
                        L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
                            maxZoom: 19, attribution: '&copy; OpenStreetMap',
                        }).addTo(this.map);
                        this.refresh(true);
                        setInterval(() => this.refresh(false), 15000);
                    };
                    boot();
                },
                async refresh(fit) {
                    const data = await this.$wire.snapshot();
                    this.drivers = data.drivers; this.at = data.at;
                    this.draw(fit);
                },
                select(id) {
                    this.selectedId = id;
                    const d = this.selected;
                    if (d) { this.map.setView([d.lat, d.lng], 14); }
                    this.draw(false);
                },
                decode(str) {
                    let i = 0, lat = 0, lng = 0, out = [];
                    while (i < str.length) {
                        for (const k of [0, 1]) {
                            let b, s = 0, r = 0;
                            do { b = str.charCodeAt(i++) - 63; r |= (b & 31) << s; s += 5; } while (b >= 32);
                            const v = (r & 1) ? ~(r >> 1) : (r >> 1);
                            if (k === 0) lat += v; else lng += v;
                        }
                        out.push([lat / 1e5, lng / 1e5]);
                    }
                    return out;
                },
                draw(fit) {
                    Object.values(this.layers).forEach(l => this.map.removeLayer(l));
                    this.layers = {};
                    const bounds = [];
                    for (const d of this.drivers) {
                        const group = L.layerGroup();
                        const sel = d.id === this.selectedId;
                        const icon = L.divIcon({
                            className: '',
                            html: `<div style="font-size:${sel ? 30 : 24}px;filter:drop-shadow(0 1px 2px rgba(0,0,0,.4));opacity:${d.online || d.orders.length ? 1 : .5}">${d.vehicle === 'car' ? '🚗' : '🏍️'}</div>`,
                            iconSize: [30, 30], iconAnchor: [15, 15],
                        });
                        L.marker([d.lat, d.lng], { icon }).on('click', () => this.select(d.id))
                            .bindTooltip(d.name, { direction: 'top' }).addTo(group);
                        bounds.push([d.lat, d.lng]);
                        if (d.route) {
                            const path = d.route.polyline ? this.decode(d.route.polyline) : d.route.points;
                            L.polyline(path, { color: sel ? '#245501' : '#65A30D', weight: sel ? 6 : 4, opacity: sel ? .95 : .7, dashArray: d.route.polyline ? null : '6 8' }).addTo(group);
                        }
                        d.orders.forEach(o => o.stops.forEach(s => {
                            if (!o.picked_up) {
                                L.circleMarker([s.pickup_lat, s.pickup_lng], { radius: 6, color: '#245501', fillColor: '#fff', fillOpacity: 1, weight: 3, opacity: o.current ? 1 : .4 })
                                    .bindTooltip(this.t.pickup + ' · ' + o.id).on('click', () => this.select(d.id)).addTo(group);
                            }
                            if (!s.delivered) {
                                L.circleMarker([s.dropoff_lat, s.dropoff_lng], { radius: 6, color: '#fff', fillColor: '#84CC16', fillOpacity: 1, weight: 2, opacity: o.current ? 1 : .4 })
                                    .bindTooltip(this.t.dropoff + ' · ' + o.id).on('click', () => this.select(d.id)).addTo(group);
                            }
                        }));
                        group.addTo(this.map);
                        this.layers[d.id] = group;
                    }
                    if (fit && bounds.length) { this.map.fitBounds(bounds, { padding: [40, 40], maxZoom: 14 }); }
                },
            };
        }
    </script>
</x-filament-panels::page>
