<?php

namespace App\Models;

use App\StockStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string $outside_worker_id
 * @property CarbonImmutable $week_start_date
 * @property string|null $net_type_id
 * @property int $planned_quantity
 * @property StockStatus $status
 */
#[Fillable(['outside_worker_id', 'week_start_date', 'planned_quantity'])]
class Stock extends Model
{
    use HasUuids;

    public const BUSINESS_TIMEZONE = 'Asia/Colombo';

    public const MAX_PLANNED_QUANTITY = 1000;

    protected $table = 'iomdms.stocks';

    protected $primaryKey = 'stock_id';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    /** @return HasMany<StockItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(StockItem::class, 'stock_id', 'stock_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'week_start_date' => 'immutable_date:Y-m-d',
            'planned_quantity' => 'integer',
            'status' => StockStatus::class,
        ];
    }
}
