<?php

namespace Tests\Unit;

use App\Models\Product;
use App\ProductIdentityRules;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class ProductNameVersionTest extends TestCase
{
    public function test_catalog_identity_remains_a_decimal_string_above_browser_safe_integer_range(): void
    {
        $product = $this->product();
        $product->setRawAttributes(['id' => 9007199254740993, 'version' => 1, 'is_active' => true]);
        $this->assertSame('9007199254740993', $product->getKey());
        $this->assertSame(['id' => '9007199254740993', 'version' => 1, 'is_active' => true], $product->only(['id', 'version', 'is_active']));
    }

    public function test_classification_changes_are_atomic_versioned_and_nullable_without_database_resolution(): void
    {
        $product = $this->product();
        $this->assertTrue($product->editDetailsForVersion('New name', '9007199254740993', '42', 1));
        $this->assertSame(2, $product->version);
        $this->assertSame('9007199254740993', $product->category_id);
        $this->assertSame('42', $product->brand_id);
        $before = $product->getAttributes();
        $this->assertFalse($product->editDetailsForVersion('Stale', null, null, 1));
        $this->assertSame($before, $product->getAttributes());
        $this->assertTrue($product->editDetailsForVersion('New name', '9007199254740993', '42', 2));
        $this->assertSame($before, $product->getAttributes());
        $this->assertTrue($product->renameForVersion('Name only', 2));
        $this->assertSame('9007199254740993', $product->category_id);
        $this->assertTrue($product->editDetailsForVersion('Name only', null, null, 3));
        $this->assertSame(4, $product->version);
        $this->assertNull($product->category_id);
        $this->assertNull($product->brand_id);
        $this->assertTrue($product->deactivateForVersion(4));
        $before = $product->getAttributes();
        $this->assertFalse($product->editDetailsForVersion('Inactive', '1', '2', 5));
        $this->assertSame($before, $product->getAttributes());
    }

    public function test_invalid_classification_ids_do_not_partially_mutate_product(): void
    {
        foreach (['0', '-1', '01', '1.0', '1e3', ' 1', '9223372036854775808'] as $identity) {
            $product = $this->product();
            $before = $product->getAttributes();
            $this->assertFalse($product->editDetailsForVersion('Changed', $identity, null, 1));
            $this->assertSame($before, $product->getAttributes());
            $this->assertFalse($product->editDetailsForVersion('Changed', null, $identity, 1));
            $this->assertSame($before, $product->getAttributes());
        }
    }

    public function test_current_version_changes_name_and_increments_version_without_altering_identity(): void
    {
        $product = $this->product();
        $this->assertTrue($product->renameForVersion('Updated synthetic product', 1));
        $this->assertSame('Updated synthetic product', $product->name);
        $this->assertSame(2, $product->version);
        $this->assertSame('DEMO-01', $product->code);
        $this->assertSame('piece', $product->unit);
    }

    public function test_stale_editor_cannot_overwrite_a_newer_name(): void
    {
        $product = $this->product();
        $this->assertTrue($product->renameForVersion('First editor', 1));
        $before = $product->getAttributes();
        $this->assertFalse($product->renameForVersion('Stale second editor', 1));
        $this->assertSame($before, $product->getAttributes());
    }

    public function test_no_change_preserves_version_and_overflow_denies_without_mutation(): void
    {
        $product = $this->product();
        $product->version = 2147483647;
        $before = $product->getAttributes();
        $this->assertTrue($product->renameForVersion('Synthetic product', 2147483647));
        $this->assertSame($before, $product->getAttributes());
        $this->assertFalse($product->renameForVersion('Changed', 2147483647));
        $this->assertSame($before, $product->getAttributes());
        $product->exists = false;
        $this->assertFalse($product->renameForVersion('Changed', 2147483647));
    }

    public function test_update_validation_requires_version_and_disallows_identity_changes(): void
    {
        $factory = new Factory(new Translator(new ArrayLoader, 'en'));
        $rules = (new ProductIdentityRules)->nameUpdateRules();
        $this->assertTrue($factory->make(['name' => 'Synthetic', 'expected_version' => 1], $rules)->passes());
        foreach ([null, 0, -1, 'invalid', 1.5, 2147483648, []] as $version) {
            $this->assertTrue($factory->make(['name' => 'Synthetic', 'expected_version' => $version], $rules)->fails());
        }
        foreach (['code', 'unit', 'is_active'] as $field) {
            $this->assertTrue($factory->make(['name' => 'Synthetic', 'expected_version' => 1, $field => 'changed'], $rules)->fails());
        }
    }

    public function test_deactivation_preserves_identity_and_prevents_later_name_edits(): void
    {
        $product = $this->product();
        $this->assertTrue($product->deactivateForVersion(1));
        $this->assertFalse($product->is_active);
        $this->assertSame(2, $product->version);
        $this->assertSame('DEMO-01', $product->code);
        $this->assertSame('Synthetic product', $product->name);
        $this->assertSame('piece', $product->unit);
        $before = $product->getAttributes();
        $this->assertTrue($product->deactivateForVersion(2));
        $this->assertFalse($product->deactivateForVersion(1));
        $this->assertFalse($product->renameForVersion('Changed', 2));
        $this->assertSame($before, $product->getAttributes());
    }

    public function test_deactivation_denies_stale_missing_state_unsaved_and_overflow_snapshots(): void
    {
        foreach (['stale', 'missing', 'unsaved', 'overflow'] as $scenario) {
            $product = $this->product();
            $version = 1;
            if ($scenario === 'stale') {
                $version = 2;
            } elseif ($scenario === 'missing') {
                $product->is_active = null;
            } elseif ($scenario === 'unsaved') {
                $product->exists = false;
            } else {
                $product->version = 2147483647;
                $version = 2147483647;
            }
            $before = $product->getAttributes();
            $this->assertFalse($product->deactivateForVersion($version));
            $this->assertSame($before, $product->getAttributes());
        }
    }

    private function product(): Product
    {
        $product = new class extends Product
        {
            public function getConnection(): never
            {
                throw new RuntimeException('Synthetic product must not resolve a database.');
            }
        };
        $product->setRawAttributes(['id' => 7, 'code' => 'DEMO-01', 'name' => 'Synthetic product', 'unit' => 'piece', 'version' => 1, 'is_active' => true]);
        $product->exists = true;

        return $product;
    }
}
