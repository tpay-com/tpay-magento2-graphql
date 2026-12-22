<?php

namespace Tpay\Magento2GraphQl\Test\Unit\Model;

use Magento\Customer\Api\AccountManagementInterface;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Customer\Model\AuthenticationInterface;
use Magento\CustomerGraphQl\Model\Customer\GetCustomer;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\GraphQl\Exception\GraphQlAuthenticationException;
use Magento\Framework\GraphQl\Exception\GraphQlAuthorizationException;
use Magento\Framework\GraphQl\Exception\GraphQlInputException;
use Magento\Quote\Model\MaskedQuoteIdToQuoteIdInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use Tpay\Magento2\Service\TpayService;
use Tpay\Magento2\Service\TpayTokensService;
use Tpay\Magento2GraphQl\Model\PaymentAuthorization;
use Tpay\Magento2GraphQl\Test\Unit\Fixtures\OrderFixtureTrait;

class PaymentAuthorizationTest extends TestCase
{
    use OrderFixtureTrait;

    private bool $locked = false;

    public function testCustomerOrderOfTheRequestStoreIsAuthorized(): void
    {
        $info = [];
        $order = $this->createOrder($this->createPayment($info), ['customer_id' => 5, 'store_id' => 1]);

        self::assertSame($order, $this->createAuthorization($order, 1)->getAuthorizedOrder('000000100', null, 5));
    }

    public function testOrderOfAnotherStoreIsDenied(): void
    {
        $info = [];
        $order = $this->createOrder($this->createPayment($info), ['customer_id' => 5, 'store_id' => 2]);

        $this->expectException(GraphQlAuthorizationException::class);

        $this->createAuthorization($order, 1)->getAuthorizedOrder('000000100', null, 5);
    }

    public function testNonPlnOrdersAreRejectedForCardPayments(): void
    {
        $info = [];
        $authorization = $this->createAuthorization(null, 1);

        $authorization->assertPlnOrder($this->createOrder($this->createPayment($info)));

        foreach ([['base_currency_code' => 'EUR'], ['order_currency_code' => 'EUR']] as $currencies) {
            try {
                $authorization->assertPlnOrder($this->createOrder($this->createPayment($info), $currencies));
                self::fail('Order in '.implode('/', $currencies).' accepted');
            } catch (GraphQlInputException $e) {
                self::assertStringContainsString('PLN', $e->getMessage());
            }
        }
    }

    public function testTermsOfServiceMustBeAccepted(): void
    {
        $authorization = $this->createAuthorization(null, 1);
        $accepted = ['accept_tos' => true];
        $authorization->assertTermsAccepted($this->createOrder($this->createPayment($accepted)));

        $this->expectException(GraphQlInputException::class);
        $notAccepted = ['accept_tos' => false];
        $authorization->assertTermsAccepted($this->createOrder($this->createPayment($notAccepted)));
    }

    public function testCustomerIdComesFromTheActiveAccount(): void
    {
        $authorization = $this->createAuthorization(null, 1);

        self::assertSame(5, $authorization->getCustomerId($this->createContext(5)));
        self::assertNull($authorization->getCustomerId($this->createContext(null)));
        self::assertNull($authorization->getCustomerId(null));
    }

    public function testLockedCustomerIsRejected(): void
    {
        $this->locked = true;

        $this->expectException(GraphQlAuthenticationException::class);

        $this->createAuthorization(null, 1)->getCustomerId($this->createContext(5));
    }

    private function createAuthorization(?OrderInterface $order, int $currentStoreId): PaymentAuthorization
    {
        $tpayService = $this->createMock(TpayService::class);
        if (null !== $order) {
            $tpayService->method('getOrderById')->willReturn($order);
        }

        $store = $this->createMock(StoreInterface::class);
        $store->method('getId')->willReturn($currentStoreId);
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);

        $authentication = $this->createMock(AuthenticationInterface::class);
        $authentication->method('isLocked')->willReturnCallback(fn () => $this->locked);
        $customerRepository = $this->createMock(CustomerRepositoryInterface::class);
        $customerRepository->method('getById')->willReturnCallback(function ($id) {
            $customer = $this->createMock(CustomerInterface::class);
            $customer->method('getId')->willReturn($id);

            return $customer;
        });
        $getCustomer = new GetCustomer($authentication, $customerRepository, $this->createMock(AccountManagementInterface::class));

        return new PaymentAuthorization(
            $tpayService,
            $this->createMock(TpayTokensService::class),
            $this->createMock(MaskedQuoteIdToQuoteIdInterface::class),
            $this->createMock(OrderRepositoryInterface::class),
            $this->createMock(SearchCriteriaBuilder::class),
            $storeManager,
            $getCustomer
        );
    }
}
