<?php

namespace App\Http\Controllers\Api\V2;

use App\Http\Controllers\Controller;
use App\Services\Fiontech\ConsentDocuments;
use App\Services\Fiontech\LinkOrigins;
use App\Services\Fiontech\Subscriptions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PrivacyController extends Controller
{
    public function settings(Request $request)
    {
        $test = ConsentDocuments::testMode();
        $trusted = $test || 'https://fiontech.ru' === $request->headers->get('Origin');

        return response()->json([
            'contact' => $trusted && ConsentDocuments::enabled('contact'),
            'subscription' => $trusted && ConsentDocuments::enabled('subscription'),
            'analytics' => $trusted && ConsentDocuments::enabled('analytics'),
            'analytics_mode' => $test ? 'local' : 'real',
            'versions' => config('fiontech.versions'),
        ])->header('Cache-Control', 'no-store');
    }

    public function analytics(Request $request)
    {
        if (!ConsentDocuments::testMode() && 'https://fiontech.ru' !== $request->headers->get('Origin')) {
            return response()->json(['accepted' => false], 403);
        }
        $data = $request->validate(['action' => 'required|in:accept,verify,revoke', 'version' => 'required|string|max:80', 'receipt' => 'nullable|regex:/^[a-f0-9]{64}$/D']);

        try {
            if ('accept' === $data['action']) {
                if (!ConsentDocuments::enabled('analytics') || $data['version'] !== ConsentDocuments::version('analytics')) {
                    return response()->json(['accepted' => false], 422);
                }
                $token = bin2hex(random_bytes(32));
                $expires = now()->addDays(180);
                DB::transaction(function () use ($token, $expires) {
                    $version = ConsentDocuments::archive('analytics');
                    DB::table('fiontech_analytics_receipts')->insert(['key_hash' => hash('sha256', $token), 'version' => $version, 'accepted_at' => now(), 'expires_at' => $expires]);
                });

                return response()->json(['accepted' => true, 'receipt' => $token, 'expires' => $expires->getTimestampMs()], 201)->header('Cache-Control', 'no-store');
            }
            $query = DB::table('fiontech_analytics_receipts')->where('key_hash', hash('sha256', $data['receipt'] ?? ''));
            if ('revoke' === $data['action']) {
                $query->whereNull('revoked_at')->update(['revoked_at' => now()]);

                return response()->json(['accepted' => false])->header('Cache-Control', 'no-store');
            }
            if (ConsentDocuments::enabled('analytics')) {
                ConsentDocuments::archive('analytics');
            }
            $valid = ConsentDocuments::enabled('analytics') && $data['version'] === ConsentDocuments::version('analytics')
                && $query->where('version', $data['version'])->whereNull('revoked_at')->where('expires_at', '>', now())->exists();

            return response()->json(['accepted' => $valid])->header('Cache-Control', 'no-store');
        } catch (\Throwable) {
            Log::warning('Fiontech analytics receipt unavailable');

            return response()->json(['accepted' => false], 503);
        }
    }

    public function confirm(Request $request, Subscriptions $subscriptions)
    {
        $data = $request->validate(['token' => 'required|regex:/^[a-f0-9]{64}$/D', 'version' => 'required|string|max:80']);

        try {
            $token = $subscriptions->confirm($data['token'], $data['version']);

            return response()->json(['accepted' => null !== $token, 'unsubscribe' => $token], null === $token ? 422 : 200)->header('Cache-Control', 'no-store');
        } catch (\Throwable) {
            return response()->json(['accepted' => false], 503);
        }
    }

    public function unsubscribe(Request $request, Subscriptions $subscriptions)
    {
        $data = $request->validate(['token' => 'required|regex:/^[a-f0-9]{64}$/D']);

        try {
            $accepted = $subscriptions->unsubscribe($data['token']);

            return response()->json(['accepted' => $accepted], $accepted ? 200 : 422)->header('Cache-Control', 'no-store');
        } catch (\Throwable) {
            return response()->json(['accepted' => false], 503);
        }
    }

    public function confirmPage()
    {
        if (!ConsentDocuments::enabled('subscription')) {
            abort(404);
        }

        return $this->page(ConsentDocuments::text('advertising'), 'confirm', 'Согласен получать рекламу', ConsentDocuments::version('advertising'));
    }

    public function unsubscribePage()
    {
        $document = '<!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Отписаться от писем Fiontech</title></head><body><main><h1>Отказ от рекламных писем Fiontech</h1><p>Нажмите кнопку, чтобы прекратить рекламную рассылку.</p></main><footer><p>© 2024–'.date('Y').' Анатолий Борисов. Все права защищены.</p><p>г. Пенза, ул. Центральная 1В.</p><p>+7 (964) 871-96-53</p><a href="/#cookie-settings">Настройки cookie</a> · <a href="/privacy/">Политика обработки персональных данных</a></footer></body></html>';

        return $this->page($document, 'unsubscribe', 'Отписаться', '');
    }

    private function page(string $document, string $action, string $label, string $version)
    {
        $version = json_encode($version, JSON_HEX_TAG | JSON_THROW_ON_ERROR);
        $script = <<<HTML
            <style>#subscription-action{margin:24px auto;padding:16px;width:min(760px,100% - 40px);font:16px/1.5 Arial}#subscription-action button{padding:14px;border:0;border-radius:8px;background:#081e36;color:white;font:inherit}#subscription-action button:focus-visible{outline:3px solid #0076a0}#subscription-result{margin-top:12px}</style>
            <section id="subscription-action"><button type="button" disabled>{$label}</button><p role="status" id="subscription-result"></p><a id="unsubscribe-link" hidden>Отписаться</a></section>
            <script>
            const token=location.hash.slice(1),button=document.querySelector('#subscription-action button'),result=document.querySelector('#subscription-result');
            if (/^[a-f0-9]{64}$/.test(token)) { button.disabled=false; history.replaceState(null,'',location.pathname); }
            else result.textContent='Ссылка недействительна или устарела. Подписка не оформлена.';
            button.onclick=async()=>{button.disabled=true;try{const r=await fetch(location.pathname,{method:'POST',headers:{'Content-Type':'application/json','Accept':'application/json'},body:JSON.stringify({token,version:{$version}}),credentials:'omit'});const d=await r.json();if(r.ok&&d.accepted){result.textContent='{$action}'==='confirm'?'Подписка подтверждена. Отписаться можно в каждом письме.':'Вы отписались от рекламных писем Fiontech';if(d.unsubscribe){const link=document.querySelector('#unsubscribe-link');link.href='unsubscribe#'+d.unsubscribe;link.hidden=false;}}else{result.textContent='Ссылка недействительна или устарела. Подписка не оформлена.';if(r.status>=500)button.disabled=false;}}catch{result.textContent='Не удалось подтвердить действие. Повторите попытку.';button.disabled=false;}};
            </script>
            HTML;
        // Rewrite only anchor href attributes. Preserve the document's encoded path,
        // query and fragment, and leave actual Laravel actions relative.
        $base = LinkOrigins::trusted(config('app.frontend_url'), 'https://fiontech.ru') ?? 'https://fiontech.ru';
        $pattern = <<<'REGEX'
            ~(<a\b(?:[^<>"']|"[^"]*"|'[^']*')*?\s+href\s*=\s*)(["'])(/(?!/)(?:(?!\2).)*?)\2~is
            REGEX;
        $document = preg_replace_callback($pattern, static function (array $match) use ($base) {
            return $match[1].$match[2].$base.$match[3].$match[2];
        }, $document);
        // Insert the action after the full text, before its footer.
        $document = str_replace('</main>', $script.'</main>', $document);

        return response($document)->header('Content-Type', 'text/html; charset=UTF-8')->header('Referrer-Policy', 'no-referrer')->header('Cache-Control', 'no-store')->header('X-Robots-Tag', 'noindex, nofollow');
    }
}
