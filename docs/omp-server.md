# OMP-харнесс на Ubuntu-сервере

Пошаговая инструкция: установить `omp`, настроить бота и указать проверяемый проект.
Root нужен только для создания пользователя и пакетов; сам `omp` и скрипт работают от непривилегированного пользователя.

## 1. Что нужно

- Ubuntu 22.04/24.04, PHP 8.0+ (`php-cli`, `php-curl`, `php-mbstring`), `git`, `curl`.
- `omp` в PATH служебного пользователя (см. §3).
- GitLab project/group access token или PAT бота: scope `api` + `read_repository`, роль **Developer** в проекте.
- Исходящий HTTPS к GitLab и API модели.

```bash
sudo apt update
sudo apt install -y php-cli php-curl php-mbstring git curl
```

## 2. Пользователь и каталоги

```bash
sudo useradd -m -s /bin/bash review-bot
sudo -u review-bot mkdir -p /home/review-bot/review/{work,mirrors,queue}
sudo -u review-bot mkdir -p /var/log/gitlab-mr-review
```

Код и конфиг:

```bash
sudo mkdir -p /opt/gitlab-mr-review
sudo cp gitlab-mr-review.php /opt/gitlab-mr-review/
sudo cp config.example.php /opt/gitlab-mr-review/config.php
sudo chown -R root:review-bot /opt/gitlab-mr-review
sudo chmod 750 /opt/gitlab-mr-review
sudo chmod 640 /opt/gitlab-mr-review/config.php
```

Если вебхук обслуживает php-fpm (`www-data`), добавьте его в группу бота, чтобы читать конфиг и писать в очередь/лог:

```bash
sudo usermod -aG review-bot www-data
sudo chgrp review-bot /home/review-bot/review/queue
sudo chmod 2770 /home/review-bot/review/queue
```

`config.php`, `workspace_dir`, `mirror_dir`, `queue_dir` и логи держите **вне docroot**.

## 3. OMP

Установите тот же бинарник `omp`, что используете локально, в PATH пользователя `review-bot` (например, `/home/review-bot/.local/bin/omp`). Root не нужен; проверьте:

```bash
sudo -u review-bot omp --version
```

Авторизация провайдера — один из вариантов:

```bash
# локальный вход на сервере (тот же, что /login в TUI)
sudo -u review-bot omp login <provider>

# перенос уже сохранённых кредов с рабочей машины
omp auth export | ssh review-bot@server omp auth import -

# централизованное хранилище: auth-broker + gateway
sudo -u review-bot omp auth-broker serve --bind=127.0.0.1:9000
```

Проверка headless-режима (без сети не обойтись):

```bash
sudo -u review-bot omp -p --no-session "Reply with exactly: OK"
sudo -u review-bot omp models        # какие модели доступны
sudo -u review-bot omp update        # обновление OMP
```

Изоляция профиля (если на сервере несколько ботов): `--profile review` или `OMP_PROFILE=review`.
Модель по умолчанию можно задать в `~/.omp/agent/models.yml` пользователя или через `providers.omp.model` в `config.php`.

## 4. Конфиг

Минимальный `config.php` для OMP + очереди:

```php
<?php
return [
    'gitlab_url' => 'https://gitlab.example.com',
    'gitlab_token' => 'glpat-...',              // api + read_repository, Developer

    'ai_provider' => 'omp',
    'omp_bin' => '/home/review-bot/.local/bin/omp',
    'workspace_dir' => '/home/review-bot/review/work',
    'mirror_dir' => '/home/review-bot/review/mirrors',
    'workspace_ttl' => 86400,

    'queue_dir' => '/home/review-bot/review/queue',
    'worker_poll_interval' => 5,
    'job_retries' => 2,

    'log_file' => '/var/log/gitlab-mr-review/app.log',
    'seen_file' => '/home/review-bot/review/seen.json',
    'webhook_signing_token' => 'whsec_...',

    'inline_comments' => true,
    'max_inline_comments' => 20,
    // 'providers' => ['omp' => ['max_time' => '10m', 'max_cost' => 0.50]],
];
```

Права: каталоги `work`, `mirrors`, `queue` и файлы `app.log`/`seen.json` должны быть доступны на запись процессу, который их использует (`review-bot` для воркера, `www-data` для вебхука).

## 5. Проверяемый проект

По умолчанию git URL берётся из GitLab API: `GET /projects/:id` → `http_url_to_repo`.
Значит, сервер должен уметь `git clone https://gitlab.example.com/group/project.git` с токеном бота.

Что происходит при ревью:

1. `mirror_dir/<project_id>.git` — bare-клон проекта (создаётся один раз, обновляется `git fetch`).
2. `git fetch origin +refs/merge-requests/<iid>/head:...` — голова MR.
3. `workspace_dir/<project_id>/mr-<iid>-<sha8>-<rand>/` — `git worktree` на SHA MR.
4. `omp` работает в этом каталоге с read-only инструментами; после ревью checkout удаляется, брошенные старше `workspace_ttl` подчищаются.

Один проект или нестандартный URL — задайте явно:

```php
'repo_url' => 'https://gitlab.example.com/team/shop.git',
// или локальный путь/другой git-сервер:
// 'repo_url' => '/srv/git/shop.git',
```

`repo_url` — глобальный override: он игнорирует `project_id` и подходит для инсталляции «один бот — один проект». Для нескольких проектов оставьте его пустым.

Тонкости:

- MR из форка: checkout делается из **target**-проекта, `refs/merge-requests/<iid>/head` там есть.
- Если `repo_url` — SSH (`git@...`), встроенная передача токена не работает: нужен SSH-ключ `review-bot` и `known_hosts` либо HTTPS-URL.
- Агент видит файлы checkout и diff из API. Секреты в промпт не попадают, но `read` может открыть любой файл, доступный `review-bot` — поэтому отдельный пользователь и отсутствие ключей в его home.
- Инструменты ограничены `read,grep,glob,lsp`; записи и shell у агента нет.

## 6. Первый запуск

```bash
cd /opt/gitlab-mr-review

# конфиг, PHP, OMP, каталоги
sudo -u review-bot php gitlab-mr-review.php --check --provider=omp

# промпт без сети
sudo -u review-bot php gitlab-mr-review.php \
  --payload=examples/mr-open.json --diffs=examples/diffs.json --dry-run

# реальное ревью без публикации
sudo -u review-bot php gitlab-mr-review.php --project=42 --mr=17 --no-post

# публикация
sudo -u review-bot php gitlab-mr-review.php --project=42 --mr=17
```

`--no-post` печатает текст ревью в stdout и не трогает MR. Для OMP в лог пишутся запуск, код выхода, длительность и usage, если провайдер его отдал.

## 7. Вебхук и воркер

GitLab → Settings → Webhooks: URL на скрипт, Trigger = **Merge request events**, Signing token = `webhook_signing_token`.

С `queue_dir` вебхук только кладёт job и сразу отвечает `202`. Ревью забирает воркер.

Systemd-юнит `/etc/systemd/system/gitlab-mr-review-worker.service`:

```ini
[Unit]
Description=GitLab MR review worker (OMP)
After=network-online.target

[Service]
Type=simple
User=review-bot
Group=review-bot
Environment=HOME=/home/review-bot
WorkingDirectory=/opt/gitlab-mr-review
ExecStart=/usr/bin/php /opt/gitlab-mr-review/gitlab-mr-review.php --worker
Restart=always
RestartSec=5
NoNewPrivileges=yes

[Install]
WantedBy=multi-user.target
```

```bash
sudo systemctl daemon-reload
sudo systemctl enable --now gitlab-mr-review-worker
sudo journalctl -u gitlab-mr-review-worker -f
```

Без демона — cron каждую минуту:

```cron
* * * * * review-bot php /opt/gitlab-mr-review/gitlab-mr-review.php --worker-once
```

Ротация лога — `logrotate` (скрипт только дописывает файл). Зависшие `.processing` старше `queue_stale` воркер возвращает в очередь сам; исчерпавшие `job_retries` лежат в `queue/.failed`.

Если оставляете синхронный режим (без `queue_dir`), увеличьте в пуле php-fpm `request_terminate_timeout` до 300+ секунд.

## 8. Диагностика

| Симптом | Причина / что делать |
|---|---|
| `omp_bin: не найден` | бинарник не в PATH `review-bot` или указан относительный путь; задайте абсолютный `omp_bin` |
| `--check` ок, но `OMP вернул пустой ответ` | нет авторизации/модели: `omp -p` от `review-bot`, `omp models`, `omp login` |
| `OMP вышел с кодом 3` | сработал `--max-cost`; увеличьте лимит или уменьшите MR |
| `OMP вышел с кодом 1` | смотрите хвост stderr в логе; часто это неизвестный флаг или недоступная модель |
| GitLab API 401/403 | токен без `api`/`read_repository` или роль ниже Developer |
| `git clone` просит пароль | сервер не достучался до GitLab/редирект; проверьте `gitlab_url` и `GIT_TERMINAL_PROMPT=0` |
| inline 400 | модель вернула строку вне diff; проверьте `path:line` в блоке findings |
| вебхук 500/таймаут | правьте права на `queue_dir`/`log_file` или переходите на `--worker` |
| `workspace_dir внутри docroot` | перенесите каталоги за пределы публикации |

## 9. Чек-лист безопасности

- Отдельный пользователь `review-bot`, без sudo и без ключей в home.
- `config.php` — `0640`, вне git и вне docroot; `workspace`/`mirror`/`queue` — `2770`.
- Агент без `bash`/`write`; `--max-time` и `--max-cost` заданы.
- Egress: только GitLab и API модели (файрвол/security group).
- Вебхук с подписью; пустые секреты дают `warn` в `--check`.
