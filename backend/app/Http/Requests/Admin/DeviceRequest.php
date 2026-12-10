<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Update a device (PATCH). Devices are never created here: they show up on
 * their own when they enroll with the fleet key.
 */
class DeviceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'device_uid' => ['prohibited'],
            'name' => ['nullable', 'string', 'max:255'],
            'heartbeat_interval' => ['sometimes', 'integer', 'min:10', 'max:600'],
            'max_sessions' => ['sometimes', 'integer', 'min:1', 'max:256'],
            'pool_enabled' => ['sometimes', 'boolean'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ];
    }
}
