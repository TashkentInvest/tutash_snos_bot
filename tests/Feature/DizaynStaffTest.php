<?php

namespace Tests\Feature;

use App\Filament\Pages\Dizayn\DizaynStaff;
use App\Filament\Resources\Dizayn\StaffResource\Pages\ManageStaff;
use App\Models\Dizayn\District;
use App\Models\Dizayn\Staff;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\UsesDizaynDb;
use Tests\TestCase;

/** Dizayn-kod xodimlari SNOS panelida: tumanlarga biriktirish, yangi xodim, ko'chalar, botga bog'lash, taklif havolasi. */
class DizaynStaffTest extends TestCase
{
    use RefreshDatabase, UsesDizaynDb;

    private int $uchtepa;

    private int $mirobod;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDizaynDb();
        $this->uchtepa = $this->dz('districts', ['name' => 'Учтепа тумани', 'sort_order' => 1]);
        $this->mirobod = $this->dz('districts', ['name' => 'Миробод тумани', 'sort_order' => 2]);
        $this->dz('streets', ['district_id' => $this->uchtepa, 'name' => 'Лутфий кўчаси']);
        $this->dz('staff', ['full_name' => 'Каримов Ботир', 'phone' => '+998901110000', 'district_id' => $this->uchtepa, 'is_active' => true]);
        $this->dz('staff', ['full_name' => 'Олимов Сардор', 'phone' => '+998901110001', 'district_id' => $this->mirobod, 'is_active' => true]);
        $admin = (new User)->forceFill(['name' => 'A', 'email' => 'a@t.test', 'password' => 'secret-pass-1', 'is_admin' => true]);
        $admin->save();
        $this->actingAs($admin);
    }

    public function test_districts_page_assign_and_create(): void
    {
        $this->get('/admin/dizayn/xodimlar')->assertOk()->assertSee('Uchtepa tumani')->assertSee('Karimov Botir')->assertSee('Olimov Sardor');
        $this->get('/admin/dizayn/xodimlar/royxat')->assertOk()->assertSee('Karimov Botir')->assertSee('+998 90 111 00 00')->assertSee('Bu raqam botda yo‘q');

        // Uchtepaga Olimovni o'tkazamiz, Karimov tumandan olinadi
        $olimov = Staff::where('phone', '+998901110001')->value('id');
        Livewire::test(DizaynStaff::class)->callTableAction('assign', District::find($this->uchtepa), ['staff' => [$olimov]])->assertHasNoTableActionErrors();
        $this->assertSame([$this->uchtepa, null], [Staff::find($olimov)->district_id, Staff::where('phone', '+998901110000')->value('district_id')]);

        // yangi xodim: raqam bot ko'rinishida saqlanadi, takror raqam qabul qilinmaydi
        Livewire::test(ManageStaff::class)->callAction('create', ['full_name' => 'Yangi Xodim', 'phone' => '90 222 33 44', 'district_id' => $this->mirobod, 'is_active' => true])
            ->assertHasNoActionErrors();
        $this->assertSame($this->mirobod, Staff::where('phone', '+998902223344')->value('district_id'));
        Livewire::test(ManageStaff::class)->callAction('create', ['full_name' => 'Takror', 'phone' => '+998 90 222 33 44', 'is_active' => true])
            ->assertHasActionErrors(['phone']);
    }

    public function test_link_to_bot_and_invite(): void
    {
        $now = now()->utc()->format('Y-m-d H:i:s');
        $this->dz('users', ['user_id' => 7001, 'full_name' => 'Botir K', 'phone' => '+998935550000', 'first_seen' => $now, 'last_seen' => $now]);
        $s = Staff::where('phone', '+998901110000')->first();

        Livewire::test(ManageStaff::class)->callTableAction('link', $s, ['user_id' => 7001])->assertHasNoTableActionErrors();
        $this->assertSame(7001, $s->fresh()->user_id);
        $this->assertStringContainsString('xodimi sifatida biriktirildingiz', DB::connection('dizayn')->table('outbox')->where('user_id', 7001)->value('text'));

        $inv = Staff::where('phone', '+998901110001')->first()->inviteLink();
        $this->assertStringStartsWith('https://t.me/DizaynKodBot?start=s_', $inv['link']);
        $this->assertSame($inv['link'], Staff::where('phone', '+998901110001')->first()->inviteLink()['link']); // amal qilayotgani qayta ishlatiladi
    }
}
