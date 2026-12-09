<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\Analytics;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * GET /api/v1/analytics/* — AI analitik uchun faqat o'qiladigan ma'lumotlar (hujjat: docs/api/ANALYTICS_API.md).
 * Hammasi ?format=csv bilan CSV (Excel ochadi) ham beriladi.
 */
class AnalyticsController extends Controller
{
    private function analytics(Request $r): Analytics|Response
    {
        $v = Validator::make($r->query(), [
            'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'district' => ['nullable', 'integer'], 'staff' => ['nullable', 'string', 'max:500', 'regex:/^[Xx]-\d{1,6}(,\s*[Xx]-\d{1,6})*$/'],
            'period' => ['nullable', 'in:day,week,month'], 'format' => ['nullable', 'in:json,csv'],
        ]);
        if ($v->fails()) {
            return response()->json(['error' => 'invalid_parameters', 'details' => $v->errors()], 422);
        }
        $a = Analytics::fromRequest($r->query());
        if ($a->from->diffInDays($a->to) >= Analytics::MAX_DAYS) {
            return response()->json(['error' => 'range_too_long', 'message' => 'Bir so‘rovda ko‘pi bilan '.Analytics::MAX_DAYS.' kun.'], 422);
        }

        return $a;
    }

    private function respond(Request $r, string $name, array $rows, ?Analytics $a = null, array $extra = []): Response
    {
        $r->attributes->set('api_rows', count($rows));
        if ($r->query('format') === 'csv') {
            return $this->csv($name, $rows);
        }

        return response()->json(['data' => $rows, 'meta' => array_filter([
            'resource' => $name, 'count' => count($rows),
            'from' => $a?->from->format('Y-m-d'), 'to' => $a?->to->format('Y-m-d'),
            'district' => $a?->district, 'staff' => $a?->staffCodes ?: null,
            'timezone' => config('app.timezone'), 'generated_at' => now()->toIso8601String(),
        ], fn ($v) => $v !== null) + $extra], 200, [], JSON_UNESCAPED_UNICODE);
    }

    /** CSV: ichma-ich maydonlar «morning.present» kabi ustunga yoyiladi, ro'yxatlar «; » bilan. UTF-8 BOM — Excel uchun. */
    private function csv(string $name, array $rows): StreamedResponse
    {
        $flat = array_map(fn ($row) => self::flatten($row), $rows);
        $cols = array_values(array_unique(array_merge(...array_map('array_keys', $flat ?: [[]]))));

        return response()->streamDownload(function () use ($flat, $cols) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, $cols);
            foreach ($flat as $row) {
                fputcsv($out, array_map(fn ($c) => $row[$c] ?? '', $cols));
            }
            fclose($out);
        }, $name.'-'.now()->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private static function flatten(array $row, string $prefix = ''): array
    {
        $out = [];
        foreach ($row as $k => $v) {
            if (is_array($v) && array_is_list($v)) {
                $out[$prefix.$k] = implode('; ', array_map('strval', $v));
            } elseif (is_array($v)) {
                $out += self::flatten($v, $prefix.$k.'.');
            } else {
                $out[$prefix.$k] = is_bool($v) ? ($v ? 'true' : 'false') : $v;
            }
        }

        return $out;
    }

    public function staff(Request $r): Response
    {
        $a = $this->analytics($r);

        return $a instanceof Analytics ? $this->respond($r, 'staff', $a->staffList(), null) : $a;
    }

    public function attendance(Request $r): Response
    {
        $a = $this->analytics($r);

        return $a instanceof Analytics ? $this->respond($r, 'attendance', $a->attendance(), $a) : $a;
    }

    public function checkins(Request $r): Response
    {
        $a = $this->analytics($r);

        return $a instanceof Analytics ? $this->respond($r, 'checkins', $a->checkins(), $a) : $a;
    }

    public function outside(Request $r): Response
    {
        $a = $this->analytics($r);

        return $a instanceof Analytics ? $this->respond($r, 'outside_attempts', $a->outside(), $a) : $a;
    }

    public function tasks(Request $r): Response
    {
        $a = $this->analytics($r);

        return $a instanceof Analytics ? $this->respond($r, 'tasks', $a->tasks(), $a) : $a;
    }

    public function summary(Request $r): Response
    {
        $a = $this->analytics($r);

        return $a instanceof Analytics ? $this->respond($r, 'summary', $a->summary($r->query('period', 'day')), $a, ['period' => $r->query('period', 'day')]) : $a;
    }

    public function districts(Request $r): Response
    {
        return $this->respond($r, 'districts', Analytics::districts());
    }

    /** Maydonlar lug'ati va hisob-kitob qoidalari (mashina o'qiydigan). */
    public function meta(Request $r): JsonResponse
    {
        return response()->json([
            'version' => '1.0', 'timezone' => config('app.timezone'), 'max_days_per_request' => Analytics::MAX_DAYS,
            'morning_window' => config('tutash.attendance.send_at').'–'.config('tutash.attendance.deadline'),
            'hourly_slots' => \App\Models\Checkin::slots(),
            'roles' => Analytics::ROLE_LABELS,
            'statuses' => [
                'attendance' => ['present' => 'Keldi (joylashuv + video tasdiqlangan)', 'absent_with_reason' => 'Kelmaydi, sabab yozgan (tasdiqlash bosqichi yo‘q)',
                    'no_answer' => 'Muddatgacha javob bermagan (ishlamagan degani emas)', 'pending' => 'Muddat hali tugamagan — hisobga olinmaydi'],
                'checkins' => ['answered' => 'Qayd etildi', 'no_answer' => 'Muddatgacha javob bermagan', 'pending' => 'Muddat hali tugamagan'],
                'tasks' => ['open' => 'Bajarilmagan', 'done_awaiting_check' => 'Xodim bajardi, tekshirish kutilmoqda', 'closed' => 'Moderator yopdi'],
            ],
            'rules' => [
                'counted' => 'Faqat muddati (va 3 daqiqalik video zaxirasi) o‘tgan so‘rovlar hisobga olinadi.',
                'no_answer' => 'Javobsiz so‘rov «ishlamagan» deb baholanmaydi — alohida ko‘rsatiladi.',
                'unique' => 'Har bir so‘rov bir marta: ertalab — xodim + sana, soatlik — xodim + sana + soat.',
                'in_area' => 'true — joylashuv biriktirilgan tuman hududidan qabul qilingan; tashqaridan yuborilgani rad etiladi va outside_attempts da sanaladi. null — tekshirilmaydi (barcha tumanlar xodimi yoki cheklov o‘chirilgan) yoki javob yo‘q.',
                'late' => 'Javob umumiy muddatdan (09:00) keyin kelgan (administrator so‘rovni qayta ochgan holat).',
                'kpi' => 'KPI ball API da hisoblanmaydi — rahbariyat tasdig‘idan keyin belgilanadi.',
                'privacy' => 'Ism, telefon, Telegram, foto/video, aniq GPS koordinatalari va sabab matni berilmaydi.',
            ],
            'not_available' => ['work_start_end' => 'Ishga kelib-ketish vaqti tizimda yo‘q; ertalabki javob va soatlik qaydlar vaqti bor.',
                'task_deadlines' => 'Topshiriq muddati tizimda belgilanmaydi.', 'absence_confirmation' => 'Sababli kelmaslikni tasdiqlash bosqichi yo‘q.'],
        ], 200, [], JSON_UNESCAPED_UNICODE);
    }
}
