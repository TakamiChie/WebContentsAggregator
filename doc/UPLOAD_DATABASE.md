# サイトの SQLite レコード同期

`php src/upload_database.php` はローカルの SQLite から一貫したスナップショットを作り、`ARTICLE.sql` を従来どおり `SQL_EXPORT_DIR` に保存します。その後、SSH 経由でサイトのデータベースと照合し、追加・更新が必要な `SOURCE` と `ARTICLE` のレコードを送ります。サイト上の既存 SQLite にトランザクションで適用します。

- 配信元は `SOURCE.id`、記事は `ARTICLE.content_id` で照合します。配信元 ID は両環境で共通にしてください。
- 一致したレコードと同期済みレコードの内容ハッシュを、サイトの `WEB_CONTENT_SYNC_BASELINE` テーブルに記録します。その後サイトで編集・削除されたレコードは、以降の同期でもサイト側を優先します。適用直前にも照合するため、同期中にサイトで加えられた変更を保護できます。
- 初回から内容が異なる既存レコードはサイト側を採用します。初回の照合時にサイトに存在しないレコードは追加対象になります。ローカル側の削除はサイトへ伝播しません。

実行元には OpenSSH と PHP の `pdo_sqlite`、サイト側には PHP 8.0 以降の CLI と `pdo_sqlite` が必要です。SSH ユーザーが既存のデータベースとその親ディレクトリへ書き込めることを確認してください。実行ユーザーの `known_hosts` には、確認済みのサーバー公開鍵を事前に登録してください。SSH 鍵または SSH エージェントで認証します。

`settings.json` の既存の `DATABASE_UPLOAD` 設定を使用します。サイト側で PHP の実行ファイルを指定する必要があれば `REMOTE_PHP` を設定します。

```json
{
  "OUTPUT_PATH": "~/Documents/onpu-tamago.net.2026/contents/user/data/mediadata.sqlite3",
  "SQL_EXPORT_DIR": "~/Documents/onpu-tamago.net.2026/contents/sql",
  "DATABASE_UPLOAD": {
    "URL": "sftp://example.com/var/www/data/mediadata.sqlite3",
    "USERNAME": "deploy",
    "PRIVATE_KEY": "~/.ssh/id_ed25519",
    "REMOTE_PHP": "php",
    "TIMEOUT": 300
  }
}
```

Dagu の `upload_database` ステップも同じコマンドを実行します。SQL の保存や同期に失敗すると、終了コード 1 を返します。実行結果には追加・更新・サイト優先・保留の件数を出力します。同期完了時に、サイトでコミットされた `SOURCE` と `ARTICLE` の SQL をパラメーターの値とともに実行順で標準出力へ書き出し、Discord の完了通知に `sqlite-sync.sql` として添付します。変更がなければ両方にその旨を表示します。添付が 8 MiB を超える場合は分割し、ファイル名の番号順につなぐと元の SQL になります。

## サイトの `recent` フォルダのアップロード

`php src/upload_recent.php` は、`DAILY_ACTIVITY.MARKDOWN_PATH` の親フォルダにある通常ファイルをサブフォルダも含めて SFTP で送信します。相対パスを保持し、転送先に必要なフォルダを作成します。同名のファイルは上書きします。

`settings.json` の既存の `DAILY_ACTIVITY` に加えて、リモート側の絶対パスを指定します。

```json
{
  "RECENT_UPLOAD": {
    "REMOTE_DIR": "/path/to/user/pages/recent"
  }
}
```

接続先ホスト、ポート、ユーザー名、認証、タイムアウトは `DATABASE_UPLOAD` から取得します。`PASSWORD_ENV` と `SSH_PUBLIC_KEY` はこの SFTP 転送で利用できます。設定例は `settings.json.sample` にあります。

`php src/upload_recent.php --dry-run` で転送対象と送信先を確認できます。Dagu では `generate_daily_activity` の完了後に実行し、`upload_database` と依存関係を持たないため並行実行できます。転送に失敗した場合は終了コード 1 を返し、再実行するとフォルダ全体を再送します。
