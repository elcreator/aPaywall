<?php

use Elcreator\aPaywall\Downloads\LinkSigner;
use Elcreator\aPaywall\Http\CreditController;
use Elcreator\aPaywall\Http\DownloadController;
use Illuminate\Support\Facades\Route;

// Session and CSRF through the site's web middleware, as sCommerce's own routes.
Route::middleware('web')->group(static function (): void {
    // The right is checked on every request; a link only proves the site issued it.
    Route::get('paywall/download/{token}', static fn (#[\SensitiveParameter] string $token) => app(DownloadController::class)($token, request()))
        ->where('token', LinkSigner::PATTERN)
        ->name('aPaywall.download');

    // Credits already bought are a paid entitlement: spent also when the package is off.
    Route::post('paywall/credit', static fn () => app(CreditController::class)(request()->all()))
        ->name('aPaywall.credit');
});
