<?php

// Run the suite on a new MySQL instance, independent of Laragon's running service.
use Illuminate\Filesystem\Filesystem;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

require __DIR__.'/../vendor/autoload.php';

chdir(dirname(__DIR__));
$laragon = glob(dirname(PHP_BINARY, 3).'/mysql/mysql-8.4*/bin', GLOB_ONLYDIR);
$binary = getenv('RIDERS_MYSQLD') ?: (new ExecutableFinder)->find('mysqld', null, $laragon);
if (! $binary || ! str_contains((new Process([$binary, '--no-defaults', '--version']))->mustRun()->getOutput(), 'Ver 8.4.')) {
    fwrite(STDERR, "Set RIDERS_MYSQLD to the MySQL 8.4 mysqld executable, or see server/README.md for an existing test instance.\n");
    exit(1);
}

$socket = stream_socket_server('tcp://127.0.0.1:0');
$port = explode(':', stream_socket_get_name($socket, false))[1];
fclose($socket);

$temp = realpath(sys_get_temp_dir());
if (! $temp) {
    throw new RuntimeException('Cannot locate the system temporary directory.');
}
$dir = $temp.DIRECTORY_SEPARATOR.'riders-mysql-'.bin2hex(random_bytes(8));
if (! mkdir($dir, 0700)) {
    throw new RuntimeException('Cannot create the temporary MySQL directory.');
}

$rootPassword = bin2hex(random_bytes(24));
$password = bin2hex(random_bytes(24));
$base = [$binary, '--no-defaults', '--datadir='.$dir.'/data', '--secure-file-priv=NULL', '--skip-log-bin',
    '--innodb-flush-log-at-trx-commit=2', '--innodb-doublewrite=OFF'];
$server = new Process([...$base, '--bind-address=127.0.0.1', '--port='.$port, '--mysqlx=OFF',
    '--socket='.$dir.'/mysql.sock', '--init-file='.$dir.'/init.sql']);
$server->setTimeout(null);

try {
    echo "Starting isolated MySQL 8.4...\n";
    (new Process([...$base, '--initialize-insecure']))->setTimeout(180)->mustRun();
    // MySQL processes this file before accepting connections. Only the harness has admin access.
    $sql = <<<SQL
        ALTER USER 'root'@'localhost' IDENTIFIED BY '$rootPassword';
        CREATE DATABASE riders_testing;
        CREATE USER 'riders_test'@'127.0.0.1' IDENTIFIED BY '$password';
        GRANT ALL ON `riders\\_testing`.* TO 'riders_test'@'127.0.0.1';
        CREATE DATABASE riders_decoy_testing;
        CREATE TABLE riders_decoy_testing.sentinel (id INT PRIMARY KEY);
        INSERT INTO riders_decoy_testing.sentinel VALUES (1);
        SQL;
    if (file_put_contents($dir.'/init.sql', $sql) !== strlen($sql)) {
        throw new RuntimeException('Could not write the isolated database configuration.');
    }
    $server->start();
    $deadline = time() + 90;
    do {
        try {
            $admin = new PDO("mysql:host=127.0.0.1;port=$port", 'root', $rootPassword);
            break;
        } catch (PDOException) {
            if (! $server->isRunning() || time() >= $deadline) {
                throw new RuntimeException('Temporary MySQL did not start. Check the MySQL installation and temporary directory permissions.');
            }
            usleep(100000);
        }
    } while (true);

    $restricted = new PDO("mysql:host=127.0.0.1;port=$port;dbname=riders_testing", 'riders_test', $password);
    $grants = $restricted->query('SHOW GRANTS')->fetchAll(PDO::FETCH_COLUMN);
    foreach ($grants as $grant) {
        if (! str_starts_with($grant, 'GRANT USAGE ON *.* TO ')
            && ! str_starts_with($grant, 'GRANT ALL PRIVILEGES ON `riders\_testing`.* TO ')) {
            throw new RuntimeException('Unexpected privilege outside the disposable schema.');
        }
    }
    unset($restricted);
    echo "Verified isolated MySQL grants.\n";

    $env = [
        'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_HOST' => '127.0.0.1',
        'DB_PORT' => $port, 'DB_USERNAME' => 'riders_test', 'DB_PASSWORD' => $password,
        'DB_DATABASE' => 'riders_testing',
    ];
    $probe = new Process([PHP_BINARY, 'vendor/bin/phpunit', '--filter=test_leader_can_create_invite_start_and_close_a_ride'],
        null, ['DB_DATABASE' => 'riders_decoy_testing'] + $env);
    $probe->run();
    if ($probe->isSuccessful() || ! str_contains($probe->getOutput(), 'Unsafe test database configuration')
        || $admin->query('SELECT id FROM riders_decoy_testing.sentinel')->fetchColumn() !== 1) {
        throw new RuntimeException('The database isolation check failed. Refusing to run the suite.');
    }
    echo "Decoy refused, sentinel intact.\n";

    $tests = new Process([PHP_BINARY, 'artisan', 'test', ...array_slice($argv, 1)], null, $env);
    $status = $tests->setTimeout(null)->run(fn ($type, $output) => fwrite($type === Process::ERR ? STDERR : STDOUT, $output));
} finally {
    try {
        if (isset($admin) && $server->isRunning()) {
            $admin->exec('SHUTDOWN');
            $server->wait();
        }
    } finally {
        $server->stop();
        if (realpath($dir) !== $dir || ! (new Filesystem)->deleteDirectory($dir) || is_dir($dir)) {
            throw new RuntimeException("Could not clean up the temporary test directory $dir.");
        }
    }
}

exit($status);
