<?php

namespace App\Http\Controllers;

use App\Models\PrototypeRun;
use App\Services\LocationFix;
use App\Services\PrivateRides;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class PrototypeRunController extends Controller
{
    public function snapshot(Request $request, string $run): Response
    {
        return $this->withRun($request, $run, 'participant_token_hash', function (PrototypeRun $run, int $now): Response {
            return $this->json([
                'server_time' => $now,
                'expires_at' => $run->expires_at,
                'destination' => $run->destination,
                'sharing' => $run->generation !== null,
                'location' => $run->location_expires_at > $now ? $run->location : null,
            ]);
        });
    }

    public function destination(Request $request, string $run): Response
    {
        return $this->withRun($request, $run, 'participant_token_hash', function (PrototypeRun $run) use ($request): Response {
            $data = Validator::make($request->json()->all(), [
                'label' => ['required', 'string', 'max:100'],
                'latitude' => ['required', 'numeric', 'between:-90,90'],
                'longitude' => ['required', 'numeric', 'between:-180,180'],
            ])->validate();

            $run->update(['destination' => [
                'label' => $data['label'],
                'latitude' => (float) $data['latitude'],
                'longitude' => (float) $data['longitude'],
            ]]);

            return $this->json(['destination' => $run->destination]);
        });
    }

    public function startSharing(Request $request, string $run): Response
    {
        return $this->withRun($request, $run, 'participant_token_hash', function (PrototypeRun $run, int $now): Response {
            $token = bin2hex(random_bytes(32));
            $run->update([
                'generation' => (string) Str::ulid(),
                'upload_token_hash' => hash('sha256', $token),
                'sharing_started_at' => $now,
                'last_capture_at' => null,
                'location' => null,
                'location_expires_at' => null,
            ]);

            return $this->json([
                'generation' => $run->generation,
                'upload_endpoint' => route('prototype.beacon', ['run' => $run->id], absolute: false),
                'upload_token' => $token,
                'expires_at' => $run->expires_at,
            ], 201);
        });
    }

    public function stopSharing(Request $request, string $run): Response
    {
        return $this->withRun($request, $run, 'participant_token_hash', function (PrototypeRun $run) use ($request): Response {
            $data = Validator::make($request->query(), ['generation' => ['required', 'ulid']])->validate();

            if ($run->generation === $data['generation']) {
                $run->stopSharing();
            }

            return response()->noContent();
        });
    }

    public function beacon(Request $request, string $run): Response
    {
        if (config('rides.enabled') && (! config('prototype.enabled') || DB::table('rides')->where('id', strtoupper($run))->exists())) {
            app(PrivateRides::class)->beacon($request, strtoupper($run));

            return response()->noContent(204, ['Cache-Control' => 'no-store']);
        }

        return $this->withRun($request, $run, 'upload_token_hash', function (PrototypeRun $run, int $now) use ($request): Response {
            $fix = LocationFix::newerThan($request, $now, $run->sharing_started_at, $run->expires_at, $run->last_capture_at);
            if ($fix !== null) {
                $run->update([
                    'last_capture_at' => $fix['captured_at'],
                    'location_expires_at' => $fix['expires_at'],
                    'location' => $fix,
                ]);
            }

            return response()->noContent();
        });
    }

    private function withRun(Request $request, string $id, string $credential, Closure $action): Response
    {
        if (! config('prototype.enabled')) {
            return $this->json(['code' => 'prototype_unavailable'], 404);
        }

        $token = $request->bearerToken();
        if ($token === null || preg_match('/\A[a-f0-9]{64}\z/', $token) !== 1) {
            return $this->json(['code' => 'invalid_credential'], 401);
        }

        return DB::transaction(function () use ($id, $credential, $token, $action): Response {
            $run = PrototypeRun::query()->lockForUpdate()->find(strtolower($id));
            if ($run === null || ! hash_equals($run->{$credential} ?? '', hash('sha256', $token))) {
                return $this->json(['code' => 'invalid_credential'], 401);
            }

            $now = now()->getTimestampMs();
            if ($run->expires_at <= $now) {
                return $this->json(['code' => 'prototype_expired'], 410);
            }

            return $action($run, $now);
        }, attempts: 3);
    }

    private function json(array $body, int $status = 200): Response
    {
        return response()->json($body, $status, ['Cache-Control' => 'no-store']);
    }
}
