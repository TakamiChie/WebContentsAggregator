<?php

declare(strict_types=1);

define('UPLOAD_NOTION_NO_MAIN', true);
require_once __DIR__ . '/../../src/upload_notion.php';
require_once __DIR__ . '/attachments.php';

const MERGE_FIELDS = [
  '名前' => 'title', '日付' => 'date', 'URL' => 'url', 'タグ' => 'multi_select',
  'コンテンツID' => 'rich_text', 'LLM概要' => 'rich_text', 'LLMタグ' => 'rich_text',
  '自動同期日時' => 'date',
];
const MERGE_MEDIA_BLOCKS = ['image', 'video', 'audio', 'file', 'pdf'];

function mergeId(string $input): string
{
  $path = parse_url(trim($input), PHP_URL_PATH);
  if (!is_string($path) || !preg_match('/([a-f0-9]{8})-?([a-f0-9]{4})-?([a-f0-9]{4})-?([a-f0-9]{4})-?([a-f0-9]{12})\/?$/iD', $path, $parts)) {
    throw new InvalidArgumentException('NotionページのURLまたはページIDを入力してください。');
  }
  return strtolower(implode('-', array_slice($parts, 1)));
}

function mergeSearch(callable $request, string $source, string $query, string $cursor): array
{
  $body = ['page_size' => 25, 'sorts' => [['property' => '日付', 'direction' => 'descending']]];
  if ($query !== '') {
    $conditions = match (true) {
      preg_match('~^\d{4}([-/])\d{2}\1\d{2}$~D', $query) === 1 =>
        [['property' => '日付', 'date' => ['equals' => str_replace('/', '-', $query)]]],
      filter_var($query, FILTER_VALIDATE_URL) !== false =>
        [['property' => 'URL', 'url' => ['equals' => $query]]],
      default => [
        ['property' => '名前', 'title' => ['contains' => $query]],
        ['property' => 'コンテンツID', 'rich_text' => ['equals' => $query]],
      ],
    };
    $body['filter'] = count($conditions) === 1 ? $conditions[0] : ['or' => $conditions];
  }
  if ($cursor !== '') {
    $body['start_cursor'] = $cursor;
  }
  $result = $request('POST', '/v1/data_sources/' . rawurlencode($source) . '/query', $body);
  if (!is_array($result['results'] ?? null)) {
    throw new RuntimeException('Notionから検索結果を取得できませんでした。');
  }
  return $result;
}

function mergeGetPage(callable $request, string $source, string $id): array
{
  $page = $request('GET', "/v1/pages/{$id}", null);
  if (($page['object'] ?? null) !== 'page' || mergeId($page['id'] ?? '') !== $id
      || ($page['parent']['type'] ?? null) !== 'data_source_id'
      || mergeId($page['parent']['data_source_id'] ?? '') !== mergeId($source)) {
    throw new RuntimeException('このページは設定されたデータソースに属していません。');
  }
  return $page;
}

function mergeRichText(array $parts): array
{
  $result = [];
  foreach ($parts as $part) {
    $type = $part['type'];
    $data = $part[$type];
    if ($type === 'mention') {
      $kind = $data['type'];
      $data = match ($kind) {
        'page', 'database', 'user' => ['type' => $kind, $kind => ['id' => $data[$kind]['id']]],
        'date', 'template_mention' => ['type' => $kind, $kind => $data[$kind]],
        default => throw new RuntimeException("コピーできないメンション形式です（{$kind}）。"),
      };
    }
    if ($type === 'text' && empty($data['link'])) {
      unset($data['link']);
    }
    $annotations = array_filter($part['annotations'] ?? [], static fn($value) => $value && $value !== 'default');
    $result[] = ['type' => $type, $type => $data] + ($annotations === [] ? [] : ['annotations' => $annotations]);
  }
  return $result;
}

function mergeProperty(array $page, string $name, string $type): mixed
{
  $property = $page['properties'][$name] ?? [];
  if (($property['type'] ?? null) !== $type) {
    return null;
  }
  $value = $property[$type];
  return match ($type) {
    'title', 'rich_text' => mergeRichText($value),
    'multi_select' => array_map(static fn(array $tag): array => ['id' => $tag['id']], $value),
    'files' => array_map(static fn(array $file): array => ['name' => mergeAttachmentName($file)] + mergeAttachment($file), $value),
    'date' => $value === null ? null : array_filter($value, static fn($item) => $item !== null),
    default => $value,
  };
}

function mergeDisplay(array $page, string $name): string
{
  $type = MERGE_FIELDS[$name] ?? 'files';
  $value = $page['properties'][$name][$type] ?? null;
  return match ($type) {
    'title', 'rich_text' => notionRichTextPlain($value ?? []),
    'date' => implode(' ～ ', array_filter([$value['start'] ?? null, $value['end'] ?? null])),
    'multi_select' => implode('、', array_column($value ?? [], 'name')),
    'files' => implode("\n", array_map('mergeAttachmentName', $value ?? [])),
    default => (string)$value,
  };
}

function mergeTitle(array $page): string
{
  return mergeDisplay($page, '名前') ?: '無題';
}

function mergeReadBody(string $parent, callable $request): array
{
  $blocks = notionAllChildren($parent, $request);
  foreach ($blocks as &$block) {
    $block['merge_children'] = !empty($block['has_children']) && !in_array($block['type'], ['child_page', 'child_database'], true)
      ? mergeReadBody($block['id'], $request) : [];
  }
  return $blocks;
}

function mergeCopyBlock(array $block): array
{
  $type = $block['type'];
  $data = $block[$type] ?? [];
  $keys = match ($type) {
    'paragraph', 'quote', 'bulleted_list_item', 'numbered_list_item', 'toggle' => ['rich_text', 'color'],
    'heading_1', 'heading_2', 'heading_3' => ['rich_text', 'color', 'is_toggleable'],
    'to_do' => ['rich_text', 'color', 'checked'],
    'code' => ['rich_text', 'language', 'caption'],
    'bookmark', 'embed' => ['url', 'caption'],
    'equation' => ['expression'],
    'divider' => [],
    'image', 'video', 'audio', 'file', 'pdf' => ['caption', 'name'],
    default => throw new RuntimeException("コピーできないブロック形式です（{$type}）。"),
  };
  $media = [];
  if (in_array($type, MERGE_MEDIA_BLOCKS, true)) {
    $media = mergeAttachment($data);
    if ($type === 'file') {
      $media['name'] = mergeAttachmentName($data);
    }
  }
  $data = $media + array_intersect_key($data, array_flip($keys));
  foreach (['rich_text', 'caption'] as $key) {
    if (isset($data[$key])) {
      $data[$key] = mergeRichText($data[$key]);
    }
  }
  if (($data['color'] ?? null) === 'default') {
    unset($data['color']);
  }
  return ['type' => $type, 'data' => $data, 'children' => array_map('mergeCopyBlock', $block['merge_children'])];
}

function mergeHash(mixed $value): string
{
  // Notion may return the same JSON object keys in a different order.
  if (is_array($value)) {
    if (($value['type'] ?? null) === 'file' && isset($value['file']['url'])) {
      $value['file'] = ['url' => mergeAttachmentKey($value['file']['url'])];
    }
    if (!array_is_list($value)) {
      ksort($value);
    }
    return hash('sha256', json_encode(array_map('mergeHash', $value), JSON_THROW_ON_ERROR));
  }
  return hash('sha256', json_encode($value, JSON_THROW_ON_ERROR));
}

function mergeBodyVersion(array $blocks): array
{
  return array_map(static function (array $block): array {
    $type = $block['type'];
    return [$block['id'], $type, $block['last_edited_time'], $block[$type] ?? [], mergeBodyVersion($block['merge_children'])];
  }, $blocks);
}

function mergeIsSection(array $block): bool
{
  return $block['type'] === 'heading_1' && !empty($block['heading_1']['is_toggleable'])
    && str_starts_with(notionRichTextPlain($block['heading_1']['rich_text']), '統合元の本文 · ');
}

function mergeFileProperties(array $page): array
{
  return array_filter($page['properties'], static fn(array $property): bool => ($property['type'] ?? null) === 'files');
}

function mergeHostedAttachmentKeys(array $files): array
{
  $keys = [];
  foreach ($files as $file) {
    if (($file['type'] ?? null) === 'file' && !empty($file['file']['url'])) {
      $keys[] = mergeAttachmentKey($file['file']['url']);
    } elseif (($file['type'] ?? null) === 'file_upload' && !empty($file['file_upload']['id'])) {
      $keys[] = $file['file_upload']['id'];
    }
  }
  return $keys;
}

function mergeHostedBlockKeys(array $blocks): array
{
  $keys = [];
  foreach ($blocks as $block) {
    $type = $block['type'];
    if (in_array($type, MERGE_MEDIA_BLOCKS, true) && isset($block[$type])) {
      $keys = array_merge($keys, mergeHostedAttachmentKeys([$block[$type]]));
    }
    if ($block['merge_children'] !== []) {
      $keys = array_merge($keys, mergeHostedBlockKeys($block['merge_children']));
    }
  }
  return $keys;
}

function mergePreferredTarget(array $pages, array $bodies): array
{
  $target = array_key_first($pages);
  $highest = 0;
  foreach ($pages as $id => $page) {
    $files = array_merge([], ...array_column(mergeFileProperties($page), 'files'));
    $keys = array_merge(mergeHostedAttachmentKeys($files), mergeHostedBlockKeys($bodies[$id]));
    $count = count(array_unique($keys));
    if ($count > $highest) {
      $target = $id;
      $highest = $count;
    }
  }
  return [$target, $highest];
}

function mergeUniqueFiles(array $files, ?MergeAttachments $attachments = null): array
{
  $unique = [];
  foreach ($files as $file) {
    $key = mergeHash($attachments?->identity($file) ?? $file);
    $unique[$key] ??= $file;
  }
  return array_values($unique);
}

function mergePlan(array $pages, string $target, array $choices, callable $request): array
{
  $automatic = $target === 'auto';
  if (count($pages) < 2 || (!$automatic && !isset($pages[$target]))) {
    throw new RuntimeException('2件以上を選択し、残すページを指定してください。');
  }
  $bodies = [];
  foreach (array_keys($pages) as $id) {
    $bodies[$id] = mergeReadBody($id, $request);
  }
  $preferredAttachmentCount = 0;
  if ($automatic) {
    [$target, $preferredAttachmentCount] = mergePreferredTarget($pages, $bodies);
  }
  $properties = [];
  $propertyVersions = [];
  $selected = array_keys($pages);
  $order = [$target, ...array_diff($selected, [$target])];
  $fields = MERGE_FIELDS + array_map(static fn(): string => 'files', mergeFileProperties($pages[$target]));
  foreach ($fields as $name => $type) {
    if (($pages[$target]['properties'][$name]['type'] ?? null) !== $type) {
      throw new RuntimeException("残すページのプロパティ「{$name}」が見つからないか、型が異なります。");
    }
    $values = [];
    foreach ($order as $id) {
      $values[$id] = mergeProperty($pages[$id], $name, $type);
    }
    $propertyVersions[$name] = $values;
    if ($type === 'files') {
      $sourceFiles = array_merge([], ...array_values(array_filter(array_diff_key($values, [$target => true]), 'is_array')));
      $value = $sourceFiles === [] ? $values[$target] : mergeUniqueFiles(array_merge($values[$target], $sourceFiles));
      $chosen = null;
    } elseif ($type === 'multi_select') {
      $items = array_merge(...array_values(array_filter($values, 'is_array')));
      $value = array_values(array_column($items, null, 'id'));
      $chosen = null;
    } else {
      $chosen = $choices[$name] ?? array_key_first(array_filter($values)) ?? $target;
      if (!is_string($chosen) || !array_key_exists($chosen, $values)) {
        throw new RuntimeException("「{$name}」の採用元を選び直してください。");
      }
      $value = $values[$chosen];
    }
    $properties[$name] = ['type' => $type, 'chosen' => $chosen, 'value' => $value,
      'changed' => mergeHash($values[$target]) !== mergeHash($value)];
  }

  $copies = [];
  $warnings = [];
  $existing = [];
  foreach ($order as $id) {
    try {
      $blocks = $id === $target
        ? array_values(array_filter($bodies[$id], static fn(array $block): bool => !mergeIsSection($block)))
        : $bodies[$id];
      $copy = array_map('mergeCopyBlock', $blocks);
      $hash = mergeHash($copy);
      if ($id !== $target && $copy !== [] && !isset($existing[$hash])) {
        $copies[$id] = $copy;
      }
      $existing[$hash] = true;
    } catch (RuntimeException $error) {
      if ($id !== $target) {
        $warnings[$id] = $error->getMessage();
      }
    }
  }
  $version = mergeHash([$target, $properties, $propertyVersions, $copies, $warnings,
    array_column($pages, 'last_edited_time', 'id'),
    array_map('mergeBodyVersion', $bodies),
  ]);
  return compact('target', 'preferredAttachmentCount', 'properties', 'bodies', 'copies', 'warnings', 'version');
}

function mergeAppend(string $parent, array $blocks, callable $request): void
{
  $result = $request('PATCH', "/v1/blocks/{$parent}/children", ['children' => $blocks]);
  if (count($result['results'] ?? []) !== count($blocks)) {
    throw new RuntimeException('Notionが追加したブロックを確認できませんでした。元ページは保持されています。');
  }
}

function mergeComparableBlock(array $block, MergeAttachments $attachments): array
{
  if (($block['data']['type'] ?? null) === 'file') {
    $block['data'] = $attachments->identity($block['data']);
  }
  $block['children'] = array_map(
    static fn(array $child): array => mergeComparableBlock($child, $attachments), $block['children']
  );
  return $block;
}

function mergeWriteBody(string $parent, array $expected, callable $request, MergeAttachments $attachments): void
{
  $current = notionAllChildren($parent, $request);
  if (count($current) > count($expected)) {
    throw new RuntimeException('前回コピーした本文が編集されています。Notionで確認してください。');
  }
  foreach ($current as $index => $block) {
    $actual = mergeCopyBlock($block + ['merge_children' => []]);
    $wanted = $expected[$index];
    if (mergeHash(mergeComparableBlock($actual, $attachments))
        !== mergeHash(mergeComparableBlock(array_replace($wanted, ['children' => []]), $attachments))) {
      throw new RuntimeException('前回コピーした本文が元ページと異なります。Notionで確認してください。');
    }
  }
  foreach (array_chunk(array_slice($expected, count($current)), 25) as $chunk) {
    $payload = [];
    foreach ($chunk as $node) {
      $data = $node['data'];
      if (($data['type'] ?? null) === 'file') {
        $data = $attachments->upload($data);
      }
      $payload[] = ['type' => $node['type'], $node['type'] => (object)$data];
    }
    mergeAppend($parent, $payload, $request);
  }
  $current = notionAllChildren($parent, $request);
  if (count($current) !== count($expected)) {
    throw new RuntimeException('コピーした本文の件数が一致しません。');
  }
  foreach ($current as $index => $block) {
    $children = $expected[$index]['children'];
    if ($children !== [] || !empty($block['has_children'])) {
      mergeWriteBody($block['id'], $children, $request, $attachments);
    }
  }
}

function mergeApply(
  array $pages, array $plan, string $source, callable $request, callable $onTrash, ?MergeAttachments $attachments = null
): void
{
  if ($plan['warnings'] !== []) {
    throw new RuntimeException('コピーできない本文があるため、統合を中止しました。');
  }
  $target = $plan['target'];
  $attachments ??= new MergeAttachments(Closure::fromCallable($request));
  foreach ($plan['copies'] as $id => $body) {
    // A top-level heading keeps these blocks outside the uploader's transcript section.
    $marker = "統合元の本文 · {$id}";
    $findSections = static fn(): array =>
      array_values(array_filter(notionAllChildren($target, $request), static fn(array $block): bool =>
        mergeIsSection($block) && notionRichTextPlain($block['heading_1']['rich_text']) === $marker));
    $sections = $findSections();
    if ($sections === []) {
      $link = 'https://www.notion.so/' . str_replace('-', '', $id);
      mergeAppend($target, [['type' => 'heading_1', 'heading_1' => [
        'is_toggleable' => true,
        'rich_text' => [['type' => 'text', 'text' => ['content' => $marker, 'link' => ['url' => $link]]]],
      ]]], $request);
      $sections = $findSections();
    }
    if (count($sections) !== 1 || empty($sections[0]['heading_1']['is_toggleable'])) {
      throw new RuntimeException('本文のコピー先を特定できませんでした。');
    }
    mergeWriteBody($sections[0]['id'], $body, $request, $attachments);
    $compare = static fn(array $block): array => mergeComparableBlock($block, $attachments);
    $actual = array_map('mergeCopyBlock', mergeReadBody($sections[0]['id'], $request));
    if (mergeHash(array_map($compare, $actual)) !== mergeHash(array_map($compare, $body))) {
      throw new RuntimeException('コピーした本文と元の本文が一致しません。');
    }
  }
  $updates = [];
  $fileIdentities = [];
  foreach ($plan['properties'] as $name => $property) {
    if (!$property['changed']) {
      continue;
    }
    $type = $property['type'];
    $value = $property['value'];
    if ($type === 'files') {
      $value = mergeUniqueFiles($value, $attachments);
      $expected = array_map($attachments->identity(...), $value);
      $current = mergeProperty($pages[$target], $name, $type);
      if (mergeHash(array_map($attachments->identity(...), $current)) === mergeHash($expected)) {
        continue;
      }
      $fileIdentities[$name] = $expected;
      $value = array_map($attachments->upload(...), $value);
    }
    $updates[$name] = [$type => $value];
  }
  if ($updates !== []) {
    $request('PATCH', "/v1/pages/{$target}", ['properties' => $updates]);
  }
  $saved = mergeGetPage($request, $source, $target);
  foreach ($plan['properties'] as $name => $property) {
    $type = $property['type'];
    $actual = mergeProperty($saved, $name, $type);
    $expected = $property['value'];
    if ($type === 'files' && $property['changed']) {
      $actual = array_map($attachments->identity(...), $actual);
      $expected = $fileIdentities[$name] ?? array_map($attachments->identity(...), mergeUniqueFiles($expected, $attachments));
    }
    if ($type === 'multi_select') {
      $actual = array_column($actual, 'id');
      $expected = array_column($expected, 'id');
      sort($actual);
      sort($expected);
    }
    if (mergeHash($actual) !== mergeHash($expected)) {
      throw new RuntimeException("保存後の「{$name}」が確認内容と一致しません。");
    }
  }
  foreach (array_diff_key($pages, [$target => true]) as $id => $page) {
    $current = mergeGetPage($request, $source, $id);
    if ($current['last_edited_time'] !== $page['last_edited_time']
        || mergeHash(mergeFileProperties($current)) !== mergeHash(mergeFileProperties($page))
        || mergeHash(mergeBodyVersion(mergeReadBody($id, $request))) !== mergeHash(mergeBodyVersion($plan['bodies'][$id]))) {
      throw new RuntimeException('確認後に元ページが更新されました。比較画面を開き直してください。');
    }
  }
  foreach (array_diff(array_keys($pages), [$target]) as $id) {
    $trashed = $request('PATCH', "/v1/pages/{$id}", ['in_trash' => true]);
    if (empty($trashed['in_trash'])) {
      throw new RuntimeException('元ページがごみ箱に移動されたことを確認できませんでした。');
    }
    $onTrash($id);
  }
}
