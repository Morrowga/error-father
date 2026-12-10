# Laravel Discord エラー通知

[English](README.md) | 日本語

Laravel プロジェクトで発生したエラーを Discord のチャンネルに通知します。すべてのメッセージにプロジェクト名と環境が表示されるため、複数のプロジェクトで同じチャンネルを使えます。

Laravel 11 以上が対象です(動作確認は Laravel 12)。

## 通知される内容

| ケース | 通知 |
|---|---|
| スケジュールタスクの失敗(バックグラウンド実行を含む) | する |
| キュージョブの失敗 | する |
| `error` 以上で記録されたログ(未処理の例外を含む) | する |
| 毎日の「スケジューラー稼働中」メッセージ | する |
| warning・info のログ | しない |

通知の例:

```
@担当開発者
🔴 [my-project / PRODUCTION] Scheduled task failed
Task: report:send
Reason: Exit code 1. See the project log.
Source: artisan schedule:finish
Time: 2026-01-01 00:00:05 JST
```

## 導入手順

1. このリポジトリの 2 つのファイルをプロジェクトにコピーします。

   | このリポジトリのファイル | 配置先 |
   |---|---|
   | `DiscordNotifier.php` | `app/Support/DiscordNotifier.php` |
   | `discord-notifier.php` | `config/discord-notifier.php` |

   `app/Support/` が無い場合は作成してください。ファイル名は変更しないでください。

2. `app/Providers/AppServiceProvider.php` に登録します。

   ```php
   public function boot(): void
   {
       \App\Support\DiscordNotifier::register();
   }
   ```

3. `.env` に追加します。

   ```
   DISCORD_ERROR_WEBHOOK=
   DISCORD_PROJECT_NAME=my-project
   DISCORD_ENVIRONMENT=production
   DISCORD_DEVELOPER_IDS=
   DISCORD_ALIVE_AT=09:00
   ```

4. 反映します。

   ```bash
   php artisan config:clear
   php artisan queue:restart
   ```

## 設定項目

| キー | 内容 |
|---|---|
| `DISCORD_ERROR_WEBHOOK` | Webhook URL。**空の場合は何も送信しません**(ローカル環境やテストでは空にしてください)。 |
| `DISCORD_PROJECT_NAME` | すべてのメッセージに表示されるプロジェクト名。 |
| `DISCORD_ENVIRONMENT` | `production` は 🔴、それ以外は 🟡 で表示します。未設定の場合は `APP_ENV` を使います。 |
| `DISCORD_DEVELOPER_IDS` | 開発者の Discord ユーザー ID(カンマ区切り)。エラー通知のたびに全員にメンションします。 |
| `DISCORD_ALIVE_AT` | 毎日のメッセージを送る時刻(日本時間)。空にすると送りません。 |

**Webhook URL の取得:** チャンネルの設定 → 連携サービス → ウェブフック → 新しいウェブフック → URL をコピー

**ユーザー ID の取得:** ユーザー設定 → 詳細設定 → 開発者モードをオン → メンバーを右クリック → ユーザー ID をコピー

Webhook URL は `.env` にのみ記載してください。URL を知っている人は誰でもチャンネルに投稿できます。Git には絶対にコミットしないでください。

## 動作確認

```bash
php artisan tinker --execute='Log::error("Discord test");'
php artisan schedule:list | grep discord
```

## 動作仕様

- 同じエラーは 10 分間に 1 回だけ送信します(文中の数字の違いは同じエラーとみなします)。
- 送信は 1 分間に最大 20 件です。
- Discord が停止・遅延している場合は 3 秒で諦めます。例外を投げないため、アプリケーションの動作には影響しません。

## 個人情報の扱い

送信前に、SQL 文とその値、メールアドレス、電話番号などの長い数字、トークン、URL のクエリ文字列を取り除きます。詳細はプロジェクトのログに残ります。

エラーメッセージ内に書かれた氏名や住所は判別できないため、Discord のチャンネルはチームメンバーに限定してください。

## 検知できないもの

- サーバーやスケジューラーが停止している場合は通知できません。毎日のメッセージが届かないことが停止の目安になります。
- コード内で捕捉してログに記録していないエラー。
- ブラウザ側(Vue / JavaScript)のエラー。

## ライセンス

[MIT](LICENSE)
