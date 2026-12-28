<?php

use PHPUnit\TextUI\Application;

/** Run only the repository's Default suite; reject arguments before autoloading. */
$launcherArguments = $_SERVER['argv'] ?? null;

if (PHP_SAPI !== 'cli' || ! is_array($launcherArguments) || count($launcherArguments) !== 1) {
    fwrite(STDERR, 'The default test launcher accepts no arguments.'.PHP_EOL);
    exit(2);
}

$projectRoot = dirname(__DIR__);

if (! chdir($projectRoot)) {
    fwrite(STDERR, 'Unable to select the project directory.'.PHP_EOL);
    exit(2);
}

$phpunitArguments = [
    $projectRoot.'/vendor/phpunit/phpunit/phpunit',
    '--configuration',
    $projectRoot.'/phpunit.xml',
    '--testsuite',
    'Default',
];

/** Keep framework argument readers consistent with the fixed PHPUnit invocation. */
$_SERVER['argv'] = $argv = $phpunitArguments;
$_SERVER['argc'] = $argc = count($phpunitArguments);

if (! defined('PHPUNIT_COMPOSER_INSTALL')) {
    define('PHPUNIT_COMPOSER_INSTALL', $projectRoot.'/vendor/autoload.php');
}

require $projectRoot.'/vendor/autoload.php';

exit((new Application)->run($phpunitArguments));
