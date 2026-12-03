<?php

use App\Backup\Age;
use App\Backup\BackupException;
use App\Backup\ClusterConfig;
use App\Backup\Drivers\MysqlDriver;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;

function mysqlCluster(array $overrides = []): ClusterConfig
{
    return new ClusterConfig(...[
        'name' => 'main',
        'driver' => 'mysql',
        'host' => 'db.example.test',
        'port' => 3306,
        'username' => 'admin',
        'password' => 'pa"ss\\word',
        ...$overrides,
    ]);
}

/** Fakes every process, answering `mysqldump --version` with $version. */
function fakeMysqldumpVersion(string $version): void
{
    Process::fake(fn (PendingProcess $process) => $process->command === ['mysqldump', '--version']
        ? Process::result($version."\n")
        : Process::result());
}

/** Whether a faked process is the dump pipeline. */
function isDump(PendingProcess $process): bool
{
    return $process->command[0] === 'bash' && ($process->command[5] ?? null) === 'dump';
}

/**
 * Puts a stand-in mysqldump first on PATH: it prints $body, then exits with
 * $exitCode. Returns a closure that restores PATH.
 */
function fakeMysqldumpOnPath(string $dir, string $body, int $exitCode = 0): Closure
{
    mkdir($bin = $dir.'/bin');
    file_put_contents($bin.'/mysqldump', "#!/bin/sh\nif [ \"\$1\" = --version ]; then echo 'mysqldump  Ver 8.0.46'; exit 0; fi\nprintf '%s' ".escapeshellarg($body)."\nexit {$exitCode}\n");
    chmod($bin.'/mysqldump', 0755);

    // Symfony's Process reads $_ENV and $_SERVER as well as getenv().
    $saved = [getenv('PATH'), $_ENV['PATH'] ?? null, $_SERVER['PATH'] ?? null];
    $path = $bin.':'.$saved[0];
    putenv("PATH={$path}");
    $_ENV['PATH'] = $_SERVER['PATH'] = $path;

    return function () use ($saved) {
        putenv('PATH='.$saved[0]);
        [, $_ENV['PATH'], $_SERVER['PATH']] = $saved;
    };
}

/** A stand-in for age: honours "-o <file>" and copies its input file there. */
function fakeAge(string $dir): string
{
    file_put_contents($age = $dir.'/age', "#!/bin/sh\nwhile [ \$# -gt 1 ]; do case \"\$1\" in -o) out=\"\$2\"; shift;; esac; shift; done\ncp \"\$1\" \"\$out\"\n");
    chmod($age, 0755);

    return $age;
}

function tempDir(): string
{
    $dir = sys_get_temp_dir().'/cloud-db-backup-driver-'.bin2hex(random_bytes(4));
    mkdir($dir, 0700, true);

    return $dir;
}

it('keeps the password in a private credentials file, never on the command line', function () {
    Process::fake(['*' => Process::result("app\nmysql\n")]);
    $driver = new MysqlDriver(mysqlCluster(), $dir = tempDir(), 60);

    $driver->databases();

    $file = realpath(glob($dir.'/my-*')[0]);
    expect(substr(sprintf('%o', fileperms($file)), -4))->toBe('0600')
        ->and(file_get_contents($file))->toContain('password="pa\\"ss\\\\word"');

    Process::assertRan(function (PendingProcess $process) use ($file) {
        $command = implode(' ', $process->command);

        return $process->command[1] === '--defaults-extra-file='.$file && ! str_contains($command, 'pa"ss');
    });

    $driver->close();
    expect(glob($dir.'/my-*'))->toBe([]);
});

it('treats bad credentials as permanent and connection errors as transient', function () {
    $driver = new MysqlDriver(mysqlCluster(), tempDir(), 60);

    expect($driver->isPermanent("ERROR 1045 (28000): Access denied for user 'root'@'localhost'"))->toBeTrue()
        ->and($driver->isPermanent('ERROR 1044 (42000): Access denied for user to database'))->toBeTrue()
        ->and($driver->isPermanent('ERROR 9001 (HY000): Max connect timeout reached while reaching hostgroup 75010'))->toBeFalse()
        ->and($driver->isPermanent("ERROR 2003 (HY000): Can't connect to MySQL server"))->toBeFalse();
});

it('leaves the password out of the credentials file when there is none', function () {
    Process::fake();
    new MysqlDriver(mysqlCluster(['password' => '']), $dir = tempDir(), 60);

    expect(file_get_contents(glob($dir.'/my-*')[0]))->not->toContain('password');
});

it('lists databases without the system ones', function () {
    Process::fake(['*' => Process::result("information_schema\nlaratix_production\nmysql\nperformance_schema\nsys\npollstr_production\n")]);

    expect((new MysqlDriver(mysqlCluster(), tempDir(), 60))->databases())->toBe(['laratix_production', 'pollstr_production']);
});

it('dumps a consistent snapshot without table locks', function () {
    Process::fake();

    (new MysqlDriver(mysqlCluster(), tempDir(), 60))->dump('laratix_production', '/tmp/out.raw');

    Process::assertRan(fn (PendingProcess $process) => isDump($process)
        && $process->command[6] === '/tmp/out.raw'
        && $process->command[7] === 'mysqldump'
        && in_array('--single-transaction', $process->command, true)
        && in_array('--routines', $process->command, true)
        && end($process->command) === 'laratix_production');
});

it('turns off the GTID position with MySQL\'s mysqldump, so it never flushes or locks tables', function () {
    fakeMysqldumpVersion('mysqldump  Ver 8.0.46-0ubuntu0.24.04.5 for Linux on aarch64 ((Ubuntu))');
    $driver = new MysqlDriver(mysqlCluster(), tempDir(), 60);

    $driver->dump('app', '/tmp/a.raw');
    $driver->dump('other', '/tmp/b.raw');

    Process::assertRanTimes(fn (PendingProcess $process) => $process->command === ['mysqldump', '--version'], 1);
    Process::assertRanTimes(fn (PendingProcess $process) => isDump($process)
        && in_array('--set-gtid-purged=OFF', $process->command, true), 2);
});

it('leaves --set-gtid-purged out for MariaDB\'s mysqldump, which does not know it', function () {
    fakeMysqldumpVersion('mysqldump  Ver 10.19 Distrib 10.11.13-MariaDB, for debian-linux-gnu (aarch64)');

    (new MysqlDriver(mysqlCluster(), tempDir(), 60))->dump('app', '/tmp/out.raw');

    Process::assertRan(fn (PendingProcess $process) => end($process->command) === 'app'
        && ! in_array('--set-gtid-purged=OFF', $process->command, true));
});

it('dumps events by default and leaves them out when the cluster turns them off', function () {
    Process::fake();

    (new MysqlDriver(mysqlCluster(), tempDir(), 60))->dump('with_events', '/tmp/a.raw');
    (new MysqlDriver(mysqlCluster(['name' => 'readonly', 'events' => false]), tempDir(), 60))->dump('without_events', '/tmp/b.raw');

    Process::assertRan(fn (PendingProcess $process) => isDump($process)
        && end($process->command) === 'with_events'
        && in_array('--events', $process->command, true));
    Process::assertRan(fn (PendingProcess $process) => isDump($process)
        && end($process->command) === 'without_events'
        && ! in_array('--events', $process->command, true)
        && in_array('--triggers', $process->command, true));
});

it('reports a failed dump with the client error', function () {
    Process::fake(['*' => Process::result(errorOutput: "mysqldump: Got error: 1045: Access denied\n", exitCode: 2)]);

    (new MysqlDriver(mysqlCluster(), tempDir(), 60))->dump('app', '/tmp/out.raw');
})->throws(BackupException::class, 'mysqldump of app failed (exit 2): mysqldump: Got error: 1045: Access denied');

it('always asks for utf8mb4, so 4-byte characters survive', function () {
    Process::fake();

    (new MysqlDriver(mysqlCluster(), tempDir(), 60))->dump('app', '/tmp/out.raw');

    Process::assertRan(fn (PendingProcess $process) => isDump($process)
        && $process->command[9] === '--default-character-set=utf8mb4');
});

it('adds --ssl when the cluster asks for it, and verifies the certificate on "verify"', function () {
    Process::fake();

    (new MysqlDriver(mysqlCluster(['ssl' => 'true']), tempDir(), 60))->ping();
    (new MysqlDriver(mysqlCluster(['name' => 'strict', 'ssl' => 'verify']), tempDir(), 60))->ping();

    Process::assertRan(fn (PendingProcess $process) => in_array('--ssl', $process->command, true)
        && ! in_array('--ssl-verify-server-cert', $process->command, true));
    Process::assertRan(fn (PendingProcess $process) => in_array('--ssl-verify-server-cert', $process->command, true));
});

it('accepts a complete compressed dump and rejects a truncated, corrupt or empty one', function () {
    $driver = new MysqlDriver(mysqlCluster(), $dir = tempDir(), 60);

    file_put_contents($complete = $dir.'/complete.gz', gzencode("CREATE TABLE t (id int);\n\n-- Dump completed on 2026-11-10 10:09:32\n"));
    file_put_contents($truncated = $dir.'/truncated.gz', gzencode("CREATE TABLE t (id int);\nINSERT INTO t VALUES (1),(2"));
    $full = gzencode(str_repeat("INSERT INTO t VALUES (1);\n", 5000)."-- Dump completed on 2026-11-10 10:09:32\n");
    file_put_contents($corrupt = $dir.'/corrupt.gz', substr($full, 0, intdiv(strlen($full), 2)));
    touch($empty = $dir.'/empty.gz');

    $driver->verify($complete);

    expect(fn () => $driver->verify($truncated))->toThrow(BackupException::class, 'incomplete')
        ->and(fn () => $driver->verify($corrupt))->toThrow(BackupException::class, 'corrupt')
        ->and(fn () => $driver->verify($empty))->toThrow(BackupException::class, 'empty');
});

it('streams the dump through gzip, drops the MariaDB sandbox line, and encrypts it', function () {
    $dir = tempDir();
    $restorePath = fakeMysqldumpOnPath($dir, implode("\n", [
        '/*M!999999\- enable the sandbox mode */ ',
        '-- MariaDB dump 10.19',
        'INSERT INTO notes VALUES (\'enable the sandbox mode\');',
        '-- Dump completed on 2026-11-10 10:09:32',
        '',
    ]));

    try {
        $driver = new MysqlDriver(mysqlCluster(), $dir, 60);
        $driver->dump('app', $compressed = $dir.'/app.raw');
        $driver->verify($compressed);
        $driver->encrypt($compressed, $out = $dir.'/app.sql.gz.age', new Age(fakeAge($dir), ['age1a', 'age1b']));
    } finally {
        $restorePath();
    }

    expect(gzdecode((string) file_get_contents($compressed)))->toBe(implode("\n", [
        '-- MariaDB dump 10.19',
        'INSERT INTO notes VALUES (\'enable the sandbox mode\');',
        '-- Dump completed on 2026-11-10 10:09:32',
        '',
    ]))->and(file_get_contents($out))->toBe(file_get_contents($compressed));
});

it('fails the dump when mysqldump fails, even though gzip succeeds', function () {
    $dir = tempDir();
    $restorePath = fakeMysqldumpOnPath($dir, "CREATE TABLE t (id int);\n", exitCode: 2);

    try {
        (new MysqlDriver(mysqlCluster(), $dir, 60))->dump('app', $dir.'/app.raw');
    } finally {
        $restorePath();
    }
})->throws(BackupException::class, 'mysqldump of app failed (exit 2): no error output');
