<?php

namespace App\Enums;

/**
 * Panel roles. VIEWER is read-only; OPERATOR manages devices, clients and
 * proxy accounts; ADMIN can do everything, including managing users.
 */
enum UserRole: string
{
    case Admin = 'ADMIN';
    case Operator = 'OPERATOR';
    case Viewer = 'VIEWER';
}
