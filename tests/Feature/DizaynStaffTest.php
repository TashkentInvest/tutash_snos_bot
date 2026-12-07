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

        // Uchtepaga Olimovni parallel qo'shamiz (Mirobodda ham qoladi), Karimov Uchtepadan olinadi
        $olimov = Staff::where('phone', '+998901110001')->value('id');
        Livewire::test(DizaynStaff::class)->callTableAction('assign', District::find($this->uchtepa), ['staff' => [$olimov]])->assertHasNoTableActionErrors();
        $this->assertSame([$this->mirobod, $this->uchtepa], Staff::find($olimov)->districtIds());
        $this->assertSame([], Staff::where('phone', '+998901110000')->first()->districtIds());
        // Mirobod oynasidan olinsa — o'z tumani Uchtepaga o'tadi (bot menyusi shu bilan ochiladi)
        Livewire::test(DizaynStaff::class)->callTableAction('assign', District::find($this->mirobod), ['staff' => []])->assertHasNoTableActionErrors();
        $o = Staff::find($olimov);
        $this->assertSame([$this->uchtepa, null], [$o->district_id, $o->district_ids]);
        Livewire::test(DizaynStaff::class)->callTableAction('assign', District::find($this->mirobod), ['staff' => [$olimov]])->assertHasNoTableActionErrors();
        $this->get('/admin/dizayn/xodimlar')->assertOk()->assertSee('Olimov Sardor');

        // yangi xodim: raqam bot ko'rinishida saqlanadi, takror raqam qabul qilinmaydi
        Livewire::test(ManageStaff::class)->callAction('create', ['full_name' => 'Yangi Xodim', 'phone' => '90 222 33 44', 'district_id' => $this->mirobod, 'is_active' => true])
            ->assertHasNoActionErrors();
        $this->assertSame($this->mirobod, Staff::where('phone', '+998902223344')->value('district_id'));
        Livewire::test(ManageStaff::class)->callAction('create', ['full_name' => 'Takror', 'phone' => '+998 90 222 33 44', 'is_active' => true])
            ->assertHasActionErrors(['phone']);
    }

    /** Hammasini bitta tumanga, bitta xodimga barcha tumanlar, hammaga barcha tumanlar va qaytarish. */
    public function test_bulk_district_access(): void
    {
        $karimov = Staff::where('phone', '+998901110000')->value('id');
        $olimov = Staff::where('phone', '+998901110001')->value('id');
        Staff::whereKey($karimov)->update(['priority_streets' => json_encode([1])]);

        // hammasi Mirobodga: Karimovning Uchtepadagi ko'chalari olinadi
        Livewire::test(DizaynStaff::class)->callAction('allToDistrict', ['district' => $this->mirobod])->assertHasNoActionErrors();
        $this->assertSame([[$this->mirobod], [$this->mirobod]], [Staff::find($karimov)->districtIds(), Staff::find($olimov)->districtIds()]);
        $this->assertNull(Staff::find($karimov)->priority_streets);

        // bitta xodimga barcha tumanlar: o'z tumani o'zgarmaydi
        Livewire::test(DizaynStaff::class)->callAction('oneToAll', ['staff' => [$karimov]])->assertHasNoActionErrors();
        $k = Staff::find($karimov);
        $this->assertSame([$this->mirobod, $this->uchtepa], $k->districtIds());
        $this->assertTrue($k->hasAllDistricts());
        $this->assertFalse(Staff::find($olimov)->hasAllDistricts());
        $this->get('/admin/dizayn/xodimlar/royxat')->assertOk()->assertSee('Barcha tumanlar');
        $this->get('/admin/dizayn/xodimlar')->assertOk()->assertSee('parallel biriktirilgan')->assertSee('Karimov Botir');

        // hammaga, keyin qaytarish
        Livewire::test(DizaynStaff::class)->callAction('allToAll')->assertHasNoActionErrors();
        $this->assertTrue(Staff::find($olimov)->hasAllDistricts());
        Livewire::test(ManageStaff::class)->callTableBulkAction('ownOnly', Staff::whereKey($olimov)->get())->assertHasNoTableBulkActionErrors();
        $this->assertSame([$this->mirobod], Staff::find($olimov)->districtIds());
        Livewire::test(ManageStaff::class)->callTableBulkAction('toDistrict', Staff::whereKey($karimov)->get(), ['district' => $this->uchtepa])->assertHasNoTableBulkActionErrors();
        $this->assertSame([$this->uchtepa], Staff::find($karimov)->districtIds());

        // tahrirlash: qo'shimcha tumanlar belgilanadi (o'z tumani ro'yxatga yozilmaydi)
        Livewire::test(ManageStaff::class)->callTableAction('edit', Staff::find($olimov), ['district_ids' => [(string) $this->mirobod, (string) $this->uchtepa]])
            ->assertHasNoTableActionErrors();
        $this->assertSame([$this->uchtepa], Staff::find($olimov)->district_ids);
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
