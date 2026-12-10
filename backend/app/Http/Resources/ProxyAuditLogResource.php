<?php

namespace App\Http\Resources;

use App\Models\ProxyAuditLog;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ProxyAuditLog
 */
class ProxyAuditLogResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'action' => $this->action->value,
            'metadata' => $this->metadata ?? (object) [],
            'performed_by' => $this->whenLoaded('performer', fn () => $this->performer?->name),
            'ip_address' => $this->ip_address,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
