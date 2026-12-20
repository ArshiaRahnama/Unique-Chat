# راه‌اندازی ورود و ثبت‌نام با Google / Discord

ثبت‌نام فقط با اتصال حساب Google یا Discord انجام می‌شود (شماره موبایل لازم نیست). بعد از اتصال موفق، کاربر آیدی و رمز عبور خودش را می‌گذارد؛ از آن به بعد هم با آیدی+رمز و هم با دکمهٔ Google/Discord می‌تواند وارد شود.

## ۱) آدرس بازگشت (Redirect URI)
اگر سایت روی `https://example.com/chat/` است:
- Google: `https://example.com/chat/oauth.php?action=callback&provider=google`
- Discord: `https://example.com/chat/oauth.php?action=callback&provider=discord`

آدرس دقیق را در پنل ادمین ← «ورود با Google/Discord» هم می‌بینید. **باید HTTPS باشد** (Google روی دامنهٔ واقعی http را قبول نمی‌کند). اگر پشت پروکسی/CDN هستید «آدرس پایهٔ سایت» را همان‌جا پر کنید.

## ۲) Google
1. [Google Cloud Console](https://console.cloud.google.com/) ← APIs & Services ← OAuth consent screen: نام برنامه، ایمیل پشتیبانی. دامنه را به Authorized domains اضافه کنید.
2. Credentials ← Create credentials ← OAuth client ID ← نوع **Web application**.
3. Authorized redirect URIs: آدرس بالا. Client ID و Client Secret را بردارید.
4. تا وقتی برنامه در حالت Testing است فقط Test users وارد می‌شوند؛ برای عموم «Publish app» کنید (scope‌ها فقط openid/email/profile هستند و نیاز به بازبینی ویژه ندارند).

## ۳) Discord
1. [Discord Developer Portal](https://discord.com/developers/applications) ← New Application.
2. OAuth2 ← Redirects: آدرس بالا را اضافه کنید. Client ID و Client Secret (Reset Secret) را بردارید.
3. scope‌های استفاده‌شده: `identify email`.

## ۴) گذاشتن کلیدها
- **توصیه‌شده:** در `config.local.php` (بیرون از وب یا غیرقابل‌دانلود):
  ```php
  define('OAUTH_GOOGLE_CLIENT_ID', '...');   define('OAUTH_GOOGLE_CLIENT_SECRET', '...');
  define('OAUTH_DISCORD_CLIENT_ID', '...');  define('OAUTH_DISCORD_CLIENT_SECRET', '...');
  ```
- یا از پنل ادمین (Secret ذخیره می‌شود ولی هرگز دوباره نمایش داده نمی‌شود).
هر ارائه‌دهنده‌ای که کلیدش کامل نباشد، دکمه‌اش نشان داده نمی‌شود. اگر هیچ‌کدام تنظیم نشده باشند صفحهٔ ثبت‌نام پیام «هنوز فعال نشده» می‌دهد.

## ۵) رفتار و امنیت
- هویت فقط با (provider, شناسهٔ حساب) تطبیق داده می‌شود؛ **هرگز با ایمیل به حساب موجود وصل نمی‌شود** (جلوگیری از تصاحب حساب).
- state تصادفی + PKCE (S256)؛ هر بازگشت فقط یک‌بار و تا ۱۰ دقیقه معتبر است. مرحلهٔ «آیدی و رمز» تا ۱۵ دقیقه بعد از اتصال فرصت دارد و تا پایان آن هیچ حسابی ساخته نمی‌شود.
- رمز: حداقل ۸ کاراکتر، نه فقط عدد، نه برابر آیدی؛ با `password_hash` ذخیره می‌شود. بعد از تغییر رمز در تنظیمات، دستگاه‌های دیگر خارج می‌شوند.
- قطع اتصال یک حساب از تنظیمات رمز فعلی می‌خواهد. اتصال حساب دوم هم با توکن CSRF است.
- حساب‌های ساخته‌شده با OAuth شمارهٔ موبایل ندارند (در دیتابیس مقدار ساختگی `oa…` در ستون phone نگه داشته می‌شود چون ستون قدیمی NOT NULL UNIQUE است). برای این حساب‌ها تأیید دو مرحله‌ای پیامکی و بازیابی پیامکی غیرفعال است؛ بازیابی = ورود با حساب متصل و تعویض رمز در تنظیمات.
- حساب‌های قدیمی (با موبایل) سالم می‌مانند و می‌توانند از تنظیمات Google/Discord را هم وصل کنند.

## ۶) محدودیت‌های شناخته‌شده
- عکس پروفایل Google/Discord وارد برنامه نمی‌شود (دانلود تصویر از آدرس بیرونی عمداً انجام نشده)؛ کاربر عکسش را خودش می‌گذارد.
- روی MariaDB واقعی در محیط توسعه اجرا نشد؛ جدول `oauth_identities` در اولین بارگذاری خودکار ساخته می‌شود (`upgrade_schema_oauth`) و باید در اولین اجرا لاگ خطا را نگاه کنید. تست‌ها با SQLite و سرور جعلی انجام شد (tests/oauth-v112).
- با Client ID/Secret واقعی Google/Discord تست نشده (به این حساب‌ها دسترسی نبود).
