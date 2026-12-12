<?php

namespace App\Filament\Resources\Plans\Schemas;

use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Schema;

class PlanForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('group_id')
                    ->relationship('group', 'title')
                    ->required()
                    // Codes and accesses already belong to this group.
                    ->disabledOn('edit'),
                TextInput::make('name')
                    ->required()
                    ->maxLength(100),
                TextInput::make('duration_days')
                    ->label('Duration, days')
                    ->integer()
                    ->minValue(1)
                    ->maxValue(3650)
                    ->helperText('Leave empty for lifetime access. A change applies to codes used from now on.'),
                Toggle::make('is_active')
                    ->label('Active')
                    ->helperText('Codes of a disabled plan stop working. Access already given stays.')
                    ->default(true),
            ]);
    }
}
