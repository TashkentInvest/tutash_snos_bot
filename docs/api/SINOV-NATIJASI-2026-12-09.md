# SNOS analitik API — production sinov natijasi

**Sana:** 09.12.2026, 10:57 (Toshkent)

**Muhit:** production — `https://thudud-snos.toshkentinvest.uz/api/v1/analytics`

**Sinovchi:** tizim IT mutaxassisi. So‘rovlar production serverning o‘zidan yuborildi.

> Bu hisobotda token yo‘q.

## 1. Token holati

| Tekshiruv | Natija |
|---|---|
| Avvalgi token | bekor qilingan; tizim jurnalida `api.client.revoked` yozuvi bor |
| Yangi token | `AI_ANALITIK` xizmat akkaunti uchun yaratilgan, vakolati `analytics:read`, holati faol |
| Bazada saqlanishi | faqat SHA-256 xeshi (64 belgi); tokenning o‘zi bazada yo‘q |
| Serverdagi joyi | himoyalangan fayl: egasi `root`, huquqi `600`, boshqa foydalanuvchilar o‘qiy olmaydi |
| Token qayerda yo‘q | hisobotlar, eksport fayllari, Google Drive, chat |

## 2. Endpointlar (yangi token bilan, 01.12–08.12.2026 oralig‘i)

| So‘rov | HTTP | Natija | Shaxsiy maydonlar | Vaqt |
|---|---|---|---|---|
| GET `/meta` | **200** | versiya 1.0 | 0 | 238 ms |
| GET `/staff` | **200** | 95 xodim | 0 | 136 ms |
| GET `/attendance` | **200** | 105 yozuv | 0 | 433 ms |
| GET `/checkins` | **200** | 882 yozuv | 0 | 748 ms |
| GET `/outside-attempts` | **200** | 61 yozuv | 0 | 151 ms |
| GET `/tasks` | **200** | 0 yozuv — oraliqda topshiriq yo‘q | 0 | 117 ms |
| GET `/summary?period=week` | **200** | 30 qator | 0 | 852 ms |
| GET `/summary?period=day&format=csv` | **200** | 106 qatorli CSV | 0 | 755 ms |

«Shaxsiy maydonlar» ustunida javobda quyidagilar necha marta uchragani ko‘rsatilgan: ism, telefon, Telegram id, koordinata (lat/lng), video yo‘li, sabab matni yoki token. Barcha so‘rovlarda bu son 0.

## 3. READ-ONLY va kirish nazorati

| So‘rov | Kutilgan | Natija |
|---|---|---|
| POST `/staff` | 405 | **405** ✓ |
| DELETE `/attendance` | 405 | **405** ✓ |
| `/staff` tokensiz | 401 | **401** ✓ |
| `/staff` noto‘g‘ri token bilan | 401 | **401** ✓ |
| Jurnal | barcha so‘rovlar yozilgan bo‘lishi kerak | sinov vaqtidagi 12 ta so‘rovning hammasi `api_request_logs` jadvalida ✓ |

## 4. Avtomatik eksport

- `analytics:export` buyrug‘i jadvalga qo‘yilgan: har kuni 07:00 da (Toshkent) ishlaydi va kechagi yakunlangan ish kunini eksport qiladi.
- 01.12–08.12.2026 oralig‘i bo‘yicha anonim JSON va CSV eksport tayyorlandi va alohida berildi.
- Google Drive’ga yuklash mexanizmi tayyor. U ishga tushishi uchun papka egasi OAuth ma’lumotlarini berishi kerak.

## Xulosa

Yangi token serverga o‘rnatilgan va API production’da ishlayapti:

- barcha 7 endpoint HTTP 200 qaytaradi;
- yozish so‘rovlari rad etiladi;
- tokensiz yoki noto‘g‘ri token bilan kirib bo‘lmaydi;
- javoblarda shaxsiy ma’lumot yo‘q;
- barcha murojaatlar jurnalga yoziladi.
