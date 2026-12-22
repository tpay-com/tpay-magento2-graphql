<?php

namespace Tpay\Magento2GraphQl\Model\Resolver\Mutation;

use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Exception\GraphQlAuthorizationException;
use Magento\Framework\GraphQl\Exception\GraphQlInputException;
use Magento\Framework\GraphQl\Query\ResolverInterface;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Model\Order;
use Throwable;
use Tpay\Magento2\Api\TpayInterface;
use Tpay\Magento2\Model\ApiFacade\CardTransaction\CardApiFacade;
use Tpay\Magento2\Service\CardDataStore;
use Tpay\Magento2\Service\TpayService;
use Tpay\Magento2GraphQl\Model\OrderPaymentLock;
use Tpay\Magento2GraphQl\Model\PaymentAttempts;
use Tpay\Magento2GraphQl\Model\PaymentAuthorization;

class CardPayment implements ResolverInterface
{
    public const SUPPORTED_VENDORS = [
        'visa',
        'jcb',
        'dinersclub',
        'maestro',
        'amex',
        'mastercard',
    ];

    private CardApiFacade $cardApiFacade;
    private TpayService $tpayService;
    private PaymentAuthorization $paymentAuthorization;
    private PaymentAttempts $paymentAttempts;
    private CardDataStore $cardDataStore;
    private OrderPaymentLock $orderPaymentLock;

    public function __construct(
        CardApiFacade $cardApiFacade,
        TpayService $tpayService,
        PaymentAuthorization $paymentAuthorization,
        PaymentAttempts $paymentAttempts,
        CardDataStore $cardDataStore,
        OrderPaymentLock $orderPaymentLock
    ) {
        $this->cardApiFacade = $cardApiFacade;
        $this->tpayService = $tpayService;
        $this->paymentAuthorization = $paymentAuthorization;
        $this->paymentAttempts = $paymentAttempts;
        $this->cardDataStore = $cardDataStore;
        $this->orderPaymentLock = $orderPaymentLock;
    }

    public function resolve(Field $field, $context, ResolveInfo $info, ?array $value = null, ?array $args = null)
    {
        $args = $args['input'] ?? [];
        $transactionId = $this->paymentAuthorization->stringOrNull($args['transactionId'] ?? null);
        $storeCard = true === ($args['storeCard'] ?? false);
        $customerId = $this->paymentAuthorization->getCustomerId($context);

        if ($storeCard && null === $customerId) {
            throw new GraphQlAuthorizationException(__('The current customer isn\'t authorized. Try again with authorization token'));
        }

        $order = $this->paymentAuthorization->getAuthorizedOrderFromInput($args, $customerId);
        $orderId = (string) $order->getIncrementId();

        if ($storeCard && null === $this->paymentAuthorization->getOrderCustomerId($order)) {
            throw new GraphQlAuthorizationException(__('The current customer isn\'t authorized. Try again with authorization token'));
        }

        $this->paymentAuthorization->assertTransactionBelongsToOrder($order, $transactionId);
        $this->paymentAuthorization->assertTermsAccepted($order);

        if ($this->cardApiFacade->isOpenApiUse()) {
            $this->paymentAuthorization->assertPlnOrder($order);
        }

        $cardData = $this->validateCardData($args['cardData'] ?? null);

        $cardDetails = $storeCard ? $this->validateCardDetails($args) : [];

        return $this->orderPaymentLock->run($orderId, function (Order $freshOrder) use ($order, $orderId, $transactionId, $storeCard, $cardDetails, $cardData): array {
            $this->paymentAuthorization->assertTransactionBelongsToOrder($freshOrder, $transactionId);

            if (null === $transactionId && $this->cardApiFacade->isOpenApiUse()) {
                $transactionId = $this->paymentAttempts->getReusableTransactionId($freshOrder);
            }

            $this->updateAdditionalData($freshOrder, $order, $storeCard, $cardDetails);

            $this->paymentAttempts->register($order);

            $this->cardDataStore->put($orderId, $cardData);

            try {
                if ($transactionId) {
                    $paymentData = $this->tpayService->getPayment($orderId)->getData();

                    return $this->buildPayOutput($orderId, $transactionId, $this->cardApiFacade->payTransaction($orderId, $paymentData['additional_information'], $transactionId));
                }

                return $this->buildPayOutput($orderId, null, $this->cardApiFacade->makeCardTransaction($orderId));
            } finally {
                $this->cardDataStore->take($orderId);
            }
        });
    }

    /**
     * @throws GraphQlInputException
     */
    private function validateCardData($cardData): string
    {
        if (!is_string($cardData) || 1 !== preg_match('/^[A-Za-z0-9+\/]+={0,2}$/D', $cardData) || false === base64_decode($cardData, true)) {
            throw new GraphQlInputException(__('Invalid card data.'));
        }

        return $cardData;
    }

    /**
     * @throws GraphQlInputException
     *
     * @return array{short_code: string, card_vendor: string}
     */
    private function validateCardDetails(array $args): array
    {
        $shortCode = $args['shortCode'] ?? null;

        if (!is_string($shortCode) || 1 !== preg_match('/^\d{4}$/D', $shortCode)) {
            throw new GraphQlInputException(__('Invalid card short code, expected last 4 digits of the card number.'));
        }

        $vendor = $args['cardVendor'] ?? null;

        return [
            TpayInterface::SHORT_CODE => '****'.$shortCode,
            TpayInterface::CARD_VENDOR => is_string($vendor) && in_array($vendor, self::SUPPORTED_VENDORS, true) ? $vendor : 'undefined',
        ];
    }

    private function updateAdditionalData(Order $freshOrder, OrderInterface $requestOrder, bool $storeCard, array $cardDetails): void
    {
        $payment = $freshOrder->getPayment();
        $additionalInformation = (array) $payment->getAdditionalInformation();
        $additionalInformation[TpayInterface::CARD_SAVE] = $storeCard;

        unset($additionalInformation[TpayInterface::CARDDATA]);

        unset($additionalInformation[TpayInterface::CARD_ID]);

        unset($additionalInformation[TpayInterface::SHORT_CODE], $additionalInformation[TpayInterface::CARD_VENDOR]);

        foreach ($cardDetails as $key => $detail) {
            $additionalInformation[$key] = $detail;
        }

        $payment->setAdditionalInformation($additionalInformation);
        $this->orderPaymentLock->savePayment($freshOrder, $requestOrder);
    }

    private function buildPayOutput(string $orderId, ?string $transactionId, string $redirectUrl): array
    {
        if (null === $transactionId || '' === $transactionId) {
            $transactionId = $this->getStoredTransactionId($orderId);
        }

        return [
            'transaction' => $transactionId,
            'result' => $this->resolveCardOutcome($redirectUrl),
            'redirectUrl' => $redirectUrl,
        ];
    }

    private function getStoredTransactionId(string $orderId): ?string
    {
        try {
            $payment = $this->tpayService->getPayment($orderId);
        } catch (Throwable $e) {
            return null;
        }

        $info = (array) $payment->getAdditionalInformation();
        $storedTx = $info['transaction_id'] ?? $info['transaction_title'] ?? null;

        if (!is_string($storedTx) || '' === $storedTx) {
            $storedTx = $payment->getLastTransId();
        }

        return is_string($storedTx) && '' !== $storedTx ? $storedTx : null;
    }

    private function resolveCardOutcome(string $redirectUrl): string
    {
        if ('magento2basic/tpay/success' === $redirectUrl || 'success' === $redirectUrl) {
            return 'success';
        }

        if ('' === $redirectUrl || 'magento2basic/tpay/error' === $redirectUrl || 'error' === $redirectUrl) {
            return 'error';
        }

        return 'redirect';
    }
}
