<?php
declare(strict_types=1);

/**
 * Automatic database backup for Cocoa Field Station.
 *
 * CLI ONLY — schedule it daily (Windows Task Scheduler / cron).
 * It refuses to run over HTTP because dumps contain password hashes.
 *
 *   php backend/backup.php
 *
 * Writes backups/cocoa-backup-YYYYMMDD-HHMMSS.sql (gzip when available),
 * keeps the newest `backup_retention` files (default 7), and records
 * last_backup.json for the Super Admin dashboard.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Backups run from the command line only.\n");
}

$configPath = __DIR__ . '/config.php';
if (!is_file($configPath)) {
    fwrite(STDERR, "config.php not found. Copy config.example.php first.\n");
    exit(1);
}
$config = require $configPath;

$backupDir = trim((string)($config['backup_dir'] ?? ''));
if ($backupDir === '') {
    $backupDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'backups';
}
if (!is_dir($backupDir) && !mkdir($backupDir, 0700, true)) {
    fwrite(STDERR, "Could not create backup directory: {$backupDir}\n");
    exit(1);
}
// If the folder ever ends up under a web root, deny web access.
$htaccess = $backupDir . DIRECTORY_SEPARATOR . '.htaccess';
if (!is_file($htaccess)) {
    file_put_contents($htaccess, "Require all denied\nDeny from all\n");
}

$driver = (string)($config['db_driver'] ?? 'mysql');
$stamp = gmdate('Ymd-His');
$target = $backupDir . DIRECTORY_SEPARATOR . "cocoa-backup-{$stamp}.sql";
$started = time();

if ($driver === 'pgsql') {
    $tool = (string)($config['pg_dump_path'] ?? 'pg_dump');
    $dsn = trim((string)($config['db_dsn'] ?? ''));
    if ($dsn === '') {
        fwrite(STDERR, "Set db_dsn in config.php for PostgreSQL backups.\n");
        exit(1);
    }
    // pg_dump accepts a connection URI; credentials stay in config.php.
    $command = [$tool, '--no-owner', '--no-privileges', '-f', $target, $dsn];
    $env = null;
} else {
    $tool = (string)($config['mysqldump_path'] ?? '');
    if ($tool === '' || !is_file($tool)) {
        // Find XAMPP's mysqldump automatically on Windows.
        $candidates = ['C:\\xampp\\mysql\\bin\\mysqldump.exe', 'mysqldump'];
        $tool = 'mysqldump';
        foreach ($candidates as $candidate) {
            if (is_file($candidate)) { $tool = $candidate; break; }
        }
    }
    $command = [
        $tool,
        '--host=' . ($config['db_host'] ?? '127.0.0.1'),
        '--user=' . ($config['db_user'] ?? 'root'),
        '--single-transaction',
        '--routines',
        '--result-file=' . $target,
        (string)($config['db_name'] ?? 'cocoa_security'),
    ];
    // Password via environment, never on the command line.
    $env = ['MYSQL_PWD' => (string)($config['db_password'] ?? '')];
}

$process = proc_open(
    $command,
    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
    $pipes,
    null,
    $env === null ? null : array_merge(getenv(), $env)
);
if (!is_resource($process)) {
    fwrite(STDERR, "Could not start the dump tool: {$tool}\n");
    exit(1);
}
stream_get_contents($pipes[1]);
$stderr = stream_get_contents($pipes[2]);
fclose($pipes[1]);
fclose($pipes[2]);
$exitCode = proc_close($process);

if ($exitCode !== 0 || !is_file($target) || filesize($target) === 0) {
    @unlink($target);
    fwrite(STDERR, "Backup failed (exit {$exitCode}). {$stderr}\n");
    exit(1);
}

// Compress when zlib is available; keep the plain file otherwise.
$final = $target;
if (function_exists('gzopen')) {
    $gz = gzopen($target . '.gz', 'wb9');
    $in = fopen($target, 'rb');
    while (!feof($in)) {
        gzwrite($gz, fread($in, 1 << 20));
    }
    fclose($in);
    gzclose($gz);
    unlink($target);
    $final = $target . '.gz';
}

// Retention: keep the newest N backups.
$retention = max(1, (int)($config['backup_retention'] ?? 7));
$files = glob($backupDir . DIRECTORY_SEPARATOR . 'cocoa-backup-*.sql*') ?: [];
sort($files);
while (count($files) > $retention) {
    unlink(array_shift($files));
}

$manifest = [
    'file' => basename($final),
    'bytes' => filesize($final),
    'driver' => $driver,
    'database' => (string)($config['db_name'] ?? ''),
    'created_at' => gmdate('Y-m-d H:i:s') . ' UTC',
    'duration_seconds' => time() - $started,
    'retention' => $retention,
];
file_put_contents(
    $backupDir . DIRECTORY_SEPARATOR . 'last_backup.json',
    json_encode($manifest, JSON_PRETTY_PRINT)
);
echo "Backup complete: {$manifest['file']} ({$manifest['bytes']} bytes)\n";
