<?php

namespace App\Http\Resources;

use App\Models\ProxySession;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ProxySession
 */
class ProxySessionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'protocol' => $this->protocol->value,
            'status' => $this->status->value,
            'account' => $this->whenLoaded('account', fn () => $this->account === null ? null : [
                'id' => $this->account->id,
                'username' => $this->account->username,
                'status' => $this->account->status->value,
                'deleted' => $this->account->trashed(),
                'client' => $this->account->relationLoaded('client') && $this->account->client !== null ? [
                    'id' => $this->account->client->id,
                    'name' => $this->account->client->name,
                ] : null,
            ]),
            'device' => $this->whenLoaded('device', fn () => $this->device === null ? null : [
                'id' => $this->device->id,
                'device_uid' => $this->device->device_uid,
                'name' => $this->device->name,
            ]),
            'source_ip' => $this->source_ip,
            'exit_ip' => $this->exit_ip,
            'destination' => $this->destination_host.':'.$this->destination_port,
            'destination_host' => $this->destination_host,
            'destination_port' => $this->destination_port,
            'started_at' => $this->started_at?->toIso8601String(),
            'ended_at' => $this->ended_at?->toIso8601String(),
            'duration_seconds' => $this->duration_seconds,
            'upload_bytes' => $this->upload_bytes,
            'download_bytes' => $this->download_bytes,
            'total_bytes' => $this->total_bytes,
            'termination_reason' => $this->termination_reason,
        ];
    }
}
