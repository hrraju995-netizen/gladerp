<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\CustomerExcelImportService;
use App\MasterDataKind;
use App\MasterDataRules;
use App\Models\User;
use App\SpreadsheetReader;
use DomainException;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\PostgresGrammar;
use Illuminate\Database\Query\Processors\PostgresProcessor;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\UrlGenerator;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class CustomerErpFullImportTest extends TestCase
{
    public function test_xlsx_write_read_roundtrip_and_full_erp_header_detection(): void
    {
        $headers = CustomerExcelImportService::ERP_FIELDS;
        $rows = [
            [
                'CUST-501',
                'Meghna Agro',
                'Meghna Agro Trading Ltd.',
                'Tariqul Islam',
                '01711-555666',
                '01911-555667',
                'tariq@meghna.bd',
                'Dealer',
                'BIN-998877665-0102',
                'Dhaka',
                'Motijheel',
                "Suite 4B\nMotijheel C/A",
                'Warehouse 2, Tejgaon',
                '500000.00',
                '30',
                'Hasan SR',
                '45000.25',
                '0.00',
                '2026-12-20',
                'active',
                'Priority corporate account',
            ],
        ];

        $binary = SpreadsheetReader::writeXlsx($headers, $rows);
        $path = tempnam(sys_get_temp_dir(), 'glad_roundtrip_');
        $this->assertNotFalse($path);
        file_put_contents($path, $binary);

        try {
            $parsed = SpreadsheetReader::read($path, 'xlsx', CustomerExcelImportService::MAX_IMPORT_ROWS);
            $this->assertSame($headers, $parsed['headers']);
            $this->assertCount(1, $parsed['rows']);
            $this->assertSame("Suite 4B\nMotijheel C/A", $parsed['rows'][0][11]);
            $this->assertSame('BIN-998877665-0102', $parsed['rows'][0][8]);

            $mapping = SpreadsheetReader::detectCustomerErpColumnMapping($parsed['headers']);
            $this->assertSame(0, $mapping['code']);
            $this->assertSame(2, $mapping['company_name']);
            $this->assertSame(3, $mapping['contact_person']);
            $this->assertSame(5, $mapping['alt_phone']);
            $this->assertSame(6, $mapping['email']);
            $this->assertSame(7, $mapping['customer_group']);
            $this->assertSame(8, $mapping['tax_id']);
            $this->assertSame(9, $mapping['district']);
            $this->assertSame(10, $mapping['area']);
            $this->assertSame(12, $mapping['shipping_address']);
            $this->assertSame(13, $mapping['credit_limit_bdt']);
            $this->assertSame(14, $mapping['credit_days']);
            $this->assertSame(15, $mapping['salesperson']);
            $this->assertSame(17, $mapping['opening_advance_bdt']);
            $this->assertSame(19, $mapping['is_active']);
            $this->assertSame(20, $mapping['notes']);
        } finally {
            @unlink($path);
        }
    }

    public function test_reads_multiline_csv_utf16_tsv_html_xls_and_spreadsheetml_xls(): void
    {
        $csvPath = tempnam(sys_get_temp_dir(), 'glad_mlcsv_');
        $this->assertNotFalse($csvPath);
        file_put_contents($csvPath, "\xEF\xBB\xBFকাস্টমার কোড,প্রতিষ্ঠানের নাম,যোগাযোগকারীর নাম,বিলিং ঠিকানা,পূর্বের বকেয়া,অগ্রিম\n"
            ."C-1,পদ্মা স্টোর,কবির হোসেন,\"বাড়ি ১২, রোড ৪\nমিরপুর, ঢাকা\",২৫০০০.৫০,০\n");

        $tsvPath = tempnam(sys_get_temp_dir(), 'glad_tsv_');
        $this->assertNotFalse($tsvPath);
        $tsvText = "Customer Code\tCustomer Name\tPhone\tWhatsApp\tDistrict\nC-2\tJamuna Mart\t01700000001\t01800000001\tSylhet\n";
        file_put_contents($tsvPath, "\xFF\xFE".mb_convert_encoding($tsvText, 'UTF-16LE', 'UTF-8'));

        $htmlXlsPath = tempnam(sys_get_temp_dir(), 'glad_hxls_');
        $this->assertNotFalse($htmlXlsPath);
        file_put_contents($htmlXlsPath, '<html><body><table><tr><th>Code</th><th>Customer Name</th><th>BIN</th><th>City</th></tr>'
            .'<tr><td>C-3</td><td>সুরমা ট্রেডার্স</td><td>BIN-123</td><td>Sylhet</td></tr></table></body></html>');

        $xmlXlsPath = tempnam(sys_get_temp_dir(), 'glad_xmls_');
        $this->assertNotFalse($xmlXlsPath);
        file_put_contents($xmlXlsPath, '<?xml version="1.0"?><Workbook xmlns="urn:schemas-microsoft-com:office:spreadsheet" xmlns:ss="urn:schemas-microsoft-com:office:spreadsheet"><Worksheet ss:Name="Sheet1"><Table>'
            .'<Row><Cell><Data ss:Type="String">Code</Data></Cell><Cell><Data ss:Type="String">Customer Name</Data></Cell><Cell ss:Index="4"><Data ss:Type="String">Email</Data></Cell></Row>'
            .'<Row><Cell><Data ss:Type="String">C-4</Data></Cell><Cell><Data ss:Type="String">Karnafuli</Data></Cell><Cell ss:Index="4"><Data ss:Type="String">k@erp.bd</Data></Cell></Row>'
            .'</Table></Worksheet></Workbook>');

        $biffPath = tempnam(sys_get_temp_dir(), 'glad_biff_');
        $this->assertNotFalse($biffPath);
        file_put_contents($biffPath, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1binary");

        try {
            $csvParsed = SpreadsheetReader::read($csvPath, 'csv');
            $this->assertCount(1, $csvParsed['rows']);
            $this->assertSame("বাড়ি ১২, রোড ৪\nমিরপুর, ঢাকা", $csvParsed['rows'][0][3]);
            $csvMap = SpreadsheetReader::detectCustomerErpColumnMapping($csvParsed['headers']);
            $this->assertSame(1, $csvMap['company_name']);
            $this->assertSame(1, $csvMap['name']);
            $this->assertSame(2, $csvMap['contact_person']);
            $this->assertSame(5, $csvMap['opening_advance_bdt']);

            $tsvParsed = SpreadsheetReader::read($tsvPath, 'tsv');
            $this->assertSame('Jamuna Mart', $tsvParsed['rows'][0][1]);
            $this->assertSame('01800000001', $tsvParsed['rows'][0][3]);

            $htmlParsed = SpreadsheetReader::read($htmlXlsPath, 'xls');
            $this->assertSame('সুরমা ট্রেডার্স', $htmlParsed['rows'][0][1]);
            $this->assertSame('BIN-123', $htmlParsed['rows'][0][2]);

            $xmlParsed = SpreadsheetReader::read($xmlXlsPath, 'xls');
            $this->assertSame(['Code', 'Customer Name', '', 'Email'], $xmlParsed['headers']);
            $this->assertSame(['C-4', 'Karnafuli', '', 'k@erp.bd'], $xmlParsed['rows'][0]);

            $this->expectException(DomainException::class);
            $this->expectExceptionMessage('Binary .xls');
            SpreadsheetReader::read($biffPath, 'xls');
        } finally {
            @unlink($csvPath);
            @unlink($tsvPath);
            @unlink($htmlXlsPath);
            @unlink($xmlXlsPath);
            @unlink($biffPath);
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_preview_and_import_full_erp_customer_with_advance_cr_and_update(): void
    {
        $container = new Container;
        Container::setInstance($container);
        Facade::setFacadeApplication($container);

        $routes = new RouteCollection;
        $routes->add((new Route('GET', 'catalog/customers/workspace', static fn () => 'ok'))->name('catalog.customers.workspace'));
        $routes->add((new Route('GET', 'accounting/customers/{customer}/statement', static fn () => 'ok'))->name('accounting.customers.statement'));
        $routes->refreshNameLookups();
        $container->instance('url', new UrlGenerator($routes, Request::create('http://localhost')));

        $insertedCustomers = [];
        $updatedCustomers = [];
        $auditEvents = [];

        $connection = $this->createMock(Connection::class);
        $connection->method('getDriverName')->willReturn('pgsql');
        $connection->method('transactionLevel')->willReturn(0);
        $connection->method('transaction')->willReturnCallback(static fn (callable $cb): mixed => $cb());
        $connection->method('table')->willReturnCallback(
            static fn (string $table): Builder => (new Builder($connection, new PostgresGrammar($connection), new PostgresProcessor))->from($table),
        );

        $connection->method('select')->willReturnCallback(static function (string $sql, array $bindings): array {
            if (str_contains($sql, 'from "customers"') && str_contains($sql, 'lower(code) = ?')) {
                if (($bindings[0] ?? '') === 'cust-old') {
                    return [(object) [
                        'id' => 10,
                        'code' => 'CUST-OLD',
                        'name' => 'Old Name',
                        'company_name' => null,
                        'contact_person' => null,
                        'phone' => '01700000000',
                        'alt_phone' => null,
                        'email' => null,
                        'customer_group' => null,
                        'tax_id' => null,
                        'district' => null,
                        'area' => null,
                        'address' => null,
                        'shipping_address' => null,
                        'credit_limit_bdt' => null,
                        'credit_days' => null,
                        'salesperson' => null,
                        'opening_advance_bdt' => '0.00',
                        'is_active' => true,
                        'notes' => null,
                        'version' => 1,
                    ]];
                }

                return [];
            }
            if (str_contains($sql, 'from "customers"')) {
                return [(object) ['id' => 10, 'code' => 'CUST-OLD']];
            }
            if (str_contains($sql, 'from "journal_entries"')) {
                return [];
            }

            return [];
        });
        $connection->method('selectFromWriteConnection')->willReturnCallback(static function (string $sql, array $bindings = []): array {
            if (str_contains($sql, 'insert into "customers"')) {
                return [(object) ['id' => 25]];
            }
            if (str_contains($sql, 'from "customers"') && str_contains($sql, 'lower(code) = ?')) {
                if (($bindings[0] ?? '') === 'cust-old') {
                    return [(object) [
                        'id' => 10,
                        'code' => 'CUST-OLD',
                        'name' => 'Old Name',
                        'company_name' => null,
                        'contact_person' => null,
                        'phone' => '01700000000',
                        'alt_phone' => null,
                        'email' => null,
                        'customer_group' => null,
                        'tax_id' => null,
                        'district' => null,
                        'area' => null,
                        'address' => null,
                        'shipping_address' => null,
                        'credit_limit_bdt' => null,
                        'credit_days' => null,
                        'salesperson' => null,
                        'opening_advance_bdt' => '0.00',
                        'is_active' => true,
                        'notes' => null,
                        'version' => 1,
                    ]];
                }

                return [];
            }
            if (str_contains($sql, 'from "customers"')) {
                return [(object) ['id' => 10, 'code' => 'CUST-OLD']];
            }

            return [];
        });
        $connection->method('insert')->willReturnCallback(static function (string $sql, array $bindings) use (&$auditEvents): bool {
            if (str_contains($sql, 'customers_audit_events')) {
                $auditEvents[] = $bindings;
            }

            return true;
        });
        $connection->method('update')->willReturnCallback(static function (string $sql, array $bindings) use (&$updatedCustomers): int {
            if (str_contains($sql, 'update "customers"')) {
                $updatedCustomers[] = $bindings;
            }

            return 1;
        });
        $connection->method('selectOne')->willReturnCallback(static function (string $sql, array $bindings) use (&$insertedCustomers): object {
            if (str_contains($sql, 'insert into "customers"')) {
                $insertedCustomers[] = $bindings;
            }

            return (object) ['id' => 25];
        });

        $gate = $this->createMock(Gate::class);
        $gate->method('authorize');

        $service = new CustomerExcelImportService($connection, $gate);

        $csvPath = tempnam(sys_get_temp_dir(), 'glad_imp_');
        $this->assertNotFalse($csvPath);
        file_put_contents($csvPath, implode(',', CustomerExcelImportService::ERP_FIELDS)."\n"
            .'CUST-NEW,রহমান ট্রেডার্স,Rahman Traders Ltd.,Arifur Rahman,01711000111,01911000112,arif@rahman.bd,Dealer,BIN-111,Dhaka,Chawkbazar,Chawkbazar,Keraniganj,300000,30 days,Kamrul SR,5000 Cr,0,15-12-2026,active,VIP note'."\n"
            .'CUST-OLD,Updated Old Traders,Old Traders Ltd.,Karim,01811000222,,karim@old.bd,Wholesale,TIN-222,Chattogram,Agrabad,Agrabad,Halishahar,100000,15,Tanvir SR,(2500.00),0,2026-12-10,active,Updated from legacy ERP'."\n");

        try {
            $preview = $service->preview($csvPath, 'csv', [], '2026-12-20', true);
            $this->assertSame(2, $preview['valid_count']);
            $this->assertSame(0, $preview['error_count']);
            $this->assertSame('0.00', $preview['total_opening_due_bdt']);
            $this->assertSame('7500.00', $preview['total_opening_advance_bdt']);
            $this->assertSame(30, $preview['preview_rows'][0]['credit_days']);
            $this->assertSame('5000.00', $preview['preview_rows'][0]['opening_advance_bdt']);
            $this->assertSame('2500.00', $preview['preview_rows'][1]['opening_advance_bdt']);

            $user = new User;
            $user->id = 7;
            $request = Request::create('/catalog/customers/import/execute', 'POST');
            $request->setUserResolver(static fn () => $user);

            $result = $service->import($request, $csvPath, 'csv', [], '2026-12-20', '3100', true, true, false);
            $this->assertSame(1, $result['created_customers']);
            $this->assertSame(1, $result['updated_customers']);
            $this->assertSame('7500.00', $result['total_opening_advance_bdt']);
            $this->assertCount(2, $auditEvents);
            $this->assertCount(1, $updatedCustomers);
        } finally {
            @unlink($csvPath);
        }
    }

    public function test_master_data_rules_allow_erp_fields_only_for_customers(): void
    {
        $factory = new Factory(new Translator(new ArrayLoader, 'en'));
        $customerRules = new MasterDataRules(MasterDataKind::Customers);
        $valid = [
            'code' => 'C-100',
            'name' => 'Padma',
            'company_name' => 'Padma Traders Ltd.',
            'contact_person' => 'Salim',
            'phone' => '01711000000',
            'alt_phone' => '01911000000',
            'email' => 'salim@padma.bd',
            'customer_group' => 'Dealer',
            'tax_id' => 'BIN-001',
            'district' => 'Dhaka',
            'area' => 'Mirpur',
            'address' => 'Mirpur 10',
            'shipping_address' => 'Uttara',
            'credit_limit_bdt' => '150000.50',
            'credit_days' => 30,
            'salesperson' => 'Kamrul',
            'opening_advance_bdt' => '2500.00',
            'notes' => 'VIP',
        ];
        $this->assertTrue($factory->make($valid, $customerRules->create())->passes());
        $this->assertTrue($factory->make([...$valid, 'email' => 'not-an-email'], $customerRules->create())->fails());
        $this->assertTrue($factory->make([...$valid, 'credit_days' => 9999], $customerRules->create())->fails());

        $supplierRules = new MasterDataRules(MasterDataKind::Suppliers);
        $this->assertTrue($factory->make(['code' => 'S-1', 'name' => 'Sup', 'company_name' => 'Nope'], $supplierRules->create())->fails());
    }
}
