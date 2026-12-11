<?php

use Elcreator\aPaywall\Downloads\LinkSigner;
use Elcreator\aPaywall\Http\CreditController;
use Elcreator\aPaywall\Http\DownloadController;
use Illuminate\Support\Facades\Route;

// Session and CSRF through the site's web middleware, as sCommerce's own routes.
Route::middleware('web')->group(static function (): void {
    // The right is checked on every request; a link only proves the site issued it.
    Route::get('paywall/download/{token}', static fn (#[\SensitiveParameter] string $token) => app(DownloadController::class)($token))
        ->where('token', LinkSigner::PATTERN)
        ->name('aPaywall.download');

    // Spending a credit is part of the sale: off, only the download route (the gate) stays.
    if (config('cms.settings.aPaywall.enabled', true)) {
        Route::post('paywall/credit', static fn () => app(CreditController::class)(request()->all()))
            ->name('aPaywall.credit');
    }
});
