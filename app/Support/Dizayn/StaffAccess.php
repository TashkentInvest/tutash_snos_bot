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
