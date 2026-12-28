<?php

namespace App;

final class TradeOrderInput
{
    /** @return array<string, list<string>> */
    public static function browseRules(): array
    {
        return [
            'filters' => ['present', 'array:page,state,warehouse_id,party_id,order_key'],
            'filters.page' => ['sometimes', 'required', 'integer', 'min:1', 'max:10000'],
            'filters.state' => ['sometimes', 'required', 'in:all,draft,submitted,approved'],
            'filters.warehouse_id' => ['sometimes', ...OpeningStockInput::identityRules()],
            'filters.party_id' => ['sometimes', ...OpeningStockInput::identityRules()],
            'filters.order_key' => ['sometimes', ...self::keyRules()],
        ];
    }

    /** Exact payload keys; identity, state and approval metadata are server-owned. @return array<string, list<string>> */
    public static function rules(string $action): array
    {
        if (! in_array($action, ['create', 'edit', 'submit', 'approve', 'return'], true)) {
            throw new \DomainException('Invalid order input action.');
        }
        $editing = in_array($action, ['create', 'edit'], true);
        $keys = $editing ? ['party_id', 'warehouse_id', 'lines'] : [];
        $keys[] = $action === 'create' ? 'order_key' : 'expected_version';
        $rules = ['payload' => ['required', 'array:'.implode(',', $keys)]];
        if ($editing) {
            $rules += [
                'payload.party_id' => OpeningStockInput::identityRules(),
                'payload.warehouse_id' => OpeningStockInput::identityRules(),
                'payload.lines' => ['required', 'array', 'list', 'min:1', 'max:1000'],
                'payload.lines.*' => ['required', 'array:line_key,product_id,quantity'],
                'payload.lines.*.line_key' => [...self::keyRules(), 'distinct:strict'],
                'payload.lines.*.product_id' => OpeningStockInput::identityRules(),
                'payload.lines.*.quantity' => ['required', 'string', 'regex:/\A(?!0(?:\.0+)?\z)(0|[1-9][0-9]{0,17})(?:\.[0-9]{1,6})?\z/'],
            ];
        }
        $rules['payload.'.($action === 'create' ? 'order_key' : 'expected_version')] = $action === 'create'
            ? self::keyRules() : ['required', 'integer', 'min:1', 'max:2147483647'];

        return $rules;
    }

    /** @return list<string> */
    public static function keyRules(): array
    {
        return ['required', 'string', 'regex:/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/'];
    }

    /** @param list<array{line_key: string, product_id: string, quantity: string}> $lines
     * @return list<array{line_key: string, product_id: int, quantity: string}>
     */
    public static function lines(array $lines): array
    {
        return array_map(static fn (array $line): array => [
            'line_key' => $line['line_key'], 'product_id' => OpeningStockInput::identity($line['product_id']), 'quantity' => $line['quantity'],
        ], $lines);
    }

    /** Safe JSON projection: no approval hashes; bigint identities remain strings. @return array<string, mixed> */
    public static function present(TradeOrderDocument $document): array
    {
        $data = $document->snapshot();
        unset($data['workflow']['content_hash'], $data['workflow']['approved_content_hash']);
        foreach (['creator_id', 'last_editor_id', 'submitted_by', 'approved_by'] as $key) {
            $data['workflow'][$key] = $data['workflow'][$key] === null ? null : (string) $data['workflow'][$key];
        }
        $data['party_id'] = (string) $data['party_id'];
        $data['warehouse_id'] = (string) $data['warehouse_id'];
        $data['lines'] = array_map(static fn (array $line): array => [...$line, 'product_id' => (string) $line['product_id']], $data['lines']);

        return $data;
    }
}
