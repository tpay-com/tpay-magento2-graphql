<?php

namespace Tpay\Magento2GraphQl\Test\Unit\Resolver\Mutation;

use Magento\Checkout\Model\Session;
use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Exception\GraphQlAuthorizationException;
use Magento\Framework\GraphQl\Exception\GraphQlInputException;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;
use Magento\Sales\Model\Order;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tpay\Magento2\Model\ApiFacade\Transaction\TransactionApiFacade;
use Tpay\Magento2\Notification\Validator\PaymentMethod;
use Tpay\Magento2\Service\TpayAliasService;
use Tpay\Magento2\Service\TpayService;
use Tpay\Magento2\Validator\OrderPaymentState;
use Tpay\Magento2GraphQl\Model\BlikPaymentResult;
use Tpay\Magento2GraphQl\Model\OrderPaymentLock;
use Tpay\Magento2GraphQl\Model\PaymentAttempts;
use Tpay\Magento2GraphQl\Model\PaymentAuthorization;
use Tpay\Magento2GraphQl\Model\Resolver\Mutation\BlikAliasPayment;
use Tpay\Magento2GraphQl\Model\Resolver\Mutation\BlikPayment;
use Tpay\Magento2GraphQl\Test\Unit\Fixtures\OrderFixtureTrait;

class BlikPaymentTest extends TestCase
{
    use OrderFixtureTrait;

    private const ACCEPTED = ['result' => 'success', 'transactionId' => 'ta_abc', 'payments' => ['status' => 'pending', 'errors' => []]];

    /** @var null|array{0: string, 1: string, 2: mixed} */
    private ?array $blikCall = null;

    /** @var list<string> */
    private array $calls = [];

    private array $freshInfo = ['transaction_id' => 'ta_abc'];
    private array $freshOrderData = [];

    /**
     * @dataProvider openApiResponses
     */
    public function testOpenApiResponse($response, bool $accepted): void
    {
        self::assertSame($accepted, BlikPaymentResult::isAcceptedOpenApi($response));
        $expected = ['transaction' => 'ta_abc', 'result' => $accepted ? 'success' : 'error', 'redirectUrl' => $accepted ? 'success' : 'error'];
        self::assertSame($expected, $this->resolveBlik($response));
        self::assertSame($expected, $this->resolveBlikAlias($response));
    }

    public static function openApiResponses(): iterable
    {
        yield 'pending' => [self::ACCEPTED, true];
        yield 'paid' => [['payments' => ['status' => 'correct']] + self::ACCEPTED, true];
        yield 'payment errors' => [['payments' => ['status' => 'pending', 'errors' => [['errorCode' => 'payment_failed']]]] + self::ACCEPTED, false];
        yield 'top level error (HTTP 400 with body)' => [['result' => 'failed', 'errors' => [['errorMessage' => 'Invalid transaction']]], false];
        yield 'alternatives (several bank apps)' => [['payments' => ['status' => 'pending', 'alternatives' => [['applicationName' => 'Bank']]]] + self::ACCEPTED, false];
        yield 'declined' => [['payments' => ['status' => 'declined']] + self::ACCEPTED, false];
        yield 'no payments' => [['result' => 'success'], false];
        yield 'not an array' => [null, false];
    }

    public function testSdkErrorIsNotASuccess(): void
    {
        $expected = ['transaction' => 'ta_abc', 'result' => 'error', 'redirectUrl' => 'error'];
        self::assertSame($expected, $this->resolveBlik(new RuntimeException('timeout')));
        self::assertSame($expected, $this->resolveBlikAlias(new RuntimeException('timeout')));
    }

    public function testAliasIsRegisteredWithTheBlikCode(): void
    {
        $this->resolveBlik(self::ACCEPTED, ['registerAlias' => true], 5);

        self::assertSame('123456', $this->blikCall[1]);
        self::assertMatchesRegularExpression('/^[0-9a-f]{10}-5$/', $this->blikCall[2], 'format of Notification\Validator\BlikAlias');
    }

    public function testStoredAliasIsSentAgain(): void
    {
        $this->resolveBlik(self::ACCEPTED, ['registerAlias' => true], 5, 'stored-5');

        self::assertSame('stored-5', $this->blikCall[2]);
    }

    public function testWithoutRegistrationNoAliasIsSent(): void
    {
        $this->resolveBlik(self::ACCEPTED, [], 5);

        self::assertNull($this->blikCall[2]);
    }

    public function testGuestCannotRegisterAnAlias(): void
    {
        $this->expectException(GraphQlAuthorizationException::class);

        $this->resolveBlik(self::ACCEPTED, ['registerAlias' => true], null);
    }

    public function testCodeIsSentUnderTheOrderLock(): void
    {
        $this->resolveBlik(self::ACCEPTED);
        self::assertSame(['lock', 'register', 'blik', 'unlock'], $this->calls);

        $this->calls = [];
        $this->resolveBlikAlias(self::ACCEPTED);
        self::assertSame(['lock', 'register', 'blik', 'unlock'], $this->calls);
    }

    public function testTransactionReplacedMeanwhileIsNotPaid(): void
    {
        $this->freshInfo['transaction_id'] = 'ta_new';

        foreach (['resolveBlik', 'resolveBlikAlias'] as $resolve) {
            $this->calls = [];

            try {
                $this->{$resolve}(self::ACCEPTED);
                self::fail($resolve.': replaced transaction paid');
            } catch (GraphQlAuthorizationException $e) {
                self::assertSame(['lock', 'unlock'], $this->calls, $resolve);
            }
        }
    }

    /** @dataProvider provideOrdersPaidMeanwhile */
    public function testOrderPaidMeanwhileIsNotPaidAgain(array $freshOrderData, string $message): void
    {
        $this->freshOrderData = $freshOrderData;

        foreach (['resolveBlik', 'resolveBlikAlias'] as $resolve) {
            $this->calls = [];

            try {
                $this->{$resolve}(self::ACCEPTED);
                self::fail($resolve.': order paid again');
            } catch (GraphQlInputException $e) {
                self::assertSame($message, $e->getMessage(), $resolve);
                self::assertSame(['lock', 'unlock'], $this->calls, $resolve);
            }
        }
    }

    public static function provideOrdersPaidMeanwhile(): iterable
    {
        yield 'paid' => [['state' => Order::STATE_PROCESSING, 'total_paid' => 60.0, 'can_invoice' => false], 'This order has already been paid.'];
        yield 'cancelled' => [['state' => Order::STATE_CANCELED, 'can_invoice' => false], 'This order cannot be paid.'];
    }

    /** @param array|RuntimeException $response */
    private function resolveBlik($response, array $input = [], ?int $customerId = null, ?string $storedAlias = null)
    {
        $info = ['transaction_id' => 'ta_abc'];
        $order = $this->createOrder($this->createPayment($info), ['customer_id' => $customerId]);
        $service = $this->createTpayService($customerId);

        $resolver = new BlikPayment(
            $this->createApi($response),
            $this->createMock(Session::class),
            $service,
            $this->createAliasService($storedAlias),
            $this->createAuthorization($order, $customerId),
            $this->createAttempts(),
            new OrderPaymentLock($service, new OrderPaymentState(new PaymentMethod()))
        );

        return $resolver->resolve(
            $this->createMock(Field::class),
            null,
            $this->createMock(ResolveInfo::class),
            null,
            ['input' => $input + ['cart_id' => 'masked', 'transactionId' => 'ta_abc', 'blikCode' => '123456']]
        );
    }

    /** @param array|RuntimeException $response */
    private function resolveBlikAlias($response)
    {
        $info = ['transaction_id' => 'ta_abc'];
        $order = $this->createOrder($this->createPayment($info), ['customer_id' => 5]);
        $service = $this->createTpayService(5);

        $resolver = new BlikAliasPayment(
            $this->createApi($response),
            $this->createMock(Session::class),
            $this->createAliasService('stored-5'),
            $this->createAuthorization($order, 5),
            $this->createAttempts(),
            new OrderPaymentLock($service, new OrderPaymentState(new PaymentMethod()))
        );

        return $resolver->resolve(
            $this->createMock(Field::class),
            null,
            $this->createMock(ResolveInfo::class),
            null,
            ['input' => ['incrementId' => '000000100', 'transactionId' => 'ta_abc', 'blikAlias' => 'x']]
        );
    }

    /** @param array|RuntimeException $response */
    private function createApi($response): TransactionApiFacade
    {
        $api = $this->createMock(TransactionApiFacade::class);
        $api->method('isOpenApiUse')->willReturn(true);
        $handler = function (...$args) use ($response) {
            $this->calls[] = 'blik';
            $this->blikCall = $args;
            if ($response instanceof RuntimeException) {
                throw $response;
            }

            return $response ?? [];
        };
        $api->method('blik')->willReturnCallback($handler);
        $api->method('blikAlias')->willReturnCallback($handler);

        return $api;
    }

    private function createTpayService(?int $customerId): TpayService
    {
        $fresh = $this->createOrder($this->createPayment($this->freshInfo), $this->freshOrderData + ['customer_id' => $customerId]);

        $service = $this->createMock(TpayService::class);
        $service->method('withOrderLock')->willReturnCallback(function (string $orderId, callable $callback) use ($fresh) {
            $this->calls[] = 'lock';

            try {
                return $callback($fresh);
            } finally {
                $this->calls[] = 'unlock';
            }
        });

        return $service;
    }

    private function createAttempts(): PaymentAttempts
    {
        $attempts = $this->createMock(PaymentAttempts::class);
        $attempts->method('register')->willReturnCallback(function () {
            $this->calls[] = 'register';
        });

        return $attempts;
    }

    private function createAliasService(?string $storedAlias): TpayAliasService
    {
        $service = $this->createMock(TpayAliasService::class);
        $service->method('getCustomerAlias')->willReturn($storedAlias);

        return $service;
    }

    private function createAuthorization(Order $order, ?int $customerId): PaymentAuthorization
    {
        $authorization = $this->getMockBuilder(PaymentAuthorization::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getCustomerId', 'getAuthorizedOrderFromInput'])
            ->getMock();
        $authorization->method('getCustomerId')->willReturn($customerId);
        $authorization->method('getAuthorizedOrderFromInput')->willReturn($order);

        return $authorization;
    }
}
