<?php

namespace App\Providers;

use App\Services\Fiontech\Subscriptions;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void {}

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // для всех моделей, для все полей $protected = [null]
        Model::unguard();
        // убрать обертку "data": {...}
        JsonResource::withoutWrapping();

        RateLimiter::for('fiontech-email-unsubscribe', function (Request $request): array {
            $limits = [Limit::perMinute(10)->by('ip:'.$request->ip())];
            $email = $request->json('email');
            if (is_string($email) && '' !== trim($email) && strlen($email) <= 1020) {
                $limits[] = Limit::perMinutes(15, 3)->by('address:'.Subscriptions::emailHash($email));
            }

            return $limits;
        });
    }
}
