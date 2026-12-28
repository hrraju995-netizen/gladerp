<?php

namespace Tests\Unit;

use Closure;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\IntegrationMigrationManifest;

/** Synthetic readers only: no temporary files, application boot or database access. */
class IntegrationMigrationManifestTest extends TestCase
{
    private const FIRST = '2026_11_26_000001_first.php';

    private const SECOND = '2026_11_26_000002_second.php';

    public function test_contents_are_hashed_in_filename_order_without_executing_php(): void
    {
        $calls = [];
        $contents = '<?php throw new RuntimeException("Must never execute");';
        $manifest = IntegrationMigrationManifest::capture([self::SECOND, self::FIRST], static function (string $name) use (&$calls, $contents): string {
            $calls[] = $name;

            return $contents;
        });
        $this->assertSame([self::FIRST, self::SECOND], $calls);
        $this->assertSame([self::FIRST => hash('sha256', $contents), self::SECOND => hash('sha256', $contents)], $manifest);
        $this->assertSame($manifest, IntegrationMigrationManifest::compare($manifest, array_reverse($manifest, true)));
    }

    public function test_all_names_are_checked_before_any_reader_call(): void
    {
        foreach ([[], [self::FIRST, self::FIRST], [self::FIRST, '../outside.php'], [self::FIRST, '.env.testing'], [self::FIRST, null], [self::FIRST, self::SECOND.':stream'], [1 => self::FIRST]] as $names) {
            $calls = 0;
            $this->rejects(static function () use ($names, &$calls): void {
                IntegrationMigrationManifest::capture($names, static function (string $name) use (&$calls): string {
                    $calls++;

                    return 'unreachable';
                });
            });
            $this->assertSame(0, $calls);
        }
    }

    public function test_reader_failures_and_invalid_contents_fail_closed_without_disclosing_details(): void
    {
        foreach ([false, null, '', [], str_repeat('x', 2097153)] as $contents) {
            $this->rejects(static fn () => IntegrationMigrationManifest::capture([self::FIRST], static fn (): mixed => $contents));
        }
        $this->rejects(static fn () => IntegrationMigrationManifest::capture([self::FIRST], static function (): never {
            throw new RuntimeException('synthetic-sensitive-detail');
        }));
    }

    public function test_added_missing_or_modified_files_do_not_refresh_the_reviewed_snapshot(): void
    {
        $reviewed = [self::FIRST => str_repeat('a', 64), self::SECOND => str_repeat('b', 64)];
        foreach ([[], [self::FIRST => str_repeat('a', 64)], array_replace($reviewed, [self::FIRST => str_repeat('c', 64)]), $reviewed + ['2026_11_26_000003_third.php' => str_repeat('c', 64)]] as $observed) {
            $this->rejects(static fn () => IntegrationMigrationManifest::compare($observed, $reviewed));
        }
        $this->assertSame([self::FIRST => str_repeat('a', 64), self::SECOND => str_repeat('b', 64)], $reviewed);
    }

    public function test_invalid_reviewed_manifest_is_rejected_even_if_observed_data_matches(): void
    {
        foreach ([[], ['../outside.php' => str_repeat('a', 64)], [self::FIRST => ''], [self::FIRST => str_repeat('A', 64)], [self::FIRST => null]] as $manifest) {
            $this->rejects(static fn () => IntegrationMigrationManifest::compare($manifest, $manifest));
        }
    }

    private function rejects(Closure $operation): void
    {
        try {
            $operation();
            $this->fail('Unsafe migration manifest accepted.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Integration migration manifest rejected.', $exception->getMessage());
            $this->assertNull($exception->getPrevious());
        }
    }
}
