<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $zone_id
 * @property string $zone_name
 * @property int $delivery_day
 */
#[Fillable(['zone_name', 'delivery_day'])]
class Zone extends Model
{
    use HasUuids;

    protected $table = 'iomdms.zones';

    protected $primaryKey = 'zone_id';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'delivery_day' => 'integer',
        ];
    }
}
