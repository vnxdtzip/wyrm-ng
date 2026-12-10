<?php

namespace App\Http\Resources;

use App\Enums\SelectionMode;
use App\Models\ProxyAccount;
use App\Models\ProxyAccountDevice;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Never includes the password or its hash. The plaintext password is added
 * by the controller only to the creation / rotation response.
 *
 * @mixin ProxyAccount
 */
class ProxyAccountResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $pool = $this->selection_mode === SelectionMode::RandomPool;

        return [
            'id' => $this->id,
            'username' => $this->username,
            'description' => $this->description,
            'client' => $this->whenLoaded('client', fn () => $this->client === null ? null : [
                'id' => $this->client->id,
                'name' => $this->client->name,
            ]),
            'status' => $this->status->value,
            'status_reason' => $this->status_reason,
            'suspension_source' => $this->suspension_source?->value,
            'status_changed_at' => $this->status_changed_at?->toIso8601String(),

            'selection_mode' => $this->selection_mode->value,
            'fixed_device' => $this->whenLoaded('fixedDevice', fn () => $this->fixedDevice === null ? null : [
                'id' => $this->fixedDevice->id,
                'device_uid' => $this->fixedDevice->device_uid,
                'name' => $this->fixedDevice->name,
                'status' => $this->fixedDevice->status->value,
                'public_ip' => $this->fixedDevice->public_ip,
                'deleted' => $this->fixedDevice->trashed(),
            ]),
            'offline_policy' => $pool ? null : $this->offline_policy->value,
            'pool' => $pool ? [
                'scope' => $this->pool_scope->value,
                'rotation_mode' => $this->rotation_mode->value,
                'sticky_session_seconds' => $this->sticky_session_seconds,
                'max_sessions_per_device' => $this->max_sessions_per_device,
                // SELECTED: the allowed devices. ALL: the devices excluded from the pool.
                'devices' => $this->whenLoaded('deviceRules', fn () => $this->ruleDevices(true)),
                'excluded_devices' => $this->whenLoaded('deviceRules', fn () => $this->ruleDevices(false)),
            ] : null,

            'protocols' => $this->whenLoaded('protocols', fn () => $this->enabledProtocols()),

            'limits' => [
                // Data package, upload + download. Used up = account ends for good.
                'max_total_bytes' => $this->max_total_bytes,
                'max_concurrent_sessions' => $this->max_concurrent_sessions,
            ],
            'destination_policy' => [
                'allowed_ports' => $this->destination_policy['allowed_ports'] ?? null,
                'allowed_hosts' => $this->destination_policy['allowed_hosts'] ?? [],
                'blocked_hosts' => $this->destination_policy['blocked_hosts'] ?? [],
                'default_ports' => config('rg.proxy.default_ports'),
            ],
            'usage' => [
                'upload_bytes' => $this->used_upload_bytes,
                'download_bytes' => $this->used_download_bytes,
                'total_bytes' => $this->usedTotalBytes(),
                'remaining_bytes' => $this->remainingBytes(),
                'seconds' => $this->used_seconds,
                'last_used_at' => $this->last_used_at?->toIso8601String(),
                'active_sessions' => $this->whenCounted('active_sessions'),
            ],

            'created_by' => $this->whenLoaded('creator', fn () => $this->creator?->name),
            'credentials_rotated_at' => $this->credentials_rotated_at?->toIso8601String(),
            'revoked_at' => $this->revoked_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function ruleDevices(bool $enabled): array
    {
        return $this->deviceRules
            ->where('enabled', $enabled)
            ->map(fn (ProxyAccountDevice $rule) => [
                'id' => $rule->device_id,
                'device_uid' => $rule->device?->device_uid,
                'name' => $rule->device?->name,
                'status' => $rule->device?->status->value,
            ])->values()->all();
    }
}
