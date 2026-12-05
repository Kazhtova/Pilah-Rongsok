<?php

namespace App\Filament\Resources\TopupRequests\Pages;

use App\Filament\Resources\TopupRequests\TopupRequestResource;
use Filament\Resources\Pages\CreateRecord;

class CreateTopupRequest extends CreateRecord
{
    protected static string $resource = TopupRequestResource::class;
}
