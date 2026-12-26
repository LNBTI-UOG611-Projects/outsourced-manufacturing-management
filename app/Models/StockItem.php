<?php

namespace App\Models;

use App\StockItemStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property StockItemStatus $status
 * @property int $progress_percent
 */
class StockItem extends Model
{
    use HasUuids;

    protected $table = 'iomdms.stock_items';

    protected $primaryKey = 'item_id';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $guarded = ['*'];

    /** @return BelongsTo<Stock, $this> */
    public function stock(): BelongsTo
    {
        return $this->belongsTo(Stock::class, 'stock_id', 'stock_id');
    }

    /** @return BelongsTo<NetType, $this> */
    public function netType(): BelongsTo
    {
        return $this->belongsTo(NetType::class, 'net_type_id', 'net_type_id');
    }

    /** @return HasMany<StockItemDiscrepancy, $this> */
    public function discrepancies(): HasMany
    {
        return $this->hasMany(StockItemDiscrepancy::class, 'stock_item_id', 'item_id');
    }

    public function eligibleForEarnings(): bool
    {
        return $this->status === StockItemStatus::Verified && $this->getRawOriginal('verified_at') !== null && $this->getRawOriginal('verified_by') !== null;
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'applied_unit_price' => 'decimal:2',
            'progress_percent' => 'integer',
            'status' => StockItemStatus::class,
            'completed_at' => 'immutable_datetime',
            'verified_at' => 'immutable_datetime',
        ];
    }
}
