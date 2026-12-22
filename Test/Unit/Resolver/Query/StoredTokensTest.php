<?php

namespace Tpay\Magento2GraphQl\Test\Unit\Resolver\Query;

use Magento\Customer\Api\Data\CustomerInterface;
use Magento\CustomerGraphQl\Model\Customer\GetCustomer;
use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;
use PHPUnit\Framework\TestCase;
use Tpay\Magento2\Model\ApiFacade\CardTransaction\CardApiFacade;
use Tpay\Magento2\Service\TpayTokensService;
use Tpay\Magento2GraphQl\Model\Resolver\Query\StoredTokens;
use Tpay\Magento2GraphQl\Test\Unit\Fixtures\OrderFixtureTrait;

class StoredTokensTest extends TestCase
{
    use OrderFixtureTrait;

    public function testCardsWithoutTokenAreNotListed(): void
    {
        $tokens = $this->createMock(TpayTokensService::class);
        $tokens->method('getCustomerTokens')->willReturn([
            ['tokenId' => '1', 'token' => '', 'cardShortCode' => '****1111', 'vendor' => 'visa', 'crc' => ''],
            ['tokenId' => '2', 'token' => 'cli_auth', 'cardShortCode' => '****2222', 'vendor' => 'visa', 'crc' => ''],
        ]);
        $customer = $this->createMock(CustomerInterface::class);
        $customer->method('getId')->willReturn(5);
        $getCustomer = $this->createMock(GetCustomer::class);
        $getCustomer->method('execute')->willReturn($customer);

        $resolver = new StoredTokens($tokens, $getCustomer, $this->createMock(CardApiFacade::class));

        self::assertSame(
            [['tokenId' => 2, 'cardShortCode' => '****2222', 'vendor' => 'visa']],
            $resolver->resolve($this->createMock(Field::class), $this->createContext(5), $this->createMock(ResolveInfo::class))
        );
    }
}
