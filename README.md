# Laravel Discord Error Notifier

English | [日本語](README.ja.md)

Sends a Laravel project's errors to a Discord channel. One channel can serve many projects: every message shows the project name and environment.

Requires Laravel 11 or later. Tested on Laravel 12.

## What is sent

| Case | Sent |
|---|---|
| A scheduled task fails (background tasks too) | yes |
| A queue job fails | yes |
| Anything logged as `error` or higher, including unhandled exceptions | yes |
| Daily "scheduler is running" message | yes |
| Warnings and info messages | no |

Example:

```
@developer
🔴 [my-project / PRODUCTION] Scheduled task failed
Task: report:send
Reason: Exit code 1. See the project log.
Source: artisan schedule:finish
Time: 2026-01-01 00:00:05 JST
```

## Install

1. Copy the two files from this repository into your project:

   | File here | Place it at |
   |---|---|
   | `DiscordNotifier.php` | `app/Support/DiscordNotifier.php` |
   | `discord-notifier.php` | `config/discord-notifier.php` |

   Create `app/Support/` if it does not exist. Keep the file names as they are.

2. Register it in `app/Providers/AppServiceProvider.php`:

   ```php
   public function boot(): void
   {
       \App\Support\DiscordNotifier::register();
   }
   ```

3. Add to `.env`:

   ```
   DISCORD_ERROR_WEBHOOK=
   DISCORD_PROJECT_NAME=my-project
   DISCORD_ENVIRONMENT=production
   DISCORD_DEVELOPER_IDS=
   DISCORD_ALIVE_AT=09:00
   ```

4. Apply:

   ```bash
   php artisan config:clear
   php artisan queue:restart
   ```

## Settings

| Key | Meaning |
|---|---|
| `DISCORD_ERROR_WEBHOOK` | Webhook URL. **Empty = nothing is sent** (use this for local and tests). |
| `DISCORD_PROJECT_NAME` | Shown in every message. |
| `DISCORD_ENVIRONMENT` | `production` shows 🔴, anything else 🟡. Falls back to `APP_ENV`. |
| `DISCORD_DEVELOPER_IDS` | Discord user IDs, comma separated. All are mentioned on every error. |
| `DISCORD_ALIVE_AT` | Time (JST) of the daily message. Empty = off. |

**Webhook URL:** channel settings → Integrations → Webhooks → New Webhook → Copy URL.

**User ID:** User Settings → Advanced → Developer Mode on, then right-click a member → Copy User ID.

Keep the webhook URL in `.env` only. Anyone who has it can post to the channel. Never commit it.

## Test

```bash
php artisan tinker --execute='Log::error("Discord test");'
php artisan schedule:list | grep discord
```

## Behaviour

- The same error is sent once per 10 minutes (numbers in the text are ignored).
- At most 20 messages per minute.
- If Discord is down or slow, it gives up after 3 seconds. It never throws and never breaks the application.

## Privacy

Before sending, it removes SQL statements and their values, email addresses, long numbers (such as phone numbers), tokens and URL query strings. The full detail stays in your project's log.

It cannot recognise names or addresses written inside an error message, so limit the Discord channel to your team.

## Limits

- A stopped server or scheduler cannot report itself. The daily message going missing is the sign.
- Errors that the code catches without logging are not seen.
- Browser (Vue/JavaScript) errors are not included.

## License

[MIT](LICENSE)
