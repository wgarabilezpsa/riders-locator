<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\RideAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class RideLeaderController
{
    public function login(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'email', 'max:254'], 'password' => ['required', 'string', 'max:255']]);
        if (strlen($data['password']) > 72 || str_contains($data['password'], "\0")) {
            RideAccess::fail('invalid_credential', 401);
        }
        $user = User::query()->where('email', Str::lower($data['email']))->first();
        if ($user === null) {
            Hash::make(Str::random(32));
            RideAccess::fail('invalid_credential', 401);
        }
        if (! Hash::check($data['password'], $user->password) || ! $user->can_lead_rides) {
            RideAccess::fail('invalid_credential', 401);
        }
        if (Hash::needsRehash($user->password)) {
            $user->update(['password' => $data['password']]);
        }

        $expiresAt = now()->addHours(config('rides.leader_hours'));
        $token = $user->createToken('android-rides', ['ride-leader'], $expiresAt);

        return response()->json(['leader_token' => $token->plainTextToken, 'expires_at' => $expiresAt->getTimestampMs()]);
    }

    public function logout(Request $request, RideAccess $access): Response
    {
        $access->leader($request)->currentAccessToken()->delete();

        return response()->noContent();
    }
}
