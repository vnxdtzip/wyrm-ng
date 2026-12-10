<?php

namespace App\Http\Controllers\Api\Device;

use App\Http\Controllers\Controller;
use App\Http\Requests\Device\EnrollRequest;
use App\Services\Devices\DeviceEnrollmentService;
use Illuminate\Http\JsonResponse;

/**
 * POST /api/v1/device/enroll
 */
class EnrollmentController extends Controller
{
    public function __invoke(EnrollRequest $request, DeviceEnrollmentService $enrollment): JsonResponse
    {
        $result = $enrollment->enroll($request->validated(), $request->ip());

        return response()->json([
            'device_uid' => $result->device->device_uid,
            'device_secret' => $result->plainSecret, // returned only here, never again
            'heartbeat_interval' => $result->device->heartbeat_interval,
        ], 201);
    }
}
