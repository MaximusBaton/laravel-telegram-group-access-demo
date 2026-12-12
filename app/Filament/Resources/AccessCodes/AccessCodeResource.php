<?php

namespace App\Filament\Resources\AccessCodes;

use App\Filament\Resources\AccessCodes\Pages\CreateAccessCodes;
use App\Filament\Resources\AccessCodes\Pages\ListAccessCodes;
use App\Filament\Resources\AccessCodes\Tables\AccessCodesTable;
use App\Models\AccessCode;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;

class AccessCodeResource extends Resource
{
    protected static ?string $model = AccessCode::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedKey;

    protected static ?string $navigationLabel = 'Access codes';

    protected static ?int $navigationSort = 2;

    // Sentence case, like the menu: Filament would say "Access Codes".
    public static function getBreadcrumb(): string
    {
        return 'Access codes';
    }

    public static function table(Table $table): Table
    {
        return AccessCodesTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAccessCodes::route('/'),
            'create' => CreateAccessCodes::route('/create'),
        ];
    }
}
