# NoCustPay for Paymenter

Accept crypto payments in Paymenter through NoCustPay. A gateway extension for Paymenter 1.5.x. Licence GPL-2.0-or-later.

## Requirements

- Paymenter 1.5.x
- PHP 8.3 or newer, with `ext-curl` and `ext-json`

## Install

Inside the extension folder:

```bash
composer install --no-dev --optimize-autoloader
```

Zip the contents of the folder so that `NoCustPay.php` sits at the root of the zip (that is what Paymenter's uploader looks for), together with `routes.php`, `Support/` and `vendor/`; leave out `composer.json`, `composer.lock`, `README.md`, `CHANGELOG.md`, `.git` and `.DS_Store`. Upload the zip under Admin > Extensions, then open Admin > Configuration > Gateways, add the gateway "NoCustPay Crypto" and fill in the settings. Suggested gateway name: `Crypto (USDT, USDC, ETH, BTC)`.

The uploader unzips the files into `extensions/Gateways/NoCustPay/` and never runs Composer, so the zip must ship `vendor/`. `NoCustPay.php` requires `vendor/autoload.php` from its own folder, which loads the NoCustPay PHP SDK.

## Configure

| Setting | Notes |
|---|---|
| API key | needs `payments:read` and `payments:write`; stored encrypted, masked password field |
| Webhook signing secret | from the Webhooks page of the NoCustPay dashboard; same treatment |
| Sandbox mode | off by default. Use your NoCustPay sandbox API key and webhook secret. Payments are simulated and no real money moves. |
| Webhook URL | read-only, `/extensions/gateways/nocustpay/webhook` on your site; sent to NoCustPay with every checkout session |
| Debug log | off by default; writes every webhook and return to Paymenter's application log |

The gateway title is Paymenter's own gateway name field (not an extension setting). The method is hidden for currencies NoCustPay does not support. API failures are always written to the application log; the customer is sent back to the invoice with `Crypto payment is unavailable right now, please choose another method.` (a validation error shows the API's message instead).

## Data sent to NoCustPay

When a customer pays: the customer's name and email, the amount and currency, `Invoice #<id> - <company name>`, the external id `paymenter-<site>-<invoice id>-<amount>-<CUR>` (the amount formatted as sent), the invoice id, the plugin version, a site fingerprint (`site`: `Site::fingerprint(config('app.url'))`, the first 16 hex characters of the SHA-256 of the normalised application URL) and the success, cancel and webhook URLs. The webhook and the return ignore sessions whose `site` differs, so another Paymenter on the same NoCustPay account cannot touch these invoices. The API key accompanies every request.

## How an invoice is updated

The signed webhook (`POST /extensions/gateways/nocustpay/webhook`, CSRF excluded, 401 on a bad signature) and the customer's return (`GET /extensions/gateways/nocustpay/return?invoice=<id>&session_id=<id>`, used as both success and cancel URL) run the same routine (`Support/InvoiceConfirmer`). The return first retrieves the checkout session from the API. Everything goes through Paymenter's own `ExtensionHelper::addPayment()` with the session id as the transaction id:

| NoCustPay status | Paymenter |
|---|---|
| `paid`, `overpaid` | if the invoice is already paid, a log line only. Otherwise the currency and amount must match the invoice's remaining amount: on a match a `succeeded` transaction is added and Paymenter marks the invoice paid; on a mismatch nothing is recorded |
| `underpaid` | a `processing` transaction (`addProcessingPayment`), which does not reduce the remaining amount and is left for review |
| `expired`, `cancelled` | a `failed` transaction (`addFailedPayment`), as Paymenter's gateways record failed payments; the invoice stays open so the customer can try again |
| `pending` | nothing; the return shows a "waiting for confirmation" notification on the invoice |

Paymenter has no invoice notes, so each outcome is written to the application log (`NoCustPay Crypto: Invoice <id>: NoCustPay payment <id>: <status>. ...`, with the received amount, coin, network and transaction for webhooks). A transaction with the same id that is already `succeeded`, or already in the target status, means the event was handled, so the webhook and the return can both arrive without applying anything twice. Both paths take a MySQL named lock (`GET_LOCK('nocustpay_paymenter_<id>', 10)`) around the check and the update, and re-read the invoice inside it, so a webhook and a return arriving together cannot both apply. If the lock is not free within 10 seconds, the webhook answers 503 so NoCustPay retries, and the return page shows the "waiting for confirmation" message. Any other error while processing a webhook is logged and answered with 500, so NoCustPay retries; the idempotency checks make retries safe.

If NoCustPay hands back an existing session for that external id that is expired, cancelled or older than the invoice, a new session is created once with `-<unix time>` appended. If it is already paid, overpaid or underpaid, the customer goes to the plugin's return route instead of the hosted checkout.

## Testing

Turn on Sandbox mode and use your NoCustPay sandbox API key and webhook secret, or test against the live API with a live key. Run Paymenter behind ngrok (`ngrok http <port>`) so NoCustPay can deliver webhooks to the webhook URL, and set `APP_URL` in Paymenter's `.env` to the ngrok URL.

Keep the shop URL (scheme and host) the same after setup: sessions are bound to the site fingerprint, so a session created under one URL is ignored under another. When testing with ngrok, use the ngrok URL consistently for setup, checkout and webhooks. Paymenter needs MySQL or MariaDB for `GET_LOCK`.

## To verify on a live install

- Uploading the zip through Admin > Extensions installs it and the gateway can be added (the uploader `require_once`s `NoCustPay.php` before copying; `vendor/autoload.php` sits next to it).
- `password` fields with `encrypted => true` are masked and not echoed back in the gateway form.
- The `placeholder` row shows the webhook URL.
- The invoice page shows the notification set through `Session::put('notification', ...)` after a failed checkout and after a return.
- An unauthenticated return visit ends on Paymenter's login redirect while the payment is still confirmed.
- Paymenter shows no admin notice for API failures (log only); `InsufficientBalance` logs `Your NoCustPay balance is too low; top up to keep accepting crypto.`
- Paymenter's `Extension::config()` looks the gateway up by class name through a backtrace, so configuration is read only inside `NoCustPay.php` methods and passed to helpers.

## Releasing

`.github/workflows/release.yml` builds the zip and publishes it to the CDN (`https://cdn.nocustpay.com`).

1. Bump the version in the plugin's own files and add a `## <version>` section to `CHANGELOG.md`; the workflow stops without it.
2. Push a tag `v<version>`, for example `v1.0.1`. The workflow uploads `plugins/paymenter/<version>/paymenter-<version>.zip` (never overwritten), refreshes `plugins/paymenter/latest/paymenter.zip` and this plugin's entry in `plugins/manifest.json`, and creates a GitHub release with the zip and the changelog section.

To check a build first, run the workflow by hand (Actions > release > Run workflow) with a version; "Dry run" is on by default. The `cdn` environment holds the bucket secrets `S3_ENDPOINT`, `S3_BUCKET`, `AWS_ACCESS_KEY_ID` and `AWS_SECRET_ACCESS_KEY`, and the variable `S3_REGION`.
