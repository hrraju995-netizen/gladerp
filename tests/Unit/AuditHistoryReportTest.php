<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\AuditEventStream;
use App\AuditHistoryReport;
use PHPUnit\Framework\TestCase;

/** Pure unit tests for Q30 AuditHistoryReport redaction, diffing, and stream formatting. */
class AuditHistoryReportTest extends TestCase
{
    public function test_redact_payload_strips_secrets_hashes_and_tokens_recursively(): void
    {
        $payload = [
            'company_name' => 'Shade Trading Ltd',
            'content_hash' => str_repeat('a', 64),
            'creation_hash' => str_repeat('b', 64),
            'approved_content_hash' => null,
            'creation_fingerprint' => str_repeat('c', 64),
            'password' => 'synthetic-secret',
            'two_factor_secret' => 'TOTP-SECRET',
            'recovery_codes' => ['code-1', 'code-2'],
            'nested' => [
                'api_token' => 'tok-123',
                'safe_value' => 'BDT',
            ],
            'lines' => [
                ['product_id' => 10, 'quantity' => '5.000000', 'line_hash' => 'deadbeef'],
            ],
        ];

        $redacted = AuditHistoryReport::redactPayload($payload);

        $this->assertSame([
            'company_name' => 'Shade Trading Ltd',
            'nested' => ['safe_value' => 'BDT'],
            'lines' => [['product_id' => 10, 'quantity' => '5.000000']],
        ], $redacted);
    }

    public function test_changed_fields_and_format_stream_events(): void
    {
        $before = AuditHistoryReport::redactPayload([
            'company_name' => 'Shade Trading Ltd',
            'legal_name' => 'Shade Trading Private Limited',
            'content_hash' => str_repeat('1', 64),
            'version' => 1,
        ]);
        $after = AuditHistoryReport::redactPayload([
            'company_name' => 'Shade Trading Ltd',
            'legal_name' => 'Shade Trading PLC',
            'content_hash' => str_repeat('2', 64),
            'version' => 2,
        ]);

        $this->assertSame(['legal_name', 'version'], AuditHistoryReport::changedFields($before, $after));
        $this->assertSame(
            ['company_name', 'legal_name', 'version'],
            AuditHistoryReport::changedFields(null, $after),
        );

        $transferKey = '11111111-1111-4111-8111-111111111111';
        $formatted = AuditHistoryReport::formatStreamEvents(
            AuditEventStream::StockTransfer,
            [
                (object) [
                    'id' => 42,
                    'transfer_key' => $transferKey,
                    'actor_id' => 9,
                    'action' => 'return',
                    'reason' => 'Recheck destination warehouse stock.',
                    'after_version' => 3,
                    'before_values' => json_encode([
                        'state' => 'submitted',
                        'version' => 2,
                        'content_hash' => str_repeat('a', 64),
                    ], JSON_THROW_ON_ERROR),
                    'after_values' => json_encode([
                        'state' => 'draft',
                        'version' => 3,
                        'content_hash' => str_repeat('a', 64),
                    ], JSON_THROW_ON_ERROR),
                    'recorded_at' => '2026-12-11T10:00:00Z',
                ],
            ],
            [9 => 'Amina Akter'],
        );

        $this->assertCount(1, $formatted);
        $this->assertSame(42, $formatted[0]['event_id']);
        $this->assertSame($transferKey, $formatted[0]['entity_key']);
        $this->assertSame('Amina Akter', $formatted[0]['actor_name']);
        $this->assertSame('Recheck destination warehouse stock.', $formatted[0]['reason']);
        $this->assertSame(['state', 'version'], $formatted[0]['changed_fields']);
    }
}
