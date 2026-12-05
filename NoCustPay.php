<?php

namespace Paymenter\Extensions\Gateways\NoCustPay;

use App\Attributes\ExtensionMeta;
use App\Classes\Extension\Gateway;
use App\Models\Invoice;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Session;
use NoCustPay\Amount;
use NoCustPay\CheckoutSession;
use NoCustPay\Client;
use NoCustPay\Currency;
use NoCustPay\Data\CreateCheckoutSessionData;
use NoCustPay\Exception\InsufficientBalance;
use NoCustPay\Exception\InvalidSignature;
use NoCustPay\Exception\ValidationError;
use NoCustPay\Site;
use NoCustPay\Webhook;
use Paymenter\Extensions\Gateways\NoCustPay\Support\InvoiceConfirmer;
use Paymenter\Extensions\Gateways\NoCustPay\Support\InvoiceLock;
use Paymenter\Extensions\Gateways\NoCustPay\Support\Logger;
use Throwable;

require_once __DIR__ . '/vendor/autoload.php';

#[ExtensionMeta(
    name: 'NoCustPay Crypto',
    description: 'Accept crypto payments (USDT, USDC, ETH, BTC) through NoCustPay.',
    version: NoCustPay::VERSION,
    author: 'NoCustPay Team',
    url: 'https://nocustpay.com'
)]
class NoCustPay extends Gateway
{
    public const VERSION = '1.0.0';

    private const PLATFORM = 'paymenter';

    private const CUSTOMER_ERROR = 'Crypto payment is unavailable right now, please choose another method.';

    private const LOW_BALANCE_NOTICE = 'Your NoCustPay balance is too low; top up to keep accepting crypto.';

    private const AWAITING_NOTICE = 'Your crypto payment is waiting for confirmation. The invoice will be updated as soon as it is confirmed.';

    private const CANCELLED_NOTICE = 'The crypto payment was cancelled or expired. You can try again or choose another payment method.';

    public function boot()
    {
        require __DIR__ . '/routes.php';
    }

    public function getConfig($values = [])
    {
        return [
            [
                'name' => 'api_key',
                'label' => 'API key',
                'type' => 'password',
                'encrypted' => true,
                'required' => true,
                'description' => 'Needs the payments:write and payments:read permissions.',
            ],
            [
                'name' => 'webhook_secret',
                'label' => 'Webhook signing secret',
                'type' => 'password',
                'encrypted' => true,
                'required' => true,
                'description' => 'From the Webhooks page of the NoCustPay dashboard.',
            ],
            [
                'name' => 'sandbox',
                'label' => 'Sandbox mode',
                'type' => 'checkbox',
                'description' => 'Use your NoCustPay sandbox API key and webhook secret. Payments are simulated and no real money moves.',
            ],
            [
                'name' => 'webhook_url',
                'label' => url('/extensions/gateways/nocustpay/webhook'),
                'type' => 'placeholder',
                'description' => 'Webhook URL. It is sent to NoCustPay with every payment; nothing to configure.',
            ],
            [
                'name' => 'debug',
                'label' => 'Debug log',
                'type' => 'checkbox',
                'description' => 'Write every confirmation decision to the application log.',
            ],
        ];
    }

    public function canUseGateway($total, $currency, $type, $items = [])
    {
        return Currency::isSupported((string) $currency);
    }

    public function pay(Invoice $invoice, $total)
    {
        $currency = strtoupper((string) $invoice->currency_code);
        $returnUrl = route('extensions.gateways.nocustpay.return', ['invoice' => $invoice->id]);

        try {
            $amount = Amount::format($total, $currency);
            $externalId = sprintf('%s-%s-%d-%s-%s', self::PLATFORM, $this->siteFingerprint(), $invoice->id, $amount, $currency);
            $data = CreateCheckoutSessionData::make($invoice->user->name, $invoice->user->email, $amount, $currency)
                ->withDescription(sprintf('Invoice #%s – %s', $invoice->id, config('settings.company_name')))
                ->withSuccessUrl($returnUrl)
                ->withCancelUrl($returnUrl)
                ->withWebhookUrl(route('extensions.gateways.nocustpay.webhook'))
                ->withMetadata(['platform' => self::PLATFORM, 'invoice_id' => (string) $invoice->id, 'plugin_version' => self::VERSION, 'site' => $this->siteFingerprint()]);

            $session = $this->client()->checkoutSessions->create($data->withExternalId($externalId));
            $invoiceCreatedAt = $invoice->created_at?->getTimestamp();
            $predatesInvoice = $invoiceCreatedAt !== null && $session->createdAt() !== null && strtotime($session->createdAt()) < $invoiceCreatedAt;

            if ($session->isExpired() || $session->isCancelled() || $predatesInvoice) {
                $session = $this->client()->checkoutSessions->create($data->withExternalId($externalId . '-' . time()));
            }
        } catch (Throwable $throwable) {
            return $this->failCheckout($invoice, $throwable);
        }

        if (! $session->isPending()) {
            return route('extensions.gateways.nocustpay.return', ['invoice' => $invoice->id, 'session_id' => $session->id()]);
        }

        return $session->url();
    }

    public function webhook(Request $request)
    {
        try {
            return $this->answerWebhook($request);
        } catch (Throwable $throwable) {
            $this->logger()->error('Webhook failed: ' . $throwable->getMessage());

            return $this->plainText(500, 'Error');
        }
    }

    public function returnFromCheckout(Request $request): RedirectResponse
    {
        $invoice = Invoice::find((int) $request->query('invoice'));
        if ($invoice === null) {
            return redirect('/');
        }

        $sessionId = (string) $request->query('session_id');
        $session = $sessionId === '' ? null : $this->confirmReturn($invoice, $sessionId);

        if ($session !== null && ($session->isExpired() || $session->isCancelled())) {
            Session::put('notification', ['message' => self::CANCELLED_NOTICE, 'type' => 'error']);
        }

        if ($session !== null && $session->isPending()) {
            Session::put('notification', ['message' => self::AWAITING_NOTICE, 'type' => 'success']);
        }

        return redirect(route('invoices.show', $invoice));
    }

    private function answerWebhook(Request $request): Response
    {
        try {
            $event = Webhook::verify($request->getContent(), $request->header('X-Webhook-Signature'), (string) $this->config('webhook_secret'));
        } catch (InvalidSignature) {
            return $this->plainText(401, 'Invalid signature');
        }

        $payment = $event->payment();
        $invoiceId = $payment->orderReference(self::PLATFORM, 'invoice_id', $this->siteFingerprint());
        if ($invoiceId === null) {
            return $this->plainText(200, 'Ignored');
        }

        $invoice = Invoice::find((int) $invoiceId);
        if ($invoice === null) {
            return $this->plainText(404, 'Invoice not found');
        }

        if (! $this->confirmer()->confirm($invoice, $payment)) {
            return $this->plainText(503, 'Invoice is locked, retry later');
        }

        return $this->plainText(200, 'OK');
    }

    private function confirmReturn(Invoice $invoice, string $sessionId): ?CheckoutSession
    {
        try {
            $session = $this->client()->checkoutSessions->retrieve($sessionId);
            if (! $this->belongsTo($session, $invoice)) {
                return null;
            }

            if ($this->confirmer()->confirm($invoice, $session)) {
                return $session;
            }

            Session::put('notification', ['message' => self::AWAITING_NOTICE, 'type' => 'success']);

            return null;
        } catch (Throwable $throwable) {
            $this->logger()->error(sprintf('Return for invoice %d failed: %s', $invoice->id, $throwable->getMessage()));

            return null;
        }
    }

    private function belongsTo(CheckoutSession $session, Invoice $invoice): bool
    {
        $metadata = $session->metadata();

        return ($metadata['platform'] ?? null) === self::PLATFORM
            && ($metadata['site'] ?? null) === $this->siteFingerprint()
            && (string) ($metadata['invoice_id'] ?? '') === (string) $invoice->id;
    }

    private function failCheckout(Invoice $invoice, Throwable $exception): string
    {
        $this->logger()->error(sprintf('Creating the payment for invoice %d failed (%s): %s', $invoice->id, $exception::class, $exception->getMessage()));

        if ($exception instanceof InsufficientBalance) {
            $this->logger()->error(self::LOW_BALANCE_NOTICE);
        }

        Session::put('notification', [
            'message' => $exception instanceof ValidationError ? $exception->getMessage() : self::CUSTOMER_ERROR,
            'type' => 'error',
        ]);

        return route('invoices.show', $invoice);
    }

    private function siteFingerprint(): string
    {
        return Site::fingerprint((string) config('app.url'));
    }

    private function confirmer(): InvoiceConfirmer
    {
        return new InvoiceConfirmer($this->logger(), new InvoiceLock(), class_basename(self::class));
    }

    private function logger(): Logger
    {
        return new Logger(filter_var($this->config('debug'), FILTER_VALIDATE_BOOLEAN));
    }

    private function client(): Client
    {
        return Client::make((string) $this->config('api_key'), filter_var($this->config('sandbox'), FILTER_VALIDATE_BOOLEAN));
    }

    private function plainText(int $status, string $body): Response
    {
        return response($body, $status, ['Content-Type' => 'text/plain; charset=utf-8']);
    }
}
