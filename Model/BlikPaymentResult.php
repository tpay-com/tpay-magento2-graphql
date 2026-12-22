<?php

namespace Tpay\Magento2GraphQl\Model;

class BlikPaymentResult
{
    private const ACCEPTED_STATUSES = ['pending', 'correct'];

    /** @param mixed $response OpenAPI response of transactions()->createInstantPaymentByTransactionId() */
    public static function isAcceptedOpenApi($response): bool
    {
        if (!is_array($response) || 'success' !== ($response['result'] ?? null) || !empty($response['errors'])) {
            return false;
        }

        $payments = $response['payments'] ?? null;

        if (!is_array($payments) || !empty($payments['errors'])) {
            return false;
        }

        if (!empty($payments['alternatives'])) {
            return false;
        }

        $status = $payments['status'] ?? null;

        return is_string($status) && in_array(strtolower($status), self::ACCEPTED_STATUSES, true);
    }

    /** @param mixed $response OriginAPI response of the BLIK payment */
    public static function isAcceptedOriginApi($response): bool
    {
        return is_array($response) && isset($response['result']) && 1 === (int) $response['result'];
    }
}
