<?php

declare(strict_types=1);

require_once __DIR__ . '/summarize.php';

const DAILY_ACTIVITY_LABELS = [
  'published' => '発信したこと',
  'thinking' => '考えていること',
  'doing' => 'やっていること',
];

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
  try {
    exit(dailyActivityMain($argv));
  } catch (Throwable $error) {
    $reason = $error->getMessage();
    fwrite(STDOUT, "活動メモの実行に失敗しました。\n理由: {$reason}\n");
    fwrite(STDERR, $reason . "\n");
    DiscordProgress::send('❌', '活動メモの実行に失敗', "理由: {$reason}");
    exit(1);
  }
}

function dailyActivityMain(array $argv): int
{
  try {
    $options = dailyActivityOptions($argv);
    $settingsPath = $options['settings'] === null ? null : summarizePath($options['settings'], 'settings');
  } catch (InvalidArgumentException | RuntimeException $error) {
    DiscordProgress::configure(__FILE__);
    throw $error;
  }
  if ($options['help']) {
    fwrite(STDOUT, "Usage: php src/generate_daily_activity.php [--dry-run] [--date YYYY/MM/DD] [--settings FILE]\n"
      . "  --dry-run       Print the generated Markdown and execution result, without writing files\n"
      . "  --date          Target date in Japan time (default: today)\n"
      . "  --settings      Use an alternate JSON configuration\n"
      . "  --scheduled     Run only when configured and at or after 22:00 JST\n");
    return 0;
  }

  DiscordProgress::configure(__FILE__, $settingsPath);
  $now = new DateTimeImmutable('now', new DateTimeZone('Asia/Tokyo'));
  $date = dailyActivityDate($options['date'] ?? $now->format('Y/m/d'), $now->getTimezone());
  if ($options['scheduled'] && $now->format('H') < 22) {
    fwrite(STDOUT, "活動メモの生成をスキップしました。日本時間の22時前です。\n");
    return 0;
  }

  $settings = dailyActivitySettings($settingsPath);
  $activity = $settings['DAILY_ACTIVITY'] ?? [];
  if (!is_array($activity)) {
    throw new RuntimeException('DAILY_ACTIVITY must be an object');
  }

  $destination = null;
  if (!$options['dry-run']) {
    $target = $activity['MARKDOWN_PATH'] ?? '';
    if ($options['scheduled'] && $target === '') {
      fwrite(STDOUT, "活動メモの生成をスキップしました。Markdown の出力先が未設定です。\n");
      return 0;
    }
    $destination = summarizePath($target, 'DAILY_ACTIVITY.MARKDOWN_PATH');
    if (strtolower(pathinfo($destination, PATHINFO_EXTENSION)) !== 'md') {
      throw new RuntimeException('DAILY_ACTIVITY.MARKDOWN_PATH must point to an .md file');
    }
    $directory = realpath(dirname($destination));
    if ($directory === false) {
      throw new RuntimeException("Markdown directory does not exist: {$destination}");
    }
    $destination = realpath($destination) ?: $directory . DIRECTORY_SEPARATOR . basename($destination);
  }

  $generate = static function () use ($settings, $activity, $date, $now): string {
    $db = summarizeOpenDatabase(summarizePath($settings['OUTPUT_PATH'] ?? null, 'OUTPUT_PATH'), true);
    $sources = dailyActivitySources($db, $date, $now, $activity);
    return dailyActivityMarkdown($date, dailyActivityGenerate($sources, $settings), $sources);
  };

  $entry = $destination === null ? $generate() : dailyActivitySave($destination, $date, $generate);
  if ($entry === null) {
    fwrite(STDOUT, '活動メモの生成をスキップしました。' . $date->format('Y/m/d') . " の項目は登録済みです。\n");
    return 0;
  }

  if ($destination === null) {
    fwrite(STDOUT, $entry . "\n");
  }
  $message = $destination === null ? '活動メモのプレビュー生成に成功' : '活動メモの生成・保存に成功';
  fwrite(STDOUT, "{$message}しました。\n");
  DiscordProgress::send('✅', $message, $entry);
  return 0;
}

function dailyActivityOptions(array $argv): array
{
  $options = ['dry-run' => false, 'scheduled' => false, 'date' => null, 'settings' => null, 'help' => false];
  for ($index = 1; $index < count($argv); $index++) {
    $argument = $argv[$index];
    if (in_array($argument, ['--dry-run', '--scheduled', '--help', '-h'], true)) {
      $options[$argument === '-h' ? 'help' : substr($argument, 2)] = true;
      continue;
    }
    [$flag, $value] = array_pad(explode('=', $argument, 2), 2, null);
    if (!in_array($flag, ['--date', '--settings'], true)) {
      throw new InvalidArgumentException("Unknown argument: {$argument}");
    }
    $value ??= $argv[++$index] ?? '';
    if (trim($value) === '' || str_starts_with($value, '--')) {
      throw new InvalidArgumentException("Missing value for {$flag}");
    }
    $options[substr($flag, 2)] = $value;
  }
  return $options;
}

function dailyActivityDate(string $value, DateTimeZone $timezone): DateTimeImmutable
{
  $date = DateTimeImmutable::createFromFormat('!Y/m/d', $value, $timezone);
  if (!preg_match('~\A[0-9]{4}/[0-9]{2}/[0-9]{2}\z~', $value)
    || $date === false || $date->format('Y/m/d') !== $value || $date->format('Y') === '0000') {
    throw new InvalidArgumentException('--date must be a valid date in YYYY/MM/DD format');
  }
  return $date;
}

function dailyActivitySettings(?string $path): array
{
  $default = aggregatorSettingsPath();
  $settings = json_decode(summarizeRead($path ?? $default), true, 512, JSON_THROW_ON_ERROR);
  if (!is_array($settings)) {
    throw new RuntimeException('Settings must be an object');
  }
  $singular = dirname(__DIR__) . '/setting.json';
  if ($path === null && $default !== $singular && is_file($singular)) {
    $local = json_decode(summarizeRead($singular), true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($local)) {
      throw new RuntimeException('setting.json must contain an object');
    }
    if (array_key_exists('DAILY_ACTIVITY', $local)) {
      $settings['DAILY_ACTIVITY'] = $local['DAILY_ACTIVITY'];
    }
  }
  return $settings;
}

function dailyActivitySources(PDO $db, DateTimeImmutable $date, DateTimeImmutable $now, array $activity): array
{
  $chie = dailyActivitySourceId($activity, 'CHIE_RADIO_SOURCE_ID', 1);
  $games = dailyActivitySourceId($activity, 'GAMES_SOURCE_ID', 2);
  $diary = dailyActivitySourceId($activity, 'VOICE_DIARY_SOURCE_ID', 7);
  $notes = dailyActivitySourceId($activity, 'NOTES_SOURCE_ID', 12);
  $weekday = (int)$date->format('N');
  $monday = $date->modify('monday this week');
  $previousMonday = $monday->modify('-7 days');
  $yesterday = $date->modify('-1 day');
  $end = min($date->modify('+1 day'), $now);

  $previousNotes = dailyActivityArticles($db, [$notes], $yesterday, min($date, $end), 4);
  if ($weekday === 7) {
    $published = dailyActivityArticles($db, [$games], $yesterday, min($date, $end));
    $published = $published ?: $previousNotes;
  } elseif ($weekday === 6) {
    $published = dailyActivityMorningRadio($db, $chie, $monday, $date);
  } else {
    $published = dailyActivityMorningRadio($db, $chie, $date, $end);
  }

  // A Saturday entry looks back at the previous calendar week.
  $recapStart = $weekday === 6 ? $previousMonday : $monday;
  $recapEnd = $weekday === 6 ? $monday : $end;
  $recap = dailyActivityArticles($db, [$chie, $diary], $recapStart, $recapEnd, null, 'ここ最近の出来事');
  if ($recap !== []) {
    // Prefer the edited voice diary when both versions of the same recap exist.
    $latestDay = $recap[0]['date'];
    $doing = array_slice(array_values(array_filter($recap, static fn(array $row): bool =>
      $row['date'] === $latestDay && $row['source_id'] === $diary
    )), 0, 1) ?: [$recap[0]];
  } else {
    $doing = dailyActivityArticles($db, [$chie], $previousMonday, $monday);
  }

  $focus = ['', '近況', 'プログラミング', '地域活動', '考えていること', 'AI活用', '前週の全体的な動き', '今週の全体的な動き'];
  return [
    'published' => dailyActivityEvidence($published),
    'thinking' => dailyActivityEvidence($previousNotes, true),
    'doing' => dailyActivityEvidence($doing, $recap !== []),
    'focus' => $focus[$weekday],
  ];
}

function dailyActivitySourceId(array $activity, string $key, int $default): int
{
  $id = filter_var($activity[$key] ?? $default, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
  if ($id === false) {
    throw new RuntimeException("DAILY_ACTIVITY.{$key} must be a positive source ID");
  }
  return $id;
}

function dailyActivityArticles(
  PDO $db,
  array $sourceIds,
  DateTimeImmutable $start,
  DateTimeImmutable $end,
  ?int $limit = null,
  ?string $titlePart = null
): array {
  $placeholders = implode(',', array_fill(0, count($sourceIds), '?'));
  $sql = "SELECT source_id, title, url, published_at, llm_summary, summary, fulltext FROM ARTICLE
          WHERE source_id IN ({$placeholders})
            AND julianday(published_at) >= julianday(?) AND julianday(published_at) < julianday(?)";
  $params = [...$sourceIds, $start->format(DATE_ATOM), $end->format(DATE_ATOM)];
  if ($titlePart !== null) {
    $sql .= ' AND instr(title, ?) > 0';
    $params[] = $titlePart;
  }
  $sql .= ' ORDER BY julianday(published_at) DESC, content_id ASC';
  if ($limit !== null) {
    $sql .= ' LIMIT ' . $limit;
  }
  $query = $db->prepare($sql);
  $query->execute($params);
  $rows = $query->fetchAll(PDO::FETCH_ASSOC);
  foreach ($rows as &$row) {
    $local = (new DateTimeImmutable($row['published_at'], $start->getTimezone()))->setTimezone($start->getTimezone());
    $row['date'] = $local->format('Y/m/d');
    $row['hour'] = (int)$local->format('H');
    $row['source_id'] = (int)$row['source_id'];
  }
  return $rows;
}

function dailyActivityMorningRadio(PDO $db, int $sourceId, DateTimeImmutable $start, DateTimeImmutable $end): array
{
  $mornings = [];
  foreach (dailyActivityArticles($db, [$sourceId], $start, $end) as $episode) {
    if ($episode['hour'] < 12) {
      $mornings[$episode['date']] ??= $episode;
    }
  }
  return array_values(array_reverse($mornings));
}

function dailyActivityEvidence(array $articles, bool $preferFulltext = false): array
{
  $lengthLimit = count($articles) === 1 ? 4500 : min(800, intdiv(4500, max(1, count($articles))));
  $evidence = [];
  foreach ($articles as $article) {
    $summary = trim($article['llm_summary'] ?? '');
    $body = summarizeFulltext($article['fulltext'] ?? '');
    $description = trim($article['summary'] ?? '');
    $text = ($preferFulltext ? $body : $summary) ?: ($summary ?: ($body ?: $description));
    $evidence[] = [
      'title' => dailyActivityRemoveMetadata($article['title']),
      'text' => mb_substr(dailyActivityRemoveMetadata($text), 0, $lengthLimit, 'UTF-8'),
      'url' => $article['url'],
    ];
  }
  return $evidence;
}

function dailyActivityGenerate(array $sources, array $settings): array
{
  $lines = [];
  foreach ([
    'published' => '該当する配信・投稿の記録がない',
    'thinking' => '前日のノートの記録がない',
    'doing' => '該当する活動の記録がない',
  ] as $key => $missing) {
    if ($sources[$key] === []) {
      $lines[$key] = $missing;
    }
  }

  $required = array_diff_key(DAILY_ACTIVITY_LABELS, $lines);
  if ($required === []) {
    return $lines;
  }

  $model = $settings['LLM_MODEL'] ?? '';
  $endpoint = $settings['LLM_API_URL'] ?? 'http://127.0.0.1:1234/v1/chat/completions';
  if (!is_string($model) || !is_string($endpoint) || !filter_var($endpoint, FILTER_VALIDATE_URL)
    || !in_array(parse_url($endpoint, PHP_URL_SCHEME), ['http', 'https'], true)) {
    throw new RuntimeException('Check LLM_MODEL and LLM_API_URL in the configuration');
  }
  $properties = array_fill_keys(array_keys($required), ['type' => 'string']);
  $schema = ['type' => 'object', 'properties' => $properties, 'required' => array_keys($required), 'additionalProperties' => false];
  $instructions = summarizeRead(__DIR__ . '/../prompt/daily-activity-system.txt');
  // Article URLs are used only when rendering the Markdown.
  $evidence = ['focus' => $sources['focus']];
  foreach ($required as $key => $label) {
    $evidence[$key] = array_map(
      static fn(array $article): array => ['title' => $article['title'], 'text' => $article['text']],
      $sources[$key]
    );
  }
  $payload = [
    'messages' => [
      ['role' => 'system', 'content' => $instructions],
      ['role' => 'user', 'content' => summarizeJson($evidence)],
    ],
    'response_format' => ['type' => 'json_schema', 'json_schema' => [
      'name' => 'daily_activity', 'strict' => true, 'schema' => $schema,
    ]],
    'temperature' => 0.2,
    'max_tokens' => 512,
    'stream' => false,
  ];
  if (trim($model) !== '') {
    $payload['model'] = trim($model);
  }

  $maxRetries = 5;
  for ($retry = 0; ; $retry++) {
    try {
      // A token-limit response is usable only if it contains a complete, valid result.
      return $lines + dailyActivityValidate(summarizeRequest($endpoint, $payload, true), $required);
    } catch (JsonException | RuntimeException $error) {
      if ($retry === $maxRetries) {
        throw $error;
      }
      if ($error instanceof JsonException || $error instanceof UnexpectedValueException) {
        $payload['messages'][0]['content'] = rtrim($instructions) . "\n"
          . summarizeRead(__DIR__ . '/../prompt/daily-activity-retry.txt');
      }
      $delay = $retry + 1;
      fwrite(STDERR, "Daily activity generation failed. Retry {$delay}/{$maxRetries} in {$delay} second(s).\n");
      sleep($delay);
    }
  }
}

function dailyActivityValidate(string $response, array $required): array
{
  $response = trim($response);
  if (str_starts_with($response, "\xEF\xBB\xBF")) {
    $response = ltrim(substr($response, 3));
  }
  if (preg_match('/\A\x60{3}(?:json)?[ \t]*\R(.*?)\R\x60{3}\z/is', $response, $fence)) {
    $response = trim($fence[1]);
  }
  if ($response === '') {
    throw new UnexpectedValueException('LM Studio returned empty daily activity content');
  }
  $values = json_decode($response, true, 512, JSON_THROW_ON_ERROR);
  if (!is_array($values) || count($values) !== count($required)) {
    throw new UnexpectedValueException('Invalid daily activity JSON');
  }
  $lines = [];
  foreach ($required as $key => $label) {
    $value = $values[$key] ?? null;
    if (!is_string($value) || preg_match('/[\p{Cc}\p{Zl}\p{Zp}]/u', $value)) {
      throw new UnexpectedValueException("Invalid daily activity line: {$label}");
    }
    if (preg_match('/\A[\s\p{Zs}]*(?:\{\s*"|\[\s*[\{"])/u', $value)) {
      throw new UnexpectedValueException("Daily activity line contains source JSON: {$label}");
    }
    $value = dailyActivityRemoveMetadata($value);
    if ($value === '') {
      throw new UnexpectedValueException("Daily activity line is empty after removing source details: {$label}");
    }
    if (preg_match('/(?:です|でした|でしょう|ます|ました|ません|ましょう)(?:よね|か|ね|よ|が|し|ので|から)?[」』）)]*[\p{Zs}]*(?:[。．、！？!?]|\z)/u', $value)) {
      throw new UnexpectedValueException("Daily activity line uses a polite ending: {$label}");
    }
    $lines[$key] = $value;
  }
  return $lines;
}

function dailyActivityRemoveMetadata(string $text): string
{
  $digit = '[0-9０-９]';
  $date = "(?:{$digit}{4}[／/．.\\-－]{$digit}{1,2}[／/．.\\-－]{$digit}{1,2}"
    . "|(?:{$digit}{4}年[ \t　]*)?{$digit}{1,2}月[ \t　]*{$digit}{1,2}日"
    . "|{$digit}{1,2}[／/]{$digit}{1,2})";
  $time = "{$digit}{1,2}[:：]{$digit}{2}(?:[:：]{$digit}{2})?(?:Z|[+\\-]{$digit}{2}:?{$digit}{2})?";
  $pattern = "~(?:公開日|投稿日|配信日|記事の日付|日付)?[ \t　]*[:：]?[ \t　]*"
    . "(?<!{$digit}){$date}(?!{$digit})(?:[ \t　]*[（(][月火水木金土日](?:曜日)?[）)])?"
    . "(?:[T \t　]+{$time})?"
    . "|(?:公開時刻|投稿時刻|配信時刻)[ \t　]*[:：]?[ \t　]*{$time}~u";
  $text = preg_replace($pattern, '', $text);
  $text = preg_replace('~https?://[^\s　）)〉》」』、。]+~iu', '', $text);
  $text = preg_replace('/\A[\p{Zs}\s]*(?:[＃#][0-9０-９]+|第[0-9０-９]+回)(?:[\p{Zs}\s:：・\-―]+|$)/u', '', $text);
  $text = preg_replace('/[（(]\h*[）)]|[【\[]\h*[】\]]/u', '', $text);
  return preg_replace('/\A[\s\p{Zs}、。:：・\-―]+|[\s\p{Zs}]+\z/u', '', $text);
}

function dailyActivityMarkdown(DateTimeImmutable $date, array $lines, array $sources): string
{
  $weekday = ['', '月', '火', '水', '木', '金', '土', '日'][(int)$date->format('N')];
  $values = ['{{date}}' => $date->format('Y/m/d'), '{{weekday}}' => $weekday];
  foreach ($lines as $key => $line) {
    $plain = htmlspecialchars($line, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $values['{{' . $key . '}}'] = addcslashes($plain, "\\\x60*_[]");
    $values['{{' . $key . '_link}}'] = dailyActivityArticleLink($sources[$key]);
  }

  $template = summarizeRead(__DIR__ . '/../templates/daily_activity.md');
  return strtr(str_replace("\r\n", "\n", $template), $values);
}

function dailyActivityArticleLink(array $articles): string
{
  if (count($articles) !== 1) {
    return '';
  }
  $url = trim($articles[0]['url'] ?? '');
  if (!filter_var($url, FILTER_VALIDATE_URL) || !in_array(strtolower(parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true)) {
    return '';
  }
  $destination = strtr($url, ['(' => '%28', ')' => '%29', '<' => '%3C', '>' => '%3E', '\\' => '%5C']);
  return " [🔗]({$destination})";
}

function dailyActivitySplitMarkdown(string $markdown): array
{
  $prefix = '';
  if (str_starts_with($markdown, "\xEF\xBB\xBF")) {
    $prefix = substr($markdown, 0, 3);
    $markdown = substr($markdown, 3);
  }
  if (preg_match('/\A---[ \t]*\R.*?^---[ \t]*(?:\R|\z)/ms', $markdown, $frontMatter)) {
    $prefix .= $frontMatter[0];
    $markdown = substr($markdown, strlen($frontMatter[0]));
  }
  return [$prefix, $markdown];
}

function dailyActivityHasDate(string $markdown, DateTimeImmutable $date): bool
{
  [, $body] = dailyActivitySplitMarkdown($markdown);
  $month = $date->format('m') === $date->format('n') ? $date->format('m') : '0?' . $date->format('n');
  $day = $date->format('d') === $date->format('j') ? $date->format('d') : '0?' . $date->format('j');
  $pattern = '~^####[ \t]+' . $date->format('Y') . '/' . $month . '/' . $day
    . '(?:[ \t]*[（(][月火水木金土日][）)])?[ \t]*\r?$~mu';
  return preg_match($pattern, $body) === 1;
}

function dailyActivityPrepend(string $markdown, string $entry): string
{
  [$prefix, $body] = dailyActivitySplitMarkdown($markdown);
  $newline = str_contains($markdown, "\r\n") ? "\r\n" : "\n";
  if ($prefix !== '' && $prefix !== "\xEF\xBB\xBF") {
    $prefix = rtrim($prefix, "\r\n") . $newline . $newline;
  }
  return $prefix . str_replace("\n", $newline, $entry)
    . ($body === '' ? '' : $newline . $body);
}

function dailyActivitySave(string $destination, DateTimeImmutable $date, callable $generate): ?string
{
  $lockKey = PHP_OS_FAMILY === 'Windows' ? strtolower($destination) : $destination;
  $lock = fopen(sys_get_temp_dir() . '/onpu-daily-' . hash('sha256', $lockKey) . '.lock', 'c');
  if ($lock === false) {
    throw new RuntimeException('Cannot open the daily activity lock');
  }
  $temporary = null;
  try {
    if (!flock($lock, LOCK_EX)) {
      throw new RuntimeException('Cannot acquire the daily activity lock');
    }
    $existing = is_file($destination) ? summarizeRead($destination) : '';
    if (dailyActivityHasDate($existing, $date)) {
      return null;
    }

    $entry = $generate();
    // Include any edits that arrived while the model was generating the entry.
    clearstatcache(true, $destination);
    $existing = is_file($destination) ? summarizeRead($destination) : '';
    if (dailyActivityHasDate($existing, $date)) {
      return null;
    }
    $updated = dailyActivityPrepend($existing, $entry);
    $temporary = tempnam(dirname($destination), '.daily-');
    if ($temporary === false || file_put_contents($temporary, $updated) !== strlen($updated)) {
      throw new RuntimeException("Cannot write Markdown: {$destination}");
    }
    if (PHP_OS_FAMILY !== 'Windows') {
      $permissions = is_file($destination) ? fileperms($destination) : (0666 & ~umask());
      if ($permissions === false || !chmod($temporary, $permissions & 0777)) {
        throw new RuntimeException("Cannot set Markdown permissions: {$destination}");
      }
    }
    if (!rename($temporary, $destination)) {
      throw new RuntimeException("Cannot replace Markdown: {$destination}");
    }
    $temporary = null;
    return $entry;
  } finally {
    if (is_string($temporary)) {
      unlink($temporary);
    }
    fclose($lock);
  }
}
