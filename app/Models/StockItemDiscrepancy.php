<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class StockItemDiscrepancy extends Model
{
    use HasUuids;

    protected $table = 'iomdms.stock_item_discrepancies';

    protected $primaryKey = 'discrepancy_id';

    public $incrementing = false;

    public $timestamps = false;

    protected $guarded = ['*'];

    /** @return BelongsTo<StockItem, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(StockItem::class, 'stock_item_id', 'item_id');
    }

    /** @return BelongsTo<User, $this> */
    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reported_by', 'user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by', 'user_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['reported_at' => 'immutable_datetime', 'recorded_at' => 'immutable_datetime', 'resolved_at' => 'immutable_datetime'];
    }
}
