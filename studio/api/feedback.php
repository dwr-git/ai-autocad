<?php
// feedback.php — «жук» и «лампочка»: сообщения об ошибках и идеи от пользователей программ AI.
//
// Один и тот же файл во всех наших программах (AI Текст, AI Таблицы, AI Презентации, AI PDF, AI Фото,
// AI Вектор, AI Вёрстка, AI Макеты, AI Чертежи, AI Анимация, AI Звук, AI Видео): лежит в <программа>/api/.
// Сообщения всех программ складываются в ОДНУ общую папку, поэтому страницу разработчика можно открыть
// из любой программы:   /<любая программа>/api/feedback.php?admin
// Файл можно положить и отдельно — он ни от чего не зависит: например как /feedback/index.php, тогда страница
// разработчика открывается по адресу /feedback/ (без «?admin»).
//
// Для пользователя (панель помощника):
//   POST {action:"send", kind:"bug"|"idea", text, shot?: base64 JPEG/PNG, app, appName, build, meta} → {ok, id}
//   GET  ?action=mine                      → {ok, items:[…], unread} — свои обращения и ответы на них
//   POST {action:"seen", ids:[…]}          → {ok}
//   GET  ?action=shot&id=…                 → снимок экрана (свой; разработчику — любой)
// Для разработчика (см. «Кто разработчик» ниже):
//   GET  ?admin                            → страница «Обратная связь»
//   GET  ?action=list                      → {ok, items:[…]}
//   POST {action:"export", scope:"new"|"open"|"all"} → zip-пакет: feedback.json, shots/, replies.json (шаблон ответов)
//   POST {action:"replies", replies:[{id, status, text, build}]} → ответы пользователям (пакет ответов)
//   POST {action:"reply", id, status, text, build} → один ответ
//   POST ?action=import  (тело — zip-пакет с другого сервера) → {ok, added, skipped}
//   POST {action:"delete", id}             → {ok}
//
// Настройки (.env системы или окружение):
//   AI_FEEDBACK_DIR        где хранить (по умолчанию storage/feedback рядом с корнем сайта, как у файлов программ)
//   AI_FEEDBACK_ADMINS     кто, кроме суперадминистратора, видит страницу разработчика: логины или id через запятую
//   AI_FEEDBACK_TG_TOKEN   токен бота Telegram и
//   AI_FEEDBACK_TG_CHAT    чат, куда присылать новые сообщения (необязательно; без них Telegram не используется)
//   AI_FEEDBACK_TG_PROXY   прокси для обращения к Telegram, если он нужен (например http://user:pass@host:port)
//   AI_FEEDBACK_ALLOW_ANON 1 — работать без входа (только для проверки на localhost!)
//
// Кто разработчик: суперадминистратор системы (isSuperAdmin() из auth.php) и те, кто перечислен в AI_FEEDBACK_ADMINS.

declare(strict_types=1);

header('Cache-Control: no-store, max-age=0');
header('X-Content-Type-Options: nosniff');
ini_set('display_errors', '0');

const FB_MAX_TEXT = 6000;
const FB_MAX_SHOT = 5 * 1024 * 1024;
const FB_MAX_PER_DAY = 60;
const FB_MAX_IMPORT = 300 * 1024 * 1024;
const FB_ID = '/^[0-9]{8}-[0-9]{6}-[0-9a-f]{6}$/';
const FB_STATUS = [
    'fixed' => 'Исправлено',
    'done' => 'Сделано',
    'planned' => 'В работе',
    'question' => 'Нужны подробности',
    'declined' => 'Не будем делать',
    'info' => 'Ответ',
];

function fb_json(array $data, int $http = 200): void
{
    http_response_code($http);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function fb_fail(int $http, string $message, array $extra = []): void
{
    fb_json(['ok' => false, 'error' => $message] + $extra, $http);
}

set_exception_handler(static function (Throwable $e): void {
    error_log('feedback: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && (isset($_GET['admin']) || !isset($_GET['action']))) {
        http_response_code(500);
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><meta charset="utf-8"><title>Обратная связь</title><body style="font:15px/1.6 system-ui,sans-serif;background:#12121a;color:#e8e8f0;padding:40px">'
            . '<h2>Страница не открылась</h2><p>' . htmlspecialchars($e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')') . '</p></body>';
        exit;
    }
    fb_fail(500, 'Внутренняя ошибка. Подробности — в журнале PHP.');
});

// ---------------------------------------------------------------- настройки
/** Значение из .env системы (ищется вверх от этой папки, затем /app/.env) или из окружения. */
function fb_env(string $name, string $default = ''): string
{
    static $file = null;
    if ($file === null) {
        $file = [];
        $paths = [];
        $custom = getenv('AI_ENV_FILE');
        if (is_string($custom) && $custom !== '') {
            $paths[] = $custom;
        }
        $dir = __DIR__;
        for ($i = 0; $i < 6; $i++) {
            $paths[] = $dir . '/.env';
            $up = dirname($dir);
            if ($up === $dir) {
                break;
            }
            $dir = $up;
        }
        $paths[] = '/app/.env';
        foreach ($paths as $p) {
            if (!@is_file($p) || !@is_readable($p)) {
                continue;
            }
            foreach ((array)@file($p, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                $line = trim((string)$line);
                if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
                    continue;
                }
                [$k, $v] = explode('=', $line, 2);
                $k = trim(preg_replace('/^export\s+/', '', $k) ?? $k);
                $v = trim($v);
                if (strlen($v) >= 2 && ($v[0] === '"' || $v[0] === "'") && substr($v, -1) === $v[0]) {
                    $v = substr($v, 1, -1);
                }
                $file[$k] = $v;
            }
            break;
        }
    }
    if (isset($file[$name]) && $file[$name] !== '') {
        return $file[$name];
    }
    $v = getenv($name);
    return ($v === false || $v === '') ? $default : (string)$v;
}

// ---------------------------------------------------------------- кто это
$FB_USER = ['id' => 'local', 'login' => 'local'];
$FB_ADMIN = false;
// Запрос страницы разработчика (а не данных): /feedback/ или ?admin.
$FB_PAGE = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && (isset($_GET['admin']) || !isset($_GET['action']));
$FB_AUTH_FILE = '';
$FB_ANON = fb_env('AI_FEEDBACK_ALLOW_ANON') === '1';
// ВАЖНО: auth.php подключается здесь, на верхнем уровне файла, а не внутри функции: он создаёт глобальные
// переменные ($auth, настройки config.php), и внутри функции они оказались бы локальными — getCurrentUser()
// и isSuperAdmin() тогда падают с ошибкой.
if (is_file(__DIR__ . '/settings.php')) {
    // Внутри программы — те же настройки входа, что у её помощника и файлов.
    if (is_file(__DIR__ . '/llm.php')) {
        require_once __DIR__ . '/llm.php';
    }
    $fbSettings = require __DIR__ . '/settings.php';
    if (is_array($fbSettings)) {
        $FB_AUTH_FILE = (string)($fbSettings['auth_file'] ?? '');
        $FB_ANON = $FB_ANON || !empty($fbSettings['allow_anonymous']);
    }
    unset($fbSettings);
}
if ($FB_AUTH_FILE === '') {
    $FB_AUTH_FILE = fb_env('AI_FEEDBACK_AUTH_FILE');
}
if ($FB_AUTH_FILE === '') {
    foreach ([__DIR__ . '/../auth.php', __DIR__ . '/../../auth.php', __DIR__ . '/../../../auth.php', '/app/src/auth.php'] as $fbPath) {
        if (is_file($fbPath)) {
            $FB_AUTH_FILE = $fbPath;
            break;
        }
    }
    unset($fbPath);
}
if ($FB_AUTH_FILE !== '' && is_file($FB_AUTH_FILE)) {
    require_once $FB_AUTH_FILE;
    if (!function_exists('isLoggedIn') || !isLoggedIn()) {
        if ($FB_PAGE) {                                // как остальные страницы суперадминистратора
            header('Location: /login');
            exit;
        }
        fb_fail(401, 'Войдите в систему.', ['login' => true]);
    }
    $fbU = function_exists('getCurrentUser') ? getCurrentUser() : null;
    $fbId = is_array($fbU) ? ($fbU['id'] ?? $fbU['login'] ?? null) : null;
    if ($fbId === null || $fbId === '') {
        fb_fail(500, 'auth.php не сообщил, кто вошёл (getCurrentUser).');
    }
    $FB_USER = ['id' => (string)$fbId, 'login' => (string)(is_array($fbU) ? ($fbU['login'] ?? $fbId) : $fbId)];
    $FB_ADMIN = function_exists('isSuperAdmin') && (bool)isSuperAdmin();   // null, 0, '' — тоже «не суперадминистратор»
    if (!$FB_ADMIN) {
        $fbList = array_filter(array_map('trim', explode(',', fb_env('AI_FEEDBACK_ADMINS'))), static fn($x) => $x !== '');
        $FB_ADMIN = in_array($FB_USER['id'], $fbList, true) || in_array($FB_USER['login'], $fbList, true);
        unset($fbList);
    }
    unset($fbU, $fbId);
} elseif ($FB_ANON) {
    $FB_ADMIN = true; // проверка на localhost
} else {
    fb_fail(500, 'Не найден auth.php системы (AI_FEEDBACK_AUTH_FILE).');
}
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

// ---------------------------------------------------------------- где лежат сообщения
function fb_root(): string
{
    static $root = null;
    if ($root !== null) {
        return $root;
    }
    $env = fb_env('AI_FEEDBACK_DIR');
    $candidates = [];
    if ($env !== '') {
        $candidates[] = rtrim($env, '/');
    } else {
        $docRoot = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), '/');
        $parent = $docRoot !== '' ? dirname($docRoot) : '';
        if ($parent !== '' && $parent !== '/' && is_dir("$parent/storage")) {
            $candidates[] = "$parent/storage/feedback";
        }
        if ($parent !== '' && $parent !== '/') {
            $candidates[] = "$parent/data/feedback";
        }
        // Внутри сайта — только если больше некуда (папка закрывается .htaccess; для nginx закройте её сами).
        $candidates[] = ($docRoot !== '' ? $docRoot : dirname(__DIR__, 2)) . '/feedback-data';
    }
    foreach ($candidates as $dir) {
        if ((is_dir($dir) && is_writable($dir)) || (!is_dir($dir) && @mkdir($dir, 0770, true))) {
            foreach (['items', 'shots'] as $sub) {
                if (!is_dir("$dir/$sub")) {
                    @mkdir("$dir/$sub", 0770, true);
                }
            }
            if (!is_file("$dir/.htaccess")) {
                @file_put_contents("$dir/.htaccess", "Require all denied\n");
            }
            if (!is_file("$dir/index.html")) {
                @file_put_contents("$dir/index.html", '');
            }
            return $root = $dir;
        }
    }
    fb_fail(500, 'Не удалось создать папку для сообщений (' . ($candidates[0] ?? '?') . '). Создайте её и дайте PHP право записи или укажите AI_FEEDBACK_DIR.');
    return '';
}

function fb_valid_id(string $id): bool
{
    return (bool)preg_match(FB_ID, $id);
}

function fb_load(string $id): ?array
{
    if (!fb_valid_id($id)) {
        return null;
    }
    $raw = @file_get_contents(fb_root() . "/items/$id.json");
    $j = is_string($raw) ? json_decode($raw, true) : null;
    return is_array($j) && ($j['id'] ?? '') === $id ? $j : null;
}

function fb_save(array $item): bool
{
    $path = fb_root() . '/items/' . $item['id'] . '.json';
    $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
    $json = json_encode($item, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($json === false || @file_put_contents($tmp, $json, LOCK_EX) === false) {
        return false;
    }
    return @rename($tmp, $path);
}

/** Все сообщения, новые сверху. */
function fb_all(): array
{
    $out = [];
    foreach ((array)glob(fb_root() . '/items/*.json') as $f) {
        $j = json_decode((string)@file_get_contents((string)$f), true);
        if (is_array($j) && isset($j['id']) && fb_valid_id((string)$j['id'])) {
            $out[] = $j;
        }
    }
    usort($out, static fn($a, $b) => strcmp((string)($b['created'] ?? ''), (string)($a['created'] ?? '')));
    return $out;
}

function fb_shot_path(array $item): string
{
    $ext = (string)($item['shot'] ?? '');
    return in_array($ext, ['jpg', 'png'], true) ? fb_root() . '/shots/' . $item['id'] . '.' . $ext : '';
}

/** 'jpg' | 'png' | '' по первым байтам. */
function fb_image_kind(string $bytes): string
{
    if (strncmp($bytes, "\xFF\xD8\xFF", 3) === 0) {
        return 'jpg';
    }
    if (strncmp($bytes, "\x89PNG\r\n\x1a\n", 8) === 0) {
        return 'png';
    }
    return '';
}

function fb_text(mixed $v, int $max): string
{
    $s = is_string($v) ? $v : (is_scalar($v) ? (string)$v : '');
    $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $s) ?? '';
    return trim(mb_substr($s, 0, $max));
}

/** Разговор с помощником и последние ответы модели: без них по «помощник сломался» ничего не понять. */
function fb_talk(array $in): array
{
    $chat = [];
    foreach (array_slice(is_array($in['chat'] ?? null) ? array_values($in['chat']) : [], -30) as $c) {
        if (is_array($c) && ($t = fb_text($c['text'] ?? '', 1500)) !== '') {
            $chat[] = ['who' => fb_text($c['who'] ?? '', 30), 'text' => $t];
        }
    }
    $trace = [];
    foreach (array_slice(is_array($in['trace'] ?? null) ? array_values($in['trace']) : [], -12) as $c) {
        if (is_array($c)) {
            $trace[] = ['t' => fb_text($c['t'] ?? '', 12), 'finish' => fb_text($c['finish'] ?? '', 20), 'broken' => !empty($c['broken']), 'text' => fb_text($c['text'] ?? '', 1500),
                'calls' => array_map(static fn($x) => fb_text($x, 600), array_slice(is_array($c['calls'] ?? null) ? array_values($c['calls']) : [], 0, 24))];
        }
    }
    return [$chat, $trace];
}

/** То, что видит пользователь о своём обращении. */
function fb_public(array $it): array
{
    return [
        'id' => $it['id'],
        'kind' => $it['kind'] ?? 'bug',
        'app' => $it['app'] ?? '',
        'appName' => $it['appName'] ?? '',
        'created' => $it['created'] ?? '',
        'text' => $it['text'] ?? '',
        'shot' => ($it['shot'] ?? '') !== '',
        'reply' => $it['reply'] ?? null,
        'replySeen' => !empty($it['replySeen']),
    ];
}

function fb_apply_reply(array &$item, array $r): bool
{
    $status = (string)($r['status'] ?? 'info');
    if (!isset(FB_STATUS[$status])) {
        $status = 'info';
    }
    $text = fb_text($r['text'] ?? '', FB_MAX_TEXT);
    if ($text === '' && $status === 'info') {
        return false;
    }
    $item['reply'] = [
        'status' => $status,
        'text' => $text,
        'build' => fb_text($r['build'] ?? '', 80),
        'at' => gmdate('c'),
    ];
    $item['replySeen'] = false;
    return true;
}

// ---------------------------------------------------------------- zip без расширений PHP
/** Пишет zip (без сжатия: снимки уже сжаты) прямо в вывод. $files: имя => [путь к файлу | null, содержимое | null]. */
function fb_zip_out(array $files): void
{
    $central = '';
    $offset = 0;
    $n = 0;
    $t = getdate();
    $dosTime = ($t['hours'] << 11) | ($t['minutes'] << 5) | ($t['seconds'] >> 1);
    $dosDate = (($t['year'] - 1980) << 9) | ($t['mon'] << 5) | $t['mday'];
    foreach ($files as $name => [$path, $data]) {
        if ($data === null) {
            $data = @file_get_contents((string)$path);
            if (!is_string($data)) {
                continue;
            }
        }
        $name = (string)$name;
        $crc = crc32($data);
        $len = strlen($data);
        $head = pack('vvvvvVVVvv', 20, 0x0800, 0, $dosTime, $dosDate, $crc, $len, $len, strlen($name), 0);
        echo "PK\x03\x04", $head, $name, $data;
        $central .= "PK\x01\x02" . pack('v', 20) . $head . pack('vvvVV', 0, 0, 0, 0, $offset) . $name;
        $offset += 30 + strlen($name) + $len;
        $n++;
        unset($data);
        flush();
    }
    echo $central, "PK\x05\x06", pack('vvvvVVv', 0, 0, $n, $n, strlen($central), $offset, 0);
}

/** Читает zip: имя => содержимое. Через ZipArchive, а без него — наши собственные пакеты (без сжатия). */
function fb_zip_read(string $file): array
{
    $out = [];
    if (class_exists('ZipArchive')) {
        $z = new ZipArchive();
        if ($z->open($file) !== true) {
            return [];
        }
        for ($i = 0; $i < min($z->numFiles, 5000); $i++) {
            $st = $z->statIndex($i);
            if (!is_array($st) || ($st['size'] ?? 0) > FB_MAX_SHOT * 4) {
                continue;
            }
            $data = $z->getFromIndex($i);
            if (is_string($data)) {
                $out[(string)$st['name']] = $data;
            }
        }
        $z->close();
        return $out;
    }
    $raw = (string)@file_get_contents($file);
    $pos = 0;
    $size = strlen($raw);
    while ($pos + 30 <= $size && substr($raw, $pos, 4) === "PK\x03\x04") {
        $h = unpack('vver/vflags/vmethod/vtime/vdate/Vcrc/Vcsize/Vsize/vnlen/vxlen', substr($raw, $pos + 4, 26));
        if (!is_array($h) || $h['method'] !== 0 || ($h['flags'] & 8)) {
            break; // сжатый пакет без расширения zip прочитать нечем
        }
        $name = substr($raw, $pos + 30, $h['nlen']);
        $start = $pos + 30 + $h['nlen'] + $h['xlen'];
        if ($start + $h['csize'] > $size) {
            break;
        }
        $out[$name] = substr($raw, $start, $h['csize']);
        $pos = $start + $h['csize'];
    }
    return $out;
}

// ---------------------------------------------------------------- Telegram (необязательно)
function fb_telegram(array $item): void
{
    $token = fb_env('AI_FEEDBACK_TG_TOKEN');
    $chat = fb_env('AI_FEEDBACK_TG_CHAT');
    if ($token === '' || $chat === '' || !function_exists('curl_init')) {
        return;
    }
    $text = (($item['kind'] ?? '') === 'idea' ? "💡 Идея" : "🐞 Ошибка") . ' · ' . ($item['appName'] ?: $item['app'])
        . (($item['build'] ?? '') !== '' ? ' (сборка ' . $item['build'] . ')' : '')
        . "\nот: " . ($item['user']['login'] ?? '?') . "\n\n" . mb_substr((string)$item['text'], 0, 3000) . "\n\n№ " . $item['id'];
    $shot = fb_shot_path($item);
    $send = static function (string $method, array $fields) use ($token): void {
        $ch = curl_init("https://api.telegram.org/bot{$token}/{$method}");
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $fields, CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_TIMEOUT => 15]);
        $proxy = fb_env('AI_FEEDBACK_TG_PROXY');
        if ($proxy !== '') {
            curl_setopt($ch, CURLOPT_PROXY, $proxy);
        }
        curl_exec($ch); // не дошло — не беда: сообщение уже сохранено и видно на странице разработчика
        curl_close($ch);
    };
    if ($shot !== '' && is_file($shot)) {
        $send('sendPhoto', ['chat_id' => $chat, 'caption' => mb_substr($text, 0, 1000), 'photo' => new CURLFile($shot)]);
        if (mb_strlen($text) > 1000) {
            $send('sendMessage', ['chat_id' => $chat, 'text' => $text]);
        }
    } else {
        $send('sendMessage', ['chat_id' => $chat, 'text' => $text]);
    }
}

// ---------------------------------------------------------------- запрос
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = (string)($_GET['action'] ?? '');
$in = [];
if ($method === 'POST') {
    // Свой заголовок есть только у запросов нашей страницы: чужой сайт его подставить не может.
    if (($_SERVER['HTTP_X_STUDIO'] ?? '') !== '1') {
        fb_fail(400, 'Запрос не от панели программы.');
    }
    if ($action !== 'import') {
        $raw = (string)file_get_contents('php://input', false, null, 0, FB_MAX_SHOT * 2 + 1);
        if (strlen($raw) > FB_MAX_SHOT * 2) {
            fb_fail(413, 'Слишком большое сообщение.');
        }
        $in = json_decode($raw, true);
        if (!is_array($in)) {
            fb_fail(400, 'Ожидался JSON.');
        }
        $action = (string)($in['action'] ?? '');
    }
}

// ---- страница разработчика
// Открывается и без «?admin»: файл можно положить как /feedback/index.php и заходить по адресу /feedback/.
if ($FB_PAGE) {
    if (!$FB_ADMIN) {
        header('Location: /dashboard?error=access_denied');
        exit;
    }
    try {
        fb_admin_page();
    } catch (Throwable $e) {
        error_log('feedback page: ' . $e->getMessage());
        echo '<p style="font:15px system-ui,sans-serif;color:#e8e8f0;background:#12121a;padding:40px">Страница не открылась: ' . htmlspecialchars($e->getMessage()) . '</p>';
    }
    exit;
}

// ---- пользователь: отправить
if ($method === 'POST' && $action === 'send') {
    $kind = ($in['kind'] ?? '') === 'idea' ? 'idea' : 'bug';
    $text = fb_text($in['text'] ?? '', FB_MAX_TEXT);
    if (mb_strlen($text) < 3) {
        fb_fail(400, 'Напишите пару слов: что случилось или что предложить.');
    }
    // Сообщение из ящика неотправленных могло уже дойти (ответ потерялся по дороге) — второй раз не сохраняем.
    $cid = preg_match('/^[a-z0-9]{8,40}$/', (string)(is_string($in['cid'] ?? null) ? $in['cid'] : '')) ? (string)$in['cid'] : '';
    if ($cid !== '') {
        foreach (fb_all() as $old) {
            if (($old['cid'] ?? '') === $cid && (string)($old['user']['id'] ?? '') === $FB_USER['id']) {
                fb_json(['ok' => true, 'id' => $old['id'], 'shot' => ($old['shot'] ?? '') !== '', 'again' => true]);
            }
        }
    }
    $today = gmdate('Ymd');
    $mine = 0;
    foreach ((array)glob(fb_root() . "/items/{$today}-*.json") as $f) {
        $j = json_decode((string)@file_get_contents((string)$f), true);
        if (is_array($j) && (string)($j['user']['id'] ?? '') === $FB_USER['id'] && ($j['origin'] ?? '') === '') {
            $mine++;
        }
    }
    if ($mine >= FB_MAX_PER_DAY) {
        fb_fail(429, 'Сегодня уже отправлено много сообщений. Продолжите завтра или напишите одно общее.');
    }
    $id = gmdate('Ymd-His') . '-' . bin2hex(random_bytes(3));
    $shotExt = '';
    if (is_string($in['shot'] ?? null) && $in['shot'] !== '') {
        $b64 = preg_replace('#^data:image/[a-z]+;base64,#', '', $in['shot']) ?? '';
        $bytes = base64_decode($b64, true);
        if (is_string($bytes) && strlen($bytes) <= FB_MAX_SHOT) {
            $shotExt = fb_image_kind($bytes);
            if ($shotExt !== '' && @file_put_contents(fb_root() . "/shots/$id.$shotExt", $bytes, LOCK_EX) === false) {
                $shotExt = '';
            }
        }
    }
    $meta = [];
    foreach ((array)($in['meta'] ?? []) as $k => $v) {
        $k = fb_text($k, 40);
        if ($k === '' || count($meta) >= 24) {
            continue;
        }
        if (is_array($v)) {
            $meta[$k] = array_slice(array_map(static fn($x) => fb_text(is_scalar($x) ? $x : json_encode($x, JSON_UNESCAPED_UNICODE), 500), array_values($v)), 0, 20);
        } else {
            $meta[$k] = fb_text($v, 500);
        }
    }
    [$chat, $trace] = fb_talk($in);
    $item = [
        'id' => $id,
        'cid' => $cid,
        'chat' => $chat,
        'trace' => $trace,
        'kind' => $kind,
        'app' => preg_replace('/[^a-z0-9-]/', '', strtolower(fb_text($in['app'] ?? '', 40))) ?: 'app',
        'appName' => fb_text($in['appName'] ?? '', 60),
        'build' => fb_text($in['build'] ?? '', 20),
        'user' => $FB_USER,
        'created' => gmdate('c'),
        'text' => $text,
        'meta' => $meta,
        'shot' => $shotExt,
        'state' => 'new',
        'reply' => null,
        'replySeen' => true,
        'origin' => '',
    ];
    if (!fb_save($item)) {
        fb_fail(500, 'Не удалось сохранить сообщение на сервере.');
    }
    // Ответ пользователю — сразу; Telegram — после, чтобы не задерживать.
    http_response_code(200);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => true, 'id' => $id, 'shot' => $shotExt !== '']);
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    }
    fb_telegram($item);
    exit;
}

// ---- пользователь: свои обращения
if ($method === 'GET' && $action === 'mine') {
    $items = [];
    $unread = 0;
    foreach (fb_all() as $it) {
        if ((string)($it['user']['id'] ?? '') !== $FB_USER['id'] || ($it['origin'] ?? '') !== '') {
            continue;
        }
        $p = fb_public($it);
        if ($p['reply'] !== null && !$p['replySeen']) {
            $unread++;
        }
        $items[] = $p;
        if (count($items) >= 200) {
            break;
        }
    }
    fb_json(['ok' => true, 'items' => $items, 'unread' => $unread, 'me' => substr(hash('sha256', 'fb|' . $FB_USER['id']), 0, 12), 'statuses' => FB_STATUS, 'admin' => $FB_ADMIN]);
}

if ($method === 'POST' && $action === 'seen') {
    foreach (array_slice((array)($in['ids'] ?? []), 0, 200) as $id) {
        $it = is_string($id) ? fb_load($id) : null;
        if ($it !== null && (string)($it['user']['id'] ?? '') === $FB_USER['id'] && empty($it['replySeen'])) {
            $it['replySeen'] = true;
            fb_save($it);
        }
    }
    fb_json(['ok' => true]);
}

if ($method === 'GET' && $action === 'shot') {
    $it = fb_load((string)($_GET['id'] ?? ''));
    if ($it === null || (!$FB_ADMIN && ((string)($it['user']['id'] ?? '') !== $FB_USER['id'] || ($it['origin'] ?? '') !== ''))) {
        fb_fail(404, 'Нет такого снимка.');
    }
    $path = fb_shot_path($it);
    if ($path === '' || !is_file($path)) {
        fb_fail(404, 'Нет такого снимка.');
    }
    header('Content-Type: ' . ($it['shot'] === 'png' ? 'image/png' : 'image/jpeg'));
    header('Content-Length: ' . filesize($path));
    header('Content-Disposition: inline; filename="' . $it['id'] . '.' . $it['shot'] . '"');
    readfile($path);
    exit;
}

// ---- дальше — только разработчик
if (!$FB_ADMIN) {
    fb_fail(403, 'Это доступно только разработчику.');
}

if ($method === 'GET' && $action === 'list') {
    fb_json(['ok' => true, 'items' => fb_all(), 'statuses' => FB_STATUS, 'storage' => fb_root(),
        'telegram' => fb_env('AI_FEEDBACK_TG_TOKEN') !== '' && fb_env('AI_FEEDBACK_TG_CHAT') !== '']);
}

if ($method === 'POST' && $action === 'export') {
    $scope = (string)($in['scope'] ?? 'new');
    $pick = [];
    foreach (fb_all() as $it) {
        $state = (string)($it['state'] ?? 'new');
        $answered = is_array($it['reply'] ?? null);
        if ($scope === 'all' || ($scope === 'open' && !$answered) || ($scope === 'new' && $state === 'new' && !$answered)) {
            $pick[] = $it;
        }
        if (count($pick) >= 500) {
            break;
        }
    }
    if (!$pick) {
        fb_fail(404, 'Нет сообщений для выгрузки.');
    }
    $pick = array_reverse($pick); // в пакете — от старых к новым
    $files = [];
    $list = [];
    $template = [];
    $now = gmdate('c');
    foreach ($pick as $it) {
        $shot = fb_shot_path($it);
        $entry = $it;
        $entry['shotFile'] = null;
        if ($shot !== '' && is_file($shot)) {
            $entry['shotFile'] = 'shots/' . $it['id'] . '.' . $it['shot'];
            $files[$entry['shotFile']] = [$shot, null];
        }
        $list[] = $entry;
        $template[] = ['id' => $it['id'], 'status' => '', 'text' => '', 'build' => ''];
    }
    $host = trim((string)preg_replace('/[^A-Za-z0-9.-]+/', '-', (string)($_SERVER['HTTP_HOST'] ?? 'server')), '-') ?: 'server';
    $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE;
    $readme = "Пакет обратной связи программ AI\n"
        . "Сервер: $host    Выгружено: $now    Сообщений: " . count($list) . "\n\n"
        . "feedback.json — сообщения (kind: bug — ошибка, idea — идея; app, build, user, text, meta, shotFile;\n"
        . "                chat — разговор с помощником, trace — ответы модели как есть).\n"
        . "shots/        — снимки экрана.\n"
        . "replies.json  — шаблон ответов. Заполните status и text и загрузите файл на странице «Обратная связь»\n"
        . "                (кнопка «Загрузить ответы»). Статусы: " . implode(', ', array_map(static fn($k, $v) => "$k — $v", array_keys(FB_STATUS), FB_STATUS)) . ".\n"
        . "                Записи с пустыми status и text пропускаются.\n\n"
        . "В снимках и текстах могут быть рабочие документы пользователей: не публикуйте пакет и не кладите его в репозитории.\n";
    $files = [
        'ЧИТАТЬ.txt' => [null, $readme],
        'feedback.json' => [null, (string)json_encode(['format' => 1, 'origin' => $host, 'exported' => $now, 'items' => $list], $flags)],
        'replies.json' => [null, (string)json_encode(['replies' => $template], $flags)],
    ] + $files;
    // Отмечаем выгруженное до отправки: если скачивание оборвётся, «Выгрузить всё без ответа» вернёт их.
    foreach ($pick as $it) {
        if (($it['state'] ?? 'new') === 'new') {
            $it['state'] = 'exported';
            $it['exportedAt'] = $now;
            fb_save($it);
        }
    }
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="feedback-' . $host . '-' . gmdate('Ymd-Hi') . '.zip"');
    header('X-Feedback-Count: ' . count($list));
    fb_zip_out($files);
    exit;
}

if ($method === 'POST' && $action === 'replies') {
    $list = $in['replies'] ?? null;
    if (!is_array($list)) {
        fb_fail(400, 'В файле нет списка replies.');
    }
    $done = 0;
    $unknown = [];
    $empty = 0;
    foreach (array_slice($list, 0, 2000) as $r) {
        if (!is_array($r) || !is_string($r['id'] ?? null)) {
            continue;
        }
        if (trim((string)($r['status'] ?? '')) === '' && trim((string)($r['text'] ?? '')) === '') {
            $empty++;
            continue;
        }
        $it = fb_load($r['id']);
        if ($it === null) {
            $unknown[] = $r['id'];
            continue;
        }
        if (fb_apply_reply($it, $r) && fb_save($it)) {
            $done++;
        }
    }
    fb_json(['ok' => true, 'applied' => $done, 'empty' => $empty, 'unknown' => array_slice($unknown, 0, 50)]);
}

if ($method === 'POST' && $action === 'reply') {
    $it = fb_load((string)($in['id'] ?? ''));
    if ($it === null) {
        fb_fail(404, 'Нет такого сообщения.');
    }
    if (!fb_apply_reply($it, $in)) {
        fb_fail(400, 'Напишите текст ответа или выберите статус.');
    }
    fb_save($it) ? fb_json(['ok' => true, 'item' => $it]) : fb_fail(500, 'Не удалось сохранить ответ.');
}

if ($method === 'POST' && $action === 'delete') {
    $it = fb_load((string)($in['id'] ?? ''));
    if ($it === null) {
        fb_fail(404, 'Нет такого сообщения.');
    }
    $shot = fb_shot_path($it);
    if ($shot !== '' && is_file($shot)) {
        @unlink($shot);
    }
    @unlink(fb_root() . '/items/' . $it['id'] . '.json');
    fb_json(['ok' => true]);
}

// Пакет с другого сервера (например, компания работает у себя и присылает архив).
if ($method === 'POST' && $action === 'import') {
    $tmp = tempnam(sys_get_temp_dir(), 'fbimp');
    if ($tmp === false) {
        fb_fail(500, 'Нет места для временного файла.');
    }
    $inS = fopen('php://input', 'rb');
    $outS = fopen($tmp, 'wb');
    $copied = ($inS && $outS) ? (int)stream_copy_to_stream($inS, $outS, FB_MAX_IMPORT + 1) : 0;
    if ($inS) {
        fclose($inS);
    }
    if ($outS) {
        fclose($outS);
    }
    if ($copied === 0 || $copied > FB_MAX_IMPORT) {
        @unlink($tmp);
        fb_fail(400, $copied === 0 ? 'Пустой файл.' : 'Пакет слишком большой.');
    }
    $files = fb_zip_read($tmp);
    @unlink($tmp);
    $pack = json_decode((string)($files['feedback.json'] ?? ''), true);
    if (!is_array($pack) || !is_array($pack['items'] ?? null)) {
        fb_fail(400, 'Это не пакет обратной связи (нет feedback.json).');
    }
    $origin = fb_text($pack['origin'] ?? 'другой сервер', 80) ?: 'другой сервер';
    $added = 0;
    $skipped = 0;
    foreach (array_slice($pack['items'], 0, 2000) as $src) {
        $id = is_array($src) ? (string)($src['id'] ?? '') : '';
        if (!fb_valid_id($id) || fb_load($id) !== null) {
            $skipped++;
            continue;
        }
        $shotExt = '';
        $shotFile = (string)($src['shotFile'] ?? '');
        if ($shotFile !== '' && isset($files[$shotFile]) && strlen($files[$shotFile]) <= FB_MAX_SHOT) {
            $shotExt = fb_image_kind($files[$shotFile]);
            if ($shotExt !== '') {
                @file_put_contents(fb_root() . "/shots/$id.$shotExt", $files[$shotFile], LOCK_EX);
            }
        }
        $item = [
            'id' => $id,
            'kind' => ($src['kind'] ?? '') === 'idea' ? 'idea' : 'bug',
            'app' => preg_replace('/[^a-z0-9-]/', '', strtolower(fb_text($src['app'] ?? '', 40))) ?: 'app',
            'appName' => fb_text($src['appName'] ?? '', 60),
            'build' => fb_text($src['build'] ?? '', 20),
            'user' => ['id' => fb_text($src['user']['id'] ?? '', 60), 'login' => fb_text($src['user']['login'] ?? '', 80)],
            'created' => fb_text($src['created'] ?? gmdate('c'), 40),
            'text' => fb_text($src['text'] ?? '', FB_MAX_TEXT),
            'chat' => fb_talk($src)[0],
            'trace' => fb_talk($src)[1],
            'meta' => is_array($src['meta'] ?? null) ? $src['meta'] : [],
            'shot' => $shotExt,
            'state' => 'new',
            'reply' => is_array($src['reply'] ?? null) ? $src['reply'] : null,
            'replySeen' => true,
            'origin' => $origin,
        ];
        fb_save($item) ? $added++ : $skipped++;
    }
    fb_json(['ok' => true, 'added' => $added, 'skipped' => $skipped, 'origin' => $origin]);
}

fb_fail(400, 'Неизвестное действие.');

// ---------------------------------------------------------------- страница разработчика
function fb_admin_page(): void
{
    header('Content-Type: text/html; charset=utf-8');
    header("Content-Security-Policy: default-src 'self'; img-src 'self' data: blob:; style-src 'unsafe-inline'; script-src 'unsafe-inline'; connect-src 'self'; font-src 'self' data:");
    $self = htmlspecialchars(strtok((string)($_SERVER['REQUEST_URI'] ?? ''), '?') ?: 'feedback.php', ENT_QUOTES);
    ?>
<!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Обратная связь — программы AI</title>
<link rel="shortcut icon" href="/img/favicon.png" type="image/x-icon">
<style>
/* Оформление — как у страниц управления Dewiar (cloud.php): стекло на тёмном градиенте. Шрифты Manrope и Unbounded
   берутся, если они есть в системе или уже загружены сайтом; из интернета страница ничего не тянет. */
:root{--ink:#F4F4F6;--mut:rgba(255,255,255,.58);--glass:rgba(255,255,255,.06);--brand:linear-gradient(135deg,#667eea 0%,#764ba2 100%);--bug:#ff8fa6;--idea:#FFC266;--ok:#4BE3A1}
html{background:#0a0a0f}*{box-sizing:border-box}
body{margin:0;font:14.5px/1.55 Manrope,system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;color:var(--ink);min-height:100vh;
  background:radial-gradient(circle at 20% 80%,rgba(120,119,198,.3) 0%,transparent 50%),radial-gradient(circle at 80% 20%,rgba(255,119,198,.3) 0%,transparent 50%),radial-gradient(circle at 40% 40%,rgba(120,219,255,.2) 0%,transparent 50%),linear-gradient(135deg,#0a0a0f 0%,#1a1a2e 50%,#16213e 100%);background-attachment:fixed}
.wrap{max-width:1180px;margin:0 auto;padding:26px 18px 60px}
.top{display:flex;align-items:center;gap:10px;margin:0 0 18px}.top .sp{flex:1}
.logo{display:flex;align-items:center;gap:12px;color:inherit;text-decoration:none}.logo img{width:44px;height:44px;border-radius:12px}
.logo b{display:block;font:600 21px Unbounded,Manrope,system-ui,sans-serif}.logo em{font-style:normal;color:var(--mut);font-size:13px}
.ib{width:40px;height:40px;border-radius:50%;display:grid;place-items:center;background:var(--glass);color:var(--ink);text-decoration:none;transition:background .15s}.ib:hover{background:rgba(255,255,255,.14)}.ib svg{width:18px;height:18px}
.sub{color:var(--mut);font-size:12.5px;margin:-8px 0 16px}
.bar{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin-bottom:12px}
button,select,input,textarea{font:inherit;color:inherit}
button,select{border:0;border-radius:12px;padding:9px 16px;background:rgba(255,255,255,.1);cursor:pointer;white-space:nowrap}
button:hover{background:rgba(255,255,255,.17)}
select option{background:#1a1a2e;color:var(--ink)}
button.primary{background:var(--brand);color:#fff;font-weight:700;box-shadow:0 6px 22px -8px rgba(118,75,162,.85)}
button:disabled{opacity:.45;cursor:default;box-shadow:none}
.chips{display:flex;flex-wrap:wrap;gap:6px}
.chips button{padding:6px 13px;border-radius:999px;font-size:13.5px;background:var(--glass)}
.chips button[aria-pressed="true"]{background:var(--brand);color:#fff}
.chips b{font-weight:600;opacity:.85;margin-left:5px}
.spacer{flex:1}
.note{background:rgba(75,227,161,.12);border-radius:14px;padding:11px 16px;margin:14px 0;white-space:pre-wrap}
.note.err{background:rgba(255,107,138,.14)}
.list{display:grid;gap:14px;margin-top:16px}
.item{display:grid;grid-template-columns:190px 1fr;gap:16px;background:var(--glass);border-radius:20px;padding:18px 20px}
.item.new{background:rgba(255,255,255,.1)}
.shot{width:190px;height:120px;border-radius:14px;background:rgba(0,0,0,.35) center/cover no-repeat;cursor:zoom-in;display:flex;align-items:center;justify-content:center;color:var(--mut);font-size:12.5px}
.shot.none{cursor:default}
.head{display:flex;flex-wrap:wrap;gap:8px;align-items:center;font-size:13px;color:var(--mut)}
.tag{padding:2px 10px;border-radius:999px;font-size:12.5px;font-weight:700;color:#14141f}
.tag.bug{background:var(--bug)}.tag.idea{background:var(--idea)}
.tag.st{background:rgba(255,255,255,.1);color:var(--ink);font-weight:500}
.tag.st.new{background:var(--brand);color:#fff}
.tag.st.answered{background:rgba(75,227,161,.22);color:#9FF5CF}
.text{margin:10px 0;white-space:pre-wrap;overflow-wrap:anywhere;font-size:15px}
details{font-size:12.5px;color:var(--mut)}details summary{cursor:pointer}
details pre{white-space:pre-wrap;overflow-wrap:anywhere;margin:6px 0 0;font:12px/1.45 ui-monospace,Consolas,monospace;background:rgba(0,0,0,.28);border-radius:12px;padding:10px 12px}
.reply{margin-top:12px;padding-top:12px;border-top:1px solid rgba(255,255,255,.06);display:grid;gap:8px}
.reply .row{display:flex;flex-wrap:wrap;gap:8px;align-items:center}
.reply textarea,.reply input{border:0;outline:0;background:rgba(0,0,0,.28);border-radius:12px;padding:9px 12px}
.reply textarea:focus,.reply input:focus{background:rgba(0,0,0,.4)}
.reply textarea{width:100%;min-height:58px;resize:vertical}
.reply input{width:210px}
::placeholder{color:rgba(255,255,255,.35)}
.reply .was{font-size:12.5px;color:var(--mut)}
.link{background:none;padding:0;color:var(--mut);text-decoration:underline dotted;font-size:12.5px}.link:hover{background:none;color:var(--ink)}
.paste{background:var(--glass);border-radius:20px;padding:18px 20px;margin:0 0 14px;display:grid;gap:12px}
.paste[hidden]{display:none}
.paste .row{display:flex;flex-wrap:wrap;gap:8px;align-items:center}
.paste textarea{width:100%;min-height:150px;max-height:46vh;resize:vertical;border:0;outline:0;background:rgba(0,0,0,.28);border-radius:12px;padding:11px 13px;font:12.5px/1.5 ui-monospace,Consolas,monospace}
.paste textarea:focus{background:rgba(0,0,0,.4);box-shadow:0 0 0 2px rgba(102,126,234,.7)}
.paste .hint{color:var(--mut);font-size:13px}.paste .hint.err{color:var(--bug)}
.paste ul{list-style:none;margin:0;padding:0;display:grid;gap:8px;max-height:44vh;overflow:auto}
.paste li{display:grid;gap:2px;font-size:13.5px;overflow-wrap:anywhere}.paste li span{color:var(--mut);font-size:12.5px}.paste li.bad span{color:var(--bug)}
body.drop::after{content:'Отпустите файл: replies.json или пакет .zip';position:fixed;inset:14px;border-radius:24px;border:2px dashed rgba(255,255,255,.5);background:rgba(10,10,15,.72);display:grid;place-items:center;font-size:20px;z-index:8;pointer-events:none}
.empty{padding:60px 0;text-align:center;color:var(--mut)}
.view{position:fixed;inset:0;background:rgba(0,0,0,.88);display:none;align-items:center;justify-content:center;z-index:9;cursor:zoom-out}
.view img{max-width:96vw;max-height:96vh;border-radius:12px}
.view.on{display:flex}
@media (max-width:720px){.item{grid-template-columns:1fr}.shot{width:100%;height:180px}}
</style>
</head>
<body>
<div class="wrap">
  <div class="top">
    <a class="logo" href="/dashboard"><img src="/img/favicon.png" alt="" onerror="this.remove()"><span><b>Обратная связь</b><em>ошибки и идеи от пользователей программ AI</em></span></a>
    <span class="sp"></span>
    <a class="ib" href="/dashboard" title="На главную" aria-label="На главную"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 11.500 12 4l9 7.500M6 10v10h12V10"/></svg></a>
  </div>
  <div class="sub" id="sub"></div>
  <div class="bar">
    <button class="primary" id="exNew" title="Архив с новыми сообщениями и снимками — его можно отправить разработчику">Выгрузить новые</button>
    <button id="exOpen" title="Все сообщения, на которые ещё нет ответа, включая уже выгруженные">Выгрузить всё без ответа</button>
    <button id="upReplies" aria-expanded="false" aria-controls="paste" title="Вставить текст ответов или выбрать файл replies.json: пользователи увидят ответы в своих программах">Загрузить ответы</button>
    <button id="upPack" title="Архив, выгруженный на другом сервере (например, у компании)">Загрузить пакет с другого сервера</button>
    <span class="spacer"></span>
    <button id="reload">Обновить</button>
    <input type="file" id="fileReplies" accept=".json,application/json" hidden>
    <input type="file" id="filePack" accept=".zip,application/zip" hidden>
  </div>
  <div id="note"></div>
  <section class="paste" id="paste" aria-label="Загрузить ответы" hidden>
    <textarea id="pasteText" spellcheck="false" aria-label="Текст ответов" placeholder="Вставьте сюда текст ответов (Ctrl+V)"></textarea>
    <div class="hint" id="pasteHint" aria-live="polite"></div>
    <ul id="pasteList"></ul>
    <div class="row">
      <button class="primary" id="pasteSend" disabled>Отправить ответы</button>
      <button id="pasteFile">Выбрать файл</button>
      <span class="spacer"></span>
      <button class="link" id="pasteClose">Закрыть</button>
    </div>
  </section>
  <div class="bar">
    <div class="chips" id="fState"></div>
    <div class="chips" id="fKind"></div>
    <select id="fApp" aria-label="Программа"></select>
  </div>
  <div class="list" id="list"></div>
</div>
<div class="view" id="view"><img alt=""></div>
<script>
(() => {
  'use strict';
  const API = <?= json_encode($self) ?>;
  const $ = (id) => document.getElementById(id);
  const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  let items = [], statuses = {}, filter = { state: 'new', kind: 'all', app: '' };

  const post = (body, raw) => fetch(API + (raw ? '?action=' + raw : ''), {
    method: 'POST', credentials: 'same-origin',
    headers: Object.assign({ 'X-Studio': '1' }, raw ? { 'Content-Type': 'application/octet-stream' } : { 'Content-Type': 'application/json' }),
    body: raw ? body : JSON.stringify(body),
  });
  function note(text, err) { $('note').innerHTML = text ? `<div class="note${err ? ' err' : ''}">${esc(text)}</div>` : ''; }
  const stateOf = (it) => (it.reply ? 'answered' : (it.state === 'exported' ? 'exported' : 'new'));
  const STATE = { new: 'Новые', exported: 'Выгружены, ждут ответа', answered: 'С ответом', all: 'Все' };
  const when = (iso) => { const d = new Date(iso); return isNaN(d) ? '' : d.toLocaleString('ru-RU', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' }); };

  function chips() {
    const count = (f) => items.filter(f).length;
    $('fState').innerHTML = Object.keys(STATE).map((k) => `<button data-k="${k}" aria-pressed="${filter.state === k}">${STATE[k]}<b>${count((it) => k === 'all' || stateOf(it) === k)}</b></button>`).join('');
    $('fKind').innerHTML = [['all', 'Ошибки и идеи'], ['bug', '🐞 Ошибки'], ['idea', '💡 Идеи']].map(([k, t]) => `<button data-k="${k}" aria-pressed="${filter.kind === k}">${t}</button>`).join('');
    const apps = [...new Map(items.map((it) => [it.app, it.appName || it.app])).entries()].sort((a, b) => a[1].localeCompare(b[1], 'ru'));
    $('fApp').innerHTML = '<option value="">Все программы</option>' + apps.map(([id, name]) => `<option value="${esc(id)}"${filter.app === id ? ' selected' : ''}>${esc(name)}</option>`).join('');
    $('fState').querySelectorAll('button').forEach((b) => { b.onclick = () => { filter.state = b.dataset.k; render(); }; });
    $('fKind').querySelectorAll('button').forEach((b) => { b.onclick = () => { filter.kind = b.dataset.k; render(); }; });
  }

  function render() {
    chips();
    const shown = items.filter((it) => (filter.state === 'all' || stateOf(it) === filter.state) && (filter.kind === 'all' || it.kind === filter.kind) && (!filter.app || it.app === filter.app));
    $('exNew').disabled = !items.some((it) => stateOf(it) === 'new');
    $('exOpen').disabled = !items.some((it) => !it.reply);
    if (!shown.length) { $('list').innerHTML = `<div class="empty">${items.length ? 'Здесь пусто — выберите другой фильтр.' : 'Сообщений пока нет. Они появятся, когда пользователи нажмут «жука» или «лампочку» в программе.'}</div>`; return; }
    $('list').innerHTML = shown.map((it) => {
      const st = stateOf(it);
      const shot = it.shot ? `<div class="shot" data-shot="${esc(it.id)}" style="background-image:url('${API}?action=shot&amp;id=${esc(it.id)}')"></div>` : '<div class="shot none">без снимка</div>';
      const opts = Object.entries(statuses).map(([k, v]) => `<option value="${k}"${(it.reply ? it.reply.status : 'info') === k ? ' selected' : ''}>${esc(v)}</option>`).join('');
      const was = it.reply ? `<div class="was">Ответ от ${esc(when(it.reply.at))}${it.replySeen ? ' · прочитан' : ' · ещё не прочитан'}</div>` : '';
      return `<article class="item ${st}" data-id="${esc(it.id)}">
        ${shot}
        <div>
          <div class="head">
            <span class="tag ${it.kind === 'idea' ? 'idea' : 'bug'}">${it.kind === 'idea' ? '💡 Идея' : '🐞 Ошибка'}</span>
            <b style="color:var(--text)">${esc(it.appName || it.app)}</b>${it.build ? `<span>сборка ${esc(it.build)}</span>` : ''}
            <span>${esc((it.user && it.user.login) || '?')}</span><span>${esc(when(it.created))}</span>
            ${it.origin ? `<span>с сервера ${esc(it.origin)}</span>` : ''}
            <span class="tag st ${st}">${STATE[st]}</span><span class="spacer"></span><span>№ ${esc(it.id)}</span>
          </div>
          <div class="text">${esc(it.text)}</div>
          ${(it.chat || []).length ? `<details><summary>Разговор с помощником (${it.chat.length})</summary><pre>${esc(it.chat.map((c) => c.who + ': ' + c.text).join('\n\n'))}</pre></details>` : ''}
          ${(it.trace || []).length ? `<details><summary>Ответы модели как есть</summary><pre>${esc(JSON.stringify(it.trace, null, 2))}</pre></details>` : ''}
          <details><summary>Подробности (браузер, окно, ошибки страницы)</summary><pre>${esc(JSON.stringify(it.meta || {}, null, 2))}</pre></details>
          <div class="reply">
            ${was}
            <textarea placeholder="Ответ пользователю — он увидит его в программе, в «Моих обращениях»">${esc(it.reply ? it.reply.text : '')}</textarea>
            <div class="row"><select>${opts}</select><input placeholder="В какой сборке (необязательно)" value="${esc(it.reply ? it.reply.build || '' : '')}">
              <button data-act="reply">${it.reply ? 'Изменить ответ' : 'Ответить'}</button><span class="spacer"></span><button class="link" data-act="delete">Удалить</button></div>
          </div>
        </div>
      </article>`;
    }).join('');
  }

  async function load() {
    try {
      const j = await (await fetch(API + '?action=list', { credentials: 'same-origin', cache: 'no-store' })).json();
      if (!j.ok) throw new Error(j.error || 'ошибка');
      items = j.items; statuses = j.statuses;
      $('sub').textContent = `Всего сообщений: ${items.length} · хранятся в ${j.storage} · Telegram ${j.telegram ? 'подключён' : 'не подключён'}`;
      render();
    } catch (e) { note('Не удалось загрузить сообщения: ' + e.message, true); }
  }

  async function exportPack(scope) {
    note('Готовлю архив…');
    try {
      const r = await post({ action: 'export', scope });
      if (!r.ok) { const j = await r.json().catch(() => ({})); throw new Error(j.error || 'HTTP ' + r.status); }
      const blob = await r.blob();
      const name = (/filename="([^"]+)"/.exec(r.headers.get('Content-Disposition') || '') || [])[1] || 'feedback.zip';
      const a = document.createElement('a'); a.href = URL.createObjectURL(blob); a.download = name; document.body.appendChild(a); a.click(); a.remove();
      setTimeout(() => URL.revokeObjectURL(a.href), 60000);
      note(`Архив «${name}» скачан: сообщений — ${r.headers.get('X-Feedback-Count') || '?'}. В нём feedback.json, снимки и шаблон replies.json для ответов.`);
      load();
    } catch (e) { note('Не удалось выгрузить: ' + e.message, true); }
  }

  $('exNew').onclick = () => exportPack('new');
  $('exOpen').onclick = () => exportPack('open');
  $('reload').onclick = () => { note(''); load(); };
  $('upReplies').onclick = () => openPaste($('paste').hidden);
  $('upPack').onclick = () => $('filePack').click();
  $('fApp').onchange = () => { filter.app = $('fApp').value; render(); };
  // ---- ответы: вставкой из буфера, файлом или перетаскиванием
  const HINT = 'Вставьте текст ответов целиком или выберите файл replies.json. Перед отправкой покажу, кому что уйдёт.';
  let ready = [];
  function openPaste(on) {
    $('paste').hidden = !on; $('upReplies').setAttribute('aria-expanded', String(on));
    if (on) { check(); $('pasteText').focus(); }
  }
  /** Текст → список ответов. Терпит всё, что прилипает при копировании из чата: пояснения вокруг, ограду ```, одиночный ответ. */
  function parseReplies(text) {
    const src = text.replace(/[\uFEFF\u200B]/g, '').replace(/\u00A0/g, ' ').trim();
    const list = (d) => (Array.isArray(d) ? d : d && Array.isArray(d.replies) ? d.replies : d && typeof d.id === 'string' ? [d] : null);
    const tries = [src];
    for (const m of src.matchAll(/```[a-z]*\s*([\s\S]*?)```/gi)) tries.push(m[1]);
    for (const [o, c] of [['{', '}'], ['[', ']']]) { const i = src.indexOf(o), j = src.lastIndexOf(c); if (i >= 0 && j > i) tries.push(src.slice(i, j + 1)); }
    for (const t of tries) { try { const l = list(JSON.parse(t)); if (l) return l.filter((r) => r && typeof r.id === 'string'); } catch (e) { /* пробуем следующий вид */ } }
    return null;
  }
  const isBlank = (r) => !String(r.status ?? '').trim() && !String(r.text ?? '').trim();
  function check() {
    const text = $('pasteText').value;
    const hint = (t, err) => { $('pasteHint').textContent = t; $('pasteHint').classList.toggle('err', !!err); };
    ready = []; $('pasteList').innerHTML = '';
    if (!text.trim()) hint(HINT);
    else {
      const all = parseReplies(text);
      if (!all) hint(/"?replies"?|"id"/.test(text) ? 'Текст скопирован не целиком или повреждён: скопируйте его ещё раз от первой скобки { до последней }.' : 'Здесь нет ответов. Нужен текст из файла replies.json — он начинается со скобки {.', true);
      else {
        const full = all.filter((r) => !isBlank(r));
        const known = new Map(items.map((it) => [it.id, it]));
        ready = full.filter((r) => known.has(r.id));
        const lost = full.length - ready.length, blank = all.length - full.length;
        hint(`Ответов к отправке: ${ready.length}.` + (lost ? ` На этом сервере нет обращений: ${lost} — возможно, ответы для другого сервера.` : '') + (blank ? ` Пустых: ${blank}, они не отправятся.` : ''), !ready.length);
        $('pasteList').innerHTML = full.map((r) => { const it = known.get(r.id); return `<li class="${it ? '' : 'bad'}"><span>${it ? esc(it.appName || it.app) + ' · ' + esc(statuses[r.status] || statuses.info || '') + (r.build ? ' · сборка ' + esc(r.build) : '') + (it.reply ? ' · прежний ответ заменится' : '') + ' · «' + esc(String(it.text).slice(0, 90)) + (String(it.text).length > 90 ? '…' : '') + '»' : '№ ' + esc(r.id) + ' — нет на этом сервере'}</span>${esc(r.text ?? '')}</li>`; }).join('');
      }
    }
    $('pasteSend').disabled = !ready.length;
  }
  $('pasteText').oninput = check;
  $('pasteFile').onclick = () => $('fileReplies').click();
  $('pasteClose').onclick = () => { $('pasteText').value = ''; openPaste(false); };
  $('pasteSend').onclick = async () => {
    $('pasteSend').disabled = true;
    try {
      const j = await (await post({ action: 'replies', replies: ready })).json();
      if (!j.ok) throw new Error(j.error);
      note(`Ответов отправлено: ${j.applied}. Пользователи увидят их в своих программах.` + (j.unknown.length ? `\nНе найдены сообщения: ${j.unknown.join(', ')}` : ''), j.unknown.length > 0);
      $('pasteText').value = ''; openPaste(false); load();
    } catch (e) { note('Не удалось загрузить ответы: ' + e.message, true); $('pasteSend').disabled = false; }
  };
  async function takePack(f) {
    note('Загружаю пакет…');
    try {
      const j = await (await post(f, 'import')).json();
      if (!j.ok) throw new Error(j.error);
      note(`Пакет с сервера «${j.origin}»: добавлено ${j.added}, пропущено (уже есть или повреждено) ${j.skipped}.`);
      load();
    } catch (e) { note('Не удалось загрузить пакет: ' + e.message, true); }
  }
  async function takeFile(f) {
    if (!f) return;
    if (/\.zip$/i.test(f.name)) { takePack(f); return; }
    if (f.size > 8e6 || /^(image|video|audio)\//.test(f.type)) { note(`Файл «${f.name}» не подходит: нужен replies.json с ответами или пакет .zip.`, true); return; }
    try { const t = await f.text(); note(''); $('pasteText').value = t; openPaste(true); } catch (e) { note('Не удалось прочитать файл: ' + e.message, true); }
  }
  for (const id of ['fileReplies', 'filePack']) $(id).onchange = () => { const f = $(id).files[0]; $(id).value = ''; if (f) (id === 'filePack' ? takePack : takeFile)(f); };
  // Ctrl+V в любом месте страницы; в полях ответа вставка остаётся обычной.
  document.addEventListener('paste', (e) => {
    const d = e.clipboardData; if (!d) return;
    const field = e.target.closest && e.target.closest('textarea, input');
    if (d.files.length) { e.preventDefault(); takeFile(d.files[0]); return; }
    if (field) return;
    const t = d.getData('text/plain');
    if (t.trim()) { e.preventDefault(); note(''); $('pasteText').value = t; openPaste(true); }
  });
  const hasFile = (e) => e.dataTransfer && [...e.dataTransfer.types].includes('Files');
  document.addEventListener('dragover', (e) => { if (hasFile(e)) { e.preventDefault(); document.body.classList.add('drop'); } });
  document.addEventListener('dragleave', (e) => { if (!e.relatedTarget) document.body.classList.remove('drop'); });
  document.addEventListener('drop', (e) => { document.body.classList.remove('drop'); if (hasFile(e)) { e.preventDefault(); takeFile(e.dataTransfer.files[0]); } });

  $('list').onclick = async (e) => {
    const shot = e.target.closest('[data-shot]');
    if (shot) { $('view').querySelector('img').src = API + '?action=shot&id=' + shot.dataset.shot; $('view').classList.add('on'); return; }
    const btn = e.target.closest('[data-act]');
    if (!btn) return;
    const card = btn.closest('.item'), id = card.dataset.id;
    if (btn.dataset.act === 'delete') {
      if (btn.dataset.sure !== '1') { btn.dataset.sure = '1'; btn.textContent = 'Точно удалить?'; setTimeout(() => { btn.dataset.sure = ''; btn.textContent = 'Удалить'; }, 4000); return; }
      const j = await (await post({ action: 'delete', id })).json();
      if (j.ok) { items = items.filter((it) => it.id !== id); render(); } else note(j.error, true);
      return;
    }
    const j = await (await post({ action: 'reply', id, status: card.querySelector('select').value, text: card.querySelector('textarea').value, build: card.querySelector('input').value })).json();
    if (!j.ok) { note(j.error, true); return; }
    items = items.map((it) => (it.id === id ? j.item : it));
    note('Ответ сохранён: пользователь увидит его в программе.');
    render();
  };
  $('view').onclick = () => $('view').classList.remove('on');
  load();
})();
</script>
</body>
</html>
    <?php
}
