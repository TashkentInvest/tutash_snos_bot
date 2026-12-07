<?php

namespace App\Filament\Pages\Dizayn;

use App\Filament\Resources\Dizayn\StaffResource;
use App\Models\Dizayn\BotUser;
use App\Models\Dizayn\District;
use App\Models\Dizayn\Model as DizaynModel;
use App\Models\Dizayn\Staff;
use App\Models\User;
use App\Support\Latin;
use App\Support\Phone;
use Filament\Actions;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Facades\DB;

/**
 * «Dizayn-kod boti → Xodimlar»: 12 tuman va har birida kim ishlaydi. Tuman qatorini bossangiz — xodimlarni belgilaysiz:
 * belgilanganlar shu tumanda ishlaydi (boshqa tumandagisi bu yerga o'tadi), olib tashlangani hech qaysi tumanga biriktirilmaydi.
 * Yangi xodimni shu ro'yxatda qo'shish mumkin. Botga bog'lash, taklif havolasi, ko'chalar — to'liq ro'yxatda (StaffResource).
 */
class DizaynStaff extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $navigationGroup = 'Dizayn-kod boti';

    protected static ?string $navigationIcon = 'heroicon-o-identification';

    protected static ?string $navigationLabel = 'Xodimlar';

    protected static ?string $title = 'Dizayn-kod xodimlari';

    protected static ?string $slug = 'dizayn/xodimlar';

    protected static ?int $navigationSort = 4;

    protected static string $view = 'filament.pages.dizayn.staff';

    public static function canAccess(): bool
    {
        return User::currentIsAdmin() && DizaynModel::available();
    }

    public static function getNavigationBadge(): ?string
    {
        try {
            return ($n = Staff::where('is_active', true)->whereNull('user_id')->count()) ? (string) $n : null;
        } catch (\Throwable) {
            return null;
        }
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Botga hali bog‘lanmagan faol xodimlar';
    }

    public function getSubheading(): ?string
    {
        $free = Staff::whereNull('district_id')->orderBy('full_name')->pluck('full_name')->map(fn ($n) => Latin::of($n));

        return 'Tuman qatorini bosing va unga xodimlarni biriktiring. Yashil — botda ishlayapti, kulrang — botga hali bog‘lanmagan, qizil — nofaol. '
            .'«Hammasiga» — barchasini bir tumanga, bir xodimga yoki hammaga barcha tumanlar.'
            .($free->isNotEmpty() ? ' Hech qaysi tumanga biriktirilmagan: '.$free->implode(', ').'.' : '');
    }

    protected function getHeaderActions(): array
    {
        $everyone = fn () => Staff::where('is_active', true)->pluck('id')->map(fn ($i) => (int) $i)->all();

        return [
            Actions\ActionGroup::make([
                Actions\Action::make('allToDistrict')->label('Hammasini bitta tumanga')->icon('heroicon-o-map-pin')
                    ->modalHeading('Barcha faol xodimlarni bitta tumanga biriktirish')
                    ->modalDescription('Hamma faol xodim faqat shu tumanda ishlaydi: qo‘shimcha tumanlari va biriktirilgan ko‘chalari olinadi.')
                    ->form([Forms\Components\Select::make('district')->label('Tuman')->required()->native(false)->options(fn () => StaffResource::districtOptions())])
                    ->modalSubmitActionLabel('Biriktirish')
                    ->action(function (array $data) use ($everyone) {
                        $n = \App\Support\Dizayn\StaffAccess::toDistrict($everyone(), (int) $data['district']);
                        Notification::make()->success()->title("$n xodim ".Latin::of(District::find($data['district'])?->name).'ga biriktirildi')->send();
                    }),
                Actions\Action::make('oneToAll')->label('Bitta xodimga barcha tumanlar')->icon('heroicon-o-user')
                    ->modalHeading('Xodimga barcha tumanlarni ochish')
                    ->modalDescription('Xodim botda va Mini App’da barcha tumanlarning ko‘chalarini ko‘radi va ularda ishlay oladi. O‘z tumani o‘zgarmaydi.')
                    ->form([Forms\Components\Select::make('staff')->label('Xodim')->required()->searchable()->multiple()->options(fn () => self::people())])
                    ->modalSubmitActionLabel('Ochish')
                    ->action(function (array $data) {
                        $n = \App\Support\Dizayn\StaffAccess::grantAll(array_map('intval', (array) $data['staff']));
                        Notification::make()->success()->title("$n xodimga barcha tumanlar ochildi")->send();
                    }),
                Actions\Action::make('allToAll')->label('Hammaga barcha tumanlar')->icon('heroicon-o-globe-alt')->color('success')
                    ->requiresConfirmation()->modalHeading('Barcha xodimlarga barcha tumanlar')
                    ->modalDescription('Hamma faol xodim barcha tumanlarning ko‘chalarini ko‘radi va ularda ishlay oladi. Har kimning o‘z tumani o‘zgarmaydi; '
                        .'keyin «Hammasini o‘z tumaniga» bilan qaytarish mumkin.')
                    ->modalSubmitActionLabel('Ha, hammaga ochish')
                    ->action(function () use ($everyone) {
                        $n = \App\Support\Dizayn\StaffAccess::grantAll($everyone());
                        Notification::make()->success()->title("$n xodimga barcha tumanlar ochildi")->send();
                    }),
                Actions\Action::make('allOwnOnly')->label('Hammasini o‘z tumaniga qaytarish')->icon('heroicon-o-arrow-uturn-left')->color('gray')
                    ->requiresConfirmation()->modalHeading('Qo‘shimcha tumanlarni hammadan yopish')
                    ->modalDescription('Har bir xodim yana faqat o‘z tumanida ishlaydi.')
                    ->action(function () use ($everyone) {
                        $n = \App\Support\Dizayn\StaffAccess::ownOnly(Staff::pluck('id')->map(fn ($i) => (int) $i)->all());
                        Notification::make()->success()->title("$n xodim faqat o‘z tumanida")->send();
                    }),
            ])->label('Hammasiga')->icon('heroicon-m-user-group')->button()->color('primary'),
            Actions\Action::make('all')->label('Bot va ko‘chalar (to‘liq ro‘yxat)')->icon('heroicon-o-list-bullet')->color('gray')
                ->url(StaffResource::getUrl('index')),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(District::query()->with(['staff' => fn ($query) => $query->orderBy('full_name')])->withCount('staff'))
            ->defaultSort('sort_order')
            ->paginated(false)
            ->columns([
                Tables\Columns\TextColumn::make('name')->label('Tuman')->weight('bold')->formatStateUsing(fn ($state) => Latin::of($state)),
                Tables\Columns\TextColumn::make('people')->label('Xodimlar')->badge()->placeholder('Xodim biriktirilmagan')
                    ->state(fn (District $record) => $record->staff->map(fn (Staff $s) => Latin::of($s->full_name))->all())
                    ->color(fn (string $state, District $record) => match (true) {
                        ! ($s = $record->staff->first(fn (Staff $x) => Latin::of($x->full_name) === $state)) => 'gray',
                        ! $s->is_active => 'danger',
                        $s->user_id !== null => 'success',
                        default => 'gray',
                    }),
                Tables\Columns\TextColumn::make('also')->label('Qo‘shimcha ko‘radi')->badge()->color('info')->placeholder('—')
                    ->state(fn (District $record) => $this->extraStaff()->filter(fn (Staff $s) => in_array((int) $record->id, $s->districtIds(), true)
                        && (int) $s->district_id !== (int) $record->id)->map(fn (Staff $s) => Latin::of($s->full_name))->values()->all())
                    ->tooltip('Boshqa tumandagi, lekin shu tumanni ham ko‘radigan xodimlar'),
                Tables\Columns\TextColumn::make('staff_count')->label('Soni')->alignCenter(),
            ])
            ->recordAction('assign')
            ->actions([
                Tables\Actions\Action::make('assign')->label('Xodimlarni biriktirish')->icon('heroicon-o-user-plus')->color('primary')
                    ->modalHeading(fn (District $record) => Latin::of($record->name).': xodimlar')
                    ->modalSubmitActionLabel('Saqlash')
                    ->fillForm(fn (District $record) => ['staff' => $record->staff()->pluck('id')->map(fn ($id) => (int) $id)->all()])
                    ->form([
                        Forms\Components\Select::make('staff')->label('Xodimlar')->multiple()->searchable()->preload()
                            ->options(fn () => self::people())
                            ->helperText('Boshqa tumandagi xodimni tanlasangiz, u shu tumanga o‘tadi. Ro‘yxatdan olib tashlangan xodim hech qaysi tumanga '
                                .'biriktirilmagan bo‘lib qoladi (bot bilan bog‘lanishi va dalillari saqlanadi). Yangi xodim — ro‘yxat yonidagi «+» tugmasi.')
                            ->createOptionForm([StaffResource::nameField(), StaffResource::phoneField(), StaffResource::phoneField('phone2', false)])
                            ->createOptionModalHeading('Yangi xodim')
                            ->createOptionUsing(function (array $data) {
                                $s = Staff::create($data + ['is_active' => true]);
                                \App\Models\AuditLog::record('dizayn.staff.created', null, ['staff' => $s->id, 'by' => auth()->id()]);

                                return $s->getKey();
                            }),
                    ])
                    ->action(fn (District $record, array $data) => self::assign($record, array_map('intval', (array) ($data['staff'] ?? [])))),
                // ro'yxatdagidan boshqa raqam bilan kirgan xodim: bot uni fuqaro deb biladi — xodim va akkauntini tanlab bog'laymiz
                Tables\Actions\Action::make('link')->label('Botga bog‘lash')->icon('heroicon-o-link')->color('success')
                    ->visible(fn (District $record) => $record->staff->contains(fn (Staff $s) => $s->user_id === null))
                    ->modalHeading(fn (District $record) => Latin::of($record->name).': xodimni botga bog‘lash')
                    ->modalDescription('Xodim botga ro‘yxatdagidan boshqa raqam bilan kirgan bo‘lsa, bot uni fuqaro deb biladi. Xodimni va uning botdagi '
                        .'akkauntini tanlang: bog‘langach, /start bosganda xodim menyusi va Mini App ochiladi.')
                    ->modalSubmitActionLabel('Bog‘lash')
                    ->fillForm(fn (District $record) => ['staff_id' => ($free = $record->staff->whereNull('user_id'))->count() === 1 ? $free->first()->id : null])
                    ->form([
                        Forms\Components\Select::make('staff_id')->label('Xodim')->required()->live()
                            ->options(fn (District $record) => $record->staff->whereNull('user_id')
                                ->mapWithKeys(fn (Staff $s) => [$s->id => Latin::of($s->full_name).' · '.Phone::format($s->phone)])->all()),
                        Forms\Components\Select::make('user_id')->label('Botdagi akkaunti')->required()->searchable()
                            ->helperText('Ism, telefon yoki @username bo‘yicha qidiring. ★ xodimning raqami bilan kirgan, ≈ ismi o‘xshash; qolganlari botga oxirgi kirganlar.')
                            ->options(fn (Forms\Get $get) => ($s = Staff::find($get('staff_id'))) ? StaffResource::botAccounts($s, null) : [])
                            ->getSearchResultsUsing(fn (Forms\Get $get, string $search) => ($s = Staff::find($get('staff_id'))) ? StaffResource::botAccounts($s, $search) : [])
                            ->getOptionLabelUsing(fn ($value) => ($u = BotUser::find($value)) ? StaffResource::account($u) : (string) $value),
                    ])
                    ->action(fn (array $data) => StaffResource::linkToBot(Staff::findOrFail($data['staff_id']), (int) $data['user_id'])),
            ]);
    }

    private ?\Illuminate\Support\Collection $extra = null;

    /** Qo'shimcha tumanlari bor xodimlar (bir marta o'qiladi). */
    private function extraStaff(): \Illuminate\Support\Collection
    {
        return $this->extra ??= Staff::whereNotNull('district_ids')->where('district_ids', '!=', '[]')->get(['id', 'full_name', 'district_id', 'district_ids']);
    }

    /** @return array<int, string> barcha xodimlar, hozirgi tumani bilan */
    private static function people(): array
    {
        return Staff::with('district')->orderBy('full_name')->get()->mapWithKeys(fn (Staff $s) => [
            $s->id => Latin::of($s->full_name).' · '.Phone::format($s->phone)
                .' ('.($s->district ? preg_replace('/\s+tumani$/u', '', Latin::of($s->district->name)) : 'biriktirilmagan').')',
        ])->all();
    }

    /** Belgilanganlar endi shu tumanda ishlaydi; avval shu yerda bo'lib, belgilanmaganlar tumandan olinadi. */
    public static function assign(District $d, array $ids): void
    {
        DB::connection('dizayn')->transaction(function () use ($d, $ids) {
            // tuman o'zgarsa — eski tumandagi biriktirilgan ko'chalar olinadi (ular o'sha tumanniki)
            Staff::where('district_id', $d->id)->whereNotIn('id', $ids)->update(['district_id' => null, 'priority_streets' => null]);
            Staff::whereIn('id', $ids)->where(fn ($q) => $q->whereNull('district_id')->orWhere('district_id', '!=', $d->id))
                ->update(['district_id' => $d->id, 'priority_streets' => null]);
        });
        \App\Models\AuditLog::record('dizayn.staff.assigned', null, ['district' => $d->id, 'staff' => $ids, 'by' => auth()->id()]);
        Notification::make()->success()->title('Saqlandi')->body(Latin::of($d->name).': '.count($ids).' xodim')->send();
    }
}
