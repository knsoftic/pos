# Feature sweep — har feature browser mein, aik aik kar ke

Tareekh: 2026-12-24 · Local demo dukaan (`demo-retail`), **Unlimited** plan par — taake har feature khula ho.
Tareeqa: har feature ki screen khol kar dekhi, phir asli kaam (sale, return, payment…) browser se chala kar.

Har masle ke saath: **kya hua · kahan · kyun · kaise theek ho sakta hai · kitna zaroori**.

---

## 🔴 Sab se ahem — plan woh cheez bech raha hai jo bani hi nahi

### 1. Stock take — Professional plan par bik raha hai, screen maujood hi nahi

| | |
|---|---|
| **Kya hua** | `inventory.stock_take` Professional (Rs 5,000) mein "shamil" hai. Koi screen, koi route, koi service nahi. |
| **Kahan** | `app/Support/PermissionRegistry.php` — permission `inventory.stock_count` ("Run a stock take") |
| **Kyun** | Feature sirf aik **permission ke anchor** mein likha hai. Aur wo permission khud **koi code check nahi karta** — na route, na controller. Yani wo aik khali takhti hai. |
| **Jo mera test na pakad saka** | `PlanCatalogueTest` ka scan har us feature ko "bana hua" maanta hai jis ka naam kahin likha ho — permission ka anchor bhi. Magar jo permission koi check hi nahi karta, wo kuch gate nahi karta. **Ye meri pichli ghalti hai.** |
| **Theek kaise** | (a) Foran: plans se nikal dein, ya (b) banayein: "aaj ginti ki" screen → har product ki asli tadaad → farq ka adjustment movement wajah ke saath. Excel se bhi ho sakta hai (pichle hafte ka import ka kaam isi par bana sakta hai). |
| **Zaroorat** | 🔴 **Foran** — live pricing page par dukaan is ke paise de rahi hai |

### 2. Activity log — Professional plan par bik raha hai, dukaan ke liye koi screen nahi

| | |
|---|---|
| **Kya hua** | `team.activity_log` Professional mein "shamil". Tenant app mein koi activity log screen nahi. |
| **Kahan** | Permission `audit.view` ("View activity log") — koi code check nahi karta |
| **Kyun** | Wohi masla jo #1 ka. `audit_logs` table aur `AuditService` maujood hain — har cheez darj ho rahi hai — magar dukaan ke owner ke liye **parhne ki jagah nahi**. |
| **Theek kaise** | Data pehle se jama ho raha hai, sirf screen chahiye: `/app/activity` — kis ne, kya, kab, filter ke saath. Ye #1 se kaafi chhota kaam hai. |
| **Zaroorat** | 🔴 **Foran** |

### 3. Cash register — till khulta hai, band nahi hota

| | |
|---|---|
| **Kya hua** | POS se till **khol** sakte hain (opening float). **Band karne** ka koi button nahi, **cash in/out** ka koi button nahi. |
| **Kahan** | `app/Services/CashSessionService.php` — `close()` aur `recordMovement()` likhe hue hain; `routes/web.php` mein sirf `pos/session` (open) |
| **Kyun** | Service aadhi tayyar hai, magar UI aur route sirf "kholne" tak bane. |
| **Asar** | Din ke aakhir ka hisaab — *drawer mein kitna hona chahiye tha, kitna nikla, kitna kam/zyada* — **jo cash register ka asal maqsad hai, wohi pahunch se bahar.** Aur do permissions (`pos.open_register`, `pos.close_register`) bhi koi check nahi karta. |
| **Theek kaise** | Route + screen: "Till band karein" → ginti ki raqam → `close()` → over/short dikhaye. Aur "Cash nikala / dala" ka chhota form. Service pehle se bana hai, sirf darwaza chahiye. |
| **Zaroorat** | 🔴 **Foran** — Starter (Rs 3,000) par bik raha hai |

### 4. Integrity check customer/supplier ke ghalat balance ko pakad hi nahi sakta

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

| | |
|---|---|
| **Kya hua** | `recalculate()` sirf cache theek karta hai. Jo rows bigaar ke baad post huin (jaise `INV-202612-00008`, `balance_after = 2,640`), un ka chalta hua balance ghalat hi rehta hai. |
| **Asar** | Customer statement mein running balance aik jagah **achanak uchhalta** nazar aayega. Kul raqam sahi, beech ka safar ghalat. |
| **Theek kaise** | `recalculate()` ko har row ka `balance_after` bhi tarteeb se dobara likhna chahiye — jaise stock ka recalculate karta hai. |
| **Zaroorat** | 🟡 Jald — #4 ke saath hi |

---

## 🟡 Kaam chalta hai, magar dukaandar ko uljhata hai

### 5. POS ke cards sale ke baad apni "left" ginti update nahi karte

| | |
|---|---|
| **Kya hua** | Cola 500ml "121 left". 2 bechi. Card ab bhi "121 left". Database mein **119** (sahi) — sirf screen purani. Reload par 119. |
| **Kahan** | `resources/views/app/pos/index.blade.php` — favourites/recent grid sale ke baad dobara nahi aata |
| **Asar** | Cashier ko purana stock dikhta hai. Jab koi cheez khatam ke qareeb ho, wo aisi cheez bechne ki koshish karega jo hai hi nahi — server mana karega, magar uljhan ho gi. |
| **Theek kaise** | `newSale()` mein grid dobara mangwayein, ya complete hone par bechi hui lines ki ginti cart se ghata dein. |
| **Zaroorat** | 🟡 Jald |

### 6. Customer dropdown mein do "Walk-in"

| | |
|---|---|
| **Kya hua** | POS dropdown: `Walk-in customer` (built-in, khali value) **aur** `Walk-in Customer · —` (asli customer record, id 2). |
| **Asar** | Cashier dono mein se koi bhi chun leta hai. Doosra wala asli customer hai, to us par sales "kisi customer ke naam" darj hoti hain — reports mein aik nakli customer sab se bara kharidar ban jata hai. |
| **Jaancha** | Ye record **sirf `DemoSeeder.php:191`** banata hai — provisioner nahi. Yani **asli dukaanon mein ye masla nahi**. |
| **Theek kaise** | Demo seeder se `Walk-in Customer` record hata dein — built-in walk-in pehle se maujood hai. |
| **Zaroorat** | ⚪ Chhota — sirf demo data |

### 7. Payment methods mein Easypaisa nahi, aur "Jazzcash" ki spelling

| | |
|---|---|
| **Kya hua** | Methods: Cash, Card, Jazzcash, Credit. |
| **Asar** | Pakistan mein Easypaisa utna hi aam hai jitna JazzCash. Aur brand ka asli naam `JazzCash` hai. |
| **Theek kaise** | Settings ki `pos.payment_methods` default mein `easypaisa => Easypaisa` aur `jazzcash => JazzCash`. |
| **Zaroorat** | ⚪ Chhota |

### 9. Floating assistant ka button forms ke main button par chadh jata hai

| | |
|---|---|
| **Kya hua** | Return form par neeche daayen gol chat button **"Record return" ke upar** aa gaya. |
| **Kahan** | `resources/views/components/shop-assistant.blade.php` — `fixed bottom-5 right-5 z-50` |
| **Kyun** | Button har page par usi kone mein rehta hai — aur zyadatar forms ka "Save / Record / Create" button bhi wahin hota hai. **Ye aaj mera hi banaya hua masla hai.** |
| **Asar** | Owner "Record return" dabana chahe aur chat khul jaye. Paise wale form par ye uljhan khatarnak hai. |
| **Theek kaise** | (a) Forms wale pages par button chhupa dein, ya (b) button ko thora upar rakhein (`bottom-24`), ya (c) page ke neeche itni jagah chhorein ke kuch na dhake. (a) sab se saaf hai. |
| **Zaroorat** | 🟡 Jald |

### 10. Har PDF ~880 KB — chand lines ki report ke liye bhi

| | |
|---|---|
| **Kya hua** | Sales summary PDF: 881 KB. Profit summary: 880 KB. Chhoti si report, bhari file. |
| **Kahan** | `config/dompdf.php` publish nahi hua — dompdf ki default chalti hai |
| **Kyun** | Default mein **font subsetting band** hai, to har PDF mein **poora DejaVu Sans font** (~750 KB) ghus jata hai — chahe us ke do hi harf istemal hon. |
| **Asar** | Dukaandar report WhatsApp par bheje to der lagti hai, aur kamzor net par atak jati hai. |
| **Theek kaise** | Aik setting: `enable_font_subsetting => true`. File shayad 30–40 KB reh jaye. |
| **Zaroorat** | ⚪ Chhota, magar asaan aur nazar aane wala faida |

### 7b. Payment methods do jagah do alag fehristen

| | |
|---|---|
| **Kya hua** | **Purchase** par methods: Bank Transfer, Card, Cash, Jazzcash, **Easypaisa**, Other. **POS sale** par: Cash, Card, Jazzcash, Credit — **Easypaisa nahi**. |
| **Asar** | Dukaan supplier ko Easypaisa se paise de sakti hai magar graahak se Easypaisa mein le nahi sakti. Reports mein "payment method" ka hisaab bhi do alag zubanon mein. |
| **Theek kaise** | Aik hi fehrist dono jagah — #7 ke saath hi. |
| **Zaroorat** | 🟡 Jald — #7 ka hissa |

### 8. POS card par qeemat do lines mein toot jati hai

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

## Khulasa — kya pehle theek karna chahiye

| # | Masla | Zaroorat | Kaam |
|---|---|---|---|
| 1 | Stock take bik raha hai, bana nahi | 🔴 | Plan se nikalein, ya banayein |
| 2 | Activity log bik raha hai, screen nahi | 🔴 | Screen banayein — data pehle se jama ho raha hai |
| 3 | Till khulta hai, band nahi hota | 🔴 | Route + screen; service pehle se bana hai |
| 4 | Integrity check udhaar ki bigaar nahi pakadta | 🔴 | Aik line + aik test |
| 4b | Repair ke baad purana running balance ghalat | 🟡 | #4 ke saath |
| 5 | POS cards ki "left" ginti purani rehti hai | 🟡 | Sale ke baad grid refresh |
| 9 | Chat button forms ke button par chadhta hai | 🟡 | Forms par chhupayein |
| 7 / 7b | Easypaisa nahi, do alag fehristen | 🟡 | Aik fehrist |
| 6 | Do "Walk-in" | ⚪ | Sirf demo data |
| 8 | Qeemat do lines mein | ⚪ | `nowrap` |
| 10 | PDF 880 KB | ⚪ | Aik setting |

⚠️ **#1–#3 ke baare mein aik baat jo kehni zaroori hai:** ye teenon plans ki "honesty" wale test se guzar gaye thay, kyunki wo test kisi feature ko "bana hua" maan leta hai agar kisi permission mein us ka naam likha ho — chahe wo permission khud kahin check na hota ho. **Wo test maine likha tha, aur us ka ye chhed meri ghalti hai.** Is ko theek karna #1–#3 ke saath zaroori hai, warna agli dafa bhi aisa hi kuch guzar jayega.

---

## ⚪ Jo masla nahi nikla (taake dobara waqt na lage)

| Jagah | Kya laga | Asal baat |
|---|---|---|
| `/app/billing/plans` | Page mein "exception" ka lafz | Tehreer hai: *"agreed exception"*. Meri jaanch ka regex ghalat tha. |
| `/app/purchase-returns`, `/app/cash-sessions`, `/app/activity`, `/app/stock-takes`, `/app/profit-loss`, `/app/other-income` | 404 | Pehle teen asli masle hain (upar). Profit-loss `/app/reports/profit-loss` par aur income `/app/income` par maujood hain — ye **mere andaze ke URL** thay. |

---


