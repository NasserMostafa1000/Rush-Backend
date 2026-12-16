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
            'fullscreen' => __('admin.live.fullscreen'),
            'exit_full' => __('admin.live.exit_full'),
            'delivered_count' => __('admin.live.delivered_count'),
            'rating' => __('admin.live.rating'),
            'area' => __('admin.live.area'),
            'open_profile' => __('admin.live.open_profile'),
        ];
    @endphp

    <div x-data="liveTracking(@js($t))" x-ref="wrap"
         class="rounded-xl border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-900"
         :style="full
            ? 'position:fixed;inset:0;z-index:9999;border-radius:0;'
            : 'position:relative;overflow:hidden;height:calc(100vh - 11rem);min-height:560px;'">
        <div wire:ignore x-ref="map" style="position:absolute;inset:0;z-index:0;"></div>

        <div style="position:absolute;top:12px;inset-inline-start:56px;z-index:1000;display:flex;gap:12px;align-items:center;padding:6px 12px;border-radius:10px;background:rgba(255,255,255,.95);box-shadow:0 1px 4px rgba(0,0,0,.2);font-size:13px;color:#111;">
            <span x-text="'🚗 ' + drivers.filter(d => d.vehicle === 'car').length"></span>
            <span x-text="'🏍️ ' + drivers.filter(d => d.vehicle !== 'car').length"></span>
            <span style="color:#6b7280" x-text="t.updated + ' ' + at"></span>
        </div>

        <button type="button" @click="toggleFull()"
                style="position:absolute;top:12px;inset-inline-end:12px;z-index:1000;padding:8px 12px;border-radius:10px;background:#fff;box-shadow:0 1px 4px rgba(0,0,0,.25);font-size:14px;font-weight:600;color:#111;"
                x-text="full ? '✕ ' + t.exit_full : '⛶ ' + t.fullscreen"></button>

        <div class="bg-white dark:bg-gray-900"
             style="position:absolute;top:60px;bottom:12px;inset-inline-end:12px;z-index:1000;width:360px;max-width:88%;border-radius:14px;box-shadow:0 4px 18px rgba(0,0,0,.22);padding:16px;overflow-y:auto;">
            <div class="flex items-center justify-between text-xs text-gray-500" style="margin-bottom:12px">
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
                            <span class="ms-auto text-xs" :style="d.online ? 'color:#16a34a' : 'color:#9ca3af'" x-text="d.orders.length + ' ' + t.orders"></span>
                        </button>
                    </template>
                </div>
            </template>

            <template x-if="selected">
                <div class="text-sm" style="display:flex;flex-direction:column;gap:12px">
                    <button type="button" class="text-xs text-primary-600" @click="unselect()">←</button>
                    <div>
                        <div class="text-lg font-bold" x-text="selected.name"></div>
                        <div :style="selected.online ? 'color:#16a34a' : 'color:#6b7280'" x-text="(selected.online ? t.online : t.offline) + (selected.last_seen ? ' · ' + t.last_seen + ' ' + selected.last_seen : '')"></div>
                    </div>
                    <div class="grid gap-1">
                        <div><span class="text-gray-500" x-text="t.phone + ': '"></span><a class="text-primary-600" :href="'tel:+' + selected.phone" x-text="selected.phone"></a></div>
                        <div><span class="text-gray-500" x-text="t.email + ': '"></span><a class="text-primary-600" :href="'mailto:' + selected.email" x-text="selected.email"></a></div>
                        <div><span class="text-gray-500" x-text="t.vehicle + ': '"></span><span x-text="selected.vehicle_label + (selected.vehicle_text ? ' · ' + selected.vehicle_text : '')"></span></div>
                        <div><span class="text-gray-500" x-text="t.delivered_count + ': '"></span><span x-text="selected.delivered"></span></div>
                        <div x-show="selected.rating"><span class="text-gray-500" x-text="t.rating + ': '"></span><span x-text="selected.rating"></span></div>
                        <div x-show="selected.area"><span class="text-gray-500" x-text="t.area + ': '"></span><span x-text="selected.area"></span></div>
                        <a :href="selected.profile_url" class="text-primary-600 font-medium" x-text="t.open_profile + ' →'"></a>
                        <div x-show="selected.route && selected.route.km"><span class="text-gray-500" x-text="t.km_left + ': '"></span><span x-text="selected.route ? selected.route.km + ' km' : ''"></span></div>
                    </div>

                    <details class="rounded-lg border border-gray-200 dark:border-gray-700 p-2">
                        <summary class="cursor-pointer font-medium" x-text="t.notify"></summary>
                        <div class="mt-2" style="display:flex;flex-direction:column;gap:8px">
                            <input type="text" x-model="msgTitle" :placeholder="t.notify_title" class="w-full rounded-lg border-gray-300 dark:bg-gray-800 text-sm">
                            <textarea x-model="msgBody" :placeholder="t.notify_body" rows="2" class="w-full rounded-lg border-gray-300 dark:bg-gray-800 text-sm"></textarea>
                            <x-filament::button size="sm" x-on:click="$wire.notifyDriver(selected.id, msgTitle, msgBody).then(() => { msgTitle = ''; msgBody = ''; })" x-text="t.send"></x-filament::button>
                        </div>
                    </details>

                    <div class="font-semibold" x-text="t.orders + ' (' + selected.orders.length + ')'"></div>
                    <p x-show="!selected.orders.length" class="text-gray-500" x-text="t.no_orders"></p>
                    <template x-for="o in selected.orders" :key="o.id">
                        <div class="rounded-lg border p-3 border-gray-200 dark:border-gray-700" style="display:flex;flex-direction:column;gap:4px" :style="o.current ? 'border-color:#16a34a;border-width:2px' : ''">
                            <div class="flex items-center justify-between">
                                <a :href="o.url" class="font-bold text-primary-600" x-text="o.id"></a>
                                <span class="text-xs rounded-full px-2 py-0.5" :style="o.current ? 'background:#dcfce7;color:#15803d' : 'background:#f3f4f6;color:#4b5563'" x-text="(o.current ? t.current : t.queued) + ' · ' + o.status"></span>
                            </div>
                            <div><span class="text-gray-500" x-text="t.customer + ': '"></span><span x-text="o.customer"></span></div>
                            <div><span class="text-gray-500" x-text="t.payment + ': '"></span><span x-text="o.payment + ' · ' + t.payer + ': ' + o.payer"></span></div>
                            <div><span class="text-gray-500" x-text="t.total + ': '"></span><span x-text="o.total"></span></div>
                            <div x-show="o.cash"><span class="text-gray-500" x-text="t.cash + ': '"></span><span class="font-semibold" x-text="o.cash"></span></div>
                            <div x-show="o.goods"><span class="text-gray-500" x-text="t.goods + ': '"></span><span class="font-semibold" x-text="o.goods"></span></div>
                            <template x-for="(s, i) in o.stops" :key="i">
                                <div class="mt-2 rounded-md bg-gray-50 dark:bg-gray-800 p-2" style="display:flex;flex-direction:column;gap:2px">
                                    <div><span class="text-gray-500" x-text="t.pickup + ': '"></span><span x-text="s.pickup"></span></div>
                                    <div><span class="text-gray-500" x-text="t.sender + ': '"></span><span x-text="s.sender"></span></div>
                                    <div><span class="text-gray-500" x-text="t.dropoff + ': '"></span><span x-text="s.dropoff"></span></div>
                                    <div><span class="text-gray-500" x-text="t.receiver + ': '"></span><span x-text="s.receiver"></span></div>
                                    <div><span class="text-gray-500" x-text="t.package + ': '"></span><span x-text="s.package"></span></div>
                                    <div x-show="s.collect"><span class="text-gray-500" x-text="t.goods + ': '"></span><span x-text="s.collect"></span></div>
                                    <div x-show="s.pickup_notes || s.dropoff_notes"><span class="text-gray-500" x-text="t.notes + ': '"></span><span x-text="[s.pickup_notes, s.dropoff_notes].filter(Boolean).join(' · ')"></span></div>
                                    <div x-show="s.delivered" style="color:#16a34a" x-text="'✓ ' + t.delivered"></div>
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
            // Map + markers live outside Alpine's reactivity (Leaflet objects must not be proxied).
            let map = null, markers = {}, lines = {}, stops = null, road = null, timer = null;
            const UAE = [[22.4, 51.4], [26.3, 56.6]];
            return {
                t, drivers: [], at: '', selectedId: null, msgTitle: '', msgBody: '', full: false,
                get selected() { return this.drivers.find(d => d.id === this.selectedId) || null; },
                init() {
                    const boot = () => {
                        if (!window.L) { return setTimeout(boot, 200); }
                        if (this.$refs.map._leaflet_id) { return; }
                        map = L.map(this.$refs.map, { maxBounds: UAE, maxBoundsViscosity: 1, minZoom: 7, zoomControl: true })
                            .fitBounds([[24.2, 54.2], [25.6, 56.4]]);
                        L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
                            maxZoom: 19, attribution: '&copy; OpenStreetMap',
                        }).addTo(map);
                        stops = L.layerGroup().addTo(map);
                        this.refresh();
                        timer = setInterval(() => this.refresh(), 5000);
                    };
                    boot();
                    document.addEventListener('fullscreenchange', () => {
                        if (!document.fullscreenElement) { this.full = false; }
                        setTimeout(() => map && map.invalidateSize(), 200);
                    });
                    document.addEventListener('livewire:navigating', () => clearInterval(timer), { once: true });
                },
                destroy() { clearInterval(timer); },
                toggleFull() {
                    if (this.full) {
                        this.full = false;
                        if (document.fullscreenElement) { document.exitFullscreen(); }
                    } else {
                        this.full = true;
                        const el = document.documentElement;
                        if (el.requestFullscreen) { el.requestFullscreen().catch(() => {}); }
                    }
                    setTimeout(() => map && map.invalidateSize(), 200);
                },
                async refresh() {
                    const data = await this.$wire.snapshot();
                    this.drivers = data.drivers; this.at = data.at;
                    this.draw();
                },
                async select(id) {
                    this.selectedId = id;
                    const d = this.selected;
                    if (d) { map.setView([d.lat, d.lng], Math.max(map.getZoom(), 14)); }
                    this.draw();
                    if (road) { map.removeLayer(road); road = null; }
                    const r = await this.$wire.roadFor(id);
                    if (r && this.selectedId === id) {
                        const path = r.polyline ? this.decode(r.polyline) : r.points;
                        road = L.polyline(path, { color: '#245501', weight: 6, opacity: .95 }).addTo(map);
                        if (d) { d.route = r; }
                    }
                },
                unselect() {
                    this.selectedId = null;
                    if (road) { map.removeLayer(road); road = null; }
                    this.draw();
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
                icon(d, sel) {
                    const car = d.vehicle === 'car';
                    const size = sel ? 40 : 32;
                    return L.divIcon({
                        className: '',
                        html: `<div style="width:${size}px;height:${size}px;border-radius:50%;background:${car ? '#1d4ed8' : '#245501'};border:3px solid #fff;box-shadow:0 2px 6px rgba(0,0,0,.35);display:flex;align-items:center;justify-content:center;font-size:${sel ? 20 : 16}px;opacity:${d.online || d.orders.length ? 1 : .55}">${car ? '🚗' : '🏍️'}</div>`,
                        iconSize: [size, size], iconAnchor: [size / 2, size / 2],
                    });
                },
                glide(m, to) {
                    const from = m.getLatLng();
                    if (from.distanceTo(to) < 1 || from.distanceTo(to) > 3000) { m.setLatLng(to); return; }
                    const t0 = performance.now(), dur = 4500;
                    const step = (now) => {
                        const k = Math.min(1, (now - t0) / dur);
                        m.setLatLng([from.lat + (to[0] - from.lat) * k, from.lng + (to[1] - from.lng) * k]);
                        if (k < 1) requestAnimationFrame(step);
                    };
                    requestAnimationFrame(step);
                },
                draw() {
                    const seen = new Set();
                    for (const d of this.drivers) {
                        seen.add(d.id);
                        const sel = d.id === this.selectedId;
                        const key = d.vehicle + (sel ? ':s' : '') + (d.online || d.orders.length ? ':on' : ':off');
                        let m = markers[d.id];
                        if (!m) {
                            m = L.marker([d.lat, d.lng], { icon: this.icon(d, sel) })
                                .on('click', () => this.select(d.id))
                                .bindTooltip(d.name, { direction: 'top', offset: [0, -14] })
                                .addTo(map);
                            m._k = key; markers[d.id] = m;
                        } else {
                            if (m._k !== key) { m.setIcon(this.icon(d, sel)); m._k = key; }
                            this.glide(m, [d.lat, d.lng]);
                        }
                        m.setZIndexOffset(sel ? 1000 : 0);
                        // Thin straight guide to the next stop for everyone; the selected one gets the real road.
                        const next = this.nextStop(d);
                        if (next && !sel) {
                            if (!lines[d.id]) { lines[d.id] = L.polyline([[d.lat, d.lng], next], { color: '#65A30D', weight: 2, opacity: .55, dashArray: '4 6', interactive: false }).addTo(map); }
                            else { lines[d.id].setLatLngs([[d.lat, d.lng], next]); }
                        } else if (lines[d.id]) { map.removeLayer(lines[d.id]); delete lines[d.id]; }
                    }
                    for (const id of Object.keys(markers)) {
                        if (!seen.has(+id)) { map.removeLayer(markers[id]); delete markers[id]; if (lines[id]) { map.removeLayer(lines[id]); delete lines[id]; } }
                    }
                    // Pickup / drop-off pins only for the selected driver, to keep the map readable.
                    stops.clearLayers();
                    const s = this.selected;
                    if (s) {
                        s.orders.forEach(o => o.stops.forEach(st => {
                            if (!o.picked_up) {
                                L.circleMarker([st.pickup_lat, st.pickup_lng], { radius: 7, color: '#245501', fillColor: '#fff', fillOpacity: 1, weight: 3, opacity: o.current ? 1 : .45 })
                                    .bindTooltip(this.t.pickup + ' · ' + o.id).addTo(stops);
                            }
                            if (!st.delivered) {
                                L.circleMarker([st.dropoff_lat, st.dropoff_lng], { radius: 7, color: '#fff', fillColor: '#84CC16', fillOpacity: 1, weight: 2, opacity: o.current ? 1 : .45 })
                                    .bindTooltip(this.t.dropoff + ' · ' + o.id).addTo(stops);
                            }
                        }));
                    }
                },
                nextStop(d) {
                    const o = d.orders[0];
                    if (!o) return null;
                    for (const st of o.stops) {
                        if (!o.picked_up) return [st.pickup_lat, st.pickup_lng];
                        if (!st.delivered) return [st.dropoff_lat, st.dropoff_lng];
                    }
                    return null;
                },
            };
        }
    </script>
</x-filament-panels::page>
