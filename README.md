<div align="center">

<img src="assets/logo/logo-256.png" width="128" alt="Unique Chat">

# Unique Chat · یونیک چت

### The messenger you host yourself. 💬 Fast, gold, and nobody asks for your phone number.

A Persian (RTL) web messenger in plain PHP + MariaDB. No framework, no tracking, sign up with Google or Discord and pick your own ID.

![version](https://img.shields.io/badge/version-1.0.0-F2BD3A?style=flat-square&labelColor=0a0a0e)
![php](https://img.shields.io/badge/PHP-8.x-F2BD3A?style=flat-square&labelColor=0a0a0e)
![mariadb](https://img.shields.io/badge/MariaDB-10.x-F2BD3A?style=flat-square&labelColor=0a0a0e)
![license](https://img.shields.io/badge/license-AGPL--3.0-F2BD3A?style=flat-square&labelColor=0a0a0e)

**English** · [فارسی](#فارسی)

<img src="docs/screenshots/chat-desktop-dark.png" width="88%" alt="Unique Chat desktop, dark gold theme">

</div>

## English

### What is this?
Unique Chat is a full messenger you can run on your own server: private chats, groups, channels, voice and video, bots, even a shop. Think "Telegram-ish, but yours", and it installs by uploading files.

### Why you might like it
- 🔐 **Google or Discord sign-up only.** No phone numbers. After connecting, you choose a unique **ID + password**, and later you can log in with either or with the connected account.
- 💬 Private chats, groups, channels, replies, reactions, polls, scheduled messages, stickers, voice and video messages, files, saved messages and folders.
- 🕵️ Optional **end-to-end encryption**, voice/video calls, group calls (LiveKit), and a real-time gateway (Node WebSocket).
- 🤖 Bots API, shop/payments module, admin panel, installable **PWA** plus Android TWA files.
- 🌗 Gold "Unique" theme in dark and light, plus 6 more accents. Mobile-first, keyboard friendly, reduced-motion aware.

### Take a look
| Login | Pick your ID | Chats on a phone |
|---|---|---|
| <img src="docs/screenshots/login-mobile.png" width="220"> | <img src="docs/screenshots/setup-mobile.png" width="220"> | <img src="docs/screenshots/chats-mobile-dark.png" width="220"> |

<p align="center"><img src="docs/screenshots/chat-desktop-light.png" width="70%" alt="Light mode"></p>

> Demo data only.

### Quick start
1. PHP 8.x with `pdo_mysql`, `curl`, `gd`, `mbstring`, and MariaDB/MySQL.
2. Copy `config.local.example.php` to `config.local.php` and add your DB credentials. That file is git-ignored, so your secrets stay yours. Tables are created automatically on first load.
3. Make Google and/or Discord OAuth apps and drop the credentials into `config.local.php` or the admin panel. Guide: [docs/OAUTH-fa.md](docs/OAUTH-fa.md). Redirect URI: `https://YOUR-DOMAIN/oauth.php?action=callback&provider=google|discord`.
4. Make `uploads/` writable and keep its `.htaccess`.
5. Want more? Real-time gateway in [realtime/](realtime/), VPS/nginx guide in [docs/VPS-fa.md](docs/VPS-fa.md), plus E2EE, calls, bots and Android notes in `docs/`.

### Tests
`tests/e2e` has a Playwright suite with a fake OAuth provider. It was **not** run against real Google/Discord or a production MariaDB, so test your own deployment before going live.

### Contributing
Bugs, ideas, translations, pull requests: all welcome. Open an issue and say hi.

### License
AGPL-3.0. Use it, change it, share it, keep it open.

---

## فارسی

### این چیه؟
یونیک چت یه پیام‌رسان کامل که خودت رو سرور خودت اجراش می‌کنی: چت خصوصی، گروه، کانال، تماس صوتی/تصویری، ربات و حتی فروشگاه. یه چیزی مثل «تلگرام ولی مال خودت»، و نصبش فقط آپلود فایله.

### چرا دوستش داری
- 🔐 **ثبت‌نام فقط با گوگل یا دیسکورد.** بدون شماره تلفن. بعد از اتصال، آیدی و رمز خودت رو می‌ذاری و با هر دو راه می‌تونی وارد بشی.
- 💬 چت خصوصی، گروه، کانال، پاسخ، واکنش، نظرسنجی، پیام زمان‌بندی‌شده، استیکر، پیام صوتی و تصویری، فایل، پیام‌های ذخیره‌شده و پوشه.
- 🕵️ رمزنگاری سرتاسری (اختیاری)، تماس صوتی/تصویری و گروهی، سرور realtime.
- 🤖 API ربات، فروشگاه، پنل ادمین، PWA و فایل‌های اندروید.
- 🌗 تم طلایی «یونیک» تیره و روشن و ۶ رنگ دیگه.

### نصب سریع
۱) `config.local.example.php` رو کپی کن به `config.local.php` و اطلاعات دیتابیس رو بذار (تو git ignore هست). جدول‌ها خودکار ساخته می‌شن.
۲) اپ گوگل/دیسکورد بساز: [docs/OAUTH-fa.md](docs/OAUTH-fa.md).
۳) پوشه‌ی `uploads/` باید قابل‌نوشتن باشه.
۴) راهنمای VPS و بقیه‌ی بخش‌ها تو پوشه‌ی `docs/` هست.

### مشارکت
باگ، ایده، ترجمه یا پول‌ریکوئست؟ خوش اومدی. یه Issue باز کن.

### مجوز
AGPL-3.0 — استفاده کن، تغییر بده، به اشتراک بذار و متن‌باز نگهش دار.
