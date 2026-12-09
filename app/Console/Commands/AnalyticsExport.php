<?php

namespace App\Console\Commands;

use App\Support\Analytics;
use App\Support\AnalyticsCsv;
use App\Support\GoogleDrive;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

/**
 * Analitik eksport (AI analitik uchun, anonim): har kuni 07:00 da kechagi yakunlangan ish kuni — davomat, soatlik nazorat,
 * hudud tashqarisi urinishlari, topshiriqlar, kunlik jamlanma va xodimlar ma'lumotnomasi JSON va CSV da.
 * storage/app/analytics-exports/<sana>/ ga yoziladi; Google Drive sozlangan bo'lsa — maxfiy papkaga ham (sana papkasi).
 * Token ishlatilmaydi (ma'lumot to'g'ridan-to'g'ri olinadi) — fayllarda ham token yo'q.
 *
 *   php artisan analytics:export                       — kecha (yakshanba / dam olish kuni bo'lsa — o'tkaziladi)
 *   php artisan analytics:export --from=2026-12-01 --to=2026-12-08   — oraliq (har kun alohida + oraliq jamlanmasi)
 */
class AnalyticsExport extends Command
{
    protected $signature = 'analytics:export {--from= : Y-m-d} {--to= : Y-m-d} {--no-drive : Google Drive ga yuklamaslik} {--keep=180 : necha kunlik eksport saqlanadi}';

    protected $description = 'Yakunlangan ish kunlari bo‘yicha anonim analitik eksport (JSON + CSV), ixtiyoriy Google Drive';

    public const DIR = 'analytics-exports';

    public function handle(): int
    {
        $tz = config('app.timezone');
        $today = CarbonImmutable::today($tz);
        $from = $this->option('from') ? CarbonImmutable::createFromFormat('Y-m-d', $this->option('from'), $tz)->startOfDay() : $today->subDay();
        $to = $this->option('to') ? CarbonImmutable::createFromFormat('Y-m-d', $this->option('to'), $tz)->startOfDay() : $today->subDay();
        if ($to->greaterThanOrEqualTo($today)) {
            $this->error('Faqat yakunlangan kunlar: «to» bugundan oldin bo‘lishi kerak.');

            return self::INVALID;
        }
        $workdays = (array) config('tutash.attendance.days');
        $written = [];
        for ($d = $from; $d->lessThanOrEqualTo($to); $d = $d->addDay()) {
            if (! $this->option('from') && ! in_array($d->dayOfWeekIso, $workdays, true)) {
                $this->info($d->format('Y-m-d').': dam olish kuni — o‘tkazildi');
                continue;
            }
            $written[] = $this->exportRange($d, $d, $d->format('Y-m-d'));
        }
        if ($this->option('from') && ! $from->equalTo($to)) {
            $written[] = $this->exportRange($from, $to, $from->format('Y-m-d').'_'.$to->format('Y-m-d'), true);
        }
        $this->prune((int) $this->option('keep'));

        foreach ($written as [$name, $files]) {
            $this->info("$name: ".count($files).' ta fayl — storage/app/'.self::DIR."/$name");
            if (! $this->option('no-drive') && GoogleDrive::configured()) {
                try {
                    $folder = GoogleDrive::folder($name);
                    foreach ($files as $file => $mime) {
                        GoogleDrive::upload($file, File::get(storage_path('app/'.self::DIR."/$name/$file")), $mime, $folder);
                    }
                    $this->info("  Google Drive: yuklandi");
                } catch (\Throwable $e) {
                    report($e);
                    $this->error('  Google Drive: yuklanmadi — '.$e->getMessage());
                }
            }
        }
        \App\Models\AuditLog::record('analytics.export', null, ['exports' => array_column($written, 0), 'drive' => GoogleDrive::configured() && ! $this->option('no-drive')]);

        return self::SUCCESS;
    }

    /** @return array{0: string, 1: array<string,string>} papka nomi va fayllar (nomi => mime) */
    private function exportRange(CarbonImmutable $from, CarbonImmutable $to, string $name, bool $withWeekly = false): array
    {
        $a = new Analytics($from, $to);
        $sets = [
            'staff' => $a->staffList(), 'attendance' => $a->attendance(), 'checkins' => $a->checkins(),
            'outside-attempts' => $a->outside(), 'tasks' => $a->tasks(), 'summary-day' => $a->summary('day'),
        ];
        if ($withWeekly) {
            $sets['summary-week'] = $a->summary('week');
        }
        $dir = storage_path('app/'.self::DIR."/$name");
        File::ensureDirectoryExists($dir, 0750);
        $files = [];
        foreach ($sets as $set => $rows) {
            $meta = ['resource' => $set, 'from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d'), 'count' => count($rows),
                'timezone' => config('app.timezone'), 'generated_at' => now()->toIso8601String(), 'anonymized' => true];
            File::put("$dir/$set.json", json_encode(['data' => $rows, 'meta' => $meta], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            File::put("$dir/$set.csv", AnalyticsCsv::make($rows));
            $files["$set.json"] = 'application/json';
            $files["$set.csv"] = 'text/csv';
        }
        File::put("$dir/README.txt", "SNOS analitik eksport (anonim): $name\nXodimlar faqat X-kod bilan; ism, telefon, foto/video, aniq GPS va sabab matni yo'q.\n"
            ."Maydonlar va qoidalar: API /meta va docs/api/ANALYTICS_API.md. Faqat muddati o'tgan so'rovlar (counted=true) statistikaga kiradi; KPI ball yo'q.\n");
        $files['README.txt'] = 'text/plain';

        return [$name, $files];
    }

    private function prune(int $keepDays): void
    {
        $root = storage_path('app/'.self::DIR);
        if (! is_dir($root) || $keepDays < 1) {
            return;
        }
        $limit = CarbonImmutable::today()->subDays($keepDays)->format('Y-m-d');
        foreach (File::directories($root) as $dir) {
            if (substr(basename($dir), 0, 10) < $limit) {
                File::deleteDirectory($dir);
            }
        }
    }
}
