<?php
declare(strict_types=1);

const APP_VERSION = '1.2.0';

/**
 * GitLab MR -> LLM review (по умолчанию DeepSeek).
 *
 * Ловит вебхук "Merge request events" и запускает ревью в выбранного
 * провайдера LLM, когда:
 *   - MR создан и он НЕ черновик (action=open, draft=false);
 *   - в MR добавлены коммиты (action=update, object_attributes.oldrev заполнен);
 *   - MR перестал быть черновиком (снят Draft:/WIP:/флаг draft).
 * Текст задачи берётся из описания MR (description).
 *
 * Результат публикуется комментарием в MR. Один и тот же комментарий
 * обновляется при каждом следующем прогоне (ищется по маркеру note_marker),
 * поэтому MR не зарастает дублями.
 *
 * Webhook: Settings -> Webhooks -> URL на этот файл, Trigger = "Merge request events",
 * Signing token = секрет в webhook_signing_token.
 *
 * Провайдер задаётся парой настроек 'ai_provider' (имя) + 'providers' (реестр).
 * Из коробки настроен только DeepSeek, но добавить любой OpenAI-совместимый
 * API (OpenAI, OpenRouter, Ollama, vLLM, свой шлюз) можно одной записью
 * в config.php, без правки кода.
 *
 * CLI:
 *   php gitlab-mr-review.php --project=42 --mr=17       принудительное ревью
 *   php gitlab-mr-review.php --project=42 --mr=17 --provider=openai
 *   php gitlab-mr-review.php --payload=f.json --dry-run  проверить решение, без сети
 *   php gitlab-mr-review.php --list-providers            показать провайдеров
 *   php gitlab-mr-review.php --help
 */

// ================================ CONFIG ================================

$CONFIG = [
    // ============================ LLM ============================
    // Кто делает ревью: имя записи из 'providers' ниже.
    'ai_provider' => (string) (getenv('AI_PROVIDER') ?: 'deepseek'),

    // Реестр провайдеров: 'имя' => параметры.
    //   driver   — протокол запроса; сейчас реализован 'openai_compatible'
    //              (POST {base_url}/chat/completions). Ему соответствуют
    //              DeepSeek, OpenAI, OpenRouter, Ollama, vLLM и т.п.
    //   label    — как провайдер называется в комментарии MR.
    //   api_key  — токен; пустой допустим при 'require_api_key' => false.
    //   model, max_tokens, timeout, temperature — параметры запроса.
    // Встроенный DeepSeek добавляется в default_providers(); здесь описываются
    // только дополнительные провайдеры (см. config.example.php).
    'providers' => [],

    // Устаревший формат: эти ключи продолжают работать и подставляются
    // в providers.deepseek, если там поле не задано. В новом конфиге
    // используйте 'providers'.
    'deepseek_api_key' => (string) (getenv('DEEPSEEK_API_KEY') ?: ''),
    'deepseek_base_url' => (string) (getenv('DEEPSEEK_BASE_URL') ?: 'https://api.deepseek.com'),
    'deepseek_model' => (string) (getenv('DEEPSEEK_MODEL') ?: 'deepseek-chat'),
    'deepseek_max_tokens' => 4000,
    'deepseek_timeout' => 300,

    // ===================== OMP harness и workspace =====================
    // Драйвер 'omp_cli' запускает omp как агента: checkout MR + инструменты.
    //   omp_bin       — имя из PATH или абсолютный путь.
    //   workspace_dir — каталог для checkout'ов; пусто — драйвер недоступен.
    //   mirror_dir    — кэш bare-клонов; пусто — <workspace_dir>/.mirrors.
    //   repo_url      — явный git URL (один проект/тесты); пусто — GitLab API.
    //   workspace_ttl — сколько секунд хранить брошенные checkout'ы (0 — вечно).
    'omp_bin' => (string) (getenv('OMP_BIN') ?: 'omp'),
    'workspace_dir' => (string) (getenv('OMP_WORKSPACE') ?: ''),
    'mirror_dir' => (string) (getenv('OMP_MIRRORS') ?: ''),
    'repo_url' => (string) (getenv('OMP_REPO_URL') ?: ''),
    'workspace_ttl' => 86400,

    // GitLab: токен с правами api (project/group access token или PAT бота)
    'gitlab_url' => (string) (getenv('GITLAB_URL') ?: 'https://gitlab.example.com'),
    'gitlab_token' => (string) (getenv('GITLAB_TOKEN') ?: ''),

    // Проверка подлинности вебхука (Settings -> Webhooks)
    'webhook_signing_token' => (string) (getenv('GITLAB_WEBHOOK_SIGNING_TOKEN') ?: ''),
    'webhook_legacy_secret' => (string) (getenv('GITLAB_WEBHOOK_SECRET') ?: ''),
    'webhook_max_skew' => 300,

    // Поведение
    'require_description' => true,   // без описания ревью не запускать
    'post_note' => true,             // публиковать результат в MR
    // Маркер не зависит от провайдера: при смене модели тот же комментарий
    // обновится, а не продублируется.
    'note_marker' => '<!-- deepseek-review -->',

    // Бюджет на diff (символы, не токены)
    'max_diff_chars' => 120000,
    'max_file_diff_chars' => 20000,

    'log_file' => __DIR__ . '/gitlab-mr-review.log',
    'seen_file' => __DIR__ . '/gitlab-mr-review-seen.json',
    'seen_limit' => 500,

    // Inline-замечания из машинного блока findings в ответе модели.
    'inline_comments' => true,
    'max_inline_comments' => 20,

    // Очередь: пусто — ревью выполняется в запросе вебхука (как раньше).
    // Задан каталог — вебхук только кладёт job, ревью делает --worker.
    'queue_dir' => (string) (getenv('REVIEW_QUEUE_DIR') ?: ''),
    'worker_poll_interval' => 5,
    'worker_max_jobs' => 0,      // 0 — без ограничения
    'job_retries' => 2,
    'queue_stale' => 3600,       // сек; .processing старше — вернуть в очередь
];

// Секреты лучше держать в отдельном файле (вне git):
// return ['gitlab_token' => '...', 'deepseek_api_key' => '...', ...];
$configFile = __DIR__ . '/config.php';
if (is_file($configFile)) {
    $override = require $configFile;
    if (!is_array($override)) {
        $message = 'config.php должен возвращать массив настроек';
        log_line($CONFIG, 'FATAL ' . $message);
        if (PHP_SAPI === 'cli') {
            fwrite(STDERR, 'Ошибка: ' . $message . "\n");
            exit(2);
        }
        respond(500, 'config error');
    }
    $CONFIG = array_merge($CONFIG, $override);
}

$CONFIG['ai_provider'] = trim((string) $CONFIG['ai_provider']) ?: 'deepseek';
// Реестр провайдеров: встроенный DeepSeek + всё, что добавлено в config.php.
$CONFIG['providers'] = resolve_providers($CONFIG);

// ================================ HELPERS ===============================

function log_line(array $cfg, string $line): void
{
    @file_put_contents(
        $cfg['log_file'],
        sprintf("[%s] %s\n", date('c'), $line),
        FILE_APPEND | LOCK_EX
    );
}

function respond(int $status, string $body = ''): void
{
    http_response_code($status);
    header('Content-Type: text/plain; charset=utf-8');
    if ($body !== '') {
        echo $body;
    }
    exit;
}

/**
 * Ответить 2xx и продолжить работу после того, как клиент получил ответ.
 * GitLab отключает вебхуки, которые отвечают медленно, поэтому отвечаем сразу.
 */
function respond_async(int $status, string $body = ''): void
{
    http_response_code($status);
    header('Content-Type: text/plain; charset=utf-8');
    header('Connection: close');
    if ($body !== '') {
        echo $body;
    }

    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();

        return;
    }

    ignore_user_abort(true);
    if (function_exists('litespeed_finish_request')) {
        litespeed_finish_request();

        return;
    }
    flush();
}

function request_header(string $name): string
{
    $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));

    return (string) ($_SERVER[$key] ?? '');
}

/**
 * Standard Webhooks: webhook-signature = "v1," . base64(hmac_sha256(key, "{id}.{ts}.{body}")),
 * key = base64_decode(signing_token без префикса "whsec_").
 */
function verify_signature(array $cfg, string $raw): bool
{
    $id = request_header('webhook-id');
    $ts = request_header('webhook-timestamp');
    $sig = request_header('webhook-signature');

    if ($id === '' || $ts === '' || $sig === '') {
        return false;
    }
    if (abs(time() - (int) $ts) > (int) $cfg['webhook_max_skew']) {
        return false;
    }

    $token = (string) $cfg['webhook_signing_token'];
    if (str_starts_with($token, 'whsec_')) {
        $token = substr($token, strlen('whsec_'));
    }
    $key = base64_decode($token, true);
    if ($key === false || $key === '') {
        return false;
    }

    $expected = 'v1,' . base64_encode(hash_hmac('sha256', $id . '.' . $ts . '.' . $raw, $key, true));

    foreach (explode(' ', $sig) as $candidate) {
        if (hash_equals($expected, trim($candidate))) {
            return true;
        }
    }

    return false;
}

function verify_legacy(array $cfg): bool
{
    $got = request_header('X-Gitlab-Token');

    return $got !== '' && hash_equals((string) $cfg['webhook_legacy_secret'], $got);
}

/**
 * GitLab повторяет доставку при таймауте/5xx — не делаем ревью дважды.
 */
function already_seen(array $cfg, string $id): bool
{
    if ($id === '') {
        return false;
    }

    $fp = @fopen($cfg['seen_file'], 'c+');
    if ($fp === false) {
        return false;
    }

    try {
        if (!flock($fp, LOCK_EX)) {
            return false;
        }

        $seen = [];
        $stat = fstat($fp);
        if ($stat !== false && $stat['size'] > 0) {
            $json = stream_get_contents($fp);
            $seen = is_string($json) ? (json_decode($json, true) ?: []) : [];
        }

        if (in_array($id, $seen, true)) {
            return true;
        }

        $seen[] = $id;
        $seen = array_slice($seen, -(int) $cfg['seen_limit']);

        rewind($fp);
        ftruncate($fp, 0);
        fwrite($fp, json_encode($seen, JSON_UNESCAPED_SLASHES));
        fflush($fp);

        return false;
    } finally {
        flock($fp, LOCK_UN);
        fclose($fp);
    }
}

/**
 * @return array{0:int, 1:string, 2:array<string,string>} [http code, body, headers]
 */
function http_request(string $method, string $url, array $headers = [], ?string $body = null, int $timeout = 60): array
{
    $ch = curl_init($url);
    if ($ch === false) {
        throw new RuntimeException('curl_init failed');
    }

    $opts = [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_ENCODING => '',
    ];
    if ($body !== null) {
        $opts[CURLOPT_POSTFIELDS] = $body;
    }

    $responseHeaders = [];
    $opts[CURLOPT_HEADERFUNCTION] = static function ($ch, string $line) use (&$responseHeaders): int {
        $parts = explode(':', $line, 2);
        if (count($parts) === 2) {
            $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
        }

        return strlen($line);
    };

    curl_setopt_array($ch, $opts);

    $raw = curl_exec($ch);
    if ($raw === false) {
        throw new RuntimeException(sprintf('curl %s %s: %s', $method, $url, curl_error($ch)));
    }

    return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), (string) $raw, $responseHeaders];
}

/**
 * @return array{0:mixed, 1:array<string,string>}
 */
function gitlab_request(array $cfg, string $method, string $path, array $query = [], ?array $jsonBody = null): array
{
    $url = rtrim((string) $cfg['gitlab_url'], '/') . '/api/v4' . $path;
    if ($query !== []) {
        $url .= '?' . http_build_query($query);
    }

    $headers = ['PRIVATE-TOKEN: ' . $cfg['gitlab_token'], 'Accept: application/json'];
    $body = null;
    if ($jsonBody !== null) {
        $headers[] = 'Content-Type: application/json';
        $body = json_encode($jsonBody, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    [$code, $raw, $headersOut] = http_request($method, $url, $headers, $body, 60);
    if ($code < 200 || $code >= 300) {
        throw new RuntimeException(sprintf(
            'GitLab API %s %s -> HTTP %d: %s',
            $method,
            $path,
            $code,
            mb_substr($raw, 0, 500)
        ));
    }

    return [json_decode($raw, true), $headersOut];
}

function gitlab_get(array $cfg, string $path, array $query = []): array
{
    [$data] = gitlab_request($cfg, 'GET', $path, $query);

    return is_array($data) ? $data : [];
}

function fetch_diffs_page(array $cfg, int $projectId, int $iid, string $endpoint): array
{
    $diffs = [];
    $page = 1;

    do {
        [$data, $headers] = gitlab_request(
            $cfg,
            'GET',
            sprintf('/projects/%d/merge_requests/%d/%s', $projectId, $iid, $endpoint),
            ['per_page' => 100, 'page' => $page]
        );
        if (!is_array($data)) {
            break;
        }
        foreach ($data as $item) {
            if (is_array($item)) {
                $diffs[] = $item;
            }
        }
        $next = (int) ($headers['x-next-page'] ?? 0);
        $page = $next > 0 ? $next : 0;
    } while ($page > 0 && $page <= 20);

    return $diffs;
}

/**
 * Diff MR: сначала /diffs (новый endpoint), при 404 — /changes (старый).
 */
function fetch_diffs(array $cfg, int $projectId, int $iid): array
{
    try {
        return fetch_diffs_page($cfg, $projectId, $iid, 'diffs');
    } catch (RuntimeException $e) {
        log_line($cfg, 'diffs endpoint failed, fallback to changes: ' . $e->getMessage());
        $data = gitlab_get($cfg, sprintf('/projects/%d/merge_requests/%d/changes', $projectId, $iid));
        $changes = $data['changes'] ?? [];

        return is_array($changes) ? $changes : [];
    }
}

function is_draft_title(string $title): bool
{
    return (bool) preg_match('/^\s*(?:\[|\()?\s*(?:draft|wip)\b/i', $title);
}

function is_draft(array $mr): bool
{
    if (!empty($mr['draft']) || !empty($mr['work_in_progress'])) {
        return true;
    }

    return is_draft_title((string) ($mr['title'] ?? ''));
}

/**
 * Решение по вебхуку: запускать ли ревью и почему.
 *
 * @return array{0:bool, 1:string}
 */
function decide(array $payload, array $cfg): array
{
    if (($payload['object_kind'] ?? '') !== 'merge_request') {
        return [false, 'not a merge request event'];
    }

    $mr = $payload['object_attributes'] ?? [];
    if (!is_array($mr)) {
        return [false, 'no object_attributes'];
    }

    $action = (string) ($mr['action'] ?? '');
    $state = (string) ($mr['state'] ?? 'opened');
    if ($state !== 'opened') {
        return [false, 'state=' . $state];
    }

    $changes = $payload['changes'] ?? [];
    $changes = is_array($changes) ? $changes : [];

    // Коммиты добавили: у update-события появляется oldrev.
    $commitsPushed = !empty($mr['oldrev']) || isset($changes['oldrev']);

    // Черновик сняли.
    $becameReady = false;
    foreach (['draft', 'work_in_progress'] as $key) {
        if (
            isset($changes[$key]) && is_array($changes[$key])
            && empty($changes[$key]['current']) && !empty($changes[$key]['previous'])
        ) {
            $becameReady = true;
        }
    }
    if (isset($changes['title']) && is_array($changes['title'])) {
        $before = (string) ($changes['title']['previous'] ?? '');
        $after = (string) ($changes['title']['current'] ?? '');
        if (is_draft_title($before) && !is_draft_title($after)) {
            $becameReady = true;
        }
    }

    if (is_draft($mr)) {
        return [false, 'draft'];
    }

    $triggers = [];
    if ($action === 'open') {
        $triggers[] = 'created';
    }
    if ($commitsPushed) {
        $triggers[] = 'commits';
    }
    if ($becameReady) {
        $triggers[] = 'ready';
    }

    if ($triggers === []) {
        return [false, 'action=' . $action . ' (без новых коммитов)'];
    }

    return [true, implode('+', $triggers)];
}

/**
 * @return array{0:string, 1:string} [system prompt, user prompt]
 */
function build_prompt(array $cfg, array $mr, array $diffs): array
{
    $task = trim((string) ($mr['description'] ?? ''));
    $title = (string) ($mr['title'] ?? '');
    $source = (string) ($mr['source_branch'] ?? '');
    $target = (string) ($mr['target_branch'] ?? '');
    $author = (string) ($mr['author']['username'] ?? '');
    $url = (string) ($mr['web_url'] ?? '');

    $system = <<<'TXT'
Ты — senior-ревьюер кода. Тебе дают описание задачи и diff merge request'а.
Определи, решает ли diff поставленную задачу, и найди проблемы.

Требования к ответу:
- Пиши по-русски, в Markdown, не длиннее ~700 слов.
- Первая строка: "**Вердикт:** ..." — одно из: "соответствует задаче", "соответствует с замечаниями", "не соответствует задаче", "недостаточно данных".
- Разделы: "Соответствие задаче", "Ошибки и риски", "Безопасность", "Стиль и поддерживаемость", "Тесты".
- Каждое замечание — с файлом (и строкой из diff, если видно) и конкретным предложением, что изменить.
- Не пересказывай diff и не переписывай весь код: только то, что требует внимания.
- Если в описании нет требований — скажи это в "Соответствие задаче" и оцени по общим критериям.
- В самом конце ответа добавь машинный блок находок (он не попадёт в комментарий):
  <!-- findings -->
  [{"file":"путь/из/diff","line":42,"side":"new","severity":"bug","body":"что исправить"}]
  <!-- /findings -->
  Требования: валидный JSON-массив; file — путь ровно как в diff; line — номер строки
  в новой версии (side="new") или старой (side="old"); severity — bug, security, style или test;
  body — короткое замечание по-русски, без заголовков. Нет замечаний — [].
TXT;

    $lines = [];
    $lines[] = '# Merge request';
    $lines[] = '- Заголовок: ' . ($title !== '' ? $title : '(без заголовка)');
    $lines[] = '- Ветки: ' . $source . ' -> ' . $target;
    $lines[] = '- Автор: ' . ($author !== '' ? $author : 'неизвестен');
    if ($url !== '') {
        $lines[] = '- URL: ' . $url;
    }
    $lines[] = '';
    $lines[] = '# Задача (описание MR)';
    $lines[] = $task !== '' ? $task : '(описание пустое)';
    $lines[] = '';
    $lines[] = '# Diff';

    $budget = (int) $cfg['max_diff_chars'];
    $perFile = (int) $cfg['max_file_diff_chars'];
    $used = 0;
    $shown = 0;
    $truncated = false;

    foreach ($diffs as $diff) {
        if (!is_array($diff)) {
            continue;
        }

        $path = (string) ($diff['new_path'] ?? $diff['old_path'] ?? '?');
        $flags = [];
        if (!empty($diff['new_file'])) {
            $flags[] = 'новый';
        }
        if (!empty($diff['deleted_file'])) {
            $flags[] = 'удалён';
        }
        if (!empty($diff['renamed_file'])) {
            $flags[] = 'переименован';
        }

        $header = '## ' . $path . ($flags !== [] ? ' (' . implode(', ', $flags) . ')' : '');
        $patch = (string) ($diff['diff'] ?? '');

        if ($patch === '') {
            $lines[] = $header . "\n(бинарный файл или diff недоступен)";
            continue;
        }
        if (mb_strlen($patch) > $perFile) {
            $patch = mb_substr($patch, 0, $perFile) . "\n... [diff обрезан]";
        }
        if ($used + mb_strlen($patch) > $budget) {
            $truncated = true;
            break;
        }

        $used += mb_strlen($patch);
        $shown++;
        $lines[] = $header;
        $lines[] = "```diff\n" . $patch . "\n```";
    }

    if ($truncated) {
        $lines[] = sprintf('_Diff обрезан: показаны %d из %d файлов (лимит %d символов)._', $shown, count($diffs), $budget);
    }
    if ($shown === 0) {
        $lines[] = $diffs === []
            ? '(изменений нет)'
            : '(текстовый diff не получен: только бинарные файлы или пустые патчи)';
    }

    return [$system, implode("\n", $lines)];
}

// ============================ FINDINGS ============================

/**
 * Вырезать машинный блок findings из ответа модели.
 *
 * @return array{0:string, 1:list<array{file:string, line:int, side:string, severity:string, body:string}>}
 */
function extract_findings(string $review): array
{
    $findings = [];
    $pattern = '~<!--\s*findings\s*-->(.*?)<!--\s*/findings\s*-->~s';

    if (preg_match($pattern, $review, $match) === 1) {
        $raw = trim((string) $match[1]);
        $review = trim((string) preg_replace($pattern, '', $review));
        $decoded = json_decode($raw, true);

        foreach (is_array($decoded) ? $decoded : [] as $item) {
            if (!is_array($item)) {
                continue;
            }
            $file = ltrim(trim((string) ($item['file'] ?? '')), '/');
            $line = (int) ($item['line'] ?? 0);
            $body = trim((string) ($item['body'] ?? ''));
            if ($file === '' || $line <= 0 || $body === '') {
                continue;
            }
            $side = (string) ($item['side'] ?? 'new') === 'old' ? 'old' : 'new';
            $severity = (string) ($item['severity'] ?? 'note');
            if (!in_array($severity, ['bug', 'security', 'style', 'test'], true)) {
                $severity = 'note';
            }
            $findings[] = [
                'file' => $file,
                'line' => $line,
                'side' => $side,
                'severity' => $severity,
                'body' => mb_substr($body, 0, 4000),
            ];
        }
    }

    return [$review, $findings];
}

/**
 * Строки diff, к которым можно привязать inline-замечание.
 *
 * @param array<mixed> $diffs
 * @return array<string, array{new: array<int, bool>, old: array<int, bool>}>
 */
function diff_line_map(array $diffs): array
{
    $map = [];

    foreach ($diffs as $diff) {
        if (!is_array($diff)) {
            continue;
        }
        $path = (string) ($diff['new_path'] ?? $diff['old_path'] ?? '');
        if ($path === '') {
            continue;
        }
        $map[$path] ??= ['new' => [], 'old' => []];
        $newLine = 0;
        $oldLine = 0;

        foreach (preg_split('/\R/', (string) ($diff['diff'] ?? '')) ?: [] as $line) {
            if (preg_match('/^@@ -(\d+)(?:,\d+)? \+(\d+)(?:,\d+)? @@/', $line, $m) === 1) {
                $oldLine = (int) $m[1];
                $newLine = (int) $m[2];
                continue;
            }
            if ($line === '' || $line[0] === '\\' || ($newLine === 0 && $oldLine === 0)) {
                continue;
            }
            $first = $line[0];
            if ($first === '+') {
                $map[$path]['new'][$newLine] = true;
                $newLine++;
            } elseif ($first === '-') {
                $map[$path]['old'][$oldLine] = true;
                $oldLine++;
            } elseif ($first === ' ') {
                $map[$path]['new'][$newLine] = true;
                $map[$path]['old'][$oldLine] = true;
                $newLine++;
                $oldLine++;
            }
        }
    }

    return $map;
}

/**
 * Маркер inline-замечаний, производный от note_marker.
 *
 * @param array<string, mixed> $cfg
 */
function inline_marker(array $cfg): string
{
    $marker = (string) ($cfg['note_marker'] ?? '');
    if ($marker === '') {
        return '<!-- review-inline -->';
    }
    $inline = preg_replace('/\s*-->/', '-inline -->', $marker, 1);

    return is_string($inline) ? $inline : $marker;
}

/**
 * Существующие inline-заметки бота: "path:line:side" => [discussionId, noteId].
 *
 * @param array<string, mixed> $cfg
 * @return array<string, array{0:string, 1:int}>
 */
function inline_notes_index(array $cfg, int $projectId, int $iid, string $marker): array
{
    $index = [];
    $path = sprintf('/projects/%d/merge_requests/%d/discussions', $projectId, $iid);
    $page = 1;

    do {
        [$discussions, $headers] = gitlab_request($cfg, 'GET', $path, [
            'per_page' => 100,
            'page' => $page,
        ]);
        if (!is_array($discussions)) {
            break;
        }
        foreach ($discussions as $discussion) {
            if (!is_array($discussion)) {
                continue;
            }
            $discussionId = (string) ($discussion['id'] ?? '');
            foreach ((array) ($discussion['notes'] ?? []) as $note) {
                if (!is_array($note) || !str_contains((string) ($note['body'] ?? ''), $marker)) {
                    continue;
                }
                $position = is_array($note['position'] ?? null) ? $note['position'] : [];
                $file = (string) ($position['new_path'] ?? $position['old_path'] ?? '');
                $line = (int) ($position['new_line'] ?? $position['old_line'] ?? 0);
                $side = isset($position['new_line']) ? 'new' : 'old';
                if ($file !== '' && $line > 0 && $discussionId !== '') {
                    $index[$file . ':' . $line . ':' . $side] = [$discussionId, (int) ($note['id'] ?? 0)];
                }
            }
        }
        $next = (int) ($headers['x-next-page'] ?? 0);
        $page = $next > 0 ? $next : 0;
    } while ($page > 0 && $page <= 20);

    return $index;
}

/**
 * Опубликовать findings как inline-замечания; существующие — обновить.
 *
 * @param array<string, mixed> $cfg
 * @param array<string, mixed> $mr
 * @param array<mixed> $diffs
 * @param list<array{file:string, line:int, side:string, severity:string, body:string}> $findings
 */
function post_inline_findings(array $cfg, int $projectId, int $iid, array $mr, array $diffs, array $findings): void
{
    if (!(bool) ($cfg['inline_comments'] ?? true) || $findings === []) {
        return;
    }

    $refs = is_array($mr['diff_refs'] ?? null) ? $mr['diff_refs'] : [];
    $baseSha = (string) ($refs['base_sha'] ?? '');
    $headSha = (string) ($refs['head_sha'] ?? ($mr['sha'] ?? ''));
    $startSha = (string) ($refs['start_sha'] ?? $baseSha);
    if ($baseSha === '' || $headSha === '') {
        log_line($cfg, 'inline: пропуск — в MR нет diff_refs.base_sha/head_sha');

        return;
    }

    $map = diff_line_map($diffs);
    $marker = inline_marker($cfg);
    $existing = inline_notes_index($cfg, $projectId, $iid, $marker);
    $limit = max(0, (int) ($cfg['max_inline_comments'] ?? 20));
    $posted = 0;
    $updated = 0;
    $skipped = 0;

    $discussionsPath = sprintf('/projects/%d/merge_requests/%d/discussions', $projectId, $iid);

    foreach ($findings as $finding) {
        if ($limit > 0 && ($posted + $updated) >= $limit) {
            break;
        }
        $file = $finding['file'];
        $line = $finding['line'];
        $side = $finding['side'];

        if (!isset($map[$file]['new'][$line]) && !isset($map[$file]['old'][$line])) {
            $skipped++;
            continue;
        }
        if (!isset($map[$file][$side][$line])) {
            $side = $side === 'new' ? 'old' : 'new';
        }
        if (!isset($map[$file][$side][$line])) {
            $skipped++;
            continue;
        }

        $body = sprintf('**[%s]** %s', $finding['severity'], $finding['body'])
            . "\n\n" . $marker;
        $key = $file . ':' . $line . ':' . $side;

        try {
            if (isset($existing[$key])) {
                [$discussionId, $noteId] = $existing[$key];
                gitlab_request($cfg, 'PUT', sprintf(
                    '%s/%s/notes/%d',
                    $discussionsPath,
                    rawurlencode($discussionId),
                    $noteId
                ), [], ['body' => $body]);
                $updated++;
                continue;
            }

            $position = [
                'base_sha' => $baseSha,
                'head_sha' => $headSha,
                'start_sha' => $startSha,
                'position_type' => 'text',
                'new_path' => $file,
                'old_path' => $file,
            ];
            if ($side === 'new') {
                $position['new_line'] = $line;
            } else {
                $position['old_line'] = $line;
            }

            gitlab_request($cfg, 'POST', $discussionsPath, [], [
                'body' => $body,
                'position' => $position,
            ]);
            $posted++;
        } catch (Throwable $e) {
            $skipped++;
            log_line($cfg, sprintf('inline %s:%d: %s', $file, $line, $e->getMessage()));
        }
    }

    log_line($cfg, sprintf(
        'inline done: posted=%d updated=%d skipped=%d of %d',
        $posted,
        $updated,
        $skipped,
        count($findings)
    ));
}

/**
 * Встроенные провайдеры. Пока настроен только DeepSeek: остальные
 * добавляются в config.php через 'providers', без изменения кода.
 *
 * @return array<string, array<string, mixed>>
 */
function default_providers(): array
{
    return [
        'deepseek' => [
            'driver' => 'openai_compatible',
            'label' => 'DeepSeek',
            'api_key' => (string) (getenv('DEEPSEEK_API_KEY') ?: ''),
            'base_url' => (string) (getenv('DEEPSEEK_BASE_URL') ?: 'https://api.deepseek.com'),
            'model' => (string) (getenv('DEEPSEEK_MODEL') ?: 'deepseek-chat'),
            'max_tokens' => 4000,
            'timeout' => 300,
        ],
        'omp' => [
            'driver' => 'omp_cli',
            'label' => 'OMP',
            'model' => '',               // пусто — модель omp по умолчанию
            'timeout' => 600,
            'tools' => 'read,grep,glob,lsp',
            'max_time' => '10m',
            'max_cost' => 0,             // USD; 0 — без ограничения
            'extensions' => false,       // true — разрешить расширения из ~/.omp
            'args' => [],                // доп. аргументы omp (массив строк)
        ],
    ];
}

/**
 * Собирает итоговый реестр: встроенные провайдеры + пользовательские.
 * Устаревшие ключи deepseek_* применяются к deepseek как значения по умолчанию,
 * поэтому config.php старого формата продолжает работать.
 *
 * @param array<string, mixed> $cfg
 * @return array<string, array<string, mixed>>
 */
function resolve_providers(array $cfg): array
{
    $providers = default_providers();

    $legacy = [
        'api_key' => 'deepseek_api_key',
        'base_url' => 'deepseek_base_url',
        'model' => 'deepseek_model',
        'max_tokens' => 'deepseek_max_tokens',
        'timeout' => 'deepseek_timeout',
    ];
    foreach ($legacy as $field => $key) {
        $value = $cfg[$key] ?? null;
        if ($value !== null && $value !== '') {
            $providers['deepseek'][$field] = $value;
        }
    }

    $custom = $cfg['providers'] ?? [];
    foreach (is_array($custom) ? $custom : [] as $name => $provider) {
        if (!is_array($provider)) {
            continue;
        }
        $name = (string) $name;
        $providers[$name] = array_merge(
            $providers[$name] ?? [
                'driver' => 'openai_compatible',
                'label' => $name,
                'api_key' => '',
                'base_url' => '',
                'model' => '',
                'max_tokens' => 4000,
                'timeout' => 300,
            ],
            $provider
        );
    }

    return $providers;
}

/**
 * Драйверы (протоколы) общения с API модели.
 * Сигнатура драйвера: fn(array $provider, string $system, string $user): string.
 *
 * Для API с несовместимым протоколом (например, Anthropic Messages API)
 * добавьте сюда запись и функцию рядом с llm_openai_compatible().
 *
 * @return array<string, string>
 */
function llm_drivers(): array
{
    return [
        'openai_compatible' => 'llm_openai_compatible',
        'omp_cli' => 'llm_omp_cli',
    ];
}

/**
 * Настройки выбранного провайдера с проверкой обязательных полей.
 *
 * @param array<string, mixed> $cfg
 * @return array<string, mixed>
 */
function active_provider(array $cfg, ?string $name = null): array
{
    $name = $name ?? (string) ($cfg['ai_provider'] ?? 'deepseek');
    $providers = is_array($cfg['providers'] ?? null) ? $cfg['providers'] : [];

    if (!isset($providers[$name]) || !is_array($providers[$name])) {
        throw new RuntimeException(sprintf(
            'Провайдер "%s" не настроен. Доступны: %s',
            $name,
            implode(', ', array_keys($providers)) ?: '(ни одного)'
        ));
    }

    $p = $providers[$name];
    $driver = (string) ($p['driver'] ?? 'openai_compatible');
    $drivers = llm_drivers();
    if (!isset($drivers[$driver])) {
        throw new RuntimeException(sprintf(
            'У провайдера "%s" неизвестный driver "%s". Доступны: %s',
            $name,
            $driver,
            implode(', ', array_keys($drivers))
        ));
    }

    // CLI-драйверу не нужны base_url/model/api_key: их задаёт сам omp.
    $isCli = $driver === 'omp_cli';
    $baseUrl = trim((string) ($p['base_url'] ?? ''));
    $model = trim((string) ($p['model'] ?? ''));
    if (!$isCli && $baseUrl === '') {
        throw new RuntimeException(sprintf('У провайдера "%s" не задан base_url', $name));
    }
    if (!$isCli && $model === '') {
        throw new RuntimeException(sprintf('У провайдера "%s" не задан model', $name));
    }

    $apiKey = (string) ($p['api_key'] ?? '');
    $requireKey = (bool) ($p['require_api_key'] ?? true);
    if ($apiKey === '' && $requireKey && !$isCli) {
        throw new RuntimeException(sprintf('У провайдера "%s" не задан api_key', $name));
    }

    $label = (string) ($p['label'] ?? '');

    // Дополнительные HTTP-заголовки провайдера (например, x-opencode-session).
    $headers = [];
    foreach ((array) ($p['headers'] ?? []) as $headerName => $headerValue) {
        if (!is_string($headerName) || !preg_match('/^[A-Za-z0-9-]+$/', $headerName)) {
            throw new RuntimeException(sprintf(
                'У провайдера "%s" некорректное имя HTTP-заголовка: %s',
                $name,
                is_scalar($headerName) ? (string) $headerName : gettype($headerName)
            ));
        }
        if (!is_scalar($headerValue)) {
            throw new RuntimeException(sprintf(
                'У провайдера "%s" заголовок "%s" должен быть строкой',
                $name,
                $headerName
            ));
        }
        $headers[$headerName] = str_replace(["\r", "\n"], '', (string) $headerValue);
    }

    // array_merge сохраняет специфичные для драйвера ключи (tools, args, ...).
    return array_merge($p, [
        'name' => $name,
        'label' => $label !== '' ? $label : $name,
        'driver' => $driver,
        'api_key' => $apiKey,
        'base_url' => rtrim($baseUrl, '/'),
        'model' => $model !== '' ? $model : 'default',
        'max_tokens' => max(1, (int) ($p['max_tokens'] ?? 4000)),
        'timeout' => max(1, (int) ($p['timeout'] ?? 300)),
        'temperature' => (float) ($p['temperature'] ?? 0.2),
        'require_api_key' => $requireKey,
        'headers' => $headers,
    ]);
}

/**
 * Имя провайдера для текста комментария. В отличие от active_provider()
 * не проверяет настройки: используется, когда запрос ещё не отправлялся.
 *
 * @param array<string, mixed> $cfg
 */
function provider_label(array $cfg, ?string $name = null): string
{
    $name = $name ?? (string) ($cfg['ai_provider'] ?? 'deepseek');
    $provider = $cfg['providers'][$name] ?? null;
    $label = is_array($provider) ? (string) ($provider['label'] ?? '') : '';

    return $label !== '' ? $label : $name;
}

/**
 * OpenAI-совместимый транспорт: POST {base_url}/chat/completions.
 * Так работают DeepSeek, OpenAI, OpenRouter, Ollama, vLLM и большинство шлюзов.
 *
 * @param array<string, mixed> $provider
 */
function llm_openai_compatible(array $provider, string $system, string $user, array $context = []): string
{
    $url = (string) $provider['base_url'];
    if (!preg_match('#/chat/completions/?$#', $url)) {
        $url = rtrim($url, '/') . '/chat/completions';
    }

    $payload = [
        'model' => (string) $provider['model'],
        'messages' => [
            ['role' => 'system', 'content' => $system],
            ['role' => 'user', 'content' => $user],
        ],
        'temperature' => (float) $provider['temperature'],
        'max_tokens' => (int) $provider['max_tokens'],
        'stream' => false,
    ];

    $body = json_encode(
        $payload,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
    );

    $headers = ['Content-Type: application/json'];
    if ((string) $provider['api_key'] !== '') {
        $headers[] = 'Authorization: Bearer ' . $provider['api_key'];
    }
    foreach ((array) ($provider['headers'] ?? []) as $headerName => $headerValue) {
        $headers[] = $headerName . ': ' . $headerValue;
    }

    [$code, $raw] = http_request('POST', $url, $headers, (string) $body, (int) $provider['timeout']);

    $data = json_decode($raw, true);

    if ($code < 200 || $code >= 300) {
        $message = is_array($data)
            ? (string) ($data['error']['message'] ?? $raw)
            : $raw;
        throw new RuntimeException(sprintf(
            '%s HTTP %d: %s',
            (string) $provider['label'],
            $code,
            mb_substr($message, 0, 500)
        ));
    }

    $content = $data['choices'][0]['message']['content'] ?? null;

    // Некоторые провайдеры отдают content массивом частей.
    if (is_array($content)) {
        $parts = [];
        foreach ($content as $part) {
            if (is_string($part)) {
                $parts[] = $part;
            } elseif (is_array($part) && is_string($part['text'] ?? null)) {
                $parts[] = $part['text'];
            }
        }
        $content = implode('', $parts);
    }

    if (!is_string($content) || trim($content) === '') {
        throw new RuntimeException((string) $provider['label'] . ' вернул пустой ответ');
    }

    return trim($content);
}

// ========================= OMP / GIT WORKSPACE =========================

/**
 * Абсолютный путь, существующий каталог (создаётся при необходимости).
 */
function ensure_dir(string $path): string
{
    $path = trim($path);
    $absolute = str_starts_with($path, '/') || preg_match('#^[A-Za-z]:[\\\\/]#', $path) === 1;
    if ($path === '' || !$absolute) {
        throw new RuntimeException('нужен абсолютный путь к каталогу: ' . ($path !== '' ? $path : '(пусто)'));
    }
    if (!is_dir($path) && !@mkdir($path, 0770, true) && !is_dir($path)) {
        throw new RuntimeException('не удалось создать каталог: ' . $path);
    }

    return realpath($path) ?: $path;
}

/**
 * Лежит ли путь внутри каталога (для предупреждения о docroot).
 */
function path_inside(string $path, string $root): bool
{
    $normalize = static function (string $value): string {
        $value = rtrim(str_replace('\\', '/', $value), '/');

        return PHP_OS_FAMILY === 'Windows' ? strtolower($value) : $value;
    };
    $path = $normalize($path);
    $root = $normalize($root);

    return $path === $root || str_starts_with($path . '/', $root . '/');
}

/**
 * Рекурсивно удалить каталог, не переходя по симлинкам.
 */
function remove_tree(string $path): void
{
    if (!is_dir($path) || is_link($path)) {
        @unlink($path);

        return;
    }
    $items = @scandir($path);
    if ($items === false) {
        @rmdir($path);

        return;
    }
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $full = $path . DIRECTORY_SEPARATOR . $item;
        if (is_dir($full) && !is_link($full)) {
            remove_tree($full);
        } else {
            @unlink($full);
        }
    }
    @rmdir($path);
}

/**
 * Найти исполняемый файл по имени в PATH или по абсолютному пути.
 */
function resolve_executable(string $bin): ?string
{
    $bin = trim($bin);
    if ($bin === '') {
        return null;
    }
    $hasDir = str_contains($bin, '/') || str_contains($bin, '\\');
    if ($hasDir) {
        return is_file($bin) && is_executable($bin) ? (realpath($bin) ?: $bin) : null;
    }

    $suffixes = PHP_OS_FAMILY === 'Windows' ? ['.exe', '.cmd', '.bat', ''] : [''];
    foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $dir) {
        if ($dir === '') {
            continue;
        }
        foreach ($suffixes as $suffix) {
            $candidate = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . $bin . $suffix;
            if (is_file($candidate) && is_executable($candidate)) {
                return $candidate;
            }
        }
    }

    return null;
}

/**
 * Запуск процесса без shell: argv-массив, необязательные stdin/env/таймаут.
 * stdin пишется до чтения, stdout/stderr идут в файлы — без pipe-deadlock.
 *
 * @param list<string> $argv
 * @param array<string,string> $env
 * @return array{0:int, 1:string, 2:string, 3:float} [код, stdout, stderr, секунды]
 */
function proc_run(array $argv, ?string $cwd = null, ?string $stdin = null, array $env = [], int $timeout = 0): array
{
    // stdout/stderr — в файлы: stream_select с pipe на Windows игнорирует
    // таймаут и блокируется до EOF, а неблокирующий pipe не работает.
    $outFile = tempnam(sys_get_temp_dir(), 'gmr-out-');
    $errFile = tempnam(sys_get_temp_dir(), 'gmr-err-');
    if ($outFile === false || $errFile === false) {
        throw new RuntimeException('не удалось создать временные файлы для процесса');
    }

    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['file', $outFile, 'w'],
        2 => ['file', $errFile, 'w'],
    ];
    $started = microtime(true);
    $process = @proc_open(
        $argv,
        $descriptors,
        $pipes,
        $cwd,
        $env === [] ? null : array_merge(getenv(), $env)
    );
    if (!is_resource($process)) {
        @unlink($outFile);
        @unlink($errFile);

        throw new RuntimeException('не удалось запустить: ' . implode(' ', $argv));
    }

    // Промпт пишем целиком до чтения вывода: omp читает stdin до первого
    // ответа, а неблокирующий режим pipe на Windows не работает.
    if ($stdin !== null && is_resource($pipes[0])) {
        $offset = 0;
        $length = strlen($stdin);
        while ($offset < $length) {
            $written = @fwrite($pipes[0], substr($stdin, $offset, 65536));
            if ($written === false || $written === 0) {
                break;
            }
            $offset += $written;
        }
    }
    if (is_resource($pipes[0])) {
        fclose($pipes[0]);
    }

    $exitCode = -1;
    $timedOut = false;

    while (true) {
        $status = proc_get_status($process);
        if (!$status['running']) {
            $exitCode = (int) ($status['exitcode'] ?? -1);
            break;
        }
        if ($timeout > 0 && (microtime(true) - $started) > $timeout) {
            $timedOut = true;
            proc_terminate($process, 9);
            break;
        }
        usleep(10000);
    }

    $closed = proc_close($process);
    if (!$timedOut && $exitCode < 0 && $closed >= 0) {
        $exitCode = $closed;
    }

    $stdout = (string) @file_get_contents($outFile);
    $stderr = (string) @file_get_contents($errFile);
    @unlink($outFile);
    @unlink($errFile);

    if ($timedOut) {
        $code = -1;
        $stderr .= "\nтаймаут процесса: " . $timeout . ' с';
    } else {
        $code = $exitCode;
    }

    return [$code, $stdout, $stderr, microtime(true) - $started];
}

/**
 * Git в неинтерактивном режиме. Токен передаётся через env, а не в URL:
 * он не попадает в ps, argv и .git/config.
 *
 * @param list<string> $args
 * @param array<string, mixed> $cfg
 * @return array{0:int, 1:string, 2:string, 3:float}
 */
function git_run(array $cfg, array $args, ?string $cwd = null, int $timeout = 300): array
{
    $env = ['GIT_TERMINAL_PROMPT' => '0'];
    $token = trim((string) ($cfg['gitlab_token'] ?? ''));
    if ($token !== '') {
        $env['GIT_CONFIG_COUNT'] = '1';
        $env['GIT_CONFIG_KEY_0'] = 'http.extraHeader';
        $env['GIT_CONFIG_VALUE_0'] = 'Authorization: Basic ' . base64_encode('oauth2:' . $token);
    }

    $result = proc_run(array_merge(['git'], $args), $cwd, null, $env, $timeout);
    if ($result[0] !== 0) {
        $detail = trim($result[2] !== '' ? $result[2] : $result[1]);

        throw new RuntimeException(sprintf(
            'git %s: код %d: %s',
            implode(' ', array_slice($args, 0, 4)),
            $result[0],
            mb_substr($detail, 0, 500)
        ));
    }

    return $result;
}

/**
 * Git URL проверяемого проекта: явный repo_url или GitLab API.
 *
 * @param array<string, mixed> $cfg
 */
function repo_url(array $cfg, int $projectId): string
{
    $override = trim((string) ($cfg['repo_url'] ?? ''));
    if ($override !== '') {
        return $override;
    }

    $project = gitlab_get($cfg, '/projects/' . $projectId);
    $url = trim((string) ($project['http_url_to_repo'] ?? ''));
    if ($url !== '') {
        return $url;
    }
    $path = trim((string) ($project['path_with_namespace'] ?? ''));
    if ($path === '') {
        throw new RuntimeException('не удалось определить git URL проекта ' . $projectId);
    }

    return rtrim((string) $cfg['gitlab_url'], '/') . '/' . $path . '.git';
}

/**
 * Каталог bare-клонов: mirror_dir или <workspace_dir>/.mirrors.
 *
 * @param array<string, mixed> $cfg
 */
function mirror_root(array $cfg): string
{
    $root = ensure_dir((string) ($cfg['workspace_dir'] ?? ''));
    $mirror = trim((string) ($cfg['mirror_dir'] ?? ''));

    return $mirror !== '' ? ensure_dir($mirror) : ensure_dir($root . '/.mirrors');
}

/**
 * Удалить checkout и его запись в mirror.
 *
 * @param array<string, mixed> $cfg
 */
function git_remove_worktree(array $cfg, string $mirror, string $worktree): void
{
    try {
        git_run($cfg, ['--git-dir', $mirror, 'worktree', 'remove', '--force', $worktree], null, 60);
    } catch (Throwable $e) {
        // checkout мог быть уже удалён или создать его не успели
    }
    if (is_dir($worktree)) {
        remove_tree($worktree);
    }
    try {
        git_run($cfg, ['--git-dir', $mirror, 'worktree', 'prune'], null, 60);
    } catch (Throwable $e) {
        // prune не критичен
    }
}

/**
 * Удалить checkout'ы, брошенные дольше workspace_ttl секунд.
 *
 * @param array<string, mixed> $cfg
 */
function sweep_workspaces(array $cfg, string $root): void
{
    $ttl = (int) ($cfg['workspace_ttl'] ?? 0);
    if ($ttl <= 0) {
        return;
    }
    $cutoff = time() - $ttl;
    foreach (glob($root . '/*/mr-*', GLOB_ONLYDIR) ?: [] as $dir) {
        $mtime = @filemtime($dir);
        if ($mtime !== false && $mtime < $cutoff) {
            log_line($cfg, 'workspace: удаляю просроченный ' . $dir);
            remove_tree($dir);
        }
    }
}

/**
 * Подготовить checkout MR: mirror-клон, fetch, worktree на нужный SHA.
 * Все операции с mirror сериализованы flock-ом; сам checkout живёт вне lock.
 *
 * @param array<string, mixed> $cfg
 * @param array<string, mixed> $mr
 * @return array{0:string, 1:string} [worktree, mirror]
 */
function prepare_workspace(array $cfg, int $projectId, int $iid, array $mr): array
{
    $root = ensure_dir((string) ($cfg['workspace_dir'] ?? ''));
    $mirrorRoot = mirror_root($cfg);
    $mirror = $mirrorRoot . '/' . $projectId . '.git';
    $url = repo_url($cfg, $projectId);
    $lockPath = $mirror . '.lock';

    $lock = @fopen($lockPath, 'c');
    if ($lock === false) {
        throw new RuntimeException('не удалось открыть lock: ' . $lockPath);
    }

    $worktree = '';
    try {
        if (!flock($lock, LOCK_EX)) {
            throw new RuntimeException('не удалось взять lock: ' . $lockPath);
        }

        if (!is_dir($mirror)) {
            git_run($cfg, ['clone', '--mirror', $url, $mirror], $mirrorRoot, 900);
        } else {
            try {
                git_run($cfg, ['--git-dir', $mirror, 'remote', 'update', '--prune'], null, 900);
            } catch (RuntimeException $e) {
                log_line($cfg, 'git mirror update: ' . $e->getMessage());
            }
        }

        // MR-ref есть в целевом проекте; при форке нужный SHA всё равно лежит здесь.
        $mrRef = 'refs/merge-requests/' . $iid . '/head';
        try {
            git_run($cfg, ['--git-dir', $mirror, 'fetch', '--prune', 'origin', '+' . $mrRef . ':' . $mrRef], null, 300);
        } catch (RuntimeException $e) {
            log_line($cfg, 'git fetch ' . $mrRef . ': ' . $e->getMessage());
        }

        $sha = trim((string) ($mr['sha'] ?? ''));
        if ($sha === '') {
            $sha = trim((string) ($mr['diff_refs']['head_sha'] ?? ''));
        }
        $targets = [];
        if ($sha !== '') {
            $targets[] = $sha;
        }
        $targets[] = $mrRef;
        $sourceBranch = trim((string) ($mr['source_branch'] ?? ''));
        if ($sha === '' && $sourceBranch !== '') {
            $targets[] = 'refs/heads/' . $sourceBranch;
        }

        sweep_workspaces($cfg, $root);
        $slug = $sha !== '' ? substr($sha, 0, 8) : 'mr' . $iid;
        $worktree = $root . '/' . $projectId . '/mr-' . $iid . '-' . $slug . '-' . bin2hex(random_bytes(4));
        ensure_dir(dirname($worktree));

        $lastError = '';
        foreach ($targets as $ref) {
            try {
                git_run($cfg, ['--git-dir', $mirror, 'worktree', 'add', '--detach', $worktree, $ref], null, 300);
                $lastError = '';
                break;
            } catch (RuntimeException $e) {
                $lastError = $e->getMessage();
                if (is_dir($worktree)) {
                    remove_tree($worktree);
                }
            }
        }

        if ($lastError !== '') {
            throw new RuntimeException('не удалось создать checkout: ' . $lastError);
        }
    } finally {
        if (is_resource($lock)) {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    return [$worktree, $mirror];
}

/**
 * @param array<string, mixed> $provider
 * @return list<string>
 */
function omp_build_argv(array $provider, string $bin, string $workdir, string $systemFile): array
{
    $argv = [
        $bin,
        '-p',
        '--mode', 'json',
        '--cwd', $workdir,
        '--no-session',
        '--system-prompt', $systemFile,
        '--approval-mode', 'yolo',
    ];

    $tools = $provider['tools'] ?? '';
    if (is_array($tools)) {
        $tools = implode(',', array_map('strval', $tools));
    }
    $tools = trim((string) $tools);
    if ($tools !== '') {
        $argv[] = '--tools';
        $argv[] = $tools;
    }

    $maxTime = trim((string) ($provider['max_time'] ?? ''));
    if ($maxTime !== '') {
        $argv[] = '--max-time';
        $argv[] = $maxTime;
    }

    $maxCost = (float) ($provider['max_cost'] ?? 0);
    if ($maxCost > 0) {
        $argv[] = '--max-cost';
        $argv[] = (string) $maxCost;
    }

    if (!(bool) ($provider['extensions'] ?? false)) {
        $argv[] = '--no-extensions';
    }

    foreach ((array) ($provider['args'] ?? []) as $arg) {
        if (is_scalar($arg) && trim((string) $arg) !== '') {
            $argv[] = (string) $arg;
        }
    }

    return $argv;
}

/**
 * Текст ассистентского сообщения OMP: content — строка или блоки.
 *
 * @param array<string, mixed> $message
 */
function omp_message_text(array $message): string
{
    $content = $message['content'] ?? '';
    if (is_string($content)) {
        return trim($content);
    }
    if (!is_array($content)) {
        return '';
    }
    $parts = [];
    foreach ($content as $block) {
        if (is_string($block)) {
            $parts[] = $block;
        } elseif (is_array($block) && ($block['type'] ?? '') === 'text' && is_string($block['text'] ?? null)) {
            $parts[] = $block['text'];
        }
    }

    return trim(implode("\n", $parts));
}

/**
 * Разобрать NDJSON из `omp -p --mode json`: последний ответ ассистента + usage.
 *
 * @return array{0:string, 1:array<string, mixed>}
 */
function omp_parse_output(string $stdout): array
{
    $text = '';
    $meta = [];
    $deltas = [];

    foreach (preg_split('/\R/', $stdout) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] !== '{') {
            continue;
        }
        $event = json_decode($line, true);
        if (!is_array($event)) {
            continue;
        }
        $type = (string) ($event['type'] ?? '');

        if ($type === 'message_update') {
            $kind = (string) ($event['assistantMessageEvent']['type'] ?? '');
            $delta = $event['assistantMessageEvent']['delta'] ?? null;
            if ($kind === 'text_delta' && is_string($delta)) {
                $id = (string) ($event['messageId'] ?? '');
                $deltas[$id] = ($deltas[$id] ?? '') . $delta;
            }
            if (is_array($event['message']['usage'] ?? null)) {
                $meta['usage'] = $event['message']['usage'];
            }
        } elseif ($type === 'message_end' && is_array($event['message'] ?? null)) {
            $message = $event['message'];
            if (($message['role'] ?? '') === 'assistant') {
                $text = omp_message_text($message);
                if (is_array($message['usage'] ?? null)) {
                    $meta['usage'] = $message['usage'];
                }
            }
        } elseif ($type === 'agent_end' && is_array($event['messages'] ?? null) && $text === '') {
            $last = end($event['messages']);
            if (is_array($last) && ($last['role'] ?? '') === 'assistant') {
                $text = omp_message_text($last);
            }
        }
    }

    if (trim($text) === '' && $deltas !== []) {
        $text = (string) end($deltas);
    }

    return [trim($text), $meta];
}

/**
 * @param array<string, mixed> $meta
 */
function omp_usage_brief(array $meta): string
{
    $usage = $meta['usage'] ?? null;
    if (!is_array($usage)) {
        return '';
    }
    $parts = [];
    foreach (['input_tokens', 'output_tokens', 'inputTokens', 'outputTokens', 'cost', 'total_cost_usd'] as $key) {
        if (isset($usage[$key]) && is_numeric($usage[$key])) {
            $parts[] = $key . '=' . $usage[$key];
        }
    }

    return $parts === [] ? '' : ' usage[' . implode(', ', $parts) . ']';
}

/**
 * Драйвер OMP: checkout MR, запуск `omp -p --mode json` с read-only инструментами.
 *
 * @param array<string, mixed> $provider
 * @param array<string, mixed> $context
 */
function llm_omp_cli(array $provider, string $system, string $user, array $context = []): string
{
    $cfg = is_array($context['cfg'] ?? null) ? $context['cfg'] : [];
    $projectId = (int) ($context['project_id'] ?? 0);
    $iid = (int) ($context['iid'] ?? 0);
    $mr = is_array($context['mr'] ?? null) ? $context['mr'] : [];
    if ($projectId <= 0 || $iid <= 0 || $mr === []) {
        throw new RuntimeException('driver omp_cli: нет project_id/iid/mr в контексте');
    }

    $bin = resolve_executable((string) ($cfg['omp_bin'] ?? 'omp'));
    if ($bin === null) {
        throw new RuntimeException('omp не найден: ' . (string) ($cfg['omp_bin'] ?? '(пусто)'));
    }

    [$worktree, $mirror] = prepare_workspace($cfg, $projectId, $iid, $mr);
    $systemFile = dirname($worktree) . '/.omp-system-' . basename($worktree) . '.md';
    if (@file_put_contents($systemFile, $system) === false) {
        git_remove_worktree($cfg, $mirror, $worktree);

        throw new RuntimeException('не удалось записать system prompt: ' . $systemFile);
    }

    try {
        $argv = omp_build_argv($provider, $bin, $worktree, $systemFile);
        $timeout = max(60, (int) ($provider['timeout'] ?? 600)) + 120;
        $sha = (string) ($mr['sha'] ?? '');

        log_line($cfg, sprintf(
            'omp start project=%d mr=!%d sha=%s cwd=%s model=%s',
            $projectId,
            $iid,
            $sha !== '' ? substr($sha, 0, 8) : '?',
            $worktree,
            (string) ($provider['model'] ?? 'default')
        ));

        [$code, $stdout, $stderr, $seconds] = proc_run($argv, $worktree, $user, [], $timeout);
        [$text, $meta] = omp_parse_output($stdout);

        log_line($cfg, sprintf(
            'omp done code=%d %.1fs%s',
            $code,
            $seconds,
            omp_usage_brief($meta)
        ));

        if ($code !== 0) {
            $detail = trim($stderr) !== '' ? $stderr : $stdout;

            throw new RuntimeException(sprintf(
                'OMP вышел с кодом %d: %s',
                $code,
                mb_substr(trim($detail), 0, 800)
            ));
        }
        if ($text === '') {
            throw new RuntimeException('OMP вернул пустой ответ');
        }

        return $text;
    } finally {
        @unlink($systemFile);
        git_remove_worktree($cfg, $mirror, $worktree);
    }
}

/**
 * Отправить промпт выбранному провайдеру.
 * $providerName переопределяет 'ai_provider' на один вызов (CLI --provider).
 *
 * @param array<string, mixed> $cfg
 */
function ask_llm(array $cfg, string $system, string $user, ?string $providerName = null, array $context = []): string
{
    $provider = active_provider($cfg, $providerName);
    $drivers = llm_drivers();
    $driver = $drivers[$provider['driver']];

    return $driver($provider, $system, $user, $context);
}

/**
 * @param array<string, mixed> $provider
 */
function render_note(array $cfg, array $mr, string $review, string $trigger, array $provider): string
{
    $sha = (string) ($mr['sha'] ?? '');
    $shaShort = $sha !== '' ? substr($sha, 0, 8) : '?';

    return implode("\n", [
        '### 🤖 ' . $provider['label'] . ' review',
        sprintf(
            '<sub>триггер: %s · модель `%s` · коммит `%s` · %s</sub>',
            $trigger,
            $provider['model'],
            $shaShort,
            date('Y-m-d H:i')
        ),
        '',
        $review,
        '',
        (string) $cfg['note_marker'],
    ]);
}

/**
 * Обновляет существующий комментарий бота (по маркеру) или создаёт новый.
 */
function upsert_note(array $cfg, int $projectId, int $iid, string $body): void
{
    $path = sprintf('/projects/%d/merge_requests/%d/notes', $projectId, $iid);

    $existingId = 0;
    $page = 1;
    do {
        [$notes, $headers] = gitlab_request($cfg, 'GET', $path, [
            'sort' => 'desc',
            'order_by' => 'updated_at',
            'per_page' => 100,
            'page' => $page,
        ]);
        if (!is_array($notes)) {
            break;
        }
        foreach ($notes as $note) {
            if (!is_array($note) || !empty($note['system'])) {
                continue;
            }
            if (str_contains((string) ($note['body'] ?? ''), (string) $cfg['note_marker'])) {
                $existingId = (int) ($note['id'] ?? 0);
                break 2;
            }
        }
        $next = (int) ($headers['x-next-page'] ?? 0);
        $page = $next > 0 ? $next : 0;
    } while ($page > 0 && $page <= 20);

    if ($existingId > 0) {
        gitlab_request($cfg, 'PUT', $path . '/' . $existingId, [], ['body' => $body]);
        log_line($cfg, sprintf('note updated id=%d mr=!%d', $existingId, $iid));

        return;
    }

    gitlab_request($cfg, 'POST', $path, [], ['body' => $body]);
    log_line($cfg, sprintf('note created mr=!%d', $iid));
}

/**
 * Полное ревью: забрать MR и diff из GitLab, спросить модель, опубликовать комментарий.
 * $providerName переопределяет 'ai_provider' на один прогон.
 *
 * @return array{status:string, review:string}
 */
function review_now(array $cfg, int $projectId, int $iid, string $trigger, ?string $providerName = null): array
{
    $provider = active_provider($cfg, $providerName);

    $mr = gitlab_get($cfg, sprintf('/projects/%d/merge_requests/%d', $projectId, $iid));
    if ($mr === []) {
        throw new RuntimeException(sprintf('MR не найден: project=%d mr=!%d', $projectId, $iid));
    }

    $state = (string) ($mr['state'] ?? '');
    if ($state !== 'opened') {
        return ['status' => 'пропуск: state=' . $state, 'review' => ''];
    }
    if (is_draft($mr)) {
        return ['status' => 'пропуск: черновик', 'review' => ''];
    }

    $task = trim((string) ($mr['description'] ?? ''));
    if ((bool) $cfg['require_description'] && $task === '') {
        if ((bool) $cfg['post_note']) {
            upsert_note($cfg, $projectId, $iid, implode("\n", [
                '### 🤖 ' . $provider['label'] . ' review',
                '',
                'В описании MR нет текста задачи — проверять нечего. Добавьте описание, ревью придёт при следующем коммите.',
                '',
                (string) $cfg['note_marker'],
            ]));
        }

        return ['status' => 'пропуск: пустое описание', 'review' => ''];
    }

    $diffs = fetch_diffs($cfg, $projectId, $iid);
    [$system, $user] = build_prompt($cfg, $mr, $diffs);

    log_line($cfg, sprintf(
        'llm request provider=%s model=%s mr=!%d files=%d prompt=%d chars',
        $provider['name'],
        $provider['model'],
        $iid,
        count($diffs),
        mb_strlen($user)
    ));

    $review = ask_llm($cfg, $system, $user, $provider['name'], [
        'cfg' => $cfg,
        'project_id' => $projectId,
        'iid' => $iid,
        'mr' => $mr,
        'diffs' => $diffs,
    ]);

    [$review, $findings] = extract_findings($review);

    if ((bool) $cfg['post_note']) {
        upsert_note($cfg, $projectId, $iid, render_note($cfg, $mr, $review, $trigger, $provider));
        if ($findings !== []) {
            try {
                post_inline_findings($cfg, $projectId, $iid, $mr, $diffs, $findings);
            } catch (Throwable $e) {
                // Сводный комментарий уже опубликован; inline-ошибка не отменяет ревью.
                log_line($cfg, 'inline ERROR: ' . $e->getMessage());
            }
        }
    }

    return [
        'status' => sprintf('ok: %d символов ревью, %d замечаний', mb_strlen($review), count($findings)),
        'review' => $review,
    ];
}

// ================================= QUEUE =================================

/**
 * @param array<string, mixed> $cfg
 */
function queue_ready(array $cfg): bool
{
    return trim((string) ($cfg['queue_dir'] ?? '')) !== '';
}

/**
 * @param array<string, mixed> $cfg
 */
function queue_root(array $cfg): string
{
    $dir = trim((string) ($cfg['queue_dir'] ?? ''));
    if ($dir === '') {
        throw new RuntimeException('queue_dir не задан');
    }

    return ensure_dir($dir);
}

/**
 * Положить job в очередь. Повторный пуш того же коммита не дублируется.
 *
 * @param array<string, mixed> $cfg
 */
function queue_enqueue(array $cfg, int $projectId, int $iid, string $trigger, string $sha): bool
{
    $root = queue_root($cfg);
    $sha = trim($sha);
    $key = sprintf('p%d-mr%d-%s', $projectId, $iid, substr($sha !== '' ? $sha : 'unknown', 0, 12));
    $path = $root . '/' . $key . '.json';

    $lock = @fopen($root . '/.queue.lock', 'c');
    if ($lock === false) {
        throw new RuntimeException('не удалось открыть lock очереди: ' . $root . '/.queue.lock');
    }

    try {
        if (!flock($lock, LOCK_EX)) {
            throw new RuntimeException('не удалось взять lock очереди');
        }
        if (is_file($path) || glob($root . '/' . $key . '.json.processing.*') !== []) {
            return false;
        }

        $job = [
            'project_id' => $projectId,
            'iid' => $iid,
            'trigger' => $trigger,
            'sha' => $sha,
            'provider' => (string) ($cfg['ai_provider'] ?? ''),
            'created_at' => date('c'),
            'attempts' => 0,
        ];
        $tmp = $root . '/.' . $key . '.' . getmypid() . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $encoded = json_encode($job, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($encoded === false || @file_put_contents($tmp, $encoded) === false || !@rename($tmp, $path)) {
            @unlink($tmp);

            throw new RuntimeException('не удалось записать job: ' . $path);
        }
        log_line($cfg, sprintf('queued %s trigger=%s', $key, $trigger));

        return true;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/**
 * Вернуть в очередь job'ы, чей воркер умер (processing старше queue_stale).
 *
 * @param array<string, mixed> $cfg
 */
function queue_recover_stale(array $cfg, string $root): void
{
    $stale = max(60, (int) ($cfg['queue_stale'] ?? 3600));
    foreach (glob($root . '/*.json.processing.*') ?: [] as $file) {
        $mtime = @filemtime($file);
        if ($mtime === false || $mtime >= time() - $stale) {
            continue;
        }
        $original = (string) preg_replace('/\.processing\..*$/', '', basename($file));
        $target = $root . '/' . $original;
        if (!is_file($target)) {
            @rename($file, $target);
            log_line($cfg, 'queue: вернул зависший job ' . $original);
        } else {
            @unlink($file);
        }
    }
}

/**
 * Забрать один job: атомарный rename в .processing.
 *
 * @param array<string, mixed> $cfg
 * @return array{0:string, 1:array<string, mixed>}|null
 */
function queue_claim(array $cfg): ?array
{
    $root = queue_root($cfg);
    queue_recover_stale($cfg, $root);

    $files = glob($root . '/*.json') ?: [];
    sort($files);
    $host = (string) (gethostname() ?: 'host');
    foreach ($files as $path) {
        $claimed = $path . '.processing.' . $host . '.' . getmypid();
        if (!@rename($path, $claimed)) {
            continue;
        }
        $job = read_json_file($claimed);
        if ($job === null) {
            @unlink($claimed);
            continue;
        }

        return [$claimed, $job];
    }

    return null;
}

function queue_done(string $claimed): void
{
    @unlink($claimed);
}

/**
 * @param array<string, mixed> $cfg
 * @param array<string, mixed> $job
 */
function queue_failed(array $cfg, string $claimed, array $job, string $error): void
{
    $root = dirname($claimed);
    $attempts = (int) ($job['attempts'] ?? 0) + 1;
    $retries = max(0, (int) ($cfg['job_retries'] ?? 2));
    $job['attempts'] = $attempts;
    $job['last_error'] = mb_substr($error, 0, 500);
    $original = (string) preg_replace('/\.processing\..*$/', '', basename($claimed));

    if ($attempts <= $retries) {
        $encoded = json_encode($job, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($encoded !== false && @file_put_contents($claimed, $encoded) !== false) {
            @rename($claimed, $root . '/' . $original);
        } else {
            @unlink($claimed);
        }
        log_line($cfg, sprintf('queue: retry %d/%d %s: %s', $attempts, $retries, $original, $job['last_error']));

        return;
    }

    $failed = ensure_dir($root . '/.failed');
    @rename($claimed, $failed . '/' . $original . '.' . time() . '.json');
    log_line($cfg, 'queue: failed ' . $original . ': ' . $job['last_error']);
}

/**
 * Обработчик очереди: --worker (цикл) или --worker-once (один проход).
 *
 * @param array<string, mixed> $cfg
 */
function worker_loop(array $cfg, bool $once = false): int
{
    $root = queue_root($cfg);
    $poll = max(1, (int) ($cfg['worker_poll_interval'] ?? 5));
    $maxJobs = max(0, (int) ($cfg['worker_max_jobs'] ?? 0));
    $processed = 0;

    log_line($cfg, sprintf(
        'worker start queue=%s once=%s pid=%d',
        $root,
        $once ? 'yes' : 'no',
        getmypid()
    ));

    while (true) {
        $claimed = queue_claim($cfg);
        if ($claimed === null) {
            if ($once) {
                return 0;
            }
            sleep($poll);
            continue;
        }

        [$path, $job] = $claimed;
        $projectId = (int) ($job['project_id'] ?? 0);
        $iid = (int) ($job['iid'] ?? 0);
        $trigger = (string) ($job['trigger'] ?? 'queued');
        $providerName = trim((string) ($job['provider'] ?? ''));

        if ($projectId <= 0 || $iid <= 0) {
            queue_done($path);
            continue;
        }

        try {
            log_line($cfg, sprintf(
                'worker job mr=!%d trigger=%s attempt=%d',
                $iid,
                $trigger,
                (int) ($job['attempts'] ?? 0) + 1
            ));
            $result = review_now($cfg, $projectId, $iid, $trigger, $providerName !== '' ? $providerName : null);
            queue_done($path);
            log_line($cfg, 'worker done ' . $result['status']);
        } catch (Throwable $e) {
            log_line($cfg, 'worker ERROR mr=!' . $iid . ': ' . $e->getMessage());
            queue_failed($cfg, $path, $job, $e->getMessage());
        }

        $processed++;
        if ($maxJobs > 0 && $processed >= $maxJobs) {
            return 0;
        }
    }
}

// ================================= WEBHOOK ================================

function handle_webhook(array $cfg): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        header('Allow: POST');
        respond(405, 'POST only');
    }

    $raw = file_get_contents('php://input');
    if (!is_string($raw) || $raw === '') {
        respond(400, 'empty body');
    }

    if ((string) $cfg['webhook_signing_token'] !== '') {
        if (!verify_signature($cfg, $raw)) {
            log_line($cfg, '401 signature mismatch');
            respond(401, 'bad signature');
        }
    } elseif ((string) $cfg['webhook_legacy_secret'] !== '') {
        if (!verify_legacy($cfg)) {
            log_line($cfg, '401 bad X-Gitlab-Token');
            respond(401, 'bad token');
        }
    }

    $deliveryId = request_header('webhook-id');
    if ($deliveryId === '') {
        $deliveryId = request_header('X-Gitlab-Event-UUID');
    }
    if (already_seen($cfg, $deliveryId)) {
        log_line($cfg, 'duplicate delivery id=' . $deliveryId . ' ignored');
        respond(204);
    }

    $payload = json_decode($raw, true);
    if (!is_array($payload)) {
        respond(400, 'bad json');
    }

    [$run, $reason] = decide($payload, $cfg);

    $mr = $payload['object_attributes'] ?? [];
    $projectId = (int) ($payload['project']['id'] ?? 0);
    $iid = (int) (is_array($mr) ? ($mr['iid'] ?? 0) : 0);

    log_line($cfg, sprintf(
        'event=%s project=%d mr=!%d action=%s run=%s reason=%s',
        request_header('X-Gitlab-Event'),
        $projectId,
        $iid,
        (string) (is_array($mr) ? ($mr['action'] ?? '') : ''),
        $run ? 'yes' : 'no',
        $reason
    ));

    // Отвечаем сразу: ревью занимает десятки секунд. ignore_user_abort()
    // ставим ДО ответа, иначе при SAPI без fastcgi_finish_request (mod_php)
    // скрипт может быть убит сразу после закрытия соединения.
    ignore_user_abort(true);
    set_time_limit(0);
    respond_async(202, 'accepted');

    if (!$run) {
        return;
    }
    if ($projectId <= 0 || $iid <= 0) {
        log_line($cfg, 'ERROR: нет project.id или iid в payload');
        return;
    }

    if (queue_ready($cfg)) {
        $attributes = is_array($mr) ? $mr : [];
        $sha = (string) ($attributes['last_commit']['id'] ?? $attributes['sha'] ?? '');
        try {
            $queued = queue_enqueue($cfg, $projectId, $iid, $reason, $sha);
            log_line($cfg, $queued ? 'queue: job added' : 'queue: job already pending');
        } catch (Throwable $e) {
            log_line($cfg, 'ERROR queue: ' . $e->getMessage());
        }

        return;
    }

    try {
        log_line($cfg, sprintf(
            'review start mr=!%d trigger=%s provider=%s',
            $iid,
            $reason,
            provider_label($cfg)
        ));
        $result = review_now($cfg, $projectId, $iid, $reason);
        log_line($cfg, 'review done ' . $result['status']);
    } catch (Throwable $e) {
        log_line($cfg, 'ERROR ' . $e->getMessage());
        if ((bool) $cfg['post_note']) {
            try {
                upsert_note($cfg, $projectId, $iid, implode("\n", [
                    '### 🤖 ' . provider_label($cfg) . ' review',
                    '',
                    'Не удалось получить ревью: `' . $e->getMessage() . '`',
                    '',
                    (string) $cfg['note_marker'],
                ]));
            } catch (Throwable $inner) {
                log_line($cfg, 'ERROR при публикации ошибки: ' . $inner->getMessage());
            }
        }
    }
}

// =================================== CLI ==================================

function cli_usage(): string
{
    return <<<'TXT'
Использование:
  php gitlab-mr-review.php --project=42 --mr=17 [--provider=openai] [--no-post]
      Принудительно проверить MR (нужны gitlab_token и api_key провайдера).
      Текст ревью печатается в stdout; --no-post — только показать, в MR не писать.

  php gitlab-mr-review.php --payload=examples/mr-open.json [--diffs=examples/diffs.json] --dry-run
      Прогнать решение по сохранённому payload и напечатать промпт. Без сети.

  php gitlab-mr-review.php --payload=examples/mr-open.json [--diffs=examples/diffs.json] [--no-post]
      Ревью по payload через GitLab API (project.id и object_attributes.iid из файла).

  php gitlab-mr-review.php --check [--provider=имя] [--omp-bin=ПУТЬ] [--workspace=КАТАЛОГ]
      Проверить конфиг, PHP-расширения, провайдера, OMP и каталоги. Без сети.

  php gitlab-mr-review.php --worker [--queue=КАТАЛОГ]
      Обрабатывать очередь ревью (queue_dir или --queue). --worker-once — один проход.

  php gitlab-mr-review.php --list-providers [--provider=имя]
      Показать настроенных провайдеров и выбранного по умолчанию.

  php gitlab-mr-review.php --help | --version

Параметры: --project=ID --mr=IID --provider=ИМЯ --payload=ФАЙЛ --diffs=ФАЙЛ
            --omp-bin=ПУТЬ --workspace=КАТАЛОГ --mirrors=КАТАЛОГ --queue=КАТАЛОГ
            --dry-run --no-post --check --list-providers --worker --worker-once
            --help --version

Провайдер по умолчанию: 'ai_provider' в config.php (или AI_PROVIDER в окружении).

TXT;
}

/**
 * Краткое описание выбранного провайдера для dry-run и логов.
 *
 * @param array<string, mixed> $cfg
 */
function provider_brief(array $cfg, ?string $name = null): string
{
    $name = $name ?? (string) ($cfg['ai_provider'] ?? 'deepseek');
    $provider = $cfg['providers'][$name] ?? null;
    $model = is_array($provider) ? (string) ($provider['model'] ?? '') : '';

    return sprintf(
        'provider=%s (%s%s)',
        $name,
        provider_label($cfg, $name),
        $model !== '' ? ', ' . $model : ''
    );
}

/**
 * @param array<string, mixed> $cfg
 */
function providers_report(array $cfg, ?string $name = null): string
{
    $active = $name ?? (string) ($cfg['ai_provider'] ?? 'deepseek');
    $lines = ['Провайдеры (активный помечен *):'];

    foreach (is_array($cfg['providers'] ?? null) ? $cfg['providers'] : [] as $name => $provider) {
        if (!is_array($provider)) {
            continue;
        }
        $driver = (string) ($provider['driver'] ?? 'openai_compatible');
        $model = (string) ($provider['model'] ?? '');
        $model = $model !== '' ? $model : '(default)';
        if ($driver === 'omp_cli') {
            $tools = $provider['tools'] ?? '';
            $lines[] = sprintf(
                '%s %-12s driver=%-17s model=%-22s cmd=%-38s tools=%s',
                (string) $name === $active ? '*' : ' ',
                (string) $name,
                $driver,
                $model,
                (string) ($cfg['omp_bin'] ?? 'omp'),
                is_array($tools) ? implode(',', array_map('strval', $tools)) : (string) $tools
            );
            continue;
        }
        $key = (string) ($provider['api_key'] ?? '');
        $lines[] = sprintf(
            '%s %-12s driver=%-17s model=%-22s base_url=%-38s key=%s',
            (string) $name === $active ? '*' : ' ',
            (string) $name,
            $driver,
            $model,
            (string) ($provider['base_url'] ?? '?'),
            $key === '' ? 'нет' : 'задан'
        );
    }

    $lines[] = '';
    $lines[] = 'Выбрать другого: --provider=имя или ai_provider в config.php.';

    return implode("\n", $lines);
}

/**
 * Прочитать JSON-файл в массив; null — файл недоступен или это не JSON-объект/массив.
 *
 * @return array<mixed>|null
 */
function read_json_file(string $path): ?array
{
    $raw = @file_get_contents($path);
    if (!is_string($raw)) {
        return null;
    }
    $decoded = json_decode($raw, true);

    return is_array($decoded) ? $decoded : null;
}

/**
 * Диагностика установки без сетевых запросов (--check).
 *
 * @param array<string, mixed> $cfg
 */
function doctor(array $cfg, ?string $providerName = null): int
{
    $failures = 0;
    $warnings = 0;

    $say = static function (string $level, string $message): void {
        echo '[' . $level . '] ' . $message . "\n";
    };
    $ok = static function (string $message) use ($say): void {
        $say('ok', $message);
    };
    $warn = static function (string $message) use ($say, &$warnings): void {
        $warnings++;
        $say('warn', $message);
    };
    $fail = static function (string $message) use ($say, &$failures): void {
        $failures++;
        $say('fail', $message);
    };

    if (PHP_VERSION_ID < 80000) {
        $fail('нужен PHP 8.0+, сейчас ' . PHP_VERSION);
    } else {
        $ok('PHP ' . PHP_VERSION);
    }

    foreach (['curl', 'mbstring'] as $extension) {
        if (extension_loaded($extension)) {
            $ok('ext-' . $extension);
        } else {
            $fail('нет расширения ext-' . $extension);
        }
    }

    if (is_file(__DIR__ . '/config.php')) {
        $ok('config.php найден');
    } else {
        $warn('config.php не найден — используются значения по умолчанию и переменные окружения');
    }

    $gitlabUrl = trim((string) ($cfg['gitlab_url'] ?? ''));
    if ($gitlabUrl === '' || !preg_match('#^https?://#i', $gitlabUrl)) {
        $fail('gitlab_url не задан или не http(s): ' . ($gitlabUrl !== '' ? $gitlabUrl : '(пусто)'));
    } elseif (str_contains($gitlabUrl, 'example.com')) {
        $warn('gitlab_url выглядит как заглушка: ' . $gitlabUrl);
    } else {
        $ok('gitlab_url=' . $gitlabUrl);
    }

    if (trim((string) ($cfg['gitlab_token'] ?? '')) === '') {
        $fail('gitlab_token пуст — GitLab API вернёт 401');
    } else {
        $ok('gitlab_token задан');
    }

    if ((string) ($cfg['webhook_signing_token'] ?? '') !== '') {
        $ok('подпись вебхука: signing token');
    } elseif ((string) ($cfg['webhook_legacy_secret'] ?? '') !== '') {
        $ok('подпись вебхука: legacy secret token');
    } else {
        $warn('webhook_signing_token и webhook_legacy_secret пусты — вебхук принимает запросы без проверки подписи');
    }

    $activeDriver = '';
    try {
        $provider = active_provider($cfg, $providerName);
        $activeDriver = (string) $provider['driver'];
        if ($activeDriver === 'omp_cli') {
            $ok(sprintf('провайдер %s (%s): omp, модель %s', $provider['name'], $provider['label'], $provider['model']));
        } else {
            $ok(sprintf(
                'провайдер %s (%s): %s, модель %s, ключ %s',
                $provider['name'],
                $provider['label'],
                $provider['base_url'],
                $provider['model'],
                $provider['api_key'] === '' ? 'не задан' : 'задан'
            ));
        }
    } catch (RuntimeException $e) {
        $fail('провайдер: ' . $e->getMessage());
    }

    foreach (['log_file' => 'лог', 'seen_file' => 'dedup-файл'] as $key => $label) {
        $path = (string) ($cfg[$key] ?? '');
        if ($path === '') {
            $fail($label . ': путь не задан');
            continue;
        }
        $dir = dirname($path);
        if (!is_dir($dir)) {
            $fail($label . ': каталог не существует: ' . $dir);
        } elseif (is_file($path) ? !is_writable($path) : !is_writable($dir)) {
            $fail($label . ': нет прав на запись: ' . $path);
        } else {
            $ok($label . ': ' . $path);
        }
    }

    if ($activeDriver === 'omp_cli') {
        $bin = trim((string) ($cfg['omp_bin'] ?? ''));
        $resolved = resolve_executable($bin);
        if ($resolved === null) {
            $fail('omp_bin: не найден исполняемый файл: ' . ($bin !== '' ? $bin : '(пусто)'));
        } else {
            $ok('omp_bin: ' . $resolved);
            [$code, $out, $err] = proc_run([$resolved, '--version'], null, null, [], 15);
            if ($code !== 0) {
                $fail('omp --version: код ' . $code . ': ' . mb_substr(trim($err !== '' ? $err : $out), 0, 200));
            } else {
                $ok('omp: ' . mb_substr(trim($out), 0, 120));
            }
        }

        $workspace = trim((string) ($cfg['workspace_dir'] ?? ''));
        if ($workspace === '') {
            $fail('workspace_dir не задан — драйвер omp_cli не сможет сделать checkout');
        } else {
            try {
                $real = ensure_dir($workspace);
                $ok('workspace_dir: ' . $real);
                if (path_inside($real, __DIR__)) {
                    $warn('workspace_dir внутри каталога скрипта (docroot) — лучше вынести');
                }
            } catch (Throwable $e) {
                $fail('workspace_dir: ' . $e->getMessage());
            }
        }

        $mirror = trim((string) ($cfg['mirror_dir'] ?? ''));
        if ($mirror !== '') {
            try {
                $real = ensure_dir($mirror);
                $ok('mirror_dir: ' . $real);
                if (path_inside($real, __DIR__)) {
                    $warn('mirror_dir внутри каталога скрипта (docroot) — лучше вынести');
                }
            } catch (Throwable $e) {
                $fail('mirror_dir: ' . $e->getMessage());
            }
        }

        if (trim((string) ($cfg['repo_url'] ?? '')) !== '') {
            $ok('repo_url: ' . $cfg['repo_url'] . ' (переопределяет GitLab API)');
        }
    }

    $queue = trim((string) ($cfg['queue_dir'] ?? ''));
    if ($queue === '') {
        $warn('queue_dir пуст — ревью идёт в запросе вебхука; для воркера задайте каталог');
    } else {
        try {
            $real = ensure_dir($queue);
            $ok('queue_dir: ' . $real);
        } catch (Throwable $e) {
            $fail('queue_dir: ' . $e->getMessage());
        }
    }

    if (trim((string) ($cfg['note_marker'] ?? '')) === '') {
        $warn('note_marker пуст — повторные ревью будут дублировать комментарий');
    }

    $plural = static function (int $count, string $one, string $few, string $many): string {
        $mod100 = abs($count) % 100;
        $mod10 = $mod100 % 10;
        if ($mod100 > 10 && $mod100 < 20) {
            return $many;
        }
        if ($mod10 > 1 && $mod10 < 5) {
            return $few;
        }

        return $mod10 === 1 ? $one : $many;
    };

    printf(
        "\nИтог: %d %s, %d %s%s\n",
        $failures,
        $plural($failures, 'ошибка', 'ошибки', 'ошибок'),
        $warnings,
        $plural($warnings, 'предупреждение', 'предупреждения', 'предупреждений'),
        $failures === 0 ? '' : ' — исправьте ошибки перед подключением вебхука'
    );

    return $failures > 0 ? 1 : 0;
}

function cli_main(array $argv, array $cfg): int
{
    $valueOptions = ['project', 'mr', 'payload', 'diffs', 'provider', 'omp-bin', 'workspace', 'mirrors', 'queue'];
    $flags = ['help', 'version', 'dry-run', 'list-providers', 'check', 'no-post', 'worker', 'worker-once'];
    $known = array_merge($flags, $valueOptions);

    $opts = [];
    foreach (array_slice($argv, 1) as $arg) {
        if (!str_starts_with($arg, '--')) {
            fwrite(STDERR, "Неизвестный аргумент: {$arg}\n\n" . cli_usage());

            return 2;
        }

        $pair = explode('=', $arg, 2);
        $name = substr($pair[0], 2);
        $value = $pair[1] ?? '1';

        if (!in_array($name, $known, true)) {
            fwrite(STDERR, "Неизвестный параметр: --{$name}\n\n" . cli_usage());

            return 2;
        }
        if (in_array($name, $valueOptions, true) && ($pair[1] ?? '') === '') {
            fwrite(STDERR, "Параметр --{$name} требует значение: --{$name}=...\n");

            return 2;
        }
        $opts[$name] = $value;
    }

    if (isset($opts['help']) || $opts === []) {
        echo cli_usage();

        return $opts === [] ? 1 : 0;
    }

    if (isset($opts['version'])) {
        echo 'gitlab-mr-review ' . APP_VERSION . "\n";

        return 0;
    }

    $dryRun = isset($opts['dry-run']);
    $providerName = isset($opts['provider']) ? (trim($opts['provider']) ?: null) : null;
    $noPost = isset($opts['no-post']);
    if ($noPost) {
        $cfg['post_note'] = false;
    }

    // CLI перекрывает config.php и env (порядок: CLI → env → config).
    foreach (['omp-bin' => 'omp_bin', 'workspace' => 'workspace_dir', 'mirrors' => 'mirror_dir', 'queue' => 'queue_dir'] as $option => $key) {
        if (isset($opts[$option])) {
            $cfg[$key] = trim((string) $opts[$option]);
        }
    }

    if (isset($opts['worker']) || isset($opts['worker-once'])) {
        return worker_loop($cfg, isset($opts['worker-once']));
    }

    if (isset($opts['check'])) {
        return doctor($cfg, $providerName);
    }

    if (isset($opts['list-providers'])) {
        $selected = $providerName ?? (string) ($cfg['ai_provider'] ?? 'deepseek');
        echo providers_report($cfg, $selected), "\n";
        if (isset($cfg['providers'][$selected]) && is_array($cfg['providers'][$selected])) {
            printf("Активный: %s (%s)\n", provider_label($cfg, $selected), $selected);
        } else {
            fwrite(STDERR, sprintf(
                "Ошибка: провайдер \"%s\" не настроен. Доступны: %s\n",
                $selected,
                implode(', ', array_keys(is_array($cfg['providers'] ?? null) ? $cfg['providers'] : [])) ?: '(ни одного)'
            ));

            return 1;
        }

        return 0;
    }

    if (isset($opts['payload'])) {
        $payload = read_json_file($opts['payload']);
        if ($payload === null) {
            fwrite(STDERR, "Не удалось прочитать payload как JSON-объект: {$opts['payload']}\n");

            return 2;
        }

        [$run, $reason] = decide($payload, $cfg);
        printf("run=%s reason=%s %s\n", $run ? 'yes' : 'no', $reason, provider_brief($cfg, $providerName));

        if (!$run) {
            return 0;
        }

        $mr = is_array($payload['object_attributes'] ?? null) ? $payload['object_attributes'] : [];
        $diffs = [];
        if (isset($opts['diffs'])) {
            $decodedDiffs = read_json_file($opts['diffs']);
            if ($decodedDiffs === null) {
                fwrite(STDERR, "Внимание: не удалось прочитать diff-файл как JSON-массив: {$opts['diffs']}\n");
            } else {
                $diffs = $decodedDiffs;
            }
        }

        if ($dryRun) {
            if ((bool) $cfg['require_description'] && trim((string) ($mr['description'] ?? '')) === '') {
                echo "Внимание: описание MR пустое — в реальном прогоне ревью не запустится,"
                    . " а в MR будет просьба добавить описание.\n";
            }
            [$system, $user] = build_prompt($cfg, $mr, $diffs);
            echo "----- SYSTEM -----\n", $system, "\n----- USER -----\n", $user, "\n";
            printf(
                "----- размер: system %d, user %d символов, файлов %d -----\n",
                mb_strlen($system),
                mb_strlen($user),
                count($diffs)
            );

            return 0;
        }

        $projectId = (int) ($payload['project']['id'] ?? 0);
        $iid = (int) ($mr['iid'] ?? 0);
        if ($projectId <= 0 || $iid <= 0) {
            fwrite(STDERR, "В payload нет project.id или object_attributes.iid — ревью через API невозможно.\n");

            return 2;
        }

        $result = review_now($cfg, $projectId, $iid, $reason, $providerName);
        echo 'статус: ', $result['status'], "\n";
        if ($result['review'] !== '') {
            echo $noPost ? "\n--- ревью (не опубликовано) ---\n" : "\n--- ревью (опубликовано в MR) ---\n";
            echo $result['review'], "\n";
        }

        return 0;
    }

    if (isset($opts['project']) || isset($opts['mr'])) {
        if (!isset($opts['project'], $opts['mr'])) {
            fwrite(STDERR, "Нужны оба параметра: --project=ID и --mr=IID\n");

            return 2;
        }

        $projectId = (int) $opts['project'];
        $iid = (int) $opts['mr'];
        if ($projectId <= 0 || $iid <= 0) {
            fwrite(STDERR, "Ожидаются положительные числа: --project=42 --mr=17\n");

            return 2;
        }

        if ($dryRun) {
            echo 'dry-run: сетевые запросы пропущены. Промпт без сети: --payload=... --diffs=... --dry-run',
                "\n";

            return 0;
        }

        $result = review_now($cfg, $projectId, $iid, 'manual', $providerName);
        echo 'статус: ', $result['status'], "\n";
        if ($result['review'] !== '') {
            echo $noPost ? "\n--- ревью (не опубликовано) ---\n" : "\n--- ревью (опубликовано в MR) ---\n";
            echo $result['review'], "\n";
        }

        return 0;
    }

    fwrite(STDERR, cli_usage());

    return 1;
}

// ================================= DISPATCH ================================

/**
 * Запущен ли скрипт напрямую (а не подключён require'ом из тестов).
 */
function cli_invoked_directly(): bool
{
    $script = (string) ($_SERVER['SCRIPT_FILENAME'] ?? ($_SERVER['argv'][0] ?? ''));
    $self = realpath(__FILE__);
    $entry = realpath($script);
    if ($self === false || $entry === false) {
        return false;
    }

    return $self === $entry || (PHP_OS_FAMILY === 'Windows' && strcasecmp($self, $entry) === 0);
}

if (PHP_SAPI === 'cli') {
    if (cli_invoked_directly()) {
        try {
            exit(cli_main($argv, $CONFIG));
        } catch (Throwable $e) {
            fwrite(STDERR, 'Ошибка: ' . $e->getMessage() . "\n");
            exit(2);
        }
    }
} else {
    handle_webhook($CONFIG);
}
