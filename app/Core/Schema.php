<?php
declare(strict_types=1);

namespace App\Core;

/** Σχήμα βάσης με αριθμημένα migrations (τρέχουν αυτόματα μία φορά). */
final class Schema
{
    private static function migrations(string $driver): array
    {
        $pk = $driver === 'mysql' ? 'INT AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
        $txt = $driver === 'mysql' ? 'TEXT' : 'TEXT';
        return [
            1 => [
                "CREATE TABLE settings (k VARCHAR(100) PRIMARY KEY, v $txt NULL)",
                "CREATE TABLE users (
                    id $pk, username VARCHAR(60) NOT NULL UNIQUE, name VARCHAR(120) NOT NULL,
                    password_hash VARCHAR(255) NULL, pin_hash VARCHAR(255) NULL, role VARCHAR(20) NOT NULL,
                    active INTEGER NOT NULL DEFAULT 1, created_at DATETIME NOT NULL, last_login_at DATETIME NULL)",
                "CREATE TABLE orders (
                    findoc BIGINT PRIMARY KEY, fincode VARCHAR(40) NOT NULL, series INTEGER NULL, trndate DATETIME NULL,
                    trdr BIGINT NULL, customer_code VARCHAR(40) NULL, customer_name VARCHAR(200) NULL, phone VARCHAR(40) NULL,
                    ship_address VARCHAR(255) NULL, ship_city VARCHAR(100) NULL, ship_zip VARCHAR(20) NULL,
                    courier_code VARCHAR(30) NULL, courier_name VARCHAR(100) NULL, payment_name VARCHAR(100) NULL,
                    priority INTEGER NOT NULL DEFAULT 0, comments $txt NULL,
                    status VARCHAR(20) NOT NULL DEFAULT 'open', availability VARCHAR(10) NULL, fifo_rank INTEGER NULL,
                    batch_id INTEGER NULL, tote INTEGER NULL, picked_at DATETIME NULL, executed_at DATETIME NULL,
                    erp_doc VARCHAR(60) NULL, synced_at DATETIME NOT NULL, seen_at DATETIME NOT NULL)",
                "CREATE TABLE order_lines (
                    id $pk, findoc BIGINT NOT NULL, mtrlines INTEGER NOT NULL, linenum INTEGER NOT NULL, mtrl BIGINT NOT NULL,
                    item_code VARCHAR(60) NOT NULL, item_name VARCHAR(255) NULL, barcode VARCHAR(60) NULL, model_code VARCHAR(60) NULL,
                    color VARCHAR(60) NULL, size VARCHAR(30) NULL, size_sort INTEGER NOT NULL DEFAULT 0, bin VARCHAR(30) NULL, image_url VARCHAR(500) NULL,
                    qty_ordered DECIMAL(12,3) NOT NULL, qty_open DECIMAL(12,3) NOT NULL, qty_alloc DECIMAL(12,3) NOT NULL DEFAULT 0,
                    qty_picked DECIMAL(12,3) NOT NULL DEFAULT 0, price DECIMAL(12,4) NOT NULL DEFAULT 0, lineval DECIMAL(12,2) NOT NULL DEFAULT 0,
                    UNIQUE (findoc, mtrlines))",
                "CREATE INDEX ix_lines_mtrl ON order_lines (mtrl)",
                "CREATE TABLE stock (mtrl BIGINT PRIMARY KEY, qty DECIMAL(12,3) NOT NULL DEFAULT 0, updated_at DATETIME NOT NULL)",
                "CREATE TABLE batches (
                    id $pk, code VARCHAR(30) NOT NULL UNIQUE, user_id INTEGER NULL, status VARCHAR(20) NOT NULL DEFAULT 'open',
                    created_by INTEGER NULL, created_at DATETIME NOT NULL, closed_at DATETIME NULL)",
                "CREATE TABLE outbox (
                    id $pk, kind VARCHAR(30) NOT NULL, findoc BIGINT NULL, payload $txt NOT NULL, status VARCHAR(20) NOT NULL DEFAULT 'pending',
                    attempts INTEGER NOT NULL DEFAULT 0, last_error $txt NULL, response $txt NULL,
                    created_at DATETIME NOT NULL, sent_at DATETIME NULL)",
                "CREATE TABLE events (
                    id $pk, at DATETIME NOT NULL, user_id INTEGER NULL, type VARCHAR(40) NOT NULL, ref VARCHAR(60) NULL, data $txt NULL)",
                "CREATE TABLE soft1_log (
                    id $pk, at DATETIME NOT NULL, service VARCHAR(40) NOT NULL, ok INTEGER NOT NULL, ms INTEGER NOT NULL,
                    request $txt NULL, response $txt NULL, error $txt NULL)",
            ],
            2 => [
                'ALTER TABLE order_lines ADD COLUMN qty_short DECIMAL(12,3) NOT NULL DEFAULT 0',
                'ALTER TABLE order_lines ADD COLUMN qty_checked DECIMAL(12,3) NOT NULL DEFAULT 0',
                'ALTER TABLE batches ADD COLUMN started_at DATETIME NULL',
                'ALTER TABLE batches ADD COLUMN picked_at DATETIME NULL',
                "CREATE TABLE pick_events (
                    id $pk, at DATETIME NOT NULL, batch_id INTEGER NOT NULL, user_id INTEGER NULL, line_id INTEGER NULL,
                    code VARCHAR(80) NULL, result VARCHAR(20) NOT NULL, qty DECIMAL(12,3) NOT NULL DEFAULT 0)",
                'CREATE INDEX ix_pick_batch ON pick_events (batch_id)',
                'CREATE INDEX ix_lines_barcode ON order_lines (barcode)',
            ],
            3 => [
                "CREATE TABLE vouchers (
                    id $pk, findoc BIGINT NOT NULL, carrier VARCHAR(20) NOT NULL, number VARCHAR(60) NOT NULL, parcels INTEGER NOT NULL DEFAULT 1,
                    weight DECIMAL(8,2) NULL, cod DECIMAL(12,2) NOT NULL DEFAULT 0, status VARCHAR(20) NOT NULL DEFAULT 'active',
                    test INTEGER NOT NULL DEFAULT 1, created_by INTEGER NULL, created_at DATETIME NOT NULL, cancelled_at DATETIME NULL)",
                'CREATE INDEX ix_vouchers_findoc ON vouchers (findoc)',
                'ALTER TABLE orders ADD COLUMN cod_amount DECIMAL(12,2) NOT NULL DEFAULT 0',
                'ALTER TABLE orders ADD COLUMN locker_id VARCHAR(40) NULL',
            ],
            4 => [
                "ALTER TABLE vouchers ADD COLUMN parcel_numbers $txt NULL",
                'ALTER TABLE orders ADD COLUMN voucher VARCHAR(60) NULL',
                'ALTER TABLE orders ADD COLUMN carrier VARCHAR(20) NULL',
            ],
            5 => [
                'ALTER TABLE orders ADD COLUMN email VARCHAR(150) NULL',
                "ALTER TABLE vouchers ADD COLUMN source VARCHAR(10) NOT NULL DEFAULT 'test'",
                'ALTER TABLE vouchers ADD COLUMN ext_id VARCHAR(60) NULL',
            ],
            6 => [
                // packed_at: συσκευάστηκε (voucher/εκτυπώσεις) και περιμένει μετασχηματισμό στο SoftOne στο τέλος του batch
                'ALTER TABLE orders ADD COLUMN packed_at DATETIME NULL',
                'ALTER TABLE orders ADD COLUMN erp_findoc BIGINT NULL',
                'ALTER TABLE order_lines ADD COLUMN category VARCHAR(100) NULL',
                'CREATE INDEX ix_orders_trndate ON orders (trndate)',
            ],
            7 => [
                // Σταθμοί εργασίας: τρόπος εκτύπωσης και εκτυπωτής ανά έγγραφο
                "CREATE TABLE workstations (
                    id $pk, name VARCHAR(80) NOT NULL, method VARCHAR(10) NOT NULL DEFAULT 'dialog',
                    printer_label VARCHAR(120) NULL, printer_slip VARCHAR(120) NULL, printer_doc VARCHAR(120) NULL, printer_list VARCHAR(120) NULL,
                    active INTEGER NOT NULL DEFAULT 1, created_at DATETIME NOT NULL)",
                'ALTER TABLE users ADD COLUMN workstation_id INTEGER NULL',
            ],
            8 => [
                // Αυτόματη αναγνώριση σταθμού: όνομα υπολογιστή (από QZ Tray) ή IP
                'ALTER TABLE workstations ADD COLUMN hostname VARCHAR(120) NULL',
                'ALTER TABLE workstations ADD COLUMN ip VARCHAR(60) NULL',
                'ALTER TABLE workstations ADD COLUMN last_seen DATETIME NULL',
                'ALTER TABLE workstations ADD COLUMN last_user VARCHAR(80) NULL',
            ],
            9 => [
                // Παραλλαγές (χρώμα / μέγεθος): η κατανομή αποθέματος γίνεται ανά παραλλαγή, στο SoftOne πάει το πραγματικό MTRL
                'ALTER TABLE order_lines ADD COLUMN erp_mtrl BIGINT NULL',
                'ALTER TABLE order_lines ADD COLUMN dim1 INTEGER NULL',
                'ALTER TABLE order_lines ADD COLUMN dim2 INTEGER NULL',
                'ALTER TABLE order_lines ADD COLUMN dim3 INTEGER NULL',
                'ALTER TABLE orders ADD COLUMN parcels INTEGER NULL',
                'ALTER TABLE orders ADD COLUMN total DECIMAL(12,2) NULL',
            ],
            10 => [
                // Ρόλοι & δικαιώματα επεξεργάσιμα, εξαιρέσεις ανά χρήστη, κλείδωμα μετά από αποτυχίες
                "CREATE TABLE roles (code VARCHAR(30) PRIMARY KEY, label VARCHAR(80) NOT NULL, perms $txt NOT NULL, system INTEGER NOT NULL DEFAULT 0, created_at DATETIME NOT NULL)",
                'ALTER TABLE users ADD COLUMN perms TEXT NULL',
                'ALTER TABLE users ADD COLUMN must_change INTEGER NOT NULL DEFAULT 0',
                'ALTER TABLE users ADD COLUMN password_changed_at DATETIME NULL',
                'ALTER TABLE users ADD COLUMN failed_logins INTEGER NOT NULL DEFAULT 0',
                'ALTER TABLE users ADD COLUMN locked_until DATETIME NULL',
                // Τερματικά (συσκευές) και ενεργές συνεδρίες — για άδεια χρήσης και έλεγχο συνδέσεων
                "CREATE TABLE terminals (
                    id $pk, device VARCHAR(64) NOT NULL UNIQUE, name VARCHAR(80) NULL, ip VARCHAR(45) NULL, user_agent VARCHAR(255) NULL,
                    hostname VARCHAR(100) NULL, workstation_id INTEGER NULL, status VARCHAR(10) NOT NULL DEFAULT 'active',
                    first_seen DATETIME NOT NULL, last_seen DATETIME NOT NULL, last_user INTEGER NULL)",
                "CREATE TABLE user_sessions (
                    id $pk, sid VARCHAR(64) NOT NULL UNIQUE, user_id INTEGER NOT NULL, terminal_id INTEGER NULL, ip VARCHAR(45) NULL,
                    user_agent VARCHAR(255) NULL, mode VARCHAR(10) NULL, started_at DATETIME NOT NULL, last_seen DATETIME NOT NULL,
                    ended_at DATETIME NULL, end_reason VARCHAR(30) NULL, ended_by INTEGER NULL)",
                'CREATE INDEX ix_sess_open ON user_sessions (ended_at, last_seen)',
                // Audit ανά module
                'ALTER TABLE events ADD COLUMN module VARCHAR(20) NULL',
                'ALTER TABLE events ADD COLUMN level VARCHAR(10) NULL',
                'ALTER TABLE events ADD COLUMN ip VARCHAR(45) NULL',
                'ALTER TABLE events ADD COLUMN terminal_id INTEGER NULL',
                'ALTER TABLE events ADD COLUMN session_id INTEGER NULL',
                'ALTER TABLE events ADD COLUMN summary VARCHAR(255) NULL',
                'CREATE INDEX ix_events_at ON events (at)',
                'CREATE INDEX ix_events_mod ON events (module, at)',
                'CREATE INDEX ix_events_user ON events (user_id, at)',
            ],
            11 => [
                // Τρόπος αποστολής του SoftOne (ShipmentId): αντιστοίχιση μεταφορέα και όταν το CarrierId είναι κενό
                'ALTER TABLE orders ADD COLUMN shipment_id VARCHAR(30) NULL',
            ],
            12 => [
                // Προτιμήσεις ανά χρήστη (π.χ. ορατές στήλες λιστών)
                'ALTER TABLE users ADD COLUMN prefs TEXT NULL',
            ],
            13 => [
                // Ρυθμίσεις voucher ανά παραγγελία από το SoftOne (ACS υπηρεσίες / τρόπος πληρωμής αντικαταβολής, BOX NOW μέγεθος θυρίδας / τρόπος πληρωμής)
                'ALTER TABLE orders ADD COLUMN carrier_opts TEXT NULL',
            ],
            14 => [
                // Ευρετήρια για τις συχνές αναζητήσεις (λίστα, FIFO, batches, ουρά, ιστορικό)
                'CREATE INDEX ix_orders_status ON orders (status, fifo_rank)',
                'CREATE INDEX ix_orders_batch ON orders (batch_id)',
                'CREATE INDEX ix_orders_fincode ON orders (fincode)',
                'CREATE INDEX ix_orders_courier ON orders (courier_code)',
                'CREATE INDEX ix_lines_item ON order_lines (item_code)',
                'CREATE INDEX ix_outbox_status ON outbox (status, id)',
                'CREATE INDEX ix_soft1_at ON soft1_log (at)',
                'CREATE INDEX ix_batches_status ON batches (status)',
                'CREATE INDEX ix_events_ref ON events (ref)',
            ],
            15 => [
                // Διαγραφή / επαναφορά picking: στιγμιότυπο παραγγελιών, τελάρων και συλλεγμένων ποσοτήτων
                'ALTER TABLE batches ADD COLUMN deleted_at DATETIME NULL',
                'ALTER TABLE batches ADD COLUMN deleted_by INTEGER NULL',
                "ALTER TABLE batches ADD COLUMN snapshot $txt NULL",
            ],
        ];
    }

    public static function migrate(Db $db): void
    {
        try {
            $current = (int) $db->value("SELECT v FROM settings WHERE k = '_schema'");
        } catch (\PDOException) {
            $current = 0;
        }
        foreach (self::migrations($db->driver) as $n => $statements) {
            if ($n <= $current) {
                continue;
            }
            $db->tx(function (Db $db) use ($statements, $n) {
                foreach ($statements as $sql) {
                    if ($db->driver === 'mysql' && preg_match('/^\s*CREATE TABLE/i', $sql)) {
                        $sql .= ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
                    }
                    $db->pdo->exec($sql);
                }
                $db->upsert('settings', ['k' => '_schema', 'v' => (string) $n], ['k']);
            });
        }
    }
}
