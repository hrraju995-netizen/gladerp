<?php

namespace Tests\Unit;

use App\AdministratorAccessChange;
use DomainException;
use PHPUnit\Framework\TestCase;

class AdministratorAccessChangeTest extends TestCase
{
    public function test_initial_grant_revoke_and_regrant_preserve_monotonic_versions(): void
    {
        $grant = AdministratorAccessChange::plan(false, 0, true, 0);
        $this->assertFalse($grant->before);
        $this->assertTrue($grant->after);
        $this->assertSame(1, $grant->version);
        $this->assertTrue($grant->changed);
        $revoke = AdministratorAccessChange::plan(true, 1, false, 1);
        $this->assertTrue($revoke->before);
        $this->assertFalse($revoke->after);
        $this->assertSame(2, $revoke->version);
        $this->assertTrue($revoke->changed);
        $this->assertSame(3, AdministratorAccessChange::plan(false, 2, true, 2)->version);
    }

    public function test_no_change_does_not_increment_version(): void
    {
        foreach ([[false, 0], [true, 1], [false, 2147483647]] as [$enabled, $version]) {
            $change = AdministratorAccessChange::plan($enabled, $version, $enabled, $version);
            $this->assertFalse($change->changed);
            $this->assertSame($version, $change->version);
        }
    }

    public function test_stale_invalid_and_overflow_transitions_reject(): void
    {
        foreach ([[false, 0, true, 1], [true, 0, false, 0], [false, -1, true, -1],
            [false, 2, true, 1], [true, 2147483647, false, 2147483647], [false, 2147483648, true, 2147483648]] as $input) {
            try {
                AdministratorAccessChange::plan(...$input);
                $this->fail('Invalid access transition accepted.');
            } catch (DomainException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
