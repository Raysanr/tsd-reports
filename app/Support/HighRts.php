<?php

namespace App\Support;

use App\Models\Lead;
use App\Models\Order;

/**
 * HIGH RTS leads are never handed to a TSA automatically (explicit request,
 * 2026-10-26) — they stay Unassigned for a supervisor to decide. Pancake
 * marks these customers with an internal order note "HIGH RTS" (sometimes
 * "JHUN - HIGH RTS") and/or a "HIGH RTS" customer tag. Also a HIGH RTS
 * Pancake (Messenger) tag, customer.conversation_tags on the order — the
 * "Pancake tags:" row of the POS Customer card (2026-12-09) — but only if
 * the customer has a returned order: those chat tags pile up for months
 * (60-70 on one repeat buyer, #1410305), so on their own they held good
 * customers back (2026-12-27).
 */
class HighRts
{
    private const MARK = 'HIGH RTS';

    /** From a raw Pancake order payload: its note, its customer's tags, its
     *  customer's Pancake (conversation) tags, or its own order tags. */
    public static function inRawOrder(array $raw): bool
    {
        if (self::mentions($raw['note'] ?? null)) {
            return true;
        }
        // No count from Pancake = can't tell, so the chat tag still holds the lead.
        $returned = $raw['customer']['returned_order_count'] ?? null;
        $chatTags = $returned !== null && (int) $returned === 0 ? [] : (array) ($raw['customer']['conversation_tags'] ?? []);

        foreach (array_merge((array) ($raw['customer']['tags'] ?? []), $chatTags, (array) ($raw['tags'] ?? [])) as $tag) {
            if (self::mentions(is_array($tag) ? ($tag['name'] ?? $tag['text'] ?? null) : $tag)) {
                return true;
            }
        }

        return false;
    }

    /** A lead flagged at sync time, or whose synced order note or order
     *  tags say HIGH RTS. */
    public static function lead(Lead $lead): bool
    {
        if ($lead->high_rts) {
            return true;
        }
        $order = Order::where('pancake_order_id', $lead->pancake_order_id)->first(['note', 'raw_tags']);
        if ($order && (self::mentions($order->note) || collect($order->raw_tags ?? [])->contains(fn ($t) => self::mentions(is_array($t) ? ($t['name'] ?? null) : $t)))) {
            $lead->forceFill(['high_rts' => true])->saveQuietly();

            return true;
        }

        return false;
    }

    private static function mentions($text): bool
    {
        return is_string($text) && str_contains(strtoupper($text), self::MARK);
    }
}
