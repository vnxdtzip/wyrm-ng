<?php

namespace App\Services\Devices;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * Enrollment refused. Rendered as {"error": "<code>"} with the status the agent
 * expects (docs/DEVICE-API.md).
 */
final class EnrollmentRejected extends RuntimeException
{
    private function __construct(public readonly string $errorCode, public readonly int $status)
    {
        parent::__construct($errorCode);
    }

    /** Wrong or missing fleet enrollment key (or automatic enrollment disabled). */
    public static function invalidKey(): self
    {
        return new self('invalid_enroll_key', 401);
    }

    /**
     * The device already holds a valid credential. Re-enrolling would hand a
     * new one to whoever asked, so it takes an administrator to revoke the
     * current credential first.
     */
    public static function alreadyEnrolled(): self
    {
        return new self('device_already_enrolled', 409);
    }

    public static function deviceBlocked(): self
    {
        return new self('device_blocked', 403);
    }

    public function render(): JsonResponse
    {
        return response()->json(['error' => $this->errorCode], $this->status);
    }
}
