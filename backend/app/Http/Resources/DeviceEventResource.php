<?php

namespace App\Http\Resources;

use App\Models\DeviceEvent;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin DeviceEvent
 */
class DeviceEventResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type->value,
            'data' => $this->data,
            'performed_by' => $this->whenLoaded('performer', fn () => $this->performer === null ? null : [
                'id' => $this->performer->id,
                'name' => $this->performer->name,
            ]),
            'created_at' => $this->created_at,
        ];
    }
}
