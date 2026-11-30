<?php

declare(strict_types=1);

require_once __DIR__ . '/upload_common.php';
require_once __DIR__ . '/database_sync.php';

if (!defined('UPLOAD_DATABASE_NO_MAIN')) {
  main();
}

function main(): void
{
  try {
    DiscordProgress::start(__FILE__, 'SQLite のエクスポート・同期を開始');
    $settings = uploadReadSettings(aggregatorSettingsPath());
    $database = uploadResolvePath(uploadRequiredString($settings, 'OUTPUT_PATH'));
    $exportDirectory = uploadResolvePath(uploadRequiredString($settings, 'SQL_EXPORT_DIR'));
    $uploadSettings = uploadRequiredObject($settings, 'DATABASE_UPLOAD');
    $request = uploadSyncSsh($uploadSettings);

    if (!is_file($database) || !is_readable($database)) {
      throw new RuntimeException("SQLite database is not readable: {$database}");
    }
    if (!extension_loaded('pdo_sqlite')) {
      throw new RuntimeException('Required PHP extension is unavailable: pdo_sqlite');
    }

    $lock = fopen($database . '.record_sync.lock', 'c');
    if ($lock === false || !flock($lock, LOCK_EX)) {
      throw new RuntimeException('Cannot lock the local database sync');
    }
    $snapshot = $sqlLog = null;
    try {
      $snapshot = tempnam(sys_get_temp_dir(), 'web-contents-db-');
      if ($snapshot === false) {
        throw new RuntimeException('Cannot create a temporary database file');
      }
      // VACUUM INTO requires the destination not to exist.
      if (!unlink($snapshot)) {
        throw new RuntimeException("Cannot prepare the temporary database file: {$snapshot}");
      }
      uploadCreateSnapshot($database, $snapshot);
      DiscordProgress::send('📦', 'SQLite スナップショット作成完了');
      $sqlFile = uploadExportArticles($snapshot, $exportDirectory);
      fwrite(STDOUT, "Exported ARTICLE SQL to {$sqlFile}\n");
      DiscordProgress::send('📄', '記事テーブルのSQL出力完了', DiscordProgress::label(basename($sqlFile)));
      DiscordProgress::send('📤', 'サイトのSQLiteレコードを照合中');
      $sqlLog = uploadSyncStream();
      $result = uploadSyncDatabase(databaseSyncOpen($snapshot), $request, $sqlLog);
      $summary = "追加 {$result['inserted']} 件・更新 {$result['updated']} 件・サイト優先 {$result['preserved']} 件・競合等で保留 {$result['skipped']} 件";
      DiscordProgress::configure(__FILE__);
      uploadReportSyncSql($summary, $sqlLog);
    } finally {
      if (is_string($snapshot) && is_file($snapshot)) {
        @unlink($snapshot);
      }
      if (is_resource($sqlLog)) {
        fclose($sqlLog);
      }
      fclose($lock);
    }
  } catch (Throwable $error) {
    DiscordProgress::send('❌', 'SQLite のエクスポート・同期が失敗');
    fwrite(STDERR, "Database sync failed: {$error->getMessage()}\n");
    exit(1);
  }
}

function uploadReportSyncSql(string $summary, $sqlLog): void
{
  fwrite(STDOUT, "{$summary}\n");
  if (ftell($sqlLog) === 0) {
    $message = '実行したレコード更新SQLはありません。';
    fwrite(STDOUT, "{$message}\n");
    DiscordProgress::send('✅', 'SQLite レコードの同期完了', "{$summary}\n{$message}");
    return;
  }

  rewind($sqlLog);
  if (stream_copy_to_stream($sqlLog, STDOUT) === false) {
    throw new RuntimeException('Cannot write the committed SQL to standard output');
  }
  DiscordProgress::sendAttachment('✅', 'SQLite レコードの同期完了', $summary, 'sqlite-sync.sql', $sqlLog);
}

function uploadWriteAppliedSql(PDO $db, $input, array $applied, $output): void
{
  rewind($input);
  $index = 0;
  foreach ($applied as $number) {
    do {
      $line = fgets($input);
      if ($line === false) {
        throw new RuntimeException('Cannot read applied SQL from the sync request');
      }
    } while ($index++ < $number);

    [$table, , $row] = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
    $values = array_map(static function ($value) use ($db): string {
      if ($value === null || is_int($value)) {
        return $value === null ? 'NULL' : (string)$value;
      }
      // SQLite quote() truncates text at NUL.
      return str_contains($value, "\0") ? "CAST(X'" . bin2hex($value) . "' AS TEXT)" : $db->quote($value);
    }, $row);
    uploadWriteSql($output, databaseSyncUpsertSql($table, $values) . ";\n");
  }
}

function uploadSyncDatabase(PDO $db, callable $request, $sqlLog = null): array
{
  $manifest = databaseSyncManifest($db);
  $input = uploadSyncStream();
  try {
    uploadWriteSql($input, json_encode($manifest, JSON_THROW_ON_ERROR));
    $plan = $request('plan', $input);
  } finally {
    fclose($input);
  }

  if (!is_int($plan['preserved'] ?? null) || !is_array($plan['records'] ?? null)) {
    throw new RuntimeException('Invalid record sync plan from the site');
  }

  $input = uploadSyncStream();
  try {
    $count = 0;
    foreach (DATABASE_SYNC_COLUMNS as $table => $columns) {
      if (!is_array($plan['records'][$table] ?? null)) {
        throw new RuntimeException('Invalid record sync plan from the site');
      }
      $lookup = $db->prepare('SELECT ' . implode(', ', $columns) . " FROM {$table} WHERE {$columns[0]} = ?");
      foreach ($plan['records'][$table] as $id => $expected) {
        if (!property_exists($manifest[$table], (string)$id) || ($expected !== null && !is_string($expected))) {
          throw new RuntimeException('Invalid record requested by the site');
        }
        $lookup->execute([$id]);
        $row = $lookup->fetch(PDO::FETCH_NUM);
        $lookup->closeCursor();
        uploadWriteSql($input, json_encode([$table, $expected, $row], JSON_THROW_ON_ERROR) . "\n");
        $count++;
      }
    }
    if ($count === 0) {
      return ['inserted' => 0, 'updated' => 0, 'skipped' => 0, 'preserved' => $plan['preserved']];
    }
    uploadWriteSql($input, "null\n");
    $result = $request('apply', $input);
    $applied = $result['applied'] ?? null;
    if (!is_int($result['inserted'] ?? null) || !is_int($result['updated'] ?? null)
      || !is_int($result['skipped'] ?? null) || !is_array($applied)
      || count($applied) !== $result['inserted'] + $result['updated']
      || count($applied) + $result['skipped'] !== $count) {
      throw new RuntimeException('Invalid record sync result from the site');
    }
    $previous = -1;
    foreach ($applied as $number) {
      if (!is_int($number) || $number <= $previous || $number >= $count) {
        throw new RuntimeException('Invalid applied record index from the site');
      }
      $previous = $number;
    }
    if ($sqlLog !== null) {
      uploadWriteAppliedSql($db, $input, $applied, $sqlLog);
    }
    unset($result['applied']);
    return $result + ['preserved' => $plan['preserved']];
  } finally {
    fclose($input);
  }
}

function uploadSyncSsh(array $settings): callable
{
  $url = uploadRequiredString($settings, 'URL', 'DATABASE_UPLOAD.URL');
  $address = parse_url($url);
  if ($address === false || strtolower($address['scheme'] ?? '') !== 'sftp'
    || empty($address['host']) || !str_starts_with($address['path'] ?? '', '/')) {
    throw new RuntimeException('DATABASE_UPLOAD.URL must be an SFTP URL with an absolute SQLite path');
  }
  $path = rawurldecode($address['path']);
  if (str_contains($path, "\0")) {
    throw new RuntimeException('Invalid SQLite path in DATABASE_UPLOAD.URL');
  }
  $host = trim($address['host'], '[]');
  $user = uploadOptionalString($settings, 'USERNAME') ?? rawurldecode($address['user'] ?? '');
  $timeout = uploadPositiveInteger($settings, 'TIMEOUT', 300, 'DATABASE_UPLOAD.TIMEOUT');
  $php = uploadOptionalString($settings, 'REMOTE_PHP') ?? 'php';
  $key = uploadOptionalString($settings, 'PRIVATE_KEY');

  $argv = [
    'ssh', '-T', '-o', 'BatchMode=yes', '-o', 'StrictHostKeyChecking=yes',
    '-o', 'ConnectTimeout=30', '-p', (string)($address['port'] ?? 22),
  ];
  if ($user !== '') {
    array_push($argv, '-l', $user);
  }
  if ($key !== null) {
    array_push($argv, '-i', uploadResolvePath($key));
  }
  array_push($argv, '--', $host);

  $receiver = file_get_contents(__DIR__ . '/database_sync.php');
  if ($receiver === false) {
    throw new RuntimeException('Cannot read the site sync receiver');
  }
  $phpCode = substr($receiver, strlen('<?php')) . "\n" . 'databaseSyncReceiver($argv);';

  return static function (string $operation, $input) use ($argv, $php, $phpCode, $path, $timeout): array {
    // SSH passes the final argument to the remote login shell.
    $command = implode(' ', array_map(
      static fn(string $arg): string => "'" . str_replace("'", "'\\''", $arg) . "'",
      [$php, '-r', $phpCode, '--', $operation, $path]
    ));
    return uploadSyncProcess([...$argv, $command], $input, $timeout);
  };
}

function uploadSyncProcess(array $command, $input, int $timeout): array
{
  $output = uploadSyncStream();
  $errors = null;
  try {
    $errors = uploadSyncStream();
    rewind($input);
    $process = proc_open($command, [$input, $output, $errors], $pipes, null, null, ['bypass_shell' => true]);
    if (!is_resource($process)) {
      throw new RuntimeException('Cannot start SSH for record sync');
    }
    $deadline = microtime(true) + $timeout;
    try {
      while (($status = proc_get_status($process))['running']) {
        if (microtime(true) >= $deadline) {
          proc_terminate($process, 9);
          throw new RuntimeException('SSH record sync timed out');
        }
        usleep(100000);
      }
    } finally {
      proc_close($process);
    }
    if ($status['exitcode'] !== 0) {
      rewind($errors);
      throw new RuntimeException('SSH record sync failed: ' . trim(stream_get_contents($errors)));
    }
    rewind($output);
    $response = json_decode(stream_get_contents($output), true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($response)) {
      throw new RuntimeException('Invalid record sync response from the site');
    }
    return $response;
  } finally {
    fclose($output);
    if ($errors !== null) {
      fclose($errors);
    }
  }
}

function uploadSyncStream()
{
  $stream = tmpfile();
  if ($stream === false) {
    throw new RuntimeException('Cannot create a temporary record sync stream');
  }
  return $stream;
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
