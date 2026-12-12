<?php

namespace App\Providers;

use App\Simulator\SimulatedTelegram;
use App\Telegram\BotApi;
use App\Telegram\FakeBotApi;
use App\Telegram\HttpBotApi;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(BotApi::class, fn () => match (config('telegram.driver')) {
            'fake' => new FakeBotApi(new SimulatedTelegram),
            'bot' => new HttpBotApi((string) config('telegram.bot_token'), (string) config('telegram.api_url')),
            default => throw new InvalidArgumentException('TELEGRAM_DRIVER must be fake or bot.'),
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // API: 60 requests a minute per token.
        RateLimiter::for('api-v1', fn (Request $request) => Limit::perMinute(60)->by('api-token:'.hash('sha256', (string) $request->bearerToken())));
    }
}
