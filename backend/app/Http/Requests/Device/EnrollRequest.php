<?php

namespace App\Http\Requests\Device;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * POST /api/v1/device/enroll — docs/DEVICE-API.md
 */
class EnrollRequest extends FormRequest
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
            'enroll_key' => ['required', 'string', 'max:256'],
            'device_uid' => ['required', 'string', 'regex:/^ESP32-[0-9A-F]{12}$/'],
            'mac' => ['required', 'string', 'regex:/^([0-9A-Fa-f]{2}:){5}[0-9A-Fa-f]{2}$/'],
            'chip_model' => ['nullable', 'string', 'max:32'],
            'chip_revision' => ['nullable', 'integer', 'min:0', 'max:65535'],
            'firmware_version' => ['nullable', 'string', 'max:32'],
        ];
    }

    /**
     * device_uid is derived from the MAC; reject inconsistent pairs.
     *
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }
                $macHex = strtoupper(str_replace(':', '', (string) $this->input('mac')));
                if ('ESP32-'.$macHex !== $this->input('device_uid')) {
                    $validator->errors()->add('mac', 'The MAC address does not match device_uid.');
                }
            },
        ];
    }
}
