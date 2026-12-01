# История изменений

Все заметные изменения проекта **AI-ревью merge request** (вебхук GitLab → PHP → LLM → комментарий в MR).
Записи сгруппированы по датам коммитов (от новых к старым), внутри даты — в обратном хронологическом порядке.

- **OMP-харнесс** (`omp_cli`): checkout MR через mirror-клон и `git worktree`, запуск
  `omp -p --mode json` с read-only инструментами, `--system-prompt`, `--max-time`/`--max-cost`,
  очистка checkout и TTL для брошенных каталогов. Новые ключи: `omp_bin`, `workspace_dir`,
  `mirror_dir`, `repo_url`, `workspace_ttl`; провайдер `omp` в реестре.
- **Inline-замечания**: машинный блок findings в ответе, проверка файла/строки по diff
  и публикация через discussions API с обновлением по маркеру (`inline_comments`,
  `max_inline_comments`).
- **Очередь ревью**: `queue_dir`, `--worker`/`--worker-once`, атомарный claim, повторы
  (`job_retries`), возврат зависших job'ов (`queue_stale`) и `.failed`.
- `--omp-bin`, `--workspace`, `--mirrors`, `--queue` — переопределения на прогон.
- `--check` проверяет `omp_bin`/`omp --version`, каталоги workspace/mirror/queue и docroot.
- Скрипт можно подключать через `require` (dispatch не срабатывает вне прямого запуска) — для тестов.
- Ответ модели теперь может содержать блок `findings`; сводный комментарий публикуется без него.
- **README:** разделы про OMP-харнесс, очередь и inline-замечания; таблицы CLI и настроек.
- **`config.example.php`:** закомментированный блок OMP/очереди.
- Версия скрипта — `1.2.0`.
## 2026-11-05

### Добавлено

- **`.gitignore`** (`2fe54b6`) — исключены секреты (`config.php`, `.env`, ключи), рантайм-артефакты вебхука
  (лог и dedup-файл), временные файлы, зависимости и настройки IDE/ОС.

## 2026-11-03

### Добавлено

- **Основная механика ревью MR через DeepSeek** (`1ab5ee0`)
  - `gitlab-mr-review.php`: вебхук Merge request events с проверкой signing token.
  - Триггеры: `open`, `update` (новые коммиты), снятие Draft.
  - Выгрузка diff из GitLab, ревью в DeepSeek и публикация одного обновляемого комментария
    в MR (маркер `note_marker`).
  - Локальная проверка без сети: `--dry-run`, `--payload`; dedup через seen-файл; CLI-режим
    `--project`/`--mr`.
  - `config.example.php` — шаблон конфига.
- **Поддержка LLM-провайдеров кроме DeepSeek** (`1f81381`)
  - Реестр `providers`: `driver`, `label`, `api_key`, `base_url`, `model` и лимиты.
  - Драйвер `openai_compatible` (DeepSeek, OpenAI, OpenRouter, Ollama, vLLM).
  - Выбор провайдера: `ai_provider`, переменная `AI_PROVIDER`, флаг `--provider=имя`.
  - `--list-providers` показывает реестр и активного провайдера.
  - Устаревшие ключи `deepseek_*` продолжают работать.
  - `label` и модель провайдера выводятся в заголовке комментария и в логе.
- **README и примеры payload'ов для локальной проверки** (`b470e2e`)
  - `README.md`: правила срабатывания, установка, настройка FPM (`request_terminate_timeout`),
    описание конфига.
  - `examples/`: `mr-open`, `mr-update-commits`, `mr-ready`, `mr-draft` и `diffs.json`
    для прогона `--payload=... --diffs=... --dry-run`.

### Изменено

- **README и пример конфига под работу с провайдерами** (`c677734`)
  - Раздел о выборе и добавлении провайдеров.
  - Таблица настроек `providers.*` и `ai_provider`.
  - Примеры OpenAI, OpenRouter и Ollama в `config.example.php` (закомментированы).
