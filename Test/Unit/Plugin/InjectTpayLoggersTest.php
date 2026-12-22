<?php

namespace Tpay\Magento2GraphQl\Test\Unit\Plugin;

use Magento\Framework\App\RequestInterface;
use Magento\Framework\Logger\Monolog;
use Magento\GraphQl\Controller\GraphQl;
use Monolog\Handler\TestHandler;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Tpay\Magento2GraphQl\Plugin\InjectTpayLoggers;
use Tpay\OriginApi\Utilities\Logger as OriginApiLogger;

class InjectTpayLoggersTest extends TestCase
{
    protected function tearDown(): void
    {
        OriginApiLogger::disableLogging();
        unset($_SERVER['REMOTE_ADDR']);
    }

    /** @dataProvider ipProvider */
    public function testIpIsTruncated(string $ip, string $expected): void
    {
        self::assertSame($expected, InjectTpayLoggers::maskIp($ip));
    }

    public static function ipProvider(): iterable
    {
        yield 'IPv4' => ['203.0.113.57', '203.0.113.0'];
        yield 'IPv6' => ['2001:db8:85a3:8d3:1319:8a2e:370:7348', '2001:db8:85a3::'];
        yield 'no address' => ['Empty server REMOTE_ADDR', 'Empty server REMOTE_ADDR'];
    }

    public function testOriginApiLogDoesNotContainTheFullIp(): void
    {
        $handler = new TestHandler();
        $plugin = new InjectTpayLoggers($this->createMock(LoggerInterface::class), new Monolog('main', [$handler]));
        $plugin->beforeDispatch($this->createMock(GraphQl::class), $this->createMock(RequestInterface::class));
        $_SERVER['REMOTE_ADDR'] = '203.0.113.57';

        OriginApiLogger::log('Request', 'payload');

        $records = $handler->getRecords();
        self::assertCount(1, $records);
        self::assertStringContainsString('"ip":"203.0.113.0"', (string) $records[0]['message']);
        self::assertStringNotContainsString('203.0.113.57', (string) $records[0]['message']);
    }
}
