# راهنمای انتقال یونیک چت از cPanel به VPS

هدف: وب‌سرور سریع‌تر، پیام لحظه‌ای (WebSocket) و تماس صوتی/تصویری پایدار روی اینترنت موبایل.
مبنای راهنما: **Ubuntu 24.04 LTS** (nginx 1.24، PHP 8.3، MariaDB 10.11، Node 18+). روی Debian 12 هم تقریباً همین است.

> **وضعیت تست:** کانفیگ nginx و تنظیمات PHP بالا را روی یک nginx + php-fpm 8.3 + MariaDB واقعی اجرا و قوانین دسترسی، آپلود ۶۰ مگابایتی و سقف ۶۴ مگابایتی را سنجیدم. بخش‌های coturn، systemd، certbot و انتقال داده را روی VPS واقعی اجرا نکرده‌ام؛ همان دستورهای استاندارد و مستند آن ابزارها هستند، پس در هر مرحله «بررسی» را انجام بده.

---

## ۰. قبل از شروع

- **چه سروری؟** شروع معقول: ۲ vCPU، ۴ گیگ RAM، دیسک SSD/NVMe با ۴۰ گیگ یا بیشتر (آپلودها زیاد می‌شوند). سرور باید **IP ثابت و پورت‌های ۸۰/۴۴۳ و بازهٔ UDP** را بدهد؛ بعضی پلن‌های ارزان UDP را محدود می‌کنند و تماس را خراب می‌کنند. قبل از خرید بپرس.
- **مکان سرور:** برای کاربران ایرانی و الزامات میزبانی داخلی، سرور داخل ایران ساده‌تر است. الزامات حقوقی و مجوز را از مرجع رسمی بررسی کن؛ من وکیل نیستم.
- **دامنه:** رکورد `A` برای `example.ir` و `www` را به IP سرور بزن. مدتی قبل از انتقال TTL را روی ۳۰۰ ثانیه بگذار.
- **نسخهٔ پشتیبان کامل از هاست فعلی** (دیتابیس + پوشهٔ `uploads/` + `config.php`) قبل از هر کاری بگیر.
- **تغییر دامنه = قطع اشتراک پوش:** اشتراک‌های پوش به دامنه (origin) وصل‌اند. اگر دامنه همان بماند، بعد از انتقال همه چیز ادامه دارد (کلیدهای VAPID داخل دیتابیس‌اند و با آن می‌آیند). اگر دامنه عوض شود، کاربران باید دوباره اجازهٔ اعلان بدهند.

## ۱. آماده‌سازی سرور

```bash
ssh root@IP_SERVER
adduser deploy && usermod -aG sudo deploy          # کاربر غیر root
mkdir -p /home/deploy/.ssh && cp ~/.ssh/authorized_keys /home/deploy/.ssh/ && chown -R deploy:deploy /home/deploy/.ssh
# در /etc/ssh/sshd_config: PermitRootLogin no  و  PasswordAuthentication no  ← بعد: systemctl restart ssh
apt update && apt -y upgrade
apt -y install ufw fail2ban unattended-upgrades
ufw allow OpenSSH && ufw allow 80/tcp && ufw allow 443/tcp
ufw allow 3478 && ufw allow 5349 && ufw allow 49152:65535/udp      # coturn (مرحلهٔ ۸)
ufw enable
```

> قبل از `ufw enable` مطمئن شو در یک ترمینال دیگر با کاربر `deploy` وارد می‌شوی؛ وگرنه ممکن است خودت را قفل کنی.

## ۲. نصب بسته‌ها

```bash
apt -y install nginx mariadb-server certbot python3-certbot-nginx \
  php8.3-fpm php8.3-mysql php8.3-curl php8.3-mbstring php8.3-gd php8.3-xml php8.3-zip \
  nodejs npm coturn
```
بررسی: `php -v` (۸.۱ یا بالاتر)، `node -v` (۱۸ یا بالاتر)، `systemctl status nginx mariadb php8.3-fpm`.

## ۳. دیتابیس

```bash
mysql_secure_installation
mysql -uroot <<'SQL'
CREATE DATABASE unique_chat CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'uniquechat'@'localhost' IDENTIFIED BY 'یک-رمز-طولانی-و-تازه';
GRANT ALL PRIVILEGES ON unique_chat.* TO 'uniquechat'@'localhost';
SQL
```
رمز را **جدید** بساز؛ رمز هاست قبلی را استفاده نکن.

**تنظیم جست‌وجوی فارسی (پیشنهادی، قبل از وارد کردن داده):**
```bash
cat > /etc/mysql/mariadb.conf.d/99-unique-chat.cnf <<'EOF'
[mysqld]
character-set-server = utf8mb4
collation-server     = utf8mb4_unicode_ci
innodb_ft_min_token_size = 2     # کلمه‌های دوحرفی فارسی (من، تو، می، به) هم در جست‌وجوی سریع بیایند
EOF
systemctl restart mariadb
```
پیش‌فرض ۳ است و کلمه‌های کوتاه‌تر از مسیر کندتر (LIKE) جست‌وجو می‌شوند؛ برنامه خودش مقدار را می‌خواند و با آن سازگار می‌شود. اگر بعداً عوض کردی، ایندکس را دوباره بساز: `mysql unique-chat -e "ALTER TABLE messages DROP INDEX ft_body" && php /var/www/unique-chat/tools/build_fulltext.php`.

## ۴. فایل‌های برنامه

```bash
mkdir -p /var/www/unique-chat
# از زیپ یا rsync (پوشهٔ proj داخل زیپ را باز کن و محتوایش را اینجا بگذار)
rsync -a ./proj/ /var/www/unique-chat/
cd /var/www/unique-chat
cp config.local.example.php config.local.php && nano config.local.php   # نام دیتابیس، کاربر و رمز تازه
chown -R www-data:www-data /var/www/unique-chat
chmod -R u+rwX,g+rX,o-rwx /var/www/unique-chat
chmod 640 config.local.php
```
`config.local.php` را هرگز در گیت یا زیپ نگذار.

## ۵. PHP

```bash
cp docs/php-unique-chat.ini /etc/php/8.3/fpm/conf.d/99-unique-chat.ini
systemctl restart php8.3-fpm
```
این فایل سقف آپلود را ۶۴ مگابایت و opcache را روشن می‌کند. بدون آن، آپلود ویدیو در PHP با سقف پیش‌فرض ۸ مگابایت قطع می‌شود (در تست دیدم).

## ۶. nginx و HTTPS

```bash
mkdir -p /var/www/certbot
cp docs/nginx-site.conf /etc/nginx/sites-available/unique-chat
sed -i 's/example\.ir/دامنه-تو.ir/g' /etc/nginx/sites-available/unique-chat
ln -s /etc/nginx/sites-available/unique-chat /etc/nginx/sites-enabled/unique-chat
rm -f /etc/nginx/sites-enabled/default
```
گواهی قبل از اینکه بلاک ۴۴۳ بتواند بالا بیاید لازم است. ساده‌ترین راه: ابتدا فقط بلاک ۸۰ را با یک فایل موقت بالا بیاور، گواهی را بگیر، بعد فایل کامل را بگذار:

```bash
certbot certonly --webroot -w /var/www/certbot -d دامنه-تو.ir -d www.دامنه-تو.ir
nginx -t && systemctl reload nginx
systemctl list-timers | grep certbot        # تمدید خودکار فعال باشد
```
> اگر مسیر سوکت php-fpm شما با `/run/php/php8.3-fpm.sock` فرق دارد، همان را در فایل بگذار (`ls /run/php`).

**این کانفیگ چه می‌کند (و تست شد):** فقط `index/auth/admin/bot/shop/groupcall.php` اجرا می‌شوند. `config.php`، `config.local.php`، `cron.php` و هر PHP داخل `uploads/` پاسخ ۴۰۴ می‌دهند. پوشه‌های `backups`، `tests`، `docs`، `realtime`، `tools` و فایل‌های `.sql/.log/.env/.zip/.md` و `.git` بسته‌اند. آپلودها ایستا با `nosniff` و CSP محدود و پشتیبانی Range برای ویدیو سرو می‌شوند. بالاتر از ۶۴ مگابایت، nginx خودش ۴۱۳ می‌دهد.

**نکتهٔ مهم:** اگر جلوی سرور CDN یا پروکسی (مثل Cloudflare یا آروان) گذاشتی، برنامه IP کاربر را از `REMOTE_ADDR` می‌خواند و محدودیت‌های نرخ (rate limit) همه را یک IP می‌بینند. در آن حالت باید ماژول `realip` در nginx تنظیم شود (`set_real_ip_from` با رنج IP همان سرویس و `real_ip_header`). مستقیم بدون CDN این مشکل را ندارد.

## ۷. انتقال داده از cPanel

بهتر است شبانه انجام شود، با مدت قطعی کوتاه:

1. روی هاست قدیمی، سایت را از دسترس خارج کن (یا ساعت کم‌ترافیک انتخاب کن).
2. **دیتابیس:**
   ```bash
   # روی هاست قدیمی (SSH) یا phpMyAdmin → Export:
   mysqldump --single-transaction --default-character-set=utf8mb4 -u USER -p DBNAME | gzip > unique-chat.sql.gz
   # روی سرور جدید:
   scp unique-chat.sql.gz deploy@IP_SERVER:/tmp/ && ssh deploy@IP_SERVER
   gunzip -c /tmp/unique-chat.sql.gz | mysql -uroot unique_chat
   ```
3. **آپلودها:** `rsync -avz --progress USER@OLD_HOST:public_html/unique-chat/uploads/ /var/www/unique-chat/uploads/` سپس `chown -R www-data:www-data /var/www/unique-chat/uploads`.
4. اولین بازدید سایت مایگریشن‌های دیتابیس را خودکار اجرا می‌کند. اگر جدول پیام‌ها بیش از ۲۰۰ هزار ردیف دارد، ایندکس جست‌وجو را **دستی** بساز (در این مدت ارسال پیام قفل است، پس شبانه): `sudo -u www-data php /var/www/unique-chat/tools/build_fulltext.php`. تا آن لحظه جست‌وجو درست ولی کند کار می‌کند. `curl -I https://دامنه-تو.ir/auth.php` باید ۲۰۰ بدهد.
5. DNS را عوض کن. هاست قدیمی را **حداقل ۱–۲ هفته** نگه دار تا اگر مشکلی پیش آمد برگردی.

## ۸. گیت‌وی لحظه‌ای (WebSocket)

```bash
cd /var/www/unique-chat/realtime && npm install --omit=dev
openssl rand -hex 24                                # این را به‌عنوان RT_SECRET نگه دار
cp unique-chat-realtime.service /etc/systemd/system/
nano /etc/systemd/system/unique-chat-realtime.service   # RT_SECRET=... ، و ALLOWED_ORIGIN=https://دامنه-تو.ir را از حالت کامنت دربیاور
systemctl daemon-reload && systemctl enable --now unique-chat-realtime
systemctl status unique-chat-realtime
curl -s -H "x-rt-secret: RT_SECRET_تو" http://127.0.0.1:8787/health
```
سپس در **پنل ادمین → تب «تماس / WebRTC» → کارت «پیام لحظه‌ای»**:
- آدرس عمومی: `wss://دامنه-تو.ir/ws`
- آدرس داخلی: `http://127.0.0.1:8787`
- کلید: همان RT_SECRET → «ذخیره» → «تست اتصال» باید ✅ بدهد.

اگر گیت‌وی بیفتد، کاربران خودکار به پولینگ برمی‌گردند؛ پس خرابی آن قطع کامل نیست. پورت ۸۷۸۷ را از بیرون باز نکن (nginx فقط `/ws` را رد می‌کند).

## ۹. سرور TURN (coturn) برای تماس

بدون TURN، تماس روی بعضی اینترنت‌های موبایل برقرار نمی‌شود. از v78 برنامه **رمز موقت** می‌دهد: هر کاربر رمز ۱۲ساعتهٔ جدا می‌گیرد (استاندارد TURN REST API) و رمز ثابتی در مرورگرها نمی‌ماند.

```bash
openssl rand -hex 24      # این را به‌عنوان TURN_SECRET نگه دار
```
```
# /etc/turnserver.conf  (مقدارهای قبلی را با این‌ها عوض کن)
listening-port=3478
tls-listening-port=5349
fingerprint
use-auth-secret
static-auth-secret=TURN_SECRET_تو
realm=دامنه-تو.ir
cert=/etc/coturn/certs/fullchain.pem
pkey=/etc/coturn/certs/privkey.pem
no-multicast-peers
denied-peer-ip=10.0.0.0-10.255.255.255
denied-peer-ip=172.16.0.0-172.31.255.255
denied-peer-ip=192.168.0.0-192.168.255.255
denied-peer-ip=127.0.0.0-127.255.255.255
total-quota=100
```
> دقت کن `lt-cred-mech` و خط `user=` را **حذف** کنی؛ با `use-auth-secret` همراه نمی‌شوند.

```bash
# coturn نمی‌تواند مستقیم از /etc/letsencrypt بخواند؛ هر بار تمدید، گواهی را کپی کن:
mkdir -p /etc/coturn/certs
cat > /etc/letsencrypt/renewal-hooks/deploy/coturn.sh <<'EOF'
#!/bin/sh
cp /etc/letsencrypt/live/دامنه-تو.ir/fullchain.pem /etc/coturn/certs/
cp /etc/letsencrypt/live/دامنه-تو.ir/privkey.pem  /etc/coturn/certs/
chown turnserver:turnserver /etc/coturn/certs/*.pem && chmod 640 /etc/coturn/certs/*.pem
systemctl restart coturn
EOF
chmod +x /etc/letsencrypt/renewal-hooks/deploy/coturn.sh && /etc/letsencrypt/renewal-hooks/deploy/coturn.sh
echo "TURNSERVER_ENABLED=1" >> /etc/default/coturn
systemctl enable --now coturn
```
در پنل ادمین (تب «تماس / WebRTC»):
- «آدرس سرور TURN»: `turn:دامنه-تو.ir:3478` (برای چند آدرس، با ویرگول جدا کن؛ مثلاً `turn:دامنه-تو.ir:3478,turns:دامنه-تو.ir:5349`)
- «رمز مشترک TURN»: همان `TURN_SECRET`. نام کاربری و رمز ثابت را **خالی بگذار** (اگر رمز مشترک پر باشد نادیده گرفته می‌شوند).

**بررسی:** `turnutils_uclient -u USERNAME -w CREDENTIAL -p 3478 دامنه-تو.ir` با مقدارهایی که `index.php?action=get_ice_servers` می‌دهد (در مرورگرِ واردشده، تب Network) باید بدون خطای Allocation تمام شود. من همین را روی coturn واقعی تست کردم: رمز معتبر پذیرفته شد؛ رمز غلط، منقضی‌شده و امضاشده با secret دیگر رد شدند.

> **مهم:** تا وقتی «آدرس سرور TURN» خالی باشد، برنامه به‌صورت پیش‌فرض از سرورهای عمومی `openrelay.metered.ca` (با رمز عمومی مشترک) و STUN گوگل استفاده می‌کند. محتوای تماس رمزنگاری است، اما آدرس IP کاربران به آن سرویس‌های خارجی می‌رسد و پایداری‌اش دست ما نیست. با تنظیم TURN خودت این پیش‌فرض کنار می‌رود. STUN گوگل هنوز در فهرست STUN هست؛ اگر نمی‌خواهی، در همان تب فقط `stun:دامنه-تو.ir:3478` بگذار (coturn خودش STUN هم می‌دهد).

## ۱۰. کرون و پشتیبان‌گیری

```bash
echo '* * * * * www-data /usr/bin/php /var/www/unique-chat/cron.php >/dev/null 2>&1' > /etc/cron.d/unique-chat
```
کرون پیام‌های زمان‌بندی‌شده، خودتخریب، تماس‌های بی‌پاسخ، تلاش مجدد وب‌هوک ربات‌ها و **پشتیبان روزانهٔ دیتابیس** (بعد از ساعت ۳، ۷ نسخهٔ آخر در `backups/`) را انجام می‌دهد. این پشتیبان روی همان سرور است؛ اگر سرور از بین برود، با آن می‌رود. **حتماً بیرون از سرور هم کپی بگیر:**

```bash
# روی یک سرور/سیستم دیگر، روزانه:
rsync -a deploy@IP_SERVER:/var/www/unique-chat/backups/ ~/unique-chat-backups/db/
rsync -a deploy@IP_SERVER:/var/www/unique-chat/uploads/ ~/unique-chat-backups/uploads/
```
یک بار هم **بازیابی را امتحان کن** (روی یک دیتابیس تستی)؛ پشتیبانی که بازیابی‌اش را امتحان نکرده‌ای، پشتیبان حساب نمی‌شود.

## ۱۱. تنظیم‌های بعد از راه‌اندازی در پنل ادمین

- ایمیل تماس پوش (`vapid_subject`): پیش‌فرض `mailto:admin@example.com` است؛ یک ایمیل واقعی بگذار.
- SMS (sms.ir) را وصل و «حالت تست OTP» را خاموش کن. تا این کار نشده، ثبت‌نام بدون تأیید شماره ممکن است.
- `shop_zp_base` را دست نزن مگر برای تست.

## ۱۲. چک‌لیست پذیرش (قبل از تغییر DNS نهایی یا بلافاصله بعد از آن)

- [ ] `https://دامنه-تو.ir/auth.php` باز می‌شود و گواهی معتبر است؛ `http://` به `https://` می‌رود.
- [ ] `/config.php`، `/cron.php`، `/backups/` و `/uploads/x.php` از بیرون **۴۰۳ یا ۴۰۴** می‌دهند.
- [ ] ثبت‌نام/ورود و ارسال پیام بین دو گوشی درست کار می‌کند؛ «تست اتصال» realtime ✅.
- [ ] ارسال یک ویدیوی ~۵۰ مگابایتی موفق است و پخش/جلو-عقب‌کردنش کار می‌کند.
- [ ] تماس صوتی/تصویری بین **دو اینترنت موبایل متفاوت** (نه Wi-Fi یکسان) برقرار می‌شود.
- [ ] تماس بعد از ۱۲ ساعت باز بودن برنامه هم وصل می‌شود (رمز TURN خودکار هر ۲۰ دقیقه تازه می‌شود).
- [ ] اعلان پوش روی یک گوشی اندروید با برنامهٔ بسته به دست می‌رسد.
- [ ] سفارش آزمایشی فروشگاه (و یک پرداخت ۱٬۰۰۰ تومانی زرین‌پال با دامنهٔ ثبت‌شده) کامل می‌شود.
- [ ] `ls /var/www/unique-chat/backups` فردا صبح یک فایل `db-تاریخ.sql.gz` دارد.

## ۱۳. نگهداری

- `journalctl -u unique-chat-realtime -f` برای گیت‌وی؛ `/var/log/nginx/error.log` برای وب؛ `/var/log/php8.3-fpm.log` برای PHP.
- `apt update && apt upgrade` ماهانه (و `unattended-upgrades` فعال برای وصله‌های امنیتی).
- اگر کند شد، به این ترتیب بررسی کن (هر مرحله را اندازه بگیر، حدس نزن): ۱) realtime روشن است؟ ۲) opcache فعال است؟ ۳) `SHOW FULL PROCESSLIST` و لاگ کوئری‌های کند MariaDB (`slow_query_log=1`)؛ ایندکس‌های v25 حتماً ساخته شده باشند؛ ۴) RAM و `pm.max_children` در `/etc/php/8.3/fpm/pool.d/www.conf`؛ ۵) بعد از همه، سرور بزرگ‌تر یا جداکردن دیتابیس.
- **جست‌وجوی پیام:** جست‌وجوی سراسری از ایندکس FULLTEXT استفاده می‌کند (کلمه‌هایی که با عبارت **شروع** می‌شوند؛ «سلا» ← «سلام» ولی «لام» ← «سلام» نه). عبارت‌های کوتاه، کلمه‌های ایست انگلیسی (the, and, …) یا بیش از ۸ کلمه خودکار به جست‌وجوی قدیمی (هر قسمت از متن) می‌روند که با رشد تعداد پیام‌ها کندتر می‌شود. جست‌وجو داخل یک گفتگو همچنان قسمتی-از-کلمه است. پیام‌های رمزنگاری‌شده (چت محرمانه) روی سرور جست‌وجوپذیر نیستند. اگر به ده‌ها میلیون پیام رسیدی، موتور جست‌وجوی جدا (Meilisearch/Manticore) لازم می‌شود.

## عیب‌یابی سریع

| نشانه | علت محتمل | راه‌حل |
|---|---|---|
| صفحه ۵۰۲ می‌دهد | سوکت php-fpm اشتباه یا سرویس خوابیده | `ls /run/php`، `systemctl status php8.3-fpm`، مسیر `fastcgi_pass` |
| «Access denied.» از PHP | `www-data` به فایل‌ها دسترسی ندارد | `chown -R www-data:www-data`، `chmod` مرحلهٔ ۴ |
| آپلود ویدیو قطع می‌شود | سقف PHP هنوز ۸ مگابایت | مرحلهٔ ۵ را انجام بده و `php8.3-fpm` را ری‌استارت کن |
| آپلود ۴۱۳ می‌دهد | فایل بزرگ‌تر از ۶۴ مگابایت | عمدی است؛ `client_max_body_size` و `MAX_UPLOAD_BYTES` را باهم عوض کن |
| «تست اتصال» ❌ با کد ۴۰۴ | کلید پنل با `RT_SECRET` فرق دارد | هر دو را یکی کن، سرویس را ری‌استارت کن |
| پیام‌ها دیر می‌رسند | WebSocket وصل نمی‌شود | Console مرورگر؛ معمولاً هدرهای `Upgrade/Connection` در nginx |
| تماس فقط روی Wi-Fi کار می‌کند | TURN در دسترس نیست | پورت‌های ۳۴۷۸/۵۳۴۹ و بازهٔ UDP، گواهی coturn، آدرس در پنل |
| «Cannot complete Allocation» | `lt-cred-mech`/`user=` در coturn مانده یا secret پنل با `static-auth-secret` فرق دارد | هر دو را یکی کن و `lt-cred-mech` را بردار |
| محدودیت نرخ همه را یکی می‌بیند | جلوی سرور CDN/پروکسی است | تنظیم `realip` در nginx |
| پرداخت زرین‌پال برنمی‌گردد | دامنه در پنل زرین‌پال ثبت/تأیید نیست یا `callback` با دامنه نمی‌خواند | دامنه را ثبت کن؛ `https` باشد |
