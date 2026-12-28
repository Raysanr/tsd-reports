// Daily Target bubble (2026-11-27) — a floating progress bubble for a
// signed-in TSA on every module (TSD Reports, Call Tracker, Archive, Data
// Management, Hub). Its own Vite entry on purpose: app.js and calls.js are
// separate bundles, and a feature in only one is invisible on the other's
// pages. Self-contained (own CSS below) so it never depends on which
// Tailwind build a page loaded. Figures: App\Support\TsaDailyTarget.
//
// Light on pages: loads after the page (module script), paints at once
// from the last figure in sessionStorage, then one small request
// (cached 30s server-side) and a 60s poll only while the tab is visible.

const root = document.getElementById('dailyTargetRoot');

if (root && !window.__dailyTargetBubble) {
    window.__dailyTargetBubble = true;

    const ENDPOINT = root.dataset.endpoint;
    const TEAM = root.dataset.team === '1'; // admin: whole team's total
    const LABEL = root.dataset.label || (TEAM ? "Team target today" : "Today's target");
    const CACHE_KEY = `dailyTarget.v1.${root.dataset.tsa}`;
    const POS_KEY = 'dailyTarget.pos.v1';
    const NAME = root.dataset.name || '';
    const DAY = new Date().toDateString();
    const MS_KEY = `dailyTarget.ms.${root.dataset.tsa}.${DAY}`;     // highest milestone celebrated today
    const SEEN_KEY = `dailyTarget.seen.${root.dataset.tsa}.${DAY}`; // teammates already shouted out today
    const R = 33;
    const CIRC = 2 * Math.PI * R;
    const reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    const peso = (n) => '₱' + Math.round(Number(n || 0)).toLocaleString('en-PH');

    document.head.insertAdjacentHTML('beforeend', `<style id="dt-style">
#dt{--dt-bg:rgba(255,255,255,.82);--dt-fg:#0f172a;--dt-muted:#64748b;--dt-line:rgba(15,23,42,.08);--dt-track:#e2e8f0;
    --dt-a1:#f59e0b;--dt-a2:#f97316;--dt-g1:#10b981;--dt-g2:#14b8a6;
    position:fixed;z-index:65;left:0;top:0;transform:translate3d(var(--dt-x,calc(100vw - 104px)),var(--dt-y,62vh),0);will-change:transform;
    transition:transform .5s cubic-bezier(.22,1.25,.36,1);font-family:ui-sans-serif,system-ui,-apple-system,"Segoe UI",sans-serif;
    font-variant-numeric:tabular-nums;-webkit-font-smoothing:antialiased;touch-action:none}
html.dark #dt{--dt-bg:rgba(15,23,42,.82);--dt-fg:#f1f5f9;--dt-muted:#94a3b8;--dt-line:rgba(255,255,255,.08);--dt-track:#334155}
#dt.dt-dragging,#dt.dt-still{transition:none!important}
#dt.dt-dragging #dt-btn{cursor:grabbing;transform:scale(1.08);box-shadow:0 0 0 1px var(--dt-line),0 18px 40px -10px rgba(15,23,42,.45)}
#dt-btn{all:unset;box-sizing:border-box;position:relative;width:88px;height:88px;border-radius:50%;display:grid;place-items:center;cursor:pointer;
    background:var(--dt-bg);backdrop-filter:blur(14px) saturate(1.6);-webkit-backdrop-filter:blur(14px) saturate(1.6);
    box-shadow:0 0 0 1px var(--dt-line),0 10px 30px -8px rgba(15,23,42,.35),0 2px 6px rgba(15,23,42,.08);
    transition:transform .25s cubic-bezier(.34,1.56,.64,1),box-shadow .25s}
#dt-btn:hover{transform:scale(1.06)}#dt-btn:active{transform:scale(.96)}
#dt-btn:focus-visible{box-shadow:0 0 0 3px rgba(16,185,129,.55),0 10px 30px -8px rgba(15,23,42,.35)}
#dt-btn svg{position:absolute;inset:0;transform:rotate(-90deg)}
#dt-ring{transition:stroke-dashoffset .9s cubic-bezier(.22,1,.36,1)}
#dt-pct{font-size:19px;font-weight:700;color:var(--dt-fg);letter-spacing:-.02em;line-height:1}
#dt-pct small{font-size:12px;font-weight:600;color:var(--dt-muted);margin-left:1px}
#dt-pct{text-align:center}
#dt-pct .dt-pi{display:block;font-size:16px;line-height:1;margin:-2px 0 3px}
#dt[data-hit] #dt-btn{box-shadow:0 0 0 1px rgba(16,185,129,.35),0 10px 30px -8px rgba(16,185,129,.55)}
#dt-dot{position:absolute;top:5px;right:5px;width:13px;height:13px;border-radius:50%;background:var(--dt-a1);box-shadow:0 0 0 2px var(--dt-bg);display:none}
#dt[data-pending] #dt-dot{display:block;animation:dt-blink 1.6s ease-in-out infinite}
@keyframes dt-blink{50%{opacity:.35}}
#dt-card{position:absolute;top:50%;width:340px;padding:20px 20px 18px;border-radius:20px;color:var(--dt-fg);
    background:var(--dt-bg);backdrop-filter:blur(18px) saturate(1.6);-webkit-backdrop-filter:blur(18px) saturate(1.6);
    box-shadow:0 0 0 1px var(--dt-line),0 24px 48px -12px rgba(15,23,42,.35);
    max-height:calc(100vh - 16px);overflow:auto;opacity:0;pointer-events:none;transform:translateY(calc(-50% + var(--dt-shift,0px))) scale(.92);transition:opacity .18s ease,transform .28s cubic-bezier(.34,1.56,.64,1)}
#dt[data-side=right] #dt-card{right:100px;transform-origin:right center}
#dt[data-side=left] #dt-card{left:100px;transform-origin:left center}
#dt[data-open] #dt-card{opacity:1;pointer-events:auto;transform:translateY(calc(-50% + var(--dt-shift,0px))) scale(1)}
.dt-eyebrow{display:flex;justify-content:space-between;align-items:center;font-size:12.5px;font-weight:600;letter-spacing:.08em;text-transform:uppercase;color:var(--dt-muted)}
.dt-chip{font-size:12.5px;letter-spacing:0;text-transform:none;padding:2px 8px;border-radius:999px;background:rgba(245,158,11,.14);color:#b45309;font-weight:600}
html.dark .dt-chip{color:#fbbf24}
#dt[data-hit] .dt-chip{background:rgba(16,185,129,.14);color:#047857}
html.dark #dt[data-hit] .dt-chip{color:#34d399}
.dt-big{margin-top:8px;font-size:38px;font-weight:750;letter-spacing:-.035em;line-height:1}
.dt-big span{font-size:15px;font-weight:500;color:var(--dt-muted);letter-spacing:0;margin-left:6px}
.dt-bar{position:relative;margin-top:14px;height:10px;border-radius:999px;background:var(--dt-track);overflow:hidden;display:flex}
.dt-bar i{display:block;height:100%;transition:width .9s cubic-bezier(.22,1,.36,1)}
#dt-bc{background:linear-gradient(90deg,var(--dt-a1),var(--dt-a2))}
#dt[data-hit] #dt-bc{background:linear-gradient(90deg,var(--dt-g1),var(--dt-g2))}
#dt-bp{background:repeating-linear-gradient(45deg,rgba(245,158,11,.55) 0 4px,rgba(245,158,11,.25) 4px 8px)}
.dt-legend{margin-top:12px;display:grid;grid-template-columns:repeat(3,1fr);gap:8px}
.dt-legend div{font-size:12.5px;color:var(--dt-muted);line-height:1.3}
.dt-legend b{display:block;font-size:16px;font-weight:650;color:var(--dt-fg);letter-spacing:-.01em}
.dt-legend em{font-style:normal;display:inline-block;width:7px;height:7px;border-radius:2px;margin-right:4px;vertical-align:1px}
.dt-team{margin-top:12px;padding-top:10px;border-top:1px solid var(--dt-line);display:grid;gap:6px;max-height:min(280px,38vh);overflow:auto}
.dt-team[hidden],.dt-warn[hidden]{display:none}
.dt-rw{margin-top:12px;padding-top:12px;border-top:1px solid var(--dt-line)}
.dt-rw-h{display:flex;align-items:center;justify-content:space-between;gap:8px;font-size:13px;font-weight:700;color:var(--dt-fg)}
.dt-rw-h span{font-size:11.5px;font-weight:600;color:var(--dt-muted)}
.dt-rw-tease{font-size:12.5px;color:var(--dt-muted);font-weight:600}
.dt-rw-list{margin-top:8px;display:grid;gap:6px;max-height:210px;overflow:auto}
.dt-rw-opt{all:unset;box-sizing:border-box;display:flex;align-items:center;gap:10px;min-height:46px;padding:8px 12px;border-radius:12px;cursor:pointer;
    background:var(--dt-track);color:var(--dt-fg);transition:transform .15s,box-shadow .15s,background .15s}
.dt-rw-opt:hover:not([disabled]){transform:translateY(-1px);box-shadow:0 6px 16px -8px rgba(15,23,42,.35)}
.dt-rw-opt:focus-visible{box-shadow:0 0 0 3px var(--color-primary,var(--primary,#a78bfa))}
.dt-rw-opt[data-picked]{background:var(--color-primary-dark,var(--primary-dark,#6d28d9));color:#fff}
.dt-rw-opt[disabled]{cursor:default;opacity:.5}
.dt-rw-opt[data-picked][disabled]{opacity:1}
.dt-rw-txt{flex:1;min-width:0}
.dt-rw-txt b{display:block;font-size:13.5px;font-weight:700;line-height:1.25}
.dt-rw-txt small{display:block;font-size:11.5px;opacity:.8;margin-top:1px}
.dt-rw-side{flex:none;font-size:11px;font-weight:700;opacity:.85}
.dt-sk{margin:12px 0;border-top:1px dashed var(--dt-line)}
.dt-rw-given{margin-top:8px;padding:8px 12px;border-radius:12px;background:rgba(16,185,129,.14);color:#047857;font-size:12.5px;font-weight:700}
html.dark .dt-rw-given{color:#34d399}
.dt-gift-wrap{position:relative;display:flex;justify-content:center;padding:6px 0 2px}
.dt-gift-btn{all:unset;box-sizing:border-box;position:relative;display:flex;flex-direction:column;align-items:center;gap:6px;padding:8px 18px 10px;border-radius:18px;cursor:pointer}
.dt-gift-btn:focus-visible{box-shadow:0 0 0 3px var(--color-primary,var(--primary,#a78bfa))}
.dt-gift-btn b{font-size:13.5px;font-weight:800;color:var(--dt-fg)}
.dt-gift-btn small{font-size:11.5px;color:var(--dt-muted);font-weight:600}
.dt-gift{width:104px;height:104px;overflow:visible;transform-origin:50% 90%;animation:dt-wiggle 2.4s ease-in-out infinite;
    filter:drop-shadow(0 10px 18px rgba(225,29,72,.35))}
.dt-gift .dt-glow{transform-origin:50% 55%;animation:dt-glow 2.4s ease-in-out infinite}
.dt-gift .dt-twinkle{animation:dt-twinkle 1.6s ease-in-out infinite}
@keyframes dt-twinkle{0%,100%{opacity:.25}50%{opacity:1}}
.dt-gift-lid{transform-box:fill-box;transform-origin:50% 100%;transition:transform .55s cubic-bezier(.34,1.56,.64,1),opacity .45s ease}
.dt-gift-btn.is-opening .dt-gift{animation:dt-pop .5s cubic-bezier(.34,1.56,.64,1)}
.dt-gift-btn.is-opening .dt-gift-lid{transform:translate(10px,-34px) rotate(24deg);opacity:0}
@keyframes dt-wiggle{0%,58%,100%{transform:rotate(0)}63%{transform:rotate(-9deg)}68%{transform:rotate(8deg)}73%{transform:rotate(-6deg)}78%{transform:rotate(4deg)}83%{transform:rotate(0)}}
@keyframes dt-glow{0%,100%{opacity:.35;transform:scale(.9)}50%{opacity:.75;transform:scale(1.08)}}
.dt-rw-list.dt-reveal .dt-rw-opt{animation:dt-rise .45s cubic-bezier(.22,1,.36,1) both}
.dt-rw-list.dt-reveal .dt-rw-opt:nth-child(2){animation-delay:.06s}.dt-rw-list.dt-reveal .dt-rw-opt:nth-child(3){animation-delay:.12s}.dt-rw-list.dt-reveal .dt-rw-opt:nth-child(n+4){animation-delay:.18s}
@keyframes dt-rise{from{opacity:0;transform:translateY(16px) scale(.97)}to{transform:none}}
/* Streak gift (2026-12-07: "gift box too for the streak ... more premium"):
   an obsidian-and-gold box on its own dark tile — turning gold rays, foil
   shimmer, a jewel on the bow, the streak's days on a gold seal, rising gold
   dust; opens with a bigger gold burst and a flash. */
.dt-sgift-wrap{position:relative;display:flex;justify-content:center;margin-top:2px;padding:14px 10px 12px;border-radius:18px;overflow:hidden;isolation:isolate;
    background:radial-gradient(120% 90% at 50% 30%,#3b2557 0%,#1a1029 55%,#0b0712 100%);
    box-shadow:inset 0 0 0 1px rgba(245,197,66,.45),inset 0 1px 0 rgba(255,236,170,.25),0 12px 28px -14px rgba(76,29,149,.7)}
.dt-sgift-wrap::before{content:"";position:absolute;inset:0;z-index:-1;background:linear-gradient(115deg,transparent 30%,rgba(255,236,170,.14) 45%,transparent 60%);
    background-size:250% 100%;animation:dt-sweep 3.6s ease-in-out infinite}
@keyframes dt-sweep{0%{background-position:120% 0}60%,100%{background-position:-120% 0}}
.dt-sgift-wrap .dt-dust{position:absolute;bottom:-6px;width:3px;height:3px;border-radius:50%;background:#fde68a;box-shadow:0 0 6px 1px rgba(253,230,138,.8);opacity:0;animation:dt-dust 4s linear infinite}
@keyframes dt-dust{0%{opacity:0;transform:translateY(0)}15%{opacity:.9}100%{opacity:0;transform:translateY(-190px)}}
.dt-sgift-btn{all:unset;box-sizing:border-box;position:relative;display:flex;flex-direction:column;align-items:center;gap:5px;padding:2px 14px;border-radius:16px;cursor:pointer}
.dt-sgift-btn:focus-visible{box-shadow:0 0 0 3px #f5c542}
.dt-sgift-btn .dt-sg-tag{display:inline-flex;align-items:center;gap:5px;padding:3px 10px;border-radius:999px;font-size:10.5px;font-weight:800;letter-spacing:.14em;text-transform:uppercase;
    color:#1a1029;background:linear-gradient(90deg,#b8860b,#fde68a 45%,#f5c542 60%,#b8860b)}
.dt-sgift-btn b{font-size:14.5px;font-weight:800;letter-spacing:.01em;background:linear-gradient(90deg,#f5c542,#fff4c2 50%,#f5c542);-webkit-background-clip:text;background-clip:text;color:transparent}
.dt-sgift-btn small{font-size:11.5px;font-weight:600;color:rgba(253,230,138,.75)}
.dt-sgift{width:128px;height:128px;overflow:visible;transform-origin:50% 88%;animation:dt-sfloat 3.2s ease-in-out infinite;filter:drop-shadow(0 14px 18px rgba(0,0,0,.55)) drop-shadow(0 0 14px rgba(245,197,66,.35))}
@keyframes dt-sfloat{0%,100%{transform:translateY(0) rotate(0)}50%{transform:translateY(-5px) rotate(-1.5deg)}}
.dt-sgift .dt-rays{transform-origin:50px 56px;animation:dt-spin 14s linear infinite}
@keyframes dt-spin{to{transform:rotate(360deg)}}
.dt-sgift .dt-sg-halo{transform-origin:50px 56px;animation:dt-glow 2.6s ease-in-out infinite}
.dt-sgift .dt-sg-shine{animation:dt-shine 2.8s ease-in-out infinite}
@keyframes dt-shine{0%,55%{transform:translateX(-70px)}85%,100%{transform:translateX(90px)}}
.dt-sgift .dt-sg-gem{transform-box:fill-box;transform-origin:center;animation:dt-gem 2.2s ease-in-out infinite}
@keyframes dt-gem{0%,100%{filter:brightness(1)}50%{filter:brightness(1.5)}}
.dt-sgift-lid{transform-box:fill-box;transform-origin:50% 100%;transition:transform .7s cubic-bezier(.34,1.56,.64,1),opacity .55s ease}
.dt-sgift-btn.is-opening .dt-sgift{animation:dt-pop .6s cubic-bezier(.34,1.56,.64,1)}
.dt-sgift-btn.is-opening .dt-sgift-lid{transform:translate(-6px,-58px) rotate(-28deg);opacity:0}
.dt-sgift-flash{position:absolute;inset:0;pointer-events:none;background:radial-gradient(circle at 50% 45%,rgba(255,244,194,.95),rgba(245,197,66,.35) 35%,transparent 65%);animation:dt-flash .7s ease-out forwards}
@keyframes dt-flash{0%{opacity:0}25%{opacity:1}100%{opacity:0}}
@media (prefers-reduced-motion: reduce){.dt-sgift,.dt-sgift *,.dt-sgift-wrap::before,.dt-sgift-wrap .dt-dust{animation:none!important}}
@media (prefers-reduced-motion: reduce){.dt-gift,.dt-gift .dt-glow,.dt-gift .dt-twinkle{animation:none}.dt-rw-list.dt-reveal .dt-rw-opt{animation:dt-fadein .3s both}@keyframes dt-fadein{from{opacity:0}}}
.dt-group{margin:6px 0 0;font-size:10.5px;font-weight:700;letter-spacing:.08em;text-transform:uppercase;color:var(--dt-muted)}.dt-group:first-child{margin-top:0}
.dt-team div{display:flex;justify-content:space-between;gap:8px;font-size:12.5px;color:var(--dt-fg)}
.dt-team div span:last-child{color:var(--dt-muted)}.dt-team div[data-hit] span:last-child{color:#059669;font-weight:600}
.dt-warn{margin-top:10px;padding:8px 10px;border-radius:10px;background:rgba(245,158,11,.12);color:#b45309;font-size:12px;line-height:1.35}
html.dark .dt-warn{color:#fbbf24}
.dt-foot{margin-top:12px;padding-top:10px;border-top:1px solid var(--dt-line);font-size:12.5px;color:var(--dt-muted);display:flex;justify-content:space-between}
.dt-float{position:absolute;left:50%;top:-6px;transform:translateX(-50%);padding:3px 9px;border-radius:999px;font-size:15px;font-weight:700;white-space:nowrap;
    color:#fff;background:linear-gradient(135deg,var(--dt-g1),var(--dt-g2));box-shadow:0 6px 16px -4px rgba(16,185,129,.6);pointer-events:none;animation:dt-float 1.6s cubic-bezier(.22,1,.36,1) forwards}
@keyframes dt-float{0%{opacity:0;transform:translate(-50%,8px) scale(.8)}15%{opacity:1;transform:translate(-50%,0) scale(1)}75%{opacity:1}100%{opacity:0;transform:translate(-50%,-34px)}}
#dt[data-beast] #dt-btn{box-shadow:0 0 0 1px rgba(245,158,11,.45),0 10px 34px -6px rgba(234,179,8,.7)}
#dt[data-beast] .dt-chip{background:rgba(234,179,8,.18);color:#a16207}
html.dark #dt[data-beast] .dt-chip{color:#facc15}
#dt[data-beast] #dt-bc{background:linear-gradient(90deg,#f59e0b,#eab308,#fde047)}
.dt-team div[data-new]{animation:dt-rowflash 2.4s ease-out}
@keyframes dt-rowflash{0%,40%{background:rgba(16,185,129,.22)}100%{background:transparent}}
#dt-banners{position:fixed;left:50%;top:14px;transform:translateX(-50%);z-index:70;display:flex;flex-direction:column;align-items:center;gap:8px;pointer-events:none;
    font-family:ui-sans-serif,system-ui,-apple-system,"Segoe UI",sans-serif}
.dt-banner{min-width:260px;max-width:min(560px,92vw);padding:12px 20px;border-radius:16px;text-align:center;box-shadow:0 18px 40px -12px rgba(15,23,42,.4);
    animation:dt-banner 4.4s cubic-bezier(.22,1,.36,1) forwards}
.dt-banner b{display:block;font-size:19px;font-weight:800;letter-spacing:-.01em;line-height:1.25}
.dt-banner span{display:block;margin-top:2px;font-size:13px;font-weight:500;opacity:.9}
.dt-banner[data-kind=hit]{color:#fff;background:linear-gradient(135deg,#059669,#10b981 55%,#14b8a6)}
.dt-banner[data-kind=gold]{color:#422006;background:linear-gradient(135deg,#f59e0b,#facc15 55%,#fde68a)}
.dt-banner[data-kind=nudge]{color:#0f172a;background:rgba(255,255,255,.96);box-shadow:0 0 0 1px rgba(245,158,11,.35),0 18px 40px -12px rgba(15,23,42,.35)}
.dt-banner[data-kind=nudge] b{font-size:16px}
.dt-banner[data-kind=team]{color:#065f46;background:#ecfdf5;box-shadow:0 0 0 1px rgba(16,185,129,.35),0 14px 30px -12px rgba(15,23,42,.3);padding:9px 16px}
.dt-banner[data-kind=team] b{font-size:14px}
html.dark .dt-banner[data-kind=nudge]{color:#f1f5f9;background:rgba(15,23,42,.96)}
html.dark .dt-banner[data-kind=team]{color:#a7f3d0;background:#064e3b}
@keyframes dt-banner{0%{opacity:0;transform:translateY(-18px) scale(.96)}8%{opacity:1;transform:none}85%{opacity:1;transform:none}100%{opacity:0;transform:translateY(-10px)}}
.dt-conf{position:fixed;top:-14px;z-index:69;width:9px;height:14px;border-radius:2px;pointer-events:none;animation:dt-fall var(--dur) cubic-bezier(.25,.6,.45,1) var(--delay) forwards}
.dt-conf.dt-conf-still{opacity:0;animation:dt-still var(--dur) ease-in-out var(--delay) forwards}
@keyframes dt-still{20%,70%{opacity:1}100%{opacity:0}}
@keyframes dt-fall{0%{opacity:1;transform:translate3d(0,0,0) rotate(0)}100%{opacity:0;transform:translate3d(var(--drift),105vh,0) rotate(var(--spin))}}
@media (prefers-reduced-motion: reduce){.dt-banner{animation-name:dt-fade}@keyframes dt-fade{0%,100%{opacity:0}8%,85%{opacity:1}}}
#dt-btn.dt-pop{animation:dt-pop .6s cubic-bezier(.34,1.56,.64,1)}
@keyframes dt-pop{40%{transform:scale(1.16)}}
.dt-spark{position:absolute;left:50%;top:50%;width:7px;height:7px;border-radius:2px;pointer-events:none;animation:dt-spark .9s cubic-bezier(.22,1,.36,1) forwards}
@keyframes dt-spark{0%{opacity:1;transform:translate(-50%,-50%)}100%{opacity:0;transform:translate(calc(-50% + var(--x)),calc(-50% + var(--y))) rotate(220deg)}}
@media (prefers-reduced-motion:reduce){#dt *,#dt{animation:none!important;transition:none!important}}
/* Tiers above 100% (2026-12-03): On fire 125, Beast mode 150, Legend 200 */
#dt[data-tier="125"] #dt-btn{box-shadow:0 0 0 1px rgba(249,115,22,.45),0 10px 34px -6px rgba(239,68,68,.6)}
#dt[data-tier="200"] #dt-btn{box-shadow:0 0 0 1px rgba(139,92,246,.5),0 10px 36px -4px rgba(139,92,246,.7)}
.dt-banner[data-kind=fire]{color:#fff;background:linear-gradient(135deg,#ef4444,#f97316 55%,#f59e0b)}
.dt-banner[data-kind=legend]{color:#fff;background:linear-gradient(135deg,#6d28d9,#8b5cf6 50%,#d946ef)}
.dt-pace{margin-top:10px;display:grid;gap:4px;font-size:12.5px;line-height:1.35}
.dt-pace[hidden]{display:none}
.dt-pace p{margin:0;padding:6px 9px;border-radius:9px;background:rgba(100,116,139,.08);color:var(--dt-fg)}
.dt-pace p[data-tone=ahead]{background:rgba(16,185,129,.12);color:#047857}
.dt-pace p[data-tone=behind]{background:rgba(249,115,22,.12);color:#c2410c}
html.dark .dt-pace p[data-tone=ahead]{color:#34d399}html.dark .dt-pace p[data-tone=behind]{color:#fdba74}
#dt-streak{position:absolute;top:-4px;left:-6px;padding:2px 6px;border-radius:99px;font-size:11px;font-weight:800;line-height:1.3;
    color:#fff;background:linear-gradient(135deg,#ef4444,#f97316);box-shadow:0 0 0 2px var(--dt-bg),0 4px 10px -3px rgba(239,68,68,.6);display:none}
#dt[data-streak] #dt-streak{display:block}
/* What each TSA is doing now (2026-12-28) */
.dt-team small{display:flex;align-items:center;gap:5px;margin-top:1px;font-size:11.5px;color:var(--dt-muted);font-variant-numeric:tabular-nums}
.dt-team small i{flex:none;width:7px;height:7px;border-radius:50%}
.dt-team div[data-off]>span{opacity:.6}
.dt-team .dt-absent{margin:4px 0 0;font-size:11.5px;line-height:1.4;color:var(--dt-muted)}
.dt-team div[data-first] span:first-child::before{content:'👑 '}
/* Admin cheers (2026-12-03) */
.dt-team div{align-items:center}
.dt-cheer{all:unset;cursor:pointer;flex:none;width:24px;height:24px;margin-left:2px;border-radius:8px;display:grid;place-items:center;font-size:13px;
    background:rgba(139,92,246,.1);transition:transform .15s,background .15s}
.dt-cheer:hover{background:rgba(139,92,246,.22);transform:scale(1.1)}
.dt-cheer:focus-visible{box-shadow:0 0 0 2px #8b5cf6}
.dt-cheer[disabled]{opacity:.35;cursor:default;transform:none}
.dt-cheer[data-needs]:not([disabled]){background:linear-gradient(135deg,#8b5cf6,#ec4899);animation:dt-needs 1.8s ease-in-out infinite}
@keyframes dt-needs{0%,100%{box-shadow:0 0 0 0 rgba(139,92,246,.55)}50%{box-shadow:0 0 0 5px rgba(139,92,246,0)}}
.dt-team div span:nth-child(2){margin-left:auto}
.dt-cpick{margin-top:10px;padding:12px;border-radius:14px;background:rgba(139,92,246,.08);box-shadow:inset 0 0 0 1px rgba(139,92,246,.25)}
.dt-cpick[hidden]{display:none}
/* Opens smoothly (2026-12-03): grows open, then the choices slide in one by one */
.dt-cpick{overflow:hidden;transform-origin:top center;animation:dt-cp-open .32s cubic-bezier(.22,1,.36,1) both}
.dt-cpick.closing{animation:dt-cp-close .2s ease-in forwards}
@keyframes dt-cp-open{from{opacity:0;max-height:0;padding-top:0;padding-bottom:0;margin-top:0;transform:scale(.97)}to{opacity:1;max-height:420px}}
@keyframes dt-cp-close{from{opacity:1;max-height:420px}to{opacity:0;max-height:0;padding-top:0;padding-bottom:0;margin-top:0;transform:scale(.97)}}
.dt-cpick-opts button,.dt-cpick-own{animation:dt-cp-item .34s cubic-bezier(.22,1,.36,1) both}
.dt-cpick-opts button:nth-child(1){animation-delay:.06s}.dt-cpick-opts button:nth-child(2){animation-delay:.1s}
.dt-cpick-opts button:nth-child(3){animation-delay:.14s}.dt-cpick-opts button:nth-child(4){animation-delay:.18s}.dt-cpick-own{animation-delay:.22s}
@keyframes dt-cp-item{from{opacity:0;transform:translateY(8px)}}
.dt-cheer[data-active]{background:linear-gradient(135deg,#8b5cf6,#ec4899);transform:scale(1.1);box-shadow:0 0 0 3px rgba(139,92,246,.25)}
.dt-cpick-h{display:flex;justify-content:space-between;align-items:center;font-size:12.5px;font-weight:700;margin-bottom:8px}
.dt-cpick-h button{all:unset;cursor:pointer;color:var(--dt-muted);font-size:16px;line-height:1;padding:0 4px}
.dt-cpick-opts{display:grid;gap:6px}
.dt-cpick-opts button{all:unset;cursor:pointer;padding:8px 10px;border-radius:10px;font-size:13px;background:var(--dt-bg);box-shadow:0 0 0 1px var(--dt-line);transition:transform .12s,box-shadow .12s}
.dt-cpick-opts button:hover{transform:translateY(-1px);box-shadow:0 0 0 1px #8b5cf6}
.dt-cpick-own{display:flex;gap:6px;margin-top:8px}
.dt-cpick-own input{flex:1;min-width:0;padding:8px 10px;border-radius:10px;border:0;font:inherit;font-size:13px;color:var(--dt-fg);background:var(--dt-bg);box-shadow:0 0 0 1px var(--dt-line);outline:none}
.dt-cpick-own input:focus{box-shadow:0 0 0 2px #8b5cf6}
.dt-cpick-own button{all:unset;cursor:pointer;padding:8px 12px;border-radius:10px;font-size:13px;font-weight:700;color:#fff;background:linear-gradient(135deg,#8b5cf6,#ec4899)}
/* The TSA's cheer moment: big centred card with rays, bouncing megaphone, sparks */
#dt-cheer-layer{position:fixed;inset:0;z-index:80;display:grid;place-items:center;pointer-events:none;
    animation:dt-cl-in .25s ease-out both;
    font-family:ui-sans-serif,system-ui,-apple-system,"Segoe UI",sans-serif}
#dt-cheer-layer.out{animation:dt-cl-out .35s ease-in forwards}
@keyframes dt-cl-in{from{opacity:0}}@keyframes dt-cl-out{to{opacity:0}}
.dt-ch-rays{position:absolute;width:760px;height:760px;border-radius:50%;
    background:repeating-conic-gradient(from 0deg,rgba(250,204,21,.22) 0 9deg,transparent 9deg 24deg);
    -webkit-mask:radial-gradient(circle,#000 18%,transparent 62%);mask:radial-gradient(circle,#000 18%,transparent 62%);animation:dt-spin 8s linear infinite}
@keyframes dt-spin{to{transform:rotate(360deg)}}
.dt-ch-card{position:relative;pointer-events:none;width:min(500px,92vw);padding:30px 30px 22px;border-radius:28px;text-align:center;color:#0f172a;
    background:#fff;box-shadow:0 0 0 3px transparent,0 30px 80px -20px rgba(76,29,149,.65);
    background-image:linear-gradient(#fff,#fff),linear-gradient(135deg,#8b5cf6,#ec4899,#f97316,#facc15);background-origin:border-box;background-clip:padding-box,border-box;border:3px solid transparent;
    animation:dt-ch-pop .55s cubic-bezier(.34,1.56,.64,1) both}
#dt-cheer-layer.out .dt-ch-card{animation:dt-ch-off .35s ease-in forwards}
@keyframes dt-ch-pop{0%{opacity:0;transform:scale(.4) rotate(-6deg)}60%{opacity:1;transform:scale(1.06) rotate(1deg)}100%{transform:none}}
@keyframes dt-ch-off{to{opacity:0;transform:scale(.85) translateY(20px)}}
html.dark .dt-ch-card{color:#f1f5f9;background-image:linear-gradient(#0f172a,#0f172a),linear-gradient(135deg,#8b5cf6,#ec4899,#f97316,#facc15)}
.dt-ch-mega{font-size:68px;line-height:1;display:inline-block;transform-origin:30% 70%;animation:dt-mega .9s ease-in-out .3s 2}
@keyframes dt-mega{0%,100%{transform:rotate(0) scale(1)}25%{transform:rotate(-14deg) scale(1.15)}50%{transform:rotate(8deg) scale(1.05)}75%{transform:rotate(-6deg) scale(1.12)}}
.dt-ch-from{margin-top:10px;font-size:13px;font-weight:800;letter-spacing:.14em;text-transform:uppercase;color:#8b5cf6}
.dt-ch-msg{margin-top:8px;font-size:clamp(24px,4.2vw,34px);font-weight:900;line-height:1.15;letter-spacing:-.02em}
.dt-ch-msg .g{background:linear-gradient(90deg,#7c3aed,#db2777,#ea580c,#7c3aed);background-size:300% 100%;-webkit-background-clip:text;background-clip:text;color:transparent;
    animation:dt-shine 3s linear infinite}
@keyframes dt-shine{to{background-position:300% 0}}
.dt-ch-list{margin:12px 0 0;padding:0;list-style:none;display:grid;gap:8px;text-align:left;max-height:40vh;overflow:auto}
.dt-ch-list li{padding:10px 12px;border-radius:12px;background:rgba(139,92,246,.08);font-size:15px;font-weight:700}
.dt-ch-list small{display:block;font-size:12px;font-weight:600;color:#8b5cf6;margin-bottom:2px}
.dt-ch-meta{margin-top:8px;font-size:13px;color:#64748b}
.dt-ch-spark{position:absolute;left:50%;top:22%;width:9px;height:9px;border-radius:2px;pointer-events:none;animation:dt-spark 1.1s cubic-bezier(.22,1,.36,1) forwards}
@media (prefers-reduced-motion:reduce){#dt-cheer-layer,#dt-cheer-layer *{animation:none!important}}
@media print{#dt{display:none}}
</style>`);

    const el = document.createElement('div');
    el.id = 'dt';
    el.hidden = true;
    el.innerHTML = `
        <div id="dt-card" role="dialog" aria-label="Today's target">
            <div class="dt-eyebrow">${LABEL} <span class="dt-chip" id="dt-chip"></span></div>
            <div class="dt-big" id="dt-big"></div>
            <div class="dt-bar" aria-hidden="true"><i id="dt-bc"></i><i id="dt-bp"></i></div>
            <div class="dt-legend">
                <div><em style="background:linear-gradient(90deg,#f59e0b,#f97316)"></em>Confirmed<b id="dt-lc"></b></div>
                <div><em style="background:repeating-linear-gradient(45deg,rgba(245,158,11,.7) 0 2px,rgba(245,158,11,.3) 2px 4px)"></em>Pending<b id="dt-lp"></b></div>
                <div>Target<b id="dt-lt"></b></div>
            </div>
            <div class="dt-pace" id="dt-pace" hidden></div>
            <div class="dt-team" id="dt-team" hidden></div>
            <div class="dt-cpick" id="dt-cpick" hidden></div>
            <div class="dt-rw" id="dt-rw" hidden></div>
            <div class="dt-warn" id="dt-warn" hidden></div>
            <div class="dt-foot"><span id="dt-note">Pending = not yet synced from Pancake</span><span id="dt-upd"></span></div>
        </div>
        <button id="dt-btn" type="button" aria-expanded="false" aria-controls="dt-card">
            <svg width="88" height="88" viewBox="0 0 88 88" aria-hidden="true">
                <defs>
                    <linearGradient id="dt-ga" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#f59e0b"/><stop offset="1" stop-color="#f97316"/></linearGradient>
                    <linearGradient id="dt-gold" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#f59e0b"/><stop offset=".5" stop-color="#facc15"/><stop offset="1" stop-color="#eab308"/></linearGradient>
                    <linearGradient id="dt-gg" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#10b981"/><stop offset="1" stop-color="#14b8a6"/></linearGradient>
                    <linearGradient id="dt-fire" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#ef4444"/><stop offset="1" stop-color="#f97316"/></linearGradient>
                    <linearGradient id="dt-legend" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#8b5cf6"/><stop offset="1" stop-color="#d946ef"/></linearGradient>
                </defs>
                <circle cx="44" cy="44" r="${R}" fill="none" stroke="var(--dt-track)" stroke-width="6"/>
                <circle id="dt-ring" cx="44" cy="44" r="${R}" fill="none" stroke="url(#dt-ga)" stroke-width="6" stroke-linecap="round"
                        stroke-dasharray="${CIRC}" stroke-dashoffset="${CIRC}"/>
            </svg>
            <span id="dt-pct"></span>
            <span id="dt-dot"></span>
            <span id="dt-streak"></span>
        </button>`;
    document.body.appendChild(el);

    const $ = (id) => document.getElementById(id);
    const btn = $('dt-btn');
    let state = null;
    // Tiers past the target (2026-12-03): after 100% the ring refills toward
    // the next one, so there is always a next goal. TSA bubble only.
    const TIERS = [
        { at: 100, name: 'Target', icon: '🎯', ring: 'url(#dt-gg)' },
        { at: 125, name: 'On fire', icon: '🔥', ring: 'url(#dt-fire)' },
        { at: 150, name: 'Beast mode', icon: '⚡', ring: 'url(#dt-gold)' },
        { at: 200, name: 'Legend', icon: '👑', ring: 'url(#dt-legend)' },
    ];
    let shift = null;      // { start: ISO, hours } — pace line (2026-12-03)
    let streakPast = 0;    // days in a row on target before today (2026-12-03)
    const streakNow = () => streakPast + (state?.hit ? 1 : 0);
    let firstToday = false; // 👑 first on her team to hit today (2026-12-03)
    let lastSaleAt = null;  // ISO, her latest sale today — slow-stretch nudge (2026-12-03)
    let tsaStatus = null;
    // Admin cheers (2026-12-03)
    const CHEER_URL = root.dataset.cheerUrl || '';          // admin: send
    const CHEER_SEEN_URL = root.dataset.cheerSeenUrl || ''; // TSA: mark played
    let cheerWait = {};      // admin: tsa id → minutes until next cheer
    let cheerQueue = [];     // TSA: cheers waiting to play
    const cheerShown = new Set();
    let cheerPlaying = false;
    let rewards = null; // admin-set reward choices (2026-12-02), from the own-target response
    const GIFT_KEY = `dailyTarget.gift.${root.dataset.tsa}.${DAY}`; // gift box opened today
    const giftOpened = () => { try { return localStorage.getItem(GIFT_KEY) === '1'; } catch (e) { return true; } };
    let revealNext = false;
    // Bright on purpose (2026-12-02: "make the gift engaging"): red/pink box,
    // gold ribbon and bow, warm glow, twinkling sparkles. Not the theme colour.
    const GIFT_SVG = `<svg class="dt-gift" viewBox="0 0 100 100" aria-hidden="true">
        <defs>
            <linearGradient id="dtgBox" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#ff5a7a"/><stop offset="1" stop-color="#e11d48"/></linearGradient>
            <linearGradient id="dtgLid" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#ff7a93"/><stop offset="1" stop-color="#f43f5e"/></linearGradient>
            <linearGradient id="dtgGold" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#fde68a"/><stop offset=".55" stop-color="#fbbf24"/><stop offset="1" stop-color="#f59e0b"/></linearGradient>
            <radialGradient id="dtgGlow"><stop offset="0" stop-color="#fbbf24" stop-opacity=".75"/><stop offset=".6" stop-color="#fb7185" stop-opacity=".35"/><stop offset="1" stop-color="#fb7185" stop-opacity="0"/></radialGradient>
        </defs>
        <circle class="dt-glow" cx="50" cy="58" r="48" fill="url(#dtgGlow)"></circle>
        <g class="dt-twinkle"><path d="M12 30l2 5 5 2-5 2-2 5-2-5-5-2 5-2z" fill="#fbbf24"/><path d="M88 22l1.5 3.5 3.5 1.5-3.5 1.5L88 32l-1.5-3.5L83 27l3.5-1.5z" fill="#f472b6"/><path d="M90 66l1.2 2.8 2.8 1.2-2.8 1.2L90 74l-1.2-2.8L86 70l2.8-1.2z" fill="#60a5fa"/></g>
        <rect x="18" y="47" width="64" height="43" rx="7" fill="url(#dtgBox)"></rect>
        <rect x="18" y="47" width="64" height="9" fill="#9f1239" opacity=".22"></rect>
        <rect x="44" y="47" width="12" height="43" fill="url(#dtgGold)"></rect>
        <rect x="24" y="52" width="6" height="30" rx="3" fill="#ffffff" opacity=".22"></rect>
        <g class="dt-gift-lid">
            <rect x="13" y="34" width="74" height="16" rx="5" fill="url(#dtgLid)"></rect>
            <rect x="43" y="34" width="14" height="16" fill="url(#dtgGold)"></rect>
            <rect x="18" y="37" width="20" height="4" rx="2" fill="#ffffff" opacity=".3"></rect>
            <path d="M50 34c-4-14-24-18-25-7-.6 7 13 8 25 7Z" fill="url(#dtgGold)"></path>
            <path d="M50 34c4-14 24-18 25-7 .6 7-13 8-25 7Z" fill="url(#dtgGold)"></path>
            <path d="M50 34c-3-8-14-12-16-7" fill="none" stroke="#d97706" stroke-width="1.6" stroke-linecap="round" opacity=".6"></path>
            <path d="M50 34c3-8 14-12 16-7" fill="none" stroke="#d97706" stroke-width="1.6" stroke-linecap="round" opacity=".6"></path>
            <circle cx="50" cy="34" r="5" fill="#f59e0b"></circle>
            <circle cx="48.5" cy="32.5" r="1.6" fill="#fef3c7"></circle>
        </g>
    </svg>`;
    // Premium streak gift (2026-12-07): obsidian box, gold foil, jewel bow, days on a gold seal.
    const STREAK_GIFT_KEY = `dailyTarget.sgift.${root.dataset.tsa}.${DAY}`;
    const streakGiftOpened = () => { try { return localStorage.getItem(STREAK_GIFT_KEY) === '1'; } catch (e) { return true; } };
    const streakGiftSvg = (days) => {
        const rays = Array.from({ length: 12 }, (_, i) => `<path d="M50 56 L${50 + 70 * Math.cos((i * 30 - 4) * Math.PI / 180)} ${56 + 70 * Math.sin((i * 30 - 4) * Math.PI / 180)} L${50 + 70 * Math.cos((i * 30 + 4) * Math.PI / 180)} ${56 + 70 * Math.sin((i * 30 + 4) * Math.PI / 180)}Z"/>`).join('');
        return `<svg class="dt-sgift" viewBox="0 0 100 100" aria-hidden="true">
        <defs>
            <linearGradient id="dtsBox" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#3a2552"/><stop offset=".55" stop-color="#1c1030"/><stop offset="1" stop-color="#0b0614"/></linearGradient>
            <linearGradient id="dtsLid" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#4a2f68"/><stop offset="1" stop-color="#1c1030"/></linearGradient>
            <linearGradient id="dtsGold" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#fff4c2"/><stop offset=".3" stop-color="#f5c542"/><stop offset=".55" stop-color="#b8860b"/><stop offset=".8" stop-color="#fde68a"/><stop offset="1" stop-color="#c9971c"/></linearGradient>
            <linearGradient id="dtsGoldV" x1="0" y1="0" x2="1" y2="0"><stop offset="0" stop-color="#a87708"/><stop offset=".35" stop-color="#fde68a"/><stop offset=".5" stop-color="#fff8d6"/><stop offset=".7" stop-color="#e0ad2c"/><stop offset="1" stop-color="#a87708"/></linearGradient>
            <radialGradient id="dtsHalo"><stop offset="0" stop-color="#fde68a" stop-opacity=".85"/><stop offset=".5" stop-color="#f5c542" stop-opacity=".3"/><stop offset="1" stop-color="#f5c542" stop-opacity="0"/></radialGradient>
            <radialGradient id="dtsGem" cx=".35" cy=".3"><stop offset="0" stop-color="#ffffff"/><stop offset=".35" stop-color="#fb7185"/><stop offset="1" stop-color="#9f1239"/></radialGradient>
            <linearGradient id="dtsShine" x1="0" y1="0" x2="1" y2="0"><stop offset="0" stop-color="#fff" stop-opacity="0"/><stop offset=".5" stop-color="#fff" stop-opacity=".35"/><stop offset="1" stop-color="#fff" stop-opacity="0"/></linearGradient>
            <clipPath id="dtsClip"><rect x="17" y="48" width="66" height="43" rx="6"/></clipPath>
        </defs>
        <g class="dt-rays" fill="#f5c542" opacity=".16">${rays}</g>
        <circle class="dt-sg-halo" cx="50" cy="56" r="44" fill="url(#dtsHalo)"></circle>
        <rect x="17" y="48" width="66" height="43" rx="6" fill="url(#dtsBox)" stroke="url(#dtsGold)" stroke-width="1.6"></rect>
        <rect x="45" y="48" width="10" height="43" fill="url(#dtsGoldV)"></rect>
        <g clip-path="url(#dtsClip)"><rect class="dt-sg-shine" x="10" y="44" width="16" height="52" fill="url(#dtsShine)" transform="skewX(-18)"></rect></g>
        <circle cx="50" cy="72" r="10.5" fill="#160b24" stroke="url(#dtsGold)" stroke-width="2"></circle>
        <circle cx="50" cy="72" r="7.8" fill="none" stroke="#f5c542" stroke-width=".6" opacity=".7"></circle>
        <text x="50" y="75.6" text-anchor="middle" font-size="${days >= 10 ? 8.5 : 10}" font-weight="800" fill="url(#dtsGold)" font-family="ui-sans-serif,system-ui,sans-serif">${days}</text>
        <g class="dt-sgift-lid">
            <rect x="12" y="35" width="76" height="16" rx="5" fill="url(#dtsLid)" stroke="url(#dtsGold)" stroke-width="1.6"></rect>
            <rect x="44" y="35" width="12" height="16" fill="url(#dtsGoldV)"></rect>
            <rect x="17" y="38" width="22" height="3" rx="1.5" fill="#fff" opacity=".16"></rect>
            <path d="M50 35c-5-16-28-21-29-8-.7 8 15 9 29 8Z" fill="url(#dtsGold)" stroke="#8a6206" stroke-width=".7"></path>
            <path d="M50 35c5-16 28-21 29-8 .7 8-15 9-29 8Z" fill="url(#dtsGold)" stroke="#8a6206" stroke-width=".7"></path>
            <path d="M50 35c-3.5-9-16-13-18-7" fill="none" stroke="#fff4c2" stroke-width="1.3" stroke-linecap="round" opacity=".7"></path>
            <path d="M50 35c3.5-9 16-13 18-7" fill="none" stroke="#fff4c2" stroke-width="1.3" stroke-linecap="round" opacity=".7"></path>
            <path d="M45 38l-6 11 4-1 2 4 3-12Z" fill="url(#dtsGold)"></path><path d="M55 38l6 11-4-1-2 4-3-12Z" fill="url(#dtsGold)"></path>
            <path class="dt-sg-gem" d="M50 28.5l5 5.5-5 6-5-6Z" fill="url(#dtsGem)" stroke="#fde68a" stroke-width="1"></path>
        </g>
        <g fill="#fde68a"><path d="M10 26l1.6 4 4 1.6-4 1.6L10 37l-1.6-3.8L4.5 31.6l3.9-1.6z" opacity=".9"/><path d="M91 40l1.2 3 3 1.2-3 1.2L91 48l-1.2-2.6L87 44.2l2.8-1.2z" opacity=".8"/><path d="M86 14l1 2.4 2.4 1-2.4 1L86 21l-1-2.6-2.4-1 2.4-1z" opacity=".7"/></g>
    </svg>`;
    };
    let updatedAt = null;

    // ── Position: side + vertical %, draggable, remembered ─────────────────
    // Follows the pointer freely while dragged (transform only, one write
    // per frame), then glides to the nearest side on release.
    const SIZE = 88, EDGE = 16;
    const vw = () => document.documentElement.clientWidth;
    const vh = () => window.innerHeight;
    const clampY = (y) => Math.min(Math.max(y, 8), vh() - SIZE - 8);
    function place(x, y) {
        el.style.setProperty('--dt-x', `${x}px`);
        el.style.setProperty('--dt-y', `${y}px`);
    }
    function applyPos(p) {
        el.dataset.side = p.side === 'left' ? 'left' : 'right';
        const yPct = Math.min(Math.max(p.y ?? 62, 0), 100);
        place(el.dataset.side === 'left' ? EDGE : vw() - SIZE - EDGE, clampY((yPct / 100) * vh() - SIZE / 2));
    }
    let pos = { side: 'right', y: 62 };
    try { pos = { ...pos, ...JSON.parse(localStorage.getItem(POS_KEY) || '{}') }; } catch (e) { /* default */ }
    el.classList.add('dt-still');
    applyPos(pos);
    requestAnimationFrame(() => requestAnimationFrame(() => el.classList.remove('dt-still')));
    window.addEventListener('resize', () => {
        el.classList.add('dt-still');
        applyPos(pos);
        if ('open' in el.dataset) fitCard();
        requestAnimationFrame(() => el.classList.remove('dt-still'));
    });

    let drag = null;
    let frame = 0;
    btn.addEventListener('pointerdown', (e) => {
        if (e.button !== 0) return;
        const r = btn.getBoundingClientRect();
        drag = { sx: e.clientX, sy: e.clientY, ox: e.clientX - r.left, oy: e.clientY - r.top, x: r.left, y: r.top, moved: false };
        btn.setPointerCapture(e.pointerId);
    });
    btn.addEventListener('pointermove', (e) => {
        if (!drag) return;
        if (!drag.moved) {
            if (Math.hypot(e.clientX - drag.sx, e.clientY - drag.sy) < 5) return;
            drag.moved = true;
            el.classList.add('dt-dragging');
            close();
        }
        drag.x = Math.min(Math.max(e.clientX - drag.ox, 0), vw() - SIZE);
        drag.y = clampY(e.clientY - drag.oy);
        if (!frame) frame = requestAnimationFrame(() => { frame = 0; if (drag) place(drag.x, drag.y); });
    });
    function endDrag() {
        if (!drag) return;
        const d = drag;
        drag = null;
        if (frame) { cancelAnimationFrame(frame); frame = 0; }
        if (!d.moved) return;
        el.classList.remove('dt-dragging');
        pos = { side: d.x + SIZE / 2 < vw() / 2 ? 'left' : 'right', y: Math.round(((d.y + SIZE / 2) / vh()) * 100) };
        applyPos(pos); // glides to the side via the CSS transition
        localStorage.setItem(POS_KEY, JSON.stringify(pos));
        btn.dataset.justDragged = '1';
        setTimeout(() => delete btn.dataset.justDragged, 0);
    }
    btn.addEventListener('pointerup', endDrag);
    btn.addEventListener('pointercancel', endDrag);

    // ── Open / close ───────────────────────────────────────────────────────
    // The card opens centred on the bubble; near the top or bottom edge it is
    // shifted so the whole card stays on screen (2026-12-02).
    function fitCard() {
        const card = $('dt-card');
        const h = card.offsetHeight;
        const r = btn.getBoundingClientRect();
        const top = r.top + r.height / 2 - h / 2;
        let shift = 0;
        if (top < 8) shift = 8 - top;
        else if (top + h > window.innerHeight - 8) shift = window.innerHeight - 8 - (top + h);
        el.style.setProperty('--dt-shift', `${shift}px`);
    }
    function open() { fitCard(); el.dataset.open = ''; btn.setAttribute('aria-expanded', 'true'); tickUpdated(); if (TEAM) refresh(); }
    function close() { delete el.dataset.open; btn.setAttribute('aria-expanded', 'false'); }
    btn.addEventListener('click', () => {
        if (btn.dataset.justDragged) return;
        'open' in el.dataset ? close() : open();
    });
    document.addEventListener('keydown', (e) => { if (e.key === 'Escape') close(); });
    document.addEventListener('pointerdown', (e) => { if (!el.contains(e.target)) close(); });

    // ── Render ─────────────────────────────────────────────────────────────
    function render(t) {
        state = t;
        if (!t) { el.hidden = true; return 0; }
        el.hidden = false;
        if (t.team) renderTeam(t);
        if (t.empty) {
            // Admin, nobody has a target yet: say so instead of a 0% ring.
            $('dt-pct').textContent = '—';
            $('dt-chip').textContent = 'Not set';
            $('dt-big').innerHTML = 'No target set<span>in Projections</span>';
            $('dt-bc').style.width = $('dt-bp').style.width = '0%';
            $('dt-ring').style.strokeDashoffset = String(CIRC);
            ['dt-lc', 'dt-lp', 'dt-lt'].forEach((id) => { $(id).textContent = '—'; });
            $('dt-note').textContent = '';
            return 0;
        }
        const pct = Math.min(100, t.target > 0 ? (t.achieved / t.target) * 100 : 0);
        const confPct = Math.min(100, t.target > 0 ? (t.confirmed / t.target) * 100 : 0);
        const pendPct = Math.max(0, pct - confPct);

        t.hit ? (el.dataset.hit = '') : delete el.dataset.hit;
        const ratio = t.target > 0 ? (t.achieved / t.target) * 100 : 0;
        const tier = !TEAM && t.hit ? [...TIERS].reverse().find((x) => ratio >= x.at) : null;
        const next = tier ? TIERS.find((x) => x.at > tier.at) : null;
        const beast = !!tier && tier.at >= 150; // gold glow (150%), kept for Legend too
        beast ? (el.dataset.beast = '') : delete el.dataset.beast;
        tier && tier.at > 100 ? (el.dataset.tier = String(tier.at)) : delete el.dataset.tier;
        t.pending > 0 ? (el.dataset.pending = '') : delete el.dataset.pending;

        // Past the target the ring refills from this tier to the next one.
        const ringPct = !tier ? pct : next ? ((ratio - tier.at) / (next.at - tier.at)) * 100 : 100;
        $('dt-ring').style.strokeDashoffset = String(CIRC * (1 - Math.min(100, Math.max(0, ringPct)) / 100));
        $('dt-ring').setAttribute('stroke', tier ? tier.ring : t.hit ? 'url(#dt-gg)' : 'url(#dt-ga)');
        // Past the target: the tier's icon (🎯 → 🔥 → ⚡ → 👑) above the % (2026-12-03).
        $('dt-pct').innerHTML = tier ? `<span class="dt-pi" aria-hidden="true">${tier.icon}</span>${Math.floor(ratio)}<small>%</small>` : t.hit ? '🎯' : `${Math.floor(pct)}<small>%</small>`;
        $('dt-chip').textContent = tier && tier.at > 100 ? `${tier.icon} ${tier.name}` : t.hit ? (t.over > 0 ? 'Above target' : 'Target hit') : `${Math.floor(pct)}% there`;
        $('dt-big').innerHTML = t.hit
            ? (t.over > 0 ? `+${peso(t.over)}<span>over target</span>` : `${peso(t.target)}<span>reached 🎉</span>`)
            : `${peso(t.remaining)}<span>left to go</span>`;
        $('dt-bc').style.width = `${confPct}%`;
        $('dt-bp').style.width = `${pendPct}%`;
        $('dt-lc').textContent = peso(t.confirmed);
        $('dt-lp').textContent = peso(t.pending);
        $('dt-lt').textContent = peso(t.target);
        if (t.team) $('dt-note').textContent = `Sales of the ${t.tsas} TSA${t.tsas === 1 ? '' : 's'} below only`;
        btn.setAttribute('aria-label', t.hit
            ? `${LABEL} hit. ${peso(t.achieved)} of ${peso(t.target)}.`
            : `${LABEL}: ${peso(t.remaining)} left, ${Math.floor(pct)}% done.`);
        updatedAt = Date.now();
        tickUpdated();
        try { sessionStorage.setItem(CACHE_KEY, JSON.stringify({ t, d: new Date().toDateString(), shift, streak: streakPast })); } catch (e) { /* full */ }
        renderRewards();
        renderPace();
        if ('open' in el.dataset) fitCard(); // content height may have changed
        return checkMilestones(t);
    }

    // Same dot colours as Monitor TSA (calls/monitor/_content.blade.php).
    const STATUS_DOTS = {
        login: '#10b981', ready_to_call: '#10b981', calling: '#ef4444', wrap_up: '#f97316', call_backs: '#14b8a6',
        break: '#facc15', lunch: '#92400e', coaching: '#3b82f6', dna_huddle: '#a855f7', huddle: '#38bdf8',
        others: '#64748b', logout: '#94a3b8', locked: '#b91c1c',
    };

    // "4m" / "1h 20m" in the current status.
    function statusFor(since) {
        const min = since ? Math.floor((Date.now() - new Date(since).getTime()) / 60000) : NaN;
        if (!(min >= 1)) return '';
        return ` · ${min < 60 ? `${min}m` : `${Math.floor(min / 60)}h ${min % 60}m`}`;
    }

    function renderTeam(t) {
        const esc = (v) => String(v).replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' })[c]);
        const all = t.rows || [];
        // TSD: only TSAs who came in today, whoever is on now first
        // (2026-12-28). The rest are named below the list, since their
        // targets still count. Partners have no status: everyone listed.
        const rows = all.filter((r) => !r.status || r.in_today)
            .sort((a, b) => (b.status?.on ?? 1) - (a.status?.on ?? 1));
        const absent = all.filter((r) => r.status && !r.in_today).map((r) => esc(r.name));
        $('dt-team').hidden = !all.length;
        // Partners: rows come grouped by partner, each group under a small heading.
        let lastGroup = null;
        $('dt-team').innerHTML = rows.map((r) => {
            const head = r.group && r.group !== lastGroup ? `<p class="dt-group">${esc(r.group)}</p>` : '';
            lastGroup = r.group || lastGroup;
            const wait = cheerWait[r.id];
            const needs = !r.hit && r.target > 0 && r.achieved / r.target >= 0.75;
            const cheer = CHEER_URL && r.id
                ? `<button type="button" class="dt-cheer" data-cheer-id="${r.id}" data-cheer-name="${esc(r.name)}"${needs ? ' data-needs' : ''}${wait ? ' disabled' : ''}`
                  + ` title="${wait ? `Cheered. Next cheer in ${wait} min` : needs ? `${esc(r.name)} is close. Send a cheer!` : `Cheer ${esc(r.name)}`}" aria-label="Cheer ${esc(r.name)}">📣</button>`
                : '';
            const st = r.status
                ? `<small><i style="background:${STATUS_DOTS[r.status.key] || '#94a3b8'}"></i>${esc(r.status.label)}${statusFor(r.status.since)}</small>`
                : '';
            return head + `<div data-name="${esc(r.name)}"${r.hit ? ' data-hit' : ''}${r.first ? ' data-first' : ''}${r.status && !r.status.on ? ' data-off' : ''}><span>${esc(r.name)}${st}</span><span>${peso(r.achieved)} / ${peso(r.target)}</span>${cheer}</div>`;
        }).join('') + (absent.length ? `<p class="dt-absent">Not logged in today: ${absent.join(', ')}. Target still counted.</p>` : '');
        // Shout-out for each TSA who hit since this admin last looked (2026-12-02).
        const fresh = announceHits(all.filter((r) => r.hit));
        fresh.forEach((name) => {
            [...$('dt-team').children].find((d) => d.dataset.name === name)?.setAttribute('data-new', '');
        });
        if (cheerFor) markActiveCheer();
        const missing = t.no_target || [];
        $('dt-warn').hidden = !missing.length;
        $('dt-warn').textContent = missing.length
            ? `Not counted (no Daily Target for this month in Projections): ${missing.join(', ')}`
            : '';
    }

    // Pace line, next tier, streak (2026-12-03). TSA bubble only. Pace: sales
    // so far ÷ hours worked × the 9-hour day, from her first status change.
    function renderPace() {
        const box = $('dt-pace');
        const t = state;
        const s = streakNow();
        s >= 2 ? (el.dataset.streak = '') : delete el.dataset.streak;
        $('dt-streak').textContent = s >= 2 ? `🔥${s}` : '';
        $('dt-streak').title = s >= 2 ? `${s} days in a row on target` : '';
        if (TEAM || !t || t.empty || !(t.target > 0)) { box.hidden = true; box.innerHTML = ''; return; }

        const lines = [];
        const ratio = (t.achieved / t.target) * 100;
        const next = TIERS.find((x) => x.at > ratio && x.at > 100 && t.hit);
        const goalTier = t.hit ? next : TIERS[0];
        const goal = goalTier ? t.target * goalTier.at / 100 : null;
        if (t.hit) {
            lines.push(next
                ? { text: `${peso(goal - t.achieved)} to ${next.icon} ${next.name} (${next.at}%)` }
                : { text: '👑 Legend! Every tier unlocked today.', tone: 'ahead' });
        }

        const start = shift?.start ? new Date(shift.start).getTime() : NaN;
        const hours = shift?.hours || 9;
        const now = Date.now();
        const end = start + hours * 3600e3;
        if (goal && start && now > start + 30 * 60e3 && now < end) {
            const projected = t.achieved / ((now - start) / (hours * 3600e3));
            const perHr = (goal - t.achieved) / ((end - now) / 3600e3);
            const ahead = projected >= goal;
            lines.push({
                tone: ahead ? 'ahead' : 'behind',
                text: ahead
                    ? `On pace for ${peso(projected)} 🔥 · ahead for ${peso(goal)}`
                    : `On pace for ${peso(projected)} · need ${peso(perHr)}/hr for ${peso(goal)}`,
            });
        }

        if (t.hit && firstToday) lines.push({ text: '👑 First on your team to hit today', tone: 'ahead' });
        if (!t.hit && streakPast >= 1) {
            lines.push({ text: streakPast >= 2 ? `🔥 Hit today to keep your ${streakPast}-day streak` : '🔥 Hit today for a 2-day streak' });
        }

        box.hidden = !lines.length;
        box.innerHTML = lines.map((l) => `<p${l.tone ? ` data-tone="${l.tone}"` : ''}>${l.text}</p>`).join('');
    }

    function tickUpdated() {
        if (!updatedAt) return;
        const s = Math.round((Date.now() - updatedAt) / 1000);
        $('dt-upd').textContent = s < 10 ? 'just now' : s < 60 ? `${s}s ago` : `${Math.round(s / 60)}m ago`;
    }

    // ── Rewards (2026-12-02): pick one after hitting the target ──────────
    function renderRewards() {
        const box = $('dt-rw');
        if (!box) return;
        const esc = (v) => String(v ?? '').replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' })[c]);
        const opts = rewards?.options || [];
        const claim = rewards?.claim || null;
        const sk = rewards?.streak || null; // streak reward (2026-12-07)
        const hasDaily = opts.length > 0 || !!claim;
        if (TEAM || !rewards || (!hasDaily && !sk)) { box.hidden = true; box.innerHTML = ''; return; }
        box.hidden = false;
        const hit = !!state?.hit;

        const list = (options, picked, kind) => `<div class="dt-rw-list">${options.map((o) => {
            const isPicked = picked?.reward_id === o.id;
            const side = isPicked ? '✓ Picked' : o.soldOut ? 'Taken' : (o.left !== null ? `${o.left} left` : '');
            return `<button type="button" class="dt-rw-opt" data-rw="${o.id}" data-rw-kind="${kind}"${isPicked ? ' data-picked' : ''}${o.soldOut && !isPicked ? ' disabled' : ''}>`
                + `<span class="dt-rw-txt"><b>${esc(o.name)}</b>${o.note ? `<small>${esc(o.note)}</small>` : ''}</span>`
                + `<span class="dt-rw-side">${side}</span></button>`;
        }).join('')}</div>`;

        let daily = '';
        if (hasDaily && !hit) {
            daily = `<div class="dt-rw-tease">🎁 Hit your target to pick a reward (${opts.length} to choose from)</div>`;
        } else if (hasDaily && !claim && opts.length && !giftOpened()) {
            daily = `<div class="dt-gift-wrap"><button type="button" class="dt-gift-btn" data-gift-open aria-label="Open your reward gift">${GIFT_SVG}<b>Tap to open your reward</b><small>${opts.length} reward${opts.length === 1 ? '' : 's'} inside</small></button></div>`;
        } else if (hasDaily) {
            const given = !!claim?.given;
            const head = given ? 'Your reward' : claim ? 'Your reward · tap to change' : '🎁 Pick your reward';
            daily = `<div class="dt-rw-h">${head}${claim && !given ? '<span>until it’s given</span>' : ''}</div>`
                + (given ? `<div class="dt-rw-given">✓ ${esc(claim.name)}, given. Enjoy!</div>` : list(opts, claim, 'daily'));
        }

        let streak = '';
        if (sk && !sk.reached && sk.next) {
            const n = sk.next.in;
            streak = !hit && n === 1
                ? `<div class="dt-rw-tease">🔥 Hit today for your ${sk.days}-day streak reward!</div>`
                : `<div class="dt-rw-tease">🔥 ${sk.days}-day streak reward: ${n} more day${n === 1 ? '' : 's'} on target</div>`;
        } else if (sk && sk.reached && !sk.claim && (sk.options || []).length && !streakGiftOpened()) {
            const n = sk.options.length;
            const dust = Array.from({ length: 8 }, (_, i) => `<i class="dt-dust" style="left:${8 + i * 12}%;animation-delay:${(i * 0.55).toFixed(2)}s"></i>`).join('');
            streak = `<div class="dt-sgift-wrap">${dust}<button type="button" class="dt-sgift-btn" data-sgift-open aria-label="Open your ${sk.days}-day streak gift">`
                + `<span class="dt-sg-tag">🔥 ${sk.days}-day streak</span>${streakGiftSvg(sk.days)}<b>Tap to open your streak reward</b>`
                + `<small>${n} reward${n === 1 ? '' : 's'} inside</small></button></div>`;
        } else if (sk && sk.reached) {
            const c = sk.claim;
            const given = !!c?.given;
            const head = given ? `🔥 Your ${sk.days}-day streak reward` : c ? `🔥 ${sk.days}-day streak reward · tap to change` : `🔥 ${sk.days}-day streak! Pick a streak reward`;
            streak = `<div class="dt-rw-h">${head}</div>`
                + (given ? `<div class="dt-rw-given">✓ ${esc(c.name)}, given. Enjoy!</div>` : list(sk.options || [], c, 'streak'));
        }

        box.innerHTML = daily + (daily && streak ? '<div class="dt-sk"></div>' : '') + streak;
        if (revealNext) { box.querySelectorAll('.dt-rw-list').forEach((l) => l.classList.add('dt-reveal')); revealNext = false; }
        if ('open' in el.dataset) fitCard();
    }

    // Gift box: lid pops off with sparkles, then the choices rise out of it.
    // streak = the premium streak gift: gold-only burst, twice the sparks, a flash.
    function openGift(btn, streak = false) {
        if (btn.classList.contains('is-opening')) return;
        btn.classList.add('is-opening');
        if (!reduceMotion) {
            const colors = streak ? ['#fde68a', '#f5c542', '#fff4c2', '#e0ad2c', '#fb7185'] : ['#facc15', '#f59e0b', '#10b981', '#ec4899', '#6366f1', '#14b8a6'];
            const count = streak ? 34 : 18;
            if (streak) {
                const flash = document.createElement('span');
                flash.className = 'dt-sgift-flash';
                btn.parentElement.appendChild(flash);
                setTimeout(() => flash.remove(), 800);
            }
            for (let i = 0; i < count; i++) {
                const sp = document.createElement('span');
                const a = (Math.PI * 2 * i) / count;
                const d = (streak ? 60 : 50) + Math.random() * (streak ? 50 : 30);
                sp.className = 'dt-spark';
                sp.style.background = colors[i % colors.length];
                sp.style.setProperty('--x', `${Math.cos(a) * d}px`);
                sp.style.setProperty('--y', `${Math.sin(a) * d - 20}px`);
                btn.parentElement.appendChild(sp);
                setTimeout(() => sp.remove(), 1000);
            }
        }
        try { localStorage.setItem(streak ? STREAK_GIFT_KEY : GIFT_KEY, '1'); } catch (e) { /* private mode */ }
        setTimeout(() => { revealNext = true; renderRewards(); }, reduceMotion ? 0 : (streak ? 720 : 560));
    }

    el.addEventListener('click', async (e) => {
        const gift = e.target.closest('[data-gift-open]');
        if (gift) { openGift(gift); return; }
        const sgift = e.target.closest('[data-sgift-open]');
        if (sgift) { openGift(sgift, true); return; }
        const opt = e.target.closest('[data-rw]');
        if (!opt || opt.disabled || !root.dataset.claimUrl) return;
        opt.disabled = true;
        try {
            const res = await fetch(root.dataset.claimUrl, {
                method: 'POST', credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '' },
                body: JSON.stringify({ reward_id: Number(opt.dataset.rw), kind: opt.dataset.rwKind || 'daily' }),
            });
            const json = await res.json().catch(() => ({}));
            if (res.ok) {
                rewards = json.rewards;
                renderRewards();
                const picked = opt.dataset.rwKind === 'streak' ? rewards?.streak?.claim : rewards?.claim;
                window.showToast?.(`${opt.dataset.rwKind === 'streak' ? '🔥' : '🎁'} ${picked?.name || 'Reward'} picked! An admin will hand it over.`, 'success');
            } else {
                window.showToast?.(json.message || 'Could not pick that reward. Try again.', 'error');
                refresh();
            }
        } catch (err) {
            window.showToast?.('Could not pick that reward. Try again.', 'error');
        } finally {
            opt.disabled = false;
        }
    });

    // ── Celebrations (2026-12-02: bigger hit moment, milestones, shout-outs) ─
    // Away = tab hidden or window not focused (Pancake, another app). A
    // celebration reached while away isn't marked seen, so it plays when they
    // come back (2026-12-03).
    const away = () => document.hidden || !document.hasFocus();
    let lastHits = [], lastPicks = [];
    function pop(added) {
        if (reduceMotion) return;
        btn.classList.remove('dt-pop'); void btn.offsetWidth; btn.classList.add('dt-pop');
        if (added) {
            const f = document.createElement('span');
            f.className = 'dt-float';
            f.textContent = `+${peso(added)}`;
            btn.appendChild(f);
            setTimeout(() => f.remove(), 1700);
        }
    }

    // Banner at the top centre: never blocks clicks, gone after ~4 s.
    function banner(kind, title, sub = '') {
        let box = document.getElementById('dt-banners');
        if (!box) {
            box = document.createElement('div');
            box.id = 'dt-banners';
            box.setAttribute('role', 'status');
            box.setAttribute('aria-live', 'polite');
            document.body.appendChild(box);
        }
        const b = document.createElement('div');
        b.className = 'dt-banner';
        b.dataset.kind = kind;
        b.innerHTML = '<b></b>' + (sub ? '<span></span>' : '');
        b.firstChild.textContent = title;
        if (sub) b.lastChild.textContent = sub;
        box.appendChild(b);
        setTimeout(() => b.remove(), 4500);
    }

    // Confetti falling across the whole screen for ~2.5 s.
    // gold: true (150%/200%), 'fire' (125% On fire, 2026-12-04), or false (100%).
    // Length grows with the tier (2026-12-04): pieces start over `spread`
    // seconds and each falls 1.6–3 s, so the burst lasts about spread + 3 s —
    // 3.5 s by default (100%/125%), 4.5 s at 150%, 6 s at 200%.
    // Reduce motion on (2026-12-04): still shown, but the pieces fade in and
    // out where they are — no falling or spinning — so nobody misses it
    // (office PCs often have Windows animations turned off).
    function confetti(gold = false, { pieces = 110, spread = 0.5 } = {}) {
        const colors = gold === 'fire'
            ? ['#ef4444', '#f97316', '#f59e0b', '#fb923c', '#dc2626', '#fde047']
            : gold
            ? ['#f59e0b', '#facc15', '#fde047', '#eab308', '#fbbf24', '#ffffff']
            : ['#10b981', '#14b8a6', '#f59e0b', '#f97316', '#6366f1', '#ec4899', '#facc15'];
        for (let i = 0; i < pieces; i++) {
            const c = document.createElement('span');
            c.className = reduceMotion ? 'dt-conf dt-conf-still' : 'dt-conf';
            if (reduceMotion) c.style.top = `${Math.random() * 70}vh`;
            c.style.left = `${Math.random() * 100}vw`;
            c.style.background = colors[i % colors.length];
            c.style.setProperty('--dur', `${1.6 + Math.random() * 1.4}s`);
            c.style.setProperty('--delay', `${Math.random() * spread}s`);
            c.style.setProperty('--drift', `${(Math.random() - 0.5) * 220}px`);
            c.style.setProperty('--spin', `${(Math.random() - 0.5) * 1440}deg`);
            if (i % 3 === 0) { c.style.width = '7px'; c.style.height = '7px'; c.style.borderRadius = '50%'; }
            document.body.appendChild(c);
            setTimeout(() => c.remove(), (spread + 3.1) * 1000);
        }
    }

    // 50% / 75% nudges, 100% big moment, 150% Beast mode: each once per day,
    // whether the upsell or a Pancake sync got them there. Admin bubble: the
    // team's 100% only. Returns the milestone celebrated now, or 0.
    function checkMilestones(t) {
        if (!t || t.empty || !(t.target > 0)) return 0;
        const ratio = (t.achieved / t.target) * 100;
        const levels = TEAM ? [100] : [200, 150, 125, 100, 75, 50];
        const level = levels.find((m) => ratio >= m) || 0;
        let done = 0;
        try { done = Number(localStorage.getItem(MS_KEY) || 0); } catch (e) { /* private mode */ }
        if (level <= done || away()) return 0;
        try { localStorage.setItem(MS_KEY, String(level)); } catch (e) { /* private mode */ }

        // Jumped past the target in one update (e.g. 90% → 130%, 2026-12-04):
        // play the 100% moment first (confetti, "You hit" banner, gift box),
        // then the tier she landed on once that confetti has fallen.
        if (level > 100 && done < 100) {
            celebrate(100, t);
            setTimeout(() => celebrate(level, t), 3800);
            return level;
        }
        celebrate(level, t);
        return level;
    }

    function celebrate(level, t) {
        if (level === 50) {
            banner('nudge', 'Halfway there 💪', `${peso(t.remaining)} to go for today's target`);
        } else if (level === 75) {
            banner('nudge', 'Almost there! 🔥', `Just ${peso(t.remaining)} to go`);
        } else if (level === 100) {
            pop(0);
            confetti();
            const pick = !TEAM && ((rewards?.options?.length && !rewards?.claim) || (rewards?.streak?.reached && !rewards?.streak?.claim));
            const streak = TEAM ? 0 : streakNow();
            const sub = pick ? '🎁 A gift is waiting in your bubble. Tap it!' : (t.hit_at ? `Reached at ${t.hit_at}` : 'Target reached');
            banner('hit', TEAM ? '🎯 Team target hit!' : `🎯 ${NAME ? `${NAME}, you` : 'You'} hit ${peso(t.target)} today!`,
                TEAM ? `${peso(t.achieved)} of ${peso(t.target)}` : streak >= 2 ? `${sub} · 🔥 ${streak} days in a row!` : sub);
            // Streak cheer at 3, 5, 10 and every 5 after (2026-12-03).
            if (streak === 3 || (streak >= 5 && streak % 5 === 0)) {
                setTimeout(() => banner('fire', `🔥 ${streak}-day streak!`, streak >= 10 ? 'Unstoppable. Keep it alive tomorrow.' : 'Keep it going tomorrow.'), 700);
            }
            if (pick) setTimeout(() => open(), 900);
        } else if (level === 125) {
            pop(0);
            confetti('fire');
            banner('fire', '🔥 On fire!', `125% of today's target: ${peso(t.achieved)} so far · next: ⚡ Beast mode`);
        } else if (level === 150) {
            pop(0);
            confetti(true, { pieces: 150, spread: 1.5 });
            banner('gold', '⚡ Beast mode!', `150% of today's target: ${peso(t.achieved)} so far · next: 👑 Legend`);
        } else if (level === 200) {
            pop(0);
            confetti(true, { pieces: 200, spread: 3 });
            banner('legend', '👑 LEGEND!', `200% of today's target: ${peso(t.achieved)} today`);
        }
    }

    // Admins: a TSA picked (or changed) a reward (2026-12-02). One banner per
    // new pick or change, remembered per browser per day.
    const PICKS_KEY = `dailyTarget.picks.${root.dataset.tsa}.${DAY}`;
    function announcePicks(picks) {
        lastPicks = picks;
        if (away()) return;
        let seen = {};
        try { seen = JSON.parse(localStorage.getItem(PICKS_KEY) || '{}'); } catch (e) { /* ignore */ }
        const fresh = picks.filter((p) => !p.given && seen[p.id] !== p.reward);
        picks.forEach((p) => { seen[p.id] = p.reward; });
        try { localStorage.setItem(PICKS_KEY, JSON.stringify(seen)); } catch (e) { /* ignore */ }
        if (!fresh.length) return;
        if (fresh.length === 1) {
            banner('team', `🎁 ${fresh[0].name} picked ${fresh[0].reward}`, `at ${fresh[0].at} · hand it over in Target Rewards`);
        } else {
            banner('team', `🎁 ${fresh.length} new reward picks`, fresh.map((p) => `${p.name}: ${p.reward}`).join(' · '));
        }
        if (!reduceMotion) { btn.classList.remove('dt-pop'); void btn.offsetWidth; btn.classList.add('dt-pop'); }
    }

    // Teammates who hit their target: one shout-out each, once per day.
    // Returns the names announced now.
    function announceHits(hits) {
        lastHits = hits;
        if (away()) return [];
        let seen = [];
        try { seen = JSON.parse(localStorage.getItem(SEEN_KEY) || '[]'); } catch (e) { /* ignore */ }
        const fresh = hits.filter((h) => !seen.includes(h.name));
        if (!fresh.length) return [];
        try { localStorage.setItem(SEEN_KEY, JSON.stringify([...seen, ...fresh.map((h) => h.name)])); } catch (e) { /* ignore */ }
        if (fresh.length === 1) {
            banner('team', fresh[0].first ? `👑 ${fresh[0].name} hit the daily target first today!` : `🎉 ${fresh[0].name} hit the daily target!`, fresh[0].hit_at ? `at ${fresh[0].hit_at}` : '');
        } else {
            banner('team', `🎉 ${fresh.length} teammates hit the daily target!`, fresh.map((h) => (h.first ? `👑 ${h.name}` : h.name)).join(', '));
        }
        if (!reduceMotion) { btn.classList.remove('dt-pop'); void btn.offsetWidth; btn.classList.add('dt-pop'); }

        return fresh.map((h) => h.name);
    }

    // 👑 First on her team to hit today: one banner, once per day (2026-12-03).
    const CROWN_KEY = `dailyTarget.crown.${root.dataset.tsa}.${DAY}`;
    function announceCrown() {
        if (TEAM || !firstToday || away()) return;
        try { if (localStorage.getItem(CROWN_KEY)) return; localStorage.setItem(CROWN_KEY, '1'); } catch (e) { return; }
        setTimeout(() => banner('gold', '👑 First to hit today!', 'You beat your whole team to it'), 700);
        renderPace();
    }

    // Slow stretch (2026-12-03): no sale for an hour during her shift, while
    // free to call (not on a call, break, lunch, huddle…) → one gentle
    // nudge toward the next step. At most once an hour.
    const NUDGE_KEY = `dailyTarget.nudge.${root.dataset.tsa}.${DAY}`;
    const NUDGE_OK = ['login', 'ready_to_call', 'call_backs'];
    function slowNudge() {
        const t = state;
        if (TEAM || !t || t.empty || !(t.target > 0) || away()) return;
        if (tsaStatus && !NUDGE_OK.includes(tsaStatus)) return;
        const start = shift?.start ? new Date(shift.start).getTime() : NaN;
        if (!start) return;
        const now = Date.now();
        const HOUR = 3600e3;
        if (now < start + HOUR || now > start + (shift.hours || 9) * HOUR) return;
        const last = Math.max(start, lastSaleAt ? new Date(lastSaleAt).getTime() : 0);
        if (now - last < HOUR) return;
        let prev = 0;
        try { prev = Number(localStorage.getItem(NUDGE_KEY) || 0); } catch (e) { return; }
        if (now - prev < HOUR) return;

        const ratio = (t.achieved / t.target) * 100;
        const step = t.hit
            ? TIERS.find((x) => x.at > ratio)
            : [{ at: 50, name: '50%' }, { at: 75, name: '75%' }, { at: 100, name: 'your target' }].find((x) => x.at > ratio);
        if (!step) return;
        try { localStorage.setItem(NUDGE_KEY, String(now)); } catch (e) { /* ignore */ }
        const mins = Math.floor((now - last) / 60e3);
        const ago = mins >= 120 ? `${Math.floor(mins / 60)} hrs` : '1 hr';
        const label = t.hit ? `${step.icon} ${step.name}` : step.name;
        banner('nudge', lastSaleAt ? `Last upsell was ${ago} ago` : 'No upsell yet today',
            `${peso(t.target * step.at / 100 - t.achieved)} more gets you to ${label} 💪`);
        pop(0);
    }

    // ── Admin cheers (2026-12-03) ─────────────────────────────────────────
    // Admin side: 📣 on a TSA's row opens one-tap cheers or her own words.
    const CHEER_PRESETS = (n) => [`🔥 Keep it up, ${n}!`, '💪 You’re close, push!', '🎯 You can hit it today!', '👏 Great job today!'];
    let cheerFor = null;
    function openCheerPick(id, name) {
        cheerFor = { id, name };
        const esc = (v) => String(v).replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' })[c]);
        const first = name.split(' ')[0];
        const box = $('dt-cpick');
        box.innerHTML = `<div class="dt-cpick-h">📣 Cheer ${esc(name)}<button type="button" data-cheer-close aria-label="Close">×</button></div>`
            + `<div class="dt-cpick-opts">${CHEER_PRESETS(first).map((m) => `<button type="button" data-cheer-msg="${esc(m)}">${esc(m)}</button>`).join('')}</div>`
            + `<form class="dt-cpick-own" data-cheer-form><input maxlength="80" placeholder="Or write your own…" aria-label="Your cheer"><button type="submit">Send</button></form>`;
        box.classList.remove('closing');
        box.hidden = false;
        box.style.animation = 'none'; void box.offsetWidth; box.style.animation = ''; // replay when switching TSA
        markActiveCheer();
        // Keep the card on screen as it grows, then bring the picker into view.
        let t0 = performance.now();
        const follow = () => { fitCard(); if (performance.now() - t0 < 360) requestAnimationFrame(follow); else box.scrollIntoView({ block: 'nearest', behavior: reduceMotion ? 'auto' : 'smooth' }); };
        requestAnimationFrame(follow);
    }
    function markActiveCheer() {
        $('dt-team').querySelectorAll('.dt-cheer').forEach((b) => (Number(b.dataset.cheerId) === cheerFor?.id ? b.setAttribute('data-active', '') : b.removeAttribute('data-active')));
    }
    function closeCheerPick() {
        cheerFor = null;
        markActiveCheer();
        const box = $('dt-cpick');
        if (box.hidden) return;
        const done = () => { box.hidden = true; box.innerHTML = ''; box.classList.remove('closing'); if ('open' in el.dataset) fitCard(); };
        if (reduceMotion) { done(); return; }
        box.classList.add('closing');
        setTimeout(done, 200);
    }
    async function sendCheer(message) {
        if (!cheerFor || !message.trim()) return;
        const to = cheerFor;
        closeCheerPick();
        try {
            const res = await fetch(CHEER_URL, {
                method: 'POST', credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '' },
                body: JSON.stringify({ tsa_id: to.id, message: message.trim() }),
            });
            const json = await res.json().catch(() => ({}));
            if (res.ok) {
                cheerWait[to.id] = 30;
                if (state?.team) renderTeam(state);
                window.showToast?.(`📣 Cheer sent to ${to.name}! She’ll see it right away, or when she’s back.`, 'success');
            } else {
                window.showToast?.(json.message || 'Could not send the cheer. Try again.', 'error');
            }
        } catch (e) {
            window.showToast?.('Could not send the cheer. Try again.', 'error');
        }
    }
    if (CHEER_URL) {
        el.addEventListener('click', (e) => {
            const b = e.target.closest('[data-cheer-id]');
            if (b && !b.disabled) {
                Number(b.dataset.cheerId) === cheerFor?.id ? closeCheerPick() : openCheerPick(Number(b.dataset.cheerId), b.dataset.cheerName);
                return;
            }
            if (e.target.closest('[data-cheer-close]')) { closeCheerPick(); return; }
            const m = e.target.closest('[data-cheer-msg]');
            if (m) sendCheer(m.dataset.cheerMsg);
        });
        el.addEventListener('submit', (e) => {
            if (!e.target.closest('[data-cheer-form]')) return;
            e.preventDefault();
            sendCheer(e.target.querySelector('input').value);
        });
    }

    // TSA side: a big animated moment, never while she's away — a cheer
    // waits on the server until it has played here, then is marked seen.
    function queueCheers(list) {
        (list || []).forEach((c) => { if (!cheerShown.has(c.id) && !cheerQueue.some((q) => q.id === c.id)) cheerQueue.push(c); });
        playCheers();
    }
    function playCheers() {
        if (TEAM || cheerPlaying || !cheerQueue.length || away()) return;
        // More than 3 waiting: one card listing them all; else one at a time.
        const batch = cheerQueue.length > 3 ? cheerQueue.splice(0) : [cheerQueue.shift()];
        batch.forEach((c) => cheerShown.add(c.id));
        cheerPlaying = true;
        showCheer(batch, () => { cheerPlaying = false; setTimeout(playCheers, 1500); });
        if (CHEER_SEEN_URL) {
            fetch(CHEER_SEEN_URL, {
                method: 'POST', credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '' },
                body: JSON.stringify({ ids: batch.map((c) => c.id) }),
            }).catch(() => { /* shown anyway; it may play once more on another page */ });
        }
    }
    function showCheer(batch, done) {
        const esc = (v) => String(v ?? '').replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' })[c]);
        const one = batch.length === 1 ? batch[0] : null;
        // Emoji stay in colour; only the words get the moving gradient.
        const shine = (m) => String(m).split(/(\p{Extended_Pictographic}(?:\uFE0F|\u200D\p{Extended_Pictographic})*)/u)
            .map((part, i) => (i % 2 ? part : part ? `<span class="g">${esc(part)}</span>` : '')).join('');
        // Pops up and goes on its own (2026-12-03: "no need to tap ... they
        // are in call"): never takes focus or clicks, the page keeps working.
        const life = one ? 3 : 4.5;
        const layer = document.createElement('div');
        layer.id = 'dt-cheer-layer';
        layer.setAttribute('role', 'status');
        layer.setAttribute('aria-live', 'polite');
        layer.innerHTML = `<div class="dt-ch-rays" aria-hidden="true"></div><div class="dt-ch-card" style="--life:${life}s">`
            + `<div class="dt-ch-mega" aria-hidden="true">📣</div>`
            + (one
                ? `<div class="dt-ch-from">${esc(one.from)} cheered you${NAME ? `, ${esc(NAME)}` : ''}!</div><div class="dt-ch-msg">${shine(one.message)}</div><div class="dt-ch-meta">${esc(one.from)} · ${esc(one.at)}</div>`
                : `<div class="dt-ch-from">While you were away</div><div class="dt-ch-msg"><span class="g">${batch.length} cheers for you!</span></div>`
                  + `<ul class="dt-ch-list">${batch.map((c) => `<li><small>${esc(c.from)} · ${esc(c.at)}</small>${esc(c.message)}</li>`).join('')}</ul>`)
            + `</div>`;
        document.body.appendChild(layer);
        const card = layer.querySelector('.dt-ch-card');
        if (!reduceMotion) {
            confetti();
            const colors = ['#8b5cf6', '#ec4899', '#f97316', '#facc15', '#10b981', '#6366f1'];
            for (let i = 0; i < 24; i++) {
                const sp = document.createElement('span');
                const a = (Math.PI * 2 * i) / 24;
                const d = 90 + Math.random() * 70;
                sp.className = 'dt-ch-spark';
                sp.style.background = colors[i % colors.length];
                sp.style.setProperty('--x', `${Math.cos(a) * d}px`);
                sp.style.setProperty('--y', `${Math.sin(a) * d}px`);
                sp.style.animationDelay = '.35s';
                card.appendChild(sp);
                setTimeout(() => sp.remove(), 1700);
            }
            pop(0);
        }
        let closed = false;
        const close = () => {
            if (closed) return;
            closed = true;
            layer.classList.add('out');
            setTimeout(() => { layer.remove(); done(); }, reduceMotion ? 0 : 350);
        };
        setTimeout(close, life * 1000);
    }

    // ── Data ───────────────────────────────────────────────────────────────
    try {
        const cached = JSON.parse(sessionStorage.getItem(CACHE_KEY) || 'null');
        if (cached && cached.d === new Date().toDateString()) {
            shift = cached.shift ?? null;
            streakPast = cached.streak ?? 0;
            render(cached.t);
        }
    } catch (e) { /* ignore */ }

    async function refresh() {
        try {
            const res = await fetch(ENDPOINT, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
            if (res.ok) {
                const json = await res.json();
                if (!TEAM) {
                    rewards = json.rewards ?? null;
                    shift = json.shift ?? null;
                    streakPast = Number(json.streak || 0);
                    firstToday = !!json.first;
                    lastSaleAt = json.last_sale_at ?? null;
                    tsaStatus = json.status ?? null;
                }
                if (TEAM) cheerWait = json.cheer_wait && typeof json.cheer_wait === 'object' ? json.cheer_wait : {};
                render(json.target);
                if (!TEAM && Array.isArray(json.team_hits)) announceHits(json.team_hits);
                if (!TEAM) { announceCrown(); slowNudge(); queueCheers(json.cheers); }

                if (TEAM && Array.isArray(json.reward_picks)) announcePicks(json.reward_picks);
            }
        } catch (e) { /* offline — keep the last figure */ }
    }

    // Called by calls.js right after a successful upsell, with fresh figures.
    if (!TEAM) window.announceDailyTarget = function (t, added) {
        if (added) lastSaleAt = new Date().toISOString();
        const milestone = render(t);
        if (!t) return;
        pop(added);
        const plus = added ? `+${peso(added)} upsell! ` : '';
        if (milestone) {
            // The milestone banner already says it.
        } else if (t.hit) {
            window.showToast?.(`${plus}${peso(t.over)} over today's target.`, 'success');
        } else {
            window.showToast?.(`${plus}${peso(t.remaining)} left to hit today's target.`, 'info');
        }
    };

    const start = () => refresh();
    'requestIdleCallback' in window ? requestIdleCallback(start, { timeout: 2000 }) : setTimeout(start, 300);
    setInterval(() => { if (!document.hidden) refresh(); tickUpdated(); if (state) { renderPace(); slowNudge(); } }, 60000);
    // Statuses change by the minute: keep them current while an admin looks.
    if (TEAM) setInterval(() => { if (!document.hidden && 'open' in el.dataset) refresh(); }, 15000);
    // Back from another tab/app: play anything missed, then catch up.
    let backTimer = 0;
    function onBack() {
        if (away()) return;
        clearTimeout(backTimer);
        backTimer = setTimeout(() => {
            if (state) checkMilestones(state);
            if (!TEAM) { announceHits(lastHits); announceCrown(); playCheers(); }
            else announcePicks(lastPicks);
            if (updatedAt && Date.now() - updatedAt > 60000) refresh();
        }, 400);
    }
    document.addEventListener('visibilitychange', onBack);
    window.addEventListener('focus', onBack);
}
