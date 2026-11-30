<?php

declare(strict_types=1);

define('UPLOAD_DATABASE_NO_MAIN', true);
require dirname(__DIR__) . '/src/upload_database.php';

$directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'upload-database-test-' . bin2hex(random_bytes(6));
if (!mkdir($directory)) {
  throw new RuntimeException("Cannot create test directory: {$directory}");
}

$source = $directory . DIRECTORY_SEPARATOR . 'source.sqlite3';
$snapshot = $directory . DIRECTORY_SEPARATOR . 'snapshot.sqlite3';
$siteFile = $directory . DIRECTORY_SEPARATOR . "site database's copy.sqlite3";
$exportDirectory = $directory . DIRECTORY_SEPARATOR . 'sql';
$sqlFile = $exportDirectory . DIRECTORY_SEPARATOR . 'ARTICLE.sql';

try {
  $db = new PDO('sqlite:' . $source, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
  $schema = 'CREATE TABLE ARTICLE (content_id TEXT PRIMARY KEY, source_id INTEGER, summary TEXT, llm_tags TEXT)';
  $db->exec($schema);
  $article = ['content_id' => 'verified', 'source_id' => 42, 'summary' => "日本語 'quote'\r\nline\0end", 'llm_tags' => null];
  $insert = $db->prepare('INSERT INTO ARTICLE VALUES (?, ?, ?, ?)');
  $insert->execute(array_values($article));
  $insert = null;
  $db = null;

  uploadCreateSnapshot($source, $snapshot);
  if (uploadExportArticles($snapshot, $exportDirectory) !== $sqlFile) {
    throw new RuntimeException('SQL export did not use the expected path');
  }
  file_put_contents($sqlFile, 'old export');
  uploadExportArticles($snapshot, $exportDirectory);
  $restored = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
  $restored->exec($schema);
  $restored->exec(file_get_contents($sqlFile));
  if ($restored->query('SELECT * FROM ARTICLE')->fetchAll(PDO::FETCH_ASSOC) !== [$article]) {
    throw new RuntimeException('Exported SQL did not restore the original article');
  }
  testDatabaseRecordSync();
  testDatabaseReceiverProcess($siteFile);
  fwrite(STDOUT, "upload_database_test: OK\n");
} finally {
  foreach ([$source, $snapshot, $sqlFile, $siteFile] as $file) {
    if (is_file($file)) {
      unlink($file);
    }
  }
  if (is_dir($exportDirectory)) {
    rmdir($exportDirectory);
  }
  if (is_dir($directory)) {
    rmdir($directory);
  }
}

function testDatabaseRecordSync(): void
{
  $schema = <<<'SQL'
CREATE TABLE SOURCE (
  id INTEGER PRIMARY KEY, source_cn TEXT NOT NULL, source_name TEXT NOT NULL,
  source_type TEXT NOT NULL, url TEXT, cover_art TEXT, UNIQUE(source_type, source_cn)
);
CREATE TABLE ARTICLE (
  content_id TEXT PRIMARY KEY, source_id INTEGER NOT NULL REFERENCES SOURCE(id),
  title TEXT, url TEXT, published_at TEXT, cover_art TEXT, summary TEXT, hashtags TEXT,
  fulltext TEXT, llm_summary TEXT, llm_tags TEXT, llm_hashtags TEXT
);
INSERT INTO SOURCE (id, source_cn, source_name, source_type) VALUES (1, 'feed', 'Original', 'blog');
INSERT INTO ARTICLE (content_id, source_id, title)
  VALUES ('edit', 1, 'Original'), ('change', 1, 'Original'), ('delete', 1, 'Original'), ('race', 1, 'Original');
SQL;
  $local = new PDO('sqlite::memory:');
  $site = new PDO('sqlite::memory:');
  $local->exec($schema);
  $site->exec($schema);
  $site->exec("INSERT INTO ARTICLE (content_id, source_id, title) VALUES ('legacy', 1, 'Site before first sync')");
  $local->exec("INSERT INTO ARTICLE (content_id, source_id, title) VALUES ('legacy', 1, 'Local before first sync')");
  $applyCalls = 0;
  $race = false;
  $request = static function (string $operation, $input) use ($site, &$applyCalls, &$race): array {
    rewind($input);
    if ($operation === 'plan') {
      $plan = databaseSyncPlan($site, json_decode(stream_get_contents($input), true, 512, JSON_THROW_ON_ERROR));
      return json_decode(json_encode($plan, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
    }
    $applyCalls++;
    if ($race) {
      $site->exec("UPDATE ARTICLE SET title = 'Site after plan' WHERE content_id = 'race'");
    }
    return databaseSyncApply($site, $input);
  };

  $sqlLog = uploadSyncStream();
  if (uploadSyncDatabase($local, $request, $sqlLog)['preserved'] !== 1 || $applyCalls !== 0 || ftell($sqlLog) !== 0) {
    throw new RuntimeException('First sync should preserve divergent existing records and not send unchanged records');
  }
  $site->exec("UPDATE ARTICLE SET title = 'Site wins' WHERE content_id = 'edit'");
  $site->exec("DELETE FROM ARTICLE WHERE content_id = 'delete'");
  $site->exec("CREATE TABLE SITE_ONLY (value TEXT); INSERT INTO SITE_ONLY VALUES ('keep')");
  $local->exec("UPDATE SOURCE SET source_name = 'Local source edit' WHERE id = 1");
  $local->exec("INSERT INTO SOURCE (id, source_cn, source_name, source_type) VALUES (2, 'new', 'New source', 'blog')");
  $local->exec("UPDATE ARTICLE SET title = 'Local ''update'''");
  $insert = $local->prepare('INSERT INTO ARTICLE (content_id, source_id, title) VALUES (?, 2, ?)');
  $insert->execute(['42', "日本語\0全文"]);
  $race = true;
  $expected = ['inserted' => 2, 'updated' => 2, 'skipped' => 1, 'preserved' => 3];
  if (uploadSyncDatabase($local, $request, $sqlLog) !== $expected) {
    throw new RuntimeException('Sync did not report the expected inserts, updates and site-side conflicts');
  }
  $titles = $site->query('SELECT content_id, title FROM ARTICLE ORDER BY content_id')->fetchAll(PDO::FETCH_KEY_PAIR);
  if ($titles !== [
    42 => "日本語\0全文", 'change' => "Local 'update'", 'edit' => 'Site wins',
    'legacy' => 'Site before first sync', 'race' => 'Site after plan',
  ] || $site->query('SELECT value FROM SITE_ONLY')->fetchColumn() !== 'keep'
    || $site->query('SELECT source_name FROM SOURCE WHERE id = 1')->fetchColumn() !== 'Local source edit') {
    throw new RuntimeException('Unexpected site data after synchronization');
  }
  rewind($sqlLog);
  $sql = stream_get_contents($sqlLog);
  fclose($sqlLog);
  $replayed = new PDO('sqlite::memory:');
  $replayed->exec($schema);
  $replayed->exec($sql);
  if (substr_count($sql, 'INSERT INTO') !== 4
    || $replayed->query("SELECT title FROM ARTICLE WHERE content_id = '42'")->fetchColumn() !== "日本語\0全文"
    || $replayed->query("SELECT title FROM ARTICLE WHERE content_id = 'change'")->fetchColumn() !== "Local 'update'"
    || $replayed->query("SELECT title FROM ARTICLE WHERE content_id IN ('edit', 'delete', 'race')")->fetchAll(PDO::FETCH_COLUMN) !== array_fill(0, 3, 'Original')
    || $replayed->query("SELECT 1 FROM ARTICLE WHERE content_id = 'legacy'")->fetchColumn() !== false) {
    throw new RuntimeException('The SQL report should reproduce only committed writes, including quote and NUL values');
  }
  $race = false;
  if (uploadSyncDatabase($local, $request)['preserved'] !== 4 || $applyCalls !== 1) {
    throw new RuntimeException('Retry should preserve site edits and avoid resending previously applied rows');
  }
  $input = uploadSyncStream();
  fwrite($input, json_encode(['ARTICLE', null, ['incomplete', 1, 'Incomplete', null, null, null, null, null, null, null, null, null]], JSON_THROW_ON_ERROR) . "\n");
  rewind($input);
  try {
    databaseSyncApply($site, $input);
    throw new RuntimeException('An incomplete payload should fail');
  } catch (RuntimeException $error) {
    if ($error->getMessage() !== 'Incomplete sync request') {
      throw $error;
    }
  } finally {
    fclose($input);
  }
  if ($site->query("SELECT 1 FROM ARTICLE WHERE content_id = 'incomplete'")->fetchColumn() !== false) {
    throw new RuntimeException('An incomplete payload should roll back earlier record writes');
  }
}

function testDatabaseReceiverProcess(string $path): void
{
  $local = new PDO('sqlite::memory:');
  $site = new PDO('sqlite:' . $path);
  foreach (DATABASE_SYNC_COLUMNS as $table => $columns) {
    $definitions = array_map(static fn(string $column): string => "{$column} TEXT", $columns);
    $definitions[0] = $table === 'SOURCE' ? 'id INTEGER PRIMARY KEY' : 'content_id TEXT PRIMARY KEY';
    $schema = "CREATE TABLE {$table} (" . implode(', ', $definitions) . ')';
    $local->exec($schema);
    $site->exec($schema);
  }
  $local->exec("INSERT INTO SOURCE (id, source_cn) VALUES (1, 'example')");
  $receiver = substr(file_get_contents(dirname(__DIR__) . '/src/database_sync.php'), strlen('<?php'))
    . "\n" . 'databaseSyncReceiver($argv);';
  $request = static fn(string $operation, $input): array =>
    uploadSyncProcess([PHP_BINARY, '-r', $receiver, '--', $operation, $path], $input, 10);
  if (uploadSyncDatabase($local, $request)['inserted'] !== 1
    || $site->query('SELECT source_cn FROM SOURCE WHERE id = 1')->fetchColumn() !== 'example'
    || uploadSyncDatabase($local, $request)['inserted'] !== 0) {
    throw new RuntimeException('The CLI receiver should import a record once via standard input');
  }
}
