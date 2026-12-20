# راهنمای API ربات‌ها

## ساخت ربات
پنل ادمین ← تب «ربات‌ها» ← نام و آیدی را وارد کنید ← **توکن** نمایش داده می‌شود (فقط یک‌بار؛ در جای امن نگه دارید و در گیت نگذارید). اگر لو رفت «توکن جدید» بزنید.
کاربران ربات را با آیدی‌اش جست‌وجو و با آن چت می‌کنند.

## آدرس
`https://دامنه-شما/unique-chat/bot.php?token=TOKEN&method=METHOD`
(توکن را می‌توانید در هدر `X-Bot-Token` هم بدهید؛ این روش امن‌تر است چون در لاگ سرور نمی‌ماند.)

## متدها
| متد | پارامترها | توضیح |
|---|---|---|
| `getMe` | — | مشخصات ربات |
| `getUpdates` | `offset` (اختیاری)، `limit` (حداکثر ۱۰۰) | پیام‌های جدیدی که برای ربات آمده با `update_id` بزرگ‌تر از `offset` |
| `sendMessage` | `chat_id`، `text` (حداکثر ۴۰۰۰ کاراکتر)، `buttons` (اختیاری) | ارسال پیام متنی به گفتگویی که ربات عضو آن است |
| `sendPhoto` | `chat_id`، فایل `photo` (multipart)، `caption`، `buttons` | ارسال عکس (jpg/png/gif/webp) |
| `sendDocument` | `chat_id`، فایل `document` (multipart)، `caption`، `buttons` | ارسال سند (pdf, docx, xlsx, zip, txt, csv, ...) |

### دکمه‌ها
پارامتر `buttons` یک آرایهٔ JSON از متن‌هاست، مثل `["بله","خیر"]` (حداکثر ۸ دکمه، هر کدام تا ۴۰ کاراکتر). با لمس هر دکمه، **همان متن از طرف کاربر برای ربات فرستاده می‌شود** و از طریق `getUpdates` به دستت می‌رسد.
```
curl "https://example.ir/unique-chat/bot.php?method=sendMessage" -H "X-Bot-Token: TOKEN" \
  -d chat_id=1 --data-urlencode 'text=ادامه بدهیم؟' --data-urlencode 'buttons=["بله","خیر"]'
curl "https://example.ir/unique-chat/bot.php?method=sendPhoto" -H "X-Bot-Token: TOKEN" \
  -F chat_id=1 -F photo=@pic.png -F caption="سلام"
```

پاسخ همیشه JSON است: `{"ok": true, "result": ...}` یا `{"ok": false, "error": "..."}`.
خطاها: `invalid_token` (401)، `chat_not_found` (404)، `blocked_by_user` (403)، `rate_limited` (429، سقف ۶۰ پیام در دقیقه).

### مینی‌اپ (صفحهٔ وب داخل چت)
در `buttons` به‌جای متن می‌توانی یک شیء بدهی: `{"text":"فروشگاه","web_app_url":"https://example.ir/app"}`. با لمس دکمه، صفحه داخل یک پنجرهٔ ایمن (iframe با sandbox) باز می‌شود. فقط آدرس‌های `https` با نام دامنه پذیرفته می‌شود (نه IP و نه localhost)، و سایت تو باید اجازهٔ نمایش در iframe را بدهد (هدر `X-Frame-Options` نباشد یا `frame-ancestors` دامنهٔ یونیک چت را شامل شود).

صفحهٔ تو پارامتر `initData` را در آدرس می‌گیرد؛ شامل `user_id`، `name`، `bot_id`، `auth_date` و `hash`. **حتماً در بک‌اند خودت امضا را بررسی کن** و هویت کاربر را فقط از همین بگیر، نه از چیزی که مرورگر ادعا می‌کند:
```python
import hmac, hashlib, time, urllib.parse
def verify(init_data, bot_token, max_age=3600):
    f = {k: v[0] for k, v in urllib.parse.parse_qs(init_data, keep_blank_values=True).items()}
    h = f.pop("hash", "")
    dcs = "\n".join(f"{k}={f[k]}" for k in sorted(f))
    key = hashlib.sha256(bot_token.encode()).hexdigest().encode()
    ok = hmac.compare_digest(h, hmac.new(key, dcs.encode(), hashlib.sha256).hexdigest())
    return ok and time.time() - int(f["auth_date"]) < max_age and f
```
توکن ربات را هرگز در فرانت‌اند یا خود صفحهٔ مینی‌اپ نگذار؛ فقط در بک‌اند.

## وب‌هوک (v73)
به‌جای پولینگ، پیام‌های تازه را سرور به آدرس تو POST می‌کند.
```
curl "https://دامنه-شما/unique-chat/bot.php?method=setWebhook" -H "X-Bot-Token: TOKEN" \
  --data-urlencode 'url=https://example.ir/hook' -d secret=یک-رمز-دلخواه
```
- `url` باید `https` با نام دامنه باشد و به آدرس خصوصی/داخلی نرسد. `secret` را ندهی، سرور می‌سازد و در پاسخ می‌دهد (یک‌بار نگه‌دارش).
- بدنه همان قالب `getUpdates` است (JSON). هدرها: `X-UniqueChat-Signature` (HMAC-SHA256 بدنه با secret، به‌صورت hex) و `X-UniqueChat-Bot-Id`. **امضا را حتماً بررسی کن.**
- پاسخ `2xx` یعنی دریافت شد. در غیر این صورت تا ۸ بار با فاصلهٔ ۳۰ ثانیه تا ۱ ساعت دوباره تلاش می‌شود. تلاش‌های دوباره به کرون (`cron.php`، هر دقیقه) نیاز دارند.
- تا وقتی وب‌هوک فعال است `getUpdates` خطای `webhook_active` (409) می‌دهد. `deleteWebhook` یا `setWebhook` با `url` خالی آن را حذف می‌کند. `getWebhookInfo` آدرس و تعداد صف را نشان می‌دهد.
- فقط پیام‌های کاربران ارسال می‌شود (متن، عکس، ویدیو، سند، صدا، استیکر). لمس دکمه هم همان پیام متنی است.

## نمونهٔ ربات اکو (پایتون)
```python
import time, requests
BASE = "https://example.ir/unique-chat/bot.php"
H = {"X-Bot-Token": "TOKEN"}
offset = 0
while True:
    r = requests.get(BASE, params={"method": "getUpdates", "offset": offset}, headers=H, timeout=30).json()
    for u in r.get("result", []):
        offset = u["update_id"]
        if u["text"]:
            requests.post(BASE, params={"method": "sendMessage"}, headers=H,
                          data={"chat_id": u["chat_id"], "text": "گفتی: " + u["text"]})
    time.sleep(2)
```

## محدودیت‌های فعلی
- callback جدا برای دکمه‌ها هنوز نیست.
- دکمه‌ها یا متن می‌فرستند یا مینی‌اپ باز می‌کنند (callback جدا هنوز نیست).
- حجم فایل‌ها تابع سقف `MAX_UPLOAD_BYTES` همان برنامه است.
