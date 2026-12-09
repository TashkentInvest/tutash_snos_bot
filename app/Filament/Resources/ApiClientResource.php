<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ApiClientResource\Pages;
use App\Models\ApiClient;
use App\Models\User;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\HtmlString;

/**
 * «Sozlamalar → API kirish»: tashqi tizimlarning xizmat akkauntlari (masalan AI_ANALITIK) — faqat o'qiydigan analitik API.
 * Token yaratilganda bir marta ko'rsatiladi; bekor qilish va yangilash shu yerda; har bir murojaat jurnalda.
 */
class ApiClientResource extends Resource
{
    protected static ?string $model = ApiClient::class;

    protected static ?string $navigationGroup = 'Sozlamalar';

    protected static ?string $navigationIcon = 'heroicon-o-key';

    protected static ?string $navigationLabel = 'API kirish';

    protected static ?string $modelLabel = 'xizmat akkaunti';

    protected static ?string $pluralModelLabel = 'API kirish (xizmat akkauntlari)';

    protected static ?string $slug = 'api-kirish';

    protected static ?int $navigationSort = 20;

    public static function canViewAny(): bool
    {
        return User::currentIsAdmin();
    }

    public static function canCreate(): bool
    {
        return false; // «Yangi akkaunt» tugmasi — token bir marta ko'rsatiladi
    }

    public static function canEdit($record): bool
    {
        return false;
    }

    public static function canDelete($record): bool
    {
        return false; // o'chirilmaydi — bekor qilinadi (jurnal saqlanadi)
    }

    /** Tokenni bir marta ko'rsatadi (bazada faqat xeshi bor). */
    public static function showToken(string $title, string $token): void
    {
        Notification::make()->title($title)->persistent()->success()
            ->body(new HtmlString('Token faqat hozir ko‘rsatiladi — nusxalab, xavfsiz kanal orqali bering:<br><code style="user-select:all;word-break:break-all;font-size:12px;">'
                .e($token).'</code>'))->send();
    }

    public static function form(Forms\Form $form): Forms\Form
    {
        return $form->schema([
            Forms\Components\TextInput::make('name')->label('Nomi')->required()->maxLength(60)->default('AI_ANALITIK')
                ->unique(ApiClient::class, 'name')->regex('/^[A-Za-z0-9_\-]+$/')->helperText('Masalan AI_ANALITIK (lotin harflari, raqam, _ va -).'),
            Forms\Components\TextInput::make('allowed_ips')->label('Ruxsat etilgan IP manzillar (ixtiyoriy)')
                ->helperText('Vergul bilan. Bo‘sh — istalgan IP (token bilan).')->maxLength(500),
            Forms\Components\DateTimePicker::make('expires_at')->label('Amal qilish muddati (ixtiyoriy)')->native(false)->minDate(now()),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->withCount('logs'))
            ->defaultSort('created_at', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('name')->label('Akkaunt')->weight('bold')->description(fn (ApiClient $r) => 'token …'.$r->token_hint),
                Tables\Columns\TextColumn::make('scope')->label('Huquq')->badge()->color('gray')->formatStateUsing(fn () => 'faqat o‘qish'),
                Tables\Columns\TextColumn::make('state')->label('Holat')->badge()
                    ->state(fn (ApiClient $r) => $r->revoked_at ? 'Bekor qilingan' : ($r->isUsable() ? 'Faol' : 'Muddati tugagan'))
                    ->color(fn (string $state) => $state === 'Faol' ? 'success' : 'danger'),
                Tables\Columns\TextColumn::make('allowed_ips')->label('IP')->placeholder('istalgan')->limit(30),
                Tables\Columns\TextColumn::make('expires_at')->label('Muddati')->dateTime('d.m.Y H:i')->placeholder('cheksiz'),
                Tables\Columns\TextColumn::make('last_used_at')->label('Oxirgi murojaat')->since()->placeholder('hali yo‘q'),
                Tables\Columns\TextColumn::make('logs_count')->label('Murojaatlar')->alignEnd(),
                Tables\Columns\TextColumn::make('created_at')->label('Yaratilgan')->dateTime('d.m.Y H:i')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->actions([
                Tables\Actions\Action::make('logs')->label('Jurnal')->icon('heroicon-o-list-bullet')->color('gray')
                    ->modalHeading(fn (ApiClient $record) => $record->name.' — oxirgi murojaatlar')->modalWidth('5xl')
                    ->modalSubmitAction(false)->modalCancelActionLabel('Yopish')
                    ->modalContent(fn (ApiClient $record) => view('filament.api-logs', ['logs' => $record->logs()->latest('created_at')->limit(100)->get()])),
                Tables\Actions\Action::make('rotate')->label('Yangi token')->icon('heroicon-o-arrow-path')->color('warning')
                    ->requiresConfirmation()->modalHeading('Token yangilansinmi?')
                    ->modalDescription('Eski token darhol ishlamay qoladi. Yangisi bir marta ko‘rsatiladi.')
                    ->action(fn (ApiClient $record) => self::showToken($record->name.': yangi token', $record->rotate())),
                Tables\Actions\Action::make('revoke')->label('Bekor qilish')->icon('heroicon-o-no-symbol')->color('danger')
                    ->visible(fn (ApiClient $record) => ! $record->revoked_at)
                    ->requiresConfirmation()->modalHeading('Kirish bekor qilinsinmi?')
                    ->modalDescription('Token darhol ishlamay qoladi. Keyin «Yangi token» bilan qayta ochish mumkin.')
                    ->action(function (ApiClient $record) {
                        $record->revoke();
                        Notification::make()->title('Bekor qilindi')->success()->send();
                    }),
            ])
            ->emptyStateHeading('Hali xizmat akkaunti yo‘q')
            ->emptyStateDescription('«Yangi akkaunt» — masalan AI_ANALITIK uchun faqat o‘qiydigan token.');
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListApiClients::route('/')];
    }
}
