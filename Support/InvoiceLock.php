<?php

namespace Paymenter\Extensions\Gateways\NoCustPay\Support;

use Closure;
use Illuminate\Support\Facades\DB;

final readonly class InvoiceLock
{
    private const TIMEOUT_SECONDS = 10;

    /**
     * @param Closure(): void $work
     */
    public function holding(int $invoiceId, Closure $work): bool
    {
        $name = 'nocustpay_paymenter_' . $invoiceId;

        if ((int) DB::scalar('SELECT GET_LOCK(?, ?)', [$name, self::TIMEOUT_SECONDS]) !== 1) {
            return false;
        }

        try {
            $work();
        } finally {
            DB::scalar('SELECT RELEASE_LOCK(?)', [$name]);
        }

        return true;
    }
}
