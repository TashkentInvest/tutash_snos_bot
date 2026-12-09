<?php

namespace App\Http\Middleware;

use App\Models\ApiClient;
use App\Models\ApiRequestLog;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Analitik API kirishi: «Authorization: Bearer <token>» (xizmat akkaunti, analytics:read), faqat GET (o'qish),
 * IP cheklovi (berilgan bo'lsa). Har bir murojaat — rad etilgani ham — api_request_logs jurnaliga yoziladi.
 */
class AnalyticsApiAuth
{
    public function handle(Request $request, Closure $next): Response
    {
        $started = microtime(true);
        $client = null;
        $response = $this->check($request, $client) ?? $next($request);
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        try {
            ApiRequestLog::create([
                'api_client_id' => $client?->id, 'method' => $request->method(), 'path' => '/'.ltrim($request->path(), '/'),
                'query' => mb_substr((string) $request->getQueryString(), 0, 500) ?: null, 'status' => $response->getStatusCode(),
                'rows' => $request->attributes->get('api_rows'), 'duration_ms' => (int) round((microtime(true) - $started) * 1000),
                'ip' => $request->ip(), 'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            report($e);
        }

        return $response;
    }

    private function check(Request $request, ?ApiClient &$client): ?Response
    {
        if (! $request->isMethod('GET')) {
            return response()->json(['error' => 'read_only', 'message' => 'Faqat o‘qish (GET) ruxsat etilgan.'], 405, ['Allow' => 'GET']);
        }
        $token = (string) $request->bearerToken();
        $client = $token !== '' ? ApiClient::where('token_hash', ApiClient::hash($token))->first() : null;
        if (! $client) {
            return response()->json(['error' => 'unauthorized', 'message' => 'Token noto‘g‘ri yoki berilmagan.'], 401, ['WWW-Authenticate' => 'Bearer']);
        }
        if (! $client->isUsable()) {
            return response()->json(['error' => 'token_revoked', 'message' => 'Token bekor qilingan yoki muddati tugagan.'], 401);
        }
        if (! $client->allowsIp($request->ip())) {
            return response()->json(['error' => 'ip_not_allowed', 'message' => 'Bu IP manzildan kirish ruxsat etilmagan.'], 403);
        }
        if ($client->scope !== 'analytics:read') {
            return response()->json(['error' => 'forbidden'], 403);
        }
        $client->forceFill(['last_used_at' => now()])->saveQuietly();
        $request->attributes->set('api_client', $client);

        return null;
    }
}
