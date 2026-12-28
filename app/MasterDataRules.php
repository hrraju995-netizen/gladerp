<?php

namespace App;

final class MasterDataRules
{
    public function __construct(private readonly ?MasterDataKind $kind = null) {}

    /** @return array<string, array<int, string>> */
    public function create(): array
    {
        return [
            'code' => ['bail', 'required', 'string', 'max:255', 'regex:/(*UCP)\S/u'],
            ...$this->details(),
            'is_active' => ['prohibited'],
            'version' => ['prohibited'],
        ];
    }

    /** @return array<string, array<int, string>> */
    public function update(): array
    {
        return [...$this->details(), ...$this->version(), 'code' => ['prohibited'], 'is_active' => ['prohibited']];
    }

    /** @return array<string, array<int, string>> */
    public function version(): array
    {
        return ['expected_version' => ['required', 'integer', 'min:1', 'max:2147483647']];
    }

    /** @return array<string, array<int, string>> */
    private function details(): array
    {
        $rules = [
            'name' => ['bail', 'required', 'string', 'max:255', 'regex:/(*UCP)\S/u'],
            'phone' => $this->kind?->hasContacts() === false ? ['prohibited'] : ['sometimes', 'nullable', 'string', 'max:64'],
            'address' => $this->kind?->hasContacts() === false ? ['prohibited'] : ['sometimes', 'nullable', 'string', 'max:2000'],
            'parent_id' => ['prohibited'],
        ];

        if ($this->kind === MasterDataKind::Customers) {
            return [
                ...$rules,
                'company_name' => ['sometimes', 'nullable', 'string', 'max:255'],
                'contact_person' => ['sometimes', 'nullable', 'string', 'max:255'],
                'alt_phone' => ['sometimes', 'nullable', 'string', 'max:64'],
                'email' => ['sometimes', 'nullable', 'string', 'max:255', 'email:filter'],
                'customer_group' => ['sometimes', 'nullable', 'string', 'max:100'],
                'tax_id' => ['sometimes', 'nullable', 'string', 'max:100'],
                'district' => ['sometimes', 'nullable', 'string', 'max:120'],
                'area' => ['sometimes', 'nullable', 'string', 'max:160'],
                'shipping_address' => ['sometimes', 'nullable', 'string', 'max:2000'],
                'credit_limit_bdt' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:9999999999999999.99'],
                'credit_days' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:3650'],
                'salesperson' => ['sometimes', 'nullable', 'string', 'max:160'],
                'opening_advance_bdt' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:9999999999999999.99'],
                'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            ];
        }

        if ($this->kind !== null) {
            foreach ([
                'company_name', 'contact_person', 'alt_phone', 'email', 'customer_group',
                'tax_id', 'district', 'area', 'shipping_address', 'credit_limit_bdt',
                'credit_days', 'salesperson', 'opening_advance_bdt', 'notes',
            ] as $field) {
                $rules[$field] = ['prohibited'];
            }
        }

        return $rules;
    }
}
