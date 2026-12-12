<?php

namespace App\Filament\Resources\Groups\Pages;

use App\Access\GroupConnector;
use App\Filament\CurrentAdmin;
use App\Filament\Resources\Groups\GroupResource;
use App\Telegram\Exceptions\TelegramException;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;

class ListGroups extends ListRecords
{
    protected static string $resource = GroupResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('connect')
                ->label('Connect group')
                ->modalDescription('Add the bot to the group as an admin with "Invite users" and "Ban users", then enter the group\'s chat ID. Supergroup IDs start with -100.')
                ->schema([
                    TextInput::make('chat_id')
                        ->label('Chat ID')
                        ->required()
                        ->integer()
                        ->rule('lt:0')
                        ->validationMessages(['lt' => 'Group chat IDs are negative numbers.']),
                ])
                ->action(function (array $data, GroupConnector $connector): void {
                    try {
                        $group = $connector->connect((int) $data['chat_id'], CurrentAdmin::get());
                    } catch (TelegramException $e) {
                        Notification::make()->danger()->title('Could not connect the group')->body($e->description)->send();

                        return;
                    }

                    $missing = $group->missingRights();
                    Notification::make()
                        ->title("Connected: {$group->title}")
                        ->body($missing === [] ? 'The bot has all the rights it needs.' : 'The bot still needs: '.implode(', ', $missing).'.')
                        ->color($missing === [] ? 'success' : 'warning')
                        ->send();
                }),
        ];
    }
}
