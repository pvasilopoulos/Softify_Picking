# Εγκατάσταση σε Plesk

Χρόνος: ~15 λεπτά. Χωρίς SSH: όλα γίνονται από το Plesk και τον οδηγό εγκατάστασης του browser.

## 0. Πακέτα (στον τωρινό υπολογιστή)
```
php bin/build-plesk.php               → dist/mys-picking-plesk-<ημ/νία>.zip   (κώδικας)
php bin/build-plesk.php --with-data   → + dist/mys-picking-data-<ημ/νία>.zip  (βάση + κλειδί, για μεταφορά δεδομένων)
```
Το πακέτο δεδομένων περιέχει στοιχεία πελατών και το κλειδί κρυπτογράφησης `storage/app.key`: ανεβάστε το μόνο στον δικό σας server και σβήστε το μετά.
Το `private.key` των αδειών δεν μπαίνει ποτέ σε πακέτο ή server.

## 1. Domain και PHP
- **Websites & Domains → Hosting & DNS → Hosting Settings**
  - Document root: **`httpdocs/public`** (προτείνεται). Αν μείνει `httpdocs`, το `.htaccess` της ρίζας στέλνει όλα στο `public/` και κλειδώνει τους υπόλοιπους φακέλους.
- **PHP Settings**: PHP 8.3 (FPM). Επεκτάσεις: `pdo_mysql`, `curl`, `mbstring`, `openssl`, `sodium` — και `soap` για ΕΛΤΑ / Γενική / Speedex.
  `memory_limit` ≥ 256M, `max_execution_time` ≥ 120.
- **SSL/TLS Certificates**: Let's Encrypt + «Redirect from http to https».

## 2. Βάση
- **Databases → Add Database**: π.χ. `mys_picking`, νέος χρήστης με δικό του δυνατό κωδικό. MySQL 8 ή MariaDB 10.6+.
- Μεταφορά δεδομένων: **Import Dump** → `mys_picking.sql` από το πακέτο δεδομένων.

## 3. Αρχεία
- **Files** → `httpdocs/` → Upload του `mys-picking-plesk-….zip` → **Extract**.
- Μεταφορά δεδομένων: ανεβάστε και το `storage/` του πακέτου δεδομένων μέσα στο `httpdocs/storage/` (κλειδί + πιστοποιητικό QZ).
  Με το ίδιο `app.key` ισχύουν οι αποθηκευμένοι κωδικοί SoftOne / μεταφορέων **και η ίδια άδεια χρήσης** (ίδιο Install ID).
- Οι φάκελοι `storage/` και `config/` πρέπει να είναι εγγράψιμοι από το site (στο Plesk συνήθως είναι ήδη).

## 4. Οδηγός εγκατάστασης
Ανοίξτε `https://<domain>/` → ανοίγει αυτόματα το `/setup`:
1. **Κωδικός εγκατάστασης** — βρίσκεται στο `storage/setup-token.txt` (Plesk → Files). Προστατεύει από τρίτους μέχρι να ολοκληρωθεί η εγκατάσταση.
2. **Έλεγχος & βάση** — έλεγχος PHP / επεκτάσεων / δικαιωμάτων, στοιχεία της βάσης του βήματος 2.
3. **Δεδομένα** — *Νέα εγκατάσταση*, *Υπάρχοντα δεδομένα* (μετά το Import Dump) ή *Εισαγωγή από SQLite* (αρχείο `.sqlite` στο `storage/`).
4. **Διαχειριστής** — μόνο σε νέα εγκατάσταση (δεν δημιουργούνται demo χρήστες).
5. **Ολοκλήρωση** — γράφεται το `config/config.php`, δημιουργούνται οι πίνακες, σβήνεται ο κωδικός εγκατάστασης και ο οδηγός κλείνει μόνιμα.
   Εμφανίζει την εντολή cron και το Install ID.

## 5. Συγχρονισμός (Scheduled Tasks)
**Websites & Domains → Scheduled Tasks → Add Task → Run a command**, κάθε 2 λεπτά (`*/2 * * * *`), με την εντολή που έδωσε ο οδηγός, π.χ.:
```
/opt/plesk/php/8.3/bin/php /var/www/vhosts/<domain>/httpdocs/bin/sync.php cron
```

## 6. Μετά
- **Ρυθμίσεις → SoftOne → Δοκιμή σύνδεσης** (σε νέα εγκατάσταση και στοιχεία σύνδεσης).
- **Άδεια χρήσης**: νέα εγκατάσταση → στείλτε το Install ID για έκδοση άδειας.
- **Backup Manager** του Plesk: προγραμματισμένο backup με βάση και αρχεία (και το `storage/`). Κρατήστε επιπλέον αντίγραφο του `storage/app.key`.
- Ενημέρωση έκδοσης: ανεβάστε νέο πακέτο κώδικα πάνω από το παλιό (δεν περιέχει `config.php` ούτε `storage/`)· οι αλλαγές βάσης γίνονται αυτόματα.

## Μόνο nginx (χωρίς Apache)
**Apache & nginx Settings → Additional nginx directives**:
```
location / { try_files $uri /index.php$is_args$args; }
location ~ ^/(app|bin|config|storage|tests|docs)/ { deny all; }
```

## Αν δεν γίνεται συγχρονισμός παραγγελιών
Ανοίξτε **SoftOne → Διάγνωση συγχρονισμού** και πατήστε **Συγχρονισμός τώρα**: τρέχει μέσα στη σελίδα και δείχνει το πραγματικό σφάλμα.
- *Δεν είναι δυνατή η αποκρυπτογράφηση / λάθος κωδικός SoftOne*: δεν μεταφέρθηκε το `storage/app.key` — ανεβάστε το ή ξαναβάλτε τον κωδικό στις Ρυθμίσεις.
- *Σφάλμα σύνδεσης / timeout*: ο server δεν φτάνει στο URL του SoftOne (firewall εξερχόμενων).
- Η εφαρμογή ξεκινά τον συγχρονισμό με το PHP CLI (`/opt/plesk/php/8.3/bin/php`). Αν αυτό δεν επιτρέπεται, τρέχει αυτόματα μέσα στο αίτημα. Το Scheduled Task (βήμα 5) είναι ο πιο σταθερός τρόπος. Αν το PHP CLI είναι αλλού, ορίστε `'php_cli' => '/διαδρομή/php'` στο `app` του `config/config.php`.

## Έκδοση αδειών
Η «Έκδοση αδειών» εμφανίζεται **μόνο στον υπολογιστή του εκδότη**, εκεί που βρίσκεται το ιδιωτικό κλειδί (φάκελος «MYS Licensing»). Στον server δεν εμφανίζεται και δεν πρέπει να ανέβει ποτέ το `private.key`.
Εκδώστε την άδεια τοπικά (`/license` → Έκδοση αδειών) με το **Install ID του server** και επικολλήστε το κλειδί στο live: **Άδεια χρήσης → Εγκατάσταση κλειδιού**.
