<?php

namespace App;

/** BR-10/BR-12 checks with technical input bounds; no code-format or conversion policy. */
final class ProductIdentityRules
{
    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return [
            'code' => ['bail', 'required', 'string', 'max:255', 'regex:/(*UCP)\S/u'],
            'name' => ['bail', 'required', 'string', 'max:255', 'regex:/(*UCP)\S/u'],
            'unit' => ['bail', 'required', 'string', 'max:100', 'regex:/(*UCP)\S/u'],
            'is_active' => ['prohibited'],
            ...$this->classificationRules(),
        ];
    }

    /** @return array<string, array<int, string>> */
    public function nameUpdateRules(): array
    {
        return [
            'name' => $this->rules()['name'],
            'expected_version' => ['required', 'integer', 'min:1', 'max:2147483647'],
            'code' => ['prohibited'],
            'unit' => ['prohibited'],
            'is_active' => ['prohibited'],
            ...$this->classificationRules(),
        ];
    }

    /** IDs remain decimal strings to avoid browser integer precision loss. No database validation here. @return array<string, array<int, string>> */
    private function classificationRules(): array
    {
        return array_fill_keys(['category_id', 'brand_id'], ['sometimes', 'nullable', 'string', 'regex:/\A[1-9][0-9]{0,18}\z/', 'max:19']);
    }
}
