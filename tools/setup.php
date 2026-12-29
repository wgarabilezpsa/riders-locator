<?php

// Called from either application directory after Composer installs its locked dependencies.
use Dotenv\Dotenv;
use Illuminate\Encryption\Encrypter;

require getcwd().'/vendor/autoload.php';

$app = basename(getcwd());
if (! is_file('.env')) {
    $example = file_get_contents('.env.example');
    $key = 'base64:'.base64_encode(Encrypter::generateKey('AES-256-CBC'));
    $contents = preg_replace('/^APP_KEY=\r?$/m', 'APP_KEY='.$key, $example, count: $matches);
    if ($matches !== 1 || ! ($file = fopen('.env', 'x'))) {
        throw new RuntimeException("Could not initialize $app/.env.");
    }
    if (fwrite($file, $contents) !== strlen($contents)) {
        throw new RuntimeException("Could not finish writing $app/.env.");
    }
    fclose($file);
    echo "Created $app/.env with a new local application key.\n";
} else {
    echo "Keeping existing $app/.env.\n";
}

$settings = Dotenv::parse(file_get_contents('.env'));
if (empty($settings['APP_KEY']) && ! getenv('APP_KEY')) {
    fwrite(STDERR, "Missing APP_KEY in $app/.env. Restore the existing key, or run php artisan key:generate for a new installation.\n");
    exit(1);
}

if ($app === 'server') {
    echo "Configure a dedicated MySQL 8.4 database in server/.env, then run php artisan migrate from server/.\n";
} elseif ($app === 'mobile') {
    if (! is_file('database/database.sqlite') && ! touch('database/database.sqlite')) {
        throw new RuntimeException('Could not create the local mobile SQLite file.');
    }
    echo "Set NATIVEPHP_APP_ID in mobile/.env before building for Android.\n";
}
