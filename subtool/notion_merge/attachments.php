<?php

declare(strict_types=1);

function mergeAttachmentName(array $file): string
{
  if (is_string($file['name'] ?? null) && trim($file['name']) !== '') {
    return $file['name'];
  }
  $url = $file[$file['type'] ?? '']['url'] ?? '';
  $path = parse_url($url, PHP_URL_PATH);
  return (is_string($path) ? rawurldecode(basename($path)) : '') ?: '添付ファイル';
}

function mergeAttachmentKey(string $url): string
{
  return explode('?', $url, 2)[0];
}

function mergeAttachment(array $file): array
{
  $type = $file['type'] ?? '';
  $data = match ($type) {
    'file', 'external' => ['url' => $file[$type]['url'] ?? ''],
    'file_upload' => ['id' => $file[$type]['id'] ?? ''],
    default => throw new RuntimeException('対応していない添付ファイル形式です。'),
  };
  if (in_array('', $data, true)) {
    throw new RuntimeException('添付ファイルの参照を取得できませんでした。');
  }
  return ['type' => $type, $type => $data];
}

function mergeDownloadAttachment(string $url, callable $receive): void
{
  $parts = parse_url($url);
  $host = strtolower($parts['host'] ?? '');
  $path = $parts['path'] ?? '';
  $notionBucket = '(?:secure\.notion-static\.com|prod-files-secure)';
  $storage = 's3(?:[.-][a-z0-9-]+)?\.amazonaws\.com';
  $knownHost = preg_match("~^{$notionBucket}\.{$storage}$~D", $host)
    || (preg_match("~^{$storage}$~D", $host) && preg_match("~^/{$notionBucket}/~", $path))
    || preg_match('~^(?:[a-z0-9-]+\.)*(?:notionusercontent\.com|notion-static\.com)$~D', $host)
    || $host === 'file.notion.so';
  if (($parts['scheme'] ?? null) !== 'https' || isset($parts['user']) || isset($parts['pass'])
      || ($parts['port'] ?? 443) !== 443 || !$knownHost) {
    throw new RuntimeException('認識できないNotion添付の保存先です。');
  }

  $curl = curl_init($url);
  if ($curl === false) {
    throw new RuntimeException('添付ファイルのダウンロードを開始できませんでした。');
  }
  curl_setopt_array($curl, [
    CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
    CURLOPT_FOLLOWLOCATION => false,
    CURLOPT_CONNECTTIMEOUT => 10,
    CURLOPT_LOW_SPEED_LIMIT => 1024,
    CURLOPT_LOW_SPEED_TIME => 60,
    CURLOPT_WRITEFUNCTION => static fn($handle, string $bytes): int => $receive($bytes),
  ]);
  try {
    $success = curl_exec($curl);
    $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    if ($success === false || $status !== 200) {
      throw new RuntimeException($status > 0
        ? "Notion添付ファイルを読み込めませんでした（HTTP {$status}）。"
        : 'Notion添付ファイルを読み込めませんでした。');
    }
  } finally {
    curl_close($curl);
  }
}

final class MergeAttachments
{
  private const PART_SIZE = 10 * 1024 * 1024;
  private const SINGLE_LIMIT = 20 * 1024 * 1024;
  private array $digests = [];
  private array $uploads = [];
  private Closure $download;

  public function __construct(private Closure $request, ?Closure $download = null)
  {
    $this->download = $download ?? mergeDownloadAttachment(...);
  }

  public function identity(array $file): array
  {
    if ($file['type'] !== 'file') {
      return $file;
    }
    $url = $file['file']['url'];
    $key = mergeAttachmentKey($url);
    if (!isset($this->digests[$key])) {
      $hash = hash_init('sha256');
      ($this->download)($url, static function (string $bytes) use ($hash): int {
        hash_update($hash, $bytes);
        return strlen($bytes);
      });
      $this->digests[$key] = hash_final($hash);
    }
    $file['file'] = ['sha256' => $this->digests[$key]];
    return $file;
  }

  public function upload(array $file): array
  {
    if ($file['type'] !== 'file') {
      return $file;
    }
    $url = $file['file']['url'];
    $key = mergeAttachmentKey($url);
    $storageName = mergeAttachmentName(['type' => 'file', 'file' => $file['file']]);
    $filename = pathinfo($storageName, PATHINFO_EXTENSION) === '' ? mergeAttachmentName($file) : $storageName;
    $cacheKey = $key . "\n" . $filename;
    if (!isset($this->uploads[$cacheKey])) {
      $stream = tmpfile();
      if ($stream === false) {
        throw new RuntimeException('添付ファイル用の一時ファイルを作成できませんでした。');
      }
      try {
        $hash = hash_init('sha256');
        ($this->download)($url, static function (string $bytes) use ($stream, $hash): int {
          hash_update($hash, $bytes);
          return (int)fwrite($stream, $bytes);
        });
        $this->digests[$key] = hash_final($hash);
        $size = ftell($stream);
        if ($size === false || !rewind($stream)) {
          throw new RuntimeException('添付ファイルの一時ファイルを読み込めませんでした。');
        }
        $this->uploads[$cacheKey] = $this->send($stream, $size, $filename);
      } finally {
        fclose($stream);
      }
    }
    unset($file['file']);
    return array_replace($file, ['type' => 'file_upload', 'file_upload' => ['id' => $this->uploads[$cacheKey]]]);
  }

  private function send($stream, int $size, string $filename): string
  {
    $multiple = $size > self::SINGLE_LIMIT;
    $partSize = $multiple ? self::PART_SIZE : max(1, $size);
    $count = max(1, (int)ceil($size / $partSize));
    $payload = ['mode' => $multiple ? 'multi_part' : 'single_part', 'filename' => $filename];
    if ($multiple) {
      $payload['number_of_parts'] = $count;
    }
    $upload = ($this->request)('POST', '/v1/file_uploads', $payload);
    $id = mergeId($upload['id'] ?? '');
    $mime = $upload['content_type'] ?? 'application/octet-stream';
    for ($part = 1, $remaining = $size; $part <= $count; $part++, $remaining -= $partSize) {
      $length = min($partSize, $remaining);
      $bytes = $length === 0 ? '' : stream_get_contents($stream, $length);
      if ($bytes === false || strlen($bytes) !== $length) {
        throw new RuntimeException('添付ファイルの読み込みが途中で失敗しました。');
      }
      $form = ['file' => new CURLStringFile($bytes, $filename, $mime)];
      if ($multiple) {
        $form['part_number'] = (string)$part;
      }
      $upload = ($this->request)('POST', "/v1/file_uploads/{$id}/send", $form);
    }
    if ($multiple) {
      $upload = ($this->request)('POST', "/v1/file_uploads/{$id}/complete", null);
    }
    if (($upload['status'] ?? null) !== 'uploaded') {
      throw new RuntimeException('Notionで添付ファイルのアップロード完了を確認できませんでした。');
    }
    return $id;
  }
}
