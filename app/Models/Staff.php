<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Staff extends Model
{
    // o'chirish — arxivga o'tkazish: natijalar, davomat va videolar saqlanadi (admin panelda «O'chirilganlar» filtri, tiklash)
    use SoftDeletes;

    public const REGISTERING = 'registering';
    public const AWAITING_PHONE = 'awaiting_phone';
    public const ACTIVE = 'active';
    public const REJECTED = 'rejected';
    public const BLOCKED = 'blocked';
    public const CITIZEN = 'citizen'; // aholi sifatida kirgan (xodimlik huquqi yo'q)

    public const ROLE_EMPLOYEE = 'employee';
    public const ROLE_CITIZEN = 'citizen';
    public const ROLE_CONTRACT = 'contract'; // shartnoma: faqat davomat va har soatlik qayd (obyektlar bilan ishlamaydi)
    public const ROLE_CADASTRE = 'cadastre'; // kadastr: o'z tumanida tekshiruv o'tkazadi va botdan yangi obyekt qo'shadi (admin tasdiqlaydi); davomat yo'q

    /** Ishga chiqadigan (davomat yuritiladigan) rollar. */
    public const WORK_ROLES = [self::ROLE_EMPLOYEE, self::ROLE_CONTRACT];
    /** Tumanga biriktiriladigan rollar: davomat tuman hududidan qabul qilinadi (shartnoma ham), xodim va kadastr tumanni ko'radi. */
    public const DISTRICT_ROLES = [self::ROLE_EMPLOYEE, self::ROLE_CADASTRE, self::ROLE_CONTRACT];

    protected $table = 'staff';

    protected $fillable = ['telegram_id', 'username', 'full_name', 'phone', 'status', 'role', 'is_global', 'attendance_required', 'receives_reports', 'hourly_checkin', 'failed_attempts', 'registered_at', 'last_seen_at', 'bot_manager'];

    protected $casts = ['is_global' => 'boolean', 'attendance_required' => 'boolean', 'receives_reports' => 'boolean', 'hourly_checkin' => 'boolean', 'bot_manager' => 'boolean', 'registered_at' => 'datetime', 'last_seen_at' => 'datetime'];

    protected static function booted(): void
    {
        // o'zgarmas anonim identifikator (analitik API faqat shuni beradi): X-001, X-002 …
        static::created(function (Staff $s) {
            if (! $s->anon_code && \Illuminate\Support\Facades\Schema::hasColumn('staff', 'anon_code')) {
                $last = static::withTrashed()->whereNotNull('anon_code')->pluck('anon_code')
                    ->map(fn ($c) => (int) substr((string) $c, 2))->max() ?? 0;
                $s->forceFill(['anon_code' => sprintf('X-%03d', $last + 1)])->saveQuietly();
            }
        });
    }

    public function districts(): BelongsToMany
    {
        return $this->belongsToMany(District::class, 'district_staff');
    }

    /** Barcha tumanlarni ko'ra oladigan xodimlar (is_global) yoki biriktirilgan tumanlar. */
    public function accessibleDistricts(): \Illuminate\Database\Eloquent\Builder|BelongsToMany
    {
        return ($this->is_global || $this->isCitizen()) ? District::query() : $this->districts();
    }

    /** ALL_DISTRICTS_PHONES (.env, vergul bilan) — barcha tumanlarni ko'rish huquqi. */
    public static function isGlobalPhone(?string $phone): bool
    {
        $list = array_map([self::class, 'normalizePhone'], explode(',', (string) config('tutash.all_districts_phones')));

        return $phone !== null && in_array($phone, array_filter($list), true);
    }

    /** ALL_DISTRICTS_EMPLOYEE_PHONES — admin emas, lekin barcha tumanlarga biriktiriladigan xodimlar (davomat yuritiladi). */
    public static function isAllDistrictsEmployeePhone(?string $phone): bool
    {
        $list = array_map([self::class, 'normalizePhone'], explode(',', (string) config('tutash.all_districts_employee_phones')));

        return $phone !== null && in_array($phone, array_filter($list), true);
    }

    /**
     * Tuman mas'ul telefoni bo'yicha ro'yxatdan o'tgan xodimlarning tumanlarini qayta bog'laydi
     * (admin tuman telefonini o'zgartirganda). Barcha tumanlarga biriktirilganlar va global adminlarga tegilmaydi.
     */
    public static function resyncDistrictsByPhone(array $phones): void
    {
        $phones = array_values(array_filter($phones));
        if ($phones === []) {
            return;
        }

        // tumanga telefon orqali biriktiriladiganlar: xodim va kadastr
        self::where('status', self::ACTIVE)->whereIn('role', self::DISTRICT_ROLES)->where('is_global', false)
            ->whereIn('phone', $phones)->get()
            ->reject(fn (Staff $s) => self::isAllDistrictsEmployeePhone($s->phone))
            ->each(fn (Staff $s) => $s->districts()->sync(District::forPhone($s->phone)->pluck('id')));

        self::activateWaitingByPhone($phones);
    }

    /**
     * Xodim tumanlarini telefon orqali belgilaydi (Xodimlar sahifasidan): tanlangan tumanlarning «Qo'shimcha xodimlar»
     * ro'yxatiga raqami qo'shiladi, tanlanmaganlaridan olib tashlanadi. Xodimda aynan tanlangan tumanlar qoladi
     * (raqami tuman mas'uli bo'lsa ham). Qo'lda qo'shilgan tuman keyinroq o'chib ketmaydi.
     */
    public function assignDistricts(array $districtIds): void
    {
        if (! $this->phone) {
            return;
        }
        $ids = array_map('intval', $districtIds);
        $main = District::where('phone', $this->phone)->pluck('id')->all(); // mas'ul sifatida — bu yerdan o'zgarmaydi

        DistrictPhone::withoutEvents(function () use ($ids, $main) {
            DistrictPhone::where('phone', $this->phone)->whereNotIn('district_id', $ids)->delete();
            foreach (array_diff($ids, $main) as $id) {
                DistrictPhone::firstOrCreate(['district_id' => $id, 'phone' => $this->phone], ['name' => $this->full_name]);
            }
        });
        self::resyncDistrictsByPhone([$this->phone]);
        // admin tanlovi yakuniy: raqami tuman mas'uli yoki «barcha tumanlar» ro'yxatida bo'lsa ham aynan tanlangani qoladi
        $this->districts()->sync($ids);
    }

    /**
     * Raqami ro'yxatda topilmagani uchun kutib qolgan (yoki urinishlari tugagan) odamlar: admin raqamni tumanga qo'shgach,
     * avtomatik xodim sifatida tasdiqlanadi va botda xabar oladi — qayta /start bosishi shart emas.
     * Raqam egaligi avval Telegram kontakti orqali tasdiqlangan (RegistrationHandler).
     */
    public static function activateWaitingByPhone(array $phones): void
    {
        self::whereIn('status', [self::REGISTERING, self::REJECTED])->whereIn('phone', array_values(array_filter($phones)))
            ->whereNotNull('telegram_id')->get()
            ->each(function (Staff $s) {
                $districts = District::forPhone($s->phone)->get();
                if ($districts->isEmpty()) {
                    return;
                }
                $s->update(['status' => self::ACTIVE, 'role' => self::ROLE_EMPLOYEE, 'registered_at' => now(), 'failed_attempts' => 0, 'attendance_required' => true]);
                $s->districts()->sync($districts->pluck('id'));
                AuditLog::record('registration.activated_by_admin', $s->telegram_id, ['districts' => $districts->pluck('name')]);
                try {
                    app(\SergiX44\Nutgram\Nutgram::class)->sendMessage(\App\Telegram\Support\Script::apply(
                        "✅ Telefon raqamingiz tasdiqlandi.\nSizga biriktirilgan hudud: <b>".e($districts->pluck('name')->join(', '))."</b>\n\nIshni boshlash uchun /start bosing."
                    ), ['chat_id' => $s->telegram_id, 'parse_mode' => 'HTML']);
                } catch (\Throwable $e) {
                    report($e);
                }
            });
    }

    public function inspections(): HasMany
    {
        return $this->hasMany(Inspection::class);
    }

    public function attendances(): HasMany
    {
        return $this->hasMany(Attendance::class);
    }

    /** Shartnoma xodimining soatlik qaydlari. */
    public function checkins(): HasMany
    {
        return $this->hasMany(Checkin::class);
    }

    public function isCitizen(): bool
    {
        return $this->status === self::CITIZEN;
    }

    public function isContract(): bool
    {
        return $this->role === self::ROLE_CONTRACT;
    }

    /** Kim: «F.I.SH · Kadastr · 901234567» — tekshiruvni kim yuborganini aniq ko'rsatish uchun. */
    public function whoLabel(): string
    {
        return collect([$this->full_name, \App\Filament\Resources\StaffResource::ROLES[$this->role] ?? null, $this->phone])->filter()->join(' · ');
    }

    public function isCadastre(): bool
    {
        return $this->role === self::ROLE_CADASTRE;
    }

    /** Kadastr xodimi qo'shgan obyektlar (tasdiqlanmaganlari ham). */
    public function addedSites(): HasMany
    {
        return $this->hasMany(Site::class, 'added_by_staff_id')->withoutGlobalScope('approved');
    }

    /** Har soatlik qayd: shartnoma xodimi — har doim; oddiy xodim — admin «Soatlik qayd» belgisini qo'ysa (ikkinchi vazifa). */
    public function doesHourlyCheckin(): bool
    {
        return $this->isContract() || ($this->role === self::ROLE_EMPLOYEE && $this->hourly_checkin);
    }

    /** Soatlik qayd yuritiladigan xodimlar (faollik va telegram_id tekshirilmaydi — chaqiruvchi qo'shadi). */
    public function scopeHourlyCheckin(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q->where('role', self::ROLE_CONTRACT)
            ->orWhere(fn (Builder $q) => $q->where('role', self::ROLE_EMPLOYEE)->where('hourly_checkin', true)));
    }

    /** Botda obyektlarni ko'rish huquqi: tasdiqlangan xodim yoki aholi (shartnoma xodimi obyektlar bilan ishlamaydi). */
    public function canBrowse(): bool
    {
        return ($this->isActive() && ! $this->isContract()) || $this->isCitizen();
    }

    public function isActive(): bool
    {
        return $this->status === self::ACTIVE;
    }

    public function canAccessDistrict(int $districtId): bool
    {
        return $this->accessibleDistricts()->whereKey($districtId)->exists();
    }

    /** Telefonni oxirgi 9 raqamga keltiradi: "+998 99 201 22 72" -> "992012272". */
    public static function normalizePhone(?string $raw): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $raw);

        return strlen($digits) >= 9 ? substr($digits, -9) : null;
    }
}
