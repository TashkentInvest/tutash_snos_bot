<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * Tashqi tizimning xizmat akkaunti (masalan AI_ANALITIK): faqat o'qish (analytics:read). Token bir marta ko'rsatiladi,
 * bazada faqat SHA-256 xeshi saqlanadi; bekor qilinadi (revoked_at) va yangilanadi (eskisi darhol ishlamaydi).
 */
class ApiClient extends Model
{
    public const PREFIX = 'thd_';

    protected $fillable = ['name', 'token_hash', 'token_hint', 'scope', 'allowed_ips', 'expires_at', 'revoked_at', 'last_used_at', 'created_by'];

    protected $casts = ['expires_at' => 'datetime', 'revoked_at' => 'datetime', 'last_used_at' => 'datetime'];

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /** Yangi akkaunt va token (token qaytariladi — u boshqa hech qayerda saqlanmaydi). */
    public static function issue(string $name, ?string $ips = null, ?\DateTimeInterface $expires = null): array
    {
        $token = self::PREFIX.Str::random(48);
        $client = self::create(['name' => $name, 'token_hash' => self::hash($token), 'token_hint' => substr($token, -6),
            'allowed_ips' => $ips ?: null, 'expires_at' => $expires, 'created_by' => auth()->id()]);
        AuditLog::record('api.client.created', null, ['client' => $client->id, 'name' => $name, 'by' => auth()->id()]);

        return [$client, $token];
    }

    /** Yangi token: eskisi darhol ishlamaydi. */
    public function rotate(): string
    {
        $token = self::PREFIX.Str::random(48);
        $this->update(['token_hash' => self::hash($token), 'token_hint' => substr($token, -6), 'revoked_at' => null]);
        AuditLog::record('api.client.rotated', null, ['client' => $this->id, 'by' => auth()->id()]);

        return $token;
    }

    public function revoke(): void
    {
        $this->update(['revoked_at' => now()]);
        AuditLog::record('api.client.revoked', null, ['client' => $this->id, 'by' => auth()->id()]);
    }

    public function isUsable(): bool
    {
        return ! $this->revoked_at && (! $this->expires_at || $this->expires_at->isFuture());
    }

    public function allowsIp(?string $ip): bool
    {
        $list = array_filter(array_map('trim', explode(',', (string) $this->allowed_ips)));

        return ! $list || in_array((string) $ip, $list, true);
    }

    public function logs(): HasMany
    {
        return $this->hasMany(ApiRequestLog::class);
    }
}
