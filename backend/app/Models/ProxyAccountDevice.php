<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Device rule of a RANDOM_POOL account (spec §11.2). With pool scope SELECTED
 * the enabled rows are the allowed devices; with scope ALL the disabled rows
 * are the devices excluded from the pool.
 */
#[Fillable(['device_id', 'enabled'])]
class ProxyAccountDevice extends Model
{
    protected function casts(): array
    {
        return ['enabled' => 'boolean'];
    }

    /** @return BelongsTo<Device, $this> */
    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class)->withTrashed();
    }
}
