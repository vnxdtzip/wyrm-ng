<?php

namespace App\Enums;

/**
 * Proxy modes, enabled individually per account (spec §5.2, §11.3).
 */
enum ProxyProtocol: string
{
    case Http = 'HTTP';
    case Connect = 'CONNECT';
    case Socks5 = 'SOCKS5';
}
