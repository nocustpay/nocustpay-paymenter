<?php

namespace Paymenter\Extensions\Gateways\NoCustPay\Support;

use App\Enums\InvoiceTransactionStatus;
use App\Helpers\ExtensionHelper;
use App\Models\Invoice;
use NoCustPay\Amount;
use NoCustPay\CheckoutSession;
use NoCustPay\Payment;

final readonly class InvoiceConfirmer
{
    public function __construct(private Logger $logger, private InvoiceLock $lock, private string $gatewayName)
    {
    }

    public function confirm(Invoice $invoice, CheckoutSession|Payment $payment): bool
    {
        return $this->lock->holding($invoice->id, function () use ($invoice, $payment): void {
            $this->apply($invoice->refresh(), $payment);
        });
    }

    private function apply(Invoice $invoice, CheckoutSession|Payment $payment): void
    {
        $this->logger->debug(sprintf('Invoice %d, payment %s: %s', $invoice->id, $payment->id(), $payment->status()));

        $target = $this->transactionStatusFor($payment);
        if ($target === null || $this->isRecorded($invoice, $payment->id(), $target)) {
            return;
        }

        $note = $this->noteFor($payment);

        if ($invoice->status === Invoice::STATUS_PAID) {
            $this->logger->warning(sprintf('Invoice %d: %s', $invoice->id, $target === InvoiceTransactionStatus::Succeeded ? $note . ' The invoice is already paid; refund this payment manually if needed.' : $note));

            return;
        }

        if ($target === InvoiceTransactionStatus::Succeeded) {
            $this->settle($invoice, $payment, $note);

            return;
        }

        $this->record($invoice, $payment, $target);
        $this->logger->warning(sprintf('Invoice %d: %s', $invoice->id, $payment->isUnderpaid() ? $note . ' Less than the invoice total arrived; the transaction is left processing for review.' : $note));
    }

    private function settle(Invoice $invoice, CheckoutSession|Payment $payment, string $note): void
    {
        $currency = (string) $invoice->currency_code;
        $remaining = Amount::format(max((float) $invoice->remaining, 0.0), $currency);
        if (strcasecmp($payment->currency(), $currency) !== 0 || ! Amount::equals($payment->amount(), $remaining, $currency)) {
            $this->logger->warning(sprintf('Invoice %d: %s The amount or currency does not match the invoice; not marked paid.', $invoice->id, $note));

            return;
        }

        $this->record($invoice, $payment, InvoiceTransactionStatus::Succeeded);

        $status = $invoice->fresh()->status;
        if ($status !== Invoice::STATUS_PAID) {
            $this->logger->error(sprintf('NoCustPay payment %s could not be applied in status %s; review it.', $payment->id(), $status));

            return;
        }

        $this->logger->info(sprintf('Invoice %d: %s', $invoice->id, $payment->isOverpaid() ? $note . ' More than the invoice total arrived.' : $note));
    }

    private function record(Invoice $invoice, CheckoutSession|Payment $payment, InvoiceTransactionStatus $status): void
    {
        ExtensionHelper::addPayment($invoice->id, $this->gatewayName, $payment->amount(), null, $payment->id(), $status);
    }

    private function transactionStatusFor(CheckoutSession|Payment $payment): ?InvoiceTransactionStatus
    {
        if ($payment->isPaid() || $payment->isOverpaid()) {
            return InvoiceTransactionStatus::Succeeded;
        }

        if ($payment->isUnderpaid()) {
            return InvoiceTransactionStatus::Processing;
        }

        if ($payment->isExpired() || $payment->isCancelled()) {
            return InvoiceTransactionStatus::Failed;
        }

        return null;
    }

    private function isRecorded(Invoice $invoice, string $transactionId, InvoiceTransactionStatus $status): bool
    {
        return $invoice->transactions()
            ->where('transaction_id', $transactionId)
            ->whereIn('status', [$status, InvoiceTransactionStatus::Succeeded])
            ->exists();
    }

    private function noteFor(CheckoutSession|Payment $payment): string
    {
        $note = sprintf('NoCustPay payment %s: %s.', $payment->id(), $payment->status());
        if (! $payment instanceof Payment) {
            return $note;
        }

        $received = trim($payment->receivedAmount() . ' ' . $payment->coin());
        if ($received !== '') {
            $note .= ' Received ' . $received . ($payment->network() !== null ? ' on ' . $payment->network() : '') . '.';
        }

        $transaction = trim($payment->txHash() . ' ' . $payment->explorerUrl());

        return $transaction !== '' ? $note . ' Tx ' . $transaction . '.' : $note;
    }
}
