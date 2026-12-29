<?php

namespace App\Console\Commands;

use App\Services\Fiontech\Subscriptions;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ExportSubscriptionConsents extends Command
{
    protected $signature = 'fiontech:consent-export {email?} {--history : Только показать историю без записи файлов}';

    protected $description = 'Выгрузить редакции согласий подписчика и журнал действий в закрытый каталог';

    public function handle(): int
    {
        $email = trim((string) ($this->argument('email') ?? $this->secret('Email подписчика')));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error('Укажите корректный email.');

            return self::FAILURE;
        }

        return DB::transaction(fn () => $this->export($email));
    }

    private function export(string $email): int
    {
        $snapshot = (function () use ($email) {
            $subscriber = DB::table('fiontech_subscriptions')->where('email_hash', Subscriptions::emailHash($email))
                ->sharedLock()->first(['id', 'status'])
            ;
            if (!$subscriber) {
                return null;
            }
            $events = DB::table('fiontech_subscription_events')->where('subscription_id', $subscriber->id)
                ->orderBy('id')->get(['purpose', 'version', 'action', 'source', 'occurred_at'])
            ;
            $documents = DB::table('fiontech_consent_documents as d')->whereExists(function ($query) use ($subscriber) {
                $query->selectRaw('1')->from('fiontech_subscription_events as e')
                    ->where('e.subscription_id', $subscriber->id)->whereColumn('e.purpose', 'd.purpose')
                    ->whereColumn('e.version', 'd.version')
                ;
            })->orderBy('d.id')->get();

            return compact('subscriber', 'events', 'documents');
        })();
        if (null === $snapshot) {
            $this->error('Подписка отсутствует.');

            return self::FAILURE;
        }
        ['subscriber' => $subscriber, 'events' => $events, 'documents' => $documents] = $snapshot;
        if ($this->option('history')) {
            $this->table(['Назначение', 'Редакция', 'Действие', 'Источник', 'Время сервера'], $events->map(fn ($e) => (array) $e)->all());

            return self::SUCCESS;
        }

        $folder = 'consent-exports/'.Str::uuid();
        $disk = Storage::disk('local');
        $manifest = ['email' => mb_strtolower($email), 'status' => $subscriber->status, 'exported_at' => now()->toIso8601String(), 'events' => $events, 'documents' => []];

        try {
            foreach ($documents as $doc) {
                if (!hash_equals($doc->sha256, hash('sha256', $doc->document))) {
                    throw new \RuntimeException('Повреждён архивный текст.');
                }
                $file = 'document-'.$doc->id.'.html';
                if (!$disk->put($folder.'/'.$file, $doc->document, 'private')) {
                    throw new \RuntimeException('Ошибка записи HTML.');
                }
                $manifest['documents'][] = ['file' => $file, 'purpose' => $doc->purpose, 'version' => $doc->version,
                    'sha256' => $doc->sha256, 'laws' => null === $doc->legal_basis ? null : json_decode($doc->legal_basis, true, flags: JSON_THROW_ON_ERROR)];
                if (null === $doc->legal_basis) {
                    $this->warn('Для архивной редакции отсутствует проверенная правовая справка.');
                }
            }
            foreach ($events as $event) {
                if (null !== $event->version && !$documents->contains(fn ($doc) => $doc->purpose === $event->purpose && $doc->version === $event->version)) {
                    throw new \RuntimeException('Отсутствует текст редакции из истории.');
                }
            }
            if (!$disk->put($folder.'/metadata.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), 'private')) {
                throw new \RuntimeException('Ошибка записи метаданных.');
            }
        } catch (\Throwable $error) {
            $disk->deleteDirectory($folder);
            $this->error($error->getMessage());

            return self::FAILURE;
        }
        $this->info($disk->path($folder));

        return self::SUCCESS;
    }
}
