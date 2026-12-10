<?php

namespace App\Services\Proxy;

use App\Enums\OfflinePolicy;
use App\Enums\PoolScope;
use App\Enums\ProxyAccountStatus;
use App\Enums\ProxyAuditAction;
use App\Enums\RotationMode;
use App\Enums\SelectionMode;
use App\Enums\SuspensionSource;
use App\Models\Device;
use App\Models\ProxyAccount;
use App\Models\ProxyAuditLog;
use App\Models\ProxySession;
use App\Services\Gateway\GatewayControl;
use App\Support\Secrets;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

/**
 * Every change to a proxy account goes through here: it keeps the status
 * consistent with the data package and the fixed device, writes the audit
 * trail and tells the gateway right after the database commit.
 *
 * An account is a data package (max_total_bytes, upload + download) with no
 * time validity. Status rules:
 *   REVOKED, LIMIT_REACHED   final: nothing brings the account back.
 *   otherwise, in order:     LIMIT_REACHED when the package is used up
 *                              (sessions are always closed),
 *                            SUSPENDED (MANUAL) kept until an operator reactivates,
 *                            SUSPENDED (DEVICE) for FIXED + offline policy SUSPEND
 *                              while the device cannot serve,
 *                            ACTIVE.
 */
class ProxyAccountManager
{
    /** Configuration attributes copied from validated input. */
    private const CONFIG_FIELDS = [
        'client_id', 'description', 'selection_mode', 'fixed_device_id', 'pool_scope', 'rotation_mode',
        'max_sessions_per_device', 'sticky_session_seconds', 'offline_policy', 'max_total_bytes',
        'max_concurrent_sessions', 'destination_policy',
    ];

    public function __construct(private readonly GatewayControl $gateway) {}

    /**
     * @param  array<string, mixed>  $data  validated input (see ProxyAccountRequest)
     */
    public function create(array $data, AuditContext $ctx): IssuedAccount
    {
        $password = $this->newPassword($data['password_length'] ?? null, (bool) ($data['password_symbols'] ?? false));

        $account = DB::transaction(function () use ($data, $ctx, $password): ProxyAccount {
            $account = new ProxyAccount;
            $account->fill(array_intersect_key($data, array_flip(self::CONFIG_FIELDS)));
            $this->normalizeMode($account);

            $manualSuspension = ($data['status'] ?? ProxyAccountStatus::Active->value) === ProxyAccountStatus::Suspended->value;
            $account->forceFill([
                'username' => $this->newUsername(),
                'password_hash' => $this->hashPassword($password),
                'created_by' => $ctx->user?->id,
                'status' => $manualSuspension ? ProxyAccountStatus::Suspended : ProxyAccountStatus::Active,
                'suspension_source' => $manualSuspension ? SuspensionSource::Manual : null,
                'status_changed_at' => now(),
            ]);
            $this->applyResolvedStatus($account);
            $account->save();

            $this->syncProtocols($account, $data['protocols'] ?? []);
            $this->syncDeviceRules($account, $data, force: true);

            $this->audit($account, ProxyAuditAction::Created, $ctx, [
                'selection_mode' => $account->selection_mode->value,
                'fixed_device_id' => $account->fixed_device_id,
                'status' => $account->status->value,
            ]);

            return $account;
        });

        $this->notify($account, ProxyAuditAction::Created, terminateSessions: false);

        return new IssuedAccount($account, $password);
    }

    /**
     * @param  array<string, mixed>  $data  validated input
     */
    public function update(ProxyAccount $account, array $data, AuditContext $ctx): ProxyAccount
    {
        $this->assertNotFinal($account);

        DB::transaction(function () use ($account, $data, $ctx): void {
            $account->fill(array_intersect_key($data, array_flip(self::CONFIG_FIELDS)));
            $this->normalizeMode($account);
            $changed = array_keys($account->getDirty());

            if (array_key_exists('protocols', $data) && $this->syncProtocols($account, $data['protocols'])) {
                $changed[] = 'protocols';
            }
            if ($this->syncDeviceRules($account, $data)) {
                $changed[] = 'devices';
            }

            $transition = $this->applyResolvedStatus($account);
            $account->save();

            if ($changed !== []) {
                $this->audit($account, ProxyAuditAction::Updated, $ctx, ['fields' => array_values(array_unique($changed))]);
            }
            $this->auditTransition($account, $transition, $ctx);
        });

        $this->notify($account, ProxyAuditAction::Updated, terminateSessions: $this->shouldTerminateOnStatus($account));

        return $account;
    }

    public function suspend(ProxyAccount $account, ?string $reason, bool $terminateSessions, AuditContext $ctx): ProxyAccount
    {
        $this->assertNotFinal($account);

        DB::transaction(function () use ($account, $reason, $terminateSessions, $ctx): void {
            $from = $account->status;
            $account->forceFill([
                'status' => ProxyAccountStatus::Suspended,
                'suspension_source' => SuspensionSource::Manual,
                'status_reason' => $reason,
                'status_changed_at' => now(),
            ])->save();

            $this->audit($account, ProxyAuditAction::Suspended, $ctx, [
                'from' => $from->value,
                'reason' => $reason,
                'terminate_sessions' => $terminateSessions,
            ]);
        });

        $this->notify($account, ProxyAuditAction::Suspended, $terminateSessions);

        return $account;
    }

    public function reactivate(ProxyAccount $account, AuditContext $ctx): ProxyAccount
    {
        $this->assertNotFinal($account);
        if ($account->status !== ProxyAccountStatus::Suspended) {
            throw new ProxyAccountStateException('The account is not suspended.');
        }

        DB::transaction(function () use ($account, $ctx): void {
            $account->forceFill(['suspension_source' => null, 'status_reason' => null]);
            $account->status = ProxyAccountStatus::Active;
            $transition = $this->applyResolvedStatus($account);
            $account->status_changed_at = now();
            $account->save();

            $this->audit($account, ProxyAuditAction::Reactivated, $ctx, ['to' => $account->status->value]);
            $this->auditTransition($account, $transition, $ctx);
        });

        // The package may have run out while suspended: then the account ends here.
        $this->notify($account, ProxyAuditAction::Reactivated, $this->shouldTerminateOnStatus($account));

        return $account;
    }

    /**
     * Cancels the account permanently (spec §9): the gateway refuses new
     * logins and closes every session of the account.
     */
    public function revoke(ProxyAccount $account, ?string $reason, AuditContext $ctx): ProxyAccount
    {
        if ($account->status === ProxyAccountStatus::Revoked) {
            return $account;
        }
        $this->assertNotFinal($account);

        DB::transaction(function () use ($account, $reason, $ctx): void {
            $from = $account->status;
            $account->forceFill([
                'status' => ProxyAccountStatus::Revoked,
                'suspension_source' => null,
                'status_reason' => $reason,
                'status_changed_at' => now(),
                'revoked_at' => now(),
            ])->save();

            $this->audit($account, ProxyAuditAction::Revoked, $ctx, ['from' => $from->value, 'reason' => $reason]);
        });

        $this->notify($account, ProxyAuditAction::Revoked, terminateSessions: true);

        return $account;
    }

    public function delete(ProxyAccount $account, AuditContext $ctx): void
    {
        DB::transaction(function () use ($account, $ctx): void {
            if ($account->status !== ProxyAccountStatus::Revoked) {
                $account->forceFill([
                    'status' => ProxyAccountStatus::Revoked,
                    'suspension_source' => null,
                    'status_changed_at' => now(),
                    'revoked_at' => now(),
                ])->save();
            }
            $this->audit($account, ProxyAuditAction::Deleted, $ctx);
            $account->delete();
        });

        $this->notify($account, ProxyAuditAction::Deleted, terminateSessions: true);
    }

    /**
     * Replaces the password (and the username unless kept). The old
     * credentials stop working at once; sessions opened with them are closed
     * when $terminateSessions is true.
     */
    public function rotateCredentials(
        ProxyAccount $account,
        bool $keepUsername,
        ?int $passwordLength,
        bool $passwordSymbols,
        bool $terminateSessions,
        AuditContext $ctx,
    ): IssuedAccount {
        $this->assertNotFinal($account);

        $password = $this->newPassword($passwordLength, $passwordSymbols);
        $oldUsername = $account->username;

        DB::transaction(function () use ($account, $keepUsername, $password, $ctx, $oldUsername): void {
            $account->forceFill([
                'username' => $keepUsername ? $account->username : $this->newUsername(),
                'password_hash' => $this->hashPassword($password),
                'credentials_rotated_at' => now(),
            ])->save();

            $this->audit($account, ProxyAuditAction::CredentialsRotated, $ctx, [
                'old_username' => $oldUsername,
                'new_username' => $account->username,
            ]);
        });

        $this->notify($account, ProxyAuditAction::CredentialsRotated, $terminateSessions, [$oldUsername]);

        return new IssuedAccount($account, $password);
    }

    /**
     * Asks the gateway to close every active session of the account. The
     * gateway closes them and records ended_at / termination_reason.
     */
    public function terminateSessions(ProxyAccount $account, AuditContext $ctx): int
    {
        $active = $account->activeSessionCount();
        $this->audit($account, ProxyAuditAction::SessionsTerminated, $ctx, ['active_sessions' => $active]);
        $this->notify($account, ProxyAuditAction::SessionsTerminated, terminateSessions: true);

        return $active;
    }

    public function terminateSession(ProxySession $session, AuditContext $ctx): void
    {
        $this->audit($session->account, ProxyAuditAction::SessionsTerminated, $ctx, ['session_id' => $session->id]);
        $this->gateway->publish('session.terminate', [
            'session_id' => $session->id,
            'account_id' => $session->proxy_account_id,
            'reason' => 'ADMIN',
        ]);
    }

    /**
     * Re-evaluates the automatic status (scheduler, every 30 s): package used
     * up, fixed device unavailable or back.
     *
     * @param  array<int, true>|null  $serviceableDevices  ids of devices able to serve, precomputed for batches
     * @return bool whether the status changed
     */
    public function enforce(ProxyAccount $account, ?array $serviceableDevices = null): bool
    {
        if ($account->status->isFinal()) {
            return false;
        }

        $transition = DB::transaction(function () use ($account, $serviceableDevices): ?array {
            $transition = $this->applyResolvedStatus($account, $serviceableDevices);
            if ($transition === null) {
                return null;
            }
            $account->save();
            $this->auditTransition($account, $transition, AuditContext::system());

            return $transition;
        });

        if ($transition === null) {
            return false;
        }

        $action = $this->transitionAction($account, $transition) ?? ProxyAuditAction::Updated;
        $this->notify($account, $action, $this->shouldTerminateOnStatus($account));

        return true;
    }

    // ------------------------------------------------------------------
    // Status
    // ------------------------------------------------------------------

    /**
     * Sets the status the rules in the class comment give. Does not save.
     *
     * @param  array<int, true>|null  $serviceableDevices
     * @return array{from: ProxyAccountStatus, from_source: ?SuspensionSource}|null the previous state when it changed
     */
    private function applyResolvedStatus(ProxyAccount $account, ?array $serviceableDevices = null): ?array
    {
        $from = $account->status;
        $fromSource = $account->suspension_source;

        if ($from->isFinal()) {
            return null;
        }

        $source = null;
        $reason = null;
        if ($account->isDataExhausted()) {
            $status = ProxyAccountStatus::LimitReached;
            $reason = 'data_exhausted';
        } elseif ($from === ProxyAccountStatus::Suspended && $fromSource === SuspensionSource::Manual) {
            return null;
        } elseif ($account->selection_mode === SelectionMode::Fixed
            && $account->offline_policy === OfflinePolicy::Suspend
            && ! $this->fixedDeviceServes($account, $serviceableDevices)) {
            $status = ProxyAccountStatus::Suspended;
            $source = SuspensionSource::Device;
            $reason = 'device_unavailable';
        } else {
            $status = ProxyAccountStatus::Active;
        }

        if ($status === $from && $source === $fromSource && $reason === $account->status_reason) {
            return null;
        }

        $account->forceFill([
            'status' => $status,
            'suspension_source' => $source,
            'status_reason' => $reason,
            'status_changed_at' => now(),
        ]);

        return $status === $from && $source === $fromSource ? null : ['from' => $from, 'from_source' => $fromSource];
    }

    /**
     * @param  array<int, true>|null  $serviceableDevices
     */
    private function fixedDeviceServes(ProxyAccount $account, ?array $serviceableDevices): bool
    {
        if ($account->fixed_device_id === null) {
            return false;
        }
        if ($serviceableDevices !== null) {
            return isset($serviceableDevices[$account->fixed_device_id]);
        }

        return Device::query()->whereKey($account->fixed_device_id)->serviceable()->exists();
    }

    /**
     * @param  array{from: ProxyAccountStatus, from_source: ?SuspensionSource}  $transition
     */
    private function transitionAction(ProxyAccount $account, array $transition): ?ProxyAuditAction
    {
        return match (true) {
            $account->status === ProxyAccountStatus::LimitReached => ProxyAuditAction::LimitReached,
            $account->suspension_source === SuspensionSource::Device => ProxyAuditAction::DeviceUnavailable,
            $transition['from_source'] === SuspensionSource::Device => ProxyAuditAction::DeviceAvailable,
            default => null,
        };
    }

    /**
     * Records automatic transitions (package used up, device) next to the
     * action that caused them.
     *
     * @param  array{from: ProxyAccountStatus, from_source: ?SuspensionSource}|null  $transition
     */
    private function auditTransition(ProxyAccount $account, ?array $transition, AuditContext $ctx): void
    {
        if ($transition === null || ($action = $this->transitionAction($account, $transition)) === null) {
            return;
        }

        $this->audit($account, $action, $ctx, [
            'from' => $transition['from']->value,
            'to' => $account->status->value,
            'reason' => $account->status_reason,
        ]);
    }

    private function shouldTerminateOnStatus(ProxyAccount $account): bool
    {
        return $account->status->isFinal();
    }

    // ------------------------------------------------------------------
    // Configuration helpers
    // ------------------------------------------------------------------

    /**
     * Clears the attributes that do not apply to the selection mode.
     */
    private function normalizeMode(ProxyAccount $account): void
    {
        if ($account->selection_mode === SelectionMode::Fixed) {
            $account->pool_scope = PoolScope::All;
            $account->max_sessions_per_device = null;
            $account->sticky_session_seconds = null;
        } else {
            $account->fixed_device_id = null;
            $account->offline_policy = OfflinePolicy::Reject;
            if ($account->rotation_mode !== RotationMode::Sticky) {
                $account->sticky_session_seconds = null;
            }
        }
    }

    /**
     * @param  list<string>  $protocols
     * @return bool whether the set changed
     */
    private function syncProtocols(ProxyAccount $account, array $protocols): bool
    {
        $wanted = array_values(array_unique($protocols));
        sort($wanted);
        $current = $account->protocols()->where('enabled', true)->pluck('protocol')->map(fn ($p) => $p->value)->all();
        sort($current);
        if ($wanted === $current) {
            return false;
        }

        $account->protocols()->delete();
        foreach ($wanted as $protocol) {
            $account->protocols()->create(['protocol' => $protocol, 'enabled' => true]);
        }
        $account->unsetRelation('protocols');

        return true;
    }

    /**
     * FIXED: no rules. RANDOM_POOL + SELECTED: device_ids enabled.
     * RANDOM_POOL + ALL: excluded_device_ids disabled.
     *
     * @param  array<string, mixed>  $data
     * @param  bool  $force  rebuild even if the input does not touch the devices (creation)
     * @return bool whether the rules changed
     */
    private function syncDeviceRules(ProxyAccount $account, array $data, bool $force = false): bool
    {
        $touched = $force
            || array_key_exists('device_ids', $data)
            || array_key_exists('excluded_device_ids', $data)
            || $account->isDirty(['selection_mode', 'pool_scope']);
        if (! $touched) {
            return false;
        }

        $wanted = match (true) {
            $account->selection_mode === SelectionMode::Fixed => [],
            $account->pool_scope === PoolScope::Selected => array_fill_keys(array_map('intval', $data['device_ids'] ?? []), true),
            default => array_fill_keys(array_map('intval', $data['excluded_device_ids'] ?? []), false),
        };

        $current = $account->deviceRules()->pluck('enabled', 'device_id')->map(fn ($enabled) => (bool) $enabled)->all();
        ksort($wanted);
        ksort($current);
        if ($wanted === $current) {
            return false;
        }

        $account->deviceRules()->delete();
        foreach ($wanted as $deviceId => $enabled) {
            $account->deviceRules()->create(['device_id' => $deviceId, 'enabled' => $enabled]);
        }
        $account->unsetRelation('deviceRules');

        return true;
    }

    private function newUsername(): string
    {
        $prefix = (string) config('rg.proxy.username_prefix');
        $length = (int) config('rg.proxy.username_random_length');

        for ($attempt = 0; $attempt < 10; $attempt++) {
            $candidate = Secrets::proxyUsername($prefix, $length);
            if (! ProxyAccount::withTrashed()->where('username', $candidate)->exists()) {
                return $candidate;
            }
        }

        throw new RuntimeException('Could not generate a unique proxy username.');
    }

    private function newPassword(?int $length, bool $symbols): string
    {
        $min = (int) config('rg.proxy.password_min_length');
        $max = (int) config('rg.proxy.password_max_length');
        $length = max($min, min($max, $length ?? (int) config('rg.proxy.password_length')));

        return Secrets::proxyPassword($length, $symbols);
    }

    private function hashPassword(#[\SensitiveParameter] string $password): string
    {
        return Hash::driver('bcrypt')->make($password, ['rounds' => (int) config('rg.proxy.bcrypt_rounds')]);
    }

    private function assertNotFinal(ProxyAccount $account): void
    {
        match ($account->status) {
            ProxyAccountStatus::Revoked => throw new ProxyAccountStateException('The account has been cancelled and can no longer be changed.'),
            ProxyAccountStatus::LimitReached => throw new ProxyAccountStateException(
                'This account\'s data allowance has run out and it can no longer be used. Create a new account.',
            ),
            default => null,
        };
    }

    // ------------------------------------------------------------------
    // Audit and gateway
    // ------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function audit(ProxyAccount $account, ProxyAuditAction $action, AuditContext $ctx, array $metadata = []): void
    {
        ProxyAuditLog::create([
            'proxy_account_id' => $account->id,
            'action' => $action,
            'performed_by' => $ctx->user?->id,
            'metadata' => $metadata === [] ? null : $metadata,
            'ip_address' => $ctx->ip,
        ]);
    }

    /**
     * One message type for every account change: the gateway reloads the
     * account and, when asked, closes its sessions.
     *
     * @param  list<string>  $previousUsernames  usernames that stopped being valid
     */
    private function notify(ProxyAccount $account, ProxyAuditAction $action, bool $terminateSessions, array $previousUsernames = []): void
    {
        $this->gateway->publish('account.changed', [
            'account_id' => $account->id,
            'action' => $action->value,
            'status' => $account->status->value,
            'usernames' => array_values(array_unique([...$previousUsernames, $account->username])),
            'terminate_sessions' => $terminateSessions,
        ]);
    }
}
