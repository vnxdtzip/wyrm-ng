<?php

namespace App\Services\Devices;

use App\Enums\DeviceAuthState;
use App\Enums\DeviceEventType;
use App\Enums\DeviceStatus;
use App\Models\Device;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Automatic enrollment (docs/ARCHITECTURE.md §2.1): a device presenting the
 * fleet enrollment key gets an individual credential and shows up in the
 * panel, with no pre-registration.
 *
 * - New device_uid: created and enrolled.
 * - Removed device: comes back as a new device (admin data cleared).
 * - Credential revoked by an administrator: enrolls again.
 * - Credential still valid: refused (409), so nobody who learns a device_uid
 *   can take over its identity. Releasing it takes "revoke credential".
 * - Blocked: refused (403).
 */
final class DeviceEnrollmentService
{
    /** At most one ENROLL_CONFLICT event per device in this window. */
    private const CONFLICT_EVENT_WINDOW_MINUTES = 15;

    /**
     * @param  array{enroll_key: string, device_uid: string, mac: string, chip_model?: ?string, chip_revision?: ?int, firmware_version?: ?string}  $data
     *
     * @throws EnrollmentRejected
     */
    public function enroll(array $data, ?string $sourceIp = null): EnrollmentResult
    {
        if (! $this->isValidKey($data['enroll_key'])) {
            throw EnrollmentRejected::invalidKey();
        }

        try {
            return $this->enrollWithKey($data, $sourceIp);
        } catch (UniqueConstraintViolationException) {
            // Two first-time requests for the same device_uid raced; the other one won.
            throw EnrollmentRejected::alreadyEnrolled();
        } catch (EnrollmentRejected $rejected) {
            // Recorded after the refused transaction rolled back.
            if ($rejected->errorCode === 'device_already_enrolled') {
                $this->recordConflict($data['device_uid'], $sourceIp);
            }
            throw $rejected;
        }
    }

    /**
     * @param  array{device_uid: string, mac: string, chip_model?: ?string, chip_revision?: ?int, firmware_version?: ?string}  $data
     */
    private function enrollWithKey(array $data, ?string $sourceIp): EnrollmentResult
    {
        return DB::transaction(function () use ($data, $sourceIp): EnrollmentResult {
            $existing = Device::withTrashed()->where('device_uid', $data['device_uid'])->lockForUpdate()->first();

            if ($existing?->status === DeviceStatus::Blocked) {
                throw EnrollmentRejected::deviceBlocked();
            }
            if ($existing !== null && ! $existing->trashed() && $existing->auth_state === DeviceAuthState::Authenticated) {
                throw EnrollmentRejected::alreadyEnrolled();
            }

            $returning = $existing !== null;
            $wasRemoved = $existing?->trashed() ?? false;
            $device = $existing ?? new Device(['device_uid' => $data['device_uid']]);

            if ($device->exists === false || $wasRemoved) {
                // New, or back after being removed: starts from scratch.
                $device->forceFill([
                    'name' => null,
                    'notes' => null,
                    'heartbeat_interval' => (int) config('rg.devices.heartbeat_interval'),
                    'max_sessions' => (int) config('rg.devices.default_max_sessions'),
                    'pool_enabled' => true,
                    'deleted_at' => null,
                ]);
            }

            $device->forceFill([
                'mac_address' => strtoupper($data['mac']),
                'chip_model' => $data['chip_model'] ?? null,
                'chip_revision' => $data['chip_revision'] ?? null,
                'firmware_version' => $data['firmware_version'] ?? null,
                'enrolled_at' => now(),
            ]);
            $secret = $device->issueSecret();

            // Maintenance survives re-enrollment; everything else waits for the first heartbeat.
            $previousStatus = $device->status === DeviceStatus::Maintenance
                ? null
                : $device->moveTo(DeviceStatus::Connecting);
            $device->save();

            $device->recordEvent(DeviceEventType::Enrolled, array_filter([
                're_enrollment' => $returning && ! $wasRemoved,
                'returned_after_removal' => $wasRemoved,
                'firmware_version' => $device->firmware_version,
                'source_ip' => $sourceIp,
            ], fn ($value) => $value !== null && $value !== false));
            if ($returning && $previousStatus !== null) {
                $device->recordStatusChange($previousStatus, data: ['reason' => 'enrollment']);
            }

            return new EnrollmentResult($device, $secret);
        });
    }

    private function isValidKey(string $presented): bool
    {
        $valid = false;
        foreach ((array) config('rg.devices.enroll_keys') as $key) {
            // No early exit: compare against every configured key.
            $valid = hash_equals((string) $key, $presented) || $valid;
        }

        return $valid;
    }

    /**
     * Lets the panel show that a device lost its credential and is trying to
     * come back, without letting repeated attempts flood the event log.
     */
    private function recordConflict(string $deviceUid, ?string $sourceIp): void
    {
        $device = Device::query()->where('device_uid', $deviceUid)->first();
        if ($device === null) {
            return;
        }
        $recent = $device->events()
            ->where('type', DeviceEventType::EnrollConflict->value)
            ->where('created_at', '>=', now()->subMinutes(self::CONFLICT_EVENT_WINDOW_MINUTES))
            ->exists();
        if (! $recent) {
            $device->recordEvent(DeviceEventType::EnrollConflict, array_filter(['source_ip' => $sourceIp]));
        }
    }
}
