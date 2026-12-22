<?php

namespace Tpay\Magento2GraphQl\Model;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\GraphQl\Exception\GraphQlInputException;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Model\Order;
use Tpay\Magento2\Service\TpayService;
use Tpay\Magento2\Validator\OrderPaymentState;

class OrderPaymentLock
{
    private TpayService $tpayService;
    private OrderPaymentState $orderPaymentState;

    public function __construct(TpayService $tpayService, OrderPaymentState $orderPaymentState)
    {
        $this->tpayService = $tpayService;
        $this->orderPaymentState = $orderPaymentState;
    }

    /**
     * @template T
     *
     * @param callable(Order): T $callback receives the order read again under the lock, only while it can still be paid
     *
     * @throws GraphQlInputException when the order has been paid or cancelled meanwhile, or the lock is not acquired in time
     *
     * @return T
     */
    public function run(string $incrementId, callable $callback)
    {
        $locked = false;

        try {
            return $this->tpayService->withOrderLock($incrementId, function (?Order $freshOrder) use ($callback, &$locked) {
                $locked = true;

                if (null === $freshOrder || null === $freshOrder->getPayment() || !$this->orderPaymentState->canStartPayment($freshOrder)) {
                    if (null !== $freshOrder && $this->orderPaymentState->isPaid($freshOrder)) {
                        throw new GraphQlInputException(__('This order has already been paid.'));
                    }

                    throw new GraphQlInputException(__('This order cannot be paid.'));
                }

                return $callback($freshOrder);
            });
        } catch (LocalizedException $e) {
            if ($locked) {
                throw $e;
            }

            throw new GraphQlInputException(__('A payment for this order is being processed, please try again later.'));
        }
    }

    public function savePayment(Order $freshOrder, OrderInterface $requestOrder): void
    {
        $freshPayment = $freshOrder->getPayment();
        $this->tpayService->saveOrderPayment($freshPayment);
        $additionalInformation = (array) $freshPayment->getAdditionalInformation();

        foreach ([$this->tpayService->getPayment((string) $freshOrder->getIncrementId()), $requestOrder->getPayment()] as $requestPayment) {
            if (null !== $requestPayment && $requestPayment !== $freshPayment) {
                $requestPayment->setAdditionalInformation($additionalInformation);
            }
        }
    }
}
