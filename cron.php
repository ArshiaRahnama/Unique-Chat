<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/config.php';
$pdo = db();
@unlink(sys_get_temp_dir() . '/unique_chat_' . md5(__DIR__ . 'release_due') . '.t');
release_due_messages($pdo);
$pdo->exec("UPDATE calls SET status = 'missed', ended_at = NOW() WHERE status = 'ringing' AND created_at < (NOW() - INTERVAL 40 SECOND)");
cleanup_stale_data($pdo, true);
bot_webhook_flush($pdo, 50);
try {
    $expH = (int) setting('shop_expire_hours', '48');
    if ($expH > 0) {
        $due = $pdo->prepare("SELECT id FROM shop_orders WHERE status = 'new' AND created_at < (NOW() - INTERVAL ? HOUR)
            AND (pay_authority IS NULL OR pay_authority = '' OR updated_at < (NOW() - INTERVAL 3 HOUR)) LIMIT 200");
        $due->execute([$expH]);
        foreach ($due->fetchAll(PDO::FETCH_COLUMN) as $oid) {
            $pdo->beginTransaction();
            try {
                $st = $pdo->prepare("SELECT shop_id, buyer_id, items FROM shop_orders WHERE id = ? AND status = 'new' FOR UPDATE");
                $st->execute([(int) $oid]);
                $o = $st->fetch();
                $notifyBuyer = 0;
                if ($o) {
                    foreach (json_decode((string) $o['items'], true) ?: [] as $l) {
                        $pdo->prepare("UPDATE shop_products SET stock = stock + ? WHERE id = ? AND shop_id = ? AND stock IS NOT NULL")
                            ->execute([(int) $l['qty'], (int) $l['id'], (int) $o['shop_id']]);
                    }
                    $pdo->prepare("UPDATE shop_orders SET status = 'cancelled', updated_at = NOW() WHERE id = ?")->execute([(int) $oid]);
                    $notifyBuyer = (int) $o['buyer_id'];
                }
                $pdo->commit();
                if ($notifyBuyer > 0) {
                    try {
                        $msg = 'سفارش شماره ' . (int) $oid . ' چون پرداخت نشد لغو شد. اگر هنوز می‌خواهید، دوباره سفارش بدهید.';
                        create_notification($notifyBuyer, 'shop_order', 'سفارش لغو شد', $msg, null, null);
                        notify_user_push($notifyBuyer, ['title' => 'سفارش لغو شد', 'body' => $msg, 'url' => 'shop.php', 'tag' => 'shop-order-' . (int) $oid]);
                    } catch (Throwable $e) {  }
                }
            } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); }
        }
    }
} catch (Throwable $e) {  }
$pdo->exec("DELETE FROM user_sessions WHERE last_active_at IS NOT NULL AND last_active_at < (NOW() - INTERVAL 90 DAY)");
$bdir = __DIR__ . '/backups';
if (!is_dir($bdir)) { @mkdir($bdir, 0750, true); }
@file_put_contents($bdir . '/.htaccess', "Require all denied\nDeny from all\n");
$bfile = $bdir . '/db-' . date('Y-m-d') . '.sql.gz';
if (is_dir($bdir) && !file_exists($bfile) && (int) date('G') >= 3) {
    $gz = @gzopen($bfile . '.tmp', 'wb6');
    if ($gz) {
        foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $t) {
            $t = str_replace('`', '``', $t);
            $create = $pdo->query("SHOW CREATE TABLE `$t`")->fetch(PDO::FETCH_NUM);
            gzwrite($gz, "DROP TABLE IF EXISTS `$t`;\n" . $create[1] . ";\n");
            $st = $pdo->query("SELECT * FROM `$t`", PDO::FETCH_NUM);
            while ($r = $st->fetch()) {
                $vals = array_map(fn($v) => $v === null ? 'NULL' : $pdo->quote((string) $v), $r);
                gzwrite($gz, "INSERT INTO `$t` VALUES (" . implode(',', $vals) . ");\n");
            }
        }
        gzclose($gz);
        rename($bfile . '.tmp', $bfile);
    }
    $old = glob($bdir . '/db-*.sql.gz') ?: [];
    sort($old);
    foreach (array_slice($old, 0, max(0, count($old) - 7)) as $f) { @unlink($f); }
}
set_setting('cron_last_run', (string) time(), 'internal');
echo "ok\n";
