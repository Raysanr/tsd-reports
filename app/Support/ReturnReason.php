<?php

namespace App\Support;

use App\Models\Order;
use Illuminate\Support\Collection;

/**
 * Why a returned order came back (RTS / Delivered → Reasons, 2026-12-29).
 * Read from Pancake's returned_reason_name. On 2026-12-29, 900 of the 901
 * returned upsells since Oct 5 had one.
 *
 * orders.returned_reason: Pancake's own text, '' = checked and Pancake has
 * none, null = not returned, or not checked yet (BackfillReturnReasons).
 */
class ReturnReason
{
    /** Group => [label, pattern]. First match wins. Pancake has 50 or so
     *  reasons, several meaning the same thing. */
    private const GROUPS = [
        // One single choice in Pancake. Not proof of any of its six causes: J&T
        // had "No Reason to Reject without Opening the Box" on all 112 such
        // returns of Dec 1-28, 2026.
        'mixed'       => ['Customer refused the parcel, no reason given', '~^Wrong product/~i'],
        'unreachable' => ["Customer can't be reached or doesn't respond", '~cannot contact|unreachable|unresponsive~i'],
        'reschedule'  => ['Asked to reschedule', '~reschedule~i'],
        'seller'      => ["Seller's fault (fake, invalid or unclear order)", '~sellers? fault~i'],
        'waiting'     => ['Waiting for the delivery', '~waiting for the delivery~i'],
        'budget'      => ['No budget', '~no budget~i'],
        'away'        => ['Customer not in the area', '~not in (the )?area~i'],
        'mind'        => ['Changed their mind or canceled late', '~change of mind|late cancellation~i'],
        'courier'     => ['Courier or rider problem', '~riders? fault|rider.s fault|wrong route~i'],
        'other'       => ['Other reason (no details in Pancake)', '~^other reason$~i'],
    ];

    /** Always listed last, in this order. */
    private const LAST = [
        'small'     => 'Smaller reasons',
        'none'      => 'No reason in Pancake',
        'unchecked' => 'Not checked yet',
    ];

    public static function isReturned(?int $status): bool
    {
        return in_array($status, ExpectedIncomeCalculator::ACTUAL_STATUS_BUCKETS['actual_returns'], true);
    }

    /** What the order sync saves: null until the order is returned. */
    public static function fromRaw(array $raw): ?string
    {
        return self::isReturned(isset($raw['status']) ? (int) $raw['status'] : null) && array_key_exists('returned_reason_name', $raw)
            ? self::clean($raw['returned_reason_name'])
            : null;
    }

    public static function clean(mixed $name): string
    {
        return mb_substr(trim(preg_replace('/\s+/u', ' ', is_string($name) ? $name : '')), 0, 255);
    }

    public static function groupOf(?string $reason): string
    {
        if ($reason === null) {
            return 'unchecked';
        }
        if ($reason === '') {
            return 'none';
        }
        foreach (self::GROUPS as $key => [, $pattern]) {
            if (preg_match($pattern, $reason)) {
                return $key;
            }
        }

        return 'small';
    }

    /** Pancake's text without its folder names: "By shipping partner/CX FAULT/
     *  Rejected(Valid Proof) No Budget – Insufficient Cash" → "No Budget – Insufficient Cash". */
    public static function text(?string $reason): string
    {
        if ($reason === null || $reason === '') {
            return self::LAST[self::groupOf($reason)];
        }
        $text = preg_replace([
            '~^(By shipping partner|Customer.?s Fault 2\.0|Sellers Fault|Coor\. Shipped Parcel|Rider.?s or Courier.?s Fault)\s*/\s*~iu',
            '~^(CX ?FAULT|CS ?FAULT|SELLERS FAULT|RIDER.?S FAULT)\s*/\s*~iu',
            '~^Rejected\s*\(Valid Proof\)\s*-?\s*~iu',
        ], '', $reason);

        return ucfirst(str_replace('/', ', ', $text));
    }

    /** Short id of one exact reason, for its clickable row. */
    private static function idOf(?string $reason): string
    {
        return 'x' . substr(md5(self::text($reason)), 0, 10);
    }

    /** The returned orders behind a group's or one exact reason's row. */
    public static function filter(Collection $returned, string $key): Collection
    {
        return $returned->filter(fn (Order $o) => self::groupOf($o->returned_reason) === $key || self::idOf($o->returned_reason) === $key);
    }

    /**
     * Groups, most orders first, each with its exact Pancake reasons.
     *
     * @return Collection<int, array{key: string, label: string, qty: int, amount: float, share: float, reasons: Collection}>
     */
    public static function rows(Collection $returned): Collection
    {
        $total = max(1, $returned->count());
        $cell = fn (string $key, string $label, Collection $orders) => [
            'key' => $key, 'label' => $label, 'qty' => $orders->count(),
            'amount' => (float) $orders->sum(fn (Order $o) => $o->realUpsellAmount()),
            'share' => $orders->count() / $total * 100,
        ];
        $last = array_keys(self::LAST);

        return $returned->groupBy(fn (Order $o) => self::groupOf($o->returned_reason))
            ->map(function (Collection $orders, string $group) use ($cell) {
                $reasons = $orders->groupBy(fn (Order $o) => self::text($o->returned_reason))
                    ->map(fn (Collection $same, string $text) => $cell(self::idOf($same->first()->returned_reason), $text, $same))
                    ->sortByDesc('qty')->values();

                return $cell($group, self::GROUPS[$group][0] ?? self::LAST[$group], $orders)
                    // A single reason would only repeat its group's row, except
                    // 'mixed', whose name in Pancake is nothing like ours.
                    + ['reasons' => $reasons->count() > 1 || in_array($group, ['small', 'mixed'], true) ? $reasons : collect()];
            })
            ->sortBy(fn (array $row) => [array_search($row['key'], $last, true) === false ? 0 : 1 + array_search($row['key'], $last, true), -$row['qty']])
            ->values();
    }
}
