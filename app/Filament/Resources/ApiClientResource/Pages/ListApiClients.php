<?php

namespace App\Filament\Resources\ApiClientResource\Pages;

use App\Filament\Resources\ApiClientResource;
use App\Models\ApiClient;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListApiClients extends ListRecords
{
    protected static string $resource = ApiClientResource::class;

    public function getSubheading(): ?string
    {
        return 'Tashqi tizimlar uchun faqat o‘qiladigan analitik API (davomat, soatlik nazorat, topshiriqlar). Manzil: '
            .url('/api/v1/analytics').' · Xodimlar faqat anonim kod (X-001) bilan beriladi.';
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('issue')->label('Yangi akkaunt')->icon('heroicon-o-plus')
                ->modalHeading('Yangi xizmat akkaunti (faqat o‘qish)')
                ->form(fn (\Filament\Forms\Form $form) => ApiClientResource::form($form))
                ->modalSubmitActionLabel('Yaratish')
                ->action(function (array $data) {
                    [$client, $token] = ApiClient::issue($data['name'], $data['allowed_ips'] ?? null, filled($data['expires_at'] ?? null) ? \Carbon\Carbon::parse($data['expires_at']) : null);
                    ApiClientResource::showToken($client->name.' yaratildi', $token);
                }),
        ];
    }
}
