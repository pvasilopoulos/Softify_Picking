# Εγκατάσταση σε Plesk (MySQL / MariaDB)

## 1. Domain και PHP
- **Websites & Domains → Hosting Settings**: Document root = `httpdocs/public` (μόνο ο φάκελος `public/` είναι δημόσιος).
- **PHP Settings**: PHP 8.3, FPM. Επεκτάσεις: `pdo_mysql`, `curl`, `mbstring`, `openssl`, `sodium` (άδεια χρήσης), `soap` (ΕΛΤΑ / Γενική).
- `memory_limit` ≥ 256M, `max_execution_time` ≥ 120.
- SSL (Let's Encrypt) ενεργό: το cookie σύνδεσης γίνεται αυτόματα `secure`.

## 2. Βάση
- **Databases → Add Database**: όνομα π.χ. `mys_picking`, νέος χρήστης με δικό του κωδικό.
- Collation: `utf8mb4_unicode_ci` (οι πίνακες δημιουργούνται έτσι κι αλλιώς).
- Υποστηρίζονται MySQL 8.x και MariaDB 10.6+.

## 3. Αρχεία
Ανεβάστε το repository στο `httpdocs/` (Git στο Plesk ή αρχεία). Ο φάκελος `storage/` πρέπει να είναι εγγράψιμος.
Αντιγράψτε τα εξής από την τρέχουσα εγκατάσταση (δεν είναι στο git):
- `config/config.php` και αλλάξτε το `db`:
  ```php
  'db' => [
      'driver' => 'mysql',
      'mysql'  => ['host' => 'localhost', 'port' => 3306, 'database' => 'mys_picking', 'username' => '…', 'password' => '…'],
  ],
  ```
- `storage/app.key` — **απαραίτητο**: με αυτό είναι κρυπτογραφημένοι οι κωδικοί SoftOne / μεταφορέων στη βάση.
- `storage/qz/` (πιστοποιητικό QZ Tray), αν χρησιμοποιείται.
- `private.key` των αδειών **δεν** ανεβαίνει ποτέ σε server.

## 4. Δεδομένα
- Από την τοπική MySQL: `mysqldump --single-transaction --routines mys_picking > mys.sql` και εισαγωγή από **Databases → Import Dump**.
- Από SQLite: ανεβάστε το `storage/app.sqlite` και τρέξτε (SSH / Scheduled Task, μία φορά):
  `php bin/migrate-to-mysql.php` (με `'driver' => 'sqlite'` και τα στοιχεία `mysql` συμπληρωμένα), μετά αλλάξτε σε `'driver' => 'mysql'`.
- Νέα εγκατάσταση χωρίς δεδομένα: οι πίνακες δημιουργούνται αυτόματα στο πρώτο άνοιγμα.

## 5. Συγχρονισμός (Scheduled Tasks)
Η εφαρμογή ξεκινά τον συγχρονισμό σε ξεχωριστή διεργασία· στο Plesk ορίστε και cron ώστε να τρέχει και χωρίς ανοιχτό browser:
- **Tools & Settings → Scheduled Tasks → Add Task → Run a PHP script**
- Script: `httpdocs/bin/sync.php`, Arguments: `cron`, PHP 8.3, κάθε 2 λεπτά (`*/2 * * * *`).
- Αν το Plesk δεν βρίσκει μόνο του το PHP CLI, ορίστε στο config: `'app' => ['php_cli' => '/opt/plesk/php/8.3/bin/php']`.

## 6. Έλεγχος
- Ανοίξτε το site → σύνδεση → **Ρυθμίσεις → SoftOne → Δοκιμή σύνδεσης**.
- **Άδεια χρήσης**: το αναγνωριστικό εγκατάστασης αλλάζει σε νέο server — εκδώστε νέα άδεια για αυτό.
- Backup: Plesk **Backup Manager** (περιλαμβάνει βάση και αρχεία· βεβαιωθείτε ότι μπαίνει και το `storage/`).
