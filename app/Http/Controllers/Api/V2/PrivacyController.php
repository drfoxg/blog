<?php

namespace App\Http\Controllers\Api\V2;

use App\Http\Controllers\Controller;
use App\Services\Fiontech\ConsentDocuments;
use App\Services\Fiontech\LinkOrigins;
use App\Services\Fiontech\Subscriptions;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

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

    public function renew(Request $request, Subscriptions $subscriptions)
    {
        $data = $request->validate(['token' => 'required|regex:/^[a-f0-9]{64}$/D', 'mail_version' => 'required|string|max:80']);

        try {
            $accepted = $subscriptions->renew($data['token'], $data['mail_version']);

            return response()->json(['accepted' => $accepted], $accepted ? 200 : 422);
        } catch (\Throwable) {
            return response()->json(['accepted' => false], 503);
        }
    }

    public function confirm(Request $request, Subscriptions $subscriptions)
    {
        $data = $request->validate(['token' => 'required|regex:/^[a-f0-9]{64}$/D', 'version' => 'required|string|max:80', 'renewal' => 'nullable|regex:/^[a-f0-9]{64}$/D']);

        try {
            $token = $subscriptions->confirm($data['token'], $data['version'], $data['renewal'] ?? null);

            return response()->json(['accepted' => null !== $token, 'unsubscribe' => $token], null === $token ? 422 : 200)->header('Cache-Control', 'no-store');
        } catch (\Throwable) {
            return response()->json(['accepted' => false], 503);
        }
    }

    public function unsubscribe(Request $request, Subscriptions $subscriptions)
    {
        $data = $request->validate(['token' => 'required|regex:/^[a-f0-9]{64}$/D']);

        try {
            $changed = $subscriptions->revoke($data['token']);

            return response()->json(['accepted' => null !== $changed, 'changed' => true === $changed], null === $changed ? 422 : 200)->header('Cache-Control', 'no-store');
        } catch (\Throwable) {
            return response()->json(['accepted' => false], 503);
        }
    }

    public function unsubscribeByEmail(Request $request, Subscriptions $subscriptions)
    {
        $data = Validator::make($request->json()->all(), ['email' => 'required|string|max:255|email:rfc'])->validate();

        try {
            $subscriptions->revoke($data['email'], byEmail: true, source: 'public-email-form');

            return response()->json(['accepted' => true]);
        } catch (\Throwable) {
            Log::warning('Fiontech email unsubscribe unavailable');

            return response()->json(['accepted' => false], 503);
        }
    }

    public function oneClick(Request $request, Subscriptions $subscriptions)
    {
        $ticket = $request->query->all()['ticket'] ?? null;
        if (!is_string($ticket) || '' === $ticket || strlen($ticket) > 1024 || base64_encode(base64_decode($ticket, true) ?: '') !== $ticket
            || 'One-Click' !== ($request->request->all()['List-Unsubscribe'] ?? null)
            || !in_array($request->getContentTypeFormat(), ['form', 'multipart'], true)) {
            return response()->noContent(400);
        }

        try {
            $value = Crypt::decryptString($ticket);
        } catch (DecryptException) {
            return response()->noContent(400);
        }
        if (!preg_match('/^unsubscribe:([a-f0-9]{64})$/D', $value, $matches)) {
            return response()->noContent(400);
        }

        return response()->noContent($subscriptions->unsubscribe($matches[1], source: 'one-click') ? 204 : 404);
    }

    public function subscriptionStatus(Request $request, Subscriptions $subscriptions)
    {
        $data = $request->validate(['token' => 'required|regex:/^[a-f0-9]{64}$/D', 'action' => 'required|in:confirm,unsubscribe']);
        $record = $subscriptions->status($data['token'], $data['action']);
        $status = $record?->status;
        if (!$status) {
            return response()->json(['status' => 'invalid'], 422);
        }
        $result = ['status' => $status];
        if ('unsubscribe' === $data['action'] && ('expired' === $status || ('unsubscribed' === $status && $record->mail_renewal))) {
            $result['status'] = 'pending';
        }
        if ('confirm' === $data['action'] && ($step = $subscriptions->confirmationStep($record))) {
            $result['step'] = $step;
            $result['mail_version'] = ConsentDocuments::version('mail-data');
            $result['version'] = ConsentDocuments::version('advertising');
            if ('advertising' === $step) {
                $result['renewal'] = $subscriptions->renewalProof($record);
                $result['sha256'] = hash('sha256', ConsentDocuments::text('advertising'));
            }
        }

        return response()->json($result);
    }

    public function confirmPage()
    {
        abort_unless(ConsentDocuments::enabled('subscription'), 404);

        return $this->legacyRedirect('confirm');
    }

    public function unsubscribePage()
    {
        return $this->legacyRedirect('unsubscribe');
    }

    private function legacyRedirect(string $action)
    {
        $origin = LinkOrigins::trusted(config('app.frontend_url'), 'https://fiontech.ru') ?? 'https://fiontech.ru';

        return redirect()->away($origin.'/subscription/'.$action.'/')->header('Referrer-Policy', 'no-referrer')
            ->header('X-Robots-Tag', 'noindex, nofollow')
        ;
    }
}
