<?php

declare(strict_types=1);

namespace App;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use DOMDocument;
use DOMElement;
use SimpleXMLElement;
use ZipArchive;

/**
 * Dependency-free reader and writer for Excel (.xlsx / text-based .xls) and CSV/TSV
 * spreadsheets with strict size/row/column limits and XXE-safe XML parsing.
 */
final class SpreadsheetReader
{
    private const MAX_FILE_BYTES = 5 * 1024 * 1024;

    private const MAX_XML_ENTRY_BYTES = 20 * 1024 * 1024;

    private const MAX_COLUMNS = 80;

    /**
     * @return array{headers: list<string>, rows: list<list<string>>}
     */
    public static function read(string $filePath, string $extension, int $maxRows = 2000): array
    {
        if (! is_file($filePath) || ! is_readable($filePath)) {
            throw new DomainException('Uploaded spreadsheet file cannot be read.');
        }

        $size = filesize($filePath);
        if (! is_int($size) || $size <= 0 || $size > self::MAX_FILE_BYTES) {
            throw new DomainException('Spreadsheet file must be between 1 byte and 5 MB.');
        }

        $ext = strtolower(trim($extension));
        $allRows = match ($ext) {
            'xlsx' => self::readXlsx($filePath, $maxRows + 1),
            'xls' => self::readLegacyXls($filePath, $maxRows + 1),
            'csv', 'txt' => self::readCsv($filePath, $maxRows + 1),
            'tsv' => self::readCsv($filePath, $maxRows + 1, "\t"),
            default => throw new DomainException('Unsupported spreadsheet format. Upload an .xlsx, .xls, .csv, or .tsv file.'),
        };

        $nonEmpty = [];
        foreach ($allRows as $row) {
            $trimmedRow = array_map(static fn (string $cell): string => trim($cell), $row);
            $hasContent = false;
            foreach ($trimmedRow as $cell) {
                if ($cell !== '') {
                    $hasContent = true;
                    break;
                }
            }
            if ($hasContent) {
                $nonEmpty[] = $trimmedRow;
            }
        }

        if ($nonEmpty === []) {
            throw new DomainException('Spreadsheet contains no header or data rows.');
        }

        $headers = array_shift($nonEmpty);
        if (count($headers) > self::MAX_COLUMNS) {
            throw new DomainException('Spreadsheet exceeds the maximum of '.self::MAX_COLUMNS.' columns.');
        }
        if (count($nonEmpty) > $maxRows) {
            throw new DomainException("Spreadsheet exceeds the maximum of {$maxRows} data rows per import.");
        }

        $width = count($headers);
        foreach ($nonEmpty as $row) {
            if (count($row) > $width) {
                $width = min(self::MAX_COLUMNS, count($row));
            }
        }

        $headers = array_pad(array_slice($headers, 0, $width), $width, '');
        $normalizedRows = [];
        foreach ($nonEmpty as $row) {
            $normalizedRows[] = array_pad(array_slice($row, 0, $width), $width, '');
        }

        return [
            'headers' => $headers,
            'rows' => $normalizedRows,
        ];
    }

    /**
     * Suggest customer field column indexes from spreadsheet headers (English & Bengali).
     *
     * @param  list<string>  $headers
     * @return array{
     *     code: ?int,
     *     name: ?int,
     *     phone: ?int,
     *     address: ?int,
     *     opening_due_bdt: ?int,
     *     opening_date: ?int
     * }
     */
    public static function detectColumnMapping(array $headers): array
    {
        $aliases = [
            'code' => [
                'code', 'customercode', 'custcode', 'partycode', 'id', 'customerid', 'accountcode',
                'কোড', 'কাস্টমারকোড', 'গ্রাহককোড',
            ],
            'name' => [
                'name', 'customername', 'partyname', 'fullname', 'company', 'clientname', 'customer',
                'নাম', 'কাস্টমারনাম', 'গ্রাহকেরনাম', 'প্রতিষ্ঠানেরনাম',
            ],
            'phone' => [
                'phone', 'mobile', 'mobileno', 'phonenumber', 'contact', 'contactno', 'tel', 'cell',
                'মোবাইল', 'ফোন', 'ফোননম্বর', 'মোবাইলনম্বর',
            ],
            'address' => [
                'address', 'location', 'area', 'billingaddress', 'street', 'thana', 'district',
                'ঠিকানা', 'এলাকা',
            ],
            'opening_due_bdt' => [
                'openingdue', 'openingduebdt', 'openingbalance', 'due', 'balance', 'receivable',
                'previousdue', 'prevdue', 'amount', 'bdt', 'dueamount', 'closingbalance',
                'বকেয়া', 'পূর্বেরবকেয়া', 'জের', 'ওপেনিংব্যালেন্স', 'প্রারম্ভিকবকেয়া', 'টাকা',
            ],
            'opening_date' => [
                'openingdate', 'date', 'asofdate', 'duedate', 'balancedate', 'cutoverdate',
                'তারিখ',
            ],
        ];

        $mapping = [
            'code' => null,
            'name' => null,
            'phone' => null,
            'address' => null,
            'opening_due_bdt' => null,
            'opening_date' => null,
        ];

        $usedIndexes = [];
        foreach ($aliases as $field => $candidates) {
            foreach ($headers as $idx => $header) {
                if (isset($usedIndexes[$idx])) {
                    continue;
                }
                $normalized = self::normalizeHeader($header);
                if ($normalized !== '' && in_array($normalized, $candidates, true)) {
                    $mapping[$field] = $idx;
                    $usedIndexes[$idx] = true;
                    break;
                }
            }
        }

        return $mapping;
    }

    /**
     * Suggest full ERP customer field column indexes from spreadsheet headers (English & Bengali).
     *
     * @param  list<string>  $headers
     * @return array{
     *     code: ?int,
     *     name: ?int,
     *     company_name: ?int,
     *     contact_person: ?int,
     *     phone: ?int,
     *     alt_phone: ?int,
     *     email: ?int,
     *     customer_group: ?int,
     *     tax_id: ?int,
     *     district: ?int,
     *     area: ?int,
     *     address: ?int,
     *     shipping_address: ?int,
     *     credit_limit_bdt: ?int,
     *     credit_days: ?int,
     *     salesperson: ?int,
     *     opening_due_bdt: ?int,
     *     opening_advance_bdt: ?int,
     *     opening_date: ?int,
     *     is_active: ?int,
     *     notes: ?int
     * }
     */
    public static function detectCustomerErpColumnMapping(array $headers): array
    {
        $aliases = [
            'company_name' => [
                'companyname', 'company', 'tradename', 'shopname', 'businessname', 'organization',
                'orgname', 'firmname', 'storename', 'enterprise', 'outletname',
                'প্রতিষ্ঠানেরনাম', 'কোম্পানিরনাম', 'দোকানেরনাম', 'প্রতিষ্ঠান',
            ],
            'contact_person' => [
                'contactperson', 'contactname', 'proprietor', 'proprietorname', 'owner', 'ownername',
                'attention', 'attn', 'keyperson', 'representativeperson',
                'যোগাযোগকারীরনাম', 'প্রোপ্রাইটর', 'মালিকেরনাম', 'প্রতিনিধি',
            ],
            'alt_phone' => [
                'altphone', 'alternatephone', 'altmobile', 'alternatemobile', 'secondaryphone',
                'phone2', 'mobile2', 'whatsapp', 'whatsappno', 'whatsappnumber', 'otherphone',
                'hotline', 'landline', 'officephone', 'emergencyphone',
                'বিকল্পমোবাইল', 'বিকল্পফোন', 'হোয়াটসঅ্যাপ', 'অন্যফোন',
            ],
            'email' => [
                'email', 'emailaddress', 'mail', 'e-mail', 'emailid', 'businessemail',
                'ইমেইল', 'ইমেইলঠিকানা',
            ],
            'customer_group' => [
                'customergroup', 'customertype', 'partytype', 'partygroup', 'group', 'category',
                'customercategory', 'type', 'segment', 'tier', 'channel', 'class',
                'ধরন', 'গ্রুপ', 'ক্যাটাগরি', 'কাস্টমারধরন', 'কাস্টমারগ্রুপ',
            ],
            'tax_id' => [
                'taxid', 'bin', 'tin', 'bintin', 'vat', 'vatno', 'vatid', 'vatreg', 'vatregistration',
                'tradelicense', 'tradelicenceno', 'gstin', 'nid', 'taxno', 'registrationno',
                'বিআইএন', 'টিআইএন', 'ভ্যাটনম্বর', 'ট্রেডলাইসেন্স', 'ট্যাক্সআইডি',
            ],
            'district' => [
                'district', 'city', 'zilla', 'division', 'state', 'region', 'town',
                'districtcity', 'citydistrict', 'districtzilla',
                'জেলা', 'শহর', 'বিভাগ',
            ],
            'area' => [
                'area', 'zone', 'thana', 'upazila', 'territory', 'route', 'market', 'locationarea',
                'locality', 'subdistrict', 'ward', 'bazar', 'areathana', 'areazone', 'zonearea',
                'thanaarea', 'areaupazila', 'areaterritory',
                'এলাকা', 'থানা', 'উপজেলা', 'জোন', 'রুট', 'টেরিটরি',
            ],
            'shipping_address' => [
                'shippingaddress', 'deliveryaddress', 'shipaddress', 'shipto', 'dispatchaddress',
                'warehouseaddress', 'godownaddress', 'dropaddress',
                'ডেলিভারিঠিকানা', 'শিপিংঠিকানা', 'মালপৌঁছানোরঠিকানা',
            ],
            'credit_limit_bdt' => [
                'creditlimit', 'creditlimitbdt', 'maxcredit', 'duelimit', 'limitbdt', 'creditcap',
                'approvedlimit', 'creditallowance',
                'ক্রেডিটলিমিট', 'বকেয়াসীমা', 'সর্বোচ্চবকেয়া',
            ],
            'credit_days' => [
                'creditdays', 'creditperiod', 'paymentterms', 'paymentterm', 'termsdays', 'duedays',
                'netdays', 'creditterm', 'creditduration',
                'ক্রেডিটদিন', 'ক্রেডিটসময়', 'পেমেন্টটার্ম', 'পরিশোধেরসময়',
            ],
            'salesperson' => [
                'salesperson', 'salesman', 'salesrep', 'sr', 'srname', 'representative', 'officer',
                'salesofficer', 'territoryofficer', 'accountmanager', 'reference', 'assignedto', 'executive',
                'বিক্রয়প্রতিনিধি', 'এসআর', 'সেলসম্যান', 'রেফারেন্স', 'দায়িত্বপ্রাপ্তব্যক্তি',
            ],
            'opening_advance_bdt' => [
                'openingadvance', 'openingadvancebdt', 'advance', 'advancebalance', 'advancebdt',
                'creditbalance', 'openingcredit', 'prepayment', 'deposit', 'excesspayment',
                'অগ্রিম', 'প্রারম্ভিকঅগ্রিম', 'অগ্রিমজমা', 'জমা',
            ],
            'opening_due_bdt' => [
                'openingdue', 'openingduebdt', 'openingbalance', 'due', 'balance', 'receivable',
                'previousdue', 'prevdue', 'amount', 'bdt', 'dueamount', 'closingbalance',
                'currentbalance', 'netdue', 'outstanding', 'outstandingbalance', 'totaldue', 'openingdebit',
                'বকেয়া', 'পূর্বেরবকেয়া', 'জের', 'ওপেনিংব্যালেন্স', 'প্রারম্ভিকবকেয়া', 'মোটবকেয়া', 'টাকা',
            ],
            'opening_date' => [
                'openingdate', 'date', 'asofdate', 'duedate', 'balancedate', 'cutoverdate', 'cutoffdate',
                'তারিখ', 'শুরুরতারিখ',
            ],
            'is_active' => [
                'isactive', 'active', 'status', 'state', 'accountstatus', 'enabled',
                'অবস্থা', 'স্ট্যাটাস', 'সক্রিয়',
            ],
            'notes' => [
                'notes', 'note', 'remarks', 'remark', 'comment', 'comments', 'description',
                'memo', 'legacyid', 'legacyref', 'otherinfo', 'details',
                'মন্তব্য', 'নোট', 'বিবরণ', 'অতিরিক্ততথ্য',
            ],
            'code' => [
                'code', 'customercode', 'custcode', 'partycode', 'id', 'customerid', 'accountcode',
                'accountno', 'ledgercode', 'refcode',
                'কোড', 'কাস্টমারকোড', 'গ্রাহককোড',
            ],
            'name' => [
                'name', 'customername', 'partyname', 'fullname', 'clientname', 'customer',
                'ledgername', 'accountname', 'buyername',
                'নাম', 'কাস্টমারনাম', 'গ্রাহকেরনাম',
            ],
            'phone' => [
                'phone', 'mobile', 'mobileno', 'mobilenumber', 'phonenumber', 'contact', 'contactno',
                'contactnumber', 'tel', 'telephone', 'cell', 'cellno', 'primaryphone',
                'মোবাইল', 'ফোন', 'ফোননম্বর', 'মোবাইলনম্বর',
            ],
            'address' => [
                'address', 'billingaddress', 'billaddress', 'location', 'street', 'fulladdress',
                'officeaddress', 'shopaddress', 'mailingaddress', 'presentaddress',
                'ঠিকানা', 'বিলিংঠিকানা', 'পূর্ণঠিকানা',
            ],
        ];

        $mapping = array_fill_keys(array_keys($aliases), null);
        $orderedResultKeys = [
            'code', 'name', 'company_name', 'contact_person', 'phone', 'alt_phone', 'email',
            'customer_group', 'tax_id', 'district', 'area', 'address', 'shipping_address',
            'credit_limit_bdt', 'credit_days', 'salesperson', 'opening_due_bdt',
            'opening_advance_bdt', 'opening_date', 'is_active', 'notes',
        ];

        $usedIndexes = [];
        foreach ($aliases as $field => $candidates) {
            foreach ($headers as $idx => $header) {
                if (isset($usedIndexes[$idx])) {
                    continue;
                }
                $normalized = self::normalizeHeader($header);
                if ($normalized !== '' && in_array($normalized, $candidates, true)) {
                    $mapping[$field] = $idx;
                    $usedIndexes[$idx] = true;
                    break;
                }
            }
        }

        if ($mapping['name'] === null && $mapping['company_name'] !== null) {
            $mapping['name'] = $mapping['company_name'];
        }

        $result = [];
        foreach ($orderedResultKeys as $key) {
            $result[$key] = $mapping[$key];
        }

        return $result;
    }

    /**
     * Build a standards-compliant .xlsx workbook containing a single worksheet
     * with inlineStr cells so spreadsheet software treats values literally.
     *
     * @param  list<string>  $headers
     * @param  list<list<string|int|float|null>>  $rows
     */
    public static function writeXlsx(array $headers, array $rows): string
    {
        if (! class_exists(ZipArchive::class)) {
            throw new DomainException('PHP ZipArchive extension is required to generate .xlsx files.');
        }

        $tempPath = tempnam(sys_get_temp_dir(), 'glad_xlsx_');
        if ($tempPath === false) {
            throw new DomainException('Could not allocate temporary file for .xlsx export.');
        }

        $zip = new ZipArchive;
        if ($zip->open($tempPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            @unlink($tempPath);
            throw new DomainException('Could not initialize .xlsx archive.');
        }

        try {
            $sheetXml = self::buildWorksheetXml($headers, $rows);

            $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                .'<Default Extension="xml" ContentType="application/xml"/>'
                .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
                .'<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
                .'<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
                .'</Types>');
            $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
                .'</Relationships>');
            $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
                .'<sheets><sheet name="Customers" sheetId="1" r:id="rId1"/></sheets>'
                .'</workbook>');
            $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
                .'<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
                .'</Relationships>');
            $zip->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                .'<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
                .'<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font></fonts>'
                .'<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF135542"/><bgColor indexed="64"/></patternFill></fill></fills>'
                .'<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
                .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
                .'<cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/></cellXfs>'
                .'</styleSheet>');
            $zip->addFromString('xl/worksheets/sheet1.xml', $sheetXml);
            $zip->close();

            $binary = file_get_contents($tempPath);
            if (! is_string($binary) || $binary === '') {
                throw new DomainException('Failed to read generated .xlsx archive.');
            }

            return $binary;
        } finally {
            @unlink($tempPath);
        }
    }

    /**
     * @param  list<string>  $headers
     * @param  list<list<string|int|float|null>>  $rows
     */
    private static function buildWorksheetXml(array $headers, array $rows): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
            .'<sheetData>';

        $allRows = [$headers, ...$rows];
        foreach ($allRows as $rowIdx => $cells) {
            $excelRow = $rowIdx + 1;
            $styleAttr = $rowIdx === 0 ? ' s="1"' : '';
            $xml .= '<row r="'.$excelRow.'">';
            foreach (array_values($cells) as $colIdx => $rawValue) {
                $colRef = self::columnLettersFromIndex($colIdx).$excelRow;
                $text = self::stripInvalidXmlChars((string) ($rawValue ?? ''));
                $escaped = htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8');
                $xml .= '<c r="'.$colRef.'" t="inlineStr"'.$styleAttr.'><is><t xml:space="preserve">'.$escaped.'</t></is></c>';
            }
            $xml .= '</row>';
        }

        $xml .= '</sheetData></worksheet>';

        return $xml;
    }

    private static function columnLettersFromIndex(int $index): string
    {
        $letters = '';
        $number = $index + 1;
        while ($number > 0) {
            $remainder = ($number - 1) % 26;
            $letters = chr(65 + $remainder).$letters;
            $number = intdiv($number - 1, 26);
        }

        return $letters;
    }

    private static function stripInvalidXmlChars(string $value): string
    {
        return (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value);
    }

    private static function normalizeHeader(string $header): string
    {
        $lower = mb_strtolower(trim($header), 'UTF-8');

        return (string) preg_replace('/[\s_\-().\/৳:*]+/u', '', $lower);
    }

    /**
     * @return list<list<string>>
     */
    private static function readCsv(string $filePath, int $maxPhysicalRows, ?string $forcedDelimiter = null): array
    {
        $raw = file_get_contents($filePath);
        if (! is_string($raw) || $raw === '') {
            return [];
        }

        $decoded = self::decodeTextEncoding($raw);

        return self::readCsvFromString($decoded, $maxPhysicalRows, $forcedDelimiter);
    }

    /**
     * @return list<list<string>>
     */
    private static function readCsvFromString(string $contents, int $maxPhysicalRows, ?string $forcedDelimiter): array
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", self::stripUtf8Bom($contents));
        $firstLine = '';
        foreach (explode("\n", $normalized) as $candidate) {
            if (trim($candidate) !== '') {
                $firstLine = $candidate;
                break;
            }
        }
        if ($firstLine === '') {
            return [];
        }

        $delimiter = $forcedDelimiter ?? self::detectCsvDelimiter($firstLine);

        $stream = fopen('php://temp', 'w+b');
        if ($stream === false) {
            throw new DomainException('Could not initialize spreadsheet parser stream.');
        }

        try {
            fwrite($stream, $normalized);
            rewind($stream);

            $rows = [];
            while (($parsed = fgetcsv($stream, 0, $delimiter, '"', '')) !== false) {
                $rows[] = array_map(
                    static fn (mixed $val): string => self::ensureUtf8(str_replace(["\r\n", "\r"], "\n", (string) ($val ?? ''))),
                    array_slice($parsed, 0, self::MAX_COLUMNS),
                );
                if (count($rows) > $maxPhysicalRows + 200) {
                    throw new DomainException('Spreadsheet contains too many rows.');
                }
            }

            return $rows;
        } finally {
            fclose($stream);
        }
    }

    /**
     * Support .xls files exported as misnamed .xlsx, XML SpreadsheetML, HTML table, or delimited text.
     * Reject true OLE2 binary BIFF8 .xls workbooks with an actionable conversion hint.
     *
     * @return list<list<string>>
     */
    private static function readLegacyXls(string $filePath, int $maxPhysicalRows): array
    {
        $raw = file_get_contents($filePath);
        if (! is_string($raw) || $raw === '') {
            return [];
        }

        if (str_starts_with($raw, "PK\x03\x04")) {
            return self::readXlsx($filePath, $maxPhysicalRows);
        }

        if (str_starts_with($raw, "\xD0\xCF\x11\xE0")) {
            throw new DomainException('Binary .xls (Excel 97-2003) detected. Please save the file as Excel Workbook (.xlsx) or CSV (.csv) and upload again.');
        }

        $decoded = self::decodeTextEncoding($raw);

        if (str_contains($decoded, '<Workbook') && str_contains($decoded, '<Row')) {
            return self::readSpreadsheetMl($decoded, $maxPhysicalRows);
        }

        if (preg_match('/<table\b/i', $decoded) === 1) {
            return self::readHtmlTable($decoded, $maxPhysicalRows);
        }

        return self::readCsvFromString($decoded, $maxPhysicalRows, null);
    }

    /**
     * @return list<list<string>>
     */
    private static function readSpreadsheetMl(string $xmlString, int $maxPhysicalRows): array
    {
        $prev = libxml_use_internal_errors(true);
        try {
            $dom = new DOMDocument;
            if (! $dom->loadXML($xmlString, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                throw new DomainException('Invalid XML SpreadsheetML .xls file.');
            }

            $rows = [];
            $rowNodes = $dom->getElementsByTagName('Row');
            foreach ($rowNodes as $rowNode) {
                if (! $rowNode instanceof DOMElement) {
                    continue;
                }
                $rowCells = [];
                $colIndex = 0;
                $maxColIndex = -1;

                foreach ($rowNode->childNodes as $child) {
                    if (! $child instanceof DOMElement || $child->localName !== 'Cell') {
                        continue;
                    }
                    $indexAttr = $child->getAttributeNS('urn:schemas-microsoft-com:office:spreadsheet', 'Index');
                    if ($indexAttr === '') {
                        $indexAttr = $child->getAttribute('ss:Index');
                    }
                    if ($indexAttr !== '' && ctype_digit($indexAttr) && (int) $indexAttr >= 1) {
                        $colIndex = (int) $indexAttr - 1;
                    }
                    if ($colIndex >= self::MAX_COLUMNS) {
                        continue;
                    }

                    $value = '';
                    foreach ($child->childNodes as $dataNode) {
                        if ($dataNode instanceof DOMElement && $dataNode->localName === 'Data') {
                            $value = trim($dataNode->textContent);
                            break;
                        }
                    }

                    $rowCells[$colIndex] = $value;
                    if ($colIndex > $maxColIndex) {
                        $maxColIndex = $colIndex;
                    }
                    $colIndex++;
                }

                if ($maxColIndex < 0) {
                    continue;
                }

                $denseRow = [];
                for ($i = 0; $i <= $maxColIndex; $i++) {
                    $denseRow[] = $rowCells[$i] ?? '';
                }
                $rows[] = $denseRow;

                if (count($rows) > $maxPhysicalRows + 200) {
                    throw new DomainException('Spreadsheet contains too many rows.');
                }
            }

            return $rows;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($prev);
        }
    }

    /**
     * @return list<list<string>>
     */
    private static function readHtmlTable(string $html, int $maxPhysicalRows): array
    {
        $prev = libxml_use_internal_errors(true);
        try {
            $dom = new DOMDocument;
            $utf8Html = '<?xml encoding="UTF-8">'.$html;
            if (! $dom->loadHTML($utf8Html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                throw new DomainException('Invalid HTML table inside .xls file.');
            }

            $tables = $dom->getElementsByTagName('table');
            if ($tables->length === 0) {
                return [];
            }
            $table = $tables->item(0);
            if (! $table instanceof DOMElement) {
                return [];
            }

            $rows = [];
            foreach ($table->getElementsByTagName('tr') as $tr) {
                if (! $tr instanceof DOMElement) {
                    continue;
                }
                $cells = [];
                foreach ($tr->childNodes as $cell) {
                    if (! $cell instanceof DOMElement || ! in_array(strtolower($cell->tagName), ['th', 'td'], true)) {
                        continue;
                    }
                    if (count($cells) >= self::MAX_COLUMNS) {
                        break;
                    }
                    $text = (string) preg_replace('/\s+/u', ' ', trim($cell->textContent));
                    $cells[] = $text;
                }
                if ($cells !== []) {
                    $rows[] = $cells;
                }
                if (count($rows) > $maxPhysicalRows + 200) {
                    throw new DomainException('Spreadsheet contains too many rows.');
                }
            }

            return $rows;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($prev);
        }
    }

    private static function decodeTextEncoding(string $raw): string
    {
        if (str_starts_with($raw, "\xFF\xFE")) {
            return mb_convert_encoding(substr($raw, 2), 'UTF-8', 'UTF-16LE');
        }
        if (str_starts_with($raw, "\xFE\xFF")) {
            return mb_convert_encoding(substr($raw, 2), 'UTF-8', 'UTF-16BE');
        }

        return self::ensureUtf8(self::stripUtf8Bom($raw));
    }

    private static function detectCsvDelimiter(string $line): string
    {
        $commas = substr_count($line, ',');
        $semicolons = substr_count($line, ';');
        $tabs = substr_count($line, "\t");
        $pipes = substr_count($line, '|');

        $counts = [
            ',' => $commas,
            ';' => $semicolons,
            "\t" => $tabs,
            '|' => $pipes,
        ];
        arsort($counts);
        $top = array_key_first($counts);

        return ($top !== null && $counts[$top] > 0) ? $top : ',';
    }

    private static function stripUtf8Bom(string $text): string
    {
        return str_starts_with($text, "\xEF\xBB\xBF") ? substr($text, 3) : $text;
    }

    private static function ensureUtf8(string $text): string
    {
        if (mb_check_encoding($text, 'UTF-8')) {
            return $text;
        }

        return mb_convert_encoding($text, 'UTF-8', 'Windows-1252, ISO-8859-1');
    }

    /**
     * @return list<list<string>>
     */
    private static function readXlsx(string $filePath, int $maxPhysicalRows): array
    {
        if (! class_exists(ZipArchive::class)) {
            throw new DomainException('PHP ZipArchive extension is required to read .xlsx files.');
        }

        $zip = new ZipArchive;
        if ($zip->open($filePath) !== true) {
            throw new DomainException('Invalid or corrupted .xlsx workbook.');
        }

        try {
            $sharedStrings = self::readSharedStrings($zip);
            $dateStyleIndexes = self::readDateStyleIndexes($zip);
            $sheetPath = self::resolveFirstSheetPath($zip);
            $sheetXml = self::readZipEntry($zip, $sheetPath);
            if ($sheetXml === null) {
                throw new DomainException('No readable worksheet found in the .xlsx workbook.');
            }

            $xml = self::parseXml($sheetXml);
            $sheetData = $xml->sheetData ?? null;
            if (! $sheetData instanceof SimpleXMLElement) {
                return [];
            }

            $rows = [];
            foreach ($sheetData->row as $rowNode) {
                $rowCells = [];
                $maxColIndex = -1;
                $sequentialIndex = 0;

                foreach ($rowNode->c as $cell) {
                    $ref = (string) ($cell['r'] ?? '');
                    $colIndex = $ref !== '' ? self::columnIndexFromRef($ref) : $sequentialIndex;
                    $sequentialIndex = $colIndex + 1;
                    if ($colIndex < 0 || $colIndex >= self::MAX_COLUMNS) {
                        continue;
                    }
                    if ($colIndex > $maxColIndex) {
                        $maxColIndex = $colIndex;
                    }
                    $rowCells[$colIndex] = self::extractCellValue($cell, $sharedStrings, $dateStyleIndexes);
                }

                if ($maxColIndex < 0) {
                    continue;
                }

                $denseRow = [];
                for ($i = 0; $i <= $maxColIndex; $i++) {
                    $denseRow[] = $rowCells[$i] ?? '';
                }
                $rows[] = $denseRow;

                if (count($rows) > $maxPhysicalRows + 200) {
                    throw new DomainException('Excel sheet contains too many rows.');
                }
            }

            return $rows;
        } finally {
            $zip->close();
        }
    }

    private static function readZipEntry(ZipArchive $zip, string $entryName): ?string
    {
        $index = $zip->locateName($entryName);
        if ($index === false) {
            return null;
        }
        $stat = $zip->statIndex($index);
        if (is_array($stat) && ($stat['size'] ?? 0) > self::MAX_XML_ENTRY_BYTES) {
            throw new DomainException('Spreadsheet XML entry exceeds allowed safety size.');
        }
        $contents = $zip->getFromIndex($index);

        return is_string($contents) ? $contents : null;
    }

    private static function parseXml(string $xmlString): SimpleXMLElement
    {
        $prev = libxml_use_internal_errors(true);
        try {
            $element = simplexml_load_string(
                $xmlString,
                SimpleXMLElement::class,
                LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING,
            );
            if (! $element instanceof SimpleXMLElement) {
                throw new DomainException('Invalid XML structure inside .xlsx file.');
            }

            return $element;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($prev);
        }
    }

    /**
     * @return list<string>
     */
    private static function readSharedStrings(ZipArchive $zip): array
    {
        $raw = self::readZipEntry($zip, 'xl/sharedStrings.xml');
        if ($raw === null) {
            return [];
        }

        $xml = self::parseXml($raw);
        $strings = [];
        foreach ($xml->si as $si) {
            if (isset($si->t)) {
                $strings[] = (string) $si->t;

                continue;
            }
            $buffer = '';
            foreach ($si->r as $run) {
                $buffer .= (string) ($run->t ?? '');
            }
            $strings[] = $buffer;
        }

        return $strings;
    }

    /**
     * @return array<int, true>
     */
    private static function readDateStyleIndexes(ZipArchive $zip): array
    {
        $raw = self::readZipEntry($zip, 'xl/styles.xml');
        if ($raw === null) {
            return [];
        }

        $xml = self::parseXml($raw);
        $customDateFormatIds = [];
        if (isset($xml->numFmts->numFmt)) {
            foreach ($xml->numFmts->numFmt as $numFmt) {
                $id = (int) ($numFmt['numFmtId'] ?? 0);
                $code = strtolower((string) ($numFmt['formatCode'] ?? ''));
                $cleaned = (string) preg_replace('/"[^"]*"|\[[^\]]*\]/', '', $code);
                if (preg_match('/[yd]/', $cleaned) === 1) {
                    $customDateFormatIds[$id] = true;
                }
            }
        }

        $dateStyleIndexes = [];
        if (isset($xml->cellXfs->xf)) {
            $xfIndex = 0;
            foreach ($xml->cellXfs->xf as $xf) {
                $numFmtId = (int) ($xf['numFmtId'] ?? 0);
                if (($numFmtId >= 14 && $numFmtId <= 22) || isset($customDateFormatIds[$numFmtId])) {
                    $dateStyleIndexes[$xfIndex] = true;
                }
                $xfIndex++;
            }
        }

        return $dateStyleIndexes;
    }

    private static function resolveFirstSheetPath(ZipArchive $zip): string
    {
        $workbookRaw = self::readZipEntry($zip, 'xl/workbook.xml');
        $relsRaw = self::readZipEntry($zip, 'xl/_rels/workbook.xml.rels');

        if ($workbookRaw !== null && $relsRaw !== null) {
            $workbook = self::parseXml($workbookRaw);
            $rels = self::parseXml($relsRaw);

            $targetsById = [];
            foreach ($rels->Relationship as $rel) {
                $id = (string) ($rel['Id'] ?? '');
                $target = (string) ($rel['Target'] ?? '');
                if ($id !== '' && $target !== '') {
                    $targetsById[$id] = $target;
                }
            }

            if (isset($workbook->sheets->sheet[0])) {
                $sheet = $workbook->sheets->sheet[0];
                $rAttrs = $sheet->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships');
                $relId = (string) ($rAttrs['id'] ?? '');
                if ($relId !== '' && isset($targetsById[$relId])) {
                    $target = ltrim($targetsById[$relId], '/');
                    $candidate = str_starts_with($target, 'xl/') ? $target : 'xl/'.$target;
                    if ($zip->locateName($candidate) !== false) {
                        return $candidate;
                    }
                }
            }
        }

        return 'xl/worksheets/sheet1.xml';
    }

    /**
     * @param  list<string>  $sharedStrings
     * @param  array<int, true>  $dateStyleIndexes
     */
    private static function extractCellValue(SimpleXMLElement $cell, array $sharedStrings, array $dateStyleIndexes): string
    {
        $type = (string) ($cell['t'] ?? '');

        if ($type === 's') {
            $idx = (int) ((string) ($cell->v ?? '0'));

            return $sharedStrings[$idx] ?? '';
        }

        if ($type === 'inlineStr') {
            if (isset($cell->is->t)) {
                return (string) $cell->is->t;
            }
            $buffer = '';
            if (isset($cell->is->r)) {
                foreach ($cell->is->r as $run) {
                    $buffer .= (string) ($run->t ?? '');
                }
            }

            return $buffer;
        }

        if ($type === 'b') {
            return ((string) ($cell->v ?? '0')) === '1' ? '1' : '0';
        }

        $rawValue = (string) ($cell->v ?? '');
        if ($rawValue === '') {
            return '';
        }

        if ($type === '' && is_numeric($rawValue)) {
            $styleIndex = (int) ($cell['s'] ?? -1);
            if ($styleIndex >= 0 && isset($dateStyleIndexes[$styleIndex])) {
                $serial = (float) $rawValue;
                if ($serial >= 1 && $serial < 100000) {
                    return self::excelSerialToDate($serial);
                }
            }
        }

        return $rawValue;
    }

    private static function excelSerialToDate(float $serial): string
    {
        $days = (int) floor($serial);
        if ($days >= 60) {
            $days -= 1; // Excel 1900 leap-year bug adjustment.
        }
        $epoch = new DateTimeImmutable('1899-12-31 00:00:00', new DateTimeZone('UTC'));

        return $epoch->modify("+{$days} days")->format('Y-m-d');
    }

    private static function columnIndexFromRef(string $cellRef): int
    {
        if (preg_match('/\A([A-Za-z]+)/', $cellRef, $matches) !== 1) {
            return -1;
        }

        $letters = strtoupper($matches[1]);
        $index = 0;
        $length = strlen($letters);
        for ($i = 0; $i < $length; $i++) {
            $index = ($index * 26) + (ord($letters[$i]) - 64);
        }

        return $index - 1;
    }
}
