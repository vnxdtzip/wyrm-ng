<?php

namespace App\Models;

use App\Enums\ProxyProtocol;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * Protocol enabled for an account (spec §11.3).
 */
#[Fillable(['protocol', 'enabled'])]
class ProxyAccountProtocol extends Model
{
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'protocol' => ProxyProtocol::class,
            'enabled' => 'boolean',
        ];
    }
}
