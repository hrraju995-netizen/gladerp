<?php

namespace App;

use Illuminate\Validation\ValidationException;

final class OpeningStockInput
{
    /** @return array<string, list<string>> */
    public static function browseRules(): array
    {
        return [
            'state' => ['sometimes', 'required', 'in:all,draft,submitted,approved'],
            'before' => ['sometimes', ...self::identityRules()],
            'warehouse_id' => ['sometimes', ...self::identityRules()],
            'date_from' => ['required_with:date_to', 'string', 'date_format:Y-m-d', 'regex:/\A(?!0000)[0-9]{4}-[0-9]{2}-[0-9]{2}\z/'],
            'date_to' => ['required_with:date_from', 'string', 'date_format:Y-m-d', 'after_or_equal:date_from', 'regex:/\A(?!0000)[0-9]{4}-[0-9]{2}-[0-9]{2}\z/'],
        ];
    }

    /** @return array<string, array<int, string>> */
    public static function details(): array
    {
        return [
            'warehouse_id' => self::identityRules(),
            'effective_date' => ['required', 'string', 'date_format:Y-m-d'],
            'evidence_reference' => ['required', 'string', 'max:255', 'regex:/(*UCP)\S/u'],
            'lines' => ['required', 'array', 'min:1', 'max:1000', 'list'],
            'lines.*' => ['required', 'array:product_id,quantity'],
            'lines.*.product_id' => [...self::identityRules(), 'distinct:strict'],
            'lines.*.quantity' => ['required', 'string', 'regex:/\A(?!0(?:\.0+)?\z)(0|[1-9][0-9]{0,17})(?:\.[0-9]{1,6})?\z/'],
            'actor_id' => ['prohibited'], 'creator_id' => ['prohibited'], 'approved_by' => ['prohibited'],
            'state' => ['prohibited'], 'content_hash' => ['prohibited'], 'approved_content_hash' => ['prohibited'],
        ];
    }

    /** @return list<string> */
    public static function identityRules(): array
    {
        return ['required', 'string', 'regex:/\A[1-9][0-9]{0,18}\z/'];
    }

    public static function identity(mixed $value): int
    {
        if (! is_string($value) || preg_match('/\A[1-9][0-9]{0,18}\z/', $value) !== 1
            || ($identity = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])) === false) {
            throw ValidationException::withMessages(['identity' => 'A valid record identity is required.']);
        }

        return $identity;
    }

    /** @param list<array{product_id: string, quantity: string}> $lines
     * @return list<array{product_id: int, quantity: string}>
     */
    public static function lines(array $lines): array
    {
        return array_map(static fn (array $line): array => ['product_id' => self::identity($line['product_id']), 'quantity' => $line['quantity']], $lines);
    }
}
