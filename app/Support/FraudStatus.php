<?php

namespace App\Support;

use App\Models\Payment;

/**
 * "Fraud status" of an order, from the risk Stripe Radar gave its payment.
 * Same limits as the "High Risk" order list.
 */
class FraudStatus
{
    /** @return array{fraudStatus: string, fraudStatusLabel: string, isHighRisk: bool} */
    public static function for(?Payment $payment): array
    {
        $level = strtolower((string) $payment?->risk_level);
        $score = $payment?->risk_score;

        $code = match (true) {
            $level === 'highest' || (is_numeric($score) && (int) $score >= 75) => 'high_risk',
            $level === 'elevated' || (is_numeric($score) && (int) $score >= 70) => 'suspicious',
            // "normal" without a score is only the fallback saved when Stripe
            // returned no risk data.
            is_numeric($score) => 'approved',
            default => 'not_checked',
        };

        return [
            'fraudStatus'      => $code,
            'fraudStatusLabel' => ['high_risk' => 'High risk', 'suspicious' => 'Suspicious', 'approved' => 'Approved', 'not_checked' => 'Not checked'][$code],
            'isHighRisk'       => in_array($code, ['high_risk', 'suspicious'], true),
        ];
    }
}
