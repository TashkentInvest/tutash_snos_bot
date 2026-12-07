<?php

namespace App\Support\Dizayn;

use App\Models\Dizayn\District;
use App\Models\Dizayn\Staff;
use Illuminate\Support\Facades\DB;

/**
 * Dizayn-kod xodimlarining tumanlari, ommaviy: hammasini bitta tumanga, tanlanganlarga barcha tumanlar, o'z tumaniga qaytarish.
 * Xodimning o'z tumani — staff.district_id (bot menyusi shu bilan), qo'shimchalari — staff.district_ids (JSON); bot va Mini App
 * ikkalasini ham hisobga oladi. Biriktirilgan ko'chalar tuman o'zgarganda tozalanadi (ular eski tumanniki).
 */
class StaffAccess
{
    /** @return list<int> barcha tumanlar, botdagi tartibda */
    public static function allDistricts(): array
    {
        return District::orderBy('sort_order')->orderBy('id')->pluck('id')->map(fn ($i) => (int) $i)->all();
    }

    /**
     * Tuman oynasidagi ro'yxat: belgilanganlar shu tumanda ham ishlaydi (boshqa tumanlari qoladi — parallel), belgilanmagan
     * avvalgilar faqat shu tumandan olinadi. Tumani yo'q xodim uchun shu tuman o'z tumani bo'ladi; o'z tumanidan olinganning
     * o'z tumani keyingi qo'shimcha tumaniga o'tadi (bot menyusi o'z tumani bilan ochiladi).
     */
    public static function setMembers(int $districtId, array $staffIds): void
    {
        DB::connection('dizayn')->transaction(function () use ($districtId, $staffIds) {
            foreach (Staff::get(['id', 'district_id', 'district_ids', 'priority_streets']) as $s) {
                $ids = $s->districtIds();
                $wanted = in_array((int) $s->id, $staffIds, true);
                $has = in_array($districtId, $ids, true);
                if ($wanted === $has) {
                    continue;
                }
                $ids = $wanted ? [...$ids, $districtId] : array_values(array_diff($ids, [$districtId]));
                $own = $ids[0] ?? null;
                $extra = array_values(array_slice($ids, 1));
                Staff::whereKey($s->id)->update(['district_id' => $own, 'district_ids' => $extra ? json_encode($extra) : null,
                    // olingan tumandagi biriktirilgan ko'chalar endi kerak emas
                    'priority_streets' => $wanted ? $s->getRawOriginal('priority_streets') : self::streetsWithout($s, $districtId)]);
            }
        });
        self::audit('members', $staffIds, ['district' => $districtId]);
    }

    private static function streetsWithout(Staff $s, int $districtId): ?string
    {
        $keep = \App\Models\Dizayn\Street::whereIn('id', array_map('intval', (array) ($s->priority_streets ?? [])))
            ->where('district_id', '!=', $districtId)->pluck('id')->map(fn ($i) => (int) $i)->all();

        return $keep ? json_encode(array_values($keep)) : null;
    }

    /** Tanlanganlar endi faqat shu tumanda ishlaydi (qo'shimcha tumanlar va ko'chalar olinadi). */
    public static function toDistrict(array $staffIds, int $districtId): int
    {
        $n = Staff::whereIn('id', $staffIds)->update(['district_id' => $districtId, 'district_ids' => null, 'priority_streets' => null]);
        self::audit('to_district', $staffIds, ['district' => $districtId]);

        return $n;
    }

    /** Tanlanganlarga barcha tumanlar: o'z tumani qoladi (yo'q bo'lsa — birinchi tuman), qolganlari qo'shimcha. */
    public static function grantAll(array $staffIds): int
    {
        $all = self::allDistricts();
        if (! $all) {
            return 0;
        }
        DB::connection('dizayn')->transaction(function () use ($staffIds, $all) {
            Staff::whereIn('id', $staffIds)->get(['id', 'district_id'])->each(function (Staff $s) use ($all) {
                $own = $s->district_id ?: $all[0];
                Staff::whereKey($s->id)->update(['district_id' => $own,
                    'district_ids' => json_encode(array_values(array_diff($all, [$own])))]);
            });
        });
        self::audit('grant_all', $staffIds);

        return count($staffIds);
    }

    /** Qo'shimcha tumanlarni olib, faqat o'z tumaniga qaytaradi (o'z tumanidagi biriktirilgan ko'chalar qoladi). */
    public static function ownOnly(array $staffIds): int
    {
        $n = Staff::whereIn('id', $staffIds)->update(['district_ids' => null]);
        self::audit('own_only', $staffIds);

        return $n;
    }

    private static function audit(string $what, array $staffIds, array $extra = []): void
    {
        \App\Models\AuditLog::record('dizayn.staff.'.$what, null, ['staff' => array_values($staffIds), 'by' => auth()->id()] + $extra);
    }
}
