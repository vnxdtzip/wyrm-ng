<?php

namespace App\Http\Controllers\Api\Client;

use App\Enums\ClientExitMode;
use App\Enums\ProxyAccountStatus;
use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\ProxyAccount;
use App\Models\ProxyRequest;
use App\Models\ProxySession;
use App\Models\ProxyUsage;
use App\Services\Proxy\AuditContext;
use App\Services\Proxy\ProxyAccountManager;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Authenticated client-portal endpoints (behind client.auth). The client reads
 * its own allocated proxy account — usage, sessions and credential — and can
 * request a proxy (which an operator approves or denies). It never sees other
 * clients, devices by UID, or admin data.
 */
class PortalController extends Controller
{
    private const GB = 1073741824;

    private const ALERT_THRESHOLD = 80.0; // % of allowance

    /** Account overview + usage summary + proxy-request state, for the dashboard. */
    public function me(Request $request): JsonResponse
    {
        $client = $this->client($request);
        $account = $client->allocatedAccount();

        return response()->json(['data' => [
            'client' => [
                'public_ref' => $client->public_ref,
                'status' => $client->status->value,
                'exit_mode' => $client->exit_mode?->value,
            ],
            'allocated' => $account !== null,
            'account' => $account ? $this->accountSummary($account) : null,
            'fetch_url' => $this->fetchUrl(),
            'gateway' => [
                'host' => config('rg.gateway.public_host'),
                'http_port' => (int) config('rg.gateway.http_port'),
            ],
            'alert' => $account ? $this->usageAlert($account) : null,
            'request' => $this->requestState($client, $account),
        ]]);
    }

    /**
     * Ask for a proxy: how much data (GB) and how traffic exits (fixed/rotating).
     * The request lands in the admin panel for an operator to approve or deny.
     * Refused while a request is already pending, or while a usable proxy is
     * allocated (the client must use it up first).
     */
    public function requestProxy(Request $request): JsonResponse
    {
        $client = $this->client($request);

        $data = $request->validate([
            'gb' => ['required', 'integer', 'min:'.(int) config('rg.client.min_gb'), 'max:'.(int) config('rg.client.max_gb')],
            'exit_mode' => ['required', Rule::enum(ClientExitMode::class)],
        ]);

        abort_if(
            $client->pendingProxyRequest()->exists(),
            409,
            'You already have a proxy request awaiting a decision.'
        );

        $account = $client->allocatedAccount();
        abort_if(
            $account !== null && $account->status !== ProxyAccountStatus::LimitReached,
            409,
            'A proxy is already allocated to your account.'
        );

        $req = new ProxyRequest;
        $req->client()->associate($client);
        $req->forceFill([
            'requested_bytes' => $data['gb'] * self::GB,
            'exit_mode' => $data['exit_mode'],
            'status' => ProxyRequest::STATUS_PENDING,
        ])->save();

        // Mirror the latest request onto the client so the admin "plan" column
        // and the allocation form stay pre-filled with no extra lookup.
        $client->forceFill([
            'desired_bytes' => $req->requested_bytes,
            'exit_mode' => $req->exit_mode,
        ])->save();

        return response()->json(['data' => $this->requestArray($req)], 201);
    }

    /**
     * Generate a fresh API password for the allocated account (shown once). The
     * username is kept; running sessions are not interrupted.
     */
    public function rotateCredentials(Request $request): JsonResponse
    {
        $account = $this->requireAccount($request);

        $issued = app(ProxyAccountManager::class)->rotateCredentials(
            $account, keepUsername: true, passwordLength: null, passwordSymbols: false,
            terminateSessions: false, ctx: AuditContext::system(),
        );

        return response()->json(['data' => [
            'username' => $issued->account->username,
            'password' => $issued->password,
        ]])->header('Cache-Control', 'no-store');
    }

    /** The client's most recent sessions (own traffic only). */
    public function sessions(Request $request): JsonResponse
    {
        $account = $this->requireAccount($request);

        $rows = ProxySession::query()
            ->where('proxy_account_id', $account->id)
            ->orderByDesc('started_at')
            ->limit(100)
            ->get();

        $data = $rows->map(fn (ProxySession $s) => [
            'id' => $s->id,
            'protocol' => $this->val($s->protocol),
            'exit_ip' => $s->exit_ip,
            'destination_host' => $s->destination_host,
            'destination_port' => $s->destination_port,
            'started_at' => $s->started_at?->toIso8601String(),
            'ended_at' => $s->ended_at?->toIso8601String(),
            'duration_seconds' => $s->duration_seconds,
            'total_bytes' => (int) $s->total_bytes,
            'status' => $this->val($s->status),
        ])->all();

        return response()->json(['data' => $data]);
    }

    /** Daily traffic series + totals for the client's account. */
    public function usage(Request $request): JsonResponse
    {
        $account = $this->requireAccount($request);
        $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);

        $to = $request->filled('to') ? CarbonImmutable::parse($request->date('to'))->startOfDay() : CarbonImmutable::now()->startOfDay();
        $from = $request->filled('from') ? CarbonImmutable::parse($request->date('from'))->startOfDay() : $to->subDays(29);
        $toExclusive = $to->addDay();

        $days = [];
        for ($day = $from; $day <= $to; $day = $day->addDay()) {
            $days[$day->toDateString()] = ['upload_bytes' => 0, 'download_bytes' => 0, 'total_bytes' => 0];
        }

        $rows = ProxyUsage::query()->toBase()
            ->where('proxy_account_id', $account->id)
            ->where('period_start', '>=', $from)
            ->where('period_start', '<', $toExclusive)
            ->get(['period_start', 'upload_bytes', 'download_bytes', 'total_bytes']);

        foreach ($rows as $row) {
            $key = CarbonImmutable::parse($row->period_start)->toDateString();
            if (! isset($days[$key])) {
                continue;
            }
            $days[$key]['upload_bytes'] += (int) $row->upload_bytes;
            $days[$key]['download_bytes'] += (int) $row->download_bytes;
            $days[$key]['total_bytes'] += (int) $row->total_bytes;
        }

        $series = [];
        foreach ($days as $date => $bucket) {
            $series[] = ['date' => $date] + $bucket;
        }

        return response()->json(['data' => [
            'range' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'account' => $this->accountSummary($account),
            'series' => $series,
        ]]);
    }

    // --- helpers ------------------------------------------------------------

    /**
     * Proxy-request state for the dashboard: the open request (if any), the last
     * decision when it was denied, and whether a new request may be made now.
     *
     * @return array<string, mixed>
     */
    private function requestState(Client $client, ?ProxyAccount $account): array
    {
        $pending = $client->pendingProxyRequest()->first();
        $latest = $client->proxyRequests()->latest('id')->first();
        $denied = (! $pending && $latest && $latest->status === ProxyRequest::STATUS_DENIED) ? $latest : null;

        // A new request is allowed with no pending one and no usable proxy — i.e.
        // nothing allocated, or the allocated package has been used up.
        $hasUsableProxy = $account !== null && $account->status !== ProxyAccountStatus::LimitReached;

        return [
            'pending' => $pending ? $this->requestArray($pending) : null,
            'denied' => $denied ? ['reason' => $denied->reason, 'decided_at' => $denied->decided_at?->toIso8601String()] : null,
            'can_request' => ! $pending && ! $hasUsableProxy,
            'min_gb' => (int) config('rg.client.min_gb'),
            'max_gb' => (int) config('rg.client.max_gb'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function requestArray(ProxyRequest $req): array
    {
        return [
            'id' => $req->id,
            'gb' => (int) round($req->requested_bytes / self::GB),
            'exit_mode' => $req->exit_mode,
            'status' => $req->status,
            'created_at' => $req->created_at?->toIso8601String(),
        ];
    }

    private function client(Request $request): Client
    {
        /** @var Client $client */
        $client = $request->attributes->get('client');

        return $client;
    }

    private function requireAccount(Request $request): ProxyAccount
    {
        $account = $this->client($request)->allocatedAccount();
        abort_if($account === null, 409, 'No proxy has been allocated to your account yet.');

        return $account;
    }

    /**
     * @return array<string, mixed>
     */
    private function accountSummary(ProxyAccount $account): array
    {
        $used = (int) $account->used_upload_bytes + (int) $account->used_download_bytes;
        $max = (int) $account->max_total_bytes;
        $percent = $max > 0 ? min(100, round($used / $max * 100, 1)) : 0;

        return [
            'username' => $account->username,
            'status' => $account->status->value,
            'has_password' => $account->credentials_rotated_at !== null,
            'max_total_bytes' => $max,
            'used_bytes' => $used,
            'upload_bytes' => (int) $account->used_upload_bytes,
            'download_bytes' => (int) $account->used_download_bytes,
            'remaining_bytes' => max(0, $max - $used),
            'percent_used' => $percent,
        ];
    }

    /**
     * @return array{threshold: float, used_percent: float, triggered: bool}|null
     */
    private function usageAlert(ProxyAccount $account): array
    {
        $summary = $this->accountSummary($account);

        return [
            'threshold' => self::ALERT_THRESHOLD,
            'used_percent' => (float) $summary['percent_used'],
            'triggered' => (float) $summary['percent_used'] >= self::ALERT_THRESHOLD,
        ];
    }

    private function val(mixed $v): mixed
    {
        return $v instanceof \BackedEnum ? $v->value : $v;
    }

    private function fetchUrl(): string
    {
        $configured = trim((string) config('rg.gateway.fetch_url'));
        if ($configured !== '') {
            return rtrim($configured, '/');
        }
        $host = (string) config('rg.gateway.public_host');
        $port = (int) config('rg.gateway.fetch_port');

        return $host === '' ? '' : "http://{$host}:{$port}";
    }
}
