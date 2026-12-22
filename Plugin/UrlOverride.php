<?php

namespace Tpay\Magento2GraphQl\Plugin;

use Exception;
use Tpay\Magento2\Model\TpayPayment;
use Tpay\Magento2\Provider\ConfigurationProvider;
use Tpay\Magento2\Service\TpayService;

class UrlOverride
{
    private ConfigurationProvider $tpayConfig;
    private TpayService $tpayService;

    public function __construct(ConfigurationProvider $tpayConfig, TpayService $tpayService)
    {
        $this->tpayConfig = $tpayConfig;
        $this->tpayService = $tpayService;
    }

    public function afterGetTpayFormData(TpayPayment $subject, $result, ?string $orderId = null)
    {
        if (!is_array($result)) {
            return $result;
        }

        $storeId = $this->resolveOrderStoreId($subject, $orderId);

        $successUrl = $this->tpayConfig->getConfigData('graphql_url_override/success_url', $storeId);
        $errorUrl = $this->tpayConfig->getConfigData('graphql_url_override/error_url', $storeId);
        $notificationUrl = $this->tpayConfig->getConfigData('graphql_url_override/notification_url', $storeId);

        if (!empty($successUrl)) {
            $result['return_url'] = $successUrl;
        }

        if (!empty($errorUrl)) {
            $result['return_error_url'] = $errorUrl;
        }

        if (!empty($notificationUrl)) {
            $result['result_url'] = $notificationUrl;
        }

        return $result;
    }

    /** @return null|int|string */
    private function resolveOrderStoreId(TpayPayment $subject, ?string $orderId)
    {
        if (null !== $orderId && '' !== $orderId) {
            try {
                $orderStoreId = (int) $this->tpayService->getOrderById($orderId)->getStoreId();

                if ($orderStoreId > 0) {
                    return $orderStoreId;
                }
            } catch (Exception $e) {
                return $subject->getStore();
            }
        }

        return $subject->getStore();
    }
}
