<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\ClientStatus;
use App\Enums\ProxyAccountStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ClientRequest;
use App\Http\Resources\ClientResource;
use App\Models\Client;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

/**
 * Customers that own proxy accounts (spec §3 "Clients").
 */
class ClientController extends Controller
{
    /**
     * Filters: ?status=ACTIVE|INACTIVE  ?q= (name, email, document)
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $query = $this->withCounts(Client::query())->with('pendingProxyRequest')->orderBy('name');
        if ($request->filled('status')) {
            $query->where('status', strtoupper($request->string('status')->value()));
        }
        $this->applySearch($query, $request->string('q')->value(), ['name', 'email', 'document']);

        return ClientResource::collection($query->paginate($this->perPage($request))->withQueryString());
    }

    public function store(ClientRequest $request): JsonResponse
    {
        $client = Client::create($request->validated());

        return (new ClientResource($client->loadCount($this->counts())))->response()->setStatusCode(201);
    }

    /**
     * Provision a client with no personal data: the server mints a random access
     * key (UUID), returned exactly once, and stores only its hash. The operator
     * hands the key to the customer, who signs in and requests a proxy. No plan
     * is set here — the customer chooses it when they request a proxy.
     */
    public function provision(Request $request): JsonResponse
    {
        $uuid = (string) Str::uuid();
        do {
            $ref = 'WYRM-'.strtoupper(Str::random(6));
        } while (Client::where('public_ref', $ref)->exists());

        $client = new Client;
        $client->forceFill([
            'public_ref' => $ref,
            'uuid_hash' => hash('sha256', $uuid),
            'name' => $ref,
            'self_registered' => true,
            'status' => ClientStatus::Pending,
        ])->save();

        return response()->json([
            'data' => [
                'uuid' => $uuid, // shown once
                'client' => new ClientResource($client->loadCount($this->counts())),
            ],
        ], 201)->header('Cache-Control', 'no-store');
    }

    public function show(Client $client): ClientResource
    {
        return new ClientResource($client->loadCount($this->counts())->load('pendingProxyRequest'));
    }

    public function update(ClientRequest $request, Client $client): ClientResource
    {
        $client->update($request->validated());

        return new ClientResource($client->loadCount($this->counts()));
    }

    /**
     * Refused while the client still has accounts that can be used: cancel or
     * delete them first, so no credential is left without an owner.
     */
    public function destroy(Client $client): Response
    {
        $open = $client->proxyAccounts()->where('status', '!=', ProxyAccountStatus::Revoked->value)->count();
        abort_if($open > 0, 409, "The client has {$open} proxy account(s) that are not cancelled. Cancel them before deleting the client.");

        $client->delete();

        return response()->noContent();
    }

    /**
     * @return array<int|string, mixed>
     */
    private function counts(): array
    {
        return [
            'proxyAccounts',
            'proxyAccounts as active_proxy_accounts_count' => fn (Builder $q) => $q->where('status', ProxyAccountStatus::Active->value),
        ];
    }

    /**
     * @param  Builder<Client>  $query
     * @return Builder<Client>
     */
    private function withCounts(Builder $query): Builder
    {
        return $query->withCount($this->counts());
    }
}
