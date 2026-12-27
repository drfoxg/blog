<?php

use App\Services\Fiontech\ContactIntake;
use App\Services\Fiontech\Subscriptions;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote')->hourly();

Artisan::command('fiontech:deliver-pending', function () {
    $now = now();
    DB::table('fiontech_deliveries')->where('status', 'processing')->where('locked_until', '<=', $now)->where('attempts', '>=', 3)->update(['status' => 'failed']);
    DB::table('fiontech_deliveries')->where('attempts', '<', 3)->where('available_at', '<=', $now)->where(function ($query) use ($now) {
        $query->where('status', 'pending')->orWhere(fn ($q) => $q->where('status', 'processing')->where('locked_until', '<=', $now));
    })->orderBy('id')->limit(100)->pluck('id')->each(fn ($id) => ContactIntake::dispatch($id));
});

Artisan::command('fiontech:expire-pending', function () {
    DB::table('fiontech_subscriptions')->where('status', 'pending')->where('expires_at', '<=', now())->delete();
});

Artisan::command('fiontech:unsubscribe', function () {
    $email = $this->secret('Email для отказа от рассылки');
    if (is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL)) {
        app(Subscriptions::class)->unsubscribe($email, true);
    }
    $this->info('Запрос обработан.');
});

Schedule::command('fiontech:deliver-pending')->everyMinute()->withoutOverlapping();
Schedule::command('fiontech:expire-pending')->hourly()->withoutOverlapping();
