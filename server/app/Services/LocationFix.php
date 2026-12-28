<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

final class LocationFix
{
    public static function newerThan(Request $request, int $now, int $startedAt, int $expiresAt, ?int $lastCapture): ?array
    {
        $data = Validator::make($request->json()->all(), [
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'accuracy' => ['required', 'numeric', 'min:0'],
            'timestamp' => ['required', 'integer:strict', 'min:1'],
        ])->validate();

        if (! is_finite((float) $data['accuracy'])) {
            RideAccess::fail('invalid_accuracy', 422);
        }

        $capture = $data['timestamp'];
        if ($capture < $now - 30_000 || $capture > $now + 5_000 || $capture < $startedAt - 5_000) {
            RideAccess::fail('fix_outside_capture_window', 422);
        }
        if ($lastCapture !== null && $capture <= $lastCapture) {
            return null;
        }

        return [
            'latitude' => (float) $data['latitude'],
            'longitude' => (float) $data['longitude'],
            'accuracy' => (float) $data['accuracy'],
            'captured_at' => $capture,
            'received_at' => $now,
            'expires_at' => min(min($capture, $now) + 300_000, $expiresAt),
        ];
    }
}
