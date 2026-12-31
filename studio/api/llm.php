<?php
// studio/api/llm.php — откуда помощник берёт модель и как с ней разговаривает.
// Один и тот же файл во всех наших приложениях (AI Текст, AI Таблицы, AI Презентации, AI PDF, AI Фото,
// AI Вектор, AI Вёрстка, AI Макеты, AI Чертежи, AI Анимация, AI Звук, AI Видео).
//
// Главный источник настроек — файл .env вашей системы. Он ищется сам: рядом с приложением и выше
// по папкам (…/ai-word/api → …/ai-word → корень сайта → его родитель…), а также по пути из
// переменной AI_ENV_FILE. Значения из .env важнее переменных окружения процесса: если сервер
// запущен со старыми переменными, а .env поменяли, работает то, что написано в .env.
//
// Порядок для каждого параметра (первое найденное):
//   адрес:   <APP>_LLM_URL, <APP>_OLLAMA_URL  →  LLM_URL, OLLAMA_URL, OPENAI_BASE_URL (берутся как есть);
//            без них — первый отвечающий из: OLLAMA_IP + OLLAMA_PORT, OLLAMA_HOST (без порта — OLLAMA_PORT
//            или 11434, как у самой Ollama), $url_ollama из config.php системы, http://127.0.0.1:11434
//   модель:  <APP>_MODEL  →  GLOBAL_MODEL, LLM_MODEL, OLLAMA_MODEL, CHAT_MODEL, DEFAULT_MODEL
//            →  $global_model из config.php  →  первая модель, которую отдаёт сам сервер модели
//   контекст: <APP>_CONTEXT  →  GLOBAL_MODEL_CONTEXT, LLM_CONTEXT, OLLAMA_CTXSIZE, OLLAMA_NUM_CTX
//            →  $ollama_ctxsize  →  32768
//   ключ:    <APP>_API_KEY  →  LLM_API_KEY, OPENAI_API_KEY, OLLAMA_API_KEY  (для шлюзов с ключом)
//   протокол: <APP>_LLM_API / LLM_API = ollama | openai; без них — сам: адрес с /v1 → OpenAI-совместимый
//            (vLLM, GLM, LM Studio…), иначе Ollama, а если /api/chat нет — пробуется /v1.
// (<APP> — приставка приложения: AI_WORD_, AI_EXCEL_, AI_PHOTOSHOP_ …)
//
// Модель из настроек берётся как есть (шлюзы принимают псевдонимы вроде «chat»). Список моделей сервера
// (кэш 5 минут; LLM_MODEL_CHECK=0 — не запрашивать) нужен, только когда модель не указана: тогда берётся
// первая подходящая. В панели помощника (подсказка у строки «Модель: …») написано, откуда взята модель. Если сервер не умеет вызывать инструменты, помощник переходит на
// текстовый протокол вызовов сам.

declare(strict_types=1);

/** Значения из .env системы: [имя => [значение, файл]]. Ищется один раз за запрос. */
function studio_dotenv(): array
{
    static $vars = null;
    if ($vars !== null) {
        return $vars;
    }
    $vars = [];
    $files = [];
    $explicit = getenv('AI_ENV_FILE') ?: getenv('STUDIO_ENV_FILE') ?: '';
    if ($explicit !== '') {
        $files[] = $explicit;
    }
    $dir = __DIR__;
    for ($i = 0; $i < 7 && $dir !== '' && $dir !== '/' && $dir !== '.'; $i++) {
        $dir = dirname($dir);
        $files[] = $dir . '/.env';
    }
    $doc = (string)($_SERVER['DOCUMENT_ROOT'] ?? '');
    if ($doc !== '') {
        $files[] = rtrim($doc, '/') . '/.env';
        $files[] = dirname(rtrim($doc, '/')) . '/.env';
    }
    foreach (['/app/.env', '/var/www/.env', '/var/www/html/.env'] as $f) {
        $files[] = $f;
    }
    foreach (array_unique($files) as $f) {
        if (!@is_file($f) || !@is_readable($f)) {
            continue;
        }
        $text = @file_get_contents($f, false, null, 0, 1024 * 1024);
        if (!is_string($text)) {
            continue;
        }
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            if (!preg_match('/^(?:export\s+)?([A-Za-z_][A-Za-z0-9_]*)\s*=\s*(.*)$/', $line, $m)) {
                continue;
            }
            $v = trim($m[2]);
            if ($v !== '' && ($v[0] === '"' || $v[0] === "'")) {
                $q = $v[0];
                $end = strpos($v, $q, 1);
                $v = $end === false ? substr($v, 1) : substr($v, 1, $end - 1);
            } else {
                $v = trim((string)preg_replace('/\s+#.*$/', '', $v));
            }
            if (!isset($vars[$m[1]])) {
                $vars[$m[1]] = [$v, $f];
            }
        }
        // Первый найденный .env — главный (ближайший к приложению).
        break;
    }
    return $vars;
}

/** Первое непустое значение из списка имён: сначала .env, потом окружение. [значение, откуда]. */
function studio_setting(array $names): array
{
    $env = studio_dotenv();
    foreach ($names as $n) {
        if (isset($env[$n]) && $env[$n][0] !== '') {
            return [$env[$n][0], '.env (' . $env[$n][1] . '): ' . $n];
        }
    }
    foreach ($names as $n) {
        $v = getenv($n);
        if ($v === false || $v === '') {
            $v = $_ENV[$n] ?? ($_SERVER[$n] ?? '');
        }
        if (is_string($v) && $v !== '') {
            return [$v, 'переменная окружения ' . $n];
        }
    }
    return ['', ''];
}

// Настройки приложений (settings.php, files.php) читают переменные так же: сначала .env системы.
if (!function_exists('studio_env')) {
    function studio_env(string $name, string $default = ''): string
    {
        [$v] = studio_setting([$name]);
        return $v === '' ? $default : $v;
    }
}

/** Глобальная переменная из config.php системы (если подключён). */
function studio_global(string $name): string
{
    $v = $GLOBALS[$name] ?? null;
    return (is_string($v) || is_int($v)) && trim((string)$v, ': ') !== '' ? (string)$v : '';
}

/** Где кэшировать список моделей и то, что сервер умеет. */
function studio_llm_cache_file(string $key): string
{
    return rtrim(sys_get_temp_dir(), '/') . '/studio-llm-' . md5($key) . '.json';
}
function studio_llm_cache_get(string $key, int $ttl): ?array
{
    $f = studio_llm_cache_file($key);
    $t = @filemtime($f);
    if ($t === false || time() - $t > $ttl) {
        return null;
    }
    $j = json_decode((string)@file_get_contents($f), true);
    return is_array($j) ? $j : null;
}
function studio_llm_cache_put(string $key, array $value): void
{
    // Кэш — только ускорение: не записался, значит, в следующий раз спросим сервер снова.
    @file_put_contents(studio_llm_cache_file($key), json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
}

/** Адрес с http:// в начале и без / в конце. $defaultPort — порт, если в адресе его нет ('' — не добавлять). */
function studio_llm_norm_url(string $url, string $defaultPort): string
{
    $url = trim($url);
    if (!preg_match('#^https?://#i', $url)) {
        $url = 'http://' . $url;
    }
    $url = rtrim($url, '/');
    $p = parse_url($url);
    if (!is_array($p) || !isset($p['host'])) {
        return $url;
    }
    $host = $p['host'] === '0.0.0.0' ? '127.0.0.1' : $p['host']; // 0.0.0.0 — адрес прослушивания, не адрес сервера
    $port = isset($p['port']) ? (string)$p['port'] : $defaultPort;
    return strtolower((string)($p['scheme'] ?? 'http')) . '://' . $host . ($port !== '' ? ':' . $port : '') . ($p['path'] ?? '');
}

/** Кандидаты адреса сервера модели, когда явный адрес не задан: [[адрес, откуда], …] по порядку. */
function studio_llm_url_candidates(): array
{
    $out = [];
    [$port] = studio_setting(['OLLAMA_PORT']);
    $port = preg_match('/^\d{1,5}$/', $port) ? $port : '11434';
    [$ip, $fromIp] = studio_setting(['OLLAMA_IP']);
    if ($ip !== '') {
        $out[] = [studio_llm_norm_url($ip, $port), $fromIp . ' + OLLAMA_PORT'];
    }
    [$host, $fromHost] = studio_setting(['OLLAMA_HOST']);
    if ($host !== '') {
        // Как у самой Ollama: в OLLAMA_HOST без порта подразумевается OLLAMA_PORT / 11434.
        $out[] = [studio_llm_norm_url($host, $port), $fromHost . ($port !== '11434' ? ' + OLLAMA_PORT' : ' (порт 11434)')];
        $out[] = [studio_llm_norm_url($host, ''), $fromHost];
    }
    if (($g = studio_global('url_ollama')) !== '') {
        $out[] = [studio_llm_norm_url($g, ''), 'config.php системы ($url_ollama)'];
    }
    $out[] = ['http://127.0.0.1:11434', 'по умолчанию'];
    $seen = [];
    return array_values(array_filter($out, function ($c) use (&$seen) {
        if (isset($seen[$c[0]])) {
            return false;
        }
        $seen[$c[0]] = true;
        return true;
    }));
}

/** Первый кандидат, который отвечает как сервер модели (/api/tags или /v1/models); кэш 5 минут. */
function studio_llm_pick_url(array $cands): array
{
    if (count($cands) === 1) {
        return $cands[0];
    }
    $cacheKey = 'url|' . implode('|', array_column($cands, 0));
    $cached = studio_llm_cache_get($cacheKey, 300);
    if ($cached !== null && isset($cached['i'], $cands[$cached['i']])) {
        return $cands[$cached['i']];
    }
    [$key] = studio_setting(['LLM_API_KEY', 'OPENAI_API_KEY', 'OLLAMA_API_KEY']);
    $probe = ['key' => $key];
    $pick = 0;
    foreach ($cands as $i => [$u]) {
        foreach ([$u . '/api/tags', studio_llm_openai_base($u) . '/models'] as $test) {
            [$code, $body] = studio_llm_http($probe, 'GET', $test, null, 4, 2);
            $j = json_decode($body, true);
            if ($code === 200 && is_array($j) && (isset($j['models']) || isset($j['data']))) {
                $pick = $i;
                break 2;
            }
        }
    }
    // Если не ответил никто, $pick = 0: берём первый, и ошибка в панели покажет, куда шли.
    studio_llm_cache_put($cacheKey, ['i' => $pick]);
    return $cands[$pick];
}

/** Настройки модели для приложения с приставкой $prefix (например AI_WORD). */
function studio_llm_config(string $prefix): array
{
    $src = [];
    // ----- адрес
    // Явный адрес (<APP>_LLM_URL, <APP>_OLLAMA_URL, LLM_URL, OLLAMA_URL, OPENAI_BASE_URL) берётся как есть.
    // Иначе собираются кандидаты — OLLAMA_IP + OLLAMA_PORT, OLLAMA_HOST, $url_ollama из config.php,
    // http://127.0.0.1:11434 — и берётся первый, который действительно отвечает как сервер модели.
    [$url, $from] = studio_setting(["{$prefix}_LLM_URL", "{$prefix}_OLLAMA_URL"]);
    if ($url === '') {
        [$url, $from] = studio_setting(['LLM_URL', 'OLLAMA_URL', 'OPENAI_BASE_URL', 'OPENAI_API_BASE']);
    }
    if ($url !== '') {
        $url = studio_llm_norm_url($url, '');
    } else {
        [$url, $from] = studio_llm_pick_url(studio_llm_url_candidates());
    }
    $src['url'] = $from;

    // ----- протокол
    [$api] = studio_setting(["{$prefix}_LLM_API", 'LLM_API']);
    $api = strtolower($api);
    if (!in_array($api, ['ollama', 'openai'], true)) {
        $api = preg_match('#/v\d+$#', $url) ? 'openai' : 'auto';
    }

    // ----- ключ
    [$key] = studio_setting(["{$prefix}_API_KEY", 'LLM_API_KEY', 'OPENAI_API_KEY', 'OLLAMA_API_KEY']);

    // ----- контекст
    [$ctx, $fromCtx] = studio_setting(["{$prefix}_CONTEXT", 'GLOBAL_MODEL_CONTEXT', 'LLM_CONTEXT', 'OLLAMA_CTXSIZE', 'OLLAMA_NUM_CTX']);
    if ((int)$ctx <= 0 && (int)studio_global('ollama_ctxsize') > 0) {
        [$ctx, $fromCtx] = [studio_global('ollama_ctxsize'), 'config.php системы ($ollama_ctxsize)'];
    }
    if ((int)$ctx <= 0) {
        [$ctx, $fromCtx] = ['32768', 'по умолчанию'];
    }
    $src['ctx'] = $fromCtx;

    // ----- модель
    [$model, $fromModel] = studio_setting(["{$prefix}_MODEL"]);
    if ($model === '') {
        [$model, $fromModel] = studio_setting(['GLOBAL_MODEL', 'LLM_MODEL', 'OLLAMA_MODEL', 'CHAT_MODEL', 'DEFAULT_MODEL']);
    }
    if ($model === '' && ($g = studio_global('global_model')) !== '') {
        [$model, $fromModel] = [$g, 'config.php системы ($global_model)'];
    }
    $src['model'] = $fromModel !== '' ? $fromModel : 'не указана';

    $cfg = [
        'url' => $url,
        'api' => $api,
        'key' => $key,
        'ctx' => max(4096, min(1048576, (int)$ctx)),
        'model' => $model,
        'sources' => $src,
        'notes' => [],
    ];
    return studio_llm_check_model($cfg);
}

/** HTTP-запрос к серверу модели. [код, тело, ошибка curl]. */
function studio_llm_http(array $cfg, string $method, string $url, ?string $body, int $timeout, int $connect = 5): array
{
    $ch = curl_init($url);
    $headers = ['Accept: application/json'];
    if ($body !== null) {
        $headers[] = 'Content-Type: application/json';
    }
    if (($cfg['key'] ?? '') !== '') {
        $headers[] = 'Authorization: Bearer ' . $cfg['key'];
    }
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_CONNECTTIMEOUT => $connect,
        CURLOPT_TIMEOUT => $timeout,
    ]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }
    $out = curl_exec($ch);
    $err = curl_error($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [$code, is_string($out) ? $out : '', $err];
}

/** Адрес OpenAI-совместимого API: …/v1 (если в адресе его нет — добавляется). */
function studio_llm_openai_base(string $url): string
{
    return preg_match('#/v\d+$#', $url) ? $url : $url . '/v1';
}

/** Модели, которые отдаёт сервер (кэш 5 минут). null — список получить не удалось. */
function studio_llm_models(array &$cfg): ?array
{
    $cacheKey = 'models|' . $cfg['url'] . '|' . $cfg['api'];
    $cached = studio_llm_cache_get($cacheKey, 300);
    if ($cached !== null) {
        if (($cached['api'] ?? '') !== '' && $cfg['api'] === 'auto') {
            $cfg['api'] = $cached['api'];
        }
        return is_array($cached['models'] ?? null) ? $cached['models'] : null;
    }
    $models = null;
    $found = $cfg['api'];
    if ($cfg['api'] !== 'openai') {
        [$code, $body] = studio_llm_http($cfg, 'GET', $cfg['url'] . '/api/tags', null, 6);
        $j = json_decode($body, true);
        if ($code === 200 && is_array($j) && isset($j['models']) && is_array($j['models'])) {
            $models = [];
            foreach ($j['models'] as $m) {
                $n = is_array($m) ? (string)($m['name'] ?? $m['model'] ?? '') : '';
                if ($n !== '') {
                    $models[] = $n;
                }
            }
            $found = 'ollama';
        }
    }
    if ($models === null && $cfg['api'] !== 'ollama') {
        [$code, $body] = studio_llm_http($cfg, 'GET', studio_llm_openai_base($cfg['url']) . '/models', null, 6);
        $j = json_decode($body, true);
        if ($code === 200 && is_array($j) && isset($j['data']) && is_array($j['data'])) {
            $models = [];
            foreach ($j['data'] as $m) {
                $n = is_array($m) ? (string)($m['id'] ?? '') : '';
                if ($n !== '') {
                    $models[] = $n;
                }
            }
            $found = 'openai';
        }
    }
    if ($cfg['api'] === 'auto' && $found !== 'auto') {
        $cfg['api'] = $found;
    }
    studio_llm_cache_put($cacheKey, ['models' => $models, 'api' => $found === 'auto' ? '' : $found]);
    return $models;
}

/** Сверяет модель со списком сервера; если её там нет (или она не указана) — берёт подходящую. */
function studio_llm_check_model(array $cfg): array
{
    // LLM_MODEL_CHECK=0 — не сверять (шлюз принимает имена-псевдонимы, которых нет в его списке).
    [$check] = studio_setting(['LLM_MODEL_CHECK']);
    if ($check === '0' && $cfg['model'] !== '') {
        return $cfg;
    }
    $models = studio_llm_models($cfg);
    if ($models === null || !$models) {
        if ($cfg['model'] === '') {
            $cfg['model'] = 'chat';
            $cfg['sources']['model'] = 'не указана, а список моделей сервер не отдал — пробую «chat»';
        }
        return $cfg;
    }
    $want = $cfg['model'];
    $norm = static fn(string $n): string => strtolower(preg_replace('/:latest$/i', '', $n) ?? $n);
    foreach ($models as $m) {
        if ($want !== '' && $norm($m) === $norm($want)) {
            $cfg['model'] = $m;
            return $cfg;
        }
    }
    if ($want !== '') {
        // Модель, указанная в настройках, не подменяется: шлюзы (vLLM, LiteLLM, свои прокси) часто
        // принимают псевдонимы вроде «chat», которых нет в их списке. Если сервер её не знает,
        // его ошибка придёт в панель вместе со списком того, что есть.
        $cfg['notes'][] = "Модели «{$want}» нет в списке сервера — отправляю как есть (шлюз может принимать псевдоним). Есть: "
            . implode(', ', array_slice($models, 0, 12));
        return $cfg;
    }
    // Модель не указана: первая модель сервера, которая годится для разговора
    // (не эмбеддинги, не переранжирование, не распознавание речи и текста на картинках).
    $chat = array_values(array_filter($models, static fn(string $m): bool => !preg_match('/embed|bge|rerank|whisper|e5-|minilm|nomic|ocr/i', $m)));
    $cfg['model'] = ($chat ?: $models)[0];
    $cfg['sources']['model'] = 'не указана — первая модель сервера';
    return $cfg;
}

/** Кратко, откуда взяты настройки (для подсказки в панели и для сообщений об ошибках). */
function studio_llm_describe(array $cfg): string
{
    $s = $cfg['sources'];
    return "модель — {$s['model']}; адрес {$cfg['url']} — {$s['url']}; контекст {$cfg['ctx']} — {$s['ctx']}"
        . ($cfg['api'] !== 'auto' ? '; протокол ' . ($cfg['api'] === 'openai' ? 'OpenAI-совместимый' : 'Ollama') : '');
}

/** Изображение base64 → data:URL с правильным типом. */
function studio_llm_data_url(string $b64): string
{
    $type = str_starts_with($b64, '/9j/') ? 'image/jpeg' : (str_starts_with($b64, 'UklGR') ? 'image/webp' : 'image/png');
    return 'data:' . $type . ';base64,' . $b64;
}

/** Сообщения в формате Ollama → формат OpenAI (id вызовов, картинки, результаты инструментов). */
function studio_llm_to_openai(array $messages): array
{
    $out = [];
    $pending = [];
    $n = 0;
    foreach ($messages as $m) {
        $role = (string)($m['role'] ?? 'user');
        $content = (string)($m['content'] ?? '');
        if ($role === 'assistant') {
            $o = ['role' => 'assistant', 'content' => $content];
            $pending = [];
            if (!empty($m['tool_calls']) && is_array($m['tool_calls'])) {
                $o['tool_calls'] = [];
                foreach ($m['tool_calls'] as $c) {
                    $name = (string)($c['function']['name'] ?? '');
                    if ($name === '') {
                        continue;
                    }
                    $id = 'call_' . (++$n);
                    $pending[] = [$id, $name];
                    $args = $c['function']['arguments'] ?? [];
                    $o['tool_calls'][] = ['id' => $id, 'type' => 'function', 'function' => [
                        'name' => $name,
                        'arguments' => is_string($args) ? $args : (json_encode($args ?: new stdClass(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}'),
                    ]];
                }
                if (!$o['tool_calls']) {
                    unset($o['tool_calls']);
                } elseif ($content === '') {
                    $o['content'] = null;
                }
            }
            $out[] = $o;
        } elseif ($role === 'tool') {
            $name = (string)($m['tool_name'] ?? '');
            $idx = null;
            foreach ($pending as $i => [$pid, $pname]) {
                if ($pname === $name) {
                    $idx = $i;
                    break;
                }
            }
            if ($idx === null && $pending) {
                $idx = array_key_first($pending);
            }
            if ($idx === null) {
                // Результат без вызова (история сокращена): передаём как обычный текст.
                $out[] = ['role' => 'user', 'content' => '[Результат инструмента ' . $name . "]\n" . $content];
                continue;
            }
            $out[] = ['role' => 'tool', 'tool_call_id' => $pending[$idx][0], 'content' => $content];
            unset($pending[$idx]);
        } else {
            if (!empty($m['images']) && is_array($m['images'])) {
                $parts = [['type' => 'text', 'text' => $content]];
                foreach ($m['images'] as $img) {
                    $parts[] = ['type' => 'image_url', 'image_url' => ['url' => studio_llm_data_url((string)$img)]];
                }
                $out[] = ['role' => $role, 'content' => $parts];
            } else {
                $out[] = ['role' => $role, 'content' => $content];
            }
        }
    }
    return $out;
}

/** Инструменты текстом — для серверов, которые не принимают tools. */
function studio_llm_text_tools_prompt(array $tools): string
{
    $lines = [];
    foreach ($tools as $t) {
        $f = $t['function'] ?? [];
        $lines[] = '- ' . ($f['name'] ?? '') . ': ' . ($f['description'] ?? '') . "\n  параметры: "
            . (json_encode($f['parameters'] ?? new stdClass(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}');
    }
    return "\n\nИНСТРУМЕНТЫ. Чтобы вызвать инструмент, напиши в ответе блок\n"
        . "<tool_call>{\"name\": \"ИМЯ\", \"arguments\": {…}}</tool_call>\n"
        . "(можно несколько блоков подряд) и больше ничего не пиши в этом ответе — результат придёт следующим сообщением. "
        . "Когда задача выполнена, ответь обычным текстом без блоков. Доступные инструменты:\n" . implode("\n", $lines);
}

/** История вызовов инструментов — текстом (для текстового протокола). */
function studio_llm_history_as_text(array $messages): array
{
    foreach ($messages as &$m) {
        if (($m['role'] ?? '') === 'assistant' && !empty($m['tool_calls'])) {
            foreach ($m['tool_calls'] as $c) {
                $m['content'] = trim((string)($m['content'] ?? '') . "\n<tool_call>"
                    . json_encode(['name' => $c['function']['name'] ?? '', 'arguments' => $c['function']['arguments'] ?? new stdClass()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                    . '</tool_call>');
            }
            unset($m['tool_calls']);
        } elseif (($m['role'] ?? '') === 'tool') {
            $m = ['role' => 'user', 'content' => '[Результат инструмента ' . ($m['tool_name'] ?? '') . "]\n" . (string)($m['content'] ?? '')];
        }
    }
    unset($m);
    return $messages;
}

/**
 * Описания инструментов в виде, который переживает посредника перед моделью. Шлюз на PHP или Python читает
 * запрос и пишет его заново, и пустой объект {} превращается в пустой список []. Строгий сервер (vLLM) такой
 * запрос отвергает: «invalid 'parameters' schema: [] is not of type 'object'». Поэтому пустых объектов не шлём.
 */
function studio_llm_wire($v, string $key = '')
{
    if ($v instanceof stdClass) {
        $v = (array)$v;
        if ($v === []) {
            return $key === 'properties'
                ? ['note' => ['type' => 'string', 'description' => 'Необязательно: зачем этот вызов']]
                : ['description' => 'Любое значение'];
        }
    }
    if (!is_array($v)) {
        return $v;
    }
    foreach ($v as $k => $x) {
        $v[$k] = studio_llm_wire($x, (string)$k);
    }
    return $v;
}

/** То же для прошлых вызовов в истории: вызов без аргументов уходит с пустой заметкой. */
function studio_llm_wire_history(array $messages): array
{
    foreach ($messages as $i => $m) {
        foreach ((array)($m['tool_calls'] ?? []) as $n => $c) {
            $args = $c['function']['arguments'] ?? null;
            if ($args === null || $args === [] || $args === '{}' || $args === '' || ($args instanceof stdClass && !(array)$args)) {
                $messages[$i]['tool_calls'][$n]['function']['arguments'] = ['note' => ''];
            }
        }
    }
    return $messages;
}

/** Серверу не понравилось само описание инструментов: повторяем просьбу, описав их текстом. */
function studio_llm_bad_tools_error(string $err): bool
{
    return (bool)preg_match('/invalid .{0,12}parameters.{0,12} schema|tools?\b.{0,60}(invalid|validation|is not of type)|Failed validating/is', $err);
}

/** Ошибка модели словами для человека; подробности показываются отдельно. */
function studio_llm_error_text(int $http, string $err): string
{
    if ($http === 401 || $http === 403) {
        return 'Модель не пустила помощника: проверьте ключ доступа к ней.';
    }
    if ($http === 429) {
        return 'Модель сейчас перегружена. Подождите минуту и повторите просьбу.';
    }
    if (preg_match('/context|too long|maximum.{0,20}(length|tokens)/i', $err)) {
        return 'Разговор стал слишком длинным для модели. Нажмите «Новый разговор» и повторите просьбу.';
    }
    if ($http >= 500) {
        return 'Модель сейчас не отвечает. Попробуйте ещё раз через минуту.';
    }
    return 'Помощник не смог выполнить просьбу: модель не приняла запрос. Попробуйте ещё раз; если повторится, нажмите «Ошибка» внизу.';
}

/** Сервер явно отказался принимать инструменты? */
function studio_llm_no_tools_error(string $err): bool
{
    return (bool)preg_match('/does not support tools|tool.?choice|enable-auto-tool-choice|tools? (are|is) not supported|unsupported.*tool|tool.*not supported|no tool parser/i', $err);
}

/**
 * Один запрос к модели. $messages — в формате Ollama (с system первым), $tools — описания
 * (как у Ollama/OpenAI). Пока модель думает, раз в 10 секунд вызывается $beat (держит соединение).
 * Возвращает ['ok', 'http', 'error', 'content', 'tool_calls' (формат Ollama), 'model', 'finish',
 * 'usage' => [prompt, completion], 'raw', 'textTools' (инструменты ушли текстом)].
 */
function studio_llm_chat(array &$cfg, array $messages, array $tools, array $opt, ?callable $beat = null, ?callable $enrich = null): array
{
    $noTools = studio_llm_cache_get('notools|' . $cfg['url'] . '|' . $cfg['model'], 86400) !== null
        || studio_llm_cache_get('losttools|' . $cfg['url'] . '|' . $cfg['model'], 3600) !== null;
    $textTools = false;
    $tools = studio_llm_wire($tools, 'tools');
    $messages = studio_llm_wire_history($messages);
    if ($tools && $noTools) {
        $messages = studio_llm_history_as_text($messages);
        $messages[0]['content'] = (string)$messages[0]['content'] . studio_llm_text_tools_prompt($tools);
        $tools = [];
        $textTools = true;
    }
    $attempts = $cfg['api'] === 'auto' ? ['ollama', 'openai'] : [$cfg['api']];
    $last = ['ok' => false, 'http' => 0, 'error' => 'нет ответа', 'raw' => null];
    foreach ($attempts as $api) {
        if ($api === 'ollama') {
            $payload = [
                'model' => $cfg['model'],
                'messages' => $messages,
                'stream' => false,
                'think' => false,
                'options' => [
                    'temperature' => $opt['temperature'] ?? 0.2,
                    'num_predict' => max(256, (int)($opt['max_tokens'] ?? 2048)),
                    'num_ctx' => $cfg['ctx'],
                ],
            ];
            if (!empty($opt['json'])) {
                $payload['format'] = 'json';
            }
            if ($tools) {
                $payload['tools'] = $tools;
            }
            $endpoint = $cfg['url'] . '/api/chat';
        } else {
            $payload = [
                'model' => $cfg['model'],
                'messages' => studio_llm_to_openai($messages),
                'stream' => false,
                'temperature' => $opt['temperature'] ?? 0.2,
                'max_tokens' => max(256, (int)($opt['max_tokens'] ?? 2048)),
            ];
            if (!empty($opt['json'])) {
                $payload['response_format'] = ['type' => 'json_object'];
            }
            if ($tools) {
                $payload['tools'] = $tools;
                $payload['tool_choice'] = 'auto';
            }
            $endpoint = studio_llm_openai_base($cfg['url']) . '/chat/completions';
        }
        if ($enrich) {
            $enrich($payload);
        }
        $r = studio_llm_post($cfg, $endpoint, $payload, (int)($opt['timeout'] ?? 180), $beat);
        // Протокол не тот (нет такого адреса) — пробуем следующий.
        if (($r['http'] === 404 || $r['http'] === 405) && count($attempts) > 1 && $api === 'ollama') {
            $last = $r;
            continue;
        }
        $res = $r['raw'];
        if ($r['error'] === '' && is_array($res) && !isset($res['error'])) {
            if ($cfg['api'] === 'auto') {
                $cfg['api'] = $api;
                studio_llm_cache_put('models|' . $cfg['url'] . '|auto', ['models' => null, 'api' => $api]);
            }
            $answer = studio_llm_normalize($api, $res, $cfg['model'], $r['http'], $textTools);
            // «Вызываю инструмент» — а самого вызова нет: сервер модели или шлюз его потерял. Человек видел бы
            // молчание. Повторяем ту же просьбу, описав инструменты текстом, и дальше на час остаёмся на этом способе.
            if ($tools && !$answer['tool_calls'] && !$answer['badArgs'] && ($answer['content'] === '' || in_array($answer['finish'], ['tool_calls', 'function_call'], true)) && $answer['finish'] !== 'length') {
                $asText = studio_llm_history_as_text($messages);
                $asText[0]['content'] = (string)$asText[0]['content'] . studio_llm_text_tools_prompt($tools);
                $again = studio_llm_chat_once($cfg, $api, $asText, $opt, $beat, $enrich);
                if ($again['ok'] && ($again['content'] !== '' || $again['tool_calls'])) {
                    $again['textTools'] = true;
                    $again['debug'] = 'повтор текстом; первый ответ: ' . $answer['debug'];
                    if ($again['tool_calls'] || str_contains($again['content'], '{')) {
                        studio_llm_cache_put('losttools|' . $cfg['url'] . '|' . $cfg['model'], ['since' => time()]);
                    }
                    return $again;
                }
            }
            return $answer;
        }
        $err = $r['error'];
        if (is_array($res) && isset($res['error'])) {
            $err = is_array($res['error']) ? (string)($res['error']['message'] ?? json_encode($res['error'], JSON_UNESCAPED_UNICODE)) : (string)$res['error'];
        } elseif ($err === '' && is_string($res ?? null)) {
            $err = $res;
        }
        // Сервер не принимает инструменты — запоминаем и повторяем с текстовым протоколом.
        $badTools = $tools && studio_llm_bad_tools_error($err);
        if ($tools && ($badTools || studio_llm_no_tools_error($err))) {
            if (!$badTools) studio_llm_cache_put('notools|' . $cfg['url'] . '|' . $cfg['model'], ['since' => time()]);
            $messages = studio_llm_history_as_text($messages);
            $messages[0]['content'] = (string)$messages[0]['content'] . studio_llm_text_tools_prompt($tools);
            $tools = [];
            $textTools = true;
            $r2 = studio_llm_chat_once($cfg, $api, $messages, $opt, $beat, $enrich);
            $r2['textTools'] = true;
            return $r2;
        }
        return ['ok' => false, 'http' => $r['http'], 'error' => $err !== '' ? $err : ('HTTP ' . $r['http']), 'raw' => $res, 'textTools' => $textTools];
    }
    return $last + ['textTools' => $textTools];
}

/** Повтор запроса тем же протоколом без инструментов. */
function studio_llm_chat_once(array &$cfg, string $api, array $messages, array $opt, ?callable $beat, ?callable $enrich): array
{
    $saved = $cfg['api'];
    $cfg['api'] = $api;
    $r = studio_llm_chat($cfg, $messages, [], $opt, $beat, $enrich);
    if ($saved !== 'auto') {
        $cfg['api'] = $saved;
    }
    return $r;
}

/** POST с «пульсом»: пока модель думает, $beat вызывается раз в 10 секунд. */
function studio_llm_post(array $cfg, string $url, array $payload, int $timeout, ?callable $beat): array
{
    $ch = curl_init($url);
    $headers = ['Content-Type: application/json', 'Accept: application/json'];
    if (($cfg['key'] ?? '') !== '') {
        $headers[] = 'Authorization: Bearer ' . $cfg['key'];
    }
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => max(30, $timeout),
    ]);
    $started = microtime(true);
    $mh = curl_multi_init();
    curl_multi_add_handle($mh, $ch);
    $lastBeat = microtime(true);
    do {
        $status = curl_multi_exec($mh, $running);
        if ($running) {
            curl_multi_select($mh, 1.0);
        }
        if ($beat && microtime(true) - $lastBeat >= 10) {
            $beat();
            $lastBeat = microtime(true);
        }
    } while ($running && $status === CURLM_OK);
    $body = curl_multi_getcontent($ch);
    $err = curl_error($ch);
    if ($err === '') {
        $info = curl_multi_info_read($mh);
        if (is_array($info) && ($info['result'] ?? CURLE_OK) !== CURLE_OK) {
            $err = curl_strerror((int)$info['result']);
        }
    }
    $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_multi_remove_handle($mh, $ch);
    curl_multi_close($mh);
    curl_close($ch);
    if ($http === 0 && $err === '') {
        $err = 'нет ответа от модели за ' . round(microtime(true) - $started) . ' с';
    }
    $raw = null;
    if (is_string($body) && $body !== '') {
        $raw = json_decode($body, true);
        if (!is_array($raw)) {
            $raw = $http >= 400 ? mb_substr(trim(strip_tags($body)), 0, 300) : null;
        }
    }
    if ($err === '' && $raw === null) {
        $err = $http >= 300 && $http < 400
            ? 'по этому адресу отвечает не сервер модели, а веб-сайт (переадресация, HTTP ' . $http . '): проверьте адрес и порт — у Ollama обычно :11434'
            : 'модель вернула непонятный ответ (HTTP ' . $http . ')';
    }
    return ['http' => $http, 'error' => $err, 'raw' => $raw];
}

/**
 * Вызовы инструментов, написанные текстом, и очищенный от разметки текст: [[вызов, …], текст].
 * Понимает Qwen/GLM XML (<function=имя><parameter=ключ>значение</parameter></function>, в том числе
 * с именами в кавычках и без начала вызова), GLM (<tool_call>имя<arg_key>…</arg_key><arg_value>…</arg_value>)
 * и Hermes (<tool_call>{"name":…,"arguments":…}</tool_call>).
 */
function studio_llm_markup_calls(string $content): array
{
    if (!preg_match('~</?(?:tool_call|function|parameter|arg_key|arg_value)\b|<?function=|<?parameter=~', $content)) {
        return [[], $content];
    }
    $calls = [];
    $value = static function (string $raw) {
        $raw = trim($raw);
        $j = json_decode($raw, true);
        return ($j !== null || $raw === 'null') ? $j : $raw;
    };
    $name = '["\']?([A-Za-z0-9_.\-]+)["\']?';
    // Qwen/GLM XML: с обёрткой <tool_call> или без неё, с закрывающими тегами или без.
    if (preg_match_all('~(?:<tool_call>\s*)?<?function=' . $name . '>(.*?)(?:</function>(?:\s*</tool_call>)?|(?=<?function=)|\z)~s', $content, $m, PREG_SET_ORDER)) {
        foreach ($m as $one) {
            $args = [];
            if (preg_match_all('~<?parameter=' . $name . '>(.*?)(?:</parameter>|(?=<?parameter=)|(?=</function>)|\z)~s', $one[2], $pm, PREG_SET_ORDER)) {
                foreach ($pm as $p) {
                    $args[$p[1]] = $value($p[2]);
                }
            }
            $calls[] = ['function' => ['name' => $one[1], 'arguments' => $args ?: new stdClass()]];
            $content = str_replace($one[0], '', $content);
        }
    }
    // GLM: <tool_call>имя <arg_key>k</arg_key> <arg_value>v</arg_value> … </tool_call>
    if (preg_match_all('~<tool_call>\s*([A-Za-z0-9_.\-]+)\s*((?:<arg_key>.*?</arg_key>\s*<arg_value>.*?</arg_value>\s*)*)</tool_call>~s', $content, $m, PREG_SET_ORDER)) {
        foreach ($m as $one) {
            $args = [];
            if (preg_match_all('~<arg_key>(.*?)</arg_key>\s*<arg_value>(.*?)</arg_value>~s', $one[2], $pm, PREG_SET_ORDER)) {
                foreach ($pm as $p) {
                    $args[trim($p[1])] = $value($p[2]);
                }
            }
            $calls[] = ['function' => ['name' => $one[1], 'arguments' => $args ?: new stdClass()]];
            $content = str_replace($one[0], '', $content);
        }
    }
    // Hermes: JSON внутри <tool_call>.
    if (preg_match_all('~<tool_call>\s*(\{.*?\})\s*</tool_call>~s', $content, $m, PREG_SET_ORDER)) {
        foreach ($m as $one) {
            $j = json_decode($one[1], true);
            if (is_array($j) && isset($j['name'])) {
                $args = $j['arguments'] ?? ($j['parameters'] ?? []);
                if (is_string($args)) {
                    $args = json_decode($args, true) ?: [];
                }
                $calls[] = ['function' => ['name' => (string)$j['name'], 'arguments' => $args ?: new stdClass()]];
                $content = str_replace($one[0], '', $content);
            }
        }
    }
    // Обрывки разметки, которые остались после того, как сервер сам разобрал вызов:
    // «<parameter="query">…</parameter>», «</function>», «<tool_call>» и т. п.
    $content = preg_replace('~<?parameter=' . $name . '>.*?(?:</parameter>|\z)~s', '', $content) ?? $content;
    $content = preg_replace('~<arg_key>.*?</arg_key>|<arg_value>.*?</arg_value>~s', '', $content) ?? $content;
    $content = preg_replace('~</?(?:tool_call|function|parameter|arg_key|arg_value)\b[^>]*>|<?function=' . $name . '>~', '', $content) ?? $content;
    return [$calls, trim($content)];
}

// ---------------------------------------------------------------- вызовы инструментов «как попало»
// Модель за шлюзом нередко пишет вызов обычным текстом, и каждый раз по-своему: JSON в блоке кода, несколько
// JSON подряд, незакрытый <tool_call>, run_command({...}), лишняя или недостающая скобка. Человеку такой
// «код» ничего не говорит, а помощник на нём останавливался. Здесь разбираем всё, что можно понять однозначно:
// имя обязано совпасть с именем настоящего инструмента.

/** Конец JSON-значения, начатого в $from ('{' или '['): [конец, чего не хватило для закрытия, оборвано ли внутри строки]. */
function studio_llm_json_span(string $s, int $from): array
{
    $stack = '';
    $inStr = false;
    $n = strlen($s);
    for ($i = $from; $i < $n; $i++) {
        $c = $s[$i];
        if ($inStr) {
            if ($c === '\\') {
                $i++;
            } elseif ($c === '"') {
                $inStr = false;
            }
            continue;
        }
        if ($c === '"') {
            $inStr = true;
        } elseif ($c === '{') {
            $stack .= '}';
        } elseif ($c === '[') {
            $stack .= ']';
        } elseif ($c === '}' || $c === ']') {
            if ($stack === '' || substr($stack, -1) !== $c) {
                return [$i, strrev($stack), false];
            }
            $stack = substr($stack, 0, -1);
            if ($stack === '') {
                return [$i + 1, '', false];
            }
        }
    }
    return [$n, strrev($stack), $inStr];
}

/** JSON с обычными ошибками моделей: запятая перед скобкой, переносы внутри строк, True/None, одинарные кавычки. */
function studio_llm_json_soft(string $raw)
{
    $j = json_decode($raw, true);
    if ($j !== null) {
        return $j;
    }
    $fix = preg_replace('~,\s*([}\]])~', '$1', $raw) ?? $raw;
    $fix = preg_replace_callback('~"(?:[^"\\\\]|\\\\.)*"~s', static fn($m) => strtr($m[0], ["\n" => '\\n', "\r" => '', "\t" => '\\t']), $fix) ?? $fix;
    $j = json_decode($fix, true);
    if ($j !== null) {
        return $j;
    }
    if (!str_contains($fix, '"')) {
        $fix = str_replace("'", '"', $fix);
    }
    $fix = preg_replace(['~(?<=[:\[,\s])True\b~', '~(?<=[:\[,\s])False\b~', '~(?<=[:\[,\s])None\b~'], ['true', 'false', 'null'], $fix) ?? $fix;
    return json_decode($fix, true);
}

/** Одно JSON-значение → список вызовов (пустой, если это не вызов). */
function studio_llm_value_calls($v, array $names, int $depth = 0): array
{
    if (!is_array($v) || !$v || $depth > 3) {
        return [];
    }
    $known = array_flip($names);
    $call = static function (string $name, $args): array {
        if (is_string($args)) {
            $args = studio_llm_json_soft($args);
        }
        return ['function' => ['name' => $name, 'arguments' => is_array($args) && $args ? $args : new stdClass()]];
    };
    if (array_is_list($v)) {
        $out = [];
        foreach ($v as $one) {
            $got = studio_llm_value_calls($one, $names, $depth + 1);
            if (!$got) {
                return [];                        // список вперемешку с чем-то другим — это не вызовы
            }
            array_push($out, ...$got);
        }
        return $out;
    }
    foreach (['tool_calls', 'tool_call', 'calls', 'function_call'] as $k) {
        if (isset($v[$k]) && is_array($v[$k])) {
            return studio_llm_value_calls($v[$k], $names, $depth + 1);
        }
    }
    if (isset($v['function']) && is_array($v['function'])) {
        return studio_llm_value_calls($v['function'], $names, $depth + 1);
    }
    foreach (['name', 'tool', 'tool_name', 'function', 'action'] as $k) {
        if (isset($v[$k]) && is_string($v[$k]) && isset($known[$v[$k]])) {
            foreach (['arguments', 'parameters', 'args', 'input'] as $a) {
                if (array_key_exists($a, $v)) {
                    return [$call($v[$k], $v[$a])];
                }
            }
            $rest = $v;
            unset($rest[$k], $rest['type']);
            if (count($rest) === 1 && isset($rest['params']) && $v[$k] !== 'run_command' && $v[$k] !== 'open_command') {
                $rest = $rest['params'];
            }
            return [$call($v[$k], $rest)];
        }
    }
    if (count($v) === 1 && isset($known[(string)array_key_first($v)])) {
        return [$call((string)array_key_first($v), reset($v))];
    }
    // Голая команда редактора: {"id": "layer.new", "params": {…}}
    if (isset($known['run_command'])) {
        $id = $v['id'] ?? ($v['command'] ?? null);
        if (is_string($id) && preg_match('~^[A-Za-z][\w-]*(\.[\w-]+)*$~', $id) && !array_diff(array_keys($v), ['id', 'command', 'params', 'arguments', 'args'])
            && (count($v) > 1 || str_contains($id, '.'))) {
            return [$call('run_command', ['id' => $id, 'params' => $v['params'] ?? ($v['arguments'] ?? ($v['args'] ?? new stdClass()))])];
        }
    }
    return [];
}

/**
 * Ищет вызовы в свободном тексте. Возвращает [вызовы, текст без них, осталось ли в тексте что-то похожее на вызов].
 * $cut — ответ оборван по длине: недописанный вызов не достраиваем, иначе выполнится половина задуманного.
 */
function studio_llm_loose_calls(string $content, array $names, bool $cut = false): array
{
    if ($content === '' || !$names) {
        return [[], $content, false];
    }
    $alt = implode('|', array_map(static fn($n) => preg_quote($n, '~'), $names));
    $calls = [];
    $text = '';
    $pos = 0;
    $n = strlen($content);
    $guard = 0;
    while ($pos < $n && $guard++ < 400) {
        $at = $pos + strcspn($content, '{[(', $pos);
        if ($at >= $n) {
            break;
        }
        $before = substr($content, $pos, $at - $pos);
        // Имя инструмента прямо перед скобкой: run_command({…}), run_command: {…}, <run_command>{…}
        $named = preg_match('~(?:functions\.)?["\'`<]?(' . $alt . ')["\'`>]?\s*[:=]?\s*$~', $before, $nm) ? $nm : null;
        if ($content[$at] === '(') {
            if (!$named) {
                $text .= $before . '(';
                $pos = $at + 1;
                continue;
            }
            $in = $at + 1 + strspn($content, " \t\r\n", $at + 1);
            $args = [];
            $end = null;
            if ($in < $n && $content[$in] === ')') {
                $end = $in + 1;
            } elseif ($in < $n && $content[$in] === '{') {
                [$to, $miss, $broken] = studio_llm_json_span($content, $in);
                $args = $broken || ($miss !== '' && $cut) ? null : studio_llm_json_soft(substr($content, $in, $to - $in) . $miss);
                if (is_array($args)) {
                    $end = $to + strspn($content, " \t\r\n);", $to);
                }
            } else {                              // run_command(id="layer.new", params={…})
                $p = $in;
                while (preg_match('~\G[\s,]*([A-Za-z_]\w*)\s*=\s*~', $content, $km, 0, $p)) {
                    $p += strlen($km[0]);
                    if ($p < $n && ($content[$p] === '{' || $content[$p] === '[')) {
                        [$to, $miss, $broken] = studio_llm_json_span($content, $p);
                        $val = $broken || $miss !== '' ? null : studio_llm_json_soft(substr($content, $p, $to - $p));
                        if ($val === null) {
                            break;
                        }
                        $args[$km[1]] = $val;
                        $p = $to;
                    } elseif (preg_match('~\G("(?:[^"\\\\]|\\\\.)*"|\'[^\']*\'|[^,()\s]+)~s', $content, $vm, 0, $p)) {
                        $raw = $vm[1][0] === "'" ? '"' . addcslashes(substr($vm[1], 1, -1), '"\\') . '"' : $vm[1];
                        $args[$km[1]] = studio_llm_json_soft($raw) ?? $vm[1];
                        $p += strlen($vm[1]);
                    } else {
                        break;
                    }
                }
                if ($args && preg_match('~\G[\s,]*\)[;\s]*~', $content, $em, 0, $p)) {
                    $end = $p + strlen($em[0]);
                }
            }
            if ($end === null) {
                $text .= $before . '(';
                $pos = $at + 1;
                continue;
            }
            $text .= substr($before, 0, strlen($before) - strlen($named[0]));
            $calls[] = ['function' => ['name' => $named[1], 'arguments' => $args ?: new stdClass()]];
            $pos = $end;
            continue;
        }
        [$to, $miss, $broken] = studio_llm_json_span($content, $at);
        $chunk = substr($content, $at, $to - $at);
        if ($miss !== '') {                       // скобки не закрыты: дальше может идти закрывающий тег или блок кода
            $chunk = preg_replace('~\s*(?:</?\w+>|```)[\s\S]*$~', '', $chunk) ?? $chunk;
            [, $miss, $broken] = studio_llm_json_span($chunk, 0);
        }
        $val = $broken || ($miss !== '' && $cut) ? null : studio_llm_json_soft($chunk . $miss);
        $got = studio_llm_value_calls($val, $names);
        if (!$got && $named && is_array($val) && !array_is_list($val)) {
            $got = [['function' => ['name' => $named[1], 'arguments' => $val]]];
            $before = substr($before, 0, strlen($before) - strlen($named[0]));
        }
        if ($got) {
            array_push($calls, ...$got);
            $text .= $named ? (preg_replace('~(?:functions\.)?["\'`<]?(?:' . $alt . ')["\'`>]?\s*[:=]?\s*$~', '', $before) ?? $before) : $before;
            $pos = $to + strspn($content, " \t\r\n}],;", $to);
        } else {
            $text .= $before . $content[$at];
            $pos = $at + 1;
        }
    }
    $text .= substr($content, min($pos, $n));
    if ($calls) {
        // Пустые блоки кода и обёртки, оставшиеся вокруг вынутых вызовов.
        $text = preg_replace(['~```[\w-]*\s*```~', '~</?(?:' . $alt . ')\s*/?>~', '~<\|?/?tool_calls?\|?>|\[/?TOOL_CALLS?\]~i', '~```[\w-]*\s*$~', '~^\s*(?:json|tool_code|tool_call)\s*$~mi'], '', $text) ?? $text;
    }
    $text = trim($text);
    $left = (bool)preg_match('~["\'](?:arguments|parameters|tool_calls)["\']\s*:|\b(?:' . $alt . ')\s*["\'`]?\s*[({]|["\'](?:' . $alt . ')["\']|</?tool_call|<?function=~', $text);
    return [array_slice($calls, 0, 24), $text, $left];
}

/** Ответ сервера (Ollama или OpenAI) → {ok, content, tool_calls, …} в одном виде. */
function studio_llm_normalize(string $api, array $res, string $model, int $http, bool $textTools): array
{
    if ($api === 'openai') {
        $choice = $res['choices'][0] ?? [];
        $msg = is_array($choice['message'] ?? null) ? $choice['message'] : [];
        $usage = ['prompt' => (int)($res['usage']['prompt_tokens'] ?? 0), 'completion' => (int)($res['usage']['completion_tokens'] ?? 0)];
        $finish = (string)($choice['finish_reason'] ?? '');
    } else {
        $msg = is_array($res['message'] ?? null) ? $res['message'] : [];
        $usage = ['prompt' => (int)($res['prompt_eval_count'] ?? 0), 'completion' => (int)($res['eval_count'] ?? 0)];
        $finish = (string)($res['done_reason'] ?? '');
    }
    $calls = [];
    $badArgs = false;
    // Обычно это список {function: {name, arguments}}, но шлюзы пересобирают его по-своему: один вызов без списка,
    // {name, arguments} без обёртки, строка JSON, старое поле function_call.
    $given = $msg['tool_calls'] ?? ($choice['tool_calls'] ?? []);
    if (is_string($given)) {
        $given = studio_llm_json_soft($given);
    }
    $given = is_array($given) ? $given : [];
    if (isset($given['function']) || isset($given['name'])) {
        $given = [$given];
    }
    if (!$given && is_array($msg['function_call'] ?? null)) {
        $given = [$msg['function_call']];
    }
    foreach ($given as $c) {
        if (is_string($c)) {
            $c = studio_llm_json_soft($c);
        }
        $fn = is_array($c) ? ($c['function'] ?? $c) : null;
        if (is_string($fn)) {
            $fn = str_starts_with(trim($fn), '{') ? studio_llm_json_soft($fn) : ['name' => $fn] + $c;
        }
        if (!is_array($fn) || !is_string($fn['name'] ?? null) || $fn['name'] === '') {
            continue;
        }
        $args = $fn['arguments'] ?? ($fn['parameters'] ?? ($fn['args'] ?? []));
        if (is_string($args)) {
            // Параметры, оборванные на полуслове или с ошибкой, нельзя превращать в пустые: команда выполнится не так.
            $decoded = trim($args) === '' ? [] : studio_llm_json_soft($args);
            if (!is_array($decoded)) {
                $badArgs = true;
                continue;
            }
            $args = $decoded;
        }
        $calls[] = ['function' => ['name' => (string)$fn['name'], 'arguments' => $args ?: new stdClass()]];
    }
    $content = $msg['content'] ?? '';
    if (is_array($content)) {
        $text = '';
        foreach ($content as $part) {
            $text .= is_array($part) ? (string)($part['text'] ?? '') : (string)$part;
        }
        $content = $text;
    }
    // Размышления модели (<think>…</think>) пользователю не показываем.
    $content = trim((string)preg_replace('#<think>[\s\S]*?</think>#', '', (string)$content));
    // Вызов, оставшийся в «размышлениях»: некоторые серверы кладут его туда вместе с рассуждением.
    if (!$calls && $content === '') {
        foreach (['reasoning_content', 'reasoning', 'thinking'] as $k) {
            if (is_string($msg[$k] ?? null) && preg_match('~<tool_call>[\s\S]*|<function=[\s\S]*~', $msg[$k], $hidden)) {
                $content = $hidden[0];
                break;
            }
        }
    }
    // Модель зациклилась и пишет одно и то же: оставляем начало, панель попросит ответить заново.
    if (preg_match_all('~(.{3,60}?)\1{9,}~u', $content, $loops, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
        foreach ($loops as $l) {
            if (preg_match('~\p{L}{2}~u', $l[1][0])) { // черта из дефисов — не зацикливание
                $content = trim(substr($content, 0, $l[0][1]));
                $finish = 'length';
                break;
            }
        }
    }
    // Вызовы инструментов, которые модель написала текстом (разметка Qwen/GLM/Hermes): если сервер
    // их не разобрал — разбираем сами; если разобрал, но оставил обрывки в тексте — убираем их,
    // чтобы в панели не появлялись сообщения вроде «</function>».
    [$markupCalls, $content] = studio_llm_markup_calls($content);
    if (!$calls && $markupCalls) {
        $calls = $markupCalls;
        $textTools = true;
    }
    return [
        'ok' => true,
        'http' => $http,
        'error' => '',
        'content' => $content,
        'tool_calls' => $calls,
        'model' => (string)($res['model'] ?? $model),
        'finish' => $finish,
        'usage' => $usage,
        'raw' => $res,
        'badArgs' => $badArgs,
        'textTools' => $textTools,
        // Пустой ответ: что именно пришло от сервера модели — попадёт в сообщение об ошибке.
        'debug' => !$calls && $content === '' ? 'finish=' . $finish . ' ' . mb_substr((string)json_encode($msg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 0, 500) : '',
    ];
}
