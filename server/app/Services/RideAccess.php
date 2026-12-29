<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\PersonalAccessToken;
use stdClass;

class RideAccess
{
    public function leader(Request $request): User
    {
        $token = $request->bearerToken();
        $access = is_string($token) && preg_match('/\A[0-9]+\|[A-Za-z0-9_-]{16,128}\z/', $token)
            ? PersonalAccessToken::findToken($token)
            : null;

        if ($access === null || $access->expires_at === null || $access->expires_at->lessThanOrEqualTo(now())
            || $access->name !== 'android-rides' || $access->abilities !== ['ride-leader']
            || ! $access->tokenable instanceof User
            || ! $access->tokenable->can_lead_rides) {
            self::fail('invalid_credential', 401);
        }

        $key = 'ride-leader:'.$access->tokenable_id;
        if (RateLimiter::hit($key, 60) > 180) {
            abort(response()->json(['code' => 'too_many_requests'], 429, [
                'Retry-After' => max(1, RateLimiter::availableIn($key)),
            ]));
        }

        return $access->tokenable->withAccessToken($access);
    }

    public function recheckLeader(User $owner): void
    {
        $token = $owner->currentAccessToken();
        if ($token === null) {
            // Internal callers can provision a ride directly for an account.
            return;
        }

        $active = PersonalAccessToken::query()->whereKey($token->id)
            ->where('expires_at', '>', now())->lockForUpdate()->first();
        if ($active === null || ! User::query()->whereKey($owner->id)->where('can_lead_rides', true)->exists()) {
            self::fail('invalid_credential', 401);
        }
    }

    public function member(Request $request, string $ride): stdClass
    {
        $token = $request->bearerToken();
        if (! is_string($token) || ! preg_match('/\A[a-f0-9]{64}\z/', $token)) {
            self::fail('invalid_credential', 401);
        }

        $member = DB::table('ride_members')
            ->join('ride_credentials', 'ride_credentials.member_id', '=', 'ride_members.id')
            ->where('ride_credentials.token_hash', hash('sha256', $token))
            ->first([
                'ride_members.id', 'ride_members.ride_id', 'ride_members.revoked_at',
                'ride_credentials.revoked_at as credential_revoked_at', 'ride_credentials.expires_at',
            ]);
        if ($member === null) {
            self::fail('invalid_credential', 401);
        }

        if ($member->ride_id !== $ride) {
            self::fail('ride_not_found', 404);
        }
        if ($member->revoked_at !== null) {
            self::fail('membership_revoked', 403);
        }

        return $member;
    }

    public static function fail(string $code, int $status): never
    {
        throw new HttpResponseException(response()->json(['code' => $code], $status, ['Cache-Control' => 'no-store']));
    }
}
