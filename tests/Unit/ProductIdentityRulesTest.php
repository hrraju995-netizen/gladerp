<?php

namespace Tests\Unit;

use App\ProductIdentityRules;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use PHPUnit\Framework\TestCase;

class ProductIdentityRulesTest extends TestCase
{
    public function test_optional_classifications_preserve_decimal_string_ids_and_reject_ambiguous_values(): void
    {
        $factory = new Factory(new Translator(new ArrayLoader, 'en'));
        $base = ['code' => 'DEMO', 'name' => 'Synthetic', 'unit' => 'piece'];
        foreach (['category_id', 'brand_id'] as $field) {
            foreach ([null, '1', '9007199254740993', '9223372036854775807'] as $identity) {
                $validator = $factory->make([...$base, $field => $identity], (new ProductIdentityRules)->rules());
                $this->assertTrue($validator->passes());
                $this->assertSame($identity, $validator->validated()[$field]);
            }
            foreach ([1, 1.5, true, [], '0', '01', '-1', '1e3', '1.0', ' 1', str_repeat('9', 20)] as $identity) {
                $this->assertTrue($factory->make([...$base, $field => $identity], (new ProductIdentityRules)->rules())->fails());
            }
        }
    }

    public function test_each_confirmed_identity_field_rejects_missing_blank_and_non_string_values(): void
    {
        $factory = new Factory(new Translator(new ArrayLoader, 'en'));
        foreach (['code', 'name', 'unit'] as $field) {
            foreach ([null, '', '   ', "\u{00A0}", [], 42] as $value) {
                $input = ['code' => 'DEMO-01', 'name' => 'Synthetic product', 'unit' => 'piece'];
                $input[$field] = $value;
                $validator = $factory->make($input, (new ProductIdentityRules)->rules());
                $this->assertTrue($validator->fails());
                $this->assertTrue($validator->errors()->has($field));
            }
        }
    }

    public function test_unicode_names_and_unit_text_are_accepted_without_quantity_or_conversion_assumptions(): void
    {
        $factory = new Factory(new Translator(new ArrayLoader, 'en'));
        $input = ['code' => 'DEMO-01', 'name' => 'নমুনা পণ্য', 'unit' => 'পিস'];
        $validator = $factory->make($input, (new ProductIdentityRules)->rules());
        $this->assertTrue($validator->passes());
        $this->assertSame($input, $validator->validated());
    }

    public function test_technical_storage_limits_reject_overlength_input(): void
    {
        $factory = new Factory(new Translator(new ArrayLoader, 'en'));
        foreach (['code' => 255, 'name' => 255, 'unit' => 100] as $field => $limit) {
            $input = ['code' => 'DEMO', 'name' => 'Synthetic', 'unit' => 'piece'];
            $input[$field] = str_repeat('a', $limit + 1);
            $this->assertTrue($factory->make($input, (new ProductIdentityRules)->rules())->fails());
        }
    }
}
