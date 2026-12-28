{{-- RTS Heatmap: numbers from ProvinceRts, shapes from public/data/ph-provinces.json.
     The data sits in <main> so a soft refresh brings new numbers; the script below
     re-draws on page:refreshed. --}}
<script type="application/json" id="rtsHeatData" data-shapes="{{ asset('data/ph-provinces.json') }}?v={{ @filemtime(public_path('data/ph-provinces.json')) }}">@json($heat)</script>
<div id="rtsHeat">
    @if($heat['unchecked'])
    <p class="mb-4 rounded-lg border border-amber-300 bg-amber-50 dark:bg-amber-950/40 dark:border-amber-800 px-4 py-3 text-sm text-amber-900 dark:text-amber-200">Still filling in provinces for past orders: {{ number_format($heat['unchecked']) }} finished orders to go. The map gets more complete on its own.</p>
    @endif
    <div class="flex flex-wrap items-center gap-3 mb-4">
        <div class="rh-seg" id="rhView" role="group" aria-label="Color the map by">
            <button type="button" data-v="rts">RTS</button>
            <button type="button" data-v="del">Delivered</button>
        </div>
        <div class="rh-seg" id="rhIsland" role="group" aria-label="Zoom to">
            @foreach(['' => 'All', 'Luzon' => 'Luzon', 'Visayas' => 'Visayas', 'Mindanao' => 'Mindanao'] as $key => $label)
            <button type="button" data-k="{{ $key }}">{{ $label }}</button>
            @endforeach
        </div>
        <select id="rhProduct" aria-label="Product">
            <option value="">All products</option>
            @foreach($heat['products'] as $p)
            <option value="{{ $p['id'] }}" data-product-name data-product-real="{{ $p['name'] }}" data-product-index="{{ $loop->iteration }}">{{ $p['name'] }}</option>
            @endforeach
        </select>
    </div>
    <div class="rh-grid">
        <section class="rh-card">
            <div class="rh-play">
                <button type="button" id="rhPlay">Play</button>
                <button type="button" id="rhWhole" aria-pressed="false">Whole period</button>
                <input type="range" id="rhStep" min="0" aria-label="Four weeks ending">
            </div>
            <p id="rhWhen"></p>
            <p class="rh-mute" id="rhOpen"></p>
            <svg id="rhMap" viewBox="0 0 600 1005" role="group" aria-label="Philippine provinces"></svg>
            <div class="rh-key" id="rhKey"></div>
            <p class="rh-mute" style="margin-top:10px">RTS % = returned ÷ (returned + delivered), in pesos, by the date ordered. Delivered % is the rest. Grey: under 20 finished orders, too few to judge.</p>
            <p class="rh-mute" id="rhNone"></p>
        </section>
        <div class="rh-side">
            <section class="rh-card">
                <h2 id="rhName"></h2>
                <div class="rh-rates">
                    <div><p class="rh-mute">RTS %</p><div class="rh-big" id="rhRate"></div></div>
                    <div><p class="rh-mute">Delivered %</p><div class="rh-big" id="rhDelRate"></div></div>
                </div>
                <p class="rh-mute" id="rhNote"></p>
                <dl>
                    <div><dt>Finished orders</dt><dd id="rhOrders"></dd></div><div><dt>Returned</dt><dd id="rhReturned"></dd></div><div><dt>Delivered</dt><dd id="rhDelivered"></dd></div>
                    <div><dt>Upsell finished</dt><dd id="rhPesoAll"></dd></div><div><dt>Upsell returned</dt><dd id="rhPeso"></dd></div><div><dt>Upsell delivered</dt><dd id="rhPesoDel"></dd></div>
                </dl>
                <div class="rh-trend" id="rhTrend" role="img"></div>
                <p class="rh-mute" id="rhTrendNote"></p>
            </section>
            <section class="rh-card"><h2 id="rhListTitle"></h2><p class="rh-mute" id="rhEmpty">Not enough finished orders with a province yet.</p><div id="rhList"></div></section>
        </div>
    </div>
    <details class="rh-card" style="margin-top:16px"><summary>See all provinces as a table</summary>
        <div class="overflow-auto" style="max-height:420px"><table><thead><tr><th>Province</th><th>Finished orders</th><th>Returned</th><th>Delivered</th><th>Upsell returned</th><th>Upsell delivered</th><th>RTS %</th><th>Delivered %</th></tr></thead><tbody id="rhTable"></tbody></table></div>
    </details>
    <div id="rhTip" hidden></div>
</div>

@push('head')
<style>
#rtsHeat{--ink:#18181b;--card:#fff;--mute:#5b6472;--line:#e2e8f0;--b0:#fde8e6;--b1:#f9c4c0;--b2:#f19a96;--b3:#e0666a;--b4:#bd3444;--b5:#7f1230;--g0:#d6f0dd;--g1:#b2dfc0;--g2:#84c89b;--g3:#4fa974;--g4:#268253;--g5:#0c5233;--low:#dfe4ea;color:var(--ink)}
.dark #rtsHeat{--ink:#f1f5f9;--card:#0f172a;--mute:#9aa6b8;--line:#334155;--b0:#43262b;--b1:#6b2d35;--b2:#96353f;--b3:#c24650;--b4:#e56d72;--b5:#ffb3b0;--g0:#1f3a2b;--g1:#28563c;--g2:#2f7550;--g3:#3f9a69;--g4:#6bc48f;--g5:#b8efcc;--low:#2b3340}
#rtsHeat .rh-card{background:var(--card);border:1px solid var(--line);border-radius:12px;padding:20px;min-width:0}
#rtsHeat h2{font-size:15px;font-weight:700;margin-bottom:8px}#rtsHeat .rh-mute{color:var(--mute);font-size:13px}
#rtsHeat .rh-grid{display:grid;grid-template-columns:minmax(0,1.25fr) minmax(0,1fr);gap:16px}#rtsHeat .rh-side{display:flex;flex-direction:column;gap:16px;min-width:0}
#rtsHeat .rh-seg{display:flex;flex-wrap:wrap;background:var(--card);border:1px solid var(--line);border-radius:10px;padding:3px}
#rtsHeat button,#rtsHeat select,#rtsHeat summary{cursor:pointer;min-height:40px;font-size:14px;font-weight:500}
#rtsHeat .rh-seg button{padding:0 14px;border-radius:8px}#rtsHeat .rh-seg button[aria-pressed=true],#rhPlay{background:var(--color-yellow-500);color:var(--on-accent-500,#18181b);font-weight:600}
#rtsHeat select{background:var(--card);border:1px solid var(--line);border-radius:10px;padding:0 12px;max-width:100%}
#rtsHeat :focus-visible{outline:3px solid var(--color-yellow-500);outline-offset:2px}
#rtsHeat .rh-play{display:grid;grid-template-columns:auto auto minmax(0,1fr);gap:8px 12px;align-items:center;margin-bottom:10px}
#rhPlay{border-radius:10px;min-width:84px}#rhWhole{border:1px solid var(--line);border-radius:10px;padding:0 12px}#rhWhole[aria-pressed=true]{background:var(--ink);color:var(--card)}
#rhStep{width:100%;height:40px;accent-color:var(--color-yellow-500);cursor:pointer}#rhWhen{font-size:17px;font-weight:600}
#rhMap{display:block;width:100%;height:min(74vh,760px);min-height:440px;margin-top:8px}
#rhMap path{stroke:var(--card);stroke-width:.8;vector-effect:non-scaling-stroke;cursor:pointer;transition:fill .7s,opacity .3s}#rhMap path:hover{stroke:var(--ink);stroke-width:1.5}#rhMap path.on{stroke:var(--ink);stroke-width:2.5}
#rtsHeat .rh-key{display:grid;grid-template-columns:repeat(6,minmax(0,1fr));gap:2px;margin-top:12px}#rtsHeat .rh-key span{font-size:12px;color:var(--mute);border-top:9px solid var(--c);padding-top:4px}
#rtsHeat .rh-rates{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px;margin-bottom:4px}#rtsHeat .rh-big{font-size:46px;font-weight:700;line-height:1.05}#rtsHeat dl{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px;margin-top:14px}#rtsHeat dt{font-size:12px;color:var(--mute)}#rtsHeat dd{font-weight:600;font-size:16px}
#rtsHeat .rh-trend{display:flex;gap:4px;align-items:flex-end;margin:16px 0 6px}#rtsHeat .rh-trend div{flex:1;min-width:0;text-align:center;font-size:11px;line-height:1.5;white-space:nowrap;color:var(--mute)}#rtsHeat .rh-trend b{color:var(--ink);font-weight:600}#rtsHeat .rh-trend i{display:block;background:var(--line);border-radius:3px 3px 0 0;transition:height .3s}#rtsHeat .rh-trend .on i{background:var(--color-yellow-500)}
#rhList{position:relative;height:440px;overflow:hidden}
#rhList button{position:absolute;inset:0 0 auto;display:grid;grid-template-columns:minmax(0,9.5em) minmax(0,1fr) 3.8em;gap:10px;align-items:center;height:44px;padding:0 6px;text-align:left;border-radius:8px;transition:transform .7s,opacity .4s,visibility .4s}
#rhList button:hover,#rhList button.on{background:color-mix(in srgb,var(--line) 45%,transparent)}#rhList button.out{opacity:0;visibility:hidden}#rhList i{height:12px;border-radius:0 4px 4px 0;transition:width .7s,background .7s}#rhList b{text-align:right}
#rtsHeat table{width:100%;font-size:13px;font-variant-numeric:tabular-nums}#rtsHeat th,#rtsHeat td{padding:7px;border-bottom:1px solid var(--line);text-align:right}#rtsHeat th:first-child,#rtsHeat td:first-child{text-align:left}
#rhTip{position:fixed;z-index:60;pointer-events:none;background:var(--ink);color:var(--card);padding:6px 10px;border-radius:8px;font-size:13px;white-space:pre-line}
@media(max-width:900px){#rtsHeat .rh-grid{grid-template-columns:minmax(0,1fr)}#rhMap{height:auto;min-height:0;aspect-ratio:.68}}
@media(max-width:560px){#rhStep{grid-column:1/-1}#rtsHeat .rh-trend div:nth-child(even) span{visibility:hidden}}
@media(prefers-reduced-motion:reduce){#rtsHeat *{transition:none!important}}
</style>
@endpush

@push('scripts')
<script>
(() => {
    const $ = id => document.getElementById(id), SPAN = 4, SHOW = 10, LOW = 20;
    const VIEW = {'': '0 0 600 1005', Luzon: '0 15 470 805', Visayas: '262 505 285 242', Mindanao: '90 640 500 370'};
    const pc = v => v.toFixed(1) + '%', num = v => Math.round(v).toLocaleString('en-US'), peso = v => '₱' + num(v);
    // From the rounded RTS %, so the two always add up to exactly 100%.
    const delPc = v => pc(100 - +v.toFixed(1));
    // What the map, bars and list show. Delivered's steps mirror the RTS ones.
    const VIEWS = {
        rts: {name: 'RTS %', title: 'Highest return rate', ink: 'b', steps: [10, 15, 20, 25, 30], key: ['Under 10%', '10–15%', '15–20%', '20–25%', '25–30%', '30% up']},
        del: {name: 'Delivered %', title: 'Highest delivered rate', ink: 'g', steps: [70, 75, 80, 85, 90], key: ['Under 70%', '70–75%', '75–80%', '80–85%', '85–90%', '90% up']},
    };
    let shapes = null, timer = null, state = {view: 'rts', island: '', product: '', sel: null, step: null, whole: false, pick: null};

    async function boot() {
        const src = $('rtsHeatData');
        if (!src) return;
        clearInterval(timer); timer = null;
        try { shapes ??= (await (await fetch(src.dataset.shapes)).json()).provinces; }
        catch { $('rhWhen').textContent = 'The map could not load. Reload the page to try again.'; return; }
        start(JSON.parse(src.textContent));
    }

    function start(H) {
        const last = H.weeks - SPAN, s = state;
        s.step ??= last;
        // The date picker's range comes from the URL; a new one takes over from the slider.
        if (JSON.stringify(H.pick) !== JSON.stringify(s.pick)) { s.pick = H.pick; if (s.pick) s.whole = false; }
        // cells: [province, product, day, returned qty, delivered qty, returned ₱, delivered ₱]
        const byProvince = new Map();
        for (const c of H.cells) (byProvince.get(c[0]) ?? byProvince.set(c[0], []).get(c[0])).push(c);
        const total = (cells, a, b) => {
            const t = {r: 0, d: 0, rp: 0, dp: 0};
            for (const c of cells ?? []) if (c[2] >= a && c[2] < b && (s.product === '' || c[1] === +s.product)) { t.r += c[3]; t.d += c[4]; t.rp += c[5]; t.dp += c[6]; }
            return t;
        };
        const add = list => list.reduce((t, x) => ({r: t.r + x.r, d: t.d + x.d, rp: t.rp + x.rp, dp: t.dp + x.dp}), {r: 0, d: 0, rp: 0, dp: 0});
        const rate = t => t.rp + t.dp > 0 ? t.rp / (t.rp + t.dp) * 100 : 0;
        // The rate being shown; no finished orders is 0 in both views, never "100% delivered".
        const val = t => s.view === 'rts' ? rate(t) : t.rp + t.dp > 0 ? 100 - rate(t) : 0;
        const valPc = t => s.view === 'rts' ? pc(rate(t)) : t.rp + t.dp > 0 ? delPc(rate(t)) : pc(0);
        const calc = (a, b) => shapes.map((p, i) => { const t = total(byProvince.get(p.n), a, b); return {...t, i, n: p.n, g: p.g, o: t.r + t.d, rate: rate(t), low: t.r + t.d < LOW}; });
        const [y, m, d] = H.from.split('-').map(Number);
        const day = n => new Date(y, m - 1, d + n).toLocaleDateString('en-US', {month: 'short', day: 'numeric'});
        const dayNo = iso => { const [Y, M, D] = iso.split('-').map(Number); return Math.min(H.days - 1, Math.max(0, Math.round((Date.UTC(Y, M - 1, D) - Date.UTC(y, m - 1, d)) / 864e5))); };
        const step = k => [H.first + k * 7, H.first + (k + SPAN) * 7];
        const color = x => x.low ? 'var(--low)' : `var(--${VIEWS[s.view].ink}${VIEWS[s.view].steps.filter(b => val(x) >= b).length})`;

        $('rhMap').innerHTML = shapes.map((p, i) => `<path d="${p.d}" data-i="${i}" fill-rule="evenodd"/>`).join('');
        $('rhList').innerHTML = shapes.map((p, i) => `<button type="button" class="out" data-i="${i}"><span>${p.n}</span><i></i><b></b></button>`).join('');
        $('rhStep').max = last;
        $('rhProduct').value = s.product;
        if ($('rhProduct').selectedIndex < 0) $('rhProduct').value = s.product = '';
        const paths = [...$('rhMap').children], rows = [...$('rhList').children];
        let S, raf = 0, shown = null;

        // Count up to the new figures; the last frame is always the exact value.
        function count(t) {
            cancelAnimationFrame(raf);
            const from = shown ?? t, t0 = performance.now(), dur = !shown || matchMedia('(prefers-reduced-motion:reduce)').matches ? 0 : 650;
            const frame = now => {
                const k = dur ? Math.min(1, Math.max(0, (now - t0) / dur)) : 1, v = {};
                for (const key of ['r', 'd', 'rp', 'dp']) v[key] = k === 1 ? t[key] : from[key] + (t[key] - from[key]) * k;
                shown = v;
                $('rhRate').textContent = v.rp + v.dp > 0 ? pc(rate(v)) : '—';
                $('rhDelRate').textContent = v.rp + v.dp > 0 ? delPc(rate(v)) : '—';
                $('rhDelivered').textContent = num(v.d); $('rhPesoDel').textContent = peso(v.dp); $('rhPesoAll').textContent = peso(v.rp + v.dp);
                $('rhOrders').textContent = num(v.r + v.d); $('rhReturned').textContent = num(v.r); $('rhPeso').textContent = peso(v.rp);
                if (k < 1) raf = requestAnimationFrame(frame);
            };
            frame(t0);
        }

        function draw() {
            const [a, b] = s.pick ? [dayNo(s.pick[0]), dayNo(s.pick[1]) + 1] : s.whole ? [H.first, H.first + H.weeks * 7] : step(s.step);
            const V = VIEWS[s.view];
            S = calc(a, b);
            const inside = S.filter(x => !s.island || x.g === s.island), x = s.sel === null ? null : S[s.sel];
            const top = inside.filter(p => !p.low).sort((p, q) => val(q) - val(p) || p.i - q.i).slice(0, SHOW);
            $('rhMap').setAttribute('viewBox', VIEW[s.island]);
            paths.forEach((e, i) => { e.style.fill = color(S[i]); e.style.opacity = !s.island || S[i].g === s.island ? 1 : .25; e.classList.toggle('on', i === s.sel); });
            rows.forEach((e, i) => {
                const k = top.indexOf(S[i]);
                e.classList.toggle('out', k < 0); e.classList.toggle('on', i === s.sel);
                e.style.transform = `translateY(${(k < 0 ? SHOW : k) * 44}px)`;
                if (k >= 0) { e.children[1].style.width = (val(top[0]) ? val(S[i]) / val(top[0]) * 100 : 0) + '%'; e.children[1].style.background = color(S[i]); e.children[2].textContent = valPc(S[i]); }
            });
            $('rhKey').innerHTML = V.key.map((k, i) => `<span style="--c:var(--${V.ink}${i})">${k}</span>`).join('');
            $('rhListTitle').textContent = V.title;
            $('rhTrendNote').textContent = `${V.name} for the four weeks starting on each date`;
            $('rhMap').setAttribute('aria-label', `Philippine provinces shaded by ${V.name}`);
            $('rhEmpty').hidden = top.length > 0; $('rhList').hidden = !top.length;

            $('rhWhen').textContent = b - a === 1 ? day(a) : `${day(a)} to ${day(b - 1)}`;
            const all = H.all.slice(a, b).reduce((p, q) => p + q, 0), open = H.open.slice(a, b).reduce((p, q) => p + q, 0);
            $('rhOpen').textContent = all ? `${pc(open / all * 100)} of upsell orders from these dates are not finished yet, so rates can still change.` : 'No upsell orders on these dates.';
            const none = total(byProvince.get(''), a, b), known = add(S), missing = none.r + none.d, finished = missing + known.r + known.d;
            $('rhNone').textContent = missing ? `Not on the map: ${num(missing)} finished orders (${pc(missing / finished * 100)}) with no province in Pancake${H.unchecked ? ', or not checked yet' : ''}.` : '';

            $('rhName').textContent = x ? x.n : s.island || 'All provinces';
            $('rhNote').textContent = x ? (x.low ? 'Too few finished orders to judge this rate' : `All provinces on these dates: ${pc(rate(known))} RTS, ${delPc(rate(known))} delivered`) : 'Click a province on the map for its numbers';
            count(x ?? add(inside));
            const trend = [...Array(last + 1).keys()].map(k => x ? total(byProvince.get(x.n), ...step(k)) : add(calc(...step(k)).filter(p => !s.island || p.g === s.island))), max = Math.max(...trend.map(val), 1);
            $('rhTrend').innerHTML = trend.map((t, k) => `<div class="${!s.pick && !s.whole && k === s.step ? 'on' : ''}" title="${day(step(k)[0])} to ${day(step(k)[1] - 1)}: ${valPc(t)}"><b>${Math.round(val(t))}%</b><i style="height:${val(t) / max * 60}px"></i><span>${day(step(k)[0])}</span></div>`).join('');
            $('rhTrend').setAttribute('aria-label', `${V.name} by four-week step: ` + trend.map((t, k) => `from ${day(step(k)[0])} ${valPc(t)}`).join(', '));
            $('rhTable').innerHTML = inside.filter(p => p.o).sort((p, q) => val(q) - val(p)).map(p => `<tr><td>${p.n}</td><td>${num(p.o)}</td><td>${num(p.r)}</td><td>${num(p.d)}</td><td>${peso(p.rp)}</td><td>${peso(p.dp)}</td><td>${pc(p.rate)}${p.low ? ' (few)' : ''}</td><td>${delPc(p.rate)}</td></tr>`).join('');
            for (const e of $('rhView').children) e.setAttribute('aria-pressed', e.dataset.v === s.view);
            for (const e of $('rhIsland').children) e.setAttribute('aria-pressed', e.dataset.k === s.island);
            $('rhWhole').setAttribute('aria-pressed', s.whole); $('rhStep').value = s.step;
        }

        // Play, the slider and Whole period leave the picked dates, in the URL too.
        const unpick = () => { if (s.pick) { s.pick = null; history.replaceState(history.state, '', location.pathname); } };
        const stop = () => { clearInterval(timer); timer = null; if ($('rhPlay')) $('rhPlay').textContent = 'Play'; };
        $('rhPlay').onclick = () => {
            if (timer) return stop();
            unpick(); s.whole = false;
            if (s.step >= last) s.step = -1;
            const next = () => { if (!$('rhMap')) return stop(); s.step++; draw(); if (s.step >= last) stop(); };
            $('rhPlay').textContent = 'Pause'; timer = setInterval(next, 1300); next();
        };
        $('rhWhole').onclick = () => { stop(); s.whole = !!s.pick || !s.whole; unpick(); draw(); };
        $('rhStep').oninput = e => { stop(); unpick(); s.whole = false; s.step = +e.target.value; draw(); };
        $('rhView').onclick = e => { const v = e.target.dataset.v; if (v) { s.view = v; draw(); } };
        $('rhIsland').onclick = e => { const k = e.target.dataset.k; if (k !== undefined) { s.island = k; s.sel = null; draw(); } };
        $('rhProduct').onchange = e => { s.product = e.target.value; draw(); };
        $('rhMap').onclick = $('rhList').onclick = e => { const t = e.target.closest('[data-i]'); if (t) { s.sel = s.sel === +t.dataset.i ? null : +t.dataset.i; draw(); } };
        const tip = $('rhTip');
        $('rhMap').onpointerleave = () => { tip.hidden = true; };
        $('rhMap').onpointermove = e => {
            const x = S[e.target.dataset.i];
            tip.hidden = !x;
            if (!x) return;
            tip.textContent = `${x.n}\n${x.o ? `${pc(x.rate)} RTS, ${num(x.r)} of ${num(x.o)} orders returned\n${delPc(x.rate)} delivered, ${num(x.d)} of ${num(x.o)} orders` : 'No finished orders'}`;
            const box = tip.getBoundingClientRect();
            tip.style.left = Math.max(8, Math.min(innerWidth - box.width - 8, e.clientX + 14)) + 'px';
            tip.style.top = (e.clientY + box.height + 24 > innerHeight ? e.clientY - box.height - 12 : e.clientY + 16) + 'px';
        };
        draw();
    }

    boot();
    document.addEventListener('page:refreshed', boot);
})();
</script>
@endpush
