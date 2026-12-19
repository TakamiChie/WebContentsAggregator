<?php

declare(strict_types=1);

require __DIR__ . '/../subtool/notion_merge/merge.php';

function checkMerge(bool $condition, string $message): void
{
  if (!$condition) {
    throw new RuntimeException($message);
  }
}

$source = '90000000-0000-4000-8000-000000000000';
$target = '10000000-0000-4000-8000-000000000000';
$duplicate = '20000000-0000-4000-8000-000000000000';
$sameBody = '30000000-0000-4000-8000-000000000000';
$search = static function (string $method, string $path, array $body): array {
  return ['results' => [], 'filter' => $body['filter']];
};
$dateFilter = ['property' => '日付', 'date' => ['equals' => '2026-12-16']];
foreach (['2026/12/16', '2026-12-16'] as $query) {
  checkMerge(mergeSearch($search, $source, $query, '')['filter'] === $dateFilter,
    'Both date formats should use the same Notion date filter');
}
$url = 'https://example.com/2026/12/16';
checkMerge(mergeSearch($search, $source, $url, '')['filter'] === ['property' => 'URL', 'url' => ['equals' => $url]],
  'A URL containing a date should still match the URL property');

$page = static function (string $id, string $title, ?string $url, string $tag) use ($source): array {
  $values = [
    '名前' => notionRichText($title), '日付' => ['start' => '2026-12-12'], 'URL' => $url,
    'タグ' => [['id' => $tag, 'name' => $tag]],
    'コンテンツID' => $url ? notionRichText('episode-id') : [],
    'LLM概要' => [], 'LLMタグ' => [], '自動同期日時' => null,
  ];
  $properties = [];
  foreach (MERGE_FIELDS as $name => $type) {
    $properties[$name] = ['type' => $type, $type => $values[$name]];
  }
  return ['object' => 'page', 'id' => $id, 'last_edited_time' => '2026-12-14',
    'parent' => ['type' => 'data_source_id', 'data_source_id' => $source], 'properties' => $properties];
};
$pages = [
  $target => $page($target, '配信原稿', null, 'manual'),
  $duplicate => $page($duplicate, '自動取り込み', 'https://example.com/episode', 'podcast'),
  $sameBody => $page($sameBody, '他の複製', null, 'manual'),
];
$paragraph = static fn(string $id, string $text): array => [
  'id' => $id, 'type' => 'paragraph', 'paragraph' => ['rich_text' => notionRichText($text), 'color' => 'default'],
  'last_edited_time' => '2026-12-14', 'has_children' => false,
];
$blocks = [
  $target => [$paragraph('original', '手入力の原稿')],
  $duplicate => [$paragraph('text', '文字起こし'), array_replace($paragraph('nested', 'メモ'), ['has_children' => true])],
  'nested' => [$paragraph('child', '子ブロック')],
  $sameBody => [$paragraph('same', '手入力の原稿')],
];
$originalUrl = 'https://prod-files-secure.s3.us-west-2.amazonaws.com/original/episode.mp3?signature=one';
$originalFile = ['type' => 'file', 'file' => ['url' => $originalUrl, 'expiry_time' => '2026-12-16T12:00:00Z']];
$propertyFile = ['name' => 'episode.mp3'] + $originalFile;
$otherFile = ['name' => 'notes.pdf', 'type' => 'external', 'external' => ['url' => 'https://example.com/notes.pdf']];
$pages[$target]['properties']['配信資料'] = ['type' => 'files', 'files' => [$otherFile]];
$pages[$duplicate]['properties']['配信資料'] = ['type' => 'files', 'files' => [$propertyFile]];
$pages[$sameBody]['properties']['配信資料'] = ['type' => 'files', 'files' => [$otherFile]];
$blocks[$duplicate][] = ['id' => 'audio', 'type' => 'audio', 'audio' => $originalFile + ['caption' => notionRichText('元音声')],
  'last_edited_time' => '2026-12-14', 'has_children' => false];
$initialPages = $pages;
$initialBlocks = $blocks;
$downloads = [mergeAttachmentKey($originalUrl) => 'fake audio data'];
$uploaded = [];
$download = static function (string $url, callable $write) use (&$downloads): void {
  $bytes = $downloads[mergeAttachmentKey($url)];
  checkMerge($write($bytes) === strlen($bytes), 'Download should consume all bytes');
};
$attach = static function (array $file) use (&$uploaded): array {
  if (($file['type'] ?? null) !== 'file_upload') {
    return $file;
  }
  $id = $file['file_upload']['id'];
  unset($file['file_upload']);
  return array_replace($file, ['type' => 'file', 'file' => ['url' => $uploaded[$id]['url'] . '?signature=read']]);
};
$appendCount = 0;
$interrupt = true;
$mutations = [];
$request = static function (string $method, string $path, ?array $body) use (
  &$pages, &$blocks, &$appendCount, &$interrupt, &$mutations, &$uploaded, &$downloads, $attach
): array {
  if ($path === '/v1/file_uploads') {
    $id = sprintf('80000000-0000-4000-8000-%012d', count($uploaded) + 1);
    $uploaded[$id] = ['url' => "https://prod-files-secure.s3.us-west-2.amazonaws.com/{$id}/" . $body['filename']];
    checkMerge($body['mode'] === 'single_part', 'Small files should use single-part upload');
    return ['id' => $id, 'content_type' => 'audio/mpeg'];
  }
  if (str_starts_with($path, '/v1/file_uploads/') && str_ends_with($path, '/send')) {
    $id = basename(dirname($path));
    checkMerge($body['file'] instanceof CURLStringFile && $body['file']->mime === 'audio/mpeg', 'Upload should send a multipart audio file');
    $downloads[$uploaded[$id]['url']] = $body['file']->data;
    return ['id' => $id, 'status' => 'uploaded'];
  }
  if (preg_match('~^/v1/blocks/([^/]+)/children~', $path, $matches)) {
    $id = $matches[1];
    if ($method === 'GET') {
      return ['results' => $blocks[$id] ?? []];
    }
    $results = [];
    foreach ($body['children'] as $child) {
      $child[$child['type']] = $attach((array)$child[$child['type']]);
      $childId = 'copied-' . ++$appendCount;
      $results[] = $child + ['id' => $childId, 'last_edited_time' => '2026-12-16', 'has_children' => false];
    }
    $blocks[$id] = array_merge($blocks[$id] ?? [], $results);
    foreach ($blocks as &$siblings) {
      foreach ($siblings as &$sibling) {
        if ($sibling['id'] === $id) {
          $sibling['has_children'] = true;
        }
      }
      unset($sibling);
    }
    unset($siblings);
    $mutations[] = ['append', $id];
    if ($interrupt && $appendCount > 1) {
      $interrupt = false;
      throw new RuntimeException('simulated timeout after successful append');
    }
    return ['results' => $results];
  }
  $id = basename($path);
  if ($method === 'PATCH') {
    if (isset($body['properties'])) {
      $mutations[] = ['update', $id];
      foreach ($body['properties'] as $name => $value) {
        if (isset($value['files'])) {
          $value['files'] = array_map($attach, $value['files']);
        }
        $pages[$id]['properties'][$name] = array_replace($pages[$id]['properties'][$name], $value);
      }
    }
    if (isset($body['in_trash'])) {
      $mutations[] = ['trash', $id];
      $pages[$id]['in_trash'] = $body['in_trash'];
    }
  }
  return $pages[$id];
};
$choices = ['名前' => $target];
$automatic = mergePlan($pages, 'auto', [], $request);
checkMerge($automatic['target'] === $duplicate && $automatic['preferredAttachmentCount'] === 1,
  'The page with a hosted attachment should outrank an earlier page with only an external link');
$pages[$duplicate]['properties']['配信資料']['files'] = [];
checkMerge(mergePlan($pages, 'auto', [], $request)['target'] === $duplicate, 'A hosted body attachment should be sufficient');
array_pop($blocks[$duplicate]);
checkMerge(mergePlan($pages, 'auto', [], $request)['target'] === $target, 'Without hosted attachments, select the first page');
$pages = $initialPages;
checkMerge(mergePlan($pages, 'auto', [], $request)['target'] === $duplicate, 'A hosted file property should be sufficient');
$blocks = $initialBlocks;
$plan = mergePlan($pages, $target, $choices, $request);
checkMerge($plan['target'] === $target, 'An explicit target selection should override the attachment preference');
checkMerge($plan['properties']['URL']['chosen'] === $duplicate, 'Missing URL should be filled from the duplicate');
checkMerge(count($plan['properties']['タグ']['value']) === 2, 'Tags should be unioned');
checkMerge(array_keys($plan['copies']) === [$duplicate], 'Identical body should be skipped');
checkMerge(count($plan['properties']['配信資料']['value']) === 2, 'Preview should list both file-property attachments');
checkMerge($plan['warnings'] === [] && $mutations === [] && $uploaded === [], 'Hosted attachments should be previewable without any uploads');
$blocks[$duplicate][2]['audio']['file']['url'] = mergeAttachmentKey($originalUrl) . '?signature=renewed';
$blocks[$duplicate][2]['audio']['file']['expiry_time'] = '2026-12-16T13:00:00Z';
checkMerge(mergePlan($pages, $target, $choices, $request)['version'] === $plan['version'], 'Refreshing the signed URL must not invalidate the preview');
$originalBlock = $blocks[$target][0];
$blocks[$target][0]['paragraph']['rich_text'] = notionRichText('編集済み');
checkMerge(mergePlan($pages, $target, $choices, $request)['version'] !== $plan['version'], 'Even an edit in the same minute invalidates the preview');
$blocks[$target][0] = $originalBlock;
try {
  mergeApply($pages, $plan, $source, $request, static function (): void {}, new MergeAttachments($request, $download));
  throw new LogicException('Expected simulated timeout');
} catch (RuntimeException $error) {
  checkMerge($error->getMessage() === 'simulated timeout after successful append', 'Unexpected failure');
}
checkMerge(empty($pages[$duplicate]['in_trash']) && empty($pages[$sameBody]['in_trash']), 'A failed copy must leave originals active');
checkMerge(count($blocks[$target]) === 2, 'The initial source section should exist');
$retry = mergePlan($pages, $target, $choices, $request);
checkMerge(array_keys($retry['copies']) === [$duplicate], 'Partial copy should not make an identical source eligible');
$firstUpload = array_values($uploaded)[0]['url'];
$downloads[$firstUpload] = 'different bytes';
try {
  mergeApply($pages, $retry, $source, $request, static function (): void {}, new MergeAttachments($request, $download));
  throw new LogicException('Expected a failed attachment verification');
} catch (RuntimeException $error) {
  checkMerge(str_contains($error->getMessage(), '元ページと異なります'), 'The app should reject a copied attachment with different bytes');
}
checkMerge(empty($pages[$duplicate]['in_trash']), 'An attachment mismatch must leave originals active');
$downloads[$firstUpload] = 'fake audio data';
$trashed = [];
mergeApply($pages, $retry, $source, $request, static function (string $id) use (&$trashed): void {
  $trashed[] = $id;
}, new MergeAttachments($request, $download));
checkMerge(count($blocks[$target]) === 2 && $appendCount === 5, 'Retry must resume without duplicate blocks');
checkMerge($trashed === [$duplicate, $sameBody], 'Both duplicates should be sent to trash');
checkMerge(array_slice(array_column($mutations, 0), -3) === ['update', 'trash', 'trash'], 'Verify the destination before trashing');
checkMerge(mergeDisplay($pages[$target], 'URL') === 'https://example.com/episode', 'The preserved page should receive the URL');
checkMerge(mergeDisplay($pages[$target], '配信資料') === "notes.pdf\nepisode.mp3", 'The preserved page should receive both file-property attachments');
checkMerge(count($uploaded) === 2, 'The retry should reuse the body attachment already copied by Notion');

$blocks[$duplicate][] = ['id' => 'child-page', 'type' => 'child_page', 'child_page' => ['title' => '添付資料'],
  'last_edited_time' => '2026-12-14'];
$plan = mergePlan($pages, $target, $choices, $request);
checkMerge(isset($plan['warnings'][$duplicate]), 'Unsupported blocks must block confirmation');

$pages = $initialPages;
$blocks = $initialBlocks;
$pages[$target]['properties']['配信資料']['files'] = [];
$pages[$sameBody]['properties']['配信資料']['files'] = [];
$pages[$duplicate]['properties']['配信資料']['files'][] = $propertyFile;
$automatic = mergePlan($pages, 'auto', [], $request);
checkMerge($automatic['target'] === $duplicate && !$automatic['properties']['配信資料']['changed'],
  'Keep the file property exactly as it is when only the chosen page has files');
$beforeUploads = count($uploaded);
$noDownload = static function (): never {
  throw new LogicException('The chosen page already hosts the only attachments');
};
mergeApply($pages, $automatic, $source, $request, static function (string $id): void {},
  new MergeAttachments($request, $noDownload));
checkMerge(count($uploaded) === $beforeUploads, 'Automatically preserving the attached page should make no uploads');
checkMerge(empty($pages[$duplicate]['in_trash']) && $pages[$target]['in_trash'] && $pages[$sameBody]['in_trash'],
  'Keep the attached page active and trash only the other pages');
checkMerge($blocks[$duplicate][2] === $initialBlocks[$duplicate][2], 'The original hosted body attachment should retain its block');
checkMerge($pages[$duplicate]['properties']['配信資料']['files'] === [$propertyFile, $propertyFile],
  'Preserve the existing file references when no files are added');

$largeCalls = [];
$largeId = '80000000-0000-4000-8000-000000000010';
$largeRequest = static function (string $method, string $path, ?array $body) use ($largeId, &$largeCalls): array {
  if ($path === '/v1/file_uploads') {
    $largeCalls[] = $body;
    return ['id' => $largeId, 'content_type' => 'audio/mpeg'];
  }
  if (str_ends_with($path, '/send')) {
    $largeCalls[] = [(int)$body['part_number'], strlen($body['file']->data)];
    return ['id' => $largeId, 'status' => 'pending'];
  }
  $largeCalls[] = $path;
  return ['id' => $largeId, 'status' => 'uploaded'];
};
$mebibyte = 1024 * 1024;
$largeDownload = static function (string $url, callable $write) use ($mebibyte): void {
  $bytes = str_repeat('a', $mebibyte);
  for ($i = 0; $i < 21; $i++) {
    checkMerge($write($bytes) === $mebibyte, 'The upload should stage the entire file');
  }
};
$largeFile = (new MergeAttachments($largeRequest, $largeDownload))->upload($originalFile + ['name' => '音声']);
checkMerge($largeFile['file_upload']['id'] === $largeId, 'A completed multi-part upload should be attachable');
checkMerge($largeFile['name'] === '音声', 'A custom display name should be preserved separately from the upload filename');
checkMerge($largeCalls === [
  ['mode' => 'multi_part', 'filename' => 'episode.mp3', 'number_of_parts' => 3],
  [1, 10 * $mebibyte], [2, 10 * $mebibyte], [3, $mebibyte], "/v1/file_uploads/{$largeId}/complete",
], 'Large files should be sent in numbered parts and completed before use');

fwrite(STDOUT, "notion_merge_test: OK\n");
