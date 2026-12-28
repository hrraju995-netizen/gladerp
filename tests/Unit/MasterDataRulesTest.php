<?php

namespace Tests\Unit;

use App\AdministratorPermissions;
use App\MasterDataKind;
use App\MasterDataRules;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use PHPUnit\Framework\TestCase;

class MasterDataRulesTest extends TestCase
{
    public function test_classification_masters_reject_contacts_and_hierarchy(): void
    {
        $factory = new Factory(new Translator(new ArrayLoader, 'en'));
        foreach ([MasterDataKind::Categories, MasterDataKind::Brands] as $kind) {
            $rules = new MasterDataRules($kind);
            $this->assertFalse($kind->hasContacts());
            foreach (['view', 'create', 'edit', 'deactivate'] as $action) {
                $this->assertTrue(AdministratorPermissions::contains($kind->permission($action)));
            }
            $create = ['code' => 'SYNTHETIC', 'name' => 'নমুনা'];
            $update = ['name' => 'Renamed', 'expected_version' => 1];
            $this->assertTrue($factory->make($create, $rules->create())->passes());
            $this->assertTrue($factory->make($update, $rules->update())->passes());
            foreach (['phone' => 'synthetic', 'address' => 'synthetic', 'parent_id' => 1] as $field => $value) {
                $this->assertTrue($factory->make([...$create, $field => $value], $rules->create())->fails());
                $this->assertTrue($factory->make([...$update, $field => $value], $rules->update())->fails());
            }
            $this->assertTrue($factory->make([...$update, 'code' => 'CHANGED'], $rules->update())->fails());
            $this->assertTrue($factory->make([...$update, 'is_active' => false], $rules->update())->fails());
        }
        foreach ([MasterDataKind::Warehouses, MasterDataKind::Customers, MasterDataKind::Suppliers] as $kind) {
            $this->assertTrue($kind->hasContacts());
        }
    }

    public function test_create_requires_identity_but_contacts_are_optional(): void
    {
        $factory = new Factory(new Translator(new ArrayLoader, 'en'));
        $rules = (new MasterDataRules)->create();
        $this->assertTrue($factory->make(['code' => 'DEMO-1', 'name' => 'নমুনা'], $rules)->passes());
        foreach (['code', 'name'] as $field) {
            foreach ([null, '', '   ', "\u{00A0}", [], 42, str_repeat('x', 256)] as $value) {
                $data = ['code' => 'DEMO-1', 'name' => 'Synthetic'];
                $data[$field] = $value;
                $this->assertTrue($factory->make($data, $rules)->fails());
            }
        }
        foreach (['phone' => str_repeat('1', 65), 'address' => str_repeat('x', 2001)] as $field => $value) {
            $this->assertTrue($factory->make(['code' => 'D', 'name' => 'N', $field => $value], $rules)->fails());
        }
    }

    public function test_update_keeps_code_and_state_out_of_general_editing(): void
    {
        $factory = new Factory(new Translator(new ArrayLoader, 'en'));
        $rules = (new MasterDataRules)->update();
        $valid = ['name' => 'Renamed', 'expected_version' => 1, 'phone' => null, 'address' => null];
        $this->assertTrue($factory->make($valid, $rules)->passes());
        foreach (['code' => 'NEW', 'is_active' => false] as $key => $value) {
            $this->assertTrue($factory->make([...$valid, $key => $value], $rules)->fails());
        }
        foreach ([null, 0, -1, [], 1.5, 2147483648] as $version) {
            $this->assertTrue($factory->make([...$valid, 'expected_version' => $version], $rules)->fails());
        }
    }
}
