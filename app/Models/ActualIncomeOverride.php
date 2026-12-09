<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One Actual Income card's typed overrides — see the
 *  create_actual_income_overrides_table migration. FIELDS are applied
 *  before derive() (as *_adj deltas); `lines` holds every other typed line
 *  (Gross Sales … every Operating Cost), applied after it — see
 *  App\Support\ActualIncomeOverrides::adjustmentsFor(). */
class ActualIncomeOverride extends Model
{
    public const FIELDS = ['number_of_orders', 'product_cost', 'fulfillment_fee'];

    /** Top-level P&L lines editable via `lines` (plus every Selling and
     *  Operating Costs row key except FIELDS). */
    public const TOP_LINES = ['gross_sales', 'cancelled', 'unfulfilled', 'fulfilled', 'returns', 'delivered', 'tax_allocation'];

    protected $fillable = ['product_id', 'tsa_id', 'entry_date', 'number_of_orders', 'product_cost', 'fulfillment_fee', 'lines'];

    protected $casts = [
        'entry_date' => 'date',
        'number_of_orders' => 'float',
        'product_cost' => 'float',
        'fulfillment_fee' => 'float',
        'lines' => 'array',
    ];

    /** The typed value for $key, from its column or `lines`; null = automatic. */
    public function typed(string $key): ?float
    {
        if (in_array($key, self::FIELDS, true)) {
            return $this->{$key};
        }
        $lines = $this->lines ?? [];

        return array_key_exists($key, $lines) && $lines[$key] !== null ? (float) $lines[$key] : null;
    }
}
