<?php

namespace App\Filament\Resources\Dizayn;

use App\Filament\Resources\Dizayn\StaffResource\Pages;
use App\Models\Dizayn\BotUser;
use App\Models\Dizayn\District;
use App\Models\Dizayn\Inspection;
use App\Models\Dizayn\Model as DizaynModel;
use App\Models\Dizayn\Staff;
use App\Models\Dizayn\Street;
use App\Models\User;
use App\Support\Latin;
use App\Support\Phone;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\Facades\DB;

/**
 * Dizayn-kod tuman xodimlari: kim qaysi tumanda (va qaysi ko'chalarda) ishlaydi, botga bog'langanmi. Xodim botga shu raqam
 * bilan kiradi. Menyudagi «Xodimlar» — tumanlar ro'yxati (Pages\Dizayn\DizaynStaff); bu to'liq ro'yxat o'sha yerdan ochiladi.
 */
class StaffResource extends Resource
{
    protected static ?string $model = Staff::class;

    protected static ?string $navigationGroup = 'Dizayn-kod boti';

    protected static ?string $modelLabel = 'xodim';

    protected static ?string $pluralModelLabel = 'Xodimlar: bot va ko‘chalar';

    protected static ?string $slug = 'dizayn/xodimlar/royxat';

    protected static bool $shouldRegisterNavigation = false;

    public static function canViewAny(): bool
    {
        return User::currentIsAdmin() && DizaynModel::available();
    }

    public static function canDelete($record): bool
    {
        return ! $record->inspections()->exists(); // dalil yuborgan xodim o'chirilmaydi — «Faol» belgisi olinadi
    }

    public static function districtOptions(): array
    {
        return District::orderBy('sort_order')->orderBy('id')->pluck('name', 'id')->map(fn ($n) => Latin::of($n))->all();
    }

    public static function form(Form $form): Form
    {
        return $form->columns(2)->schema([
            self::nameField(),
            self::phoneField(),
            self::phoneField('phone2', false),
            Forms\Components\Select::make('district_id')->label('O‘z tumani')->live()->placeholder('Biriktirilmagan')->native(false)
                ->helperText('Botda xodim menyusi shu tuman bilan ochiladi.')
                ->options(fn () => self::districtOptions())
                ->afterStateUpdated(fn (Forms\Set $set) => $set('priority_streets', [])),
            Forms\Components\CheckboxList::make('district_ids')->label('Qo‘shimcha tumanlar (bu tumanlarni ham ko‘radi va ishlaydi)')->columnSpanFull()
                ->options(fn () => self::districtOptions())->columns(4)->gridDirection('row')->bulkToggleable()->live()
                ->helperText('«Hammasini tanlash» — barcha tumanlar. Bo‘sh qoldirilsa — faqat o‘z tumani. Mini App’da ko‘cha nomi yonida tumani yoziladi.')
                ->formatStateUsing(fn ($state) => array_map('strval', (array) ($state ?? [])))
                ->dehydrateStateUsing(fn ($state, Forms\Get $get) => array_values(array_diff(array_map('intval', (array) $state), [(int) $get('district_id')])) ?: null),
            Forms\Components\Select::make('priority_streets')->label('Biriktirilgan ko‘chalar')->multiple()->searchable()->columnSpanFull()
                ->helperText('Xodim Mini App’da faqat shu ko‘chalarni ko‘radi va ularda ishlaydi. Bo‘sh qoldirilsa — tumanlarining hamma ko‘chalari.')
                ->options(function (Forms\Get $get) {
                    $ids = array_values(array_unique(array_filter(array_map('intval', [$get('district_id'), ...(array) ($get('district_ids') ?? [])]))));
                    $names = District::whereIn('id', $ids)->pluck('name', 'id')->map(fn ($n) => preg_replace('/\s+tumani$/u', '', Latin::of($n)));

                    return $ids ? Street::whereIn('district_id', $ids)->orderBy('district_id')->orderBy('sort_order')->orderBy('id')->get(['id', 'name', 'district_id'])
                        ->mapWithKeys(fn ($s) => [$s->id => Latin::of($s->name).(count($ids) > 1 ? ' ('.$names[$s->district_id].')' : '')])->all() : [];
                })
                ->dehydrateStateUsing(fn ($state) => array_values(array_map('intval', (array) $state)) ?: null),
            Forms\Components\Textarea::make('streets_note')->label('Izoh')->rows(2)->columnSpanFull(),
            Forms\Components\Toggle::make('is_active')->label('Faol')->default(true),
        ]);
    }

    public static function nameField(): Forms\Components\TextInput
    {
        return Forms\Components\TextInput::make('full_name')->label('F.I.Sh.')->required()->maxLength(150);
    }

    /** Telefon — bot saqlaydigan ko'rinishda tekshiriladi: «90 123 45 67» va «+998901234567» bir raqam. */
    public static function phoneField(string $name = 'phone', bool $required = true): Forms\Components\TextInput
    {
        return Forms\Components\TextInput::make($name)->label($name === 'phone' ? 'Telefon' : 'Qo‘shimcha raqam (2-raqam)')->tel()->required($required)
            ->placeholder('+998 90 123 45 67')
            ->helperText($name === 'phone' ? 'Xodim botda shu raqamni «Raqamni yuborish» tugmasi bilan tasdiqlaydi.' : 'Ixtiyoriy. Xodim shu raqam bilan ham tasdiqlay oladi.')
            ->formatStateUsing(fn ($state) => $state ? Phone::format($state) : $state)
            ->rules([fn ($record) => function (string $attribute, $value, \Closure $fail) use ($record) {
                if (blank($value)) {
                    return;
                }
                $phone = Phone::e164($value);
                $self = $record instanceof Staff ? $record->getKey() : null;
                if ($phone === null) {
                    $fail('Raqam noto‘g‘ri. Namuna: +998 90 123 45 67');
                } elseif (Staff::where(fn ($q) => $q->where('phone', $phone)->orWhere('phone2', $phone))->when($self, fn ($q) => $q->whereKeyNot($self))->exists()) {
                    $fail('Bu raqam boshqa xodimga biriktirilgan.');
                }
            }])
            ->dehydrateStateUsing(fn ($state) => blank($state) ? null : Phone::e164($state));
    }

    /** «Barcha tumanlar» yoki «+ Chilonzor, Mirobod» — o'z tumanidan tashqari ochiq tumanlar. */
    public static function access(Staff $s): ?string
    {
        $extra = array_values(array_diff($s->districtIds(), [(int) $s->district_id]));
        if (! $extra) {
            return null;
        }
        if ($s->hasAllDistricts()) {
            return '🌐 Barcha tumanlar';
        }
        $names = District::pluck('name', 'id')->map(fn ($n) => preg_replace('/\s+tumani$/u', '', Latin::of($n)));

        return '+ '.collect($extra)->map(fn ($id) => $names[$id] ?? $id)->implode(', ');
    }

    private static function streetNames(Staff $s): string
    {
        $ids = $s->streetIds();

        return $ids === null ? '' : Street::whereIn('id', $ids)->orderBy('sort_order')->orderBy('name')->pluck('name')->map(fn ($n) => Latin::of($n))->implode(', ');
    }

    public const BOT_STATES = ['linked' => 'Botda tasdiqlangan', 'waiting' => 'Raqami botda bor, tasdiqlamagan', 'absent' => 'Bu raqam botda yo‘q'];

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with('district')->withCount([
                'inspections as sent_count' => fn ($query) => $query->whereNotNull('review'),
                'inspections as approved_count' => fn ($query) => $query->where('review', Inspection::APPROVED),
                'createdObjects as objects_count',
            ]))
            ->defaultSort('full_name')
            ->defaultGroup(Tables\Grouping\Group::make('district_id')->label('Tuman')->titlePrefixedWithLabel(false)->collapsible()
                ->getTitleFromRecordUsing(fn (Staff $s) => $s->district ? Latin::of($s->district->name) : 'Hech qaysi tumanga biriktirilmagan')
                ->orderQueryUsing(fn ($query, string $direction) => $query->orderBy(District::select('sort_order')->whereColumn('districts.id', 'staff.district_id'), $direction)))
            ->groupingSettingsHidden()
            ->paginated([25, 50, 'all'])->defaultPaginationPageOption(50)
            ->columns([
                Tables\Columns\TextColumn::make('full_name')->label('F.I.Sh.')->formatStateUsing(fn ($state) => Latin::of($state))->weight('medium')
                    ->searchable(query: fn ($query, string $search) => $query->whereRaw('LOWER(full_name) LIKE ?', ['%'.mb_strtolower($search).'%']))
                    ->description(fn (Staff $s) => collect([self::access($s), self::streetNames($s) ?: $s->streets_note])->filter()->implode(' · ') ?: null),
                Tables\Columns\TextColumn::make('phone')->label('Telefon')->formatStateUsing(fn ($state) => Phone::format($state))->copyable()
                    ->searchable(query: fn ($query, string $search) => $query->where(fn ($w) => $w->where('phone', 'like', '%'.preg_replace('/\D/', '', $search).'%')
                        ->orWhere('phone2', 'like', '%'.preg_replace('/\D/', '', $search).'%')))
                    ->description(fn (Staff $s) => $s->phone2 ? '2-raqam: '.Phone::format($s->phone2) : null),
                Tables\Columns\TextColumn::make('bot_state')->label('Botda')->badge()->state(fn (Staff $s) => $s->botState())
                    ->formatStateUsing(fn (string $state) => self::BOT_STATES[$state])
                    ->color(fn (string $state) => ['linked' => 'success', 'waiting' => 'warning', 'absent' => 'gray'][$state])
                    ->tooltip(fn (Staff $s) => match ($s->botState()) {
                        'linked' => 'Telegram ID: '.$s->user_id,
                        'waiting' => 'Shu raqam bilan botga kirgan. /start bosib, raqamni «Raqamni yuborish» tugmasi bilan yuborsin — yoki «Botga bog‘lash».',
                        default => 'Botda bu raqamni yuborgan odam yo‘q: boshqa raqam bilan kirgan bo‘lishi mumkin — «Botga bog‘lash» yoki «Taklif havolasi».',
                    }),
                Tables\Columns\TextColumn::make('objects_count')->label('Kiritgan tadbirkorlar')->alignEnd(),
                Tables\Columns\TextColumn::make('sent_count')->label('Yuborgan dalillar')->alignEnd(),
                Tables\Columns\TextColumn::make('approved_count')->label('Tasdiqlangan')->alignEnd(),
                Tables\Columns\IconColumn::make('is_active')->label('Faol')->boolean()
                    ->action(Tables\Actions\Action::make('toggleActive')->requiresConfirmation()
                        ->modalHeading(fn (Staff $record) => $record->is_active ? 'Xodimni nofaol qilish' : 'Xodimni faol qilish')
                        ->modalDescription(fn (Staff $record) => $record->is_active
                            ? 'Xodim Mini App’dan foydalana olmaydi; boshlangan, yuborilmagan dalili ham to‘xtaydi.' : 'Xodim yana Mini App’da ishlay oladi.')
                        ->action(fn (Staff $record) => $record->update(['is_active' => ! $record->is_active]))),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('district_id')->label('Tuman')->options(fn () => self::districtOptions()),
                Tables\Filters\TernaryFilter::make('linked')->label('Botga bog‘langan')
                    ->queries(true: fn ($query) => $query->whereNotNull('user_id'), false: fn ($query) => $query->whereNull('user_id')),
                Tables\Filters\TernaryFilter::make('is_active')->label('Faol'),
            ])
            ->bulkActions([
                Tables\Actions\BulkAction::make('toDistrict')->label('Bitta tumanga biriktirish')->icon('heroicon-o-map-pin')->color('primary')
                    ->modalHeading('Belgilangan xodimlarni bitta tumanga biriktirish')
                    ->modalDescription('Ular faqat shu tumanda ishlaydi: qo‘shimcha tumanlari va biriktirilgan ko‘chalari olinadi.')
                    ->form([Forms\Components\Select::make('district')->label('Tuman')->required()->native(false)->options(fn () => self::districtOptions())])
                    ->action(function (\Illuminate\Support\Collection $records, array $data) {
                        $n = \App\Support\Dizayn\StaffAccess::toDistrict($records->modelKeys(), (int) $data['district']);
                        Notification::make()->success()->title("$n xodim ".Latin::of(District::find($data['district'])?->name).'ga biriktirildi')->send();
                    })->deselectRecordsAfterCompletion(),
                Tables\Actions\BulkAction::make('grantAll')->label('Barcha tumanlarni ochish')->icon('heroicon-o-globe-alt')->color('success')
                    ->requiresConfirmation()->modalHeading('Belgilangan xodimlarga barcha tumanlar')
                    ->modalDescription('Xodimlar botda va Mini App’da barcha tumanlarning ko‘chalarini ko‘radi va ularda ishlay oladi. O‘z tumani o‘zgarmaydi.')
                    ->action(function (\Illuminate\Support\Collection $records) {
                        $n = \App\Support\Dizayn\StaffAccess::grantAll($records->modelKeys());
                        Notification::make()->success()->title("$n xodimga barcha tumanlar ochildi")->send();
                    })->deselectRecordsAfterCompletion(),
                Tables\Actions\BulkAction::make('ownOnly')->label('Faqat o‘z tumani')->icon('heroicon-o-arrow-uturn-left')->color('gray')
                    ->requiresConfirmation()->modalHeading('Qo‘shimcha tumanlarni yopish')
                    ->modalDescription('Belgilangan xodimlar yana faqat o‘z tumanida ishlaydi.')
                    ->action(function (\Illuminate\Support\Collection $records) {
                        $n = \App\Support\Dizayn\StaffAccess::ownOnly($records->modelKeys());
                        Notification::make()->success()->title("$n xodim faqat o‘z tumanida")->send();
                    })->deselectRecordsAfterCompletion(),
            ])
            ->actions([
                self::linkAction(),
                Tables\Actions\Action::make('invite')->label('Taklif havolasi')->icon('heroicon-o-envelope')->color('info')
                    ->visible(fn (Staff $record) => $record->user_id === null)
                    ->modalHeading(fn (Staff $record) => Latin::of($record->full_name).' — taklif havolasi')
                    ->modalContent(function (Staff $record) {
                        $inv = $record->inviteLink();
                        $text = 'Assalomu alaykum! Siz '.($record->district ? Latin::of($record->district->name) : 'tuman').' xodimi sifatida Dizayn-kod botiga qo‘shildingiz. '
                            ."Quyidagi havolani oching va «Start» tugmasini bosing:\n".$inv['link'];

                        return view('filament.dizayn.staff-invite', ['link' => $inv['link'], 'text' => $text, 'expires' => $inv['expires']->format('d.m.Y H:i')]);
                    })
                    ->modalSubmitAction(false)->modalCancelActionLabel('Yopish')
                    ->extraModalFooterActions(fn () => [
                        Tables\Actions\Action::make('renew')->label('Yangi havola (eskisi ishlamaydi)')->color('gray')->requiresConfirmation()
                            ->action(fn (Staff $record) => $record->inviteLink(true)),
                    ]),
                Tables\Actions\EditAction::make()->label('Tahrirlash')
                    ->after(fn (Staff $record) => \App\Models\AuditLog::record('dizayn.staff.edited', null, ['staff' => $record->id, 'by' => auth()->id()])),
                Tables\Actions\ActionGroup::make([
                    Tables\Actions\Action::make('unlink')->label('Telegram bog‘lanishini uzish')->icon('heroicon-o-link-slash')->color('gray')
                        ->visible(fn (Staff $record) => $record->user_id !== null)->requiresConfirmation()
                        ->modalDescription('Xodim telefonini almashtirgan bo‘lsa: keyingi /start da raqamini qayta tasdiqlaydi.')
                        ->action(fn (Staff $record) => $record->forceFill(['user_id' => null])->save()),
                    Tables\Actions\DeleteAction::make()->label('O‘chirish')
                        ->modalDescription('Dalil yubormagan xodimgina o‘chiriladi. Ishlagan xodimni «Faol» belgisini o‘chirib qo‘ying.'),
                ])->icon('heroicon-m-ellipsis-vertical')->color('gray'),
            ]);
    }

    /** Admin xodimni botdagi akkauntiga qo'lda bog'laydi (xodim botda /start bosgan bo'lishi kerak). */
    public static function linkAction(): Tables\Actions\Action
    {
        return Tables\Actions\Action::make('link')->label('Botga bog‘lash')->icon('heroicon-o-link')->color('success')
            ->visible(fn (Staff $record) => $record->user_id === null)
            ->modalHeading(fn (Staff $record) => Latin::of($record->full_name).' — botga bog‘lash')
            ->modalDescription('Odatda xodim botda raqamini «Raqamni yuborish» tugmasi bilan o‘zi tasdiqlaydi. Boshqa raqam bilan kirgan bo‘lsa — '
                .'bu yerda bog‘lang (xodim avval botda /start bosgan bo‘lishi kerak). Bog‘langach, botda xodim menyusi va Mini App ochiladi.')
            ->modalSubmitActionLabel('Bog‘lash')
            ->form([
                Forms\Components\Select::make('user_id')->label('Botdagi akkaunti')->required()->searchable()
                    ->helperText('Ism, telefon yoki @username bo‘yicha qidiring. ★ — xodimning raqami bilan kirgan, ≈ — ismi o‘xshash. Oxirida botga kirgan vaqti.')
                    ->options(fn (Staff $record) => self::botAccounts($record, null))
                    ->getSearchResultsUsing(fn (Staff $record, string $search) => self::botAccounts($record, $search))
                    ->getOptionLabelUsing(fn ($value) => ($u = BotUser::find($value)) ? self::account($u) : (string) $value),
            ])
            ->action(fn (Staff $record, array $data) => self::linkToBot($record, (int) $data['user_id']));
    }

    /** Bog'laydi (akkaunt boshqa xodimda bo'lsa — undan olinadi) va xodimga botda xabar yuboradi. */
    public static function linkToBot(Staff $s, int $uid): void
    {
        DB::connection('dizayn')->transaction(function () use ($s, $uid) {
            Staff::where('user_id', $uid)->whereKeyNot($s->getKey())->update(['user_id' => null]);
            $s->forceFill(['user_id' => $uid])->save();
            DB::connection('dizayn')->table('outbox')->insert(['user_id' => $uid, 'created_at' => now()->utc()->format('Y-m-d H:i:s'),
                'text' => '✅ Siz '.($s->district?->name ?? 'tuman').' xodimi sifatida biriktirildingiz. Xodim menyusini ochish uchun /start ni bosing.']);
        });
        \App\Models\AuditLog::record('dizayn.staff.linked', null, ['staff' => $s->id, 'user' => $uid, 'by' => auth()->id()]);
        Notification::make()->success()->title('Bog‘landi')->body(Latin::of($s->full_name).': botda xabar boradi, /start bosgach xodim menyusi ochiladi.')->send();
    }

    /** Bog'lash uchun akkauntlar: xodim raqami bilan kirgan tepada, keyin ismi o'xshash, keyin botga oxirgi kirganlar. */
    public static function botAccounts(Staff $staff, ?string $search): array
    {
        $q = BotUser::query()->whereNotIn('user_id', Staff::whereNotNull('user_id')->select('user_id'));
        if ($search !== null && trim($search) !== '') {
            $s = mb_strtolower(trim($search));
            $digits = preg_replace('/\D/', '', $search);
            $q->where(fn ($w) => $w->whereRaw('LOWER(full_name) LIKE ?', ["%$s%"])->orWhereRaw('LOWER(first_name) LIKE ?', ["%$s%"])
                ->orWhereRaw('LOWER(username) LIKE ?', ['%'.ltrim($s, '@').'%'])
                ->when(strlen($digits) >= 4, fn ($w) => $w->orWhere('phone', 'like', "%$digits%")));
        } else {
            $name = '%'.mb_strtolower(trim((string) $staff->full_name)).'%';
            $q->orderByRaw("CASE WHEN phone = ? THEN 0 WHEN LOWER(COALESCE(full_name, '') || ' ' || COALESCE(first_name, '') || ' ' || COALESCE(last_name, '')) LIKE ? THEN 1 ELSE 2 END",
                [$staff->phone, $name])->orderByDesc('last_seen');
        }
        $similar = fn (BotUser $u) => filled($staff->full_name) && str_contains(mb_strtolower($u->full_name.' '.$u->first_name.' '.$u->last_name), mb_strtolower(trim((string) $staff->full_name)));

        return $q->limit(30)->get()->mapWithKeys(fn (BotUser $u) => [$u->user_id => self::account($u, $u->phone === $staff->phone, $similar($u))])->all();
    }

    public static function account(BotUser $u, bool $samePhone = false, bool $sameName = false): string
    {
        $seen = $u->last_seen ? ' · '.$u->last_seen->format('d.m H:i') : '';

        return trim(($samePhone ? '★ ' : ($sameName ? '≈ ' : '')).($u->displayName() ?: 'ID '.$u->user_id)
            .($u->phone ? ' · '.Phone::format($u->phone) : '').($u->username ? ' · @'.$u->username : '').$seen);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageStaff::route('/')];
    }
}
