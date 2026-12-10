<?php

// Error notification to Discord. See app/Support/DiscordNotifier.php.
return [
    // Discord channel > Integrations > Webhooks. Empty = nothing is ever sent (local, tests).
    'webhook' => env('DISCORD_ERROR_WEBHOOK'),

    // Shown in every message, so one channel can serve all projects.
    'project' => env('DISCORD_PROJECT_NAME', env('APP_NAME', 'Laravel')),

    // production | staging | development. APP_ENV is used when empty.
    'environment' => env('DISCORD_ENVIRONMENT', env('APP_ENV', 'production')),

    // Discord user ids of the project's developers, comma separated. All are mentioned on every error.
    'developers' => env('DISCORD_DEVELOPER_IDS'),

    // Daily "still alive" message from the scheduler (JST, HH:MM). Empty = off.
    'alive_at' => env('DISCORD_ALIVE_AT', '09:00'),
];
