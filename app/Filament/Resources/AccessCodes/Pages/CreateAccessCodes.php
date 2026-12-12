<?php

namespace App\Filament\Resources\AccessCodes\Pages;

use App\Access\AccessCodeGenerator;
use App\Filament\CurrentAdmin;
use App\Filament\Resources\AccessCodes\AccessCodeResource;
use App\Models\Plan;
use App\Telegram\BotMessages;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Schema;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Creates a batch of codes and shows them once. The plain codes live only in this page's
 * Livewire state: they are not stored, logged or put in the session, and are gone when
 * the admin leaves the page.
 *
 * @property-read Schema $form
 */
class CreateAccessCodes extends Page
{
    protected static string $resource = AccessCodeResource::class;

    protected static ?string $title = 'Create codes';

    protected string $view = 'filament.access-codes.create';

    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    /**
     * @var list<string>
     */
    public array $codes = [];

    public string $planName = '';

    public function mount(): void
    {
        $this->form->fill(['count' => 10, 'max_uses' => 1]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('plan_id')
                    ->label('Plan')
                    ->options(fn () => Plan::query()->where('is_active', true)->orderBy('name')->pluck('name', 'id'))
                    ->required(),
                TextInput::make('count')
                    ->label('How many codes')
                    ->required()
                    ->integer()
                    ->minValue(1)
                    ->maxValue(500),
                TextInput::make('max_uses')
                    ->label('Uses per code')
                    ->required()
                    ->integer()
                    ->minValue(1)
                    ->maxValue(10000),
                DateTimePicker::make('expires_at')
                    ->label('Codes expire at (UTC)')
                    ->helperText('Optional. After this moment the codes stop working; access already given stays.')
                    ->seconds(false)
                    ->rule('after:now'),
            ])
            ->statePath('data');
    }

    public function generate(AccessCodeGenerator $generator): void
    {
        $data = $this->form->getState();
        $plan = Plan::query()->where('is_active', true)->findOrFail((int) $data['plan_id']);
        $expiresAt = filled($data['expires_at'] ?? null) ? Carbon::parse($data['expires_at']) : null;

        $this->codes = $generator->create($plan, (int) $data['count'], (int) $data['max_uses'], $expiresAt, CurrentAdmin::get());
        $this->planName = $plan->name;
        $this->form->fill(['count' => 10, 'max_uses' => 1]);
    }

    public function downloadCsv(): StreamedResponse
    {
        $codes = $this->codes;

        return response()->streamDownload(function () use ($codes): void {
            $out = fopen('php://output', 'w');

            if ($out === false) {
                return;
            }

            fputcsv($out, ['code', 'link'], escape: '');

            foreach ($codes as $code) {
                fputcsv($out, [$code, BotMessages::startLink($code)], escape: '');
            }

            fclose($out);
        }, 'access-codes.csv', ['Content-Type' => 'text/csv']);
    }

    /**
     * Clears the codes from the page: after this they cannot be shown again.
     */
    public function forget(): void
    {
        $this->codes = [];
        $this->planName = '';
    }

    public function link(string $code): string
    {
        return BotMessages::startLink($code);
    }
}
