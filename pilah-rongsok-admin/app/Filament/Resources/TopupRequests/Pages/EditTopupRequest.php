<?php

namespace App\Filament\Resources\TopupRequests\Pages;

use App\Filament\Resources\TopupRequests\TopupRequestResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditTopupRequest extends EditRecord
{
    protected static string $resource = TopupRequestResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }
}
