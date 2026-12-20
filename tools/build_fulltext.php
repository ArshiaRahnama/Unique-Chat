<?php
/**
 * tools/build_fulltext.php — ساخت دستیِ ایندکس جست‌وجوی پیام‌ها (FULLTEXT)
 * برای جدول بزرگ (بیش از ۲۰۰ هزار پیام) که مایگریشن v29 آن را خودکار نمی‌سازد.
 * ساخت اولین ایندکس FULLTEXT جدول را بازسازی می‌کند و در این مدت ارسال پیام کند یا متوقف می‌شود؛
 * شبانه و در زمان کم‌ترافیک اجرا کن (ترجیحاً با سایت در حالت نگهداری). فقط خط فرمان:
 *   php tools/build_fulltext.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../config.php';
$pdo = db();
if (search_fts_ready($pdo, false)) { echo "ایندکس از قبل وجود دارد.\n"; exit(0); }
$t = microtime(true);
echo "در حال ساخت ایندکس FULLTEXT… (ممکن است چند دقیقه طول بکشد)\n";
if (!search_build_fulltext($pdo)) { fwrite(STDERR, "ساخت ایندکس ناموفق بود.\n"); exit(1); }
printf("انجام شد (%.1f ثانیه). جست‌وجوی سراسری از این لحظه سریع است.\n", microtime(true) - $t);
