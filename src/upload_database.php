<?php

declare(strict_types=1);

require_once __DIR__ . '/upload_common.php';

if (!defined('UPLOAD_DATABASE_NO_MAIN')) {
  main();
}

function main(): void
{
  try {
    DiscordProgress::start(__FILE__, 'SQLite のエクスポート・アップロードを開始');
    $settings = uploadReadSettings(aggregatorSettingsPath());
    $database = uploadResolvePath(uploadRequiredString($settings, 'OUTPUT_PATH'));
    $exportDirectory = uploadResolvePath(uploadRequiredString($settings, 'SQL_EXPORT_DIR'));
    $uploadSettings = uploadRequiredObject($settings, 'DATABASE_UPLOAD');
    $url = uploadRequiredString($uploadSettings, 'URL', 'DATABASE_UPLOAD.URL');

    if (!is_file($database) || !is_readable($database)) {
      throw new RuntimeException("SQLite database is not readable: {$database}");
    }
    foreach (['pdo_sqlite', 'curl'] as $extension) {
      if (!extension_loaded($extension)) {
        throw new RuntimeException("Required PHP extension is unavailable: {$extension}");
      }
    }

    $snapshot = tempnam(sys_get_temp_dir(), 'web-contents-db-');
    if ($snapshot === false) {
      throw new RuntimeException('Cannot create a temporary database file');
    }
    // VACUUM INTO requires the destination not to exist.
    if (!unlink($snapshot)) {
      throw new RuntimeException("Cannot prepare the temporary database file: {$snapshot}");
    }

    try {
      uploadCreateSnapshot($database, $snapshot);
      DiscordProgress::send('📦', 'SQLite スナップショット作成完了');
      $sqlFile = uploadExportArticles($snapshot, $exportDirectory);
      fwrite(STDOUT, "Exported ARTICLE SQL to {$sqlFile}\n");
      DiscordProgress::send('📄', '記事テーブルのSQL出力完了', DiscordProgress::label(basename($sqlFile)));
      DiscordProgress::send('📤', 'SQLite スナップショットを転送中');
      uploadFile($snapshot, $url, $uploadSettings);
      DiscordProgress::send('✅', 'SQLite のアップロード完了', filesize($snapshot) . ' バイト');
      fwrite(STDOUT, sprintf("Uploaded SQLite database (%d bytes) to %s\n", filesize($snapshot), uploadSafeUrl($url)));
    } finally {
      if (is_file($snapshot)) {
        @unlink($snapshot);
      }
    }
  } catch (Throwable $error) {
    DiscordProgress::send('❌', 'SQLite のエクスポート・アップロードが失敗');
    fwrite(STDERR, "Database upload failed: {$error->getMessage()}\n");
    exit(1);
  }
}

function uploadCreateSnapshot(string $source, string $destination): void
{
  $pdo = new PDO('sqlite:' . $source, null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_TIMEOUT => 30,
  ]);
  $quotedDestination = $pdo->quote($destination);
  $pdo->exec("VACUUM INTO {$quotedDestination}");
  $pdo = null;

  if (!is_file($destination) || filesize($destination) === 0) {
    throw new RuntimeException('Failed to create a consistent SQLite snapshot');
  }
}

function uploadExportArticles(string $snapshot, string $directory): string
{
  if (!is_dir($directory) && !@mkdir($directory, 0777, true) && !is_dir($directory)) {
    throw new RuntimeException("Cannot create SQL export directory: {$directory}");
  }
  $destination = $directory . DIRECTORY_SEPARATOR . 'ARTICLE.sql';
  $temporary = tempnam($directory, 'article-');
  if ($temporary === false) {
    throw new RuntimeException("Cannot create a temporary SQL file in {$directory}");
  }

  try {
    $db = new PDO('sqlite:' . $snapshot, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $columns = $db->query('PRAGMA table_info("ARTICLE")')->fetchAll(PDO::FETCH_COLUMN, 1);
    if ($columns === []) {
      throw new RuntimeException('ARTICLE table is missing from the SQLite snapshot');
    }

    $identifiers = array_map(static fn(string $column): string => '"' . str_replace('"', '""', $column) . '"', $columns);
    $values = array_map(static function (string $column): string {
      // SQLite quote() truncates text at NUL. Preserve such text as a hex literal cast back to TEXT.
      return "CASE WHEN typeof({$column}) = 'text' AND instr({$column}, char(0)) > 0 "
        . "THEN 'CAST(X''' || hex({$column}) || ''' AS TEXT)' ELSE quote({$column}) END";
    }, $identifiers);
    $rows = $db->query('SELECT ' . implode(', ', $values) . ' FROM "ARTICLE" ORDER BY "content_id"');
    $insert = 'INSERT INTO "ARTICLE" (' . implode(', ', $identifiers) . ') VALUES (';

    $file = fopen($temporary, 'wb');
    if ($file === false) {
      throw new RuntimeException("Cannot open temporary SQL file: {$temporary}");
    }
    try {
      uploadWriteSql($file, "BEGIN TRANSACTION;\n");
      while (($row = $rows->fetch(PDO::FETCH_NUM)) !== false) {
        uploadWriteSql($file, $insert . implode(', ', $row) . ");\n");
      }
      uploadWriteSql($file, "COMMIT;\n");
      if (!fflush($file)) {
        throw new RuntimeException("Cannot flush SQL export: {$temporary}");
      }
    } finally {
      fclose($file);
    }

    if (!rename($temporary, $destination)) {
      throw new RuntimeException("Cannot save SQL export: {$destination}");
    }
    return $destination;
  } finally {
    if (is_file($temporary)) {
      @unlink($temporary);
    }
  }
}

function uploadWriteSql($file, string $sql): void
{
  if (fwrite($file, $sql) !== strlen($sql)) {
    throw new RuntimeException('Cannot write SQL export');
  }
}
