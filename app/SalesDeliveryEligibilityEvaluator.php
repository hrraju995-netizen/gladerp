<?php

declare(strict_types=1);

namespace App;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use DomainException;

/**
 * Q35 Sales Delivery Release Eligibility evaluator.
 * Computes exact collection percentage requirements, excludes reversed receipts,
 * checks approved customer credit limits, and validates distinct supervisor overrides.
 */
final class SalesDeliveryEligibilityEvaluator
{
    /**
     * @param  array{
     *     order_commercial_value_bdt: string,
     *     minimum_collection_percent: string,
     *     denominator_basis: string,
     *     approved_credit_limit_bdt: string
     * }  $rule
     * @param  iterable<array{amount_bdt: string, is_reversed?: bool, reversed_by_entry_id?: ?int}>  $collectionRecords
     * @param  ?array{
     *     delivery_key: string,
     *     delivery_version: int,
     *     max_shortfall_bdt: string,
     *     requested_by: int,
     *     approved_by: int,
     *     reason: string
     * }  $override
     * @return array{
     *     eligible: bool,
     *     status: string,
     *     used_override: bool,
     *     denominator_basis: string,
     *     order_commercial_value_bdt: string,
     *     already_delivered_value_bdt: string,
     *     candidate_delivery_value_bdt: string,
     *     cumulative_delivery_value_bdt: string,
     *     denominator_bdt: string,
     *     minimum_collection_percent: string,
     *     required_collection_bdt: string,
     *     verified_collection_bdt: string,
     *     reversed_collection_excluded_bdt: string,
     *     uncollected_delivery_exposure_bdt: string,
     *     approved_credit_limit_bdt: string,
     *     collection_shortfall_bdt: string,
     *     credit_excess_bdt: string,
     *     effective_shortfall_bdt: string
     * }
     */
    public static function evaluate(
        array $rule,
        string $alreadyDeliveredValueBdt,
        string $candidateDeliveryValueBdt,
        iterable $collectionRecords,
        string $deliveryKey,
        int $deliveryVersion,
        ?array $override = null,
    ): array {
        if (preg_match(SupplierPaymentDocument::UUID_V4_PATTERN, $deliveryKey) !== 1 || $deliveryVersion < 1) {
            throw new DomainException('Invalid delivery identity for eligibility evaluation.');
        }

        $orderValue = self::normalizeMoney($rule['order_commercial_value_bdt'] ?? null, 'order_commercial_value_bdt', true);
        $minPercent = self::normalizePercent($rule['minimum_collection_percent'] ?? null);
        $basis = $rule['denominator_basis'] ?? '';
        if (! in_array($basis, ['cumulative_delivery_value', 'full_order_value'], true)) {
            throw new DomainException('Invalid delivery eligibility denominator basis.');
        }
        $creditLimit = self::normalizeMoney($rule['approved_credit_limit_bdt'] ?? null, 'approved_credit_limit_bdt', false);

        $alreadyValue = self::normalizeMoney($alreadyDeliveredValueBdt, 'already_delivered_value_bdt', false);
        $candidateValue = self::normalizeMoney($candidateDeliveryValueBdt, 'candidate_delivery_value_bdt', true);

        $cumulativeDecimal = BigDecimal::of($alreadyValue)->plus($candidateValue)->toScale(2);
        if ($cumulativeDecimal->compareTo($orderValue) > 0) {
            throw new DomainException('Cumulative delivery value exceeds approved order commercial value.');
        }

        $verifiedCollection = BigDecimal::of('0.00');
        $reversedExcluded = BigDecimal::of('0.00');
        foreach ($collectionRecords as $record) {
            $amount = self::normalizeMoney($record['amount_bdt'] ?? null, 'collection amount_bdt', true);
            $isReversed = ($record['is_reversed'] ?? false) === true || ($record['reversed_by_entry_id'] ?? null) !== null;
            if ($isReversed) {
                $reversedExcluded = $reversedExcluded->plus($amount);

                continue;
            }
            $verifiedCollection = $verifiedCollection->plus($amount);
        }

        $denominatorStr = $basis === 'full_order_value' ? $orderValue : (string) $cumulativeDecimal;
        $requiredCollection = BigDecimal::of($denominatorStr)
            ->multipliedBy($minPercent)
            ->dividedBy('100', 12, RoundingMode::HalfUp)
            ->toScale(2, RoundingMode::HalfUp);

        $rawShortfall = $requiredCollection->minus($verifiedCollection)->toScale(2);
        $collectionShortfall = $rawShortfall->compareTo('0.00') > 0 ? $rawShortfall : BigDecimal::of('0.00');

        $rawExposure = $cumulativeDecimal->minus($verifiedCollection)->toScale(2);
        $exposure = $rawExposure->compareTo('0.00') > 0 ? $rawExposure : BigDecimal::of('0.00');

        if ($minPercent === '100.00') {
            $creditExcess = BigDecimal::of('0.00');
        } else {
            $rawExcess = $exposure->minus($creditLimit)->toScale(2);
            $creditExcess = $rawExcess->compareTo('0.00') > 0 ? $rawExcess : BigDecimal::of('0.00');
        }

        $effectiveShortfall = $collectionShortfall->compareTo($creditExcess) >= 0 ? $collectionShortfall : $creditExcess;
        $effectiveShortfallStr = (string) $effectiveShortfall->toScale(2);

        $eligible = false;
        $usedOverride = false;
        $status = 'denied_insufficient_collection_or_credit';

        if ($effectiveShortfallStr === '0.00') {
            $eligible = true;
            $status = 'eligible_by_policy';
        } elseif ($override !== null) {
            $requestedBy = $override['requested_by'] ?? 0;
            $approvedBy = $override['approved_by'] ?? 0;
            $reason = $override['reason'] ?? '';
            $maxShortfall = self::normalizeMoney($override['max_shortfall_bdt'] ?? null, 'max_shortfall_bdt', true);

            if (($override['delivery_key'] ?? '') === $deliveryKey
                && ($override['delivery_version'] ?? 0) === $deliveryVersion
                && is_int($requestedBy) && $requestedBy >= 1
                && is_int($approvedBy) && $approvedBy >= 1
                && $requestedBy !== $approvedBy
                && SupplierPaymentDocument::validReturnReason($reason)
                && BigDecimal::of($maxShortfall)->compareTo($effectiveShortfall) >= 0) {
                $eligible = true;
                $usedOverride = true;
                $status = 'eligible_by_override';
            }
        }

        return [
            'eligible' => $eligible,
            'status' => $status,
            'used_override' => $usedOverride,
            'denominator_basis' => $basis,
            'order_commercial_value_bdt' => $orderValue,
            'already_delivered_value_bdt' => $alreadyValue,
            'candidate_delivery_value_bdt' => $candidateValue,
            'cumulative_delivery_value_bdt' => (string) $cumulativeDecimal,
            'denominator_bdt' => $denominatorStr,
            'minimum_collection_percent' => $minPercent,
            'required_collection_bdt' => (string) $requiredCollection,
            'verified_collection_bdt' => (string) $verifiedCollection->toScale(2),
            'reversed_collection_excluded_bdt' => (string) $reversedExcluded->toScale(2),
            'uncollected_delivery_exposure_bdt' => (string) $exposure,
            'approved_credit_limit_bdt' => $creditLimit,
            'collection_shortfall_bdt' => (string) $collectionShortfall,
            'credit_excess_bdt' => (string) $creditExcess,
            'effective_shortfall_bdt' => $effectiveShortfallStr,
        ];
    }

    private static function normalizeMoney(mixed $raw, string $field, bool $mustBePositive): string
    {
        if (! is_string($raw) || preg_match('/\A(0|[1-9][0-9]{0,33})(?:\.([0-9]{1,2}))?\z/', $raw, $parts) !== 1) {
            throw new DomainException("Invalid BDT amount for {$field}.");
        }
        $normalized = $parts[1].'.'.str_pad($parts[2] ?? '', 2, '0');
        if ($mustBePositive && BigDecimal::of($normalized)->compareTo('0.00') <= 0) {
            throw new DomainException("{$field} must be positive.");
        }

        return $normalized;
    }

    private static function normalizePercent(mixed $raw): string
    {
        if (! is_string($raw) || preg_match('/\A(0|[1-9][0-9]{0,2})(?:\.([0-9]{1,2}))?\z/', $raw, $parts) !== 1) {
            throw new DomainException('Invalid minimum collection percentage.');
        }
        $normalized = $parts[1].'.'.str_pad($parts[2] ?? '', 2, '0');
        $decimal = BigDecimal::of($normalized);
        if ($decimal->compareTo('0.00') < 0 || $decimal->compareTo('100.00') > 0) {
            throw new DomainException('Minimum collection percentage must be between 0.00 and 100.00.');
        }

        return $normalized;
    }
}
