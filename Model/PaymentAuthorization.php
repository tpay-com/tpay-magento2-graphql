<?php

namespace Tpay\Magento2GraphQl\Model;

use Exception;
use Magento\CustomerGraphQl\Model\Customer\GetCustomer;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\GraphQl\Exception\GraphQlAuthorizationException;
use Magento\Framework\GraphQl\Exception\GraphQlInputException;
use Magento\GraphQl\Model\Query\ContextInterface;
use Magento\Quote\Model\MaskedQuoteIdToQuoteIdInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Store\Model\StoreManagerInterface;
use Tpay\Magento2\Api\TpayInterface;
use Tpay\Magento2\Service\TpayService;
use Tpay\Magento2\Service\TpayTokensService;

class PaymentAuthorization
{
    private const PAYABLE_STATES = [
        Order::STATE_NEW,
        Order::STATE_PENDING_PAYMENT,
    ];

    private TpayService $tpayService;
    private TpayTokensService $tokensService;
    private MaskedQuoteIdToQuoteIdInterface $maskedQuoteIdToQuoteId;
    private OrderRepositoryInterface $orderRepository;
    private SearchCriteriaBuilder $searchCriteriaBuilder;
    private StoreManagerInterface $storeManager;
    private GetCustomer $getCustomer;

    public function __construct(
        TpayService $tpayService,
        TpayTokensService $tokensService,
        MaskedQuoteIdToQuoteIdInterface $maskedQuoteIdToQuoteId,
        OrderRepositoryInterface $orderRepository,
        SearchCriteriaBuilder $searchCriteriaBuilder,
        StoreManagerInterface $storeManager,
        GetCustomer $getCustomer
    ) {
        $this->tpayService = $tpayService;
        $this->tokensService = $tokensService;
        $this->maskedQuoteIdToQuoteId = $maskedQuoteIdToQuoteId;
        $this->orderRepository = $orderRepository;
        $this->searchCriteriaBuilder = $searchCriteriaBuilder;
        $this->storeManager = $storeManager;
        $this->getCustomer = $getCustomer;
    }

    /** @param mixed $context GraphQL context; store of the request, StoreManager as fallback */
    public function resolveCurrentStoreId($context = null): int
    {
        if (is_object($context) && method_exists($context, 'getExtensionAttributes')) {
            $extensionAttributes = $context->getExtensionAttributes();
            if (is_object($extensionAttributes) && method_exists($extensionAttributes, 'getStore')) {
                $store = $extensionAttributes->getStore();
                if (is_object($store) && method_exists($store, 'getId')) {
                    return (int) $store->getId();
                }
            }
        }

        return (int) $this->storeManager->getStore()->getId();
    }

    /** @param mixed $context GraphQL context (Magento\GraphQl\Model\Query\ContextInterface) */
    public function getCustomerId($context): ?int
    {
        if (!$context instanceof ContextInterface) {
            return null;
        }

        $extensionAttributes = $context->getExtensionAttributes();

        if (true !== (bool) $extensionAttributes->getIsCustomer() || (int) $context->getUserId() <= 0) {
            return null;
        }

        $customerId = (int) $this->getCustomer->execute($context)->getId();

        return $customerId > 0 ? $customerId : null;
    }

    /**
     * @param array $input mutation input (keys: cart_id, incrementId)
     *
     * @throws GraphQlAuthorizationException
     */
    public function getAuthorizedOrderFromInput(array $input, ?int $customerId): OrderInterface
    {
        return $this->getAuthorizedOrder(
            $this->stringOrNull($input['incrementId'] ?? null),
            $this->stringOrNull($input['cart_id'] ?? null),
            $customerId
        );
    }

    /** @throws GraphQlAuthorizationException */
    public function getAuthorizedOrder(?string $incrementId, ?string $maskedCartId, ?int $customerId): OrderInterface
    {
        if (null === $incrementId && null === $maskedCartId) {
            throw $this->orderDenied();
        }

        $cartVerified = false;

        if (null !== $maskedCartId) {
            $quoteId = $this->resolveQuoteId($maskedCartId);
            $order = null !== $incrementId ? $this->loadOrder($incrementId) : $this->loadOrderByQuoteId($quoteId);

            if ((int) $order->getQuoteId() !== $quoteId) {
                throw $this->orderDenied();
            }

            $cartVerified = true;
        } else {
            $order = $this->loadOrder((string) $incrementId);
        }

        if (!$order->getEntityId() || (null !== $incrementId && (string) $order->getIncrementId() !== $incrementId)) {
            throw $this->orderDenied();
        }

        $orderCustomerId = $this->getOrderCustomerId($order);

        if (null !== $orderCustomerId) {
            if ($orderCustomerId !== $customerId) {
                throw $this->orderDenied();
            }
        } elseif (!$cartVerified) {
            throw $this->orderDenied();
        }

        if ((int) $order->getStoreId() !== (int) $this->storeManager->getStore()->getId()) {
            throw $this->orderDenied();
        }

        $payment = $order->getPayment();

        if (!$payment || TpayInterface::CODE !== $payment->getMethod()) {
            throw $this->orderDenied();
        }

        if (
            !in_array($order->getState(), self::PAYABLE_STATES, true)
            || (float) $order->getTotalPaid() > 0.0
            || ($order instanceof Order && $order->hasInvoices())
        ) {
            throw $this->orderDenied();
        }

        return $order;
    }

    public function getOrderCustomerId(OrderInterface $order): ?int
    {
        $customerId = (int) $order->getCustomerId();

        return $customerId > 0 ? $customerId : null;
    }

    /** @throws GraphQlAuthorizationException */
    public function assertTransactionBelongsToOrder(OrderInterface $order, ?string $transactionId, bool $required = false): void
    {
        if (null === $transactionId || '' === $transactionId) {
            if ($required) {
                throw new GraphQlAuthorizationException(__('The transaction does not belong to this order.'));
            }

            return;
        }

        $payment = $order->getPayment();
        $additionalInformation = $payment ? (array) $payment->getAdditionalInformation() : [];
        $storedTransactionId = $additionalInformation['transaction_id'] ?? null;

        if (!is_string($storedTransactionId) || '' === $storedTransactionId || !hash_equals($storedTransactionId, $transactionId)) {
            throw new GraphQlAuthorizationException(__('The transaction does not belong to this order.'));
        }
    }

    /** @throws GraphQlInputException */
    public function assertPlnOrder(OrderInterface $order): void
    {
        if ('PLN' !== $order->getBaseCurrencyCode() || 'PLN' !== $order->getOrderCurrencyCode()) {
            throw new GraphQlInputException(__('Tpay card payments are available only for orders in PLN.'));
        }
    }

    /** @throws GraphQlInputException */
    public function assertTermsAccepted(OrderInterface $order): void
    {
        $payment = $order->getPayment();
        $additionalInformation = $payment ? (array) $payment->getAdditionalInformation() : [];

        if (true !== ($additionalInformation[TpayInterface::TERMS_ACCEPT] ?? null)) {
            throw new GraphQlInputException(__('Tpay terms of service not accepted'));
        }
    }

    public function getOwnedToken(int $customerId, string $tokenId, bool $crcRequired): ?array
    {
        if ($customerId <= 0 || '' === $tokenId || !ctype_digit($tokenId)) {
            return null;
        }

        $token = $this->tokensService->getTokenById((int) $tokenId, (string) $customerId, $crcRequired);

        if (empty($token) || empty($token['cli_auth']) || (string) ($token['cli_id'] ?? '') !== (string) $customerId) {
            return null;
        }

        return [
            'tokenId' => (int) $token['id'],
            'token' => $token['cli_auth'],
            'cli_auth' => $token['cli_auth'],
            'cardShortCode' => $token['short_code'] ?? null,
            'vendor' => $token['vendor'] ?? null,
            'crc' => $token['crc'] ?? null,
        ];
    }

    public function stringOrNull($value): ?string
    {
        if (!is_scalar($value)) {
            return null;
        }

        $value = (string) $value;

        return '' === $value ? null : $value;
    }

    private function resolveQuoteId(string $maskedCartId): int
    {
        try {
            $quoteId = (int) $this->maskedQuoteIdToQuoteId->execute($maskedCartId);
        } catch (Exception $e) {
            throw $this->orderDenied();
        }

        if ($quoteId <= 0) {
            throw $this->orderDenied();
        }

        return $quoteId;
    }

    private function loadOrder(string $incrementId): OrderInterface
    {
        try {
            return $this->tpayService->getOrderById($incrementId);
        } catch (Exception $e) {
            throw $this->orderDenied();
        }
    }

    private function loadOrderByQuoteId(int $quoteId): OrderInterface
    {
        try {
            $searchCriteria = $this->searchCriteriaBuilder->addFilter('quote_id', $quoteId)->create();
            $orders = array_values($this->orderRepository->getList($searchCriteria)->getItems());
        } catch (Exception $e) {
            throw $this->orderDenied();
        }

        if (1 !== count($orders)) {
            throw $this->orderDenied();
        }

        return $orders[0];
    }

    private function orderDenied(): GraphQlAuthorizationException
    {
        return new GraphQlAuthorizationException(__('The current customer isn\'t authorized to pay for this order.'));
    }
}
