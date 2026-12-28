<?php

namespace App;

use DomainException;

/** Versioned state calculation only; does not authorize or persist access. */
final readonly class AdministratorAccessChange
{
    private function __construct(public bool $before, public bool $after, public int $version, public bool $changed) {}

    public static function plan(bool $enabled, int $currentVersion, bool $requested, int $expectedVersion): self
    {
        if ($currentVersion < 0 || $currentVersion > 2147483647 || $expectedVersion !== $currentVersion
            || ($currentVersion === 0 && $enabled)) {
            throw new DomainException('Invalid or stale administrator access state.');
        }
        if ($enabled === $requested) {
            return new self($enabled, $requested, $currentVersion, false);
        }
        if ($currentVersion >= 2147483647) {
            throw new DomainException('Administrator access version limit reached.');
        }

        return new self($enabled, $requested, $currentVersion + 1, true);
    }
}
