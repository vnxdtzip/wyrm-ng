<?php

namespace App\Enums;

enum ClientStatus: string
{
    case Pending = 'PENDING';   // self-registered, no proxy allocated yet
    case Active = 'ACTIVE';
    case Inactive = 'INACTIVE';
}
