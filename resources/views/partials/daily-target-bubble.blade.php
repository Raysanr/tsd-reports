{{-- Daily Target bubble (2026-11-27) — floating progress bubble on every
     module; built by resources/js/daily-target.js (own Vite entry, see its
     header for why). A TSA sees her own target; an admin sees the whole
     team's total (2026-12-01, TsaDailyTarget::teamTotal()) — the partner
     TSAs' total vs Partners Projections while on Partners Data Management. --}}
@auth
    @if(auth()->user()->isAtLeastAdmin())
        @php $onPartners = \App\Support\DataSet::isPartners(); @endphp
        <div id="dailyTargetRoot" hidden
             data-endpoint="{{ route('calls.tsa-status.team-target', $onPartners ? ['dataset' => 'partners'] : []) }}"
             data-tsa="{{ $onPartners ? 'team-partners' : 'team' }}" data-team="1"
             data-label="{{ $onPartners ? 'Partners target today' : 'Team target today' }}"
             data-cheer-url="{{ route($onPartners ? 'calls.partner-cheers.send' : 'calls.cheers.send') }}"></div>
        @vite('resources/js/daily-target.js')
    @elseif(auth()->user()->tsa)
        <div id="dailyTargetRoot" hidden
             data-endpoint="{{ route('calls.tsa-status.own-target') }}"
             data-tsa="{{ auth()->user()->tsa_id }}"
             data-claim-url="{{ route('calls.target-rewards.claim') }}"
             data-cheer-seen-url="{{ route('calls.cheers.seen') }}"
             data-name="{{ \Illuminate\Support\Str::of(auth()->user()->tsa->display_name ?: auth()->user()->name)->before(' ') }}"></div>
        @vite('resources/js/daily-target.js')
    @endif
@endauth
