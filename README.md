<div align="center">

<img src="assets/logo/logo-256.png" width="128" alt="Unique Chat logo">

# Unique Chat · یونیک چت

**A fast, self-hosted Persian (RTL) web messenger — PHP + MariaDB, no framework.**
Sign up with Google or Discord, pick your own ID & password, chat.

![version](https://img.shields.io/badge/version-1.0.0-F2BD3A?style=flat-square)
![php](https://img.shields.io/badge/PHP-8.x-777BB4?style=flat-square)
![db](https://img.shields.io/badge/MariaDB-10.x-003545?style=flat-square)
![license](https://img.shields.io/badge/license-AGPL--3.0-blue?style=flat-square)

[English](#english) · [فارسی](#فارسی)

</div>

<p align="center">
  <img src="docs/screenshots/chat-desktop-dark.png" width="88%" alt="Unique Chat – desktop, dark gold theme">
</p>

## English

### Highlights
- **Google / Discord only sign-up** (OAuth 2.0 + PKCE + state). No phone numbers. After connecting, the user sets a unique **ID (username) + password**.
- Log in with **username + password** *or* with the connected account. Link / unlink providers and change the password from Settings.
- Private chats, groups, channels, replies, reactions, polls, scheduled messages, stickers, voice & video messages, file sharing, saved messages, folders.
- **End-to-end encryption** option, voice/video calls, group calls (LiveKit), real-time gateway (Node WebSocket).
- Bots API, shop/payments module, admin panel, installable **PWA** (+ Android TWA files).
- Gold "Unique" theme (dark/light) plus 6 more accents. Mobile-first, accessible (focus rings, reduced motion, ARIA).

### Screenshots
| Login | ID & password step | Chats (mobile) |
|---|---|---|
| <img src="docs/screenshots/login-mobile.png" width="220"> | <img src="docs/screenshots/setup-mobile.png" width="220"> | <img src="docs/screenshots/chats-mobile-dark.png" width="220"> |

<p align="center"><img src="docs/screenshots/chat-desktop-light.png" width="70%" alt="Light mode"></p>

> Screenshots use demo data.

### Quick start
1. PHP 8.x with `pdo_mysql`, `curl`, `gd`, `mbstring`; MariaDB/MySQL.
2. Copy `config.local.example.php` → `config.local.php` and fill in DB credentials (this file is git-ignored). Tables are created/migrated automatically on first load.
3. Create OAuth apps and set the credentials in `config.local.php` or the admin panel — see [docs/OAUTH-fa.md](docs/OAUTH-fa.md). Redirect URI: `https://YOUR-DOMAIN/oauth.php?action=callback&provider=google|discord`.
4. Make `uploads/` writable; keep its `.htaccess`.
5. Optional: real-time gateway ([realtime/](realtime/)), VPS/nginx guide ([docs/VPS-fa.md](docs/VPS-fa.md)), E2EE, group calls, bots, Android — see `docs/`.

### Tests
`tests/e2e` contains a Playwright + fake OAuth provider suite (SQLite shim). It has **not** been run against real Google/Discord or a production MariaDB — test your own deployment before going live.

### License
AGPL-3.0 — add the `LICENSE` file through GitHub's *Add file → Create new file → LICENSE → Choose a license template*.

---

## فارسی

**یونیک چت** یک پیام‌رسان وب فارسی (راست‌به‌چپ)، سریع و self-hosted است؛ با PHP و MariaDB و بدون فریم‌ورک.

### امکانات
- **ثبت‌نام فقط با اتصال حساب Google یا Discord** (بدون شماره تلفن). بعد از اتصال موفق، کاربر **آیدی و رمز عبور** خودش را تعیین می‌کند.
- ورود با **آیدی + رمز** یا با **حساب متصل‌شده**؛ اتصال/قطع حساب‌ها و تغییر رمز از تنظیمات.
- چت خصوصی، گروه، کانال، پاسخ، واکنش، نظرسنجی، پیام زمان‌بندی‌شده، استیکر، پیام صوتی/تصویری، فایل، پیام‌های ذخیره‌شده، پوشه‌ها.
- رمزنگاری سرتاسری (اختیاری)، تماس صوتی/تصویری و گروهی، سرور realtime، API ربات، فروشگاه، پنل ادمین، PWA و فایل‌های اندروید.
- تم طلایی «یونیک» (تیره/روشن) و ۶ رنگ دیگر.

### نصب سریع
۱) `config.local.example.php` را به `config.local.php` کپی و اطلاعات دیتابیس را وارد کنید (در git ignore است). جدول‌ها خودکار ساخته می‌شوند.
۲) اپلیکیشن Google/Discord بسازید: [docs/OAUTH-fa.md](docs/OAUTH-fa.md).
۳) پوشه‌ی `uploads/` قابل‌نوشتن باشد.
۴) راهنمای VPS و بقیه‌ی بخش‌ها در پوشه‌ی `docs/`.

### مجوز
AGPL-3.0 — فایل `LICENSE` را از قالب‌های GitHub اضافه کنید.

---
<sub>Made by [Arshia Rahnama](https://github.com/ArshiaRahnama) · version 1.0.0</sub>
