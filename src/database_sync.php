<?php

declare(strict_types=1);

// This file also runs under the site's PHP CLI via SSH.
const DATABASE_SYNC_COLUMNS = [
  'SOURCE' => ['id', 'source_cn', 'source_name', 'source_type', 'url', 'cover_art'],
  'ARTICLE' => [
    'content_id', 'source_id', 'title', 'url', 'published_at', 'cover_art', 'summary',
    'hashtags', 'fulltext', 'llm_summary', 'llm_tags', 'llm_hashtags',
  ],
];

function databaseSyncOpen(string $path): PDO
{
  if (!is_file($path)) {
    throw new RuntimeException("SQLite database does not exist: {$path}");
  }
  return new PDO('sqlite:' . $path, null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_TIMEOUT => 30,
  ]);
}

function databaseSyncHash(array $row): string
{
  return hash('sha256', json_encode($row, JSON_THROW_ON_ERROR));
}

function databaseSyncManifest(PDO $db): array
{
  $manifest = [];
  foreach (DATABASE_SYNC_COLUMNS as $table => $columns) {
    $hashes = [];
    $rows = $db->query('SELECT ' . implode(', ', $columns) . " FROM {$table}");
    while (($row = $rows->fetch(PDO::FETCH_NUM)) !== false) {
      $hashes[(string)$row[0]] = databaseSyncHash($row);
    }
    $manifest[$table] = (object)$hashes;
  }
  return $manifest;
}

function databaseSyncPlan(PDO $db, array $manifest): array
{
  return databaseSyncTransaction($db, static function () use ($db, $manifest): array {
    $plan = [];
    $preserved = 0;
    foreach (DATABASE_SYNC_COLUMNS as $table => $columns) {
      $plan[$table] = [];
      $site = $db->prepare('SELECT ' . implode(', ', $columns) . " FROM {$table} WHERE {$columns[0]} = ?");
      $baseline = $db->prepare('SELECT row_hash FROM WEB_CONTENT_SYNC_BASELINE WHERE table_name = ? AND record_id = ?');

      foreach ($manifest[$table] as $id => $localHash) {
        $id = (string)$id;
        $site->execute([$id]);
        $row = $site->fetch(PDO::FETCH_NUM);
        $site->closeCursor();
        $siteHash = $row === false ? null : databaseSyncHash($row);
        $baseline->execute([$table, $id]);
        $previous = $baseline->fetch(PDO::FETCH_NUM);
        $baseline->closeCursor();

        if ($previous === false && $siteHash === null) {
          $plan[$table][$id] = null;
        } elseif ($previous === false && $siteHash === $localHash) {
          databaseSyncRemember($db, $table, $id, $siteHash);
        } elseif ($previous === false || $previous[0] === null || $siteHash !== $previous[0]) {
          // Existing differences on the first run have no trustworthy common ancestor.
          // A NULL baseline permanently preserves site ownership, including site deletions.
          if ($previous === false || $previous[0] !== null) {
            databaseSyncRemember($db, $table, $id, null);
          }
          $preserved++;
        } elseif ($siteHash !== $localHash) {
          $plan[$table][$id] = $siteHash;
        }
      }
      $plan[$table] = (object)$plan[$table];
    }
    return ['records' => $plan, 'preserved' => $preserved];
  });
}

function databaseSyncRemember(PDO $db, string $table, string $id, ?string $hash): void
{
  $statement = $db->prepare('INSERT INTO WEB_CONTENT_SYNC_BASELINE (table_name, record_id, row_hash)
    VALUES (?, ?, ?) ON CONFLICT(table_name, record_id) DO UPDATE SET row_hash = excluded.row_hash');
  $statement->execute([$table, $id, $hash]);
}

function databaseSyncUpsertSql(string $table, array $values): string
{
  $columns = DATABASE_SYNC_COLUMNS[$table];
  $key = $columns[0];
  $list = implode(', ', $columns);
  $parameters = implode(', ', $values);
  $assignments = implode(', ', array_map(
    static fn(string $column): string => "{$column} = excluded.{$column}",
    array_slice($columns, 1)
  ));
  return "INSERT INTO {$table} ({$list}) VALUES ({$parameters})\n"
    . "ON CONFLICT({$key}) DO UPDATE SET {$assignments}";
}

function databaseSyncApply(PDO $db, $input): array
{
  return databaseSyncTransaction($db, static function () use ($db, $input): array {
    $inserted = $updated = $skipped = 0;
    $applied = [];
    $recordNumber = 0;
    $lookups = $writes = [];
    $baseline = $db->prepare('SELECT row_hash FROM WEB_CONTENT_SYNC_BASELINE WHERE table_name = ? AND record_id = ?');
    $sourceExists = $db->prepare('SELECT 1 FROM SOURCE WHERE id = ?');
    $sourceConflict = $db->prepare('SELECT 1 FROM SOURCE WHERE source_type = ? AND source_cn = ? AND id <> ?');

    foreach (DATABASE_SYNC_COLUMNS as $table => $columns) {
      $key = $columns[0];
      $list = implode(', ', $columns);
      $lookups[$table] = $db->prepare("SELECT {$list} FROM {$table} WHERE {$key} = ?");
      $writes[$table] = $db->prepare(databaseSyncUpsertSql($table, array_fill(0, count($columns), '?')));
    }

    while (($line = fgets($input)) !== false) {
      $record = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
      if ($record === null && trim($line) === 'null' && fgets($input) === false && feof($input)) {
        return ['inserted' => $inserted, 'updated' => $updated, 'skipped' => $skipped, 'applied' => $applied];
      }
      if (!is_array($record) || count($record) !== 3) {
        throw new RuntimeException('Invalid record in sync request');
      }
      $recordIndex = $recordNumber++;
      [$table, $expected, $row] = $record;
      if (!isset(DATABASE_SYNC_COLUMNS[$table]) || !is_array($row) || count($row) !== count(DATABASE_SYNC_COLUMNS[$table])) {
        throw new RuntimeException('Invalid record in sync request');
      }
      $id = (string)$row[0];
      $hash = databaseSyncHash($row);
      $lookup = $lookups[$table];
      $lookup->execute([$id]);
      $current = $lookup->fetch(PDO::FETCH_NUM);
      $lookup->closeCursor();
      $baseline->execute([$table, $id]);
      $previous = $baseline->fetch(PDO::FETCH_NUM);
      $baseline->closeCursor();

      // Recheck both states after gaining the write lock. Another sync or a site edit may
      // have happened since planning. A duplicate request after a successful commit is harmless.
      $currentHash = $current === false ? null : databaseSyncHash($current);
      $canWrite = $expected === null
        ? $previous === false && $current === false
        : $previous === [$expected] && $currentHash === $expected;
      if (!$canWrite) {
        if (($previous === false && $current !== false)
          || ($previous !== false && $previous[0] !== null && $previous[0] !== $currentHash)) {
          databaseSyncRemember($db, $table, $id, null);
        }
        $skipped++;
        continue;
      }

      // A site-side deletion can leave a new article without a source. Also preserve a
      // site source with the same natural key under a different ID.
      $related = $table === 'ARTICLE' ? $sourceExists : $sourceConflict;
      $related->execute($table === 'ARTICLE' ? [$row[1]] : [$row[3], $row[1], $id]);
      $found = $related->fetchColumn() !== false;
      $related->closeCursor();
      if (($table === 'ARTICLE') !== $found) {
        $skipped++;
        continue;
      }

      $write = $writes[$table];
      foreach ($row as $index => $value) {
        $type = match (true) {
          $value === null => PDO::PARAM_NULL,
          is_int($value) => PDO::PARAM_INT,
          default => PDO::PARAM_STR,
        };
        $write->bindValue($index + 1, $value, $type);
      }
      $write->execute();
      $applied[] = $recordIndex;
      databaseSyncRemember($db, $table, $id, $hash);
      if ($current === false) {
        $inserted++;
      } else {
        $updated++;
      }
    }
    throw new RuntimeException('Incomplete sync request');
  });
}

function databaseSyncTransaction(PDO $db, callable $operation): array
{
  $db->exec('PRAGMA foreign_keys = ON');
  $db->exec('BEGIN IMMEDIATE');
  try {
    $db->exec('CREATE TABLE IF NOT EXISTS WEB_CONTENT_SYNC_BASELINE (
      table_name TEXT NOT NULL, record_id TEXT NOT NULL, row_hash TEXT,
      PRIMARY KEY (table_name, record_id)
    ) WITHOUT ROWID');
    $result = $operation();
    $db->exec('COMMIT');
    return $result;
  } catch (Throwable $error) {
    $db->exec('ROLLBACK');
    throw $error;
  }
}

function databaseSyncReceiver(array $args): void
{
  try {
    $db = databaseSyncOpen($args[2]);
    $result = match ($args[1]) {
      'plan' => databaseSyncPlan($db, json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR)),
      'apply' => databaseSyncReceiveUpdates($db),
      default => throw new RuntimeException('Unknown sync operation'),
    };
    fwrite(STDOUT, json_encode($result, JSON_THROW_ON_ERROR) . "\n");
  } catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
  }
}

function databaseSyncReceiveUpdates(PDO $db): array
{
  // Receive the entire request before holding the site's SQLite write lock.
  $input = tmpfile();
  if ($input === false) {
    throw new RuntimeException('Cannot create a temporary sync stream');
  }
  try {
    if (stream_copy_to_stream(STDIN, $input) === false) {
      throw new RuntimeException('Cannot receive sync records');
    }
    rewind($input);
    return databaseSyncApply($db, $input);
  } finally {
    fclose($input);
  }
}
