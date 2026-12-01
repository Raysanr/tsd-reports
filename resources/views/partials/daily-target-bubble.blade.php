{{-- Daily Target bubble (2026-11-27) — floating progress bubble on every
     module; built by resources/js/daily-target.js (own Vite entry, see its
     header for why). A TSA sees her own target; an admin sees the whole
     team's total (2026-12-01, TsaDailyTarget::teamTotal()). --}}
@auth
    @if(auth()->user()->isAtLeastAdmin())
        <div id="dailyTargetRoot" hidden
             data-endpoint="{{ route('calls.tsa-status.team-target') }}"
             data-tsa="team" data-team="1"></div>
        @vite('resources/js/daily-target.js')
    @elseif(auth()->user()->tsa)
        <div id="dailyTargetRoot" hidden
             data-endpoint="{{ route('calls.tsa-status.own-target') }}"
             data-tsa="{{ auth()->user()->tsa_id }}"></div>
        @vite('resources/js/daily-target.js')
    @endif
@endauth
