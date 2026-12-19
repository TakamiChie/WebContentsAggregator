<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli-server'
    || ($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1'
    || !preg_match('/^127\.0\.0\.1:\d+$/D', $_SERVER['HTTP_HOST'] ?? '')) {
  http_response_code(403);
  exit('Start the PHP development server on 127.0.0.1.');
}

require __DIR__ . '/merge.php';
set_time_limit(600);
header('Cache-Control: no-store');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; script-src 'self'; connect-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
header('Referrer-Policy: no-referrer');
session_name('notion_merge');
session_start(['cookie_httponly' => true, 'cookie_samesite' => 'Strict', 'use_strict_mode' => true]);
$_SESSION['csrf'] ??= bin2hex(random_bytes(32));
$_SESSION['selected'] ??= [];

function h(string $value): string
{
  return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function pageHref(array $page): string
{
  return 'https://www.notion.so/' . str_replace('-', '', mergeId($page['id']));
}

function selectionRow(array $page, string $target, string $formUrl, string $csrf): void
{
  $id = mergeId($page['id']);
  ?>
  <li data-page-id="<?= h($id) ?>">
    <div class="entry-info">
      <a href="<?= h(pageHref($page)) ?>" target="_blank" rel="noopener"><?= h(mergeTitle($page)) ?></a>
      <small><?= h(mergeDisplay($page, '日付')) ?></small>
      <label><input form="compare" type="radio" name="target" value="<?= h($id) ?>" <?= $target === $id ? 'checked' : '' ?> required> このページを残す</label>
    </div>
    <form method="post" action="<?= h($formUrl) ?>" data-selection="remove">
      <input type="hidden" name="csrf" value="<?= $csrf ?>">
      <input type="hidden" name="page" value="<?= h($id) ?>">
      <button class="quiet" name="action" value="remove" aria-label="<?= h(mergeTitle($page) . 'を選択から外す') ?>">外す</button>
    </form>
  </li>
  <?php
}

function selectionResponse(array $data, int $status = 200): never
{
  http_response_code($status);
  header('Content-Type: application/json; charset=UTF-8');
  echo json_encode($data, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
  exit;
}

function bodyPreview(array $blocks): void
{
  foreach ($blocks as $block) {
    $type = $block['type'];
    $data = $block[$type] ?? [];
    $text = notionRichTextPlain($data['rich_text'] ?? $data['caption'] ?? []);
    if (in_array($type, MERGE_MEDIA_BLOCKS, true)) {
      $description = mergeAttachmentName($data) . ($text === '' ? '' : "\n" . $text);
    } else {
      $description = $text !== '' ? $text : ($data['title'] ?? $data['url'] ?? $data['expression'] ?? '');
    }
    echo '<div class="block"><small>' . h($type) . '</small> ' . h($description === '' ? '—' : $description);
    bodyPreview($block['merge_children']);
    echo '</div>';
  }
}

$q = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
$cursor = is_string($_GET['cursor'] ?? null) ? $_GET['cursor'] : '';
$formUrl = '/?' . http_build_query(['q' => $q, 'cursor' => $cursor]);
$csrf = h($_SESSION['csrf']);
$action = $_SERVER['REQUEST_METHOD'] === 'POST' ? ($_POST['action'] ?? '') : '';
$async = in_array($action, ['add', 'remove'], true) && ($_SERVER['HTTP_ACCEPT'] ?? '') === 'application/json';
$error = null;
$searchError = null;
$message = null;
$done = null;
$results = [];
$pages = [];
$plan = null;
$confirmed = false;
$target = 'auto';
$choices = [];
$next = null;

try {
  $settingsPath = getenv('NOTION_MERGE_SETTINGS') ?: aggregatorSettingsPath();
  $configuration = notionConfiguration(notionReadJson($settingsPath));
  if (strcmp($configuration['api_version'], '2026-03-11') < 0) {
    throw new RuntimeException('統合には Notion API 2026-03-11 以降が必要です。');
  }
  $source = mergeId($configuration['data_source_id']);
  if (($_SESSION['source'] ?? null) !== $source) {
    $_SESSION['source'] = $source;
    $_SESSION['selected'] = [];
    unset($_SESSION['preview']);
  }
  $token = notionSecret($configuration['token_env']);
  $request = static fn(string $method, string $path, ?array $body): array =>
    notionApiRequest($method, $path, $body, $token, $configuration,
      !($method === 'PATCH' && str_ends_with($path, '/children'))
      && !($method === 'POST' && str_starts_with($path, '/v1/file_uploads')));

  if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!is_string($_POST['csrf'] ?? null) || !hash_equals($_SESSION['csrf'], $_POST['csrf'])) {
      throw new RuntimeException('画面を再読み込みしてから操作してください。');
    }
    if ($action === 'add' || $action === 'remove') {
      $input = $_POST['page'] ?? '';
      $input = is_string($input) ? trim($input) : '';
      $added = [];
      $removed = null;
      if ($action === 'add') {
        $lines = preg_split('/\R/u', $input) ?: [''];
        foreach ($lines as $index => $line) {
          if (trim($line) === '' && count($lines) > 1) {
            continue;
          }
          try {
            $id = mergeId($line);
            if (isset($added[$id])) {
              continue;
            }
            $page = mergeGetPage($request, $source, $id);
            if (!empty($page['in_trash'])) {
              throw new RuntimeException('ごみ箱にあるページを選択しました。');
            }
            $added[$id] = $page;
          } catch (Throwable $failure) {
            $prefix = count($lines) > 1 ? ($index + 1) . '行目。' : '';
            throw new RuntimeException($prefix . $failure->getMessage(), 0, $failure);
          }
        }
        foreach ($added as $id => $page) {
          $_SESSION['selected'][$id] = true;
        }
      } else {
        $removed = mergeId($input);
        unset($_SESSION['selected'][$removed]);
      }
      unset($_SESSION['preview']);
      if ($async) {
        ob_start();
        foreach ($added as $page) {
          selectionRow($page, '', $formUrl, $csrf);
        }
        selectionResponse(['added' => array_keys($added), 'rows' => ob_get_clean(), 'removed' => $removed]);
      }
      header('Location: ' . $formUrl, true, 303);
      exit;
    }
  }

  foreach (array_keys($_SESSION['selected']) as $id) {
    $page = mergeGetPage($request, $source, $id);
    if (!empty($page['in_trash'])) {
      unset($_SESSION['selected'][$id]);
      $message = 'すでにごみ箱に移動されたページを選択から外しました。';
      continue;
    }
    $pages[$id] = $page;
  }
  if ($action === 'compare' || $action === 'preview') {
    unset($_SESSION['preview']);
    $target = is_string($_POST['target'] ?? null) ? $_POST['target'] : 'auto';
    $choices = $action === 'preview' && is_array($_POST['choices'] ?? null) ? $_POST['choices'] : [];
    $plan = mergePlan($pages, $target, $choices, $request);
    $target = $plan['target'];
    if ($action === 'preview' && $plan['warnings'] === []) {
      $_SESSION['preview'] = ['version' => $plan['version'], 'target' => $target, 'choices' => $choices];
      $confirmed = true;
    }
  } elseif ($action === 'apply') {
    $preview = $_SESSION['preview'] ?? null;
    unset($_SESSION['preview']);
    if ($preview === null || ($_POST['acknowledge'] ?? null) !== 'yes'
        || ($_POST['version'] ?? null) !== $preview['version']) {
      throw new RuntimeException('統合内容をプレビューし、ごみ箱へ移動するページを確認してください。');
    }
    $target = $preview['target'];
    $plan = mergePlan($pages, $target, $preview['choices'], $request);
    if (!hash_equals($preview['version'], $plan['version'])) {
      throw new RuntimeException('プレビュー後にページが更新されました。比較画面を開き直してください。');
    }
    set_time_limit(0);
    mergeApply($pages, $plan, $source, $request, static function (string $id) use (&$pages): void {
      unset($_SESSION['selected'][$id], $pages[$id]);
    });
    $_SESSION['done'] = $pages[$target];
    $_SESSION['selected'] = [];
    header('Location: /', true, 303);
    exit;
  }
} catch (Throwable $failure) {
  if ($async) {
    selectionResponse(['error' => $failure->getMessage()], 400);
  }
  $error = $failure->getMessage();
  $plan = null;
}

if (isset($request) && $plan === null) {
  try {
    $result = mergeSearch($request, $source, $q, $cursor);
    $results = $result['results'];
    $next = !empty($result['has_more']) ? ($result['next_cursor'] ?? null) : null;
  } catch (Throwable $failure) {
    $searchError = $failure->getMessage();
  }
}
$done = $_SESSION['done'] ?? null;
unset($_SESSION['done']);
?>
<!doctype html>
<html lang="ja">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>配信エントリーの統合</title>
  <link rel="stylesheet" href="/style.css">
  <script src="/selection.js" defer></script>
</head>
<body>
<main>
  <header>
    <p class="eyebrow">音声配信原稿</p>
    <h1>配信エントリーの統合</h1>
  </header>
  <?php if ($error !== null): ?><p class="notice error" role="alert"><?= h($error) ?></p><?php endif; ?>
  <?php if ($message !== null): ?><p class="notice" role="status"><?= h($message) ?></p><?php endif; ?>
  <?php if ($done !== null): ?>
    <p class="notice" role="status">統合が完了しました。<a href="<?= h(pageHref($done)) ?>" target="_blank" rel="noopener">残したページをNotionで開く</a></p>
  <?php endif; ?>

    <?php if ($plan !== null): ?>
    <section class="panel">
      <div class="section-head">
        <h2><?= $confirmed ? '統合前の確認' : 'プロパティと本文の比較' ?></h2>
        <a href="<?= h($formUrl) ?>">選択に戻る</a>
      </div>
      <p>残すページ <strong><?= h(mergeTitle($pages[$target])) ?></strong></p>
      <?php if ($plan['preferredAttachmentCount'] > 0): ?>
        <p class="muted">アップロード済みの添付があるページを優先しました。</p>
      <?php endif; ?>
      <form method="post" action="<?= h($formUrl) ?>">
        <input type="hidden" name="csrf" value="<?= $csrf ?>">
        <input type="hidden" name="target" value="<?= h($target) ?>">
        <div class="table-wrap">
          <table class="comparison">
            <thead><tr><th scope="col">項目</th>
              <?php foreach ($pages as $id => $page): ?>
                <th scope="col"><a href="<?= h(pageHref($page)) ?>" target="_blank" rel="noopener"><?= h(mergeTitle($page)) ?></a>
                  <small><?= $id === $target ? '残すページ' : 'ごみ箱へ移動' ?></small></th>
              <?php endforeach; ?>
            </tr></thead>
            <tbody>
            <?php foreach ($plan['properties'] as $name => $property): ?>
              <tr><th scope="row"><?= h($name) ?></th>
                <?php foreach ($pages as $id => $page): ?>
                  <?php $value = mergeDisplay($page, $name); $picked = $property['chosen'] === $id; ?>
                  <td class="<?= $picked ? 'picked' : '' ?>">
                    <?php if (in_array($property['type'], ['multi_select', 'files'], true)): ?>
                      <?= h($value === '' ? '—' : $value) ?><small>すべてのページから追加</small>
                    <?php elseif ($confirmed): ?>
                      <?= h($value === '' ? '—' : $value) ?><?= $picked ? '<small>採用</small>' : '' ?>
                    <?php else: ?>
                      <label class="choice"><input type="radio" name="choices[<?= h($name) ?>]" value="<?= h($id) ?>" <?= $picked ? 'checked' : '' ?> aria-label="<?= h($name . 'を「' . mergeTitle($page) . '」から採用') ?>"><span><?= h($value === '' ? '—' : $value) ?></span></label>
                    <?php endif; ?>
                  </td>
                <?php endforeach; ?>
              </tr>
            <?php endforeach; ?>
            <tr><th scope="row">本文</th>
              <?php foreach ($pages as $id => $page): ?>
                <td>
                  <?php if (isset($plan['warnings'][$id])): ?><p class="error"><?= h($plan['warnings'][$id]) ?></p>
                  <?php elseif ($id === $target): ?>現在の本文を保持
                  <?php elseif (isset($plan['copies'][$id])): ?>折りたたみ見出しに追加
                  <?php else: ?>空欄または同一の本文
                  <?php endif; ?>
                  <?php if ($plan['bodies'][$id] !== []): ?>
                    <details><summary>本文を表示</summary><div class="body-preview"><?php bodyPreview($plan['bodies'][$id]); ?></div></details>
                  <?php endif; ?>
                </td>
              <?php endforeach; ?>
            </tr>
            </tbody>
          </table>
        </div>
        <p class="muted">残すページの本文と添付は引き継がれます。統合元の本文と添付は必要に応じて追加されます。表にない項目とコメントは元ページに残ります。URLとコンテンツIDは今後の同期に使う値を選んでください。</p>
        <?php if ($confirmed): ?>
          <input type="hidden" name="version" value="<?= h($plan['version']) ?>">
          <label class="ack"><input type="checkbox" name="acknowledge" value="yes" required> 残す1件に統合し、残り<?= count($pages) - 1 ?>件をごみ箱に移動することを確認しました</label>
          <button class="danger" name="action" value="apply">統合してごみ箱へ移動</button>
        <?php elseif ($plan['warnings'] === []): ?>
          <button name="action" value="preview">統合内容を確認</button>
        <?php else: ?>
          <p class="notice error">コピーできないブロックをNotionで残すページへ移動し、比較をやり直してください。</p>
        <?php endif; ?>
      </form>
    </section>
  <?php else: ?>
    <div class="workspace">
      <section class="panel">
        <div class="section-head"><h2>配信を検索</h2></div>
        <form method="get" action="/" class="search">
          <input type="search" name="q" value="<?= h($q) ?>" aria-label="配信名・配信URL・配信日・コンテンツID" placeholder="配信名、URL、日付（例 2026/12/16）、ID">
          <button>検索</button>
        </form>
        <?php if ($searchError !== null): ?><p class="notice error" role="alert"><?= h($searchError) ?></p><?php endif; ?>
        <?php if ($results === [] && $searchError === null && isset($request)): ?><p class="muted">該当する配信はありません。</p><?php endif; ?>
        <ul class="entries">
          <?php foreach ($results as $page): $id = mergeId($page['id']); ?>
            <li><div class="entry-info">
              <a href="<?= h(pageHref($page)) ?>" target="_blank" rel="noopener"><?= h(mergeTitle($page)) ?></a>
              <small><?= h(mergeDisplay($page, '日付')) ?></small>
              <small class="url"><?= h(mergeDisplay($page, 'URL')) ?></small>
            </div>
            <div class="entry-control" data-result-id="<?= h($id) ?>">
              <span class="muted" data-selected <?= isset($pages[$id]) ? '' : 'hidden' ?>>選択済み</span>
              <form method="post" action="<?= h($formUrl) ?>" data-selection="add" <?= isset($pages[$id]) ? 'hidden' : '' ?>>
                <input type="hidden" name="csrf" value="<?= $csrf ?>">
                <input type="hidden" name="page" value="<?= h($id) ?>">
                <button class="secondary" name="action" value="add" aria-label="<?= h(mergeTitle($page) . 'を選択に追加') ?>">追加</button>
              </form>
            </div>
            </li>
          <?php endforeach; ?>
        </ul>
        <nav class="pagination" aria-label="検索結果のページ">
          <?php if ($cursor !== ''): ?><a href="/?<?= h(http_build_query(['q' => $q])) ?>">最初のページ</a><?php endif; ?>
          <?php if (is_string($next)): ?><a href="/?<?= h(http_build_query(['q' => $q, 'cursor' => $next])) ?>">次のページ</a><?php endif; ?>
        </nav>
      </section>
      <section class="panel selection">
        <div class="section-head"><h2>選択したページ</h2><span id="selection-count"><?= count($pages) ?>件</span></div>
        <form method="post" action="<?= h($formUrl) ?>" class="paste-pages" data-selection="add">
          <input type="hidden" name="csrf" value="<?= $csrf ?>">
          <label for="paste-pages">NotionページのURLまたはID（1行に1件）</label>
          <textarea id="paste-pages" name="page" rows="2" required><?= h($error !== null && $action === 'add' && is_string($_POST['page'] ?? null) ? $_POST['page'] : '') ?></textarea>
          <button class="secondary" name="action" value="add">貼り付けたページを追加</button>
        </form>
        <p id="selection-status" class="muted" role="status"></p>
        <p id="selection-error" class="notice error" role="alert" hidden></p>
        <p id="selection-empty" class="muted" <?= $pages === [] ? '' : 'hidden' ?>>同じ配信のページを2件以上追加してください。</p>
        <form method="post" action="<?= h($formUrl) ?>" id="compare">
          <input type="hidden" name="csrf" value="<?= $csrf ?>">
          <label><input id="automatic-target" type="radio" name="target" value="auto" <?= isset($pages[$target]) ? '' : 'checked' ?>> アップロード済みの添付があるページを優先</label>
        </form>
        <ul class="entries" id="selected-pages">
          <?php foreach ($pages as $id => $page): ?>
            <?php selectionRow($page, $target, $formUrl, $csrf); ?>
          <?php endforeach; ?>
        </ul>
        <button id="compare-button" form="compare" name="action" value="compare" <?= count($pages) < 2 ? 'disabled' : '' ?>>選択したページを比較</button>
      </section>
    </div>
  <?php endif; ?>
</main>
</body>
</html>
