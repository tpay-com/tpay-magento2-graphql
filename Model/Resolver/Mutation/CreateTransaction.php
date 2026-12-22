<?php

namespace Tpay\Magento2GraphQl\Model\Resolver\Mutation;

use Exception;
use Magento\Checkout\Model\Session;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Exception\GraphQlInputException;
use Magento\Framework\GraphQl\Query\ResolverInterface;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;
use Tpay\Magento2\Api\TpayConfigInterface;
use Tpay\Magento2\Api\TpayInterface;
use Tpay\Magento2\Model\ApiFacade\Transaction\TransactionApiFacade;
use Tpay\Magento2\Service\TpayService;
use Tpay\Magento2\Validator\OrderPaymentState;

class CreateTransaction implements ResolverInterface
{
    private TransactionApiFacade $transactionApiFacade;
    private TpayInterface $tpay;
    private TpayConfigInterface $tpayConfig;
    private Session $checkoutSession;
    private OrderRepositoryInterface $orderRepository;
    private TpayService $tpayService;
    private StoreManagerInterface $storeManager;
    private LoggerInterface $logger;
    private OrderPaymentState $orderPaymentState;

    public function __construct(
        TpayInterface $tpay,
        TransactionApiFacade $transactionApiFacade,
        TpayConfigInterface $tpayConfig,
        Session $checkoutSession,
        OrderRepositoryInterface $orderRepository,
        TpayService $tpayService,
        StoreManagerInterface $storeManager,
        LoggerInterface $logger,
        OrderPaymentState $orderPaymentState
    ) {
        $this->transactionApiFacade = $transactionApiFacade;
        $this->tpay = $tpay;
        $this->tpayConfig = $tpayConfig;
        $this->checkoutSession = $checkoutSession;
        $this->orderRepository = $orderRepository;
        $this->tpayService = $tpayService;
        $this->storeManager = $storeManager;
        $this->logger = $logger;
        $this->orderPaymentState = $orderPaymentState;
    }

    public function resolve(Field $field, $context, ResolveInfo $info, ?array $value = null, ?array $args = null): ?array
    {
        if (false === $this->tpayConfig->isTpayActive()) {
            return null;
        }

        if (!isset($value['order_number'])) {
            return null;
        }

        $orderId = $this->checkoutSession->getLastOrderId();

        if (!$orderId) {
            return null;
        }

        $lockRequested = false;
        $locked = false;

        try {
            $order = $this->orderRepository->get($orderId);

            if ((string) $order->getIncrementId() !== (string) $value['order_number']) {
                return null;
            }

            if (null === $order->getPayment() || TpayInterface::CODE !== $order->getPayment()->getMethod()) {
                return null;
            }

            $incrementId = (string) $order->getIncrementId();
            $lockRequested = true;

            return $this->tpayService->withOrderLock($incrementId, function (?Order $freshOrder) use ($incrementId, &$locked): ?array {
                $locked = true;

                return $this->createUnderOrderLock($freshOrder, $incrementId);
            });
        } catch (GraphQlInputException $e) {
            throw $e;
        } catch (Exception $e) {
            if ($lockRequested && !$locked && $e instanceof LocalizedException) {
                throw new GraphQlInputException(__('A payment for this order is being processed, please try again later.'));
            }

            $this->logger->error('Tpay GraphQL: unable to create transaction for order entity '.$orderId, ['exception' => $e]);

            throw new GraphQlInputException(__('Unable to create Tpay transaction. Please try again later.'));
        }
    }

    /**
     * @param null|Order $freshOrder the order read again under the lock
     *
     * @return null|array{transaction: ?string, redirectUrl: ?string}
     */
    private function createUnderOrderLock(?Order $freshOrder, string $incrementId): ?array
    {
        $payment = null === $freshOrder ? null : $freshOrder->getPayment();

        if (null === $payment || TpayInterface::CODE !== $payment->getMethod()) {
            return null;
        }

        $additionalInformation = (array) $payment->getAdditionalInformation();

        $storedTransactionId = $additionalInformation['transaction_id'] ?? null;

        if (is_string($storedTransactionId) && '' !== $storedTransactionId) {
            $storedUrl = $additionalInformation['transaction_url'] ?? null;

            return ['transaction' => $storedTransactionId, 'redirectUrl' => is_string($storedUrl) && '' !== $storedUrl ? $storedUrl : null];
        }

        if (!$this->orderPaymentState->canStartPayment($freshOrder)) {
            return ['transaction' => null, 'redirectUrl' => null];
        }

        if (true !== ($additionalInformation['accept_tos'] ?? null)) {
            throw new GraphQlInputException(__('Tpay terms of service not accepted'));
        }
        if (
            'PLN' !== $freshOrder->getBaseCurrencyCode()
            || 'PLN' !== $freshOrder->getOrderCurrencyCode()
            || 'PLN' !== $this->storeManager->getStore()->getCurrentCurrencyCode()
        ) {
            return ['transaction' => null, 'redirectUrl' => null];
        }

        $transaction = $this->prepareTransaction($incrementId, ['additional_information' => $additionalInformation]);
        $transactionId = $transaction['transactionId'] ?? null;
        $transactionUrl = (string) ($transaction['transactionPaymentUrl'] ?? $transaction['url'] ?? '');

        if (true === $this->tpayConfig->redirectToChannel()) {
            $transactionUrl = str_replace('gtitle', 'title', $transactionUrl);
        }

        $this->tpayService->addCommentToHistory($incrementId, 'Transaction title '.($transaction['title'] ?? ''));
        $this->tpayService->addCommentToHistory($incrementId, 'Transaction link '.$transactionUrl);

        $values = ['transaction_url' => $transactionUrl];
        if (is_string($transactionId) && '' !== $transactionId) {
            $values['transaction_id'] = $transactionId;
        }

        if (!$this->tpayService->savePaymentAdditionalInformation($incrementId, $values)) {
            $this->logger->error('Tpay GraphQL: transaction created but not stored, order '.$incrementId, ['transactionId' => $transactionId]);
        }

        return ['transaction' => $transactionId, 'redirectUrl' => $transaction['transactionPaymentUrl'] ?? null];
    }

    private function prepareTransaction($orderId, array $additionalPaymentInformation): array
    {
        $data = $this->tpay->getTpayFormData($orderId);

        $data['group'] = (int) ($additionalPaymentInformation['additional_information']['group'] ?? null);
        $data['channel'] = (int) ($additionalPaymentInformation['additional_information']['channel'] ?? null);

        if ($this->tpayConfig->redirectToChannel()) {
            $data['direct'] = 1;
        }

        $data = $this->transactionApiFacade->originApiFieldCorrect($data);
        $data = $this->transactionApiFacade->translateGroupToChannel($data, $this->tpayConfig->redirectToChannel());

        if (isset($data['channel']) && $data['channel']) {
            return $this->transactionApiFacade->createWithInstantRedirection($data);
        }

        return $this->transactionApiFacade->createTransaction($data);
    }
}
