<?php

namespace App\Http\Controllers;

use App\Services\PrivateRides;
use App\Services\RideAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class PrivateRideController
{
    public function __construct(private readonly PrivateRides $rides, private readonly RideAccess $access) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json(['rides' => $this->rides->list($this->access->leader($request))]);
    }

    public function store(Request $request): JsonResponse
    {
        $owner = $this->access->leader($request);
        $data = $request->validate([
            'title' => ['required', 'string', 'max:120'],
            'display_name' => ['required', 'string', 'max:80'],
            'mode' => ['required', 'in:motor_scooter,motorcycle'],
            'checkpoint' => ['required', 'array:label,address,latitude,longitude'],
            'checkpoint.label' => ['required', 'string', 'max:120'],
            'checkpoint.address' => ['nullable', 'string', 'max:160'],
            'checkpoint.latitude' => ['required', 'numeric', 'between:-90,90'],
            'checkpoint.longitude' => ['required', 'numeric', 'between:-180,180'],
        ]);

        return response()->json($this->rides->create($owner, $data), 201);
    }

    public function join(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'regex:/\A[0-9]{8}\z/'], 'display_name' => ['required', 'string', 'max:80']]);
        $key = $request->header('Idempotency-Key');
        if (! is_string($key) || ! preg_match('/\A[A-Za-z0-9_-]{22,128}\z/', $key)) {
            RideAccess::fail('invalid_idempotency_key', 422);
        }

        return response()->json($this->rides->join($data['code'], $data['display_name'], $key), 201);
    }

    public function snapshot(Request $request, string $ride): JsonResponse
    {
        return response()->json($this->rides->snapshot($request, strtoupper($ride)));
    }

    public function leave(Request $request, string $ride): Response
    {
        $this->rides->leave($request, strtoupper($ride));

        return response()->noContent();
    }

    public function replaceInvite(Request $request, string $ride): JsonResponse
    {
        return response()->json($this->rides->replaceInvite($this->access->leader($request), strtoupper($ride)));
    }

    public function revokeInvite(Request $request, string $ride): Response
    {
        $this->rides->revokeInvite($this->access->leader($request), strtoupper($ride));

        return response()->noContent();
    }

    public function remove(Request $request, string $ride, string $member): Response
    {
        $this->rides->remove($this->access->leader($request), strtoupper($ride), strtoupper($member));

        return response()->noContent();
    }

    public function setSweep(Request $request, string $ride): Response
    {
        $owner = $this->access->leader($request);
        $data = $request->validate(['member_id' => ['present', 'nullable', 'ulid']]);
        $this->rides->setSweep($owner, strtoupper($ride), $data['member_id'] === null ? null : strtoupper($data['member_id']));

        return response()->noContent();
    }

    public function start(Request $request, string $ride): Response
    {
        $this->rides->start($this->access->leader($request), strtoupper($ride));

        return response()->noContent();
    }

    public function end(Request $request, string $ride): Response
    {
        $this->rides->end($this->access->leader($request), strtoupper($ride));

        return response()->noContent();
    }
}
