<?php
define('IS_BOT_API', true);
require_once __DIR__ . '/config.php';

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') { header('Access-Control-Allow-Headers: X-Bot-Token, Content-Type'); exit; }

function bot_out(bool $ok, array $data = [], int $code = 200): void {
    http_response_code($code);
    echo json_encode(['ok' => $ok] + $data, JSON_UNESCAPED_UNICODE);
    exit;
}

$pdo = db();
$token = (string) ($_SERVER['HTTP_X_BOT_TOKEN'] ?? $_REQUEST['token'] ?? '');
$method = (string) ($_REQUEST['method'] ?? '');

$ip = $_SERVER['REMOTE_ADDR'] ?? '';
$bot = bot_from_token($pdo, $token);
if (!$bot) {
    $limitMsg = check_login_rate_limit('bot:' . $ip, $ip);
    if ($limitMsg !== null) bot_out(false, ['error' => 'rate_limited'], 429);
    record_failed_login('bot:' . $ip, $ip);
    bot_out(false, ['error' => 'invalid_token'], 401);
}
$botId = (int) $bot['id'];

if ($method === 'getMe') {
    bot_out(true, ['result' => ['id' => $botId, 'name' => $bot['full_name'], 'username' => $bot['username']]]);
}

if ($method === 'setWebhook') {
    $u = trim((string) ($_REQUEST['url'] ?? ''));
    if ($u === '') {
        $pdo->prepare("UPDATE bots SET webhook_url = NULL, webhook_secret = NULL WHERE user_id = ?")->execute([$botId]);
        $pdo->prepare("DELETE FROM bot_webhook_queue WHERE bot_id = ?")->execute([$botId]);
        bot_out(true, ['result' => true]);
    }
    if (!bot_webhook_url_ok($u)) bot_out(false, ['error' => 'invalid_webhook_url'], 400);
    $secret = (string) ($_REQUEST['secret'] ?? '');
    if ($secret === '') $secret = bin2hex(random_bytes(16));
    if (strlen($secret) > 64) bot_out(false, ['error' => 'secret_too_long'], 400);
    $pdo->prepare("UPDATE bots SET webhook_url = ?, webhook_secret = ? WHERE user_id = ?")->execute([$u, $secret, $botId]);
    set_setting('bots_webhook_any', '1');
    bot_out(true, ['result' => ['url' => $u, 'secret' => $secret]]);
}
if ($method === 'deleteWebhook') {
    $pdo->prepare("UPDATE bots SET webhook_url = NULL, webhook_secret = NULL WHERE user_id = ?")->execute([$botId]);
    $pdo->prepare("DELETE FROM bot_webhook_queue WHERE bot_id = ?")->execute([$botId]);
    bot_out(true, ['result' => true]);
}
if ($method === 'getWebhookInfo') {
    $w = $pdo->prepare("SELECT webhook_url FROM bots WHERE user_id = ?"); $w->execute([$botId]);
    $pend = $pdo->prepare("SELECT COUNT(*) FROM bot_webhook_queue WHERE bot_id = ?"); $pend->execute([$botId]);
    bot_out(true, ['result' => ['url' => (string) $w->fetchColumn(), 'pending_update_count' => (int) $pend->fetchColumn()]]);
}

if ($method === 'getUpdates') {
    $wh = $pdo->prepare("SELECT webhook_url FROM bots WHERE user_id = ?"); $wh->execute([$botId]);
    if ((string) $wh->fetchColumn() !== '') bot_out(false, ['error' => 'webhook_active'], 409);
    $offset = max(0, (int) ($_REQUEST['offset'] ?? 0));
    $limit = max(1, min(100, (int) ($_REQUEST['limit'] ?? 50)));
    $st = $pdo->prepare("SELECT m.id, m.conversation_id, m.type, m.body, m.file_path, m.created_at,
            u.id AS uid, u.full_name, u.username, c.type AS chat_type
        FROM messages m
        JOIN conversation_members cm ON cm.conversation_id = m.conversation_id AND cm.user_id = ?
        JOIN conversations c ON c.id = m.conversation_id
        JOIN users u ON u.id = m.sender_id
        WHERE m.id > ? AND m.sender_id != ? AND m.is_deleted = 0 AND m.type IN ('text','image','video','document','voice','sticker')
        ORDER BY m.id ASC LIMIT $limit");
    $st->execute([$botId, $offset, $botId]);
    $updates = [];
    foreach ($st->fetchAll() as $r) {
        $updates[] = [
            'update_id' => (int) $r['id'],
            'chat_id' => (int) $r['conversation_id'],
            'chat_type' => $r['chat_type'],
            'from' => ['id' => (int) $r['uid'], 'name' => $r['full_name'], 'username' => $r['username']],
            'type' => $r['type'],
            'text' => $r['type'] === 'text' ? $r['body'] : null,
            'file_path' => $r['file_path'],
            'date' => $r['created_at'],
        ];
    }
    bot_out(true, ['result' => $updates]);
}

if (in_array($method, ['sendMessage', 'sendPhoto', 'sendDocument'], true)) {
    $chatId = (int) ($_REQUEST['chat_id'] ?? 0);
    if ($chatId <= 0) bot_out(false, ['error' => 'chat_id_required'], 400);

    $chk = $pdo->prepare("SELECT 1 FROM conversation_members WHERE conversation_id = ? AND user_id = ? LIMIT 1");
    $chk->execute([$chatId, $botId]);
    if (!$chk->fetch()) bot_out(false, ['error' => 'chat_not_found'], 404);

    $blk = $pdo->prepare("SELECT 1 FROM blocks b JOIN conversation_members cm ON cm.user_id = b.blocker_id AND cm.conversation_id = ? WHERE b.blocked_id = ? LIMIT 1");
    $blk->execute([$chatId, $botId]);
    if ($blk->fetch()) bot_out(false, ['error' => 'blocked_by_user'], 403);

    $cnt = $pdo->prepare("SELECT COUNT(*) FROM messages WHERE sender_id = ? AND created_at > (NOW() - INTERVAL 60 SECOND)");
    $cnt->execute([$botId]);
    if ((int) $cnt->fetchColumn() >= 60) bot_out(false, ['error' => 'rate_limited'], 429);

    $buttons = null;
    if (isset($_REQUEST['buttons']) && $_REQUEST['buttons'] !== '') {
        $arr = is_array($_REQUEST['buttons']) ? $_REQUEST['buttons'] : json_decode((string) $_REQUEST['buttons'], true);
        if (!is_array($arr)) bot_out(false, ['error' => 'invalid_buttons'], 400);
        $clean = [];
        foreach ($arr as $b) {
            if (is_string($b)) {
                $b = trim($b);
                if ($b !== '') $clean[] = mb_substr($b, 0, 40);
            } elseif (is_array($b) && isset($b['text'], $b['web_app_url']) && is_string($b['text']) && is_string($b['web_app_url'])) {
                $u = trim($b['web_app_url']);
                $host = strtolower((string) parse_url($u, PHP_URL_HOST));
                if (!preg_match('#^https://#i', $u) || strlen($u) > 300 || $host === '' || $host === 'localhost' || filter_var($host, FILTER_VALIDATE_IP)) bot_out(false, ['error' => 'invalid_web_app_url'], 400);
                $t = trim($b['text']);
                if ($t !== '') $clean[] = ['t' => mb_substr($t, 0, 40), 'u' => $u];
            } else {
                bot_out(false, ['error' => 'invalid_buttons'], 400);
            }
        }
        $clean = array_slice($clean, 0, 8);
        if ($clean) { ensure_bot_button_col($pdo); $buttons = json_encode($clean, JSON_UNESCAPED_UNICODE); }
    }

    $type = 'text'; $body = null; $filePath = null; $fileName = null; $fileSize = null;
    if ($method === 'sendMessage') {
        $body = trim((string) ($_REQUEST['text'] ?? ''));
        if ($body === '') bot_out(false, ['error' => 'text_required'], 400);
        if (mb_strlen($body) > 4000) bot_out(false, ['error' => 'text_too_long'], 400);
    } else {
        $field = $method === 'sendPhoto' ? 'photo' : 'document';
        $type = $method === 'sendPhoto' ? 'image' : 'document';
        $exts = $method === 'sendPhoto' ? ['jpg', 'jpeg', 'png', 'gif', 'webp'] : ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'zip', 'rar', 'txt', 'csv'];
        if (empty($_FILES[$field])) bot_out(false, ['error' => $field . '_file_required'], 400);
        $up = handle_upload($field, $exts, $method === 'sendPhoto');
        if (!$up) bot_out(false, ['error' => 'invalid_or_too_large_file'], 400);
        $filePath = $up['path']; $fileName = $up['name']; $fileSize = $up['size'];
        $cap = trim((string) ($_REQUEST['caption'] ?? ''));
        $body = $cap !== '' ? mb_substr($cap, 0, 1000) : null;
    }

    if ($buttons !== null) {
        $pdo->prepare("INSERT INTO messages (conversation_id, sender_id, type, body, file_path, file_name, file_size, buttons) VALUES (?,?,?,?,?,?,?,?)")
            ->execute([$chatId, $botId, $type, $body, $filePath, $fileName, $fileSize, $buttons]);
    } else {
        $pdo->prepare("INSERT INTO messages (conversation_id, sender_id, type, body, file_path, file_name, file_size) VALUES (?,?,?,?,?,?,?)")
            ->execute([$chatId, $botId, $type, $body, $filePath, $fileName, $fileSize]);
    }
    $msgId = (int) $pdo->lastInsertId();
    rt_notify_conversation($chatId, $botId);
    bot_out(true, ['result' => ['message_id' => $msgId, 'chat_id' => $chatId]]);
}

bot_out(false, ['error' => 'unknown_method', 'methods' => ['getMe', 'getUpdates', 'sendMessage', 'sendPhoto', 'sendDocument', 'setWebhook', 'deleteWebhook', 'getWebhookInfo']], 404);
