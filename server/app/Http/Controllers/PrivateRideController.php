<?php

namespace App\Http\Controllers;

use App\Services\PilotDevices;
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
            'checkpoint' => ['required_without:stops', 'prohibits:stops', 'array:label,address,latitude,longitude'],
            'checkpoint.label' => ['required_with:checkpoint', 'string', 'max:120'],
            'checkpoint.address' => ['nullable', 'string', 'max:160'],
            'checkpoint.latitude' => ['required_with:checkpoint', 'numeric', 'between:-90,90'],
            'checkpoint.longitude' => ['required_with:checkpoint', 'numeric', 'between:-180,180'],
        ] + $this->stopRules('required_without:checkpoint'));

        return response()->json($this->rides->create($owner, $data), 201);
    }

    public function itinerary(Request $request, string $ride): Response
    {
        $owner = $this->access->leader($request);
        $data = $request->validate(['revision' => ['required', 'integer:strict', 'min:1']] + $this->stopRules());
        $this->rides->setItinerary($owner, strtoupper($ride), $data['stops'], $data['revision']);

        return response()->noContent();
    }

    public function checkpoint(Request $request, string $ride): Response
    {
        $owner = $this->access->leader($request);
        $data = $request->validate([
            'revision' => ['required', 'integer:strict', 'min:1'],
            'index' => ['required_without:pin_id', 'prohibits:pin_id', 'integer:strict', 'min:0', 'max:19'],
            'pin_id' => ['required_without:index', 'prohibits:index', 'ulid'],
            'pin_revision' => ['required_with:pin_id', 'prohibits:index', 'integer:strict', 'min:1'],
        ]);
        if (isset($data['pin_id'])) {
            $this->rides->promotePin($owner, strtoupper($ride), strtoupper($data['pin_id']), $data['pin_revision'], $data['revision']);
        } else {
            $this->rides->selectStop($owner, strtoupper($ride), $data['index'], $data['revision']);
        }

        return response()->noContent();
    }

    public function savePin(Request $request, string $ride): Response
    {
        $data = $request->validate([
            'label' => ['required', 'string', 'max:120'],
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
        ]);
        $this->rides->savePin($request, strtoupper($ride), $data);

        return response()->noContent();
    }

    public function deletePin(Request $request, string $ride): Response
    {
        $this->rides->deletePin($request, strtoupper($ride));

        return response()->noContent();
    }

    public function removePin(Request $request, string $ride, string $member): Response
    {
        $this->rides->removePin($this->access->leader($request), strtoupper($ride), strtoupper($member));

        return response()->noContent();
    }

    private function stopRules(string $presence = 'required'): array
    {
        return [
            'stops' => [$presence, 'list', 'array', 'min:1', 'max:20'],
            'stops.*' => ['required', 'array:label,address,latitude,longitude'],
            'stops.*.label' => ['required', 'string', 'max:120'],
            'stops.*.address' => ['nullable', 'string', 'max:160'],
            'stops.*.latitude' => ['required', 'numeric', 'between:-90,90'],
            'stops.*.longitude' => ['required', 'numeric', 'between:-180,180'],
        ];
    }

    public function join(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'regex:/\A[0-9]{8}\z/'], 'display_name' => ['required', 'string', 'max:80']]);

        return response()->json($this->rides->join($data['code'], $data['display_name'], $this->idempotencyKey($request)), 201);
    }

    public function startSharing(Request $request, string $ride): JsonResponse
    {
        return response()->json($this->rides->startSharing($request, strtoupper($ride), $this->idempotencyKey($request)), 201);
    }

    public function pilotAccess(Request $request, PilotDevices $devices): Response
    {
        if (! config('rides.enabled') || ! config('rides.pilot_required')) {
            abort(404);
        }
        $hash = $devices->deviceHash($request);
        if ($request->isMethod('POST')) {
            $devices->enroll($hash, $request->header('X-Riders-Enrollment-Code', ''));
        } elseif (! $devices->allows($hash)) {
            RideAccess::fail('pilot_access_denied', 403);
        }

        return response()->noContent(204, ['X-Riders-Pilot-Access' => 'ok']);
    }

    public function beacon(Request $request, string $ride, PrototypeRunController $prototype): \Symfony\Component\HttpFoundation\Response
    {
        if (! config('rides.enabled')) {
            return $prototype->beacon($request, $ride);
        }

        $this->rides->beacon($request, strtoupper($ride));

        return response()->noContent();
    }

    public function stopSharing(Request $request, string $ride): Response
    {
        $data = validator($request->query(), ['generation' => ['required', 'ulid']])->validate();
        $this->rides->stopSharing($request, strtoupper($ride), strtoupper($data['generation']));

        return response()->noContent();
    }

    private function idempotencyKey(Request $request): string
    {
        $key = $request->header('Idempotency-Key');
        if (! is_string($key) || ! preg_match('/\A[A-Za-z0-9_-]{22,128}\z/', $key)) {
            RideAccess::fail('invalid_idempotency_key', 422);
        }

        return $key;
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
