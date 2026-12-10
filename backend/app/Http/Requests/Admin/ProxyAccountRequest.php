<?php

namespace App\Http\Requests\Admin;

use App\Enums\OfflinePolicy;
use App\Enums\PoolScope;
use App\Enums\ProxyProtocol;
use App\Enums\RotationMode;
use App\Enums\SelectionMode;
use App\Models\Device;
use App\Models\ProxyAccount;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Create (POST) or update (PATCH) a proxy account (spec §6.2).
 *
 * The account is a data package: max_total_bytes (upload + download) is
 * required and there is no time validity. When the package is used up the
 * account becomes LIMIT_REACHED for good.
 */
class ProxyAccountRequest extends FormRequest
{
    private const MIN_TRAFFIC_LIMIT = 1024 * 1024;           // 1 MiB

    private const MAX_TRAFFIC_LIMIT = 100 * 1024 ** 4;       // 100 TiB

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $creating = $this->isCreating();
        $required = $creating ? 'required' : 'sometimes';
        $existingDevice = Rule::exists('devices', 'id')->whereNull('deleted_at');

        return [
            'description' => ['nullable', 'string', 'max:255'],
            'client_id' => ['nullable', 'integer', Rule::exists('clients', 'id')->whereNull('deleted_at')],

            'selection_mode' => [$required, Rule::enum(SelectionMode::class)],
            'fixed_device_id' => ['nullable', 'integer', $existingDevice],
            'offline_policy' => ['sometimes', Rule::enum(OfflinePolicy::class)],
            'pool_scope' => ['sometimes', Rule::enum(PoolScope::class)],
            'device_ids' => ['sometimes', 'array', 'max:1000'],
            'device_ids.*' => ['integer', 'distinct', $existingDevice],
            'excluded_device_ids' => ['sometimes', 'array', 'max:1000'],
            'excluded_device_ids.*' => ['integer', 'distinct', $existingDevice],
            'rotation_mode' => ['sometimes', Rule::enum(RotationMode::class)],
            'sticky_session_seconds' => ['nullable', 'integer', 'min:30', 'max:86400'],
            'max_sessions_per_device' => ['nullable', 'integer', 'min:1', 'max:1000'],

            // Access is API-only (gateway POST /v1/fetch); the per-proxy-protocol
            // selection was removed, so protocols is optional and ungated.
            'protocols' => ['sometimes', 'array'],
            'protocols.*' => ['distinct', Rule::enum(ProxyProtocol::class)],

            'max_total_bytes' => [$required, 'integer', 'min:'.self::MIN_TRAFFIC_LIMIT, 'max:'.self::MAX_TRAFFIC_LIMIT],
            'max_concurrent_sessions' => ['nullable', 'integer', 'min:1', 'max:10000'],

            'destination_policy' => ['nullable', 'array:allowed_ports,allowed_hosts,blocked_hosts'],
            'destination_policy.allowed_ports' => ['nullable', 'array', 'max:50'],
            'destination_policy.allowed_ports.*' => [
                'integer', 'between:1,65535', 'distinct',
                Rule::notIn(config('rg.proxy.blocked_ports')),
            ],
            'destination_policy.allowed_hosts' => ['nullable', 'array', 'max:200'],
            'destination_policy.allowed_hosts.*' => ['string', 'max:253', $this->hostRule(publicOnly: true)],
            'destination_policy.blocked_hosts' => ['nullable', 'array', 'max:200'],
            'destination_policy.blocked_hosts.*' => ['string', 'max:253', $this->hostRule(publicOnly: false)],

            // Creation only.
            'status' => [$creating ? 'sometimes' : 'prohibited', Rule::in(['ACTIVE', 'SUSPENDED'])],
            'password_length' => [
                $creating ? 'sometimes' : 'prohibited', 'integer',
                'between:'.config('rg.proxy.password_min_length').','.config('rg.proxy.password_max_length'),
            ],
            'password_symbols' => [$creating ? 'sometimes' : 'prohibited', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'destination_policy.allowed_ports.*.not_in' => 'Port :input is always blocked (SMTP).',
            'max_total_bytes.required' => 'Set the account data allowance.',
            'max_total_bytes.min' => 'The minimum data allowance is 1 MB.',
            'max_total_bytes.max' => 'The maximum data allowance is 100 TB.',
        ];
    }

    /**
     * Rules that depend on several fields and, on update, on the stored account.
     *
     * @return list<Closure>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $account = $this->account();
            $final = fn (string $key) => $this->exists($key) ? $this->input($key) : $account?->getAttribute($key);
            $enumValue = fn ($v) => $v instanceof \BackedEnum ? $v->value : $v;

            $mode = $enumValue($final('selection_mode'));
            if ($mode === SelectionMode::Fixed->value) {
                $this->validateFixedDevice($validator, $account, $final('fixed_device_id'));
            } else {
                $scope = $enumValue($final('pool_scope')) ?? PoolScope::All->value;
                $scopeChanged = $account === null
                    || $enumValue($account->pool_scope) !== $scope
                    || $enumValue($account->selection_mode) !== $mode;
                if ($scope === PoolScope::Selected->value && ($scopeChanged || $this->exists('device_ids')) && empty($this->input('device_ids'))) {
                    $validator->errors()->add('device_ids', 'Select the pool devices.');
                }
                if ($enumValue($final('rotation_mode')) === RotationMode::Sticky->value && $final('sticky_session_seconds') === null) {
                    $validator->errors()->add('sticky_session_seconds', 'Specify how long the persistent session keeps the device.');
                }
            }

            // Lowering the package to what was already used would end the
            // account for good; the operator cancels it explicitly instead.
            if ($account !== null && $this->filled('max_total_bytes')
                && $this->integer('max_total_bytes') <= $account->usedTotalBytes()) {
                $validator->errors()->add('max_total_bytes', 'The data allowance must be greater than what has already been used.');
            }
        }];
    }

    /**
     * Validated input with the destination policy normalized (null when empty).
     *
     * @return array<string, mixed>
     */
    public function accountData(): array
    {
        $data = $this->validated();

        if (array_key_exists('destination_policy', $data)) {
            $policy = array_filter(
                (array) $data['destination_policy'],
                fn ($value) => is_array($value) && $value !== [],
            );
            $data['destination_policy'] = $policy === [] ? null : $policy;
        }

        return $data;
    }

    protected function prepareForValidation(): void
    {
        $policy = $this->input('destination_policy');
        if (is_array($policy)) {
            foreach (['allowed_hosts', 'blocked_hosts'] as $key) {
                if (isset($policy[$key]) && is_array($policy[$key])) {
                    $policy[$key] = array_values(array_unique(array_filter(array_map(
                        fn ($host) => is_string($host) ? mb_strtolower(trim($host)) : $host,
                        $policy[$key],
                    ), fn ($host) => $host !== '')));
                }
            }
            $this->merge(['destination_policy' => $policy]);
        }
    }

    private function validateFixedDevice(Validator $validator, ?ProxyAccount $account, mixed $deviceId): void
    {
        if ($deviceId === null) {
            $validator->errors()->add('fixed_device_id', 'Select the device.');

            return;
        }

        // A device chosen now must be able to serve now (spec §5.3: "will select
        // an online ESP32"); an unchanged device is checked by the offline policy.
        $chosenNow = $account === null || (int) $account->fixed_device_id !== (int) $deviceId
            || $account->selection_mode !== SelectionMode::Fixed;
        if ($chosenNow && ! Device::query()->whereKey($deviceId)->serviceable()->exists()) {
            $validator->errors()->add(
                'fixed_device_id',
                'The device must be online and authenticated.',
            );
        }
    }

    private function hostRule(bool $publicOnly): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($publicOnly): void {
            if (! is_string($value)) {
                $fail('Invalid host.');

                return;
            }
            if (filter_var($value, FILTER_VALIDATE_IP) !== false) {
                if ($publicOnly && filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                    $fail("{$value} is a private or reserved address; these destinations are always blocked.");
                }

                return;
            }
            $domain = '/^(\*\.)?(?=.{1,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$/';
            if (preg_match($domain, $value) !== 1) {
                $fail("\"{$value}\" is not a domain (e.g. example.com or *.example.com) or a valid IP.");
            }
        };
    }

    private function account(): ?ProxyAccount
    {
        $account = $this->route('proxyAccount');

        return $account instanceof ProxyAccount ? $account : null;
    }

    private function isCreating(): bool
    {
        return $this->isMethod('POST');
    }
}
