<?php

namespace App\Services\Devices;

use App\Models\Device;

final readonly class EnrollmentResult
{
    public function __construct(
        public Device $device,
        public string $plainSecret,
    ) {}
}
