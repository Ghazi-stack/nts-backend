<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use App\Models\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Store localization settings are cached per request / queued job
        // only (scoped), so a long-running worker never keeps stale ones.
        $this->app->scoped(\App\Services\StoreLocalization::class);
        // Settings > Miscellaneous (admin email, SMTP, purchasing, reviews):
        // same per-request / per-job cache.
        $this->app->scoped(\App\Services\StoreMiscellaneousSettings::class);
        // Offline payment method names: read once per store per request.
        $this->app->scoped(\App\Services\PaymentMethodLabels::class);
        // Order money display precision: one currency lookup per store and code per request.
        $this->app->scoped(\App\Support\OrderMoney::class);
        // The store's global FedEx account: looked up once per request.
        $this->app->scoped(\App\Services\FedEx\FedexAccountService::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);

        // Settings > Order notifications: email the customer when an order's
        // status changes to a checked status, whatever code path changed it.
        \App\Models\Order::observe(\App\Observers\OrderStatusNotificationObserver::class);
        \App\Models\Order::observe(\App\Observers\GiftCertificateActivationObserver::class);
        \App\Models\Payment::observe(\App\Observers\GiftCertificateActivationObserver::class);

        // Queued import chunk jobs read only their own rows of an .xlsx
        // instead of the whole sheet (IC-03). Other reads are unchanged.
        \PhpOffice\PhpSpreadsheet\IOFactory::registerReader(
            \PhpOffice\PhpSpreadsheet\IOFactory::READER_XLSX,
            \App\Support\ChunkedXlsxReader::class
        );
    }
}
