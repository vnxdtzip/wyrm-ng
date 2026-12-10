<?php

namespace App\Http\Resources;

use App\Models\Client;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Client
 */
class ClientResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'public_ref' => $this->public_ref,
            'self_registered' => (bool) $this->self_registered,
            'name' => $this->name,
            'email' => $this->email,
            'document' => $this->document,
            'phone' => $this->phone,
            'status' => $this->status->value,
            'exit_mode' => $this->exit_mode?->value,
            'desired_bytes' => $this->desired_bytes,
            'notes' => $this->notes,
            'pending_request' => $this->whenLoaded('pendingProxyRequest', fn () => $this->pendingProxyRequest ? [
                'id' => $this->pendingProxyRequest->id,
                'gb' => (int) round($this->pendingProxyRequest->requested_bytes / 1073741824),
                'exit_mode' => $this->pendingProxyRequest->exit_mode,
                'created_at' => $this->pendingProxyRequest->created_at?->toIso8601String(),
            ] : null),
            'proxy_accounts_count' => $this->whenCounted('proxyAccounts'),
            'active_proxy_accounts_count' => $this->whenCounted('active_proxy_accounts'),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
