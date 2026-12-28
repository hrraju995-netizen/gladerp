<?php

declare(strict_types=1);

namespace Tests;

use Closure;
use RuntimeException;
use Throwable;

/**
 * Reads migration bytes without requiring/evaluating PHP or booting the application.
 * A snapshot is not permission to execute it. ACLs, hard links and replacement races
 * require independent controls and revalidation by any future execution harness.
 */
final class IntegrationMigrationManifest
{
    private const MAX_BYTES = 2097152;

    /** @return array<string, string> */
    public static function verifyProject(): array
    {
        try {
            $root = dirname(__DIR__);
            foreach ([$root, $root.'/database', $root.'/database/migrations', __DIR__] as $path) {
                self::assertCanonical($path);
            }
            $directory = $root.'/database/migrations';
            $names = @scandir($directory);
            if ($names === false) {
                self::reject();
            }
            $names = array_values(array_diff($names, ['.', '..']));
            $observed = self::capture($names, static fn (string $name): string => self::readFile($directory.'/'.$name));
            $reviewed = json_decode(self::readFile(__DIR__.'/integration-migrations.json'), true, 512, JSON_THROW_ON_ERROR);
            if (! is_array($reviewed)) {
                self::reject();
            }

            return self::compare($observed, $reviewed);
        } catch (Throwable) {
            self::reject();
        }
    }

    /**
     * Reader seam for synthetic tests. Validate every filename before invoking it.
     *
     * @param  list<mixed>  $names
     * @param  Closure(string): mixed  $read
     * @return array<string, string>
     */
    public static function capture(array $names, Closure $read): array
    {
        if ($names === [] || ! array_is_list($names)) {
            self::reject();
        }
        $seen = [];
        foreach ($names as $name) {
            self::validateName($name);
            if (isset($seen[$name])) {
                self::reject();
            }
            $seen[$name] = true;
        }
        sort($names, SORT_STRING);
        $manifest = [];
        foreach ($names as $name) {
            try {
                $contents = $read($name);
            } catch (Throwable) {
                self::reject();
            }
            if (! is_string($contents) || $contents === '' || strlen($contents) > self::MAX_BYTES) {
                self::reject();
            }
            $manifest[$name] = hash('sha256', $contents);
        }

        return $manifest;
    }

    /**
     * @param  array<string, mixed>  $observed
     * @param  array<string, mixed>  $reviewed
     * @return array<string, string>
     */
    public static function compare(array $observed, array $reviewed): array
    {
        foreach ([$observed, $reviewed] as $manifest) {
            if ($manifest === []) {
                self::reject();
            }
            foreach ($manifest as $name => $digest) {
                self::validateName($name);
                if (! is_string($digest) || preg_match('/^[a-f0-9]{64}$/D', $digest) !== 1) {
                    self::reject();
                }
            }
        }
        ksort($observed, SORT_STRING);
        ksort($reviewed, SORT_STRING);
        if ($observed !== $reviewed) {
            self::reject();
        }

        return $observed;
    }

    private static function validateName(mixed $name): void
    {
        if (! is_string($name) || preg_match('/^[0-9]{4}_[0-9]{2}_[0-9]{2}_[0-9]{6}_[a-z0-9_]+\.php$/D', $name) !== 1) {
            self::reject();
        }
    }

    private static function assertCanonical(string $path): void
    {
        $resolved = realpath($path);
        $expected = str_replace('\\', '/', $path);
        $actual = $resolved === false ? '' : str_replace('\\', '/', $resolved);
        if (is_link($path) || $resolved === false
            || (PHP_OS_FAMILY === 'Windows' ? strcasecmp($actual, $expected) !== 0 : $actual !== $expected)
        ) {
            self::reject();
        }
    }

    private static function readFile(string $path): string
    {
        self::assertCanonical($path);
        if (! is_file($path)) {
            self::reject();
        }
        $contents = @file_get_contents($path, false, null, 0, self::MAX_BYTES + 1);
        if (! is_string($contents) || $contents === '' || strlen($contents) > self::MAX_BYTES) {
            self::reject();
        }

        return $contents;
    }

    private static function reject(): never
    {
        throw new RuntimeException('Integration migration manifest rejected.');
    }
}
