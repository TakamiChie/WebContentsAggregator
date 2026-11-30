<?php

declare(strict_types=1);

require_once __DIR__ . '/upload_common.php';

try {
  $arguments = array_slice($argv, 1);
  $dryRun = $arguments === ['--dry-run'];
  if ($arguments !== [] && !$dryRun) {
    throw new InvalidArgumentException('Usage: php src/upload_recent.php [--dry-run]');
  }
  if (!$dryRun) {
    DiscordProgress::configure(__FILE__);
  }
  uploadRecent($dryRun);
} catch (Throwable $error) {
  DiscordProgress::send('❌', 'recent フォルダのアップロードが失敗');
  fwrite(STDERR, "Recent upload failed: {$error->getMessage()}\n");
  exit(1);
}

function uploadRecent(bool $dryRun): void
{
  $settingsPath = aggregatorSettingsPath();
  $settings = uploadReadSettings($settingsPath);
  $localPath = dirname(__DIR__) . '/setting.json';
  $localSettings = $settingsPath !== $localPath && is_file($localPath)
    ? uploadReadSettings($localPath)
    : [];

  $recent = uploadRequiredObject($localSettings + $settings, 'RECENT_UPLOAD');
  $remoteDirectory = rtrim(uploadRequiredString($recent, 'REMOTE_DIR', 'RECENT_UPLOAD.REMOTE_DIR'), '/');
  if (!str_starts_with($remoteDirectory, '/')) {
    throw new RuntimeException('RECENT_UPLOAD.REMOTE_DIR must be an absolute SFTP directory path');
  }
  $activity = uploadRequiredObject($localSettings + $settings, 'DAILY_ACTIVITY');
  $markdown = uploadResolvePath(uploadRequiredString($activity, 'MARKDOWN_PATH', 'DAILY_ACTIVITY.MARKDOWN_PATH'));
  $directory = realpath(dirname($markdown));
  if ($directory === false || !is_dir($directory)) {
    throw new RuntimeException('Cannot find the directory containing DAILY_ACTIVITY.MARKDOWN_PATH');
  }

  $connection = uploadRequiredObject($settings, 'DATABASE_UPLOAD');
  $databaseUrl = uploadRequiredString($connection, 'URL', 'DATABASE_UPLOAD.URL');
  if (!preg_match('~\Asftp://[^/?#]+~i', $databaseUrl, $match) || !parse_url($databaseUrl, PHP_URL_HOST)) {
    throw new RuntimeException('DATABASE_UPLOAD.URL must be an SFTP URL for recent uploads');
  }

  $destination = $match[0] . uploadRecentEncodePath($remoteDirectory);
  $files = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)
  );
  if (!$dryRun) {
    if (!extension_loaded('curl') || !in_array('sftp', curl_version()['protocols'], true)) {
      throw new RuntimeException('PHP cURL with SFTP support is required');
    }
    DiscordProgress::send('▶️', 'recent フォルダのアップロードを開始');
  }

  $count = 0;
  foreach ($files as $file) {
    if ($file->isLink() || !$file->isFile()) {
      continue;
    }
    $path = $file->getPathname();
    $relativePath = $files->getSubIterator()->getSubPathname();
    if (DIRECTORY_SEPARATOR === '\\') {
      $relativePath = str_replace('\\', '/', $relativePath);
    }
    $url = $destination . '/' . uploadRecentEncodePath($relativePath);
    if (!$dryRun) {
      try {
        uploadFile($path, $url, $connection, true);
      } catch (Throwable $error) {
        throw new RuntimeException("{$relativePath}: {$error->getMessage()}", 0, $error);
      }
    }
    $verb = $dryRun ? 'Would upload' : 'Uploaded';
    fwrite(STDOUT, "{$verb} {$relativePath} to " . uploadSafeUrl($url) . "\n");
    $count++;
  }

  fwrite(STDOUT, "Recent upload files: {$count}\n");
  if (!$dryRun) {
    DiscordProgress::send('✅', 'recent フォルダのアップロード完了', "{$count} ファイル");
  }
}

function uploadRecentEncodePath(string $path): string
{
  return implode('/', array_map('rawurlencode', explode('/', $path)));
}
