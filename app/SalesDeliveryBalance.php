<?php

declare(strict_types=1);

namespace App;

use Brick\Math\BigDecimal;
use DomainException;

final class SalesDeliveryBalance
{
    /** @param array<string, array{ordered: string, delivered: string, remaining: string}> $balances */
    public static function compareDraft(TradeFulfilmentDraft $draft, array $balances): array
    {
        if ($draft->request->orderKind !== TradeOrderKind::Sales || $draft->state !== OrderApprovalState::Draft) {
            throw new DomainException('A saved Sales Delivery draft is required.');
        }

        $lines = [];
        foreach ($draft->request->lines as $line) {
            $key = $line['order_line_key'];
            $remaining = StockQuantity::from($balances[$key]['remaining'] ?? null, 18);
            $difference = BigDecimal::of($remaining->decimal())->minus($line['quantity']);
            $lines[$key] = ['requested' => $line['quantity'], 'exceeds' => $difference->isNegative(),
                'difference' => (string) $difference->abs()];
        }

        return ['key' => $draft->request->requestKey, 'version' => $draft->version, 'lines' => $lines];
    }

    /**
     * The storage caller must supply the complete set of final, effective posting records
     * for this Order, including their persisted per-line stock-issue fingerprints.
     * An empty list is valid only after the caller establishes a complete empty history.
     *
     * @param list<array{delivery: TradeFulfilmentDraft, posted_version: int, posted_request_hash: string,
     *     actor_id: int, issue_hashes: array<string, string>}> $postings
     * @return array<string, array{ordered: string, delivered: string, remaining: string}>
     */
    public static function fromFinalPostings(TradeOrderDocument $order, array $postings): array
    {
        if ($order->kind !== TradeOrderKind::Sales || $order->workflow->state !== OrderApprovalState::Approved
            || $order->workflow->approvedContentHash !== $order->workflow->contentHash || ! array_is_list($postings)) {
            throw new DomainException('An approved Sales Order and complete posting history are required.');
        }

        $zero = StockQuantity::from('0', 18);
        $delivered = array_fill_keys(array_column($order->lines, 'line_key'), $zero);
        $seen = [];
        foreach ($postings as $posting) {
            $delivery = $posting['delivery'] ?? null;
            if (! $delivery instanceof TradeFulfilmentDraft || $delivery->state !== OrderApprovalState::Approved
                || ($posting['posted_version'] ?? null) !== $delivery->version || ! is_int($posting['actor_id'] ?? null)
                || ! is_array($posting['issue_hashes'] ?? null)) {
                throw new DomainException('Invalid final Delivery posting evidence.');
            }
            $request = $delivery->request;
            $hash = $request->fingerprint();
            if ($request->orderKind !== $order->kind || $request->orderKey !== $order->orderKey
                || $request->warehouseId !== $order->warehouseId || $request->orderVersion !== $order->workflow->version
                || $request->orderContentHash !== $order->workflow->contentHash || ($posting['posted_request_hash'] ?? null) !== $hash
                || count($posting['issue_hashes']) !== count($request->lines)) {
                throw new DomainException('Final Delivery posting does not match the current Sales Order and Delivery.');
            }
            $identity = [$hash, $delivery->version, $posting['actor_id']];
            $prior = $seen[$request->requestKey] ?? null;
            if ($prior !== null && $prior !== $identity) {
                throw new DomainException('Conflicting evidence for the same Delivery.');
            }
            foreach ($request->lines as $line) {
                $key = $line['order_line_key'];
                $issue = new StockPostingRequest(StockMovementKind::Issue, $posting['actor_id'], $line['product_id'],
                    $order->warehouseId, 'delivery', $request->requestKey, $key, $line['quantity']);
                if (($posting['issue_hashes'][$key] ?? null) !== $issue->fingerprint()) {
                    throw new DomainException('Missing or conflicting Delivery stock-issue evidence.');
                }
                if ($prior === null) {
                    $delivered[$key] = $delivered[$key]->plus($issue->quantity);
                }
            }
            $seen[$request->requestKey] = $identity;
        }

        $balances = [];
        foreach ($order->lines as $line) {
            $key = $line['line_key'];
            $balances[$key] = ['ordered' => $line['quantity'], 'delivered' => $delivered[$key]->decimal(),
                'remaining' => StockQuantity::from($line['quantity'], 18)->minus($delivered[$key])->decimal()];
        }

        return $balances;
    }
}
