<?php

declare(strict_types=1);
use Tests\IntegrationMigrationManifest;

/** Offline source-manifest check only. No Composer autoload, Laravel or database access. */
$arguments = $_SERVER['argv'] ?? null;
if (PHP_SAPI !== 'cli' || ! is_array($arguments) || count($arguments) !== 1) {
    echo 'Integration preflight accepts no arguments.'.PHP_EOL;
    exit(2);
}

try {
    require __DIR__.'/IntegrationMigrationManifest.php';

    $manifest = IntegrationMigrationManifest::verifyProject();
    echo 'Migration source snapshot matches: '.count($manifest).' files.'.PHP_EOL;
    echo 'No database connection or migration executed. Infrastructure and execution approval remain required.'.PHP_EOL;
    exit(0);
} catch (Throwable) {
    echo 'Integration source preflight failed. No migration executed.'.PHP_EOL;
    exit(1);
}
