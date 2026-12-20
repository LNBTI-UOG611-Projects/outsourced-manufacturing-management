<?php

namespace App\Models;

use App\NetTypeStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $net_type_id
 * @property string $type_name
 * @property string $unit_mfg_price
 * @property NetTypeStatus $status
 */
#[Fillable(['type_name', 'unit_mfg_price'])]
class NetType extends Model
{
    use HasUuids;

    protected $table = 'iomdms.net_types';

    protected $primaryKey = 'net_type_id';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['unit_mfg_price' => 'decimal:2', 'status' => NetTypeStatus::class];
    }
}
