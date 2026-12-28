<?php

namespace App\Services\Fiontech;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

class NewsDigest
{
    public static function items(): array
    {
        $articles = json_decode(file_get_contents(storage_path('app/private/fiontech-ai-news.json')), true, 512, JSON_THROW_ON_ERROR);
        $items = [];
        foreach ($articles as $article) {
            foreach ($article['paragraphs'] as $index => $paragraph) {
                $items[$index][] = $paragraph + ['source' => $article['source'], 'url' => $article['url'], 'date' => $article['date']];
            }
        }
        $items = array_merge(...$items);
        if (!$items) {
            throw new \RuntimeException('Empty news digest');
        }

        return $items;
    }

    // Enqueue inside the subscription transaction. Retries reuse the encrypted snapshot.
    public static function enqueue(int $subscription, string $token): int
    {
        $items = self::items();
        $cursor = DB::table('fiontech_news_cursor')->where('id', 1);
        $position = $cursor->lockForUpdate()->sole()->position % count($items);
        $cursor->update(['position' => ($position + 1) % count($items)]);
        $payload = json_encode(['token' => $token, 'item' => $items[$position]], JSON_THROW_ON_ERROR);
        $id = DB::table('fiontech_deliveries')->insertGetId([
            'kind' => 'test-news', 'subscription_id' => $subscription, 'available_at' => now(),
            'secret' => Crypt::encryptString($payload),
        ]);
        DB::afterCommit(fn () => ContactIntake::dispatch($id));

        return $id;
    }
}
