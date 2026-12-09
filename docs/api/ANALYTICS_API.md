# SNOS / THUDUD — AI analitik API (faqat o‘qish)

Texnik topshiriqqa javob: xodimlar davomati, soatlik nazorat, hudud, topshiriqlar va jamlanma statistikani tashqi
analitik tizimga **faqat o‘qish** huquqi bilan berish.

| | |
|---|---|
| **Tizim** | https://thudud-snos.toshkentinvest.uz |
| **API manzili** | `https://thudud-snos.toshkentinvest.uz/api/v1/analytics` |
| **Versiya** | 1.0 |
| **Format** | JSON (UTF-8); har bir manzil `?format=csv` bilan CSV ham beradi (Excel ochadi) |
| **Vaqt zonasi** | Asia/Tashkent (+05:00), vaqtlar ISO 8601 |

## 1. Kirish huquqi

- Kirish **xizmat akkaunti** orqali: `AI_ANALITIK`. U administrator akkaunti emas va admin panelga kira olmaydi.
- Akkauntni administrator yaratadi: **Admin panel → Sozlamalar → API kirish → «Yangi akkaunt»**.
- Token yaratilganda **faqat bir marta** ko‘rsatiladi. Bazada uning faqat SHA-256 xeshi saqlanadi.
- Token **bekor qilinadi** («Bekor qilish») va **yangilanadi** («Yangi token»). Har ikki holatda ham eski token darhol ishlamay qoladi.
- Ixtiyoriy cheklovlar:
  - ruxsat etilgan **IP manzillar** ro‘yxati;
  - **amal qilish muddati**.
- Tezlik cheklovi: bitta akkaunt uchun daqiqasiga 60 ta so‘rov.

## 2. Avtorizatsiya

```
Authorization: Bearer <token>
```

Token `thd_` bilan boshlanadi va **xavfsiz kanal orqali alohida** beriladi. Uni URL ichida yuborish mumkin emas.

| Holat | Kod | Javob (`error`) |
|---|---|---|
| Token yo‘q yoki noto‘g‘ri | 401 | `unauthorized` |
| Token bekor qilingan yoki muddati tugagan | 401 | `token_revoked` |
| IP ruxsat etilmagan | 403 | `ip_not_allowed` |
| GET dan boshqa usul (POST/PUT/PATCH/DELETE) | 405 | `read_only` |
| Parametr noto‘g‘ri | 422 | `invalid_parameters` |
| Juda ko‘p so‘rov | 429 | — |

## 3. Manzillar

Barcha manzillar faqat `GET`:

| Manzil | Nima beradi |
|---|---|
| `/meta` | Maydonlar lug‘ati, holatlar, hisob-kitob qoidalari, ish vaqti oynalari |
| `/districts` | Tumanlar (id, nomi) — filtr uchun |
| `/staff` | Xodimlar ma’lumotnomasi (anonim): lavozimi, tumanlari, qaysi nazoratda |
| `/attendance` | Ertalabki davomat (08:00–09:00): xodim × kun |
| `/checkins` | Soatlik nazorat (10:00–18:00): xodim × kun × soat |
| `/outside-attempts` | Hududdan tashqarida yuborilib, rad etilgan joylashuvlar (koordinatasiz) |
| `/tasks` | Topshiriqlar (moderator izohi bo‘yicha) va ijro holati |
| `/summary` | Jamlanma: xodim × davr (kun, hafta yoki oy) |

### Filtrlar

Filtrlar `/staff`, `/attendance`, `/checkins`, `/outside-attempts`, `/tasks` va `/summary` uchun ishlaydi.

| Parametr | Misol | Izoh |
|---|---|---|
| `from`, `to` | `2026-12-01`, `2026-12-31` | Sana oralig‘i (Y-m-d). Standart — oxirgi 7 kun. Bir so‘rovda ko‘pi bilan 366 kun. Tarixiy ma’lumotlar ham olinadi. |
| `district` | `3` | Tuman id (`/districts` dan) |
| `staff` | `X-001,X-007` | Anonim identifikator(lar) |
| `period` | `day` · `week` · `month` | Faqat `/summary` uchun |
| `format` | `json` · `csv` | Standart — `json` |

```bash
curl -H "Authorization: Bearer $TOKEN" \
  "https://thudud-snos.toshkentinvest.uz/api/v1/analytics/summary?from=2026-12-01&to=2026-12-31&period=week"

curl -H "Authorization: Bearer $TOKEN" -o davomat.csv \
  "https://thudud-snos.toshkentinvest.uz/api/v1/analytics/attendance?from=2026-12-01&to=2026-12-31&format=csv"
```

Javob tuzilmasi: `{"data": [...], "meta": {"resource", "count", "from", "to", "timezone", "generated_at", ...}}`.

## 4. Ma’lumot maydonlari

### `/staff`

| Maydon | Tur | Izoh |
|---|---|---|
| `staff` | string | Doimiy anonim identifikator (`X-001`). O‘zgarmaydi, xodim arxivga tushsa ham saqlanadi. |
| `role`, `role_label` | string | Lavozimi: `employee` — tuman xodimi (inspektor), `contract` — shartnoma xodimi, `cadastre` — kadastr xodimi |
| `districts` | string[] | Biriktirilgan tuman(lar). Hamma tumanga biriktirilgan bo‘lsa — `["Barcha tumanlar"]`. |
| `all_districts` | bool | Barcha tumanlar xodimi |
| `morning_attendance` | bool | Ertalabki davomatda qatnashadimi |
| `hourly_checkin` | bool | Soatlik nazoratda qatnashadimi |
| `active` | bool | Faol (bloklanmagan, arxivda emas) |

### `/attendance` — ertalabki davomat

| Maydon | Izoh |
|---|---|
| `date`, `staff`, `role`, `districts` | Ish sanasi va xodim |
| `status` | `present` — keldi (joylashuv va jonli video bilan).<br>`absent_with_reason` — kelmasligini sababi bilan bildirdi.<br>`no_answer` — muddatgacha javob bermadi.<br>`pending` — muddat hali tugamagan. |
| `counted` | `true` — muddat o‘tgan, statistikaga kiradi |
| `requested_at`, `deadline`, `responded_at` | So‘rov yuborilgan vaqt, javob muddati, javob vaqti |
| `response_minutes` | So‘rovdan javobgacha necha daqiqa o‘tgani |
| `late` | Javob umumiy muddatdan (09:00) keyin kelgan. Bu faqat administrator so‘rovni qayta ochgan holatda bo‘ladi. |
| `in_area` | `true` — joylashuv biriktirilgan tuman hududidan qabul qilingan.<br>`null` — tekshirilmaydi yoki javob yo‘q. |
| `outside_attempts` | Shu kuni hudud tashqarisidan yuborilib, rad etilgan urinishlar soni |
| `far_from_objects` | Tuman ichida, lekin nazoratdagi obyektlardan uzoqda |
| `low_gps_accuracy` | GPS aniqligi past |
| `reason_given` / `reason_confirmed` | Sabab bildirilgan. Sabab matni berilmaydi. Tizimda sababni tasdiqlash bosqichi yo‘q, shuning uchun `reason_confirmed` doim `null`. |

### `/checkins` — soatlik nazorat

`date`, `slot` (`10:00` … `18:00`), `staff`, `role`, `districts`, `status` (`answered` / `no_answer` / `pending`),
`counted`, `requested_at`, `deadline`, `responded_at`, `response_minutes`, `in_area`, `far_from_objects`, `low_gps_accuracy`.

### `/outside-attempts`

`date`, `time`, `staff`, `districts`, `source` (`attendance` · `checkin` · `inspection`),
`distance_band` (tuman chegarasigacha masofa: `<1 km`, `1–5 km`, `>5 km`). Aniq koordinatalar berilmaydi.

### `/tasks` — topshiriqlar

`task_id`, `staff`, `district`, `assigned_at`, `deadline` (doim `null` — tizimda muddat belgilanmaydi),
`status` (`open` · `done_awaiting_check` · `closed`), `acknowledged_at`, `done_at`.

### `/summary` — jamlanma (xodim × davr)

| Maydon | Izoh |
|---|---|
| `period_start`, `period_end` | Davr chegaralari. Hafta dushanbadan boshlanadi. |
| `morning.due` / `present` / `absent_with_reason` / `no_answer` / `late` | Ertalabki davomat: hisobga olingan so‘rovlar va ularning natijasi |
| `hourly.due` / `answered` / `no_answer` | Soatlik nazorat natijasi |
| `outside_attempts` | Hudud tashqarisidan urinishlar soni |
| `inspections_submitted` | Yuborilgan tekshiruvlar (bajarilgan ish) |
| `days_with_requests` | So‘rov bo‘lgan kunlar soni |
| `period_complete` | Davr to‘liq tugaganmi (yakuniy statistika uchun) |
| `morning_answer_rate`, `hourly_answer_rate` | Javob ulushi, %. Bu KPI ball emas. |

## 5. Hisob-kitob qoidalari

1. Faqat **muddati o‘tgan** so‘rovlar hisobga olinadi (`counted: true`). Muddatga 3 daqiqalik video zaxirasi ham qo‘shiladi.
2. **Yakuniy kunlik statistika** faqat tugallangan kunlar bo‘yicha olinadi: `period_complete: true` bo‘lgan qatorlar.
3. **Javobsiz so‘rov «ishlamagan» deb baholanmaydi.** U alohida `no_answer` sifatida beriladi.
4. **Takroriy hisob yo‘q.** Ertalabki so‘rov xodim va sana bo‘yicha, soatlik so‘rov xodim, sana va soat bo‘yicha bazada noyob.
5. Anonim identifikatorlar **o‘zgarmaydi**.
6. **KPI ball API’da hisoblanmaydi.** U rahbariyat tasdig‘idan keyin belgilanadi.

**Tizimda mavjud bo‘lmagan ma’lumotlar:**
- ishga kelib-ketish vaqti — o‘rniga ertalabki javob va soatlik qaydlar vaqti beriladi;
- topshiriq muddatlari;
- sababli kelmaslikni tasdiqlash bosqichi.

## 6. Axborot xavfsizligi

- **Faqat o‘qish.**
  - Marshrutlar faqat GET usulini qabul qiladi, qolgan usullar 405 bilan rad etiladi.
  - Kod ma’lumotni o‘zgartirmaydi, o‘chirmaydi va tasdiqlamaydi.
  - API faqat murojaatlar jurnaliga yozadi.
  - Bu avtomatik testlar bilan tekshiriladi (7-bo‘lim).
- **API berMAYDIGAN ma’lumotlar:**
  - ism-familiya, telefon, Telegram id va username;
  - foto va video, ularning fayl yo‘llari;
  - aniq GPS koordinatalari;
  - xodim yozgan sabab matni.
  - Testlar javobda bular yo‘qligini tekshiradi.
- Administrator akkauntidan foydalanilmaydi: tashqi tizimga alohida, cheklangan xizmat akkaunti beriladi.
- **Token** cheklangan vakolatli (faqat `analytics:read`), bekor qilinadi va yangilanadi, muddat va IP cheklovi qo‘yish mumkin. Bazada faqat xeshi saqlanadi.
- **Jurnal.** Har bir murojaat — rad etilgani ham — `api_request_logs` jadvaliga yoziladi:
  - akkaunt, vaqt, manzil va parametrlar;
  - natija kodi, qaytgan qatorlar soni, davomiyligi, IP.
  - Jurnalni administrator ko‘radi: API kirish → «Jurnal».
- **Ma’lumot ommaga ochiq emas:**
  - API faqat token bilan ishlaydi;
  - javoblar `Cache-Control: no-store, private` sarlavhasi bilan qaytadi, keshlanmaydi;
  - aloqa faqat HTTPS orqali.

## 7. READ-ONLY tasdig‘i va sinov natijasi

Avtomatik testlar (`tests/Feature/AnalyticsApiTest.php`) quyidagilarni tekshiradi:

| Tekshiruv | Natija |
|---|---|
| Tokensiz yoki noto‘g‘ri token bilan so‘rov | 401 ✓ |
| POST va DELETE so‘rovlari | 405 `read_only` ✓ |
| Ruxsat etilmagan IP | 403 ✓ |
| Yangi token berilgach eskisi | 401 ✓ |
| Bekor qilingan token | 401 ✓ |
| Har bir murojaat jurnalga yozildi, shu jumladan rad etilganlari | ✓ |
| API ma’lumotlar bazasida hech narsani o‘zgartirmadi | ✓ |
| Javobda ism, telefon, Telegram id, koordinatalar, sabab matni va video yo‘li yo‘q | ✓ |
| Muddati o‘tmagan so‘rov `pending`, statistikaga kirmaydi | ✓ |
| Javobsiz so‘rov `no_answer` sifatida alohida beriladi | ✓ |
| Hafta bo‘yicha jamlanma | ✓ |
| CSV eksport | ✓ |
| Filtrlar (sana, tuman, xodim) va noto‘g‘ri parametr uchun 422 | ✓ |
| Yangi xodim keyingi anonim kodni oladi, eskilari o‘zgarmaydi | ✓ |

Natija: tizimning barcha 163 ta avtomatik testi o‘tdi (shundan API testlari — 4 ta, 61 ta tekshiruv).

**Production sinovi:** administrator `AI_ANALITIK` akkauntini yaratgach, quyidagi so‘rov 200 javob qaytarishi kerak:

```bash
curl -s -H "Authorization: Bearer $TOKEN" https://thudud-snos.toshkentinvest.uz/api/v1/analytics/meta
```

## 8. JSON namunalari (shaxsiy ma’lumotlarsiz)

Namunalar sinov ma’lumotlaridan olingan, papka: `docs/api/samples/`.

| Fayl | Manzil |
|---|---|
| `staff.json` | `/staff` |
| `attendance.json` | `/attendance` |
| `checkins.json` | `/checkins` |
| `outside-attempts.json` | `/outside-attempts` |
| `tasks.json` | `/tasks` |
| `summary-week.json` | `/summary?period=week` |
| `meta.json` | `/meta` |

## 9. Kunlik avtomatik eksport (07:00)

Har kuni Toshkent vaqti bilan **07:00** da serverda `analytics:export` buyrug‘i ishga tushadi va **kechagi yakunlangan ish kuni** bo‘yicha eksport tayyorlaydi:

- Ish kunlari — dushanba–shanba. Dam olish kuni o‘tkazib yuboriladi.
- Fayllar JSON va CSV formatida: `staff`, `attendance`, `checkins`, `outside-attempts`, `tasks`, `summary-day` hamda `README.txt`.
- Joyi: serverda `storage/app/analytics-exports/<sana>/`. Fayllar 180 kun saqlanadi.
- Ma’lumotlar anonim. Fayllarda token yo‘q, chunki eksport ma’lumotni bazadan to‘g‘ridan-to‘g‘ri oladi va tokenni ishlatmaydi.
- Oraliq bo‘yicha qo‘lda eksport ham qilish mumkin. Bunda har kun alohida papkaga yoziladi, qo‘shimcha ravishda oraliq jamlanmasi (haftalik ham) chiqadi:
  `php artisan analytics:export --from=2026-12-01 --to=2026-12-08`

## 10. Maxfiy Google Drive papkasiga yuklash

Eksport papka **egasining Google akkaunti nomidan** yuklanadi (OAuth refresh token). Shu sababli fayllar egasiniki bo‘ladi va faqat u ko‘radi. Papka hech kimga ulashilmaydi.

Sozlash (bir marta):

1. Google Drive’da papka yarating (masalan «SNOS analitik — maxfiy»). Uni hech kimga ulashmang. Manzil satridagi papka id sini oling.
2. Google Cloud Console’da OAuth Client yarating (Desktop app). `https://www.googleapis.com/auth/drive` huquqi bilan egasining akkauntidan refresh token oling.
3. Serverdagi `.env` fayliga to‘rtta qiymatni yozing:
   `GOOGLE_DRIVE_CLIENT_ID`, `GOOGLE_DRIVE_CLIENT_SECRET`, `GOOGLE_DRIVE_REFRESH_TOKEN`, `GOOGLE_DRIVE_FOLDER_ID`.
   Bu qiymatlar faqat serverda turadi: hisobot va chatlarga yozilmaydi.
4. Shundan so‘ng 07:00 dagi eksport papka ichida har sana uchun alohida papka ochadi va fayllarni o‘sha yerga yuklaydi.

Sozlanmagan bo‘lsa, eksport faqat serverda saqlanadi. Har bir eksport tizim jurnaliga yoziladi (`analytics.export`).
