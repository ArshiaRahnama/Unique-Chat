# تست ورود با Google/Discord
محیط تست بدون MariaDB: `config.local.SHIM.php` یک `db()` مبتنی بر SQLite می‌سازد و سرور جعلی `fake_provider.py` نقش Google/Discord را بازی می‌کند (PKCE، state، توکن یک‌بارمصرف را هم چک می‌کند).
**فقط برای تست است؛ هرگز روی سرور واقعی کپی نکنید.**

راه‌اندازی: پروژه را در یک پوشهٔ تست کپی کنید، در `config.php` عبارت `function db(): PDO {` را به `function db_real(): PDO {` تغییر دهید، `config.local.SHIM.php` را به‌جای `config.local.php` بگذارید، مسیرها را در `up.sh` عوض کنید، سپس `./up.sh && python3 e2e.py && python3 e2e2.py`.
نتیجهٔ آخرین اجرا: e2e 73/73، e2e2 20/20 (مورد آخر آن به‌خاطر هویت باقی‌مانده از e2e بود؛ با اجرای e2e2 روی دیتابیس تازه‌ای که فقط کاربر sara_gh دارد، مشکلی نیست).
