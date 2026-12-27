<?php

use App\Services\Fiontech\ContactIntake;
use App\Services\Fiontech\Subscriptions;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('fiontech:deliver-pending', function () {
    $start = hrtime(true);
    $now = now();
    $failed = DB::table('fiontech_deliveries')->where('status', 'processing')
        ->where('locked_until', '<=', $now)->where('attempts', '>=', 3)->update(['status' => 'failed'])
    ;
    $due = DB::table('fiontech_deliveries')->where('attempts', '<', 3)->where('available_at', '<=', $now)
        ->orderBy('available_at')->orderBy('id')
    ;
    $rows = (clone $due)->where('status', 'processing')->where('locked_until', '<=', $now)
        ->limit(100)->get(['id', 'kind'])
    ;
    if ($rows->count() < 100) {
        $rows = $rows->concat($due->where('status', 'pending')->limit(100 - $rows->count())->get(['id', 'kind']));
    }
    $queued = 0;
    foreach ($rows as $row) {
        $queued += (int) ContactIntake::dispatch($row->id, $row->kind);
    }
    Cache::put('fiontech:scheduler:deliver', [
        'started' => $now->toIso8601String(), 'finished' => now()->toIso8601String(),
        'duration_ms' => round((hrtime(true) - $start) / 1e6, 2),
        'selected' => $rows->count(), 'queued' => $queued, 'failed' => $failed,
    ], 180);
});

Artisan::command('fiontech:expire-pending', function () {
    $start = hrtime(true);
    $now = now();
    $count = DB::table('fiontech_subscriptions')->where('status', 'pending')->where('expires_at', '<=', $now)
        ->update(['status' => 'expired', 'confirm_secret' => null, 'confirm_hash' => null, 'updated_at' => $now])
    ;
    Cache::put('fiontech:scheduler:expire', [
        'started' => $now->toIso8601String(), 'finished' => now()->toIso8601String(),
        'duration_ms' => round((hrtime(true) - $start) / 1e6, 2), 'expired' => $count,
    ], 7200);
});

Artisan::command('fiontech:scheduler-status', function () {
    $pending = DB::table('fiontech_deliveries')->where('status', 'pending');
    $this->line(json_encode([
        'deliver' => Cache::get('fiontech:scheduler:deliver'),
        'expire' => Cache::get('fiontech:scheduler:expire'),
        'pending' => $pending->count(), 'oldest' => $pending->min('available_at'),
        'failed' => DB::table('fiontech_deliveries')->where('status', 'failed')->count(),
        'failed_jobs' => DB::table('failed_jobs')->count(),
        'queued' => Queue::size(),
    ], JSON_THROW_ON_ERROR));
});

Artisan::command('fiontech:unsubscribe', function () {
    $email = $this->secret('Email для отказа от рассылки');
    if (is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL)) {
        app(Subscriptions::class)->unsubscribe($email, true);
    }
    $this->info('Запрос обработан.');
});

Schedule::command('fiontech:deliver-pending')->everyMinute()->withoutOverlapping(5);
Schedule::command('fiontech:expire-pending')->hourly()->withoutOverlapping(5);
