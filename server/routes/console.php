<?php

use App\Models\PrototypeRun;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('prototype:create {--minutes=60}', function (): int {
    if (! config('prototype.enabled')) {
        $this->error('Enable RIDERS_PROTOTYPE_ENABLED before creating a run.');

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
