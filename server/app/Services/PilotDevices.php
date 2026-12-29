<?php

namespace App\Services;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use SensitiveParameter;

final class PilotDevices
{
    public function issue(): array
    {
        $id = (string) Str::ulid();
        $code = sprintf('%012d', random_int(0, 999_999_999_999));
        $expires = now()->addMinutes(config('rides.enrollment_minutes'));
        DB::table('pilot_devices')->insert([
            'id' => $id,
            'code_hash' => $this->codeHash($code),
            'expires_at' => $expires->getTimestampMs(),
        ]);

        return [$id, $code, $expires];
    }

    public function deviceHash(Request $request): string
    {
        $key = $request->header('X-Riders-Pilot-Key', '');
        if (! preg_match('/\A[a-f0-9]{64}\z/', $key)) {
            RideAccess::fail('pilot_access_denied', 403);
        }

        return hash('sha256', $key);
    }

    public function allows(string $deviceHash): bool
    {
        return DB::table('pilot_devices')->where('device_hash', $deviceHash)
            ->where('expires_at', '>', now()->getTimestampMs())->exists();
    }

    public function enroll(string $deviceHash, #[SensitiveParameter] string $code): void
    {
        if (! preg_match('/\A[0-9]{12}\z/', $code)) {
            RideAccess::fail('pilot_access_denied', 403);
        }

        try {
            DB::transaction(function () use ($deviceHash, $code): void {
                $device = DB::table('pilot_devices')->where('code_hash', $this->codeHash($code))
                    ->lockForUpdate()->first();
                if ($device === null || $device->expires_at <= now()->getTimestampMs()) {
                    RideAccess::fail('pilot_access_denied', 403);
                }
                if ($device->device_hash !== null) {
                    RideAccess::fail(hash_equals($device->device_hash, $deviceHash)
                        ? 'device_already_enrolled' : 'pilot_key_used', 409);
                }

                DB::table('pilot_devices')->where('id', $device->id)->update([
                    'device_hash' => $deviceHash,
                    'expires_at' => now()->addHours(config('rides.device_hours'))->getTimestampMs(),
                ]);
            }, 3);
        } catch (UniqueConstraintViolationException) {
            RideAccess::fail('device_already_enrolled', 409);
        }
    }

    private function codeHash(#[SensitiveParameter] string $code): string
    {
        return hash_hmac('sha256', 'pilot:'.$code, config('app.key'));
    }
}
