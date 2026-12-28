<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\SpreadsheetReader;
use PHPUnit\Framework\TestCase;
use ZipArchive;

class SpreadsheetReaderTest extends TestCase
{
    public function test_reads_utf8_bom_csv_with_bengali_and_detects_columns(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'shade_csv_');
        $this->assertNotFalse($path);
        $csv = "\xEF\xBB\xBFকাস্টমার কোড,নাম,মোবাইল,ঠিকানা,পূর্বের বকেয়া,তারিখ\n"
            ."CUST-01,রহমান ট্রেডার্স,01711000111,\"চকবাজার, ঢাকা\",25000.50,2026-12-01\n"
            .",নূর এন্টারপ্রাইজ,01812000222,চট্টগ্রাম,0,15-12-2026\n";
        file_put_contents($path, $csv);

        try {
            $parsed = SpreadsheetReader::read($path, 'csv');
            $this->assertCount(6, $parsed['headers']);
            $this->assertCount(2, $parsed['rows']);
            $this->assertSame('রহমান ট্রেডার্স', $parsed['rows'][0][1]);
            $this->assertSame('চকবাজার, ঢাকা', $parsed['rows'][0][3]);

            $mapping = SpreadsheetReader::detectColumnMapping($parsed['headers']);
            $this->assertSame([
                'code' => 0,
                'name' => 1,
                'phone' => 2,
                'address' => 3,
                'opening_due_bdt' => 4,
                'opening_date' => 5,
            ], $mapping);
        } finally {
            @unlink($path);
        }
    }

    public function test_reads_xlsx_shared_strings_sparse_columns_and_excel_dates(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'shade_xlsx_');
        $this->assertNotFalse($path);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/sharedStrings.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sharedStrings+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Customers" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>');
        $zip->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><cellXfs count="2"><xf numFmtId="0"/><xf numFmtId="14"/></cellXfs></styleSheet>');
        $zip->addFromString('xl/sharedStrings.xml', '<?xml version="1.0" encoding="UTF-8"?><sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" count="6" uniqueCount="6"><si><t>Customer Code</t></si><si><t>Customer Name</t></si><si><t>Phone</t></si><si><t>Opening Due</t></si><si><t>Date</t></si><si><t>করিম স্টোর</t></si></sst>');
        $zip->addFromString('xl/worksheets/sheet1.xml', '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1" t="s"><v>1</v></c><c r="C1" t="s"><v>2</v></c><c r="D1" t="s"><v>3</v></c><c r="E1" t="s"><v>4</v></c></row><row r="2"><c r="A2" t="inlineStr"><is><t>C-101</t></is></c><c r="B2" t="s"><v>5</v></c><c r="D2"><v>15000.75</v></c><c r="E2" s="1"><v>46374</v></c></row></sheetData></worksheet>');
        $zip->close();

        try {
            $parsed = SpreadsheetReader::read($path, 'xlsx');
            $this->assertSame(['Customer Code', 'Customer Name', 'Phone', 'Opening Due', 'Date'], $parsed['headers']);
            $this->assertCount(1, $parsed['rows']);
            $this->assertSame(['C-101', 'করিম স্টোর', '', '15000.75', '2026-12-18'], $parsed['rows'][0]);
        } finally {
            @unlink($path);
        }
    }
}
