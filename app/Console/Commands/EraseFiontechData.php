<?php

namespace App\Console\Commands;

use App\Services\Fiontech\Subscriptions;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class EraseFiontechData extends Command
{
    protected $signature = 'fiontech:erase {email?} {--received-at= : UTC, YYYY-MM-DD HH:MM:SS} {--apply} {--pending} {--close=} {--external-verified}';

    protected $description = 'Полный отзыв для проверенного обращения. По умолчанию только просмотр';

    public function handle(): int
    {
        $cases = DB::table('fiontech_erasure_cases');
        if ($this->option('pending')) {
            foreach ($cases->whereNull('closed_at')->orderBy('received_at')->get() as $case) {
                $this->line($case->id.' | UTC deadline '.Carbon::parse($case->received_at, 'UTC')->addDays(30)->toDateTimeString()
                    .' | DB '.($case->database_erased_at ?? 'pending').' | exports '.($case->exports_erased_at ?? 'pending'));
            }

            return self::SUCCESS;
        }
        if ($id = $this->option('close')) {
            if (!$this->option('external-verified') || !Str::isUuid($id)) {
                $this->error('Проверьте почту, внешние копии и оформление акта. Требуется --external-verified.');

                return self::FAILURE;
            }
            $changed = $cases->where('id', $id)->whereNotNull('exports_erased_at')->whereNull('closed_at')
                ->update(['subject_hash' => null, 'closed_at' => now()])
            ;
            if (!$changed && !DB::table('fiontech_erasure_cases')->where('id', $id)->whereNotNull('closed_at')->exists()) {
                $this->error('Нет готового к закрытию обращения.');

                return self::FAILURE;
            }
            $this->info('Проверка оператором зарегистрирована.');

            return self::SUCCESS;
        }
        $email = mb_strtolower(trim((string) ($this->argument('email') ?? $this->secret('Email из проверенного обращения'))));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error('Нужен корректный email.');

            return self::FAILURE;
        }
        $hash = Subscriptions::emailHash($email);
        $case = $cases->where('subject_hash', $hash)->first();
        $received = $case->received_at ?? $this->option('received-at');
        if ($this->option('apply') && (!$received || !Carbon::hasFormat($received, 'Y-m-d H:i:s') || Carbon::parse($received, 'UTC')->isFuture())) {
            $this->error('Укажите фактическое время получения обращения в UTC через --received-at.');

            return self::FAILURE;
        }
        $contactIds = [];
        foreach (DB::table('fiontech_contacts')->orderBy('id')->lazyById() as $contact) {
            $payload = json_decode(Crypt::decryptString($contact->payload), true, flags: JSON_THROW_ON_ERROR);
            if (mb_strtolower(trim($payload['email'] ?? '')) === $email && (!$received || $contact->created_at <= $received)) {
                $contactIds[] = $contact->id;
            }
        }
        $this->line('Заявки с этим email в поле формы: '.(implode(', ', $contactIds) ?: 'нет'));
        if (!$this->option('apply')) {
            $this->info('Только просмотр. Перед удалением проверьте принадлежность заявок и основания хранения.');

            return self::SUCCESS;
        }
        DB::table('fiontech_erasure_cases')->insertOrIgnore(['id' => (string) Str::uuid(), 'subject_hash' => $hash, 'received_at' => $received]);
        $id = DB::table('fiontech_erasure_cases')->where('subject_hash', $hash)->value('id');
        $this->line('Case '.$id);
        DB::transaction(function () use ($id, $contactIds, $hash) {
            $case = DB::table('fiontech_erasure_cases')->where('id', $id)->lockForUpdate()->first();
            if ($case->database_erased_at) {
                return;
            }
            $subscription = DB::table('fiontech_subscriptions')->where('email_hash', $hash)
                ->where('created_at', '<=', $case->received_at)->lockForUpdate()->first()
            ;
            $jobs = DB::table('fiontech_deliveries')->where(function ($q) use ($contactIds, $subscription) {
                $q->whereIn('contact_id', $contactIds);
                if ($subscription) {
                    $q->orWhere('subscription_id', $subscription->id);
                }
            })->lockForUpdate()->get(['id', 'status', 'locked_until']);
            if ($jobs->contains(fn ($row) => 'processing' === $row->status && $row->locked_until >= now()->toDateTimeString())) {
                throw new \RuntimeException('Доставка уже выполняется. Повторите команду после завершения.');
            }
            if ($subscription) {
                DB::table('fiontech_subscriptions')->where('id', $subscription->id)->delete();
            }
            DB::table('fiontech_contacts')->whereIn('id', $contactIds)->delete();
            DB::table('fiontech_erasure_cases')->where('id', $id)->update(['database_erased_at' => now()]);
        }, 3);
        $disk = Storage::disk('local');
        foreach ($disk->directories('consent-exports') as $folder) {
            $manifest = json_decode((string) $disk->get($folder.'/metadata.json'), true, flags: JSON_THROW_ON_ERROR);
            if (!isset($manifest['email'])) {
                throw new \RuntimeException('Проверьте неполную выгрузку.');
            }
            if (mb_strtolower(trim($manifest['email'])) === $email && !$disk->deleteDirectory($folder)) {
                throw new \RuntimeException('Не удалось удалить выгрузку. Повторите команду.');
            }
        }
        DB::table('fiontech_erasure_cases')->where('id', $id)->whereNull('exports_erased_at')->update(['exports_erased_at' => now()]);
        $this->info('База и локальные выгрузки обработаны. Проверьте внешние копии до закрытия обращения.');

        return self::SUCCESS;
    }
}
