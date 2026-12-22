<?php

namespace Tpay\Magento2GraphQl\Model;

use Exception;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\GraphQl\Exception\GraphQlAuthorizationException;
use Magento\Framework\GraphQl\Exception\GraphQlInputException;
use Magento\Payment\Model\InfoInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\Data\OrderPaymentInterface;
use Magento\Sales\Api\OrderPaymentRepositoryInterface;
use Tpay\Magento2\Model\ApiFacade\Transaction\TransactionApiFacade;
use Tpay\Magento2\Service\TpayService;

class PaymentAttempts
{
    public const MAX_ATTEMPTS = 3;
    public const ATTEMPTS_KEY = 'tpay_graphql_payment_attempts';
    public const LEGACY_RETRY_ATTEMPTS_KEY = 'payment_attempts_count';
    private const PAID_STATUSES = ['paid', 'correct', 'success'];
    private const PAYABLE_STATUSES = ['pending'];

    private TpayService $tpayService;
    private TransactionApiFacade $transactionApiFacade;
    private OrderPaymentRepositoryInterface $paymentRepository;
    private SearchCriteriaBuilder $searchCriteriaBuilder;

    public function __construct(
        TpayService $tpayService,
        TransactionApiFacade $transactionApiFacade,
        OrderPaymentRepositoryInterface $paymentRepository,
        SearchCriteriaBuilder $searchCriteriaBuilder
    ) {
        $this->tpayService = $tpayService;
        $this->transactionApiFacade = $transactionApiFacade;
        $this->paymentRepository = $paymentRepository;
        $this->searchCriteriaBuilder = $searchCriteriaBuilder;
    }

    /**
     * @throws GraphQlAuthorizationException when the limit has been reached (nothing is sent to Tpay)
     * @throws GraphQlInputException         when another payment of the order is being registered right now
     */
    public function register(OrderInterface $order): void
    {
        $payment = $this->tpayService->getPayment((string) $order->getIncrementId());

        if (!$payment instanceof InfoInterface || !$payment instanceof OrderPaymentInterface || !$payment->getEntityId()) {
            throw new GraphQlAuthorizationException(__('The current customer isn\'t authorized to pay for this order.'));
        }

        $locked = false;

        try {
            [$freshPayment, $attempts] = $this->tpayService->withOrderLock(
                (string) $order->getIncrementId(),
                function () use ($payment, &$locked): array {
                    $locked = true;

                    $freshPayment = $this->loadFreshPayment((int) $payment->getEntityId()) ?? $payment;
                    $additionalInformation = (array) $freshPayment->getAdditionalInformation();
                    $graphqlAttempts = max(0, (int) ($additionalInformation[self::ATTEMPTS_KEY] ?? 0));
                    $webRetryRaw = (int) ($additionalInformation[self::LEGACY_RETRY_ATTEMPTS_KEY] ?? 0);
                    $attempts = max($graphqlAttempts, $webRetryRaw > 1 ? $webRetryRaw - 1 : 0);

                    if ($attempts >= self::MAX_ATTEMPTS) {
                        throw new GraphQlAuthorizationException(__('The limit of payment attempts for this order has been reached.'));
                    }

                    $freshPayment->setAdditionalInformation(self::ATTEMPTS_KEY, (string) ($attempts + 1));
                    $freshPayment->setAdditionalInformation(self::LEGACY_RETRY_ATTEMPTS_KEY, $attempts + 2);
                    $this->paymentRepository->save($freshPayment);

                    return [$freshPayment, $attempts + 1];
                }
            );
        } catch (LocalizedException $e) {
            if ($locked) {
                throw $e;
            }

            throw new GraphQlInputException(__('A payment for this order is being processed, please try again later.'));
        }

        foreach ([$payment, $order->getPayment()] as $instance) {
            if ($instance instanceof InfoInterface && $instance !== $freshPayment) {
                $this->setAttemptsOn($instance, $attempts);
            }
        }
    }

    /** @throws GraphQlInputException when the stored transaction has already been paid or its status cannot be checked */
    public function getReusableTransactionId(OrderInterface $order): ?string
    {
        $payment = $order->getPayment();
        $additionalInformation = $payment ? (array) $payment->getAdditionalInformation() : [];
        $transactionId = $additionalInformation['transaction_id'] ?? null;

        if (!is_string($transactionId) || '' === $transactionId) {
            return null;
        }

        try {
            $transaction = $this->transactionApiFacade->getStatus($transactionId);
        } catch (Exception $e) {
            throw new GraphQlInputException(__('Unable to check the Tpay transaction of this order. Please try again later.'));
        }

        $status = is_array($transaction) && is_scalar($transaction['status'] ?? null) ? strtolower((string) $transaction['status']) : '';

        if (in_array($status, self::PAID_STATUSES, true)) {
            throw new GraphQlInputException(__('This order has already been paid.'));
        }

        if ('' === $status) {
            throw new GraphQlInputException(__('Unable to check the Tpay transaction of this order. Please try again later.'));
        }

        return in_array($status, self::PAYABLE_STATUSES, true) ? $transactionId : null;
    }

    private function setAttemptsOn(InfoInterface $payment, int $attempts): void
    {
        $additionalInformation = $payment instanceof DataObject ? $payment->getData('additional_information') : null;

        if (!is_array($additionalInformation)) {
            $payment->setAdditionalInformation(self::ATTEMPTS_KEY, (string) $attempts);
            $payment->setAdditionalInformation(self::LEGACY_RETRY_ATTEMPTS_KEY, $attempts + 1);

            return;
        }

        $additionalInformation[self::ATTEMPTS_KEY] = (string) $attempts;
        $additionalInformation[self::LEGACY_RETRY_ATTEMPTS_KEY] = $attempts + 1;
        $payment->setAdditionalInformation($additionalInformation);
    }

    /** @return null|InfoInterface|OrderPaymentInterface */
    private function loadFreshPayment(int $paymentId)
    {
        $searchCriteria = $this->searchCriteriaBuilder
            ->addFilter('entity_id', $paymentId)
            ->setPageSize(1)
            ->create();

        $items = $this->paymentRepository->getList($searchCriteria)->getItems();
        $payment = reset($items);

        return $payment instanceof InfoInterface && $payment instanceof OrderPaymentInterface ? $payment : null;
    }
}
