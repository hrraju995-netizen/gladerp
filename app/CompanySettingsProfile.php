<?php

declare(strict_types=1);

namespace App;

use DomainException;

/**
 * Single-company profile and locked Bangladesh regional defaults (BDT, Asia/Dhaka,
 * d-m-Y, July-June fiscal year) with optimistic versioning and SHA-256 integrity hash.
 */
final readonly class CompanySettingsProfile
{
    public const CURRENCY_CODE = 'BDT';

    public const TIMEZONE = 'Asia/Dhaka';

    public const DISPLAY_DATE_FORMAT = 'd-m-Y';

    public const FISCAL_YEAR_START_MONTH = 7;

    public const TEXT_PATTERN = '/\A(?=[^\p{C}]*[^\s\p{C}])[^\p{C}]+\z/u';

    public const PHONE_PATTERN = '/\A[0-9+() -]{5,40}\z/';

    private function __construct(
        public string $companyName,
        public ?string $legalName,
        public ?string $phone,
        public ?string $email,
        public ?string $address,
        public ?string $taxRegistrationNumber,
        public string $currencyCode,
        public string $timezone,
        public string $displayDateFormat,
        public int $fiscalYearStartMonth,
        public int $version,
        public int $updatedBy,
        public string $contentHash,
    ) {}

    public static function initialize(
        string $companyName,
        ?string $legalName,
        ?string $phone,
        ?string $email,
        ?string $address,
        ?string $taxRegistrationNumber,
        int $actorId,
    ): self {
        self::validateActor($actorId);
        $normalized = self::normalizeFields(
            $companyName,
            $legalName,
            $phone,
            $email,
            $address,
            $taxRegistrationNumber,
        );
        $hash = self::computeHash($normalized);

        return new self(
            $normalized['company_name'],
            $normalized['legal_name'],
            $normalized['phone'],
            $normalized['email'],
            $normalized['address'],
            $normalized['tax_registration_number'],
            self::CURRENCY_CODE,
            self::TIMEZONE,
            self::DISPLAY_DATE_FORMAT,
            self::FISCAL_YEAR_START_MONTH,
            1,
            $actorId,
            $hash,
        );
    }

    public function update(
        int $actorId,
        int $expectedVersion,
        string $companyName,
        ?string $legalName,
        ?string $phone,
        ?string $email,
        ?string $address,
        ?string $taxRegistrationNumber,
    ): self {
        self::validateActor($actorId);
        if ($expectedVersion !== $this->version) {
            throw new DomainException('Company settings version conflict.');
        }
        if ($this->version >= 2147483647) {
            throw new DomainException('Company settings version limit reached.');
        }

        $normalized = self::normalizeFields(
            $companyName,
            $legalName,
            $phone,
            $email,
            $address,
            $taxRegistrationNumber,
        );
        $hash = self::computeHash($normalized);
        if (hash_equals($this->contentHash, $hash)) {
            return $this;
        }

        return new self(
            $normalized['company_name'],
            $normalized['legal_name'],
            $normalized['phone'],
            $normalized['email'],
            $normalized['address'],
            $normalized['tax_registration_number'],
            self::CURRENCY_CODE,
            self::TIMEZONE,
            self::DISPLAY_DATE_FORMAT,
            self::FISCAL_YEAR_START_MONTH,
            $this->version + 1,
            $actorId,
            $hash,
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function restore(array $data): self
    {
        $required = [
            'company_name',
            'legal_name',
            'phone',
            'email',
            'address',
            'tax_registration_number',
            'currency_code',
            'timezone',
            'display_date_format',
            'fiscal_year_start_month',
            'version',
            'updated_by',
            'content_hash',
        ];
        if (count($data) !== count($required) || array_diff($required, array_keys($data)) !== []) {
            throw new DomainException('Invalid company settings snapshot.');
        }

        if (! is_string($data['company_name'])
            || ($data['legal_name'] !== null && ! is_string($data['legal_name']))
            || ($data['phone'] !== null && ! is_string($data['phone']))
            || ($data['email'] !== null && ! is_string($data['email']))
            || ($data['address'] !== null && ! is_string($data['address']))
            || ($data['tax_registration_number'] !== null && ! is_string($data['tax_registration_number']))
            || ! is_int($data['version']) || $data['version'] < 1 || $data['version'] > 2147483647
            || ! is_int($data['updated_by']) || $data['updated_by'] < 1
            || ! is_string($data['content_hash'])
            || preg_match('/\A[0-9a-f]{64}\z/', $data['content_hash']) !== 1) {
            throw new DomainException('Malformed company settings snapshot.');
        }

        if ($data['currency_code'] !== self::CURRENCY_CODE
            || $data['timezone'] !== self::TIMEZONE
            || $data['display_date_format'] !== self::DISPLAY_DATE_FORMAT
            || $data['fiscal_year_start_month'] !== self::FISCAL_YEAR_START_MONTH) {
            throw new DomainException('Company settings regional defaults cannot depart from BDT, Asia/Dhaka, d-m-Y, July.');
        }

        $normalized = self::normalizeFields(
            $data['company_name'],
            $data['legal_name'],
            $data['phone'],
            $data['email'],
            $data['address'],
            $data['tax_registration_number'],
        );
        $expectedHash = self::computeHash($normalized);
        if (! hash_equals($expectedHash, $data['content_hash'])) {
            throw new DomainException('Company settings content hash mismatch.');
        }

        return new self(
            $normalized['company_name'],
            $normalized['legal_name'],
            $normalized['phone'],
            $normalized['email'],
            $normalized['address'],
            $normalized['tax_registration_number'],
            self::CURRENCY_CODE,
            self::TIMEZONE,
            self::DISPLAY_DATE_FORMAT,
            self::FISCAL_YEAR_START_MONTH,
            $data['version'],
            $data['updated_by'],
            $expectedHash,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function snapshot(): array
    {
        return [
            'company_name' => $this->companyName,
            'legal_name' => $this->legalName,
            'phone' => $this->phone,
            'email' => $this->email,
            'address' => $this->address,
            'tax_registration_number' => $this->taxRegistrationNumber,
            'currency_code' => $this->currencyCode,
            'timezone' => $this->timezone,
            'display_date_format' => $this->displayDateFormat,
            'fiscal_year_start_month' => $this->fiscalYearStartMonth,
            'version' => $this->version,
            'updated_by' => $this->updatedBy,
            'content_hash' => $this->contentHash,
        ];
    }

    private static function validateActor(int $actorId): void
    {
        if ($actorId < 1) {
            throw new DomainException('Invalid company settings actor identity.');
        }
    }

    /**
     * @return array{
     *     company_name: string,
     *     legal_name: ?string,
     *     phone: ?string,
     *     email: ?string,
     *     address: ?string,
     *     tax_registration_number: ?string
     * }
     */
    private static function normalizeFields(
        string $companyName,
        ?string $legalName,
        ?string $phone,
        ?string $email,
        ?string $address,
        ?string $taxRegistrationNumber,
    ): array {
        $name = trim($companyName);
        if (mb_strlen($name) > 200 || preg_match(self::TEXT_PATTERN, $name) !== 1) {
            throw new DomainException('Provide a valid company name (1 to 200 characters).');
        }

        $normalizedLegal = self::normalizeOptionalText($legalName, 200, 'legal name');
        $normalizedAddress = self::normalizeOptionalText($address, 500, 'address');
        $normalizedTax = self::normalizeOptionalText($taxRegistrationNumber, 80, 'tax registration number');

        $normalizedPhone = null;
        if ($phone !== null) {
            $trimmedPhone = trim($phone);
            if ($trimmedPhone !== '') {
                if (preg_match(self::PHONE_PATTERN, $trimmedPhone) !== 1) {
                    throw new DomainException('Invalid company phone number format.');
                }
                $normalizedPhone = $trimmedPhone;
            }
        }

        $normalizedEmail = null;
        if ($email !== null) {
            $trimmedEmail = strtolower(trim($email));
            if ($trimmedEmail !== '') {
                if (mb_strlen($trimmedEmail) > 255 || filter_var($trimmedEmail, FILTER_VALIDATE_EMAIL) === false) {
                    throw new DomainException('Invalid company email address.');
                }
                $normalizedEmail = $trimmedEmail;
            }
        }

        return [
            'company_name' => $name,
            'legal_name' => $normalizedLegal,
            'phone' => $normalizedPhone,
            'email' => $normalizedEmail,
            'address' => $normalizedAddress,
            'tax_registration_number' => $normalizedTax,
        ];
    }

    private static function normalizeOptionalText(?string $value, int $maxLength, string $label): ?string
    {
        if ($value === null) {
            return null;
        }
        $trimmed = trim($value);
        if ($trimmed === '') {
            return null;
        }
        if (mb_strlen($trimmed) > $maxLength || preg_match(self::TEXT_PATTERN, $trimmed) !== 1) {
            throw new DomainException('Invalid company '.$label.'.');
        }

        return $trimmed;
    }

    /**
     * @param  array{
     *     company_name: string,
     *     legal_name: ?string,
     *     phone: ?string,
     *     email: ?string,
     *     address: ?string,
     *     tax_registration_number: ?string
     * }  $fields
     */
    private static function computeHash(array $fields): string
    {
        return hash('sha256', json_encode([
            'company_settings',
            $fields,
            self::CURRENCY_CODE,
            self::TIMEZONE,
            self::DISPLAY_DATE_FORMAT,
            self::FISCAL_YEAR_START_MONTH,
        ], JSON_THROW_ON_ERROR));
    }
}
