<?php

use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Support\Facades\Route;
use Paymenter\Extensions\Gateways\NoCustPay\NoCustPay;

Route::post('/extensions/gateways/nocustpay/webhook', [NoCustPay::class, 'webhook'])
    ->withoutMiddleware([VerifyCsrfToken::class])
    ->name('extensions.gateways.nocustpay.webhook');

Route::get('/extensions/gateways/nocustpay/return', [NoCustPay::class, 'returnFromCheckout'])
    ->name('extensions.gateways.nocustpay.return');
