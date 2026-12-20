# هسته‌ی پیام لحظه‌ای (WebSocket) — راهنمای نصب روی VPS

این سرویس **اختیاری** است. تا وقتی نصب و در پنل ادمین فعال نشود، یونیک چت مثل قبل با «پولینگ هوشمند» کار می‌کند
(حتی روی هاست اشتراکی). با فعال شدنش، پیام‌ها، تیک «خوانده شد»، «در حال نوشتن…» و زنگ تماس تقریباً **بلافاصله** (زیر ۲۰۰ میلی‌ثانیه)
می‌رسند و فشار روی دیتابیس چند برابر کم می‌شود.

## چطور کار می‌کند
دیتابیس و منطق همچنان در PHP است. گیت‌وی فقط وقتی چیزی برای کسی تغییر کند به اتصال‌های بازش «زنگ» می‌زند (`poke`) و مرورگر
داده‌ی تازه را از PHP می‌گیرد. توکن اتصال را PHP با HMAC امضا می‌کند (۱ ساعت اعتبار)؛ گیت‌وی به دیتابیس دسترسی ندارد.
اگر گیت‌وی بیفتد، ارسال پیام کند نمی‌شود و کاربران خودکار به پولینگ برمی‌گردند.

## نصب (Ubuntu/Debian)
1. Node.js 18+ را نصب کنید: `apt install -y nodejs npm`
2. پوشه‌ی `realtime` را کنار سایت بگذارید (مثلاً `/var/www/unique-chat/realtime`) و `npm install --omit=dev` را در آن بزنید.
3. یک کلید تصادفی بسازید: `openssl rand -hex 24` (همین را در مرحله‌ی ۵ در پنل هم می‌گذارید).
4. فایل `unique-chat-realtime.service` را به `/etc/systemd/system/` کپی کنید، `RT_SECRET` را عوض کنید و:
   `systemctl daemon-reload && systemctl enable --now unique-chat-realtime`
5. محتوای `nginx-snippet.conf` را داخل بلاک `server` سایت (با HTTPS) بگذارید و `nginx -s reload` بزنید.
6. پنل ادمین → تب «تماس / WebRTC» → کارت «پیام لحظه‌ای»:
   - آدرس عمومی: `wss://دامنه-شما/ws`
   - آدرس داخلی: `http://127.0.0.1:8787`
   - کلید: همان RT_SECRET → «ذخیره» → «تست اتصال» باید ✅ نشان دهد.

> فایروال: پورت 8787 را از بیرون باز نکنید (فقط 127.0.0.1). از بیرون فقط 443 لازم است.

## سرور TURN برای تماس (coturn) — لازم برای تماس روی اینترنت موبایل
```
apt install -y coturn
# /etc/turnserver.conf
listening-port=3478
tls-listening-port=5349
fingerprint
lt-cred-mech
realm=example.com
user=uniquechat:یک-رمز-قوی
cert=/etc/letsencrypt/live/example.com/fullchain.pem
pkey=/etc/letsencrypt/live/example.com/privkey.pem
no-multicast-peers
denied-peer-ip=10.0.0.0-10.255.255.255
denied-peer-ip=172.16.0.0-172.31.255.255
denied-peer-ip=192.168.0.0-192.168.255.255
```
`systemctl enable --now coturn` و پورت‌های 3478 (UDP/TCP) و 5349 و بازه‌ی 49152-65535 UDP را باز کنید. سپس در همان تب پنل:
آدرس TURN: `turn:دامنه-شما:3478` ، نام کاربری `uniquechat` ، رمز همان بالا.

## عیب‌یابی
- «تست اتصال» ❌ با کد 404: کلید در پنل با RT_SECRET سرویس یکی نیست.
- کاربران پیام را دیر می‌گیرند: در کنسول مرورگر ببینید WebSocket وصل می‌شود؟ معمولاً nginx آپگرید را رد کرده (خطوط Upgrade/Connection).
- `journalctl -u unique-chat-realtime -f` لاگ سرویس را نشان می‌دهد.
