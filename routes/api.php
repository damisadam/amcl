<?php

use App\Http\Controllers\Api\V1\Customer as C;
use Illuminate\Support\Facades\Route;

/*
| Customer mobile API v1 (React Native app: /var/www/html/amcl-mobile). Full contract: docs/modules/customer-api.md.
| Stateless: no cookies/session/CSRF. Guest routes take the chosen institution from X-Tenant-Code;
| authenticated routes take the tenant from the bearer token's user only (api.auth).
*/
Route::prefix('v1')->name('api.v1.')->middleware('throttle:api')->group(function () {
    Route::get('/tenants', [C\MetaController::class, 'tenants'])->name('tenants');
    Route::get('/config', [C\MetaController::class, 'config'])->name('config');

    // ---------------------------------------------------------------- guest auth (X-Tenant-Code required)
    Route::prefix('auth')->middleware('throttle:api-auth')->group(function () {
        Route::post('/register', [C\AuthController::class, 'register'])->middleware('throttle:api-otp');
        Route::post('/register/resend-otp', [C\AuthController::class, 'resendRegistrationOtp'])->middleware('throttle:api-otp');
        Route::post('/register/verify', [C\AuthController::class, 'verifyRegistration']);
        Route::post('/login', [C\AuthController::class, 'login']);
        Route::post('/login/verify-device', [C\AuthController::class, 'verifyDevice']);
        Route::post('/login/resend-otp', [C\AuthController::class, 'resendDeviceOtp'])->middleware('throttle:api-otp');
        Route::post('/refresh', [C\AuthController::class, 'refresh']);
        Route::post('/password/forgot', [C\AuthController::class, 'forgotPassword'])->middleware('throttle:api-otp');
        Route::post('/password/reset', [C\AuthController::class, 'resetPassword']);
        Route::post('/biometric/challenge', [C\AuthController::class, 'biometricChallenge']);
        Route::post('/biometric/login', [C\AuthController::class, 'biometricLogin']);
    });

    // ---------------------------------------------------------------- authenticated customer
    Route::middleware('api.auth')->group(function () {
        Route::post('/auth/logout', [C\AuthController::class, 'logout']);
        Route::post('/auth/biometric', [C\AuthController::class, 'enrollBiometric']);
        Route::delete('/auth/biometric', [C\AuthController::class, 'disableBiometric']);

        Route::get('/me', [C\HomeController::class, 'me']);
        Route::put('/me/locale', [C\HomeController::class, 'locale']);
        Route::get('/home', [C\HomeController::class, 'home']);

        Route::get('/onboarding', [C\OnboardingController::class, 'show']);
        Route::put('/onboarding/personal', [C\OnboardingController::class, 'personal']);
        Route::put('/onboarding/address', [C\OnboardingController::class, 'address']);
        Route::put('/onboarding/kin', [C\OnboardingController::class, 'kin']);
        Route::post('/onboarding/documents', [C\OnboardingController::class, 'documents']);
        Route::post('/onboarding/consents', [C\OnboardingController::class, 'consents']);
        Route::post('/onboarding/verify', [C\OnboardingController::class, 'verify'])->middleware('throttle:10,1');

        Route::middleware('feature:dfs')->group(function () {
            Route::get('/products', [C\ProductController::class, 'index']);
            Route::get('/products/{product}', [C\ProductController::class, 'show']);
            Route::post('/products/{product}/quote', [C\ProductController::class, 'quote']);
            Route::get('/products/{product}/vendors', [C\ProductController::class, 'vendors']);
            Route::get('/products/{product}/vendors/{vendor}/items', [C\ProductController::class, 'items'])->whereNumber('vendor');

            Route::get('/applications', [C\ApplicationController::class, 'index']);
            Route::post('/applications', [C\ApplicationController::class, 'store']);
            Route::prefix('/applications/{application}')->whereNumber('application')->group(function () {
                Route::get('/', [C\ApplicationController::class, 'show']);
                Route::put('/', [C\ApplicationController::class, 'update']);
                Route::post('/guarantors', [C\ApplicationController::class, 'addGuarantor']);
                Route::delete('/guarantors/{guarantor}', [C\ApplicationController::class, 'removeGuarantor'])->whereNumber('guarantor');
                Route::post('/documents', [C\ApplicationController::class, 'uploadDocument']);
                Route::post('/submit', [C\ApplicationController::class, 'submit']);
                Route::post('/objections/{objection}/respond', [C\ApplicationController::class, 'respond'])->whereNumber('objection');
                Route::post('/resubmit', [C\ApplicationController::class, 'resubmit']);
                Route::post('/withdraw', [C\ApplicationController::class, 'withdraw']);
                Route::post('/reapply', [C\ApplicationController::class, 'reapply']);
                Route::post('/kfs/acknowledge', [C\ApplicationController::class, 'acknowledgeKfs']);
                Route::get('/signatures/{signature}/document', [C\ApplicationController::class, 'signatureDocument'])->whereNumber('signature');
                Route::post('/sign/otp', [C\ApplicationController::class, 'sendSignOtp'])->middleware('throttle:api-otp');
                Route::post('/sign', [C\ApplicationController::class, 'sign'])->middleware('throttle:10,1');
                Route::post('/cancel', [C\ApplicationController::class, 'cancel']);
                Route::post('/waive-cooling-off', [C\ApplicationController::class, 'waiveCoolingOff']);
            });

            Route::get('/loans', [C\FinancingController::class, 'index']);
            Route::get('/loans/{loan}', [C\FinancingController::class, 'show'])->whereNumber('loan');
            Route::get('/loans/{loan}/pay', [C\FinancingController::class, 'payOptions'])->whereNumber('loan');
            Route::post('/loans/{loan}/payments', [C\FinancingController::class, 'pay'])->whereNumber('loan')->middleware('throttle:money');
            Route::get('/repayments', [C\FinancingController::class, 'repayments']);
            Route::get('/repayments/{payment}', [C\FinancingController::class, 'payment'])->whereNumber('payment');
            Route::post('/repayments/{payment}/inquire', [C\FinancingController::class, 'inquire'])->whereNumber('payment');
            Route::post('/repayments/{payment}/simulate', [C\FinancingController::class, 'simulate'])->whereNumber('payment');
            Route::get('/repayments/{payment}/receipt', [C\FinancingController::class, 'receipt'])->whereNumber('payment');
        });

        Route::middleware('feature:wallet')->prefix('wallet')->group(function () {
            Route::get('/', [C\WalletController::class, 'show']);
            Route::post('/activate', [C\WalletController::class, 'activate']);
            Route::post('/top-ups', [C\WalletController::class, 'topUp'])->middleware('throttle:money');
            Route::post('/transfers/lookup', [C\WalletController::class, 'lookupRecipient']);
            Route::post('/transfers', [C\WalletController::class, 'transfer'])->middleware('throttle:money');
            Route::post('/withdrawals', [C\WalletController::class, 'withdraw'])->middleware('throttle:money');
            Route::get('/billers', [C\WalletController::class, 'billers']);
            Route::post('/bills/inquiry', [C\WalletController::class, 'billInquiry'])->middleware('throttle:20,1');
            Route::post('/bills/pay', [C\WalletController::class, 'payBill'])->middleware('throttle:money');
            Route::get('/bills', [C\WalletController::class, 'billHistory']);
            Route::get('/merchants', [C\WalletController::class, 'merchants']);
            Route::post('/merchants/lookup', [C\WalletController::class, 'merchantLookup'])->middleware('throttle:30,1');
            Route::post('/merchant-payments', [C\WalletController::class, 'payMerchant'])->middleware('throttle:money');
            Route::post('/transactions/{transaction}/inquire', [C\WalletController::class, 'inquire'])->whereNumber('transaction');
            Route::post('/transactions/{transaction}/simulate', [C\WalletController::class, 'simulate'])->whereNumber('transaction');
            Route::put('/pin', [C\WalletController::class, 'setPin'])->middleware('throttle:10,1');
            Route::post('/pin/reset', [C\WalletController::class, 'pinResetStart'])->middleware('throttle:api-otp');
            Route::post('/pin/reset/confirm', [C\WalletController::class, 'pinResetConfirm'])->middleware('throttle:10,1');
            Route::put('/limits', [C\WalletController::class, 'updateLimit']);
            Route::get('/bank-accounts', [C\WalletController::class, 'bankAccounts']);
            Route::post('/bank-accounts', [C\WalletController::class, 'linkBankAccount'])->middleware('throttle:10,1');
            Route::delete('/bank-accounts/{account}', [C\WalletController::class, 'unlinkBankAccount'])->whereNumber('account');
            Route::post('/bank-accounts/{account}/default', [C\WalletController::class, 'defaultBankAccount'])->whereNumber('account');
        });

        Route::get('/transactions', [C\AccountController::class, 'transactions']);
        Route::get('/transactions/{transaction}', [C\AccountController::class, 'transaction'])->whereNumber('transaction');

        Route::get('/documents', [C\AccountController::class, 'documents']);
        Route::post('/documents', [C\AccountController::class, 'uploadDocument'])->middleware('throttle:20,1');
        Route::get('/documents/{document}/file', [C\AccountController::class, 'downloadDocument'])->whereNumber('document');

        Route::get('/notifications', [C\AccountController::class, 'notifications']);
        Route::post('/notifications/read-all', [C\AccountController::class, 'readAllNotifications']);
        Route::post('/notifications/{notification}/read', [C\AccountController::class, 'readNotification'])->whereUuid('notification');

        Route::get('/support', [C\AccountController::class, 'complaints']);
        Route::get('/support/subjects', [C\AccountController::class, 'complaintSubjects']);
        Route::post('/support/complaints', [C\AccountController::class, 'openComplaint'])->middleware('throttle:10,1');
        Route::get('/support/complaints/{complaint}', [C\AccountController::class, 'complaint'])->whereNumber('complaint');
        Route::post('/support/complaints/{complaint}/messages', [C\AccountController::class, 'replyComplaint'])->whereNumber('complaint')->middleware('throttle:20,1');

        Route::get('/profile', [C\AccountController::class, 'profile']);
        Route::put('/profile/contact', [C\AccountController::class, 'updateContact']);
        Route::post('/profile/contact-change', [C\AccountController::class, 'startContactChange'])->middleware('throttle:api-otp');
        Route::post('/profile/contact-change/confirm', [C\AccountController::class, 'confirmContactChange']);
        Route::post('/profile/corrections', [C\AccountController::class, 'requestCorrection']);
        Route::post('/profile/consents/{type}', [C\AccountController::class, 'grantConsent']);
        Route::delete('/profile/consents/{type}', [C\AccountController::class, 'withdrawConsent']);
        Route::put('/profile/password', [C\AccountController::class, 'changePassword'])->middleware('throttle:10,1');

        Route::get('/devices', [C\AccountController::class, 'devices']);
        Route::put('/devices/current', [C\AccountController::class, 'updateCurrentDevice']);
        Route::delete('/devices/{device}', [C\AccountController::class, 'revokeDevice'])->whereNumber('device');
    });
});
