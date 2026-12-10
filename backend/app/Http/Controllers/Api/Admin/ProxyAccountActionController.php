<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\ProxySessionStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\ProxyAccountResource;
use App\Models\ProxyAccount;
use App\Models\ProxySession;
use App\Services\Proxy\AuditContext;
use App\Services\Proxy\ProxyAccountManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Account actions of spec §9. Each one is applied in the gateway through
 * the control channel, not only in the database.
 */
class ProxyAccountActionController extends Controller
{
    public function __construct(private readonly ProxyAccountManager $manager) {}

    /**
     * Body: {"reason": "...", "terminate_sessions": false}
     */
    public function suspend(Request $request, ProxyAccount $proxyAccount): ProxyAccountResource
    {
        $input = $request->validate([
            'reason' => ['nullable', 'string', 'max:255'],
            'terminate_sessions' => ['sometimes', 'boolean'],
        ]);

        $this->manager->suspend(
            $proxyAccount,
            $input['reason'] ?? null,
            (bool) ($input['terminate_sessions'] ?? false),
            AuditContext::fromRequest($request),
        );

        return $this->fresh($proxyAccount);
    }

    public function reactivate(Request $request, ProxyAccount $proxyAccount): ProxyAccountResource
    {
        $this->manager->reactivate($proxyAccount, AuditContext::fromRequest($request));

        return $this->fresh($proxyAccount);
    }

    /**
     * Permanent cancellation. Body: {"reason": "..."}
     */
    public function revoke(Request $request, ProxyAccount $proxyAccount): ProxyAccountResource
    {
        $input = $request->validate(['reason' => ['nullable', 'string', 'max:255']]);
        $this->manager->revoke($proxyAccount, $input['reason'] ?? null, AuditContext::fromRequest($request));

        return $this->fresh($proxyAccount);
    }

    /**
     * Body: {"keep_username": false, "password_length": 24, "password_symbols": false,
     *        "terminate_sessions": true}
     * The response carries the new password, once.
     */
    public function rotateCredentials(Request $request, ProxyAccount $proxyAccount): JsonResponse
    {
        $input = $request->validate([
            'keep_username' => ['sometimes', 'boolean'],
            'password_length' => ['sometimes', 'integer', 'between:'.config('rg.proxy.password_min_length').','.config('rg.proxy.password_max_length')],
            'password_symbols' => ['sometimes', 'boolean'],
            'terminate_sessions' => ['sometimes', 'boolean'],
        ]);

        $issued = $this->manager->rotateCredentials(
            $proxyAccount,
            (bool) ($input['keep_username'] ?? false),
            isset($input['password_length']) ? (int) $input['password_length'] : null,
            (bool) ($input['password_symbols'] ?? false),
            (bool) ($input['terminate_sessions'] ?? true),
            AuditContext::fromRequest($request),
        );

        return ProxyAccountController::credentialsResponse($issued);
    }

    public function terminateSessions(Request $request, ProxyAccount $proxyAccount): JsonResponse
    {
        $count = $this->manager->terminateSessions($proxyAccount, AuditContext::fromRequest($request));

        return response()->json(['requested' => true, 'active_sessions' => $count], 202);
    }

    public function terminateSession(Request $request, ProxySession $proxySession): JsonResponse
    {
        abort_unless($proxySession->status === ProxySessionStatus::Active, 409, 'The session has already ended.');
        $this->manager->terminateSession($proxySession, AuditContext::fromRequest($request));

        return response()->json(['requested' => true], 202);
    }

    private function fresh(ProxyAccount $account): ProxyAccountResource
    {
        return new ProxyAccountResource(ProxyAccountController::loadDetail($account));
    }
}
