# NoCustPay for Paymenter

## Description

Let clients pay Paymenter invoices with crypto (USDT, USDC, ETH, BTC) through NoCustPay. Clients pay on the NoCustPay checkout, and the invoice is marked paid once NoCustPay confirms the payment. You can test everything in sandbox mode first.

## Requirements

- Paymenter 1.5.x
- PHP 8.3 or newer with `curl` and `json`
- A NoCustPay account with an API key (`payments:read` and `payments:write`) and a webhook signing secret

## Installation

1. Download `paymenter-<version>.zip` from the [latest release](https://github.com/nocustpay/nocustpay-paymenter/releases/latest). It is ready to install, with nothing to build; the "Source code" archives are not.
2. In the admin, open **Extensions** and upload the zip.
3. Open **Configuration > Gateways**, add **NoCustPay Crypto** (for example named `Crypto (USDT, USDC, ETH, BTC)`), paste your API key and webhook signing secret from the NoCustPay dashboard and save.
