<?php

namespace App\Models\Dizayn;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Tuman xodimi (Dizayn-kod): ko'chalardagi obyektlarni tekshiradi (peshtaxta yechildi / dizayn-kod bo'yicha qo'yildi).
 * Mini App'da biriktirilgan ko'chalarda (priority_streets), bo'lmasa — tumanning hamma ko'chalarida ishlaydi.
 * user_id — bot raqamni Telegram kontakt tugmasi bilan tasdiqlaganda yozadi (yoki panel «Botga bog'lash»).
 * Dizayn panelidagi Staff modeli bilan bir xil mantiq (TutashDizayn_bot/web/app/Models/Staff.php).
 */
class Staff extends Model
{
    protected $table = 'staff';

    protected $guarded = ['id', 'user_id', 'created_at'];

    protected $casts = ['district_id' => 'integer', 'user_id' => 'integer', 'is_active' => 'boolean', 'priority_streets' => 'array', 'created_at' => 'datetime'];

    protected static function booted(): void
    {
        static::creating(fn (Staff $s) => $s->created_at ??= now());
        // qo'shilgan (yoki raqami tuzatilgan) odam botdan allaqachon foydalanayotgan bo'lsa — qanday tasdiqlashni aytamiz
        static::saved(function (Staff $s) {
            if ($s->user_id !== null || ! $s->is_active || ! ($s->wasRecentlyCreated || $s->wasChanged('phone'))) {
                return;
            }
            $uid = BotUser::query()->where('phone', $s->phone)->value('user_id');
            if ($uid) {
                $s->getConnection()->table('outbox')->insert(['user_id' => $uid, 'created_at' => now()->utc()->format('Y-m-d H:i:s'),
                    'text' => '👷 Iltimos, /start ni qaytadan bosing.']);
            }
        });
    }

    public function district(): BelongsTo
    {
        return $this->belongsTo(District::class, 'district_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(BotUser::class, 'user_id', 'user_id');
    }

    public function inspections(): HasMany
    {
        return $this->hasMany(Inspection::class, 'staff_id');
    }

    public function createdObjects(): HasMany
    {
        return $this->hasMany(DesignObject::class, 'created_by');
    }

    /** @return list<int>|null biriktirilgan ko'chalar; null — tumanning hamma ko'chalari */
    public function streetIds(): ?array
    {
        $ids = array_values(array_unique(array_map('intval', $this->priority_streets ?? [])));
        if (! $ids) {
            return null;
        }
        $ids = Street::query()->where('district_id', $this->district_id)->whereIn('id', $ids)->pluck('id')->map(fn ($i) => (int) $i)->all();

        return $ids ?: null;
    }

    /** Botdagi holati: bog'langan / raqami botda bor, tasdiqlamagan / botda yo'q. */
    public function botState(): string
    {
        if ($this->user_id !== null) {
            return 'linked';
        }

        return BotUser::query()->where('phone', $this->phone)->exists() ? 'waiting' : 'absent';
    }

    /**
     * Shaxsiy taklif havolasi t.me/<bot>?start=s_<token>: ochgan odam shu xodimga bog'lanadi (raqamidan qat'i nazar).
     * 7 kun, bir marta ishlaydi; amal qilayotgani qayta ishlatiladi.
     *
     * @return array{link: string, expires: \Carbon\CarbonInterface}
     */
    public function inviteLink(bool $renew = false): array
    {
        $valid = $this->invite_token && $this->invite_expires && $this->invite_expires > now()->utc()->format('Y-m-d H:i:s');
        if ($renew || ! $valid) {
            $this->forceFill([
                'invite_token' => \Illuminate\Support\Str::random(24),
                'invite_expires' => now()->utc()->addDays(7)->format('Y-m-d H:i:s'),
            ])->saveQuietly();
        }

        return ['link' => 'https://t.me/'.ltrim((string) config('services.dizayn_bot.username'), '@').'?start=s_'.$this->invite_token,
            'expires' => \Carbon\Carbon::parse($this->invite_expires, 'UTC')->setTimezone(config('app.timezone'))];
    }
}
