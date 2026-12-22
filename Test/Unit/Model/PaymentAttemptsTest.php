<?php

namespace Tpay\Magento2GraphQl\Test\Unit\Model;

use Magento\Framework\Api\SearchCriteria;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\GraphQl\Exception\GraphQlAuthorizationException;
use Magento\Framework\GraphQl\Exception\GraphQlInputException;
use Magento\Sales\Api\Data\OrderPaymentSearchResultInterface;
use Magento\Sales\Api\OrderPaymentRepositoryInterface;
use Magento\Sales\Model\Order\Payment;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tpay\Magento2\Model\ApiFacade\Transaction\TransactionApiFacade;
use Tpay\Magento2\Service\TpayService;
use Tpay\Magento2GraphQl\Model\PaymentAttempts;
use Tpay\Magento2GraphQl\Test\Unit\Fixtures\OrderFixtureTrait;

class PaymentAttemptsTest extends TestCase
{
    use OrderFixtureTrait;

    /** @var list<string> */
    private array $calls = [];

    private bool $lockAcquired = true;

    public function testCounterIsReadAndWrittenUnderTheOrderLock(): void
    {
        $stale = [PaymentAttempts::ATTEMPTS_KEY => '0'];
        $fresh = [PaymentAttempts::ATTEMPTS_KEY => '2'];
        $stalePayment = $this->createPayment($stale);
        $order = $this->createOrder($stalePayment);

        $this->createAttempts($stalePayment, $this->createPayment($fresh))->register($order);

        self::assertSame('3', $fresh[PaymentAttempts::ATTEMPTS_KEY]);
        self::assertSame('3', $stale[PaymentAttempts::ATTEMPTS_KEY], 'instance of the request not synced - a later save would reset the counter');
        self::assertSame(4, $fresh[PaymentAttempts::LEGACY_RETRY_ATTEMPTS_KEY]);
        self::assertSame(4, $stale[PaymentAttempts::LEGACY_RETRY_ATTEMPTS_KEY]);
        self::assertSame(['lock 000000100', 'save', 'unlock 000000100'], $this->calls);
    }

    public function testSyncKeepsAdditionalInformationChangedThroughPaymentData(): void
    {
        $requestPayment = $this->createRealPayment(['card_id' => false, 'card_save' => false, 'transaction_id' => 'ta_abc']);
        $order = $this->createOrder($requestPayment);

        self::assertFalse($requestPayment->getAdditionalInformation('card_id'));

        $paymentData = $requestPayment->getData();
        $paymentData['additional_information']['card_id'] = 14;
        $paymentData['additional_information']['card_save'] = true;
        unset($paymentData['additional_information']['transaction_id']);
        $requestPayment->setData($paymentData);

        $fresh = [];
        $this->createAttempts($requestPayment, $this->createPayment($fresh))->register($order);

        $expected = ['card_id' => 14, 'card_save' => true, PaymentAttempts::ATTEMPTS_KEY => '1', PaymentAttempts::LEGACY_RETRY_ATTEMPTS_KEY => 2];
        self::assertSame($expected, $requestPayment->getData('additional_information'), 'additional_information reverted to the copy read before the change');
        self::assertSame($expected, $requestPayment->getAdditionalInformation());
    }

    public function testLimitReachedByParallelRequestsIsEnforced(): void
    {
        $stale = [];
        $fresh = [PaymentAttempts::ATTEMPTS_KEY => (string) PaymentAttempts::MAX_ATTEMPTS];
        $stalePayment = $this->createPayment($stale);

        try {
            $this->createAttempts($stalePayment, $this->createPayment($fresh))->register($this->createOrder($stalePayment));
            self::fail('Limit not enforced');
        } catch (GraphQlAuthorizationException $e) {
            self::assertSame(['lock 000000100', 'unlock 000000100'], $this->calls, 'limit error not replaced with "being processed"');
        }
    }

    /** @dataProvider webRetryAttemptsProvider */
    public function testWebRetryAttemptsCountTowardsTheLimit(int $webRetryCount, ?string $expected): void
    {
        $fresh = [PaymentAttempts::ATTEMPTS_KEY => '1', PaymentAttempts::LEGACY_RETRY_ATTEMPTS_KEY => $webRetryCount];
        $stale = [];
        $stalePayment = $this->createPayment($stale);

        if (null === $expected) {
            $this->expectException(GraphQlAuthorizationException::class);
        }

        $this->createAttempts($stalePayment, $this->createPayment($fresh))->register($this->createOrder($stalePayment));

        self::assertSame($expected, $fresh[PaymentAttempts::ATTEMPTS_KEY]);
        self::assertSame((int) $expected + 1, $fresh[PaymentAttempts::LEGACY_RETRY_ATTEMPTS_KEY]);
    }

    public static function webRetryAttemptsProvider(): iterable
    {
        yield 'no web retry' => [1, '2'];
        yield 'one web retry' => [2, '2'];
        yield 'two web retries' => [3, '3'];
        yield 'web retry limit used up' => [4, null];
    }

    public function testBusyOrderIsNotPaid(): void
    {
        $this->lockAcquired = false;
        $info = [];
        $payment = $this->createPayment($info);

        $this->expectException(GraphQlInputException::class);

        try {
            $this->createAttempts($payment, $payment)->register($this->createOrder($payment));
        } finally {
            self::assertSame(['lock 000000100'], $this->calls);
        }
    }

    public function testCounterUsesTheOrderLockOfTheBaseModule(): void
    {
        $info = ['transaction_id' => 'ta_abc'];
        $payment = $this->createPayment($info);

        $this->createAttempts($payment, $payment)->register($this->createOrder($payment));

        self::assertSame(['lock 000000100', 'save', 'unlock 000000100'], $this->calls);
        self::assertSame(['transaction_id' => 'ta_abc', PaymentAttempts::ATTEMPTS_KEY => '1', PaymentAttempts::LEGACY_RETRY_ATTEMPTS_KEY => 2], $info);
    }

    public function testStoredTransactionStatusErrorFailsClosed(): void
    {
        $info = ['transaction_id' => 'ta_abc'];
        $payment = $this->createPayment($info);
        $api = $this->createMock(TransactionApiFacade::class);
        $api->method('getStatus')->willThrowException(new RuntimeException('timeout'));

        $this->expectException(GraphQlInputException::class);

        $this->createAttempts($payment, $payment, $api)->getReusableTransactionId($this->createOrder($payment));
    }

    /** @dataProvider statusProvider */
    public function testStoredTransactionByStatus($response, ?string $expected, bool $exception = false): void
    {
        $info = ['transaction_id' => 'ta_abc'];
        $payment = $this->createPayment($info);
        $api = $this->createMock(TransactionApiFacade::class);
        $api->method('getStatus')->willReturn($response);

        if ($exception) {
            $this->expectException(GraphQlInputException::class);
        }

        self::assertSame($expected, $this->createAttempts($payment, $payment, $api)->getReusableTransactionId($this->createOrder($payment)));
    }

    public static function statusProvider(): iterable
    {
        yield 'pending' => [['status' => 'pending'], 'ta_abc'];
        yield 'expired: new transaction' => [['status' => 'expired'], null];
        yield 'paid' => [['status' => 'correct'], null, true];
        yield 'no status (error response)' => [['result' => 'failed'], null, true];
    }

    private function createRealPayment(array $additionalInformation): Payment
    {
        $payment = $this->getMockBuilder(Payment::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getEntityId'])
            ->getMock();
        $payment->method('getEntityId')->willReturn(50);
        $payment->setData('additional_information', $additionalInformation);

        return $payment;
    }

    private function createAttempts(Payment $requestPayment, Payment $freshPayment, ?TransactionApiFacade $api = null): PaymentAttempts
    {
        $tpayService = $this->createMock(TpayService::class);
        $tpayService->method('getPayment')->willReturn($requestPayment);
        $tpayService->expects(self::never())->method('saveOrderPayment');
        $tpayService->method('withOrderLock')->willReturnCallback(function (string $orderId, callable $callback) {
            $this->calls[] = 'lock '.$orderId;

            if (!$this->lockAcquired) {
                throw new LocalizedException(__('Order %1 is being processed, please try again later.', 100));
            }

            try {
                return $callback(null);
            } finally {
                $this->calls[] = 'unlock '.$orderId;
            }
        });

        $searchResult = $this->createMock(OrderPaymentSearchResultInterface::class);
        $searchResult->method('getItems')->willReturn([$freshPayment]);
        $repository = $this->createMock(OrderPaymentRepositoryInterface::class);
        $repository->method('getList')->willReturn($searchResult);
        $repository->method('save')->willReturnCallback(function ($payment) use ($freshPayment) {
            self::assertSame($freshPayment, $payment);
            $this->calls[] = 'save';

            return $payment;
        });

        $builder = $this->createMock(SearchCriteriaBuilder::class);
        $builder->method('addFilter')->willReturnSelf();
        $builder->method('setPageSize')->willReturnSelf();
        $builder->method('create')->willReturn($this->createMock(SearchCriteria::class));

        return new PaymentAttempts($tpayService, $api ?? $this->createMock(TransactionApiFacade::class), $repository, $builder);
    }
}
