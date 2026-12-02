<?php
declare(strict_types=1);

/**
 * Скопируйте в config.php рядом с gitlab-mr-review.php и заполните.
 * Файл не должен попадать в git и в публичный доступ.
 */
return [
    'gitlab_url' => 'https://gitlab.example.com',
    'gitlab_token' => 'glpat-xxxxxxxxxxxxxxxxxxxx',   // scope: api

    // Кто делает ревью. Сейчас из коробки настроен только DeepSeek.
    'ai_provider' => 'deepseek',

    // Реестр провайдеров. Добавляйте сюда свои — код менять не нужно,
    // если у API совместимый протокол (POST {base_url}/chat/completions).
    'providers' => [
        'deepseek' => [
            'driver' => 'openai_compatible',
            'label' => 'DeepSeek',
            'api_key' => 'sk-xxxxxxxxxxxxxxxxxxxxxxxx',
            'base_url' => 'https://api.deepseek.com', // можно свой прокси/шлюз
            'model' => 'deepseek-chat',               // или deepseek-reasoner
            'max_tokens' => 4000,
            'timeout' => 300,
            // 'temperature' => 0.2,
        ],

        // OpenCode Go (подписка) и OpenCode Console (pay-as-you-go).
        // Go:      base_url = https://opencode.ai/inference/go/openai/v1
        //          обязателен x-opencode-session, иначе HTTP 400 MissingSessionID.
        // Console: base_url = https://opencode.ai/inference/openai/v1
        // Модели DeepSeek: deepseek-v4.1-flash, deepseek-v4-pro.
        // 'opencode_go' => [
        //     'label' => 'OpenCode Go',
        //     'api_key' => getenv('OPENCODE_API_KEY') ?: 'oc_sk_...',
        //     'base_url' => 'https://opencode.ai/inference/go/openai/v1',
        //     'model' => 'deepseek-v4.1-flash',
        //     'headers' => [
        //         'x-opencode-session' => 'ses_gitlab_mr_review',
        //         'User-Agent' => 'gitlab-mr-review/1.0',
        //     ],
        // ],

        // Примеры на будущее (сейчас не используются — раскомментируйте
        // и переключите ai_provider либо запускайте с --provider=имя):
        //
        // 'openai' => [
        //     'label' => 'OpenAI',
        //     'api_key' => getenv('OPENAI_API_KEY') ?: '',
        //     'base_url' => 'https://api.openai.com/v1',
        //     'model' => 'gpt-4.1',
        // ],
        //
        // 'openrouter' => [
        //     'label' => 'OpenRouter',
        //     'api_key' => getenv('OPENROUTER_API_KEY') ?: '',
        //     'base_url' => 'https://openrouter.ai/api/v1',
        //     'model' => 'anthropic/claude-sonnet-4',
        // ],
        //
        // 'ollama' => [ // локальная модель, ключ не нужен
        //     'label' => 'Ollama',
        //     'base_url' => 'http://127.0.0.1:11434/v1',
        //     'model' => 'qwen2.5-coder:14b',
        //     'require_api_key' => false,
        // ],
    ],

    // ===================== OMP-харнесс =====================
    // Ревью может делать установленный omp: checkout MR, чтение файлов
    // и inline-замечания. Переключение: 'ai_provider' => 'omp'.
    // 'omp_bin' => 'omp', // или абсолютный путь: /usr/local/bin/omp
    // 'workspace_dir' => '/var/lib/gitlab-mr-review/work',
    // 'mirror_dir' => '/var/lib/gitlab-mr-review/mirrors', // опционально
    // 'repo_url' => 'https://gitlab.example.com/team/shop.git', // один проект
    // 'workspace_ttl' => 86400,
    //
    // Тонкая настройка провайдера omp (встроен в реестр):
    // 'providers' => [
    //     'omp' => [
    //         'tools' => 'read,grep,glob,lsp',
    //         'max_time' => '10m',
    //         'max_cost' => 0.50, // USD, 0 — без лимита
    //     ],
    // ],
    //
    // Inline-замечания из машинного блока findings:
    // 'inline_comments' => true,
    // 'max_inline_comments' => 20,
    //
    // Очередь: вебхук отвечает сразу, ревью делает `--worker`.
    // 'queue_dir' => '/var/lib/gitlab-mr-review/queue',
    // 'worker_poll_interval' => 5,
    // 'job_retries' => 2,

    // Подпись вебхука: GitLab 19+ — signing token (whsec_...).
    'webhook_signing_token' => 'whsec_xxxxxxxxxxxxxxxxxxxx',
    // Для старых GitLab вместо signing token — обычный Secret token:
    // 'webhook_legacy_secret' => 'xxxxxxxxxxxxxxxxxxxx',

    // Дополнительно можно переопределить:
    // 'post_note' => true,
    // 'require_description' => true,
    // 'max_diff_chars' => 120000,
    // 'max_file_diff_chars' => 20000,
    // 'note_marker' => '<!-- deepseek-review -->', // не меняйте без нужды:
    //                                              // по нему находится старый комментарий
    //
    // Лог и dedup-файл лучше держать вне docroot (каталог должен быть
    // доступен на запись пользователю php-fpm):
    // 'log_file' => '/var/log/gitlab-mr-review/app.log',
    // 'seen_file' => '/var/lib/gitlab-mr-review/seen.json',
    // 'seen_limit' => 500,
];
