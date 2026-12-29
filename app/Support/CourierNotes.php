<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/**
 * J&T's own notes on a returned order, which Pancake keeps in
 * partner.extend_update (RTS / Delivered → Reasons, 2026-12-29).
 *
 * orders.courier_reason: the reason of the last failed delivery, '' = none.
 * orders.failed_days: on how many days a delivery failed. Days, not notes:
 * J&T often logs one failure twice. Both null = not returned, or not checked.
 */
class CourierNotes
{
    /** J&T's wording => plain words. Anything else is shown as J&T wrote it. */
    private const TEXT = [
        '~No Reason to Reject without Opening~i' => 'Refused without opening, no reason given',
        '~call is Turned Off~i'                  => 'Phone turned off',
        '~No one Answers~i'                      => 'No one answered the phone',
    ];

    /** @return array{courier_reason: ?string, failed_days: ?int} */
    public static function fromRaw(array $raw): array
    {
        if (!ReturnReason::isReturned(isset($raw['status']) ? (int) $raw['status'] : null) || !array_key_exists('partner', $raw)) {
            return ['courier_reason' => null, 'failed_days' => null];
        }

        return self::read($raw);
    }

    /** Same, for an order already known to be returned. */
    public static function read(array $raw): array
    {
        $reasons = [];
        $days = [];
        foreach ((array) ($raw['partner']['extend_update'] ?? []) as $note) {
            if (!is_array($note) || !preg_match('/reason【(.+?)】/u', (string) ($note['note'] ?? ''), $match)) {
                continue;
            }
            // Two formats: update_at is UTC without saying so, updated_at has its own offset.
            $time = $note['update_at'] ?? $note['updated_at'] ?? null;
            $at = $time ? Carbon::parse($time, 'UTC')->setTimezone('Asia/Manila') : null;
            $reasons[$at?->timestamp ?? 0] = $match[1];
            $days[$at?->toDateString() ?? ''] = true;
        }
        ksort($reasons);

        return ['courier_reason' => ReturnReason::clean($reasons ? end($reasons) : null), 'failed_days' => min(255, count($days))];
    }

    /** "Phone turned off · failed on 2 days", or null when there is nothing to show. */
    public static function text(?string $reason, ?int $failedDays): ?string
    {
        if ($reason === null || $reason === '') {
            return null;
        }
        foreach (self::TEXT as $pattern => $plain) {
            if (preg_match($pattern, $reason)) {
                $reason = $plain;
                break;
            }
        }

        return rtrim($reason, ' .') . ($failedDays ? " · failed on {$failedDays} " . ($failedDays === 1 ? 'day' : 'days') : '');
    }
}
