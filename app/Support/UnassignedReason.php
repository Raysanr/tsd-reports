<?php

namespace App\Support;

use App\Models\Lead;
use App\Models\Product;
use App\Models\RoundRobinState;
use App\Models\TsaShift;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Why a Call Tracker lead is still Unassigned (2027-01-02). Supervisors kept
 * reporting "not distributing" for leads that were waiting on setup or on a
 * busy TSA. Read-only, and it asks the same rules that hand leads out
 * (RoundRobinAssigner, AutoCall, SmartDistribution), in the same order as
 * SyncPancakeLeads::catchUpUnassignedLeads(), so the two can't disagree.
 */
class UnassignedReason
{
    /** Needs someone to do something; the rest clear up by themselves. */
    private const ACTION = 'action';
    private const WAIT = 'wait';

    /** @var array<int, array{all: Collection, online: Collection, free: Collection}> */
    private array $rosters = [];
    /** @var array<int, bool> */
    private array $capped = [];
    /** @var array<string, bool> */
    private array $canTake = [];

    /**
     * @param  iterable<Lead>  $leads
     * @return array<int, array{label: string, detail: string, action: bool}> by lead id, waiting leads only
     */
    public static function forLeads(iterable $leads): array
    {
        $self = new self();
        $reasons = [];
        foreach ($leads as $lead) {
            if ($lead->status === 'unassigned') {
                $reasons[$lead->id] = $self->reason($lead);
            }
        }

        return $reasons;
    }

    private function reason(Lead $lead): array
    {
        if ($lead->high_rts) {
            return $this->make('High RTS', 'Customer is marked HIGH RTS, so it is never auto-assigned. Assign it by hand if needed.', self::ACTION);
        }
        if (! $lead->product) {
            return $this->make('Product not set up', 'This item is not in Product Management. Add it there and tick its TSAs.', self::ACTION);
        }
        if ($lead->pancake_created_at?->lt(Carbon::now('Asia/Manila')->startOfDay())) {
            return $this->make('From an earlier day', "Only today's leads are auto-assigned. Assign this one by hand.", self::ACTION);
        }

        $roster = $this->roster($lead->product);
        if ($roster['all']->isEmpty()) {
            return $this->make('No TSA ticked', 'No active TSA handles this product. Tick one in TSA Management.', self::ACTION);
        }
        if ($roster['online']->isEmpty()) {
            return $this->make('No TSA online', 'Handles this product: ' . $this->names($roster['all']) . '.', self::WAIT);
        }
        if ($roster['free']->isEmpty()) {
            return $this->make('Daily limit reached', 'Everyone online for this product is at their daily lead limit: ' . $this->names($roster['online']) . '.', self::ACTION);
        }

        $hot = AutoCall::isHot($lead);
        if ($roster['free']->contains(fn (TsaShift $tsa) => $this->canTake($tsa, $hot))) {
            return $this->soon();
        }
        if ($roster['free']->every(fn (TsaShift $tsa) => AutoCall::isOn($tsa))) {
            return $this->make('TSA busy', 'Goes to the first one who is Ready with no lead waiting: ' . $this->names($roster['free']) . '.', self::WAIT);
        }

        $since = RoundRobinState::where('product_id', $lead->product_id)->first()?->roster_available_since;
        $opensAt = $since?->copy()->addMinutes(RoundRobinAssigner::GAP_BUFFER_MINUTES);
        if ($opensAt?->isFuture()) {
            return $this->make('Waiting for the team', 'Held so more TSAs can log in first. Goes out at ' . $opensAt->timezone('Asia/Manila')->format('g:i A') . '.', self::WAIT);
        }

        return $this->soon();
    }

    private function soon(): array
    {
        return $this->make('Assigning soon', 'A TSA is available. It goes out on the next sync, usually within a minute or two.', self::WAIT);
    }

    private function roster(Product $product): array
    {
        return $this->rosters[$product->id] ??= (function () use ($product) {
            $all = SmartDistribution::rosterQuery($product)->where('active', true)->get();
            $online = $all->whereIn('status', RoundRobinAssigner::ELIGIBLE_STATUSES)->values();

            return [
                'all'    => $all,
                'online' => $online,
                'free'   => $online->reject(fn (TsaShift $tsa) => $this->capped[$tsa->id] ??= $tsa->hasReachedDailyCap())->values(),
            ];
        })();
    }

    private function canTake(TsaShift $tsa, bool $hot): bool
    {
        return $this->canTake[$tsa->id . ($hot ? ':hot' : '')] ??= AutoCall::canTakeNewLead($tsa, $hot);
    }

    /** "Hannah (Calling), Gemma (Break) and 3 more" */
    private function names(Collection $tsas): string
    {
        $shown = $tsas->take(4)->map(fn (TsaShift $t) => $t->display_name . ' (' . (TsaShift::STATUSES[$t->status]['label'] ?? $t->status) . ')')->implode(', ');

        return $shown . ($tsas->count() > 4 ? ' and ' . ($tsas->count() - 4) . ' more' : '');
    }

    private function make(string $label, string $detail, string $kind): array
    {
        return ['label' => $label, 'detail' => $detail, 'action' => $kind === self::ACTION];
    }
}
