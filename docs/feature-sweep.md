# Feature sweep — har feature browser mein, aik aik kar ke

Tareekh: 2026-12-24 · Local demo dukaan (`demo-retail`), **Unlimited** plan par — taake har feature khula ho.
Tareeqa: har feature ki screen khol kar dekhi, phir asli kaam (sale, return, payment…) browser se chala kar.

Har masle ke saath: **kya hua · kahan · kyun · kaise theek ho sakta hai · kitna zaroori**.

---

## 🔴 Sab se ahem — plan woh cheez bech raha hai jo bani hi nahi

### 1. Stock take — Professional plan par bik raha hai, screen maujood hi nahi

> ✅ **Theek ho gaya.** Inventory → "Stock count": branch aur category chun kar shelf par jo gina wo likhein. Har farq stock ledger mein `stock_take` movement ban jata hai, kuch overwrite nahi hota. Khaali line chhod di jati hai, zero nahi samjhi jati. Ginti ko us number se milaya jata hai jo sheet **kholte waqt** tha, is liye ginti ke dauran hui sale "ghaib maal" nahi banti. Tests: `tests/Feature/Inventory/StockCountTest.php`.

| | |
|---|---|
| **Kya hua** | `inventory.stock_take` Professional (Rs 5,000) mein "shamil" hai. Koi screen, koi route, koi service nahi. |
| **Kahan** | `app/Support/PermissionRegistry.php` — permission `inventory.stock_count` ("Run a stock take") |
| **Kyun** | Feature sirf aik **permission ke anchor** mein likha hai. Aur wo permission khud **koi code check nahi karta** — na route, na controller. Yani wo aik khali takhti hai. |
| **Jo mera test na pakad saka** | `PlanCatalogueTest` ka scan har us feature ko "bana hua" maanta hai jis ka naam kahin likha ho — permission ka anchor bhi. Magar jo permission koi check hi nahi karta, wo kuch gate nahi karta. **Ye meri pichli ghalti hai.** |
| **Theek kaise** | (a) Foran: plans se nikal dein, ya (b) banayein: "aaj ginti ki" screen → har product ki asli tadaad → farq ka adjustment movement wajah ke saath. Excel se bhi ho sakta hai (pichle hafte ka import ka kaam isi par bana sakta hai). |
| **Zaroorat** | 🔴 **Foran** — live pricing page par dukaan is ke paise de rahi hai |

### 2. Activity log — Professional plan par bik raha hai, dukaan ke liye koi screen nahi

> ✅ **Theek ho gaya.** Sidebar mein "Activity log": kaun, kya, kab — dukaan ke waqt mein. Insaan, kaam ki qism, tareekh aur search se filter hota hai. Product edit ab **purani → nayi** value likhta hai (pehle sirf SKU likhta tha): *"Selling Price: ~~70.00~~ → 75"*. Jis role ko cost dekhne ki ijazat nahi, use log mein bhi cost ki raqam nahi dikhti. Doosri dukaan ya operator ki entries kabhi nahi dikhtin. Tests: `tests/Feature/Team/ActivityLogTest.php`.

| | |
|---|---|
| **Kya hua** | `team.activity_log` Professional mein "shamil". Tenant app mein koi activity log screen nahi. |
| **Kahan** | Permission `audit.view` ("View activity log") — koi code check nahi karta |
| **Kyun** | Wohi masla jo #1 ka. `audit_logs` table aur `AuditService` maujood hain — har cheez darj ho rahi hai — magar dukaan ke owner ke liye **parhne ki jagah nahi**. |
| **Theek kaise** | Data pehle se jama ho raha hai, sirf screen chahiye: `/app/activity` — kis ne, kya, kab, filter ke saath. Ye #1 se kaafi chhota kaam hai. |
| **Zaroorat** | 🔴 **Foran** |

### 3. Cash register — till khulta hai, band nahi hota

> ✅ **Theek ho gaya.** POS par ab "Paid in / out", "Close till" aur "History". Band karte waqt saaf alfaaz mein: *"Expected Rs 1,850, counted Rs 1,800 — Rs 50.00 short."* Cashier till khol sakta hai, band nahi (wohi jo role mein pehle se likha tha, ab check bhi hota hai). Till history mein har din ka hisaab mehfooz. Browser mein poora din chala kar dekha. Tests: `tests/Feature/Sales/TillCloseTest.php`.

| | |
|---|---|
| **Kya hua** | POS se till **khol** sakte hain (opening float). **Band karne** ka koi button nahi, **cash in/out** ka koi button nahi. |
| **Kahan** | `app/Services/CashSessionService.php` — `close()` aur `recordMovement()` likhe hue hain; `routes/web.php` mein sirf `pos/session` (open) |
| **Kyun** | Service aadhi tayyar hai, magar UI aur route sirf "kholne" tak bane. |
| **Asar** | Din ke aakhir ka hisaab — *drawer mein kitna hona chahiye tha, kitna nikla, kitna kam/zyada* — **jo cash register ka asal maqsad hai, wohi pahunch se bahar.** Aur do permissions (`pos.open_register`, `pos.close_register`) bhi koi check nahi karta. |
| **Theek kaise** | Route + screen: "Till band karein" → ginti ki raqam → `close()` → over/short dikhaye. Aur "Cash nikala / dala" ka chhota form. Service pehle se bana hai, sirf darwaza chahiye. |
| **Zaroorat** | 🔴 **Foran** — Starter (Rs 3,000) par bik raha hai |

### 4. Integrity check customer/supplier ke ghalat balance ko pakad hi nahi sakta

> ✅ **Theek ho gaya** (commit `f2af61f`). Check ab entries ka jama karta hai. Naya test bigaar **pehle** karta hai phir nayi sale — purane code par chala kar dekha: fail; naye par: pass.

| | |
|---|---|
| **Kya hua** | Ayesha Traders ka cache **2,640**, ledger ka asli hisaab **9,500**. `pos:check-integrity` ne kaha: *"Everything reconciles."* |
| **Kahan** | `app/Console/Commands/CheckIntegrity.php:130` |
| **Kyun** | Check cache ko **aakhri row ke `balance_after`** se milata hai. Magar `balance_after` post hote waqt **cache se hi** nikalta hai. Yani ye **daira** hai — cache ghalat ho jaye to agli posting ghalat `balance_after` likhti hai, aur dono aapas mein "mel" kha jate hain. Stock wala check (line 109) asli movements ka **jama** karta hai — wo sahi hai. Customer/supplier wala nahi. |
| **Ye kaise saamne aaya** | ⚠️ **Data maine khud bigaada tha** — subah WhatsApp reminder test karne ke liye tinker se seedha `balance = 2400` likh diya, ledger ko bypass kar ke. Phir udhaar sale ne us ghalat number par 240 jor diye. Ye app ka bug nahi tha — magar is ne app ka asli bug dikha diya: aisi bigaar **pakdi hi nahi jaati.** |
| **Theek kaise** | Aik line: line 130 par `balance_after` ki jagah `SUM(debit) − SUM(credit)` — bilkul wohi jo `PartyLedgerService::recalculate()` pehle se karta hai. Plus aik test jo cache ko jaan-bujh kar bigaad kar dekhe ke check pakadta hai. |
| **Asar** | Ye raat ka safety net hai jo paise ke hisaab ki hifazat karta hai. Abhi wo stock ki bigaar pakadta hai, **udhaar ki nahi**. |
| **Data** | Demo record `recalculate()` se theek kar diya: 2,640 → 9,500. |
| **Zaroorat** | 🔴 **Foran** — paise ka safety net |

### 4b. Purani rows ka `balance_after` repair ke baad bhi ghalat rehta hai

> ✅ **Theek ho gaya** — #4 ke saath. `recalculate()` ab har row ka running balance tarteeb se dobara likhta hai.

| | |
|---|---|
| **Kya hua** | `recalculate()` sirf cache theek karta hai. Jo rows bigaar ke baad post huin (jaise `INV-202612-00008`, `balance_after = 2,640`), un ka chalta hua balance ghalat hi rehta hai. |
| **Asar** | Customer statement mein running balance aik jagah **achanak uchhalta** nazar aayega. Kul raqam sahi, beech ka safar ghalat. |
| **Theek kaise** | `recalculate()` ko har row ka `balance_after` bhi tarteeb se dobara likhna chahiye — jaise stock ka recalculate karta hai. |
| **Zaroorat** | 🟡 Jald — #4 ke saath hi |

---

## 🟡 Kaam chalta hai, magar dukaandar ko uljhata hai

### 5. POS ke cards sale ke baad apni "left" ginti update nahi karte

> ✅ **Theek ho gaya.** Sale (online ya offline) ke baad favourites, recent aur search, teeno fehriston ke cards ki ginti ghat jati hai.

| | |
|---|---|
| **Kya hua** | Cola 500ml "121 left". 2 bechi. Card ab bhi "121 left". Database mein **119** (sahi) — sirf screen purani. Reload par 119. |
| **Kahan** | `resources/views/app/pos/index.blade.php` — favourites/recent grid sale ke baad dobara nahi aata |
| **Asar** | Cashier ko purana stock dikhta hai. Jab koi cheez khatam ke qareeb ho, wo aisi cheez bechne ki koshish karega jo hai hi nahi — server mana karega, magar uljhan ho gi. |
| **Theek kaise** | `newSale()` mein grid dobara mangwayein, ya complete hone par bechi hui lines ki ginti cart se ghata dein. |
| **Zaroorat** | 🟡 Jald |

### 6. Customer dropdown mein do "Walk-in"

> ✅ **Theek ho gaya.** DemoSeeder ab "Walk-in Customer" ka record nahi banata. (Pehle se bane local demo record ko haath nahi lagaya.)

| | |
|---|---|
| **Kya hua** | POS dropdown: `Walk-in customer` (built-in, khali value) **aur** `Walk-in Customer · —` (asli customer record, id 2). |
| **Asar** | Cashier dono mein se koi bhi chun leta hai. Doosra wala asli customer hai, to us par sales "kisi customer ke naam" darj hoti hain — reports mein aik nakli customer sab se bara kharidar ban jata hai. |
| **Jaancha** | Ye record **sirf `DemoSeeder.php:191`** banata hai — provisioner nahi. Yani **asli dukaanon mein ye masla nahi**. |
| **Theek kaise** | Demo seeder se `Walk-in Customer` record hata dein — built-in walk-in pehle se maujood hai. |
| **Zaroorat** | ⚪ Chhota — sirf demo data |

### 7. Payment methods mein Easypaisa nahi, aur "Jazzcash" ki spelling

> ✅ **Theek ho gaya.** Default fehrist mein JazzCash aur Easypaisa shamil. Naam brand ki spelling mein (`App\Support\PaymentMethods::label`). Har dukaan Settings → Payment se apni fehrist badal sakti hai.

| | |
|---|---|
| **Kya hua** | Methods: Cash, Card, Jazzcash, Credit. |
| **Asar** | Pakistan mein Easypaisa utna hi aam hai jitna JazzCash. Aur brand ka asli naam `JazzCash` hai. |
| **Theek kaise** | Settings ki `pos.payment_methods` default mein `easypaisa => Easypaisa` aur `jazzcash => JazzCash`. |
| **Zaroorat** | ⚪ Chhota |

### 9. Floating assistant ka button forms ke main button par chadh jata hai

> ✅ **Theek ho gaya.** Har page ke neeche jagah chhodi gayi taake aakhri button us ke neeche na aaye. POS par ye button nahi dikhta, kyunki wahan Pay ka button bilkul usi jagah hota hai.

| | |
|---|---|
| **Kya hua** | Return form par neeche daayen gol chat button **"Record return" ke upar** aa gaya. |
| **Kahan** | `resources/views/components/shop-assistant.blade.php` — `fixed bottom-5 right-5 z-50` |
| **Kyun** | Button har page par usi kone mein rehta hai — aur zyadatar forms ka "Save / Record / Create" button bhi wahin hota hai. **Ye aaj mera hi banaya hua masla hai.** |
| **Asar** | Owner "Record return" dabana chahe aur chat khul jaye. Paise wale form par ye uljhan khatarnak hai. |
| **Theek kaise** | (a) Forms wale pages par button chhupa dein, ya (b) button ko thora upar rakhein (`bottom-24`), ya (c) page ke neeche itni jagah chhorein ke kuch na dhake. (a) sab se saaf hai. |
| **Zaroorat** | 🟡 Jald |

### 10. Har PDF ~880 KB — chand lines ki report ke liye bhi

> ✅ **Theek ho gaya.** Font subsetting on: PDF mein sirf wohi harf jate hain jo report mein hain. Test 200 KB ki had rakhta hai.

| | |
|---|---|
| **Kya hua** | Sales summary PDF: 881 KB. Profit summary: 880 KB. Chhoti si report, bhari file. |
| **Kahan** | `config/dompdf.php` publish nahi hua — dompdf ki default chalti hai |
| **Kyun** | Default mein **font subsetting band** hai, to har PDF mein **poora DejaVu Sans font** (~750 KB) ghus jata hai — chahe us ke do hi harf istemal hon. |
| **Asar** | Dukaandar report WhatsApp par bheje to der lagti hai, aur kamzor net par atak jati hai. |
| **Theek kaise** | Aik setting: `enable_font_subsetting => true`. File shayad 30–40 KB reh jaye. |
| **Zaroorat** | ⚪ Chhota, magar asaan aur nazar aane wala faida |

### 7b. Payment methods do jagah do alag fehristen

> ✅ **Theek ho gaya.** Customer, supplier aur purchase ki payment ab dukaan ki fehrist parhti hai, operator ki billing fehrist nahi. Operator apni billing ke tareeqe badle to dukaan ke forms nahi toot-te. Tests: `tests/Feature/Sales/PaymentMethodsTest.php`.

| | |
|---|---|
| **Kya hua** | **Purchase** par methods: Bank Transfer, Card, Cash, Jazzcash, **Easypaisa**, Other. **POS sale** par: Cash, Card, Jazzcash, Credit — **Easypaisa nahi**. |
| **Asar** | Dukaan supplier ko Easypaisa se paise de sakti hai magar graahak se Easypaisa mein le nahi sakti. Reports mein "payment method" ka hisaab bhi do alag zubanon mein. |
| **Theek kaise** | Aik hi fehrist dono jagah — #7 ke saath hi. |
| **Zaroorat** | 🟡 Jald — #7 ka hissa |

### 8. POS card par qeemat do lines mein toot jati hai

> ✅ **Theek ho gaya.** Qeemat ab kabhi nahi toot-ti. Card tang ho to "N left" neeche chala jata hai.

| | |
|---|---|
| **Kya hua** | Fresh Milk 1L: "Rs" aik line, "240.00" doosri — jab saath mein "63 left" ho. |
| **Theek kaise** | Qeemat par `whitespace-nowrap`. |
| **Zaroorat** | ⚪ Chhota |

---

## ✅ Jo chala aur sahi chala

| Flow | Natija |
|---|---|
| Cash sale (2 × Cola, Rs 200 diye) | `INV-202612-00007`, Rs 140, change **Rs 60** ✓ · stock 121 → 119 ✓ · movement `sale −2` ✓ |
| Udhaar sale (Ayesha, Fresh Milk) | `INV-202612-00008`, Rs 240 ✓ · ledger debit 240 ✓ |
| Sale return (1 Cola wapas) | `RET-000003`, Rs 70 cash wapas ✓ · stock 119 → 120 ✓ · movement `sale_return +1` ✓ · profit reversal −25.74 dikhaya ✓ |
| Purchase — draft → send → **aadha** receive | `PO-000003`: 20 mangwaye, 15 aaye · bil **Rs 4,125** (sirf jo aaya) ✓ · 5 baqi dikhe ✓ · stock 22 → 37 ✓ · supplier cache = ledger ✓ |
| Report export — 7 combinations | PDF asli `%PDF` ✓ · Excel asli zip ✓ · CSV UTF-8 BOM ke saath ✓ (size ka masla #10 mein) |
| Floating assistant | Owner ko dikhta, employee ko 403 ✓ |
| Offline sale | `OFF-MAINC1-1` queue mein, sync par alag jawab ✓ |
| Excel import (aap ki file) | 50 products, units khud bani, stock 22 ✓ |

---

## 🔴 Kaam karte hue mile — pehle wali fehrist mein nahi thay

### 11. Saare waqt UTC mein chhap rahe thay — 5 ghante peeche

> ✅ **Theek ho gaya.**

| | |
|---|---|
| **Kya hua** | Till khola 08:28 par, screen ne kaha *"Till open since 03:28"*. |
| **Kahan** | 6 views mein 17 jagah — sales book, sale ki detail, billing, stock ledger, transfers, POS |
| **Kyun** | `->format('H:i')` seedha UTC chhapta hai. App mein `Format::date/time/dateTime` pehle se maujood tha jo dukaan ke timezone mein badalta hai — in jagahon par istemal nahi hua tha. |
| **Asar** | Raat 2:30 ki sale (Karachi) sales book mein **pichhle din** ki dikhti thi. |
| **Test** | Aadhi raat wali sale sahi din par dikhe; aur aik "sweep" test jo kisi bhi view mein `_at->format(` milne par fail ho — purane view par chala kar dekha: fail. |

### 12. Chaar tareekhein har update par khud ko mita deti thin

> ✅ **Theek ho gaya** — aur bigra hua data wapas asli tareekhon par.

| | |
|---|---|
| **Kya hua** | Till history ne dikhaya: khula **13:31**, band **08:31** — khulna band hone ke 5 ghante **baad**. |
| **Kyun** | MySQL/MariaDB (jab `explicit_defaults_for_timestamp` OFF ho) table ke pehle NOT NULL `timestamp` ko **khud** `ON UPDATE CURRENT_TIMESTAMP` de deta hai. Migration mein likha nahi, nazar nahi aata. Har update par column database ki apni ghari (local, UTC nahi) se likh diya jata. |
| **Kahan** | `cash_sessions.opened_at` (har cash sale session update karti hai — yani **hamesha** bigra), `subscriptions.starts_at` (har status/plan badalne par), `sale_payments.received_at` (sirf insert hoti hai, abhi nuqsan nahi — magar jaal bichha tha), `announcement_dismissals.dismissed_at` |
| **Theek kaise** | Migration `2026_12_24_100001`: pehle dekhti hai column mein ye clause hai bhi ya nahi; ho to explicit default de kar hata deti hai. **Sirf usi server par** data repair: till ka asli waqt `created_at` se; subscription ki asli shuru tareekh audit log se (assigned → likhi hui tareekh, renewed → pichhli `ends_at`, baqi → banne ka waqt). Jis server par ye bug tha hi nahi, wahan data ko haath nahi lagta. |
| **Local par natija** | Till 08:28 wapas; demo subscription `2026-12-24` → asli `2026-09-01`. |
| **Test** | Poore schema mein koi column `ON UPDATE` na rakhe (migration ke baghair chala kar dekha: chaaron pakde gaye); aur din bhar ki sales ke baad bhi till ka khulne ka waqt na badle. |
| **Live** | Deploy ke waqt dekhna hai ke live server par ye clause hai ya nahi. |

### 13. Offline ki chetavni kabhi dikhti hi nahi thi

> ✅ **Theek ho gaya.**

| | |
|---|---|
| **Kya hua** | POS kholte hi console mein do errors: `queued is not defined`, `offline is not defined`. |
| **Kyun** | Offline mode ke dono banners (*"N sale(s) are still only on this computer"* aur *"No connection"*) POS ke Alpine component ke **bahar** rakhe gaye thay, jahan ye variables hain hi nahi. |
| **Asar** | Jo wahid chetavni batati hai ke paise abhi server tak nahi pahunche, wo **kabhi nahi dikhti thi.** Dukaandar browser saaf kar deta to woh sales ghayab ho jatin, aur use pata bhi na chalta. Offline sales khud sahi jama aur sync hoti thin, sirf chetavni gum thi. |
| **Theek kaise** | Dono banners component ke andar, poori chaurai mein. Test purane view par chala kar dekha: fail. |
| **Live** | Commit `7449fca` se live par bhi yahi tha. Deploy ke baad theek ho jayega. |

---

## Khulasa — kya pehle theek karna chahiye

| # | Masla | Zaroorat | Kaam |
|---|---|---|---|
| 1 | ~~Stock take bik raha hai, bana nahi~~ | ✅ | Count sheet → ledger |
| 2 | ~~Activity log bik raha hai, screen nahi~~ | ✅ | Screen + before → after |
| 3 | ~~Till khulta hai, band nahi hota~~ | ✅ | Close, paid in/out, history |
| 4 | ~~Integrity check udhaar ki bigaar nahi pakadta~~ | ✅ | Entries ka jama |
| 4b | ~~Repair ke baad purana running balance ghalat~~ | ✅ | Har row dobara |
| 11 | ~~Waqt UTC mein (5 ghante peeche)~~ | ✅ | 17 jagah `Format::` |
| 12 | ~~Tareekhein update par khud mit jati thin~~ | ✅ | Migration + data wapas |
| 13 | ~~Offline ki chetavni kabhi nahi dikhti thi~~ | ✅ | Banners component ke andar |
| 5 | ~~POS cards ki "left" ginti purani rehti hai~~ | ✅ | Sale ke baad ghat-ti hai |
| 9 | ~~Chat button forms ke button par chadhta hai~~ | ✅ | Jagah + POS se hataya |
| 7 / 7b | ~~Easypaisa nahi, do alag fehristen~~ | ✅ | Aik fehrist, sahi naam |
| 6 | ~~Do "Walk-in"~~ | ✅ | Demo seeder |
| 8 | ~~Qeemat do lines mein~~ | ✅ | `nowrap` |
| 10 | ~~PDF 880 KB~~ | ✅ | Font subsetting |

> ✅ **Test ka chhed band:** `PlanCatalogueTest` ab permission par likhe feature ke naam ko tabhi "gated" maanta hai jab wo permission waqai kahin check hoti ho (route middleware, `can()` ya constant). Dono registries aur role presets ko "check" nahi gina jata.

⚠️ **#1–#3 ke baare mein aik baat jo kehni zaroori hai:** ye teenon plans ki "honesty" wale test se guzar gaye thay, kyunki wo test kisi feature ko "bana hua" maan leta hai agar kisi permission mein us ka naam likha ho — chahe wo permission khud kahin check na hota ho. **Wo test maine likha tha, aur us ka ye chhed meri ghalti hai.** Is ko theek karna #1–#3 ke saath zaroori hai, warna agli dafa bhi aisa hi kuch guzar jayega.

---

## ⚪ Jo masla nahi nikla (taake dobara waqt na lage)

| Jagah | Kya laga | Asal baat |
|---|---|---|
| `/app/billing/plans` | Page mein "exception" ka lafz | Tehreer hai: *"agreed exception"*. Meri jaanch ka regex ghalat tha. |
| `/app/purchase-returns`, `/app/cash-sessions`, `/app/activity`, `/app/stock-takes`, `/app/profit-loss`, `/app/other-income` | 404 | Pehle teen asli masle hain (upar). Profit-loss `/app/reports/profit-loss` par aur income `/app/income` par maujood hain — ye **mere andaze ke URL** thay. |

---


