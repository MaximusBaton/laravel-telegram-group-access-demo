<?php

namespace App\Filament\Resources\AccessCodes\Pages;

use App\Filament\Resources\AccessCodes\AccessCodeResource;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;

class ListAccessCodes extends ListRecords
{
    protected static string $resource = AccessCodeResource::class;

    protected static ?string $title = 'Access codes';

    protected function getHeaderActions(): array
    {
        return [
            Action::make('create')
                ->label('Create codes')
                ->url(AccessCodeResource::getUrl('create')),
        ];
    }
}
