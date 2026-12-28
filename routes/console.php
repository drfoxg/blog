<?php

use App\Services\Fiontech\ConsentDocuments;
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
        ->where('locked_until', '<=', $now)->where('attempts', '>=', 3)->update(['status' => 'failed', 'secret' => null])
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

Artisan::command('fiontech:subscription-test {email} {--yes : Подтвердить отправку на свой тестовый адрес}', function () {
    $email = trim($this->argument('email'));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254 || !ConsentDocuments::enabled('mail')
        || !ConsentDocuments::enabled('subscription') || !$this->option('yes')) {
        $this->error('Проверьте email, доступность подписки и почты. Для своего адреса укажите --yes.');

        return 1;
    }
    $id = DB::transaction(fn () => app(Subscriptions::class)->request($email, true));
    if (null === $id) {
        $this->error('Для адреса уже есть активная или ожидающая подписка. Используйте другой тестовый адрес.');

        return 1;
    }
    $queued = ContactIntake::dispatch($id);
    $this->info("Доставка #{$id}. ".($queued ? 'Передано в очередь.' : 'Ожидает повторной обработки планировщиком.'));

    return $queued ? 0 : 1;
})->purpose('Отправить тестовое подтверждение и после согласия одно тестовое новостное письмо');

Artisan::command('fiontech:news-test {email} {--yes : Отправить одну новость на свой тестовый адрес}', function () {
    $email = trim($this->argument('email'));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254 || !ConsentDocuments::enabled('mail')
        || !ConsentDocuments::enabled('subscription') || !$this->option('yes')) {
        $this->error('Проверьте email, доступность почты и подписки. Для своего адреса укажите --yes.');

        return 1;
    }
    $id = app(Subscriptions::class)->sendTestNews($email);
    if (null === $id) {
        $this->error('Нужна активная тестовая подписка с действующими согласиями.');

        return 1;
    }
    $this->info("Доставка #{$id}. Новость поставлена на отправку.");

    return 0;
})->purpose('Отправить следующую новость AI активному тестовому подписчику');

Artisan::command('fiontech:subscription-reset {email} {--yes : Удалить подписку, события согласия и доставки}', function () {
    $email = trim($this->argument('email'));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) {
        $this->error('Укажите один корректный email.');

        return 1;
    }

    $hash = Subscriptions::emailHash($email);

    return DB::transaction(function () use ($hash) {
        $query = DB::table('fiontech_subscriptions')->where('email_hash', $hash);
        $subscription = $query->lockForUpdate()->first(['id', 'status']);
        if (!$subscription) {
            $this->info('Подписка отсутствует.');

            return 0;
        }
        $events = DB::table('fiontech_subscription_events')->where('subscription_id', $subscription->id);
        $deliveries = DB::table('fiontech_deliveries')->where('subscription_id', $subscription->id);
        $rows = $deliveries->lockForUpdate()->get(['status', 'contact_id']);
        $this->line("Статус: {$subscription->status}. Событий: {$events->count()}. Доставок: {$rows->count()}.");
        if (!$this->option('yes')) {
            $this->info('Только просмотр. Для удаления добавьте --yes.');

            return 0;
        }
        if ($rows->contains(fn ($row) => 'processing' === $row->status || null !== $row->contact_id)) {
            $this->error('Удаление остановлено: доставка обрабатывается или связана с заявкой.');

            return 1;
        }
        // Foreign keys cascade only to the selected subscription's events and deliveries.
        if (1 !== $query->where('id', $subscription->id)->delete() || $events->exists() || $deliveries->exists()) {
            throw new RuntimeException('Не удалось проверить очистку подписки.');
        }
        $this->info('Подписка, события и доставки удалены.');

        return 0;
    });
})->purpose('Очистить подписку одного тестового адреса. Без --yes только просмотр');

Artisan::command('fiontech:unsubscribe', function () {
    $email = $this->secret('Email для отказа от рассылки');
    if (is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL)) {
        app(Subscriptions::class)->unsubscribe($email, true);
    }
    $this->info('Запрос обработан.');
});

Schedule::command('fiontech:deliver-pending')->everyMinute()->withoutOverlapping(5);
Schedule::command('fiontech:expire-pending')->hourly()->withoutOverlapping(5);
