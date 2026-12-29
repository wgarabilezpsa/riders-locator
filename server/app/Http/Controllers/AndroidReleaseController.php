<?php

namespace App\Http\Controllers;

use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class AndroidReleaseController
{
    public function show(): Response
    {
        $path = $this->releasePath();

        return response()->view('welcome', [
            'size' => $path ? number_format(filesize($path) / 1048576, 1) : null,
            'checksum' => config('rides.android_sha256'),
        ])->header('Cache-Control', 'no-store');
    }

    public function download(): BinaryFileResponse
    {
        $path = $this->releasePath();
        abort_unless($path && hash_file('sha256', $path) === config('rides.android_sha256'), 404);

        return response()->download($path, 'riders-locator.apk', [
            'Content-Type' => 'application/vnd.android.package-archive',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function releasePath(): ?string
    {
        $hash = config('rides.android_sha256');
        if (! is_string($hash) || ! preg_match('/\A[a-f0-9]{64}\z/', $hash)) {
            return null;
        }

        $path = storage_path("app/private/releases/{$hash}.apk");

        return is_file($path) && ! is_link($path) && is_readable($path) ? $path : null;
    }
}
