<?php

namespace App\Filament\Resources\ContributionResource\Pages;

use App\Filament\Resources\ContributionResource;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Str;

class CreateContribution extends CreateRecord
{
    protected static string $resource = ContributionResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['receipt_number'] = 'RCPT-' . strtoupper(Str::random(8));
        return $data;
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
