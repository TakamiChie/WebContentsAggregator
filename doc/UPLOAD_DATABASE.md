# データベースのリモートアップロード

`upload_database.php` は `OUTPUT_PATH` の SQLite データベースから整合性のあるスナップショットを作成します。同じスナップショットから `ARTICLE` テーブルの全行を SQL の `INSERT` 文に変換し、`SQL_EXPORT_DIR` に `ARTICLE.sql` として保存してから、SQLite ファイルをリモートへアップロードします。HTTPS（PUT）、SFTP、SCP、FTP、FTPS など、実行環境の PHP/cURL が対応する URL を利用できます。

`settings.json` に SQL の保存先フォルダとアップロード先を設定してください。保存先フォルダがなければ作成し、既存の `ARTICLE.sql` はエクスポート完了時に置き換えます。パスワードは JSON に直接保存せず、環境変数名を指定します。

```json
{
  "OUTPUT_PATH": "~/Documents/onpu-tamago.net.2026/user/data/mediadata.sqlite3",
  "SQL_EXPORT_DIR": "~/Documents/onpu-tamago.net.2026/contents/sql",
  "DATABASE_UPLOAD": {
    "URL": "sftp://example.com/var/www/data/mediadata.sqlite3",
    "USERNAME": "deploy",
    "PASSWORD_ENV": "WEBCONTENTS_UPLOAD_PASSWORD",
    "PRIVATE_KEY": "",
    "SSH_PUBLIC_KEY": "",
    "TIMEOUT": 300
  }
}
```

SSH 鍵を使う場合は、パスワード設定の代わりに次の項目を指定できます。`~` で始まるパスも利用できます。

```json
{
  "DATABASE_UPLOAD": {
    "URL": "sftp://example.com/var/www/data/mediadata.sqlite3",
    "USERNAME": "deploy",
    "PASSWORD_ENV": "",
    "PRIVATE_KEY": "~/.ssh/id_ed25519",
    "SSH_PUBLIC_KEY": "~/.ssh/id_ed25519.pub",
    "TIMEOUT": 300
  }
}
```

単独で確認する場合は次を実行します。

```sh
php src/upload_database.php
```

SQL の保存または SQLite ファイルの送信に失敗すると、終了コード 1 になり、Dagu のワークフローも失敗として記録されます。

## サイトの `recent` フォルダのアップロード

`php src/upload_recent.php` は、`DAILY_ACTIVITY.MARKDOWN_PATH` の親フォルダにある通常ファイルをサブフォルダも含めて SFTP で送信します。相対パスを保持し、転送先に必要なフォルダを作成します。同名のファイルは上書きします。

`setting.json` の既存の `DAILY_ACTIVITY` に加えて、リモート側の絶対パスを指定します。

```json
{
  "RECENT_UPLOAD": {
    "REMOTE_DIR": "/path/to/user/pages/recent"
  }
}
```

接続先ホスト、ポート、ユーザー名、認証、タイムアウトは `DATABASE_UPLOAD` から取得します。両方の設定ファイルがある場合、`RECENT_UPLOAD` と `DAILY_ACTIVITY` は `setting.json` を優先し、`DATABASE_UPLOAD` はデータベースのアップロードと同じ設定ファイルから読み込みます。

`php src/upload_recent.php --dry-run` で転送対象と送信先を確認できます。Dagu では `generate_daily_activity` の完了後に実行し、`upload_database` と依存関係を持たないため並行実行できます。転送に失敗した場合は終了コード 1 を返し、再実行するとフォルダ全体を再送します。
