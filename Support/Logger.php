<?php

namespace Paymenter\Extensions\Gateways\NoCustPay\Support;

use Illuminate\Support\Facades\Log;

final readonly class Logger
{
    private const PREFIX = 'NoCustPay Crypto: ';

    public function __construct(private bool $debugEnabled)
    {
    }

    public function error(string $message): void
    {
        Log::error(self::PREFIX . $message);
    }

    public function warning(string $message): void
    {
        Log::warning(self::PREFIX . $message);
    }

    public function info(string $message): void
    {
        Log::info(self::PREFIX . $message);
    }

    public function debug(string $message): void
    {
        if (! $this->debugEnabled) {
            return;
        }

        Log::debug(self::PREFIX . $message);
    }
}
