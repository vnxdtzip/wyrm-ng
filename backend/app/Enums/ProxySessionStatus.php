<?php

namespace App\Enums;

enum ProxySessionStatus: string
{
    case Active = 'ACTIVE';
    case Closed = 'CLOSED';
}
