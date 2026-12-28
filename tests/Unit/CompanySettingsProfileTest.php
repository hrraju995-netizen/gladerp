<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\CompanySettingsProfile;
use DomainException;
use PHPUnit\Framework\TestCase;

/** Pure unit tests for Single-Company Profile & Locked Bangladesh Regional Defaults. */
class CompanySettingsProfileTest extends TestCase
{
    public function test_initialize_update_noop_and_snapshot_integrity(): void
    {
        $v1 = CompanySettingsProfile::initialize(
            '  Shade Trading Ltd  ',
            'Shade Trading Private Limited',
            '+880 1700-000000',
            ' ACCOUNTS@SHADE-SYNTHETIC.EXAMPLE ',
            'Motijheel, Dhaka',
            'BIN-000000000',
            9,
        );

        $this->assertSame('Shade Trading Ltd', $v1->companyName);
        $this->assertSame('accounts@shade-synthetic.example', $v1->email);
        $this->assertSame('BDT', $v1->currencyCode);
        $this->assertSame('Asia/Dhaka', $v1->timezone);
        $this->assertSame('d-m-Y', $v1->displayDateFormat);
        $this->assertSame(7, $v1->fiscalYearStartMonth);
        $this->assertSame(1, $v1->version);

        $noop = $v1->update(
            10,
            1,
            'Shade Trading Ltd',
            'Shade Trading Private Limited',
            '+880 1700-000000',
            'accounts@shade-synthetic.example',
            'Motijheel, Dhaka',
            'BIN-000000000',
        );
        $this->assertSame($v1, $noop);

        $v2 = $v1->update(
            10,
            1,
            'Shade Trading Ltd',
            'Shade Trading PLC',
            '+880 1700-000000',
            'accounts@shade-synthetic.example',
            'Gulshan, Dhaka',
            'BIN-000000000',
        );
        $this->assertSame(2, $v2->version);
        $this->assertSame(10, $v2->updatedBy);
        $this->assertSame('Shade Trading PLC', $v2->legalName);
        $this->assertSame($v2->snapshot(), CompanySettingsProfile::restore($v2->snapshot())->snapshot());

        try {
            $v2->update(10, 1, 'Stale', null, null, null, null, null);
            $this->fail('Stale version update was accepted.');
        } catch (DomainException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_rejects_foreign_regional_defaults_tampering_and_invalid_fields(): void
    {
        $v1 = CompanySettingsProfile::initialize('Shade Trading Ltd', null, null, null, null, null, 9);

        foreach ([
            ['currency_code' => 'SAR'],
            ['timezone' => 'UTC'],
            ['display_date_format' => 'Y-m-d'],
            ['fiscal_year_start_month' => 1],
            ['company_name' => 'Tampered Name'],
        ] as $tamper) {
            try {
                CompanySettingsProfile::restore([...$v1->snapshot(), ...$tamper]);
                $this->fail('Tampered regional or profile snapshot was accepted.');
            } catch (DomainException) {
                $this->addToAssertionCount(1);
            }
        }

        foreach ([
            ['name' => '   ', 'phone' => null, 'email' => null],
            ['name' => 'Shade Ltd', 'phone' => 'bad-phone-chars!', 'email' => null],
            ['name' => 'Shade Ltd', 'phone' => null, 'email' => 'not-an-email'],
        ] as $invalid) {
            try {
                CompanySettingsProfile::initialize(
                    $invalid['name'],
                    null,
                    $invalid['phone'],
                    $invalid['email'],
                    null,
                    null,
                    9,
                );
                $this->fail('Invalid company profile field was accepted.');
            } catch (DomainException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
