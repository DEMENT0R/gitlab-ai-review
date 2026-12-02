# AI-ревью merge request

Вебхук GitLab → PHP → LLM (по умолчанию DeepSeek) → комментарий в MR.

Ревью запускается, когда:

| Событие | Условие | `reason` в логе |
|---|---|---|
| MR создан | `action=open` и MR не черновик | `created` |
| В MR добавлены коммиты | `action=update` + `object_attributes.oldrev` | `commits` |
| С MR сняли Draft/WIP | `changes.draft.current=false` или `changes.title` без префикса | `ready` |

Черновики (`draft`, `work_in_progress`, заголовок `Draft:`/`WIP:`) пропускаются, закрытые и смерженные — тоже.
Текст задачи берётся из **описания MR**; если оно пустое, ревью не запускается, а в MR пишется просьба добавить описание (`require_description`).

## Провайдеры

Из коробки настроен только DeepSeek (`deepseek-chat`), он же используется по умолчанию. Модель выбирается в `config.php`:

```php
'ai_provider' => 'deepseek',

'providers' => [
    'deepseek' => [
        'driver' => 'openai_compatible',
        'label' => 'DeepSeek',
        'api_key' => '...',
        'base_url' => 'https://api.deepseek.com',
        'model' => 'deepseek-chat',
        'max_tokens' => 4000,
        'timeout' => 300,
    ],
],
```

Другой провайдер добавляется **без правки кода** — новой записью в `providers`, если у его API совместимый протокол (`POST {base_url}/chat/completions`): OpenAI, OpenRouter, Ollama, vLLM, корпоративный шлюз. Примеры есть в `config.example.php`. Затем переключите `ai_provider` (или задайте `AI_PROVIDER` в окружении), либо запустите разово:

```bash
php gitlab-mr-review.php --project=42 --mr=17 --provider=openai
php gitlab-mr-review.php --list-providers
```

Что важно знать:

- `driver` — протокол общения с API. Сейчас реализован один: `openai_compatible`. Для API с другим протоколом (например, Anthropic Messages API) добавьте новую функцию-драйвер и запись в `llm_drivers()`.
- `api_key` необязателен при `'require_api_key' => false` — так подключаются локальные модели (Ollama).
- `base_url` можно указывать с `/v1` или сразу с `/chat/completions` — оба варианта работают.
- `headers` — необязательная карта дополнительных HTTP-заголовков провайдера (например, `x-opencode-session`).
- Старый формат конфига (`deepseek_api_key`, `deepseek_model`, …) продолжает работать: значения подставляются в `providers.deepseek`, если там поле не задано. В новом конфиге используйте `providers`.
- В заголовке комментария и в логе пишется `label` провайдера и имя модели, поэтому видно, кто именно делал ревью.

### OpenCode Go / Console

OpenCode Go — подписка с OpenAI-совместимым API. Ключ `oc_sk_...` берётся в Console воркспейса с активной подпиской Go:

```php
'ai_provider' => 'opencode_go',
'providers' => [
    'opencode_go' => [
        'label' => 'OpenCode Go',
        'api_key' => getenv('OPENCODE_API_KEY') ?: '',
        'base_url' => 'https://opencode.ai/inference/go/openai/v1',
        'model' => 'deepseek-v4.1-flash',   // или deepseek-v4-pro
        'max_tokens' => 4000,
        'timeout' => 240,
        'headers' => [
            'x-opencode-session' => 'ses_gitlab_mr_review',
            'User-Agent' => 'gitlab-mr-review/1.0',
        ],
    ],
],
```

Что важно:

- `x-opencode-session` обязателен: без него Go отвечает `HTTP 400 MissingSessionID`. Значение — стабильный `ses_...` на бота/инсталляцию.
- `deepseek-v4.1-flash` и `deepseek-v4-pro` по умолчанию заблокированы настройкой Privacy: владелец воркспейса должен разрешить регион **Global** (Settings → Privacy → Regions).
- Free-модели (`deepseek-v4.1-flash-free`) доступны только внутри OpenCode; сторонний клиент получает `403`. Для скрипта — только Go или pay-as-you-go.
- Console pay-as-you-go (кредиты, не подписка) — другой `base_url`: `https://opencode.ai/inference/openai/v1`.
- Лимиты Go общие для всех моделей: 5-часовой, недельный, месячный. Каждый пуш в MR расходует allowance.

## OMP-харнесс

Вместо HTTP-вызова можно запускать локально установленный `omp` как агента: он получает checkout MR и read-only инструменты.

Пошаговая инструкция для Ubuntu-сервера (пользователь, установка и авторизация OMP, проверяемый проект, очередь, systemd): [docs/omp-server.md](docs/omp-server.md).

```php
'ai_provider' => 'omp',
'omp_bin' => '/usr/local/bin/omp',
'workspace_dir' => '/var/lib/gitlab-mr-review/work',
'mirror_dir' => '/var/lib/gitlab-mr-review/mirrors',
```

Что делает драйвер:

- держит bare-клон проекта (`mirror_dir` или `<workspace_dir>/.mirrors`), обновляет его и делает `git worktree` на HEAD MR;
- запускает `omp -p --mode json --cwd <checkout> --no-session` с `--tools read,grep,glob,lsp` (без записи и shell), `--max-time` и `--max-cost`;
- удаляет checkout после ревью; брошенные каталоги старше `workspace_ttl` подчищает сам.

Токен GitLab передаётся git через переменные окружения, а не в URL. `repo_url` задаёт явный git URL для одного проекта; иначе URL берётся из GitLab API.

Требования: `omp` в PATH (или `omp_bin`), права на запись в `workspace_dir`, исходящий HTTPS к API модели и GitLab. Root не нужен — запускайте под отдельным непривилегированным пользователем.

Проверка:

```bash
php gitlab-mr-review.php --check --provider=omp
php gitlab-mr-review.php --list-providers
```

### Очередь

По умолчанию ревью выполняется в запросе вебхука. Чтобы убрать его из FPM:

```php
'queue_dir' => '/var/lib/gitlab-mr-review/queue',
```

Вебхук кладёт job в каталог и сразу отвечает `202`, ревью делает воркер:

```bash
php gitlab-mr-review.php --worker          # цикл
php gitlab-mr-review.php --worker-once     # один проход (cron)
```

Job'ы с одинаковым коммитом не дублируются; упавшие повторяются `job_retries` раз и уходят в `.failed`. Зависшие `.processing` старше `queue_stale` возвращаются в очередь.

### Inline-замечания

Модель обязана закончить ответ машинным блоком `<!-- findings -->` с JSON-массивом. Скрипт вырезает его из комментария, проверяет файл и строку по diff и публикует замечания через discussions API с `position`. Повторные прогоны обновляют замечания по маркеру, а не дублируют. Лимит — `max_inline_comments`, отключается `'inline_comments' => false`.

## Установка

1. PHP 8.0+, `ext-curl`, `ext-mbstring`. Каталог скрипта (или каталоги из `log_file`/`seen_file`, `workspace_dir`, `queue_dir`, `mirror_dir`) должен быть доступен на запись пользователю php-fpm/воркера.
2. Скопировать `gitlab-mr-review.php` и сделать `config.php` из `config.example.php`, заполнить токены.
3. GitLab-токен (project или group access token, scope `api`) должен иметь минимум роль Developer в проекте: читать MR/diff и писать комментарии. Лучше завести отдельного бота — иначе комментарий будет от вашего имени.
4. Settings → Webhooks: URL на `gitlab-mr-review.php`, Trigger = **Merge request events**. Секрет: GitLab 19+ — **Signing token** в `webhook_signing_token`, более старые — **Secret token** в `webhook_legacy_secret`.
5. Проверить без сети и без GitLab:

```bash
php gitlab-mr-review.php --check            # конфиг, PHP, права, провайдер
php gitlab-mr-review.php --payload=examples/mr-open.json --diffs=examples/diffs.json --dry-run
php gitlab-mr-review.php --list-providers
php gitlab-mr-review.php --project=42 --mr=17 --no-post   # ревью в stdout, без комментария
php gitlab-mr-review.php --project=42 --mr=17             # боевой прогон
```

`--check` проверяет PHP-расширения, `config.php`, `gitlab_url`/`gitlab_token`, подпись вебхука,
активного провайдера и права на `log_file`/`seen_file`. Код возврата `0` — всё в порядке,
`1` — есть ошибки. Пустые секреты вебхука дают `warn` (вебхук будет принимать запросы без проверки подписи).

## CLI

| Команда | Что делает |
|---|---|
| `--project=ID --mr=IID` | принудительное ревью; текст печатается в stdout и публикуется в MR |
| `--project=ID --mr=IID --no-post` | то же, но без публикации — удобно для проверки промпта и модели |
| `--payload=FILE [--diffs=FILE] --dry-run` | решение по вебхуку + готовый промпт, без сети |
| `--payload=FILE [--diffs=FILE]` | ревью через API по `project.id`/`object_attributes.iid` из payload |
| `--check [--provider=ИМЯ]` | диагностика установки без сети |
| `--list-providers [--provider=ИМЯ]` | реестр провайдеров и выбранный |
| `--provider=ИМЯ` | разовый выбор провайдера вместо `ai_provider` |
| `--worker [--queue=DIR]` | обрабатывать очередь ревью; `--worker-once` — один проход |
| `--omp-bin=ПУТЬ --workspace=DIR --mirrors=DIR` | переопределить настройки OMP на прогон |
| `--help`, `--version` | справка и версия |

Неизвестные параметры и нечисловые `--project`/`--mr` отклоняются с кодом `2` и подсказкой.
Ревью, упавшее с ошибкой API, даёт код `2` и понятное сообщение в stderr.

## Как это не мешает GitLab

Вебхук отвечает `202` сразу, а ревью делает после `fastcgi_finish_request()`. Но FPM убивает запрос по `request_terminate_timeout` (по умолчанию 30 с), поэтому в пуле:

```ini
request_terminate_timeout = 300
```

Скрипт рассчитан на nginx + php-fpm. Под Apache mod_php `flush()` не закрывает соединение, и GitLab будет ждать ответа до таймаута вебхука — тогда лучше вынести запуск в отдельный CLI-воркер по cron.

Полностью убрать ревью из FPM позволяет `queue_dir` + `--worker` (см. «OMP-харнесс → Очередь»): вебхук только пишет job, таймауты FPM перестают влиять.

## Настройки (`config.php`)

| Ключ | По умолчанию | Смысл |
|---|---|---|
| `gitlab_url` | — | базовый URL инстанса |
| `gitlab_token` | — | токен `api` |
| `ai_provider` | `deepseek` | имя записи из `providers` |
| `providers.<имя>.driver` | `openai_compatible` | протокол запроса |
| `providers.<имя>.label` | имя | как провайдер подписан в комментарии |
| `providers.<имя>.api_key` | — | ключ провайдера |
| `providers.<имя>.base_url` | — | базовый URL; можно свой шлюз/прокси |
| `providers.<имя>.model` | — | `deepseek-chat`; `deepseek-reasoner` даёт более въедливое ревью, но дороже и медленнее |
| `providers.<имя>.max_tokens` / `timeout` | 4000 / 300 | параметры запроса |
| `providers.<имя>.require_api_key` | `true` | `false` — для локальных моделей без ключа |
| `providers.<имя>.headers` | — | доп. HTTP-заголовки, например `x-opencode-session` |
| `webhook_signing_token` | — | `whsec_...` из настроек вебхука |
| `webhook_legacy_secret` | — | старый Secret token (заголовок `X-Gitlab-Token`), если signing token не используется |
| `webhook_max_skew` | 300 | допустимый сдвиг часов для `webhook-timestamp`, секунды |
| `require_description` | `true` | не ревьюить MR без описания |
| `post_note` | `true` | публиковать результат в MR |
| `note_marker` | `<!-- deepseek-review -->` | маркер комментария бота; не зависит от провайдера |
| `max_diff_chars` / `max_file_diff_chars` | 120000 / 20000 | бюджет промпта |
| `log_file` / `seen_file` | рядом со скриптом | лог и dedup-файл; лучше вынести за пределы docroot |
| `seen_limit` | 500 | сколько последних `webhook-id` помнить для защиты от повторов |
| `omp_bin` | `omp` | бинарник OMP (PATH или абсолютный путь) |
| `workspace_dir` / `mirror_dir` | — | checkout'ы MR и кэш bare-клонов; пусто — OMP-драйвер недоступен |
| `repo_url` | — | явный git URL вместо GitLab API (один проект) |
| `workspace_ttl` | 86400 | TTL брошенных checkout'ов, секунды |
| `providers.omp.tools` / `max_time` / `max_cost` | `read,grep,glob,lsp` / `10m` / 0 | инструменты и лимиты OMP |
| `inline_comments` / `max_inline_comments` | `true` / 20 | inline-замечания из блока findings |
| `queue_dir` | — | каталог очереди; пусто — ревью синхронно в вебхуке |
| `worker_poll_interval` / `worker_max_jobs` | 5 / 0 | опрос очереди и лимит job'ов на процесс |
| `job_retries` / `queue_stale` | 2 / 3600 | повторы и возврат зависших job'ов |

## Поведение

- Комментарий в MR один: он помечен `<!-- deepseek-review -->`, при следующем пуше **обновляется**, а не дублируется. При смене провайдера обновляется тот же комментарий. Поиск маркера идёт по всем страницам заметок MR, а не только по первым 100.
- Повторные доставки вебхука отсекаются по `webhook-id` (`seen_file`), подпись проверяется по HMAC-SHA256 + окно 5 минут от replay. Пропуск дубля пишется в лог.
- В лог (`gitlab-mr-review.log`) пишутся решение по каждому событию, провайдер и модель, размер промпта, результат и ошибки; текст ревью — нет.
- Inline-замечания публикуются отдельными discussions; повторный прогон обновляет заметку с тем же файлом/строкой, а не создаёт новую. Замечания вне diff пропускаются; счётчики posted/updated/skipped пишутся в лог.
- При заданном `queue_dir` вебхук только ставит job; `--worker` забирает его атомарным rename, повторяет при ошибке и складывает исчерпавшие попытки в `.failed`.
- Ручной прогон (`--project`/`--mr` или `--payload`) печатает текст ревью в stdout; `--no-post` позволяет посмотреть его, не трогая MR.
- Diff обрезается по бюджету: при огромных MR модель увидит не все файлы (в промпте это явно сказано). Если все файлы бинарные, промпт так и сообщает, а не пишет «изменений нет».

## Безопасность и эксплуатация

- `config.php`, `log_file` и `seen_file` лучше держать **вне docroot**: лог содержит ошибки API и идентификаторы доставок. Значения `log_file`/`seen_file` в `config.php` можно указать в любом каталоге, доступном на запись php-fpm.
- Для OMP-харнесса `workspace_dir`/`mirror_dir`/`queue_dir` держите вне docroot и запускайте воркер под отдельным непривилегированным пользователем: агент получает read-only checkout, но видит файлы этого пользователя. Diff и описание MR — недоверенный ввод, поэтому инструменты ограничены чтением, а `--max-time`/`--max-cost` страхуют от зависания и перерасхода.
- Если не заданы ни `webhook_signing_token`, ни `webhook_legacy_secret`, вебхук принимает запросы **без проверки подписи**. `--check` в этом случае выдаёт `warn`; для публичного инстанса секрет обязателен.
- Ротацию лога настраивайте через `logrotate`/аналог: скрипт только дописывает строки.

## Ограничения и что улучшить

- Сводный комментарий один; построчные замечания публикуются из блока findings. Если модель не вернула блок, inline-замечаний не будет — сводка всё равно опубликуется.
- Каждый пуш = один вызов модели. Если нужно реже — фильтруйте по метке (`payload.labels`) или проверяйте, что изменились не только `*.md`.
- MR из форка: ревью идёт по target-проекту, diff доступен токену с ролью Developer; секреты в промпт не попадают (только код и текст задачи).
- Не является «required check»: чтобы MR нельзя было смержить без ревью, нужен external status check (Ultimate) либо job в CI, дергающий этот же скрипт.
- Транспорты: `openai_compatible` и `omp_cli`; новые протоколы добавляются в `llm_drivers()`.
- OMP-харнесс получает diff из API и checkout HEAD; при огромных MR бюджет `max_diff_chars` по-прежнему режет diff, даже если файлы доступны агенту.
