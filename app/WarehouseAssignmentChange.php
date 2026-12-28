<?php

namespace App;

use DomainException;

/** Pure set difference; grants no permission and changes no account state. */
final readonly class WarehouseAssignmentChange
{
    /** @param list<int> $before
     * @param  list<int>  $after
     * @param  list<int>  $added
     * @param  list<int>  $removed
     */
    private function __construct(public array $before, public array $after, public array $added, public array $removed) {}

    public static function between(mixed $current, mixed $requested): self
    {
        $before = self::identities($current);
        $after = self::identities($requested);

        return new self($before, $after, array_values(array_diff($after, $before)), array_values(array_diff($before, $after)));
    }

    public function changed(): bool
    {
        return $this->added !== [] || $this->removed !== [];
    }

    /** @return list<int> */
    public static function identities(mixed $values): array
    {
        if (! is_array($values) || ! array_is_list($values) || count($values) > 1000) {
            throw new DomainException('Invalid warehouse selection.');
        }
        $ids = [];
        foreach ($values as $value) {
            if ((! is_int($value) && ! is_string($value)) || preg_match('/\A[1-9][0-9]*\z/', (string) $value) !== 1) {
                throw new DomainException('Invalid warehouse selection.');
            }
            $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (! is_int($id) || in_array($id, $ids, true)) {
                throw new DomainException('Invalid warehouse selection.');
            }
            $ids[] = $id;
        }
        sort($ids, SORT_NUMERIC);

        return $ids;
    }
}
