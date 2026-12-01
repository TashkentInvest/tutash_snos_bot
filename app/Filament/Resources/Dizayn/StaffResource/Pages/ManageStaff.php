<?php

namespace App\Filament\Resources\Dizayn\StaffResource\Pages;

use App\Filament\Pages\Dizayn\DizaynStaff;
use App\Filament\Resources\Dizayn\StaffResource;
use Filament\Actions;
use Filament\Resources\Pages\ManageRecords;

/** Barcha xodimlar: botga bog'lash, taklif havolasi, biriktirilgan ko'chalar — «Xodimlar» (tumanlar) sahifasidan ochiladi. */
class ManageStaff extends ManageRecords
{
    protected static string $resource = StaffResource::class;

    protected static ?string $title = 'Xodimlar: bot va ko‘chalar';

    public function getSubheading(): ?string
    {
        return 'Har bir xodim: tumani, biriktirilgan ko‘chalari, botga bog‘langanmi va ishi. «Tahrirlash» — tuman va ko‘chalarni o‘zgartirish.';
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('districts')->label('Tumanlar bo‘yicha')->icon('heroicon-o-arrow-left')->color('gray')->url(DizaynStaff::getUrl()),
            Actions\CreateAction::make()->label('Xodim qo‘shish')->modalHeading('Yangi xodim')->fillForm(['is_active' => true])
                ->after(fn ($record) => \App\Models\AuditLog::record('dizayn.staff.created', null, ['staff' => $record->id, 'by' => auth()->id()])),
        ];
    }
}
