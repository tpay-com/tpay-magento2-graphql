<?php

declare(strict_types=1);

namespace Tpay\Magento2GraphQl\Plugin;

use Magento\Framework\App\RequestInterface;
use Magento\Framework\Logger\Monolog;
use Magento\GraphQl\Controller\GraphQl;
use Psr\Log\LoggerInterface;
use Tpay\OpenApi\Utilities\Logger as OpenApiLogger;
use Tpay\OriginApi\Utilities\Logger as OriginApiLogger;

class InjectTpayLoggers
{
    /** @var LoggerInterface */
    private $logger;

    /** @var Monolog */
    private $monolog;

    /** @var null|LoggerInterface */
    private $originApiLogger;

    public function __construct(LoggerInterface $logger, Monolog $monolog)
    {
        $this->logger = $logger;
        $this->monolog = $monolog;
    }

    public function beforeDispatch(GraphQl $subject, RequestInterface $request): void
    {
        OpenApiLogger::setLogger($this->logger);
        OriginApiLogger::setLogger($this->getOriginApiLogger());
    }

    public static function maskIpInMessage(string $message): string
    {
        $masked = preg_replace_callback(
            '/("ip"\s*:\s*")([^"\\\]*)(")/',
            static function (array $matches): string {
                return $matches[1].self::maskIp($matches[2]).$matches[3];
            },
            $message
        );

        return null === $masked ? $message : $masked;
    }

    public static function maskIp(string $ip): string
    {
        if (false !== filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return (string) preg_replace('/\.\d+$/', '.0', $ip);
        }

        if (false !== filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $packed = inet_pton($ip);

            if (false !== $packed) {
                $unpacked = inet_ntop(substr($packed, 0, 6).str_repeat("\0", 10));

                return false === $unpacked ? 'masked' : $unpacked;
            }
        }

        return $ip;
    }

    /** @param mixed $record array (Monolog 1, 2) or Monolog\LogRecord (Monolog 3) */
    public static function maskIpInRecord($record)
    {
        if (is_array($record)) {
            $record['message'] = self::maskIpInMessage((string) ($record['message'] ?? ''));

            return $record;
        }

        if (is_object($record) && method_exists($record, 'with') && isset($record->message)) {
            return call_user_func_array([$record, 'with'], ['message' => self::maskIpInMessage((string) $record->message)]);
        }

        return $record;
    }

    private function getOriginApiLogger(): LoggerInterface
    {
        if (null === $this->originApiLogger) {
            $logger = clone $this->monolog;
            $logger->pushProcessor([self::class, 'maskIpInRecord']);
            $this->originApiLogger = $logger;
        }

        return $this->originApiLogger;
    }
}
