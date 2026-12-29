<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ config('app.name') }} · Android</title>
    <link rel="stylesheet" href="/download.css">
</head>
<body>
    <main>
        <p class="platform">Android</p>
        <h1>{{ config('app.name') }}</h1>
        <p>Meet at the regroup point, share your location with your ride, and find your group on the map.</p>
        @if ($size)
            <a download href="{{ route('android.download', absolute: false) }}">Download APK <span>{{ $size }} MB</span></a>
            <p>After installation, open <strong>Wireless setup</strong> and enter the HTTPS address and device key from your ride organizer.</p>
            <details>
                <summary>SHA-256 checksum</summary>
                <code>{{ $checksum }}</code>
            </details>
        @else
            <p class="status">The Android download is currently unavailable.</p>
        @endif
    </main>
</body>
</html>
