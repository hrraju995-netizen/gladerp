<?php

namespace App;

use DomainException;

final class TradeFulfilmentInput
{
    /** @return array<string, list<string>> */
    public static function billSelectionRules(): array
    {
        return [
            'filters' => ['present', 'array:allocations,review'],
            'filters.review' => ['required_with:filters.allocations', 'string', 'in:1'],
            'filters.allocations' => ['required_if:filters.review,1', 'array', 'list', 'min:1'],
            'filters.allocations.*' => [...TradeOrderInput::keyRules(), 'distinct:strict'],
        ];
    }

    /** @return array<string, list<string>> */
    public static function billPayableRules(): array
    {
        $rules = [
            'payload' => ['required', 'array:printed_total_bdt,charges'],
            'payload.printed_total_bdt' => ['nullable', 'string', 'regex:'.SupplierBillPayable::PRINTED_TOTAL_PATTERN],
            'payload.charges' => ['sometimes', 'array:'.implode(',', SupplierBillPayable::CHARGE_KINDS)],
        ];
        foreach (SupplierBillPayable::CHARGE_KINDS as $charge) {
            $rules['payload.charges.'.$charge] = ['nullable', 'string', 'in:none,present,unknown'];
        }

        return $rules;
    }

    /** Scope comes from the route and authenticated assignment, never query input. @return array<string, list<string>> */
    public static function browseRules(?TradeOrderKind $kind = null): array
    {
        return [
            'filters' => ['present', 'array:page,state'],
            'filters.state' => ['sometimes', 'bail', 'required', 'string', $kind === TradeOrderKind::Purchase
                ? 'in:draft,submitted,approved,posted' : 'in:draft,submitted,approved'],
            'filters.page' => ['sometimes', 'required', 'integer', 'min:1', 'max:10000'],
        ];
    }

    /** Server owns the actor, warehouse, product identity and workflow. @return array<string, list<string>> */
    public static function rules(string $action): array
    {
        if (in_array($action, ['submit', 'approve', 'return'], true)) {
            $rules = [
                'payload' => ['required', $action === 'return' ? 'array:expected_version,reason' : 'array:expected_version'],
                'payload.expected_version' => ['required', 'integer', 'min:1', 'max:2147483647'],
            ];
            if ($action === 'return') {
                $rules['payload.reason'] = ['bail', 'required', 'string', 'max:1000', 'regex:'.TradeFulfilmentDraft::RETURN_REASON_PATTERN];
            }

            return $rules;
        }
        if (! in_array($action, ['create', 'edit', 'allocate_bill'], true)) {
            throw new DomainException('Invalid fulfilment input action.');
        }
        $keys = match ($action) {
            'create' => 'draft_key,expected_order_version,lines',
            'allocate_bill' => 'allocation_key,expected_version,lines',
            default => 'expected_version,lines',
        };
        $rules = [
            'payload' => ['required', 'array:'.$keys],
            'payload.lines' => ['required', 'array', 'list', 'min:1', 'max:1000'],
            'payload.lines.*' => ['required', 'array:order_line_key,quantity'],
            'payload.lines.*.order_line_key' => [...TradeOrderInput::keyRules(), 'distinct:strict'],
            'payload.lines.*.quantity' => ['required', 'string', 'regex:/\A(?!0(?:\.0+)?\z)(0|[1-9][0-9]{0,17})(?:\.[0-9]{1,6})?\z/'],
        ];
        $rules['payload.'.($action === 'create' ? 'expected_order_version' : 'expected_version')]
            = ['required', 'integer', 'min:1', 'max:2147483647'];
        if ($action === 'create') {
            $rules['payload.draft_key'] = TradeOrderInput::keyRules();
        } elseif ($action === 'allocate_bill') {
            $rules['payload.allocation_key'] = TradeOrderInput::keyRules();
            $rules['payload.lines.*'] = ['required', 'array:order_line_key,quantity,unit_price_bdt'];
            $rules['payload.lines.*.unit_price_bdt'] = ['sometimes', 'required', 'string', 'regex:'.SupplierBillUnitPrice::PATTERN];
        }

        return $rules;
    }

    /** No fingerprints or approval metadata; bigint identities are JSON strings. @return array<string, mixed> */
    public static function present(TradeFulfilmentDraft $draft): array
    {
        $data = $draft->snapshot();
        unset($data['creation_hash'], $data['order_content_hash']);
        foreach (['warehouse_id', 'creator_id', 'last_editor_id'] as $key) {
            $data[$key] = (string) $data[$key];
        }
        foreach (['submitted_by', 'approved_by'] as $key) {
            $data[$key] = $data[$key] === null ? null : (string) $data[$key];
        }
        $data['lines'] = array_map(static fn (array $line): array => [...$line, 'product_id' => (string) $line['product_id']], $data['lines']);

        return $data;
    }
}
