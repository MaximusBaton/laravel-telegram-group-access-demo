<?php

namespace App\Console\Commands;

use App\Models\ApiToken;
use Illuminate\Console\Command;

final class CreateApiTokenCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'api:token {name : Who will use the token, e.g. "Shop"}';

    /**
     * @var string
     */
    protected $description = 'Create a token for the API; it is shown once';

    public function handle(): int
    {
        [$token, $plain] = ApiToken::issue((string) $this->argument('name'));

        $this->info("Token #{$token->id} for {$token->name}. Copy it now: it is not stored and will not be shown again.");
        $this->line($plain);

        return self::SUCCESS;
    }
}
