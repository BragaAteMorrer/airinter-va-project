<?php
// Execute only against an isolated, disposable restored staging database.
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || $argc !== 3 || !in_array($argv[1], ['promethee', 'airinter-id'], true)) {
    fwrite(STDERR, "Usage: php ops/lot19/migration_rehearsal.php <service> <expected-staging-database>\n");
    exit(2);
}
$service = $argv[1];
$expected = $argv[2];
if (!preg_match('/^lot19_rehearsal_[a-z0-9_]+$/D', $expected)) {
    fwrite(STDERR, "A dedicated lot19_rehearsal_* database is required.\n");
    exit(2);
}
$directory = dirname(__DIR__, 2).'/'.$service;
chdir($directory);
require $directory.'/vendor/autoload.php';
$app = require $directory.'/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();
if (!$app->environment('staging', 'testing') || config('app.debug')) {
    fwrite(STDERR, "An isolated staging/testing environment with debug off is required.\n");
    exit(2);
}
$connection = Illuminate\Support\Facades\DB::connection();
if (!in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)
    || $connection->getDatabaseName() !== $expected
    || ($connection->selectOne('SELECT DATABASE() AS db')->db ?? null) !== $expected) {
    fwrite(STDERR, "Unexpected database connection; refusing migration.\n");
    exit(2);
}
if (getenv('LOT19_ISOLATED_RESTORE_CONFIRMED') !== 'yes') {
    fwrite(STDERR, "Explicit confirmation of isolated restored database required.\n");
    exit(2);
}
foreach ([['migrate:status', []], ['migrate', ['--force' => true]], ['migrate:status', []]] as [$command, $options]) {
    $status = $kernel->call($command, $options + ['--no-interaction' => true]);
    if ($status !== 0) {
        fwrite(STDERR, "Migration rehearsal failed at ".$command."\n");
        exit(1);
    }
}
echo json_encode(['service' => $service, 'database' => $expected, 'migration_rehearsal' => 'pass'], JSON_THROW_ON_ERROR).PHP_EOL;
