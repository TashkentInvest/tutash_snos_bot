<?php

namespace App\Support;

use App\Models\Attendance;
use App\Models\Checkin;
use App\Models\District;
use App\Models\Inspection;
use App\Models\LocationRejection;
use App\Models\Staff;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * AI analitik uchun ma'lumotlar (faqat o'qish). Xodim faqat anonim identifikatori (X-001) bilan beriladi: ismi, telefoni,
 * Telegram ma'lumoti, rasm/video va aniq GPS koordinatalari berilmaydi. Hisob-kitob qoidalari:
 *  - faqat muddati o'tgan so'rovlar «counted» (hisobga olinadi); muddati o'tmagani — «pending»;
 *  - javobsiz so'rov «no_answer» deb beriladi — «ishlamagan» deb baholanmaydi;
 *  - har bir so'rov bir marta (xodim + sana [+ soat] noyob);
 *  - KPI ball hisoblanmaydi (rahbariyat tasdig'isiz belgilanmaydi).
 */
class Analytics
{
    public const MAX_DAYS = 366;

    public const ROLES = [Staff::ROLE_EMPLOYEE => 'employee', Staff::ROLE_CONTRACT => 'contract', Staff::ROLE_CADASTRE => 'cadastre'];

    public const ROLE_LABELS = ['employee' => 'Tuman xodimi (inspektor)', 'contract' => 'Shartnoma xodimi', 'cadastre' => 'Kadastr xodimi'];

    private ?Collection $people = null;

    public function __construct(public CarbonImmutable $from, public CarbonImmutable $to, public ?int $district = null, public array $staffCodes = [])
    {
    }

    /** So'rov parametrlaridan: from/to (Y-m-d; standart — oxirgi 7 kun), district (id), staff (X-001,X-002). */
    public static function fromRequest(array $q): self
    {
        $tz = config('app.timezone');
        $to = isset($q['to']) ? CarbonImmutable::createFromFormat('Y-m-d', $q['to'], $tz)->startOfDay() : CarbonImmutable::today($tz);
        $from = isset($q['from']) ? CarbonImmutable::createFromFormat('Y-m-d', $q['from'], $tz)->startOfDay() : $to->subDays(6);
        $codes = array_values(array_filter(array_map(fn ($c) => strtoupper(trim($c)), explode(',', (string) ($q['staff'] ?? '')))));

        return new self($from, $to, isset($q['district']) ? (int) $q['district'] : null, $codes);
    }

    /** Xodimlar ma'lumotnomasi (anonim): id → [code, role, districts]. Arxivdagilar ham (tarix uchun). */
    public function people(): Collection
    {
        return $this->people ??= Staff::withTrashed()->with('districts:id,name')
            ->whereIn('role', array_keys(self::ROLES))->whereNotNull('anon_code')->orderBy('anon_code')->get()
            ->filter(fn (Staff $s) => ! $this->staffCodes || in_array($s->anon_code, $this->staffCodes, true))
            ->filter(fn (Staff $s) => ! $this->district || $s->districts->contains('id', $this->district))
            ->mapWithKeys(fn (Staff $s) => [$s->id => [
                'staff' => $s->anon_code,
                'role' => self::ROLES[$s->role],
                'districts' => $s->is_global ? ['Barcha tumanlar'] : $s->districts->pluck('name')->values()->all(),
                'district_ids' => $s->is_global ? [] : $s->districts->pluck('id')->map(fn ($i) => (int) $i)->values()->all(),
                'all_districts' => (bool) $s->is_global,
                'morning_attendance' => (bool) $s->attendance_required && $s->role !== Staff::ROLE_CADASTRE,
                'hourly_checkin' => $s->doesHourlyCheckin(),
                'active' => $s->status === Staff::ACTIVE && ! $s->trashed(),
            ]]);
    }

    public function staffList(): array
    {
        return $this->people()->map(fn ($p) => array_diff_key($p, ['district_ids' => 1]) + ['role_label' => self::ROLE_LABELS[$p['role']]])->values()->all();
    }

    private function dates(): array
    {
        return [$this->from->format('Y-m-d'), $this->to->format('Y-m-d')];
    }

    private static function iso(?\DateTimeInterface $t): ?string
    {
        return $t ? CarbonImmutable::instance($t)->setTimezone(config('app.timezone'))->toIso8601String() : null;
    }

    private static function minutes(?\DateTimeInterface $a, ?\DateTimeInterface $b): ?int
    {
        return $a && $b ? (int) round((CarbonImmutable::instance($b)->getTimestamp() - CarbonImmutable::instance($a)->getTimestamp()) / 60) : null;
    }

    /** Hudud tashqarisidan rad etilgan urinishlar soni: [staff_id][Y-m-d][source] => n. */
    private function outsideCounts(): array
    {
        $out = [];
        LocationRejection::whereIn('staff_id', $this->people()->keys())->where('reason', LocationRejection::OUT_OF_DISTRICT)
            ->whereBetween('created_at', [$this->from->startOfDay(), $this->to->endOfDay()])->get(['staff_id', 'source', 'created_at'])
            ->each(function ($r) use (&$out) {
                $d = $r->created_at->format('Y-m-d');
                $out[$r->staff_id][$d][$r->source] = ($out[$r->staff_id][$d][$r->source] ?? 0) + 1;
            });

        return $out;
    }

    /** Hudud tekshiruvi qo'llanadimi (sozlamada yoqilgan va xodim «barcha tumanlar» emas). */
    private function areaChecked(array $p): bool
    {
        return Limits::attendanceCheck() && ! $p['all_districts'] && $p['district_ids'];
    }

    /** Ertalabki davomat (08:00–09:00): har xodim va kun — bitta yozuv. */
    public function attendance(): array
    {
        $people = $this->people();
        $outside = $this->outsideCounts();
        $now = now();

        return Attendance::whereIn('staff_id', $people->keys())->whereDate('date', '>=', $this->dates()[0])->whereDate('date', '<=', $this->dates()[1])->orderBy('date')->orderBy('staff_id')->get()
            ->map(function (Attendance $a) use ($people, $outside, $now) {
                $p = $people[$a->staff_id];
                $date = $a->date->format('Y-m-d');
                $due = $a->deadline_at ?? Attendance::deadline(\Illuminate\Support\Carbon::parse($date));
                $counted = $now->greaterThan($a->deadline_at?->copy()->addMinutes(Attendance::GRACE_MINUTES) ?? Attendance::closeAt(\Illuminate\Support\Carbon::parse($date)));
                $status = match (true) {
                    $a->status === Attendance::PRESENT => 'present',
                    $a->status === Attendance::ABSENT => 'absent_with_reason',
                    $a->status === Attendance::MISSED, $counted => 'no_answer',
                    default => 'pending',
                };
                $flags = (array) ($a->flags ?? []);
                $general = Attendance::deadline(\Illuminate\Support\Carbon::parse($date));

                return [
                    'date' => $date, 'staff' => $p['staff'], 'role' => $p['role'], 'districts' => $p['districts'],
                    'status' => $status, 'counted' => $counted && $status !== 'pending',
                    'requested_at' => self::iso($a->sent_at), 'deadline' => self::iso($due), 'responded_at' => self::iso($a->responded_at),
                    'response_minutes' => self::minutes($a->sent_at, $a->responded_at),
                    'late' => $status === 'present' && $a->responded_at && $a->responded_at->greaterThan($general),
                    'in_area' => $status === 'present' ? ($this->areaChecked($p) ? true : null) : null,
                    'outside_attempts' => (int) ($outside[$a->staff_id][$date]['attendance'] ?? 0),
                    'far_from_objects' => in_array('far_from_district', $flags, true),
                    'low_gps_accuracy' => (bool) array_intersect(['low_gps_accuracy', 'low_accuracy'], $flags),
                    'reason_given' => $status === 'absent_with_reason',
                    'reason_confirmed' => null, // tizimda sababni tasdiqlash bosqichi yo'q
                ];
            })->values()->all();
    }

    /** Soatlik nazorat (10:00–18:00): har xodim, kun va soat — bitta yozuv. */
    public function checkins(): array
    {
        $people = $this->people();
        $outside = $this->outsideCounts();
        $now = now();

        return Checkin::whereIn('staff_id', $people->keys())->whereDate('date', '>=', $this->dates()[0])->whereDate('date', '<=', $this->dates()[1])
            ->orderBy('date')->orderBy('slot')->orderBy('staff_id')->get()
            ->map(function (Checkin $c) use ($people, $outside, $now) {
                $p = $people[$c->staff_id];
                $counted = $c->deadline_at && $now->greaterThan($c->deadline_at->copy()->addMinutes(Attendance::GRACE_MINUTES));
                $status = match (true) {
                    $c->status === Checkin::PRESENT => 'answered',
                    $c->status === Checkin::MISSED, $counted => 'no_answer',
                    default => 'pending',
                };
                $flags = (array) ($c->flags ?? []);

                return [
                    'date' => $c->date->format('Y-m-d'), 'slot' => substr((string) $c->slot, 0, 5), 'staff' => $p['staff'], 'role' => $p['role'],
                    'districts' => $p['districts'], 'status' => $status, 'counted' => $counted && $status !== 'pending',
                    'requested_at' => self::iso($c->sent_at), 'deadline' => self::iso($c->deadline_at), 'responded_at' => self::iso($c->responded_at),
                    'response_minutes' => self::minutes($c->sent_at, $c->responded_at),
                    'in_area' => $status === 'answered' ? ($this->areaChecked($p) ? true : null) : null,
                    'far_from_objects' => in_array('far_from_district', $flags, true),
                    'low_gps_accuracy' => (bool) array_intersect(['low_gps_accuracy', 'low_accuracy'], $flags),
                ];
            })->values()->all();
    }

    /** Hudud tashqarisidan yuborilgan (rad etilgan) joylashuvlar: koordinatasiz, faqat chegaragacha masofa oralig'i. */
    public function outside(): array
    {
        $people = $this->people();

        return LocationRejection::whereIn('staff_id', $people->keys())->where('reason', LocationRejection::OUT_OF_DISTRICT)
            ->whereBetween('created_at', [$this->from->startOfDay(), $this->to->endOfDay()])->orderBy('created_at')->get()
            ->map(fn ($r) => [
                'date' => $r->created_at->format('Y-m-d'), 'time' => $r->created_at->format('H:i'), 'staff' => $people[$r->staff_id]['staff'],
                'districts' => $people[$r->staff_id]['districts'], 'source' => $r->source,
                'distance_band' => match (true) { $r->distance_m === null => null, $r->distance_m < 1000 => '<1 km', $r->distance_m < 5000 => '1–5 km', default => '>5 km' },
            ])->values()->all();
    }

    /**
     * Topshiriqlar: moderatorning tasdiqlangan natija bo'yicha izohi («oxiriga yetkazing») — xodim bajarib, rasm/video bilan
     * tasdiqlaydi. Tizimda topshiriq muddati belgilanmaydi (deadline: null).
     */
    public function tasks(): array
    {
        $people = $this->people();

        return Inspection::with(['site:id,district_id', 'site.district:id,name', 'followups:id,followup_of,submitted_at'])
            ->whereNotNull('followup')->whereIn('staff_id', $people->keys())
            ->whereBetween('followup_at', [$this->from->startOfDay(), $this->to->endOfDay()])->orderBy('followup_at')->get()
            ->map(fn (Inspection $i) => [
                'task_id' => $i->id, 'staff' => $people[$i->staff_id]['staff'], 'district' => $i->site?->district?->name,
                'assigned_at' => self::iso($i->followup_at), 'deadline' => null,
                'status' => ['open' => 'open', 'done' => 'done_awaiting_check', 'closed' => 'closed'][$i->followup] ?? $i->followup,
                'acknowledged_at' => self::iso($i->followup_ack_at),
                'done_at' => self::iso($i->followups->max('submitted_at')),
            ])->values()->all();
    }

    /** Yuborilgan tekshiruvlar (bajarilgan ish): [staff_id][Y-m-d] => n. */
    private function inspectionCounts(): array
    {
        $out = [];
        Inspection::whereIn('staff_id', $this->people()->keys())->where('status', Inspection::SUBMITTED)
            ->whereBetween('submitted_at', [$this->from->startOfDay(), $this->to->endOfDay()])->get(['staff_id', 'submitted_at'])
            ->each(function ($i) use (&$out) {
                $d = $i->submitted_at->format('Y-m-d');
                $out[$i->staff_id][$d] = ($out[$i->staff_id][$d] ?? 0) + 1;
            });

        return $out;
    }

    /**
     * Jamlanma: xodim × davr (day / week / month). Faqat muddati o'tgan («counted») so'rovlar; javobsizlar alohida.
     * period_complete — davr tugagan (bugungi kun tugamaguncha davr yakuniy emas). KPI ball yo'q.
     */
    public function summary(string $period = 'day'): array
    {
        $people = $this->people();
        $key = fn (string $date) => match ($period) {
            'week' => CarbonImmutable::parse($date)->startOfWeek()->format('Y-m-d'),
            'month' => CarbonImmutable::parse($date)->startOfMonth()->format('Y-m-d'),
            default => $date,
        };
        $end = fn (string $start) => match ($period) {
            'week' => CarbonImmutable::parse($start)->endOfWeek()->format('Y-m-d'),
            'month' => CarbonImmutable::parse($start)->endOfMonth()->format('Y-m-d'),
            default => $start,
        };
        $rows = [];
        $row = function (int $sid, string $date) use (&$rows, $people, $key, $end) {
            $k = $sid.'|'.$key($date);
            return $rows[$k] ??= ['period_start' => $key($date), 'period_end' => $end($key($date)), 'staff' => $people[$sid]['staff'],
                'role' => $people[$sid]['role'], 'districts' => $people[$sid]['districts'], 'days' => [],
                'morning' => ['due' => 0, 'present' => 0, 'absent_with_reason' => 0, 'no_answer' => 0, 'late' => 0],
                'hourly' => ['due' => 0, 'answered' => 0, 'no_answer' => 0],
                'outside_attempts' => 0, 'inspections_submitted' => 0];
        };
        $bySid = $people->mapWithKeys(fn ($p, $sid) => [$p['staff'] => $sid]);

        foreach ($this->attendance() as $a) {
            if (! $a['counted']) {
                continue;
            }
            $row($bySid[$a['staff']], $a['date']);
            $r = &$rows[$bySid[$a['staff']].'|'.$key($a['date'])];
            $r['days'][$a['date']] = true;
            $r['morning']['due']++;
            $r['morning'][$a['status']]++;
            $r['morning']['late'] += (int) $a['late'];
            unset($r);
        }
        foreach ($this->checkins() as $c) {
            if (! $c['counted']) {
                continue;
            }
            $row($bySid[$c['staff']], $c['date']);
            $r = &$rows[$bySid[$c['staff']].'|'.$key($c['date'])];
            $r['days'][$c['date']] = true;
            $r['hourly']['due']++;
            $r['hourly'][$c['status']]++;
            unset($r);
        }
        foreach ($this->outsideCounts() as $sid => $days) {
            foreach ($days as $date => $src) {
                $row($sid, $date);
                $rows[$sid.'|'.$key($date)]['outside_attempts'] += array_sum($src);
            }
        }
        foreach ($this->inspectionCounts() as $sid => $days) {
            foreach ($days as $date => $n) {
                $row($sid, $date);
                $rows[$sid.'|'.$key($date)]['inspections_submitted'] += $n;
            }
        }
        $today = CarbonImmutable::today(config('app.timezone'))->format('Y-m-d');

        return collect($rows)->map(fn ($r) => array_merge(array_diff_key($r, ['days' => 1]), [
            'days_with_requests' => count($r['days']),
            'period_complete' => $r['period_end'] < $today,
            'morning_answer_rate' => $r['morning']['due'] ? round(($r['morning']['present'] + $r['morning']['absent_with_reason']) * 100 / $r['morning']['due'], 1) : null,
            'hourly_answer_rate' => $r['hourly']['due'] ? round($r['hourly']['answered'] * 100 / $r['hourly']['due'], 1) : null,
        ]))->sortBy(fn ($r) => [$r['period_start'], $r['staff']])->values()->all();
    }

    /** Tumanlar ro'yxati (filtr uchun). */
    public static function districts(): array
    {
        return District::orderBy('name')->get(['id', 'name'])->map(fn ($d) => ['id' => $d->id, 'name' => $d->name])->all();
    }
}
