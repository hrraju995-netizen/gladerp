<?php

declare(strict_types=1);

namespace App;

/**
 * Supported immutable domain event audit streams with explicit table,
 * entity-identifier column, and reason-column metadata.
 */
enum AuditEventStream: string
{
    case CompanySettings = 'company_settings';
    case TradeOrder = 'trade_order';
    case TradeFulfilment = 'trade_fulfilment';
    case SupplierPayment = 'supplier_payment';
    case SalesInvoice = 'sales_invoice';
    case CustomerReceipt = 'customer_receipt';
    case StockTransfer = 'stock_transfer';
    case StockTransferReceipt = 'stock_transfer_receipt';
    case TradeReturn = 'trade_return';
    case StockAdjustment = 'stock_adjustment';

    public function table(): string
    {
        return match ($this) {
            self::CompanySettings => 'company_settings_events',
            self::TradeOrder => 'trade_order_events',
            self::TradeFulfilment => 'trade_fulfilment_draft_events',
            self::SupplierPayment => 'supplier_payment_events',
            self::SalesInvoice => 'sales_invoice_events',
            self::CustomerReceipt => 'customer_receipt_events',
            self::StockTransfer => 'stock_transfer_events',
            self::StockTransferReceipt => 'stock_transfer_receipt_events',
            self::TradeReturn => 'trade_return_events',
            self::StockAdjustment => 'stock_adjustment_events',
        };
    }

    public function entityColumn(): string
    {
        return match ($this) {
            self::CompanySettings => 'company_settings_id',
            self::TradeOrder => 'order_key',
            self::TradeFulfilment => 'draft_key',
            self::SupplierPayment => 'payment_key',
            self::SalesInvoice => 'invoice_key',
            self::CustomerReceipt, self::StockTransferReceipt => 'receipt_key',
            self::StockTransfer => 'transfer_key',
            self::TradeReturn => 'return_key',
            self::StockAdjustment => 'adjustment_key',
        };
    }

    public function hasReasonColumn(): bool
    {
        return match ($this) {
            self::CompanySettings, self::TradeOrder => false,
            default => true,
        };
    }

    public function isSingletonEntity(): bool
    {
        return $this === self::CompanySettings;
    }

    public function label(): string
    {
        return match ($this) {
            self::CompanySettings => 'Company Settings',
            self::TradeOrder => 'Trade Orders',
            self::TradeFulfilment => 'Goods Receipts & Sales Deliveries',
            self::SupplierPayment => 'Supplier Payments',
            self::SalesInvoice => 'Sales Invoices',
            self::CustomerReceipt => 'Customer Receipts',
            self::StockTransfer => 'Stock Transfers (Dispatch)',
            self::StockTransferReceipt => 'Stock Transfer Receipts',
            self::TradeReturn => 'Purchase & Sales Returns',
            self::StockAdjustment => 'Stock Adjustments & Damages',
        };
    }
}
