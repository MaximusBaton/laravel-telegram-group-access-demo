<?php

return [

    /*
    | fake: no network, the built-in simulator plays Telegram.
    | bot: the real Telegram Bot API, needs TELEGRAM_BOT_TOKEN.
    */
    'driver' => env('TELEGRAM_DRIVER', 'fake'),

    'bot_token' => env('TELEGRAM_BOT_TOKEN'),

    'bot_username' => env('TELEGRAM_BOT_USERNAME', 'demo_group_access_bot'),

    // Sent by Telegram in X-Telegram-Bot-Api-Secret-Token. Empty: derived from APP_KEY.
    'webhook_secret' => env('TELEGRAM_WEBHOOK_SECRET'),

    'api_url' => env('TELEGRAM_API_URL', 'https://api.telegram.org'),

    // chat_member updates are only delivered when listed explicitly.
    'allowed_updates' => ['message', 'callback_query', 'chat_join_request', 'chat_member', 'my_chat_member'],

    // Simulator (fake driver): where it sends its updates, from inside the Docker network.
    'simulator_webhook_url' => env('SIMULATOR_WEBHOOK_URL', 'http://app:8000/api/telegram/webhook'),

    // Long polling: how long Telegram holds a getUpdates request open, in seconds.
    'poll_timeout' => 25,

];
