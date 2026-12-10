<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\ProxySessionStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ProxyAccountRequest;
use App\Http\Resources\ProxyAccountResource;
use App\Models\ProxyAccount;
use App\Models\ProxyRequest;
use App\Services\Proxy\AuditContext;
use App\Services\Proxy\IssuedAccount;
use App\Services\Proxy\ProxyAccountManager;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

class ProxyAccountController extends Controller
{
    public function __construct(private readonly ProxyAccountManager $manager) {}

    /**
     * Filters: ?status=ACTIVE,SUSPENDED  ?selection_mode=FIXED|RANDOM_POOL
     *          ?client_id=  ?device_id= (fixed device)  ?q= (username, description)
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $query = self::withListRelations(ProxyAccount::query())->orderByDesc('id');

        if ($request->filled('status')) {
            $query->whereIn('status', array_filter(array_map('trim', explode(',', strtoupper($request->string('status')->value())))));
        }
        if ($request->filled('selection_mode')) {
            $query->where('selection_mode', strtoupper($request->string('selection_mode')->value()));
        }
        if ($request->filled('client_id')) {
            $query->where('client_id', $request->integer('client_id'));
        }
        if ($request->filled('device_id')) {
            $query->where('fixed_device_id', $request->integer('device_id'));
        }
        $this->applySearch($query, $request->string('q')->value(), ['username', 'description']);

        return ProxyAccountResource::collection($query->paginate($this->perPage($request))->withQueryString());
    }

    public function store(ProxyAccountRequest $request): JsonResponse
    {
        $issued = $this->manager->create($request->accountData(), AuditContext::fromRequest($request));

        // Allocating a proxy to a client fulfils (approves) their pending request.
        if ($issued->account->client_id !== null) {
            ProxyRequest::query()
                ->where('client_id', $issued->account->client_id)
                ->where('status', ProxyRequest::STATUS_PENDING)
                ->update([
                    'status' => ProxyRequest::STATUS_APPROVED,
                    'decided_by' => $request->user()?->id,
                    'decided_at' => now(),
                ]);
        }

        return self::credentialsResponse($issued, 201);
    }

    public function show(ProxyAccount $proxyAccount): ProxyAccountResource
    {
        return new ProxyAccountResource(self::loadDetail($proxyAccount));
    }

    public function update(ProxyAccountRequest $request, ProxyAccount $proxyAccount): ProxyAccountResource
    {
        $this->manager->update($proxyAccount, $request->accountData(), AuditContext::fromRequest($request));

        return new ProxyAccountResource(self::loadDetail($proxyAccount));
    }

    public function destroy(Request $request, ProxyAccount $proxyAccount): Response
    {
        $this->manager->delete($proxyAccount, AuditContext::fromRequest($request));

        return response()->noContent();
    }

    /**
     * @param  Builder<ProxyAccount>  $query
     * @return Builder<ProxyAccount>
     */
    public static function withListRelations(Builder $query): Builder
    {
        return $query->with(['client', 'fixedDevice', 'protocols', 'deviceRules.device'])
            ->withCount(['sessions as active_sessions_count' => fn (Builder $q) => $q->where('status', ProxySessionStatus::Active->value)]);
    }

    public static function loadDetail(ProxyAccount $account): ProxyAccount
    {
        return $account->load(['client', 'fixedDevice', 'protocols', 'deviceRules.device', 'creator'])
            ->loadCount(['sessions as active_sessions_count' => fn (Builder $q) => $q->where('status', ProxySessionStatus::Active->value)]);
    }

    /**
     * The only response that carries the plaintext password (spec §6.1). Not
     * cacheable anywhere.
     */
    public static function credentialsResponse(IssuedAccount $issued, int $status = 200): JsonResponse
    {
        $account = self::loadDetail($issued->account);

        return (new ProxyAccountResource($account))
            ->additional(['credentials' => [
                'username' => $account->username,
                'password' => $issued->password,
            ]])
            ->response()
            ->setStatusCode($status)
            ->header('Cache-Control', 'no-store, private')
            ->header('Pragma', 'no-cache');
    }
}
