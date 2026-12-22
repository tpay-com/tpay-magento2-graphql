<?php

namespace Tpay\Magento2GraphQl\Test\Unit\Resolver\Mutation;

use Magento\Checkout\Model\Session;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Exception\GraphQlInputException;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Tpay\Magento2\Api\TpayConfigInterface;
use Tpay\Magento2\Api\TpayInterface;
use Tpay\Magento2\Model\ApiFacade\Transaction\TransactionApiFacade;
use Tpay\Magento2\Notification\Validator\PaymentMethod;
use Tpay\Magento2\Service\TpayService;
use Tpay\Magento2\Validator\OrderPaymentState;
use Tpay\Magento2GraphQl\Model\Resolver\Mutation\CreateTransaction;
use Tpay\Magento2GraphQl\Test\Unit\Fixtures\OrderFixtureTrait;

class CreateTransactionTest extends TestCase
{
    use OrderFixtureTrait;

    private const NEW_TRANSACTION = [
        'result' => 'success',
        'transactionId' => 'ta_new',
        'title' => 'TR-NEW',
        'transactionPaymentUrl' => 'https://secure.tpay.com/?gtitle=TR-NEW',
    ];

    /** @var list<string> */
    private array $calls = [];

    private array $staleInfo = ['accept_tos' => true];
    private array $freshInfo = ['accept_tos' => true];
    private bool $lockAcquired = true;

    /** @var list<array{0: string, 1: array}> savePaymentAdditionalInformation() calls */
    private array $stored = [];

    public function testTransactionOfTheOrderIsReturnedAgain(): void
    {
        $this->staleInfo = $this->freshInfo = ['accept_tos' => true, 'transaction_id' => 'ta_abc', 'transaction_url' => 'https://secure.tpay.com/?title=TR-1'];

        self::assertSame(['transaction' => 'ta_abc', 'redirectUrl' => 'https://secure.tpay.com/?title=TR-1'], $this->resolve());
        self::assertSame(['lock', 'unlock'], $this->calls);
        self::assertSame('ta_abc', $this->freshInfo['transaction_id']);
    }

    public function testTransactionStoredMeanwhileIsReturnedNotReplaced(): void
    {
        $this->freshInfo += ['transaction_id' => 'ta_fresh', 'transaction_url' => 'https://secure.tpay.com/?title=TR-F'];

        self::assertSame(['transaction' => 'ta_fresh', 'redirectUrl' => 'https://secure.tpay.com/?title=TR-F'], $this->resolve());
        self::assertSame(['lock', 'unlock'], $this->calls, 'second transaction created');
        self::assertSame([], $this->stored);
    }

    public function testNewTransactionStoresOnlyItsKeysUnderTheLock(): void
    {
        $result = $this->resolve();

        self::assertSame(['transaction' => 'ta_new', 'redirectUrl' => 'https://secure.tpay.com/?gtitle=TR-NEW'], $result);
        self::assertSame(['lock', 'createTransaction', 'savePaymentAdditionalInformation', 'unlock'], $this->calls);
        self::assertSame([['000000100', ['transaction_url' => 'https://secure.tpay.com/?gtitle=TR-NEW', 'transaction_id' => 'ta_new']]], $this->stored);
    }

    /** @dataProvider provideOrdersNotPayable */
    public function testNoTransactionForOrderPaidOrCancelledMeanwhile(array $freshOrderData): void
    {
        self::assertSame(['transaction' => null, 'redirectUrl' => null], $this->resolve($freshOrderData));
        self::assertSame(['lock', 'unlock'], $this->calls);
    }

    public static function provideOrdersNotPayable(): iterable
    {
        yield 'paid' => [['state' => Order::STATE_PROCESSING, 'total_paid' => 60.0, 'can_invoice' => false]];
        yield 'cancelled' => [['state' => Order::STATE_CANCELED, 'can_invoice' => false]];
    }

    public function testTermsAreCheckedOnTheFreshPayment(): void
    {
        $this->freshInfo['accept_tos'] = false;

        $this->expectException(GraphQlInputException::class);
        $this->expectExceptionMessage('Tpay terms of service not accepted');

        $this->resolve();
    }

    public function testBusyOrderGetsNoTransaction(): void
    {
        $this->lockAcquired = false;

        try {
            $this->resolve();
            self::fail('Transaction created without the order lock');
        } catch (GraphQlInputException $e) {
            self::assertSame('A payment for this order is being processed, please try again later.', $e->getMessage());
            self::assertSame(['lock'], $this->calls);
        }
    }

    public function testErrorBeforeTheLockIsNotReportedAsBusy(): void
    {
        $this->expectException(GraphQlInputException::class);
        $this->expectExceptionMessage('Unable to create Tpay transaction. Please try again later.');

        $this->resolve([], new NoSuchEntityException(__('No such entity.')));
    }

    private function resolve(array $freshOrderData = [], ?LocalizedException $loadError = null): ?array
    {
        $staleOrder = $this->createOrder($this->createPayment($this->staleInfo));
        $freshOrder = $this->createOrder($this->createPayment($this->freshInfo), $freshOrderData);

        $session = $this->getMockBuilder(Session::class)->disableOriginalConstructor()->addMethods(['getLastOrderId'])->getMock();
        $session->method('getLastOrderId')->willReturn(100);
        $repository = $this->createMock(OrderRepositoryInterface::class);
        if (null !== $loadError) {
            $repository->method('get')->willThrowException($loadError);
        } else {
            $repository->method('get')->willReturn($staleOrder);
        }

        $config = $this->createMock(TpayConfigInterface::class);
        $config->method('isTpayActive')->willReturn(true);
        $config->method('redirectToChannel')->willReturn(false);

        $api = $this->createMock(TransactionApiFacade::class);
        $api->method('originApiFieldCorrect')->willReturnArgument(0);
        $api->method('translateGroupToChannel')->willReturnArgument(0);
        $api->method('createTransaction')->willReturnCallback(function () {
            $this->calls[] = 'createTransaction';

            return self::NEW_TRANSACTION;
        });
        $api->expects(self::never())->method('createWithInstantRedirection');

        $tpay = $this->getMockBuilder(TpayInterface::class)->addMethods(['getTpayFormData'])->getMockForAbstractClass();
        $tpay->method('getTpayFormData')->willReturn(['amount' => 60.0]);

        $store = $this->createMock(Store::class);
        $store->method('getCurrentCurrencyCode')->willReturn('PLN');
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);

        $resolver = new CreateTransaction(
            $tpay,
            $api,
            $config,
            $session,
            $repository,
            $this->createTpayService($freshOrder),
            $storeManager,
            $this->createMock(LoggerInterface::class),
            new OrderPaymentState(new PaymentMethod())
        );

        return $resolver->resolve($this->createMock(Field::class), null, $this->createMock(ResolveInfo::class), ['order_number' => '000000100']);
    }

    private function createTpayService(Order $freshOrder): TpayService
    {
        $service = $this->createMock(TpayService::class);
        $service->expects(self::never())->method('saveOrderPayment');
        $service->method('withOrderLock')->willReturnCallback(function (string $orderId, callable $callback) use ($freshOrder) {
            $this->calls[] = 'lock';

            if (!$this->lockAcquired) {
                throw new LocalizedException(__('Order %1 is being processed, please try again later.', 100));
            }

            try {
                return $callback($freshOrder);
            } finally {
                $this->calls[] = 'unlock';
            }
        });
        $service->method('savePaymentAdditionalInformation')->willReturnCallback(function (string $orderId, array $values) {
            $this->calls[] = 'savePaymentAdditionalInformation';
            $this->stored[] = [$orderId, $values];

            return true;
        });

        return $service;
    }
}
