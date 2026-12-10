<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\ProxyRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Operators act on clients' proxy requests. Approval happens by allocating a
 * proxy account (see ProxyAccountController@store, which marks the pending
 * request approved); this controller handles denial.
 */
class ProxyRequestController extends Controller
{
    /** Deny a pending request, with an optional reason the client will see. */
    public function deny(Request $request, ProxyRequest $proxyRequest): JsonResponse
    {
        abort_unless($proxyRequest->status === ProxyRequest::STATUS_PENDING, 409, 'This request has already been decided.');

        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $proxyRequest->forceFill([
            'status' => ProxyRequest::STATUS_DENIED,
            'reason' => $data['reason'] ?? null,
            'decided_by' => $request->user()?->id,
            'decided_at' => now(),
        ])->save();

        return response()->json(['data' => [
            'id' => $proxyRequest->id,
            'status' => $proxyRequest->status,
            'reason' => $proxyRequest->reason,
        ]]);
    }
}
