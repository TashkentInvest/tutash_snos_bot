<?php

namespace Tests\Feature;

use App\Filament\Resources\ApiClientResource\Pages\ListApiClients;
use App\Models\ApiClient;
use App\Models\ApiRequestLog;
use App\Models\Attendance;
use App\Models\Checkin;
use App\Models\District;
use App\Models\Inspection;
use App\Models\LocationRejection;
use App\Models\Site;
use App\Models\Staff;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** AI analitik API: faqat o'qish, token (bekor qilinadi / yangilanadi), anonim xodim, hisob-kitob qoidalari, jurnal, CSV. */
class AnalyticsApiTest extends TestCase
{
    use RefreshDatabase;

    private string $token;

    private ApiClient $client;

    private Staff $emp;

    private Staff $con;

    private District $ch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-09 12:30:00'));
        $this->ch = District::create(['name' => 'Chilonzor tumani', 'phone' => '901000001']);
        $yu = District::create(['name' => 'Yunusobod tumani', 'phone' => '901000002']);
        $this->emp = Staff::create(['telegram_id' => 3001, 'full_name' => 'Karimov Alisher', 'phone' => '901112233', 'status' => Staff::ACTIVE,
            'role' => Staff::ROLE_EMPLOYEE, 'attendance_required' => true]);
        $this->emp->districts()->attach($this->ch);
        $this->con = Staff::create(['telegram_id' => 3002, 'full_name' => 'Olimova Dilnoza', 'phone' => '901112244', 'status' => Staff::ACTIVE,
            'role' => Staff::ROLE_CONTRACT, 'attendance_required' => true]);
        $this->con->districts()->attach($yu);
        Staff::create(['telegram_id' => 3003, 'full_name' => 'Aholi', 'phone' => '901112255', 'status' => Staff::CITIZEN, 'role' => Staff::ROLE_CITIZEN]);

        $d = fn (string $day) => \Illuminate\Support\Carbon::parse($day);
        // kecha: keldi (kech — qayta ochilgan), bugun: muddati o'tdi, javob yo'q (hali «missed» yopilmagan) — no_answer
        Attendance::create(['staff_id' => $this->emp->id, 'date' => '2026-12-08', 'status' => 'present', 'sent_at' => $d('2026-12-08 08:00'),
            'deadline_at' => $d('2026-12-08 09:30'), 'responded_at' => $d('2026-12-08 09:12'), 'lat' => 41.28, 'lng' => 69.2, 'flags' => ['far_from_district']]);
        Attendance::create(['staff_id' => $this->emp->id, 'date' => '2026-12-09', 'status' => 'sent', 'sent_at' => $d('2026-12-09 08:00')]);
        Attendance::create(['staff_id' => $this->con->id, 'date' => '2026-12-08', 'status' => 'absent', 'reason' => 'Kasalman, shifokordaman', 'sent_at' => $d('2026-12-08 08:00'), 'responded_at' => $d('2026-12-08 08:20')]);
        Attendance::create(['staff_id' => $this->con->id, 'date' => '2026-12-09', 'status' => 'missed', 'sent_at' => $d('2026-12-09 08:00')]);
        // soatlik: 11:00 qayd etildi, 12:00 hali muddati tugamagan (pending — hisobga olinmaydi)
        Checkin::create(['staff_id' => $this->con->id, 'date' => '2026-12-09', 'slot' => '11:00', 'status' => 'present', 'sent_at' => $d('2026-12-09 11:00'),
            'deadline_at' => $d('2026-12-09 11:59:59'), 'responded_at' => $d('2026-12-09 11:05'), 'lat' => 41.36, 'lng' => 69.29]);
        Checkin::create(['staff_id' => $this->con->id, 'date' => '2026-12-09', 'slot' => '12:00', 'status' => 'sent', 'sent_at' => $d('2026-12-09 12:00'),
            'deadline_at' => $d('2026-12-09 12:59:59')]);
        LocationRejection::create(['staff_id' => $this->emp->id, 'source' => 'attendance', 'reason' => 'out_of_district', 'lat' => 41.6, 'lng' => 69.9, 'accuracy' => 10, 'distance_m' => 2300]);
        $site = Site::create(['district_id' => $this->ch->id, 'source_no' => 77, 'address' => 'x', 'lat' => 41.28, 'lng' => 69.2, 'status' => Site::NOT_DEMOLISHED]);
        Inspection::create(['site_id' => $site->id, 'staff_id' => $this->emp->id, 'status' => 'submitted', 'step' => 'done', 'is_demolished' => false,
            'submitted_at' => $d('2026-12-08 10:00'), 'followup' => 'open', 'followup_at' => $d('2026-12-08 15:00')]);

        [$this->client, $this->token] = ApiClient::issue('AI_ANALITIK');
    }

    private function api(string $path, array $q = [], ?string $token = null)
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.($token ?? $this->token)])->getJson('/api/v1/analytics/'.$path.($q ? '?'.http_build_query($q) : ''));
    }

    public function test_access_is_token_only_read_only_and_logged(): void
    {
        $this->getJson('/api/v1/analytics/staff')->assertStatus(401);
        $this->api('staff', [], 'thd_wrong')->assertStatus(401);
        $this->withHeaders(['Authorization' => 'Bearer '.$this->token])->postJson('/api/v1/analytics/staff', [])->assertStatus(405);
        $this->withHeaders(['Authorization' => 'Bearer '.$this->token])->deleteJson('/api/v1/analytics/attendance')->assertStatus(405);
        $this->api('staff')->assertOk();

        $this->assertNotSame($this->token, $this->client->fresh()->token_hash); // faqat xeshi saqlanadi
        $this->client->update(['allowed_ips' => '10.0.0.9']);
        $this->api('staff')->assertStatus(403);
        $this->client->update(['allowed_ips' => null]);

        $new = $this->client->fresh()->rotate();
        $this->api('staff')->assertStatus(401);            // eskisi darhol ishlamaydi
        $this->api('staff', [], $new)->assertOk();
        $this->client->fresh()->revoke();
        $this->api('staff', [], $new)->assertStatus(401);

        $this->assertSame([401, 401, 405, 405, 200, 403, 401, 200, 401], ApiRequestLog::orderBy('id')->pluck('status')->all());
        $this->assertSame(2, ApiRequestLog::where('path', '/api/v1/analytics/staff')->where('status', 200)->count());
        $this->assertSame(2, Staff::count() - 1); // API hech narsa yozmadi (aholi + 2 xodim — o'zgarmadi)
    }

    public function test_data_is_anonymous_and_follows_the_counting_rules(): void
    {
        $staff = $this->api('staff')->assertOk()->json('data');
        $this->assertSame(['X-001', 'X-002'], array_column($staff, 'staff')); // aholi kirmaydi
        $this->assertSame(['employee', 'contract'], array_column($staff, 'role'));
        $this->assertSame(['Chilonzor tumani'], $staff[0]['districts']);
        $raw = $this->api('attendance', ['from' => '2026-12-08', 'to' => '2026-12-09'])->assertOk()->getContent();
        foreach (['Karimov', 'Olimova', '901112233', '3001', '41.28', '69.2', 'Kasalman', 'attendance/'] as $secret) {
            $this->assertStringNotContainsString($secret, $raw, "API maxfiy ma'lumotni berdi: $secret");
        }

        $rows = collect(json_decode($raw, true)['data'])->keyBy(fn ($r) => $r['staff'].' '.$r['date']);
        $this->assertSame(['present', true, true, true, true], [$rows['X-001 2026-12-08']['status'], $rows['X-001 2026-12-08']['late'],
            $rows['X-001 2026-12-08']['in_area'], $rows['X-001 2026-12-08']['far_from_objects'], $rows['X-001 2026-12-08']['counted']]);
        $this->assertSame(72, $rows['X-001 2026-12-08']['response_minutes']);
        $this->assertSame(1, $rows['X-001 2026-12-08']['outside_attempts'] + $rows['X-001 2026-12-09']['outside_attempts']);
        $this->assertSame(['no_answer', true], [$rows['X-001 2026-12-09']['status'], $rows['X-001 2026-12-09']['counted']]); // 09:03 o'tgan
        $this->assertSame(['absent_with_reason', true, null], [$rows['X-002 2026-12-08']['status'], $rows['X-002 2026-12-08']['reason_given'], $rows['X-002 2026-12-08']['reason_confirmed']]);

        $c = collect($this->api('checkins', ['from' => '2026-12-09', 'to' => '2026-12-09'])->json('data'))->keyBy('slot');
        $this->assertSame(['answered', true, 5], [$c['11:00']['status'], $c['11:00']['counted'], $c['11:00']['response_minutes']]);
        $this->assertSame(['pending', false], [$c['12:00']['status'], $c['12:00']['counted']]);

        // filtrlar
        $this->assertSame(['X-002'], array_unique(array_column($this->api('attendance', ['from' => '2026-12-08', 'to' => '2026-12-09', 'staff' => 'X-002'])->json('data'), 'staff')));
        $this->assertSame(['X-001'], array_values(array_unique(array_column($this->api('attendance', ['from' => '2026-12-08', 'to' => '2026-12-09', 'district' => $this->ch->id])->json('data'), 'staff'))));
        $this->api('attendance', ['from' => '2026-12-09', 'to' => '2026-12-01'])->assertStatus(422);
        $this->api('attendance', ['staff' => 'Karimov'])->assertStatus(422);

        // topshiriq (muddatsiz), hudud tashqarisi (koordinatasiz)
        $this->assertSame(['X-001', 'Chilonzor tumani', null, 'open'], array_values(array_intersect_key($this->api('tasks', ['from' => '2026-12-08'])->json('data.0'), array_flip(['staff', 'status', 'deadline', 'district']))));
        $this->assertSame(['source' => 'attendance', 'distance_band' => '1–5 km'], array_intersect_key($this->api('outside-attempts')->json('data.0'), array_flip(['source', 'distance_band'])));
    }

    public function test_summary_and_csv(): void
    {
        $week = collect($this->api('summary', ['from' => '2026-12-07', 'to' => '2026-12-09', 'period' => 'week'])->assertOk()->json('data'))->keyBy('staff');
        $e = $week['X-001'];
        $this->assertSame(['due' => 2, 'present' => 1, 'absent_with_reason' => 0, 'no_answer' => 1, 'late' => 1], $e['morning']);
        $this->assertEquals([1, 1, false, 50], [$e['outside_attempts'], $e['inspections_submitted'], $e['period_complete'], $e['morning_answer_rate']]);
        $this->assertSame(['due' => 1, 'answered' => 1, 'no_answer' => 0], $week['X-002']['hourly']); // 12:00 hali hisobga olinmaydi
        $this->assertArrayNotHasKey('kpi', $e);

        $csv = $this->withHeaders(['Authorization' => 'Bearer '.$this->token])->get('/api/v1/analytics/summary?from=2026-12-07&to=2026-12-09&period=day&format=csv');
        $csv->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        $body = $csv->getContent();
        $this->assertStringContainsString('morning.present', $body);
        $this->assertStringContainsString('X-001', $body);
        $this->assertSame('1.0', $this->api('meta')->json('version'));
    }

    public function test_admin_issues_and_new_staff_get_a_code(): void
    {
        $admin = (new User)->forceFill(['name' => 'A', 'email' => 'a@t.test', 'password' => 'secret-pass-1', 'is_admin' => true]);
        $admin->save();
        $this->actingAs($admin);
        $this->get('/admin/api-kirish')->assertOk()->assertSee('AI_ANALITIK')->assertSee('faqat o‘qish');
        Livewire::test(ListApiClients::class)->callAction('issue', ['name' => 'DOT_TEST'])->assertHasNoActionErrors();
        $this->assertTrue(ApiClient::where('name', 'DOT_TEST')->exists());

        $new = Staff::create(['telegram_id' => 3004, 'full_name' => 'Yangi', 'phone' => '901112266', 'status' => Staff::ACTIVE, 'role' => Staff::ROLE_EMPLOYEE]);
        $this->assertSame('X-004', $new->fresh()->anon_code);
        $this->assertSame('X-001', $this->emp->fresh()->anon_code); // o'zgarmaydi
    }

    /** Kunlik 07:00 eksport: kechagi ish kuni, anonim JSON + CSV, Google Drive sozlangan bo'lsa — sana papkasiga. */
    public function test_daily_export_and_drive_upload(): void
    {
        \Illuminate\Support\Facades\File::deleteDirectory(storage_path('app/analytics-exports'));
        $this->artisan('analytics:export', ['--no-drive' => true])->assertSuccessful(); // 2026-12-09 → 2026-12-08 (dushanba... ish kuni)
        $dir = storage_path('app/analytics-exports/2026-12-08');
        $this->assertFileExists("$dir/attendance.csv");
        $att = json_decode(file_get_contents("$dir/attendance.json"), true);
        $this->assertSame(['2026-12-08', true], [$att['meta']['from'], $att['meta']['anonymized']]);
        foreach (glob("$dir/*") as $f) {
            $c = file_get_contents($f);
            foreach (['Karimov', '901112233', 'Kasalman', 'thd_'] as $secret) {
                $this->assertStringNotContainsString($secret, $c, basename($f));
            }
        }
        $this->artisan('analytics:export', ['--from' => '2026-12-09', '--to' => '2026-12-09'])->assertFailed(); // bugun yakunlanmagan

        config(['services.google_drive' => ['client_id' => 'cid', 'client_secret' => 'sec', 'refresh_token' => 'rt', 'folder_id' => 'ROOT']]);
        \Illuminate\Support\Facades\Http::fake([
            'oauth2.googleapis.com/*' => \Illuminate\Support\Facades\Http::response(['access_token' => 'at']),
            'www.googleapis.com/drive/v3/files?*' => \Illuminate\Support\Facades\Http::response(['id' => 'DAYFOLDER']),
            'www.googleapis.com/drive/v3/files*' => \Illuminate\Support\Facades\Http::response(['files' => []]),
            'www.googleapis.com/upload/*' => \Illuminate\Support\Facades\Http::response(['id' => 'F1']),
        ]);
        $this->artisan('analytics:export', ['--from' => '2026-12-07', '--to' => '2026-12-08'])->assertSuccessful();
        $this->assertFileExists(storage_path('app/analytics-exports/2026-12-07_2026-12-08/summary-week.csv'));
        \Illuminate\Support\Facades\Http::assertSent(fn ($r) => str_contains($r->url(), 'upload/drive/v3/files') && str_contains($r->body(), '"parents":["DAYFOLDER"]')
            && $r->hasHeader('Authorization', 'Bearer at'));
        \Illuminate\Support\Facades\File::deleteDirectory(storage_path('app/analytics-exports'));
    }
}
