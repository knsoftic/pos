# pos.knbazaar.com ko aaPanel par live karna

**Target:** `pos.knbazaar.com` → `/www/wwwroot/pos.knbazaar.com`

Ye runbook hai, tafseel nahi. Upar se neeche isi tarteeb mein chalein. Aakhri
step — `pos:preflight` — wo hai jo aap ko batata hai ke baqi sab waqai kaam kar
gaya ya nahi. Sab theek "lag raha ho" tab bhi isay skip na karein.

> **Menu ke naam badalte rehte hain.** aaPanel version aur zaban ke hisab se
> labels change karta hai. Jahan yahan likha label aap ke panel se match na
> kare, wahan *italic* mein diya rasta batata hai ke aap kis cheez ko dhoond
> rahe hain.

---

## ⚠️ Shuru karne se pehle ye parh lein

aaPanel ki teen khaas cheezein aap ka din kha jayengi agar achanak saamne
aayen. Teeno neeche ke steps mein handle ho chuki hain; yahan is liye likhi
hain ke aap unhein **pehchan** lein, debug karte na reh jayen.

| Aap ko kya dikhega | Asal mein kya hai |
|---|---|
| Site theek dikhti hai magar **naya kaam nazar nahi aata** — purana layout, purane rang | Compiled assets repo mein hain aur **stale** hain: kisi ne view/CSS badla aur `npm run build` kar ke commit karna bhool gaya. **Step 6.** |
| `php artisan pos:backup` fail, ya `storage:link` chup-chaap kuch nahi karta | aaPanel default par `proc_open`, `symlink` aur `putenv` band rakhta hai. **Step 3.** |
| Home page ke ilawa **har URL 404** | Run directory `/public` nahi hai, ya rewrite rules nahi lage. **Step 5.** |

---

## 1. Site banayein

*Website → Add site*

| Field | Value |
|---|---|
| Domain | `pos.knbazaar.com` |
| Root directory | `/www/wwwroot/pos.knbazaar.com` |
| PHP version | **8.2 ya us se naya** |
| Database | MySQL — tick kar dein, aaPanel khud bana dega |

Jo database ka naam, user aur password wo generate kare, wo likh lein. Un ki
zaroorat step 4 mein hai aur kahin nahi.

---

## 2. PHP aur uski extensions install karein

*App Store → PHP 8.2 → Settings → Install extensions*

Laravel ka aam set, aur do jo khaas is app ko chahiye:

```
bcmath  ctype  curl  dom  fileinfo  json  mbstring  openssl
pcre    pdo    pdo_mysql  tokenizer  xml  zip  gd
```

- **`zip`** — `pos:backup` apna archive `ZipArchive` se banata hai, aur `.xlsx`
  report exporter spreadsheet ko haath se XML parts ki ZIP ki tarah likhta hai.
  Iske bagair dono fail hote hain.
- **`gd`** — product image validation file ko decode kar ke sabit karti hai ke
  wo waqai tasveer hai. Isi tarah `.jpg` naam wali PHP script refuse hoti hai.
- **`fileinfo`** — Laravel ka flysystem ise **install ke waqt hi** maangta hai;
  iske bagair `composer install` shuru hone se pehle hi ruk jata hai.

⚠️ **aaPanel CLI aur FPM ke liye alag ini rakhta hai**
(`/www/server/php/82/etc/php-cli.ini` banaam `php.ini`). UI se extension install
karne ke baad bhi wo CLI mein ghayab ho sakti hai — aur `migrate`, `pos:backup`
aur poora cron CLI se chalte hain. Is liye tasdeeq **CLI se** karein, UI ki
green tick par bharosa na karein:

```bash
/www/server/php/82/bin/php -r 'foreach (["bcmath","ctype","curl","dom","fileinfo","json","mbstring","openssl","pdo_mysql","tokenizer","xml","zip","gd"] as $e) printf("%-12s %s
", $e, extension_loaded($e) ? "OK" : "MISSING");'
```

Koi `MISSING` reh jaye to `/www/server/php/82/etc/php-cli.ini` mein us ki
`extension=` line khud daal dein, phir PHP restart karein.

---

## 3. Jo functions aaPanel ne band kar rakhe hain, wo kholein

*App Store → PHP 8.2 → Settings → Disabled functions*

**Yehi wo step hai jo log skip kar dete hain.** aaPanel aik `disable_functions`
list ke saath aata hai jo shared WordPress hosting ke liye theek hai aur Laravel
application ke liye ghalat. Ye teen list se nikaal dein:

| Function | Iske bagair kya tootta hai |
|---|---|
| `proc_open` | `pos:backup` — ye `mysqldump` ko Symfony Process se chalata hai. Composer ko bhi chahiye. |
| `proc_get_status` | Isi ke saath. ⚠️ **Sirf `proc_open` kholna kaafi nahi** — Symfony Process dono maangta hai, aur adhoora kholne par backup phir bhi fail hota hai bina ye bataye ke kyun. |
| `symlink` | `php artisan storage:link` — product images aur uploaded receipts hamesha 404 dete rahenge. |
| `readlink` | Composer, aur Laravel jab mojooda storage link check karta hai. |
| `putenv` | Composer, aur wo sab jo runtime par env parhta hai (agar list mein mojood ho). |

**Baqi list ko haath na lagayen.** Ye application inhein kabhi call nahi karti,
aur kholna sirf hamla-aawar ke liye darwaza khola hai:

```
exec  shell_exec  system  passthru  popen  chroot  chown  chgrp
dl    openlog     syslog  pcntl_*   imap_*
```

Phir PHP restart karein: *App Store → PHP 8.2 → Service → Restart*.

Ab tasdeeq kar lein — ye batata hai ke kaunsa abhi bhi band hai:

```bash
/www/server/php/82/bin/php -r 'foreach (["proc_open","proc_get_status","proc_close","symlink","readlink","putenv"] as $f) printf("%-18s %s
", $f, function_exists($f) ? "OK" : "BAND HAI");'
```

Sab `OK` aana chahiye. `disable_functions` CLI aur FPM dono par lagta hai, is
liye yehi check cron wale `pos:backup` ke liye bhi kaafi hai.

---

## 4. Code lein aur configure karein

SSH se root ban kar andar aayen.

⚠️ **`git clone . ` yahan kaam NAHI karega.** Directory khali nahi hai — aaPanel
us mein `.user.ini`, `index.html` aur `404.html` daal chuka hai, aur `.user.ini`
par **immutable flag** (`chattr +i`) laga hota hai, to `rm` bhi mana kar dega:

```
rm: cannot remove '.user.ini': Operation not permitted
fatal: destination path '.' already exists and is not an empty directory
```

Us file se larne ki zaroorat nahi — wo aaPanel ki `open_basedir` protection hai.
Repo ko wahin `git init` se le aayen, aur usay chhor dein:

Directory `www` ki milkiyat mein hai (aaPanel ne banayi) aur aap git root se
chala rahe hain, is liye pehle git ko batana hoga ke ye jagah theek hai — warna
har command `detected dubious ownership` par ruk jayegi:

```bash
git config --global --add safe.directory /www/wwwroot/pos.knbazaar.com
```

```bash
cd /www/wwwroot/pos.knbazaar.com
git init
git remote add origin https://github.com/knsoftic/pos.git 2>/dev/null || git remote set-url origin https://github.com/knsoftic/pos.git
git fetch origin
git reset --hard origin/master
git branch --set-upstream-to=origin/master master
```

Ye poora block **dobara chalaya ja sakta hai**. `git checkout -b master` na
istemal karein — `git init` pehle hi `master` bana chuka hota hai, to wo
`a branch named 'master' already exists` par ruk jata hai. `reset --hard`
untracked files (aaPanel ki `.user.ini`, `index.html`, `404.html`) ko haath
nahi lagata.

⚠️ Git root se chal raha hai, to jo files wo likhega wo **root** ki milkiyat
mein hongi — jabke nginx aur PHP-FPM `www` se chalte hain. Isi liye **step 9 ka
`chown -R www:www .` optional nahi hai**; wo na karein to site 500 dene lagegi.

`index.html` aur `404.html` bhi rehne dein — step 5 ke baad nginx `public/` se
serve karega, site root se nahi, to wo kabhi khulti hi nahi.

Tasdeeq kar lein ke code aa gaya:

```bash
ls artisan && git log --oneline -1
```

Neeche har jagah aaPanel wali PHP binary ka poora rasta likha hai, kyunke box
par system ka `php` aksar koi aur, purana version hota hai:

```bash
PHP=/www/server/php/82/bin/php
$PHP -v
```

Dependencies, **dev packages ke bagair**:

```bash
composer install --no-dev --optimize-autoloader
```

> Agar `composer` PATH par na ho: *App Store → PHP 8.2 → Settings → Composer →
> Install*, phir `/www/server/php/82/bin/php /usr/bin/composer` istemal karein.

⚠️ **aaPanel ka Composer aksar bohat purana hota hai.** Laravel 12 ko
`composer-runtime-api ^2.2` chahiye, yaani **Composer 2.3+**. Purane par install
ye keh kar rukta hai — jo dekhne mein lock file ki kharabi lagti hai, hoti nahi:

```
laravel/framework requires composer-runtime-api ^2.2
-> found composer-runtime-api[2.0.0] but it does not match the constraint
Your lock file does not contain a compatible set of packages.
```

`composer update` **na** chalayein — wo lock file badal dega. Composer khud
update karein:

```bash
/www/server/php/82/bin/php /usr/bin/composer self-update
/www/server/php/82/bin/php /usr/bin/composer --version
```

Ab environment file. **Production** wali example se shuru karein,
`.env.example` se nahi:

```bash
cp .env.production.example .env
$PHP artisan key:generate
```

`.env` edit kar ke ye bharein:

```ini
APP_URL=https://pos.knbazaar.com

DB_DATABASE=<jo naam aaPanel ne banaya>
DB_USERNAME=<jo user aaPanel ne banaya>
DB_PASSWORD=<jo password aaPanel ne banaya>

# aaPanel ki apni MySQL, system wali nahi
BACKUP_MYSQLDUMP=/www/server/mysql/bin/mysqldump

# MAIL_MAILER=log chhorne ka matlab: password reset kaam karta
# lagega aur email kabhi nahi jayegi.
MAIL_MAILER=smtp
MAIL_HOST=
MAIL_PORT=587
MAIL_USERNAME=
MAIL_PASSWORD=
MAIL_FROM_ADDRESS="no-reply@knbazaar.com"
```

Example mein `APP_KEY` aur `DB_PASSWORD` jaan boojh kar khali hain — committed
file mein qabil-e-yaqeen placeholder wo credential hai jo koi na koi aakhir ship
kar hi deta hai.

---

## 5. Web server ka rukh `public/` ki taraf karein

*Website → pos.knbazaar.com → Settings → Site directory*

**Running directory** ko `/public` set karein.

**Ye routing ka masla nahi, security ka hai.** `/www/wwwroot/pos.knbazaar.com`
ke andar `.env`, `storage/` aur `vendor/` hain. Us directory ko serve karna aap
ka *database password publish karna* hai. `/public` par le jane se baqi sab web
root se aik level upar chala jata hai, jahan browser pohanch hi nahi sakta.

Phir *Settings → URL Rewrite* → **`laravel5`** preset chunein. Agar aap ke panel
mein preset na ho to ye paste kar dein:

```nginx
location / {
    try_files $uri $uri/ /index.php?$query_string;
}
```

**Abhi check karein**, aage barhne se pehle:
`https://pos.knbazaar.com/login` ko 404 ke ilawa kuch dena chahiye. Yahan 404 ka
matlab hai ke in do settings mein se koi lagi nahi.

### Agar `open_basedir restriction in effect` aaye

Run directory badalne par aaPanel `.user.ini` dobara likh sakta hai aur
`open_basedir` ko sirf `public/` tak mehdood kar deta hai. Laravel ko
`../vendor` aur `../storage` chahiye, jo us hadd se bahar hain — is liye site
is error ke saath ruk jati hai. Do mein se aik:

- Us site ke liye aaPanel ki **cross-site protection band kar dein**
  (*Website → pos.knbazaar.com → Settings → Anti-XSS / 防跨站*), **ya**
- `open_basedir` ko project root par rakhein:

```bash
cd /www/wwwroot/pos.knbazaar.com
chattr -i .user.ini
sed -i 's|^open_basedir=.*|open_basedir=/www/wwwroot/pos.knbazaar.com/:/tmp/|' .user.ini
chattr +i .user.ini
```

Ye error na aaye to kuch karne ki zaroorat nahi.

---

## 6. Front-end assets

**Kuch karne ki zaroorat nahi — assets repo mein aate hain.**

`public/build` jaan boojh kar git mein rakha gaya hai, kyunke is server par Node
nahi hai. Step 4 ka `git reset --hard origin/master` compiled CSS aur JS bhi le
aata hai, aur deploy sirf `git pull` reh jata hai.

Tasdeeq kar lein:

```bash
ls /www/wwwroot/pos.knbazaar.com/public/build/manifest.json
```

### ⚠️ Iski qeemat, jo har baar deni hai

Ye faisla aik zimmedari **apni machine par** daal deta hai: **jab bhi koi Blade
view ya CSS badle**, wahan `npm run build` chala kar nateeja commit karna hoga.

> ⚠️ **Ye command SERVER PAR NAHI chalani.** Server par Node hai hi nahi —
> usi liye to assets repo mein rakhe hain. Ye aap ki **apni machine** par chalti
> hai, project folder ke andar (`C:\xampp\htdocs\pos`). Server par chalane se
> `npm error ENOENT ... /root/package.json` aata hai.

```bash
npm run build && git add public/build && git commit -m "assets rebuild" && git push
```

Phir server par sirf `git pull`.

Bhool gaye to server par assets **mojood** honge magar **puraane** — aur ye
ghayab assets se **bura** hai: ghayab hon to page saaf tor par toota dikhta hai
aur banda foran samajh jata hai; puraane hon to page theek lagta hai aur
chup-chaap ghalat hota hai. Tailwind v4 templates ko *build time* par scan karta
hai, is liye jo class kabhi build hi nahi hui wo mojood hi nahi.

> Kabhi server par Node aa jaye to `.gitignore` se `public/build` wapas ignore
> kar dein aur wahin `npm ci && npm run build` chala lein — phir ye zimmedari
> khatam.

---

## 7. Migrate karein — aur dekhein ke kya *nahi* hota

```bash
$PHP artisan migrate --seed --force
```

`APP_ENV=production` ke saath ye feature aur limit registries aur aik starting
plan catalogue banata hai, aur **koi account bilkul nahi**. Ye kharabi nahi,
jaan boojh kar hai: demo shop aik alag seeder mein hai jo production mein chalne
se inkar karta hai. Aap ko ye dikhna chahiye:

```
Production: demo data skipped. Run `php artisan pos:preflight` next.
```

---

## 8. Apna operator login banayein

Kuch seed nahi hua, to abhi `/admin` tak koi pohanch hi nahi sakta:

```bash
$PHP artisan pos:make-admin
```

Ye password *poochta* hai, argument ki tarah leta nahi — command line par likha
password shell history mein mehfooz ho jata hai aur, jab tak command chalti hai,
`ps` mein box ke har doosre user ko dikhta hai.

---

## 9. Permissions, link aur caches

aaPanel nginx aur PHP-FPM ko **`www`** user se chalata hai. Root se clone ki hui
files us ke liye writable nahi hotin, aur Laravel ko do jagah likhna hota hai.

⚠️ **Tarteeb ahem hai: pehle artisan, phir ownership.** `artisan` root se
chalta hai aur `storage/logs/laravel.log` root ki milkiyat mein bana deta hai —
ulta karein to `www` us mein likh nahi sakta aur site phir 500 dene lagti hai.

```bash
cd /www/wwwroot/pos.knbazaar.com
$PHP artisan storage:link
$PHP artisan vendor:publish --force --tag=livewire:assets
$PHP artisan optimize
```

### `vendor:publish --tag=livewire:assets` kyun zaroori hai

Default par Livewire apni JavaScript aik **route** se deti hai, aur us route ka
rasta `app.debug` par mabni hai — `livewire.js` jab true, `livewire.min.js` jab
false. Cached routes ke saath ye rasta aur wo rasta jo page maangta hai alag ho
sakte hain, aur natija 404 hota hai. Us 404 ki alamat bohat door nikalti hai:

- Livewire load nahi hoti
- **Alpine bhi nahi** — is project mein Alpine Livewire ke andar aata hai
- har `x-model` bekaar, har `x-show` / `x-cloak` hamesha chhupa
- pricing page par qeematein ghayab, aur **admin ka Plans form "submit hi nahi
  hota"** — kyunke uske price toggles aur limit fields poori tarah Alpine par
  chalte hain

Publish karne ke baad Livewire `public/vendor/livewire/livewire.min.js` istemal
karti hai — aik **asli static file**, jo nginx seedha serve karta hai. Koi route,
koi route cache, koi debug flag beech mein nahi. Tez bhi hai.

⚠️ Ye har baar dobara chalayein jab `composer install` Livewire ko update kare,
warna publish ki hui files package se purani reh jayengi — browser console mein
Livewire khud *"assets are out of date"* ki warning deti hai.

```bash
chown -R www:www .
chmod -R 755 .
chmod -R 775 storage bootstrap/cache
chmod 640 .env
```

`.env` alag se 640 is liye ke us mein database ka password hai, aur `755` usay
box ke har user ke liye readable chhor deta.

`storage:link` ko `symlink` chahiye (step 3). Agar wo kamyabi ka paighaam de
magar `public/storage` bane hi na, to wohi band function wajah hai — wapas
jayen.

> `artisan optimize` **har** deploy ke baad dobara chalayein. Cached config wo
> cheez bhi hai jis ki wajah se `.env` ki tabdeeli chup-chaap bekaar chali jati
> hai.

### ⚠️ `.env` badlein to cache dobara banayein — warna aisi cheezein tootengi jinka cache se koi taalluq nazar nahi aata

Ye asli deploy par hua. `artisan optimize` us waqt chala jab `APP_DEBUG` abhi
`true` tha, aur `APP_DEBUG=false` baad mein hua. Livewire apni JavaScript ka
route **`app.debug` ke hisab se** register karta hai — `livewire.js` jab true ho,
`livewire.min.js` jab false. To cache mein aik rasta tha aur page doosra maang
raha tha:

- asset **404**
- Livewire load hi nahi hua
- **Alpine bhi nahi** (is project mein Alpine Livewire ke andar aata hai)
- `x-cloak` kabhi nahi hata
- pricing page par **saari qeematein ghayab**

Is poore silsile mein "cache" ka lafz kahin nahi aata. Alamat thi "qeematein
nazar nahi aa rahi"; sabab tha aik file ka timestamp. `pos:preflight` ab isay
pakarti hai (**Cache freshness**), magar `.env` chhoone ke baad hamesha:

```bash
$PHP artisan optimize:clear
$PHP artisan optimize
chown -R www:www bootstrap/cache storage
```

`chown` saath mein is liye ke `artisan` root se chalta hai aur naye cache files
root ki milkiyat mein banata hai.

---

## 10. HTTPS

*Website → pos.knbazaar.com → SSL → Let's Encrypt* → certificate issue karein,
phir **Force HTTPS** on kar dein.

Jab browser mein HTTPS chalta dikh jaye, tab `.env` tight karein:

```ini
SESSION_SECURE_COOKIE=true
SECURITY_HSTS_ENABLED=true
```

```bash
$PHP artisan optimize
```

**Isi tarteeb mein.** HSTS browsers ko kehta hai "is host se ab kabhi HTTP par
baat na karna" — saal bhar ke liye, aur ye *wapas nahi liya ja sakta*.
Certificate kaam karne se pehle on kar diya to aap apni hi site se utni muddat
ke liye bahar ho jayenge.

---

## 11. Cron entry

*Cron → Add task*

| Field | Value |
|---|---|
| Type | Shell Script |
| Name | `pos schedule` |
| Period | **Har 1 minute** |

```bash
su -s /bin/sh www -c 'cd /www/wwwroot/pos.knbazaar.com && /www/server/php/82/bin/php artisan schedule:run >> /dev/null 2>&1'
```

⚠️ **`su ... www` zaroori hai.** aaPanel ka cron **root** ban kar chalta hai,
aur site `www` ban kar. Root wala cron aadhi raat ko din ki log file pehle bana
de to wo root ki hoti hai — phir site us mein likh nahi sakti aur har page 500
deta hai, bina kisi wazeh wajah ke. `deploy.sh` isi liye aakhir mein `chown`
karta hai.

Yehi aik line sab kuch chalati hai: subscription reconciliation, purane held
sales ka khatma, raat 01:00 ka backup, 02:00 ka integrity sweep, haftawar
pruning, aur har paanch minute aik heartbeat — taake ruka hua cron *nazar aa
sake*, chhupa na rahe.

Scheduled kaam mein se koi bhi access control ke liye zaroori nahi —
subscription access har request par tareekhon se nikala jata hai, to kharab cron
kisi expired tenant ko bechte rehne nahi de sakta.

---

## 12. Server se khud poochein ke wo taiyar hai ya nahi

```bash
$PHP artisan pos:preflight
```

Checklist aap ko keh sakti hai ke debug band kar dein. Magar wo *band hai ya
nahi*, ye sirf box bata sakta hai.

**Backup warning ke ilawa sab pass hona chahiye** — wo pehle raat ke backup ke
baad khud saaf ho jati hai. Agar kuch red ho to URL kisi ko dene se pehle theek
karein:

| Failure | Hal |
|---|---|
| Debug mode | `.env` mein `APP_DEBUG=false`, phir `artisan optimize` |
| Operator account | Step 8 |
| Demo accounts / Seeded passwords | Kisi ne demo seeder chala diya. Wo accounts delete karein. |
| Writable paths | Step 9 |
| Cache freshness | `.env` cache ke baad badla. `optimize:clear && optimize` |
| Migrations | `artisan migrate --force` |

Warnings parhne layeq hain magar rokti nahi. Scheduler wali warning paanch
minute ke andar saaf ho jati hai agar step 11 theek hai.

> ⚠️ Preflight pass ho jane ka matlab **mehfooz hona nahi**. Matlab sirf ye hai
> ke jo ghaltiyan check karna sasta tha, wo nahi hui. Ye server, database grants
> ya network mein kuch nahi dekhti.

---

## 13. Backups — inhein is machine se bahar le jayen

Pehla backup aaj raat 01:00 par `storage/app/private/backups` mein banega.
**Ye database wali hi disk hai**, to ye kharab migration se bacha lega aur bas —
na mari hui disk se, na aag se, na ransomware se, jo us folder ko baqi sab ke
saath encrypt kar deta hai.

**Sab se aasaan rasta: Google Drive (Admin → Backups).** Aik dafa jor dein, phir
har raat 01:00 ke backup ke baad do cheezen Drive par khud chali jati hain:

```
KN Softic POS Backups/
├── Whole system/2026-12/pos-backup-2026-12-24-010000.zip      ← sab dukaanein ikatthi
└── Shops/
    ├── Ali Traders (#7)/2026-12/ali-traders_2026-12-24_06-00.zip
    └── Bilal Store (#9)/2026-12/bilal-store_2026-12-24_06-00.zip
```

Jorne ka tareeqa (aik dafa, ~5 minute) — poori hidayat Admin → Backups par
likhi hai:

1. console.cloud.google.com par project banayein → **Google Drive API** enable karein.
2. **OAuth consent screen**: External → naam aur email → **Publishing status: In production**.
   ⚠️ "Testing" par chhora to Google **7 din baad** connection kaat deta hai.
   App sirf apni banayi hui files dekh sakti hai (`drive.file`), is liye Google
   review ki zaroorat nahi.
3. **Credentials → OAuth client ID → Web application**, aur redirect URI bilkul
   ye: `https://pos.knbazaar.com/admin/backups/google/callback`
4. Client ID aur secret Admin → Backups mein daal kar **Save**, phir
   **Connect Google Drive**, phir **Backup now** — aur neeche fehrist mein
   dekhein ke kya pahuncha.

Secret encrypted rakha jata hai aur dobara kabhi screen par nahi aata. Purani
copies 60 din baad hat jati hain (`GOOGLE_DRIVE_RETENTION_DAYS`) — sirf wo files
jo is app ne khud upload ki thin.

**Aik dukaan wapas laana** (baqi dukaanon ko chhue baghair): us dukaan ki zip
Drive se utaar kar kholein, phir:

```bash
mysql -u <user> -p <database> < shop.sql
```

`shop.sql` aik transaction mein us dukaan ki maujooda rows hata kar backup wali
daal deti hai — ya sab, ya kuch nahi. Phir `files/` ka saman
`storage/app/public/` mein wapas copy karein.

Google Drive na chahein to ye bhi chalta hai:

- `BACKUP_DISK` ko S3 ya kisi aur off-box disk par set karein.
- Ya `/www/wwwroot/pos.knbazaar.com/storage/app/private/backups` ko aaPanel ke
  apne backup (*Backup → add directory*) mein remote destination ke saath daal
  dein.

Phir aik backup haath se lein aur **zaroorat parne se pehle aik baar restore kar
ke dekhein**:

```bash
$PHP artisan pos:backup
```

```bash
cd /tmp && unzip /www/wwwroot/pos.knbazaar.com/storage/app/private/backups/pos-backup-*.zip -d restore
```

```bash
mysql -u root -p -e "CREATE DATABASE pos_restore_check"
```

```bash
mysql -u root -p pos_restore_check < /tmp/restore/database.sql
```

```bash
cd /www/wwwroot/pos.knbazaar.com && DB_DATABASE=pos_restore_check $PHP artisan pos:check-integrity
```

Isay `Everything reconciles.` likhna chahiye — is se sabit hota hai ke restore
hua data sirf *mojood* nahi, *durust* bhi hai. Phir `pos_restore_check` drop kar
dein. `files/public/` ko wapas `storage/app/public/` par copy kar dein.

**Jo backup kabhi restore na kiya gaya ho, wo backup nahi — aik file hai.**

---

## Baad mein update deploy karna

**Pehle apni machine par**, agar koi view ya CSS badla ho:

```bash
npm run build && git add public/build && git commit -m "assets rebuild" && git push
```

**Phir server par:**

```bash
cd /www/wwwroot/pos.knbazaar.com
git pull
composer install --no-dev --optimize-autoloader
$PHP artisan migrate --force
$PHP artisan vendor:publish --force --tag=livewire:assets
$PHP artisan optimize
chown -R www:www storage bootstrap/cache public/vendor
```

```bash
$PHP artisan pos:preflight
```

Server par `npm` ki zaroorat nahi — assets `git pull` ke saath aate hain (step 6).

---

## Jab kuch kharab ho

| Alamat | Kahan dekhein |
|---|---|
| Bina styling ka page | `ls public/build` — khali ho to `git pull` adhoora chala. |
| Naya kaam nazar nahi aa raha, purana layout | Assets stale hain. Apni machine par `npm run build`, commit, push, phir server par `git pull`. |
| `/` ke ilawa har route par 404 | Step 5 — run directory aur rewrite rules. |
| Har page par 500, aur body **bilkul khali** | Hamara 500 page bhi nahi bana — matlab Blade compile nahi ho saka. `storage/` `www` ke liye writable nahi: **step 9**. |
| Har page par 500, magar error page dikhta hai | `storage/logs/laravel.log` parhein. Aksar ghayab `APP_KEY` ya DB. |
| 500 page par chhota sa code | Wo code `storage/logs/security.log` mein asli stack trace ke saath mojood hai. Usay grep karein. |
| Images aur receipts 404 | `storage:link` chala hi nahi — `symlink` abhi band hai (step 3). |
| Backup fail hota hai | `proc_open` band hai (step 3), ya `BACKUP_MYSQLDUMP` ghalat binary par hai. |
| Plans ka form submit hi nahi hota, toggles kaam nahi karte | Wahi masla — Alpine load nahi hui. `vendor:publish --force --tag=livewire:assets`, phir `optimize`. |
| Page khulta hai magar kuch bhi interactive nahi — qeematein, dropdown, theme picker ghayab | Browser console mein `livewire...js` par 404 dekhein. Cache `.env` se purana hai: `optimize:clear && optimize`. |
| Password reset kuch nahi karta | `MAIL_MAILER` abhi `log` hai. Preflight is par warning deti hai. |
| Held sales jama ho rahe hain, statuses purane | Cron nahi chal raha. `pos:preflight` paanch minute ke andar bata deti hai. |

Application ka log `storage/logs/laravel.log` hai. Do aur jaanna zaroori hai:
`security.log` (refusals, lockouts, ghair-mutawaqqa errors — 180 din) aur
`financial.log` (wo money writes jo roll back ho gaye aur kahin koi row nahi
chhori — aik saal).

---

© 2026 KN Softic · [support@knsoftic.com](mailto:support@knsoftic.com)
