<?php

namespace App\Services\Proxy;

use RuntimeException;

/**
 * The requested action does not apply to the account's current state (HTTP 409).
 */
final class ProxyAccountStateException extends RuntimeException {}
