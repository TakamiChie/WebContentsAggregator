# 毎日の活動内容

`src/generate_daily_activity.php` は収集済みの SQLite を読み取り専用で開き、既存の `LLM_MODEL` と `LLM_API_URL` を使って、活動を三つの箇条書きにまとめます。各項目の本文は30文字を目安に生成し、長い応答も全文を表示します。

## 設定

`setting.json` の `DAILY_ACTIVITY.MARKDOWN_PATH` に出力先を指定します。相対パスの基準は集約リポジトリのルートです。`settings.json` も存在する場合は、SQLite と LLM の既存設定をそちらから読み、`setting.json` の `DAILY_ACTIVITY` を優先します。参照する収集元を変える場合は `setting.json.sample` の各 `SOURCE_ID` を指定します。

```json
{
  "DAILY_ACTIVITY": {
    "MARKDOWN_PATH": "../../onpu-tamago.net.2026/contents/user/pages/recent/default.md"
  }
}
```

同梱の Dagu ワークフローでは、`classify_topics` 成功後の22時台（日本時間）の実行で当日分を生成します。未設定なら定期実行をスキップします。同じ日付の見出しがすでにある場合は追記を省略します。Markdown に YAML フロントマターがある場合は、その直後に新しい項目を挿入します。

## プレビューと手動実行

```powershell
php src/generate_daily_activity.php --dry-run --date 2026/11/29
php src/generate_daily_activity.php --date 2026/11/29
```

`--dry-run` は Markdown を書き換えず、生成内容と実行結果を標準出力に表示します。日付を省略すると日本時間の当日です。`--settings FILE` では別の設定一式を指定できます。

保存・プレビューの成功時は、`DISCORD_WEBHOOK_URL` に活動メモの本文を通知します。失敗時は同じ Webhook と標準出力に理由を表示し、終了コードは `1` です。時刻条件、出力先の未設定、同日分が登録済みでスキップした場合は、標準出力で理由を確認できます。

Markdown は `templates/daily_activity.md` のひな形から生成します。活動日の日付は見出しに表示し、各項目に参照記事が1件だけあり、記事のURLが有効な場合は、文末に 🔗 リンクを付けます。本文に混ざった記事の公開日やURLは取り除きます。

本文は常体（だ・である体）で生成します。文体や書き方は `prompt/daily-activity-system.txt`、応答の検証に失敗したときの追加指示は `prompt/daily-activity-retry.txt` で指定します。

LLM が空の応答を返した場合や通信・応答の検証でエラーが発生した場合は、1〜5秒の間隔で最大5回再試行します。すべて失敗した場合は、最後のエラーを失敗理由として報告し、Markdown は更新しません。

## 参照範囲

- 発信したことは、平日が当日朝のちえラジChat、土曜がその週の月〜金の朝配信、日曜が前日のゲームのポッドキャストです。前日にゲーム配信がなければ土曜の Substack ノートを使います。
- 考えていることは、前日の Substack ノートを新しい順に最大4件参照します。4件未満の日は取得済みの分を使います。
- やっていることは、月曜から順に近況、プログラミング、地域活動、考えていること、AI活用、前週全体、今週全体を取り上げます。「ここ最近の出来事の話」は土曜が前週、ほかの曜日が当週の最新公開回を参照します。対象回が見つからない場合は前週のちえラジChatを使います。
- 対象の配信や投稿を取得できていない項目は、記録がない旨を表示します。
