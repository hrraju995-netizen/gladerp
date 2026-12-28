<?php

declare(strict_types=1);

namespace App;

use DomainException;

/**
 * Immutable user role assignment and user-specific grant/revoke override profile.
 * Separates user-wise role baseline from explicit user-level overrides while blocking self-edits.
 */
final readonly class UserPermissionProfileDocument
{
    /**
     * @param  list<ErpRole>  $roles
     * @param  list<string>  $grantedOverrides
     * @param  list<string>  $revokedOverrides
     */
    private function __construct(
        public int $userId,
        public array $roles,
        public array $grantedOverrides,
        public array $revokedOverrides,
        public int $version,
        public ?int $updatedBy,
        public ?string $reason,
    ) {
        if ($this->userId < 1 || $this->version < 0 || $this->version > 2147483647) {
            throw new DomainException('Invalid user permission profile identity or version.');
        }

        if ($this->version === 0) {
            if ($this->roles !== [] || $this->grantedOverrides !== [] || $this->revokedOverrides !== []
                || $this->updatedBy !== null || $this->reason !== null) {
                throw new DomainException('Version zero permission profile must be empty.');
            }
        } else {
            if ($this->updatedBy === null || $this->updatedBy < 1 || $this->updatedBy === $this->userId) {
                throw new DomainException('Permission profile updates require a distinct actor identity.');
            }
            if ($this->reason === null || ! self::validReason($this->reason)) {
                throw new DomainException('Permission profile updates require a valid audit reason.');
            }
        }

        ErpPermissionCatalog::resolveEffective($this->roles, $this->grantedOverrides, $this->revokedOverrides);
    }

    public static function empty(int $userId): self
    {
        return new self($userId, [], [], [], 0, null, null);
    }

    /**
     * @param  list<ErpRole|string>  $roles
     * @param  list<string>  $grantedOverrides
     * @param  list<string>  $revokedOverrides
     */
    public function assign(
        int $actorId,
        int $expectedVersion,
        array $roles,
        array $grantedOverrides,
        array $revokedOverrides,
        string $reason,
    ): self {
        if ($actorId < 1 || $actorId === $this->userId) {
            throw new DomainException('Users cannot modify their own ERP permissions.');
        }
        if ($expectedVersion !== $this->version) {
            throw new DomainException('Stale user permission profile version.');
        }
        if ($this->version >= 2147483647) {
            throw new DomainException('User permission profile version limit reached.');
        }

        $normalizedRoles = self::normalizeRoles($roles);
        $normalizedGrants = self::normalizeAbilities($grantedOverrides, 'granted overrides');
        $normalizedRevokes = self::normalizeAbilities($revokedOverrides, 'revoked overrides');
        $normalizedReason = self::normalizeReason($reason);

        return new self(
            userId: $this->userId,
            roles: $normalizedRoles,
            grantedOverrides: $normalizedGrants,
            revokedOverrides: $normalizedRevokes,
            version: $this->version + 1,
            updatedBy: $actorId,
            reason: $normalizedReason,
        );
    }

    /**
     * @return list<string>
     */
    public function effectiveAbilities(): array
    {
        return ErpPermissionCatalog::resolveEffective(
            $this->roles,
            $this->grantedOverrides,
            $this->revokedOverrides,
        );
    }

    public function allows(string $ability): bool
    {
        return in_array($ability, $this->effectiveAbilities(), true);
    }

    public function fingerprint(): string
    {
        return hash('sha256', json_encode($this->snapshot(), JSON_THROW_ON_ERROR));
    }

    /**
     * @return array{
     *     user_id: int,
     *     roles: list<string>,
     *     granted_overrides: list<string>,
     *     revoked_overrides: list<string>,
     *     version: int,
     *     updated_by: ?int,
     *     reason: ?string
     * }
     */
    public function snapshot(): array
    {
        return [
            'user_id' => $this->userId,
            'roles' => array_map(static fn (ErpRole $role): string => $role->value, $this->roles),
            'granted_overrides' => $this->grantedOverrides,
            'revoked_overrides' => $this->revokedOverrides,
            'version' => $this->version,
            'updated_by' => $this->updatedBy,
            'reason' => $this->reason,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function restore(array $data): self
    {
        $keys = ['user_id', 'roles', 'granted_overrides', 'revoked_overrides', 'version', 'updated_by', 'reason'];
        if (count($data) !== count($keys) || array_diff($keys, array_keys($data)) !== []
            || ! is_int($data['user_id']) || ! is_array($data['roles'])
            || ! is_array($data['granted_overrides']) || ! is_array($data['revoked_overrides'])
            || ! is_int($data['version'])
            || ($data['updated_by'] !== null && ! is_int($data['updated_by']))
            || ($data['reason'] !== null && ! is_string($data['reason']))) {
            throw new DomainException('Invalid user permission profile snapshot.');
        }

        if ($data['version'] === 0) {
            if ($data['roles'] !== [] || $data['granted_overrides'] !== [] || $data['revoked_overrides'] !== []
                || $data['updated_by'] !== null || $data['reason'] !== null) {
                throw new DomainException('Invalid empty user permission profile snapshot.');
            }

            return self::empty($data['user_id']);
        }

        return new self(
            userId: $data['user_id'],
            roles: self::normalizeRoles($data['roles']),
            grantedOverrides: self::normalizeAbilities($data['granted_overrides'], 'granted overrides'),
            revokedOverrides: self::normalizeAbilities($data['revoked_overrides'], 'revoked overrides'),
            version: $data['version'],
            updatedBy: $data['updated_by'],
            reason: $data['reason'] === null ? null : self::normalizeReason($data['reason']),
        );
    }

    /**
     * @param  array<mixed>  $roles
     * @return list<ErpRole>
     */
    private static function normalizeRoles(array $roles): array
    {
        if (! array_is_list($roles)) {
            throw new DomainException('Roles must be a list.');
        }

        $byValue = [];
        foreach ($roles as $role) {
            $enum = $role instanceof ErpRole ? $role : (is_string($role) ? ErpRole::tryFrom($role) : null);
            if ($enum === null) {
                throw new DomainException('Unknown ERP role specified.');
            }
            if (isset($byValue[$enum->value])) {
                throw new DomainException('Duplicate ERP role specified.');
            }
            $byValue[$enum->value] = $enum;
        }
        ksort($byValue, SORT_STRING);

        return array_values($byValue);
    }

    /**
     * @param  array<mixed>  $abilities
     * @return list<string>
     */
    private static function normalizeAbilities(array $abilities, string $label): array
    {
        if (! array_is_list($abilities)) {
            throw new DomainException('Permission '.$label.' must be a list.');
        }

        $unique = [];
        foreach ($abilities as $ability) {
            if (! is_string($ability) || ! ErpPermissionCatalog::isKnown($ability)) {
                throw new DomainException('Unknown permission ability in '.$label.'.');
            }
            if (isset($unique[$ability])) {
                throw new DomainException('Duplicate permission ability in '.$label.'.');
            }
            $unique[$ability] = true;
        }

        $sorted = array_keys($unique);
        sort($sorted, SORT_STRING);

        return $sorted;
    }

    private static function normalizeReason(string $reason): string
    {
        $trimmed = trim($reason);
        if (! self::validReason($trimmed)) {
            throw new DomainException('Permission reason must be 1 to 255 single-line characters.');
        }

        return $trimmed;
    }

    private static function validReason(string $reason): bool
    {
        return preg_match('//u', $reason) === 1
            && preg_match('/[\x00-\x1f\x7f]/', $reason) !== 1
            && mb_strlen($reason) >= 1
            && mb_strlen($reason) <= 255;
    }
}
