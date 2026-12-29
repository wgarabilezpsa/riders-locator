<?php

use App\Models\PrototypeRun;
use App\Models\User;
use App\Services\PilotDevices;
use App\Services\PrivateRides;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Str;

Artisan::command('prototype:create {--minutes=60}', function (): int {
    if (! config('prototype.enabled') || config('rides.enabled')) {
        $this->error('For a local prototype, set RIDERS_PROTOTYPE_ENABLED=true and RIDERS_RIDE_ENABLED=false in server/.env.');

        return 1;
    }

    $minutes = filter_var($this->option('minutes'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 720]]);
    if ($minutes === false) {
        $this->error('Run lifetime must be between 1 and 720 minutes.');

        return 1;
    }

    $token = bin2hex(random_bytes(32));
    $run = PrototypeRun::create([
        'participant_token_hash' => hash('sha256', $token),
        'expires_at' => now()->addMinutes($minutes)->getTimestampMs(),
    ]);

    $this->line('Run ID '.$run->id);
    $this->line('Participant token '.$token);

    return 0;
})->purpose('Create a short-lived two-phone prototype run');

Artisan::command('prototype:purge', function (): void {
    $now = now()->getTimestampMs();

    PrototypeRun::query()->where('expires_at', '<=', $now)->delete();
    PrototypeRun::query()->where('location_expires_at', '<=', $now)->update([
        'location' => null,
        'location_expires_at' => null,
    ]);
})->purpose('Delete expired prototype data');

Schedule::command('prototype:purge')->everyMinute();

Artisan::command('rides:leader {email} {--name=} {--revoke}', function (): int {
    $email = Str::lower(trim($this->argument('email')));
    if (filter_var($email, FILTER_VALIDATE_EMAIL) === false || strlen($email) > 254) {
        $this->error('Enter a valid email address.');

        return 1;
    }

    $user = User::query()->where('email', $email)->first();
    if ($this->option('revoke')) {
        if ($user !== null) {
            $user->forceFill(['can_lead_rides' => false])->save();
            $user->tokens()->where('name', 'android-rides')->delete();
        }
        $this->info('Ride leader access revoked.');

        return 0;
    }

    if ($user === null) {
        $name = trim((string) ($this->option('name') ?: $this->ask('Leader name')));
        $password = $this->secret('Password for the new leader');
        if ($name === '' || mb_strlen($name) > 80 || ! is_string($password) || strlen($password) < 12 || strlen($password) > 72) {
            $this->error('Use a name of up to 80 characters and a password of 12 to 72 bytes.');

            return 1;
        }
        $user = new User(['email' => $email, 'name' => $name, 'password' => $password]);
    }

    $user->forceFill(['can_lead_rides' => true])->save();
    $this->info('Ride leader access enabled.');

    return 0;
})->purpose('Provision or revoke a private-ride leader');

Artisan::command('rides:prune', function (PrivateRides $rides): void {
    $rides->prune();
    DB::table('pilot_devices')->where('expires_at', '<=', now()->getTimestampMs())->delete();
    DB::table('personal_access_tokens')->where('name', 'android-rides')->where('expires_at', '<=', now())->delete();
})->purpose('Close expired rides and clean up expired credentials and replay secrets');

Schedule::command('rides:prune')->everyMinute()->withoutOverlapping(5);

Artisan::command('rides:device {--revoke=}', function (PilotDevices $devices): int {
    $id = $this->option('revoke');
    if ($id !== null) {
        if (! Str::isUlid($id) || ! DB::table('pilot_devices')->where('id', $id)->delete()) {
            $this->error('Device record not found.');

            return 1;
        }
        $this->info('Device access revoked.');

        return 0;
    }

    if (! config('rides.enabled') || ! config('rides.pilot_required')) {
        $this->error('Enable private rides and pilot enrollment first.');

        return 1;
    }

    [$id, $code, $expires] = $devices->issue();
    $this->line('Device ID '.$id);
    $this->line('Single-use device key '.$code);
    $this->line('Enroll before '.$expires->toIso8601String());

    return 0;
})->purpose('Issue or revoke wireless pilot access');
