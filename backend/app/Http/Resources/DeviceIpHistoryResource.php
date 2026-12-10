<?php

namespace App\Http\Resources;

use App\Models\DeviceIpHistory;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin DeviceIpHistory
 */
class DeviceIpHistoryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'public_ip' => $this->public_ip,
            'location' => [
                'country' => $this->geo_country,
                'region' => $this->geo_region,
                'city' => $this->geo_city,
                'latitude' => $this->geo_latitude,
                'longitude' => $this->geo_longitude,
                'asn_org' => $this->geo_asn_org,
            ],
            'first_seen_at' => $this->first_seen_at,
            'last_seen_at' => $this->last_seen_at,
            'heartbeat_count' => $this->heartbeat_count,
        ];
    }
}
