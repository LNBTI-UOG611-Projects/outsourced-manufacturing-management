<?php

namespace App\Models;

use App\StockItemStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** @property StockItemStatus $status */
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
