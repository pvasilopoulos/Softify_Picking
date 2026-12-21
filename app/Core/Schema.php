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
            16 => [
                // Multi-tenant σε κοινή βάση: tenants + tenant_id σε κάθε πίνακα πελάτη (τα υπάρχοντα δεδομένα → tenant 1, super admin)
                "CREATE TABLE tenants (
                    id $pk, code VARCHAR(30) NOT NULL UNIQUE, name VARCHAR(150) NOT NULL, active INTEGER NOT NULL DEFAULT 1,
                    is_super INTEGER NOT NULL DEFAULT 0, note VARCHAR(255) NULL, created_at DATETIME NOT NULL, created_by VARCHAR(80) NULL)",
                [self::class, 'tenantize'],
            ],
            17 => [
                // Ιστορικό εκδόσεων αδειών (κοινό, μόνο για τον super admin)
                "CREATE TABLE license_log (
                    id $pk, at DATETIME NOT NULL, by_user VARCHAR(80) NULL, for_tenant INTEGER NULL, customer VARCHAR(150) NOT NULL,
                    users INTEGER NOT NULL, terminals INTEGER NOT NULL, named INTEGER NOT NULL DEFAULT 0, expires DATE NULL, install VARCHAR(20) NULL,
                    note VARCHAR(200) NULL, lic_key $txt NOT NULL)",
            ],
            18 => [
                // Μεγάλος όγκος: ευρετήρια με πρώτο το tenant_id για κάθε συχνή αναζήτηση, και διαγραφές σε cascade
                [self::class, 'scale'],
            ],
            19 => [
                // Πρόσβαση χρήστη σε πολλές εταιρείες (κοινός πίνακας, μόνο ο super admin τον διαχειρίζεται)
                "CREATE TABLE tenant_access (
                    id $pk, home_tenant INTEGER NOT NULL, home_user INTEGER NOT NULL, target_tenant INTEGER NOT NULL, role VARCHAR(30) NOT NULL,
                    created_at DATETIME NOT NULL, created_by VARCHAR(80) NULL, last_used_at DATETIME NULL, UNIQUE (home_tenant, home_user, target_tenant))",
                'ALTER TABLE users ADD COLUMN linked_from VARCHAR(40) NULL',
            ],
            20 => [
                // Συγχρονισμός: αποτύπωμα παραγγελίας, ώστε να γράφονται μόνο όσες άλλαξαν στο SoftOne
                'ALTER TABLE orders ADD COLUMN sync_hash VARCHAR(40) NULL',
            ],
            21 => [
                // Νέο δικαίωμα «Προβολή ποσών»: δίνεται σε όλους τους υπάρχοντες ρόλους, ώστε να μην αλλάξει τίποτα μέχρι να το ρυθμίσετε
                [self::class, 'grantPricesView'],
            ],
            22 => [
                // Πότε έκλεισε μια παραγγελία στο SoftOne (για οριστική διαγραφή μετά από N ημέρες και την καρτέλα «Κλεισμένες»)
                'ALTER TABLE orders ADD COLUMN closed_at DATETIME NULL',
                "UPDATE orders SET closed_at = seen_at WHERE status = 'closed'",
            ],
            23 => [
                // Ελλείψεις στο ράφι: αποκλίσεις αποθέματος προς έλεγχο, ομάδες κινήσεων picking (για αναίρεση), κλείδωμα batch σε έναν picker
                "CREATE TABLE stock_issues (
                    id $pk, tenant_id INTEGER NOT NULL DEFAULT 1, mtrl BIGINT NOT NULL, item_code VARCHAR(80) NULL, item_name VARCHAR(255) NULL, color VARCHAR(80) NULL,
                    size VARCHAR(40) NULL, bin VARCHAR(60) NULL, batch_id INTEGER NULL, user_id INTEGER NULL, expected DECIMAL(12,3) NOT NULL DEFAULT 0,
                    found DECIMAL(12,3) NOT NULL DEFAULT 0, stock_sys DECIMAL(12,3) NULL, reason VARCHAR(20) NOT NULL DEFAULT 'missing', note VARCHAR(255) NULL,
                    grp VARCHAR(24) NULL, status VARCHAR(12) NOT NULL DEFAULT 'open', created_at DATETIME NOT NULL, resolved_at DATETIME NULL,
                    resolved_by INTEGER NULL, resolution VARCHAR(255) NULL)",
                'CREATE INDEX ix_issues_status ON stock_issues (tenant_id, status, mtrl)',
                'ALTER TABLE pick_events ADD COLUMN grp VARCHAR(24) NULL',
                'ALTER TABLE batches ADD COLUMN picker_id INTEGER NULL',
                'ALTER TABLE batches ADD COLUMN picker_seen DATETIME NULL',
                [self::class, 'issuesPerm'],
            ],
            24 => [
                // Καταμέτρηση στο ράφι και διόρθωση αποθέματος στο SoftOne (με έγκριση ή αυτόματα)
                "CREATE TABLE stock_counts (
                    id $pk, tenant_id INTEGER NOT NULL DEFAULT 1, mtrl BIGINT NOT NULL, erp_mtrl BIGINT NULL, dim1 INTEGER NULL, dim2 INTEGER NULL, dim3 INTEGER NULL,
                    item_code VARCHAR(80) NULL, item_name VARCHAR(255) NULL, color VARCHAR(80) NULL, size VARCHAR(40) NULL, bin VARCHAR(60) NULL,
                    counted DECIMAL(12,3) NOT NULL, system_qty DECIMAL(12,3) NULL, diff DECIMAL(12,3) NOT NULL DEFAULT 0, note VARCHAR(255) NULL,
                    status VARCHAR(12) NOT NULL DEFAULT 'pending', outbox_id INTEGER NULL, doc VARCHAR(80) NULL, error VARCHAR(255) NULL,
                    created_by INTEGER NULL, created_at DATETIME NOT NULL, decided_by INTEGER NULL, decided_at DATETIME NULL)",
                'CREATE INDEX ix_counts_status ON stock_counts (tenant_id, status, mtrl)',
            ],
            25 => [
                // Αποφάσεις για παραγγελίες με έλλειψη (μερική / ακύρωση υπολοίπου / αναμονή / αντικατάσταση), υπόλοιπα (backorder) και μήνυμα πελάτη
                'ALTER TABLE orders ADD COLUMN short_decision VARCHAR(12) NULL',
                'ALTER TABLE orders ADD COLUMN short_at DATETIME NULL',
                'ALTER TABLE orders ADD COLUMN short_by INTEGER NULL',
                'ALTER TABLE orders ADD COLUMN msg_at DATETIME NULL',
                'ALTER TABLE orders ADD COLUMN backorder INTEGER NOT NULL DEFAULT 0',
                'ALTER TABLE orders ADD COLUMN reopened_at DATETIME NULL',
                'ALTER TABLE orders ADD COLUMN remainder VARCHAR(10) NULL',
                "CREATE TABLE short_decisions (
                    id $pk, tenant_id INTEGER NOT NULL DEFAULT 1, findoc BIGINT NOT NULL, fincode VARCHAR(40) NULL, decision VARCHAR(12) NOT NULL,
                    auto INTEGER NOT NULL DEFAULT 0, snapshot $txt NULL, alts $txt NULL, note VARCHAR(255) NULL, user_id INTEGER NULL, created_at DATETIME NOT NULL,
                    msg_at DATETIME NULL, msg_via VARCHAR(12) NULL, msg_by INTEGER NULL)",
                'CREATE INDEX ix_shortdec_findoc ON short_decisions (tenant_id, findoc)',
            ],
            26 => [
                // Ενημερωτικό απόθεμα άλλων χώρων (Qty2000, Qty4000…): JSON {κωδικός: ποσότητα}
                "ALTER TABLE stock ADD COLUMN stores $txt NULL",
            ],
            27 => [
                // Ενδοδιακινήσεις μεταξύ χώρων (ITEDOC με αποθήκη προέλευσης και προορισμού)
                "CREATE TABLE transfers (
                    id $pk, tenant_id INTEGER NOT NULL DEFAULT 1, from_store VARCHAR(8) NOT NULL, to_store VARCHAR(8) NOT NULL, qty DECIMAL(12,3) NOT NULL DEFAULT 0,
                    items $txt NULL, note VARCHAR(255) NULL, status VARCHAR(12) NOT NULL DEFAULT 'pending', outbox_id INTEGER NULL, doc VARCHAR(80) NULL, error VARCHAR(255) NULL,
                    created_by INTEGER NULL, created_at DATETIME NOT NULL, sent_at DATETIME NULL)",
                'CREATE INDEX ix_transfers_status ON transfers (tenant_id, status)',
            ],
            // Θέση είδους από το ItemPosition: ένα είδος μπορεί να έχει πολλές θέσεις («D3A / D3B / D2AK1…»)· στο SQLite το μήκος δεν περιορίζεται
            28 => $driver === 'mysql' ? [
                'ALTER TABLE order_lines MODIFY bin VARCHAR(160) NULL',
                'ALTER TABLE stock_issues MODIFY bin VARCHAR(160) NULL',
                'ALTER TABLE stock_counts MODIFY bin VARCHAR(160) NULL',
            ] : [],
            29 => [
                // AI module: ιστορικό κλήσεων και κόστους, ετικέτες από τις σημειώσεις παραγγελιών, αποθηκευμένες συνόψεις
                "CREATE TABLE ai_log (
                    id $pk, tenant_id INTEGER NOT NULL DEFAULT 1, feature VARCHAR(20) NOT NULL, user_id INTEGER NULL, model VARCHAR(40) NOT NULL,
                    tokens_in INTEGER NOT NULL DEFAULT 0, tokens_out INTEGER NOT NULL DEFAULT 0, cost DECIMAL(12,6) NOT NULL DEFAULT 0, ms INTEGER NOT NULL DEFAULT 0,
                    ok INTEGER NOT NULL DEFAULT 1, error VARCHAR(255) NULL, ref VARCHAR(60) NULL, created_at DATETIME NOT NULL)",
                'CREATE INDEX ix_ai_log ON ai_log (tenant_id, created_at)',
                "CREATE TABLE ai_notes (
                    id $pk, tenant_id INTEGER NOT NULL DEFAULT 1, kind VARCHAR(20) NOT NULL, ref VARCHAR(60) NULL, body $txt NOT NULL,
                    created_by INTEGER NULL, created_at DATETIME NOT NULL)",
                'CREATE INDEX ix_ai_notes ON ai_notes (tenant_id, kind, ref)',
                "ALTER TABLE orders ADD COLUMN ai_flags $txt NULL",
                'ALTER TABLE orders ADD COLUMN ai_hash VARCHAR(40) NULL',
            ],
            30 => [
                // AI audit: μία γραμμή ανά ενέργεια (ερώτηση / πρόταση) με ό,τι στάλθηκε, την απάντηση, τα εργαλεία, αξιολόγηση και αποδοχή
                "CREATE TABLE ai_runs (
                    id $pk, tenant_id INTEGER NOT NULL DEFAULT 1, user_id INTEGER NULL, feature VARCHAR(20) NOT NULL, ref VARCHAR(60) NULL,
                    status VARCHAR(12) NOT NULL DEFAULT 'running', question $txt NULL, answer $txt NULL, tools $txt NULL, calls INTEGER NOT NULL DEFAULT 0,
                    tokens_in INTEGER NOT NULL DEFAULT 0, tokens_out INTEGER NOT NULL DEFAULT 0, cost DECIMAL(12,6) NOT NULL DEFAULT 0, ms INTEGER NOT NULL DEFAULT 0,
                    model VARCHAR(40) NULL, error VARCHAR(255) NULL, feedback INTEGER NULL, feedback_note VARCHAR(500) NULL, accepted $txt NULL, created_at DATETIME NOT NULL)",
                'CREATE INDEX ix_ai_runs ON ai_runs (tenant_id, created_at)',
                'CREATE INDEX ix_ai_runs_user ON ai_runs (tenant_id, user_id, created_at)',
                'ALTER TABLE ai_log ADD COLUMN run_id INTEGER NULL',
                [self::class, 'splitAiPerms'],
            ],
            31 => [
                // Τερματικά χωρίς σύνδεση: κάθε σάρωση έχει μοναδικό id από τη συσκευή (ώστε η επανάληψη μετά τη σύνδεση να μη μετρά διπλά)
                'ALTER TABLE pick_events ADD COLUMN cid VARCHAR(40) NULL',
                'CREATE INDEX ix_pick_cid ON pick_events (tenant_id, cid)',
                // Απογραφή κατά τμήματα: λίστες καταμέτρησης ανά ημέρα / ζώνη
                "CREATE TABLE count_tasks (
                    id $pk, tenant_id INTEGER NOT NULL DEFAULT 1, mtrl BIGINT NOT NULL, item_code VARCHAR(80) NULL, item_name VARCHAR(255) NULL, color VARCHAR(80) NULL,
                    size VARCHAR(40) NULL, barcode VARCHAR(60) NULL, bin VARCHAR(160) NULL, zone VARCHAR(30) NULL, reason VARCHAR(20) NOT NULL DEFAULT 'cycle', due DATE NOT NULL,
                    status VARCHAR(12) NOT NULL DEFAULT 'open', shelf DECIMAL(12,3) NULL, in_totes DECIMAL(12,3) NULL, system_qty DECIMAL(12,3) NULL, diff DECIMAL(12,3) NULL,
                    count_id INTEGER NULL, note VARCHAR(255) NULL, created_by INTEGER NULL, created_at DATETIME NOT NULL, done_by INTEGER NULL, done_at DATETIME NULL)",
                'CREATE INDEX ix_count_tasks ON count_tasks (tenant_id, status, due)',
                'CREATE INDEX ix_count_tasks_mtrl ON count_tasks (tenant_id, mtrl, done_at)',
                [self::class, 'teamCountPerms'],
            ],
            32 => [
                // Παραλαβή εμπορευμάτων έναντι παραγγελίας σε προμηθευτή: μία παραλαβή ανά παραγγελία αγοράς, γραμμές με αναμενόμενα/παραληφθέντα
                "CREATE TABLE receipts (
                    id $pk, tenant_id INTEGER NOT NULL DEFAULT 1, po_findoc BIGINT NOT NULL, po_fincode VARCHAR(60) NULL, po_date DATETIME NULL, supplier_id BIGINT NULL,
                    supplier VARCHAR(255) NULL, status VARCHAR(12) NOT NULL DEFAULT 'open', note VARCHAR(255) NULL, outbox_id INTEGER NULL, doc VARCHAR(80) NULL,
                    error VARCHAR(255) NULL, created_by INTEGER NULL, created_at DATETIME NOT NULL, updated_at DATETIME NULL, sent_at DATETIME NULL)",
                'CREATE INDEX ix_receipts_status ON receipts (tenant_id, status)',
                'CREATE INDEX ix_receipts_po ON receipts (tenant_id, po_findoc)',
                "CREATE TABLE receipt_lines (
                    id $pk, tenant_id INTEGER NOT NULL DEFAULT 1, receipt_id INTEGER NOT NULL, mtrlines INTEGER NULL, mtrl BIGINT NOT NULL, erp_mtrl BIGINT NULL,
                    dim1 INTEGER NULL, dim2 INTEGER NULL, dim3 INTEGER NULL, item_code VARCHAR(80) NULL, item_name VARCHAR(255) NULL, color VARCHAR(80) NULL, size VARCHAR(40) NULL,
                    barcode VARCHAR(60) NULL, bin VARCHAR(160) NULL, image_url VARCHAR(500) NULL, qty_ordered DECIMAL(12,3) NOT NULL DEFAULT 0, qty_open DECIMAL(12,3) NOT NULL DEFAULT 0,
                    qty_recv DECIMAL(12,3) NOT NULL DEFAULT 0, extra INTEGER NOT NULL DEFAULT 0, updated_at DATETIME NULL)",
                'CREATE INDEX ix_receipt_lines ON receipt_lines (tenant_id, receipt_id)',
                [self::class, 'receivePerms'],
            ],
            33 => [
                // Παρακολούθηση αποστολών: τελευταία κατάσταση από τον μεταφορέα ανά voucher
                'ALTER TABLE vouchers ADD COLUMN track_status VARCHAR(12) NULL',
                'ALTER TABLE vouchers ADD COLUMN track_text VARCHAR(255) NULL',
                'ALTER TABLE vouchers ADD COLUMN track_at DATETIME NULL',
                'ALTER TABLE vouchers ADD COLUMN tracked_at DATETIME NULL',
                'ALTER TABLE vouchers ADD COLUMN track_error VARCHAR(255) NULL',
                'ALTER TABLE vouchers ADD COLUMN delivered_at DATETIME NULL',
                'ALTER TABLE vouchers ADD COLUMN track_note VARCHAR(255) NULL',
                'ALTER TABLE vouchers ADD COLUMN track_ack DATETIME NULL',
                // Συμφωνία αντικαταβολών: τι απέδωσε ο μεταφορέας για κάθε voucher
                'ALTER TABLE vouchers ADD COLUMN cod_paid DECIMAL(12,2) NULL',
                'ALTER TABLE vouchers ADD COLUMN cod_paid_on DATE NULL',
                'ALTER TABLE vouchers ADD COLUMN cod_import INTEGER NULL',
                'CREATE INDEX ix_vouchers_track ON vouchers (tenant_id, status, track_status)',
                'CREATE INDEX ix_vouchers_number ON vouchers (tenant_id, number)',
                "CREATE TABLE cod_imports (
                    id $pk, tenant_id INTEGER NOT NULL DEFAULT 1, carrier VARCHAR(20) NULL, filename VARCHAR(200) NULL, paid_on DATE NULL, n_lines INTEGER NOT NULL DEFAULT 0,
                    n_ok INTEGER NOT NULL DEFAULT 0, total DECIMAL(12,2) NOT NULL DEFAULT 0, diff DECIMAL(12,2) NOT NULL DEFAULT 0, note VARCHAR(255) NULL,
                    created_by INTEGER NULL, created_at DATETIME NOT NULL)",
                'CREATE INDEX ix_cod_imports ON cod_imports (tenant_id, created_at)',
                "CREATE TABLE cod_lines (
                    id $pk, tenant_id INTEGER NOT NULL DEFAULT 1, import_id INTEGER NOT NULL, row_no INTEGER NOT NULL DEFAULT 0, number VARCHAR(60) NOT NULL,
                    amount DECIMAL(12,2) NOT NULL DEFAULT 0, paid_on DATE NULL, voucher_id INTEGER NULL, findoc BIGINT NULL, expected DECIMAL(12,2) NULL,
                    result VARCHAR(10) NOT NULL DEFAULT 'unknown', note VARCHAR(255) NULL)",
                'CREATE INDEX ix_cod_lines ON cod_lines (tenant_id, import_id)',
                'CREATE INDEX ix_cod_lines_voucher ON cod_lines (tenant_id, voucher_id)',
                [self::class, 'shippingPerms'],
            ],
            34 => [
                // Microsoft 365: σύνδεση χρήστη με λογαριασμό Entra (object ID), UPN και email
                'ALTER TABLE users ADD COLUMN ms_oid VARCHAR(64) NULL',
                'ALTER TABLE users ADD COLUMN ms_upn VARCHAR(150) NULL',
                'ALTER TABLE users ADD COLUMN email VARCHAR(150) NULL',
                'CREATE INDEX ix_users_ms_oid ON users (tenant_id, ms_oid)',
            ],
            35 => [
                // Πρόσθετα πεδία κεφαλίδας από το SoftOne (κλειδιά στο sync.extra_keys), π.χ. custom πεδία CCC… για την επεξεργασία παραγγελιών
                'ALTER TABLE orders ADD COLUMN extra TEXT NULL',
            ],
            36 => [
                // Ιστορικό αδειών: τύπος αλλαγής (αναβάθμιση/υποβάθμιση/…), τι άλλαξε, modules
                'ALTER TABLE license_log ADD COLUMN kind VARCHAR(12) NULL',
                'ALTER TABLE license_log ADD COLUMN changes TEXT NULL',
            ],
            37 => [
                // Εκτέλεση με πολλούς pickers: ποιος έχει ανοιχτή ποια παραγγελία (παλμός οθόνης)
                "CREATE TABLE exec_presence (id $pk, tenant_id INTEGER NOT NULL DEFAULT 1, user_id INTEGER NOT NULL, batch_id INTEGER NOT NULL, findoc BIGINT NULL, seen_at DATETIME NOT NULL)",
                'CREATE INDEX ix_exec_presence ON exec_presence (tenant_id, batch_id, seen_at)',
            ],
        ];
    }

    /** Παραλαβή: σε όσους κάνουν ήδη picking ή διαχείριση. */
    public static function receivePerms(Db $db): void
    {
        foreach ($db->pdo->query('SELECT tenant_id, code, perms FROM roles')->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $p = (array) (json_decode((string) $r['perms'], true) ?: []);
            if (in_array('*', $p, true)) {
                continue;
            }
            $add = in_array('batches.view_all', $p, true) ? ['receive.run', 'receive.send'] : (in_array('picking.run', $p, true) ? ['receive.run'] : []);
            if ($add && array_diff($add, $p)) {
                $db->pdo->prepare('UPDATE roles SET perms = ? WHERE tenant_id = ? AND code = ?')->execute([json_encode(array_values(array_unique(array_merge($p, $add)))), $r['tenant_id'], $r['code']]);
            }
        }
    }

    /** Migration 33: παρακολούθηση αποστολών σε όσους εκτελούν· ετικέτες ραφιών στους υπεύθυνους. */
    public static function shippingPerms(Db $db): void
    {
        foreach ($db->pdo->query('SELECT tenant_id, code, perms FROM roles')->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $p = (array) (json_decode((string) $r['perms'], true) ?: []);
            if (in_array('*', $p, true)) {
                continue;
            }
            $add = array_merge(in_array('execute.run', $p, true) || in_array('batches.view_all', $p, true) ? ['shipments.view'] : [], in_array('batches.view_all', $p, true) ? ['labels.print'] : []);
            if ($add && array_diff($add, $p)) {
                $db->pdo->prepare('UPDATE roles SET perms = ? WHERE tenant_id = ? AND code = ?')->execute([json_encode(array_values(array_unique(array_merge($p, $add)))), $r['tenant_id'], $r['code']]);
            }
        }
    }

    public static function migrate(Db $db): void
    {
        Tenant::unguarded(static fn() => self::run($db));
    }

    private static function run(Db $db): void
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
                    if (is_array($sql)) {
                        $sql($db);
                        continue;
                    }
                    if ($db->driver === 'mysql' && preg_match('/^\s*CREATE TABLE/i', $sql)) {
                        $sql .= ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
                    }
                    $db->pdo->exec($sql);
                }
                // Έκδοση σχήματος: κοινή για όλα τα tenants (tenant_id 0 μετά το migration 16)
                $db->pdo->prepare("DELETE FROM settings WHERE k = '_schema'")->execute();
                $n >= 16
                    ? $db->pdo->prepare("INSERT INTO settings (tenant_id, k, v) VALUES (0, '_schema', ?)")->execute([(string) $n])
                    : $db->pdo->prepare("INSERT INTO settings (k, v) VALUES ('_schema', ?)")->execute([(string) $n]);
            });
        }
    }

    /**
     * Migration 16: στήλη tenant_id σε κάθε πίνακα πελάτη (υπάρχοντα δεδομένα → tenant 1) και μοναδικότητα ανά tenant.
     * Ο tenant 1 γίνεται ο super admin tenant (διαχείριση tenants και έκδοση αδειών).
     */
    /** Migration 30: το ενιαίο ai.use γίνεται δικαίωμα ανά λειτουργία AI (ρόλοι και εξαιρέσεις χρηστών, όλων των tenants). */
    /** Migration 31: παραγωγικότητα ομάδας και απογραφή στους υπεύθυνους· καταμέτρηση στους picker. */
    public static function teamCountPerms(Db $db): void
    {
        foreach ($db->pdo->query('SELECT tenant_id, code, perms FROM roles')->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $p = (array) (json_decode((string) $r['perms'], true) ?: []);
            if (in_array('*', $p, true)) {
                continue;
            }
            $add = in_array('batches.view_all', $p, true) ? ['team.view', 'counts.run', 'counts.manage'] : (in_array('picking.run', $p, true) ? ['counts.run'] : []);
            if ($add && array_diff($add, $p)) {
                $db->pdo->prepare('UPDATE roles SET perms = ? WHERE tenant_id = ? AND code = ?')->execute([json_encode(array_values(array_unique(array_merge($p, $add)))), $r['tenant_id'], $r['code']]);
            }
        }
    }

    public static function splitAiPerms(Db $db): void
    {
        $feat = ['ai.assistant', 'ai.flags', 'ai.address', 'ai.batch', 'ai.shortage', 'ai.stock', 'ai.daily', 'ai.outbox'];
        foreach ($db->pdo->query('SELECT tenant_id, code, perms FROM roles')->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $p = json_decode((string) $r['perms'], true);
            if (!is_array($p) || !in_array('ai.use', $p, true)) {
                continue;
            }
            $p = array_values(array_unique(array_merge(array_diff($p, ['ai.use']), $feat)));
            $db->pdo->prepare('UPDATE roles SET perms = ? WHERE tenant_id = ? AND code = ?')->execute([json_encode($p), $r['tenant_id'], $r['code']]);
        }
        foreach ($db->pdo->query("SELECT id, perms FROM users WHERE perms LIKE '%ai.use%'")->fetchAll(\PDO::FETCH_ASSOC) as $u) {
            $p = json_decode((string) $u['perms'], true);
            if (!is_array($p) || !array_key_exists('ai.use', $p)) {
                continue;
            }
            $v = (bool) $p['ai.use'];
            unset($p['ai.use']);
            foreach ($feat as $f) {
                $p[$f] = $v;
            }
            $db->pdo->prepare('UPDATE users SET perms = ? WHERE id = ?')->execute([json_encode($p), $u['id']]);
        }
    }

    /** Migration 21: prices.view σε κάθε υπάρχοντα ρόλο (όλων των tenants). */
    public static function grantPricesView(Db $db): void
    {
        foreach ($db->pdo->query('SELECT tenant_id, code, perms FROM roles')->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $p = json_decode((string) $r['perms'], true);
            if (!is_array($p) || in_array('*', $p, true) || in_array('prices.view', $p, true)) {
                continue;
            }
            $p[] = 'prices.view';
            $db->pdo->prepare('UPDATE roles SET perms = ? WHERE tenant_id = ? AND code = ?')->execute([json_encode(array_values($p)), $r['tenant_id'], $r['code']]);
        }
    }

    public static function tenantize(Db $db): void
    {
        // πίνακας => [αλλαγή ορισμού στήλης (SQLite), νέο κλειδί]
        $keys = [
            'settings' => ['k VARCHAR(100) PRIMARY KEY', 'k VARCHAR(100) NOT NULL', 'PRIMARY KEY (tenant_id, k)'],
            'users' => ['username VARCHAR(60) NOT NULL UNIQUE', 'username VARCHAR(60) NOT NULL', 'UNIQUE (tenant_id, username)'],
            'orders' => ['findoc BIGINT PRIMARY KEY', 'findoc BIGINT NOT NULL', 'PRIMARY KEY (tenant_id, findoc)'],
            'order_lines' => ['UNIQUE (findoc, mtrlines)', 'UNIQUE (tenant_id, findoc, mtrlines)', null],
            'stock' => ['mtrl BIGINT PRIMARY KEY', 'mtrl BIGINT NOT NULL', 'PRIMARY KEY (tenant_id, mtrl)'],
            'batches' => ['code VARCHAR(30) NOT NULL UNIQUE', 'code VARCHAR(30) NOT NULL', 'UNIQUE (tenant_id, code)'],
            'roles' => ['code VARCHAR(30) PRIMARY KEY', 'code VARCHAR(30) NOT NULL', 'PRIMARY KEY (tenant_id, code)'],
            'terminals' => ['device VARCHAR(64) NOT NULL UNIQUE', 'device VARCHAR(64) NOT NULL', 'UNIQUE (tenant_id, device)'],
        ];
        foreach (array_slice(Tenant::SCOPED, 0, 15) as $t) {
            $k = $keys[$t] ?? null;
            if ($db->driver === 'mysql') {
                $db->pdo->exec("ALTER TABLE $t ADD COLUMN tenant_id INT NOT NULL DEFAULT 1 FIRST");
                if ($k) {
                    $pk = str_starts_with((string) ($k[2] ?? $k[1]), 'PRIMARY');
                    $alter = [];
                    foreach ($db->all("SHOW INDEX FROM $t WHERE Non_unique = 0") as $ix) {
                        $name = $ix['Key_name'];
                        if ($name === 'PRIMARY' ? $pk : true) {
                            $alter[$name] = $name === 'PRIMARY' ? 'DROP PRIMARY KEY' : "DROP INDEX `$name`";
                        }
                    }
                    $new = $k[2] ?? $k[1];
                    $alter[] = $pk ? 'ADD ' . $new : 'ADD ' . preg_replace('/^UNIQUE/', 'UNIQUE KEY ux_' . $t . '_tenant', $new);
                    $db->pdo->exec("ALTER TABLE $t " . implode(', ', array_values($alter)));
                }
            } elseif ($k) {
                // SQLite: ανακατασκευή πίνακα με νέο ορισμό
                $create = (string) $db->value("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = ?", [$t]);
                $idx = $db->column("SELECT sql FROM sqlite_master WHERE type = 'index' AND tbl_name = ? AND sql IS NOT NULL", [$t]);
                if (!str_contains($create, $k[0])) {
                    throw new \RuntimeException("Migration 16: δεν βρέθηκε ο ορισμός «{$k[0]}» στον πίνακα $t.");
                }
                $create = str_replace($k[0], $k[1], $create);
                $create = (string) preg_replace('/^(CREATE TABLE\s+"?' . $t . '"?\s*\()/i', '$1tenant_id INTEGER NOT NULL DEFAULT 1, ', $create);
                if ($k[2]) {
                    $create = (string) preg_replace('/\)\s*$/', ', ' . $k[2] . ')', $create);
                }
                $cols = implode(', ', array_column($db->all("PRAGMA table_info($t)"), 'name'));
                $db->pdo->exec("ALTER TABLE $t RENAME TO {$t}__old");
                $db->pdo->exec($create);
                $db->pdo->exec("INSERT INTO $t ($cols) SELECT $cols FROM {$t}__old");
                $db->pdo->exec("DROP TABLE {$t}__old");
                foreach ($idx as $sql) {
                    $db->pdo->exec($sql);
                }
            } else {
                $db->pdo->exec("ALTER TABLE $t ADD COLUMN tenant_id INTEGER NOT NULL DEFAULT 1");
            }
            if (!$k) {
                $db->pdo->exec("CREATE INDEX ix_{$t}_tenant ON $t (tenant_id)");
            }
        }
        // Ευρετήρια συχνών αναζητήσεων με πρώτο το tenant
        foreach (['ix_orders_status' => 'orders (tenant_id, status, fifo_rank)', 'ix_lines_item' => 'order_lines (tenant_id, item_code)',
            'ix_lines_mtrl' => 'order_lines (tenant_id, mtrl)', 'ix_events_at' => 'events (tenant_id, at)', 'ix_orders_batch' => 'orders (tenant_id, batch_id)'] as $name => $def) {
            $db->pdo->exec($db->driver === 'mysql' ? 'DROP INDEX ' . $name . ' ON ' . strtok($def, ' ') : 'DROP INDEX ' . $name);
            $db->pdo->exec("CREATE INDEX $name ON $def");
        }
        $name = '';
        try {
            $v = $db->pdo->query("SELECT v FROM settings WHERE k = 'app.company_name'")->fetchColumn();
            $name = $v ? (string) json_decode((string) $v, true) : '';
        } catch (\Throwable) {
        }
        $st = $db->pdo->prepare('INSERT INTO tenants (id, code, name, active, is_super, created_at, created_by) VALUES (1, ?, ?, 1, 1, ?, ?)');
        $st->execute(['main', $name !== '' ? $name : 'Κύρια εταιρεία', date('Y-m-d H:i:s'), 'migration']);
    }
    /** Ευρετήρια migration 18: όνομα => [πίνακας, στήλες]. Παλιά ευρετήρια χωρίς tenant_id αντικαθίστανται. */
    public const INDEXES = [
        // Παραγγελίες: καρτέλες/μετρητές ανά κατάσταση, FIFO, ιστορικό εκτελέσεων, ομαδοποιήσεις φίλτρων
        'ix_orders_status'   => ['orders', 'tenant_id, status, fifo_rank'],
        'ix_orders_st_doc'   => ['orders', 'tenant_id, status, findoc'],
        'ix_orders_executed' => ['orders', 'tenant_id, status, executed_at'],
        'ix_orders_courier'  => ['orders', 'tenant_id, status, courier_code'],
        'ix_orders_avail'    => ['orders', 'tenant_id, status, availability'],
        'ix_orders_pay'      => ['orders', 'tenant_id, status, payment_name'],
        'ix_orders_trndate'  => ['orders', 'tenant_id, trndate'],
        'ix_orders_fincode'  => ['orders', 'tenant_id, fincode'],
        'ix_orders_batch'    => ['orders', 'tenant_id, batch_id, status'],
        'ix_orders_seen'     => ['orders', 'tenant_id, seen_at'],
        // Γραμμές: (tenant_id, findoc, mtrlines) υπάρχει ήδη ως UNIQUE
        'ix_lines_item'      => ['order_lines', 'tenant_id, item_code'],
        'ix_lines_mtrl'      => ['order_lines', 'tenant_id, mtrl'],
        'ix_lines_barcode'   => ['order_lines', 'tenant_id, barcode'],
        'ix_lines_category'  => ['order_lines', 'tenant_id, category'],
        // Picking, vouchers, ουρά SoftOne
        'ix_pick_batch'      => ['pick_events', 'tenant_id, batch_id, user_id'],
        'ix_pick_user'       => ['pick_events', 'tenant_id, user_id, at'],
        'ix_pick_line'       => ['pick_events', 'line_id'],
        'ix_vouchers_findoc' => ['vouchers', 'tenant_id, findoc, status'],
        'ix_vouchers_status' => ['vouchers', 'tenant_id, status'],
        'ix_outbox_status'   => ['outbox', 'tenant_id, status, id'],
        'ix_outbox_findoc'   => ['outbox', 'tenant_id, findoc, kind'],
        'ix_outbox_kind'     => ['outbox', 'tenant_id, kind, status'],
        'ix_batches_status'  => ['batches', 'tenant_id, status'],
        // Logs / audit (μεγαλώνουν συνεχώς)
        'ix_soft1_at'        => ['soft1_log', 'tenant_id, at'],
        'ix_soft1_service'   => ['soft1_log', 'tenant_id, service, id'],
        'ix_events_at'       => ['events', 'tenant_id, at'],
        'ix_events_mod'      => ['events', 'tenant_id, module, at'],
        'ix_events_user'     => ['events', 'tenant_id, user_id, at'],
        'ix_events_ref'      => ['events', 'tenant_id, ref'],
        // Συνδέσεις
        'ix_sess_open'       => ['user_sessions', 'tenant_id, ended_at, last_seen'],
        'ix_sess_user'       => ['user_sessions', 'tenant_id, user_id, ended_at'],
        'ix_sess_terminal'   => ['user_sessions', 'tenant_id, terminal_id, ended_at'],
        'ix_users_ws'        => ['users', 'workstation_id'],
        'ix_terminals_ws'    => ['terminals', 'workstation_id'],
        'ix_license_tenant'  => ['license_log', 'for_tenant, id'],
    ];

    /**
     * Διαγραφές σε cascade: γονέας → παιδιά. [παιδί, στήλες παιδιού, γονέας, στήλες γονέα, CASCADE|SET NULL]
     * MySQL: πραγματικά FOREIGN KEY· SQLite: triggers (ίδιο αποτέλεσμα, χωρίς ανακατασκευή πινάκων).
     */
    public const CASCADES = [
        'fk_lines_order'    => ['order_lines', 'tenant_id, findoc', 'orders', 'tenant_id, findoc', 'CASCADE'],
        'fk_vouchers_order' => ['vouchers', 'tenant_id, findoc', 'orders', 'tenant_id, findoc', 'CASCADE'],
        'fk_outbox_order'   => ['outbox', 'tenant_id, findoc', 'orders', 'tenant_id, findoc', 'CASCADE'],
        'fk_pick_line'      => ['pick_events', 'line_id', 'order_lines', 'id', 'CASCADE'],
        'fk_pick_batch'     => ['pick_events', 'batch_id', 'batches', 'id', 'CASCADE'],
        'fk_orders_batch'   => ['orders', 'batch_id', 'batches', 'id', 'SET NULL'],
        'fk_sess_user'      => ['user_sessions', 'user_id', 'users', 'id', 'CASCADE'],
        'fk_sess_terminal'  => ['user_sessions', 'terminal_id', 'terminals', 'id', 'SET NULL'],
        'fk_users_ws'       => ['users', 'workstation_id', 'workstations', 'id', 'SET NULL'],
        'fk_terminals_ws'   => ['terminals', 'workstation_id', 'workstations', 'id', 'SET NULL'],
    ];

    /** Migration 18 (idempotent: ξανατρέχει με ασφάλεια αν διακοπεί στη μέση). */
    /** Migration 23: όσοι ρόλοι βλέπουν όλα τα picking (π.χ. Υπεύθυνος) παίρνουν και τις Ελλείψεις & αποκλίσεις. */
    public static function issuesPerm(Db $db): void
    {
        foreach ($db->pdo->query('SELECT tenant_id, code, perms FROM roles')->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $p = (array) (json_decode((string) $r['perms'], true) ?: []);
            if (in_array('batches.view_all', $p, true) && !in_array('stock.issues', $p, true)) {
                $p[] = 'stock.issues';
                $db->pdo->prepare('UPDATE roles SET perms = ? WHERE tenant_id = ? AND code = ?')->execute([json_encode(array_values($p)), $r['tenant_id'], $r['code']]);
            }
        }
    }

    public static function scale(Db $db): void
    {
        foreach (self::INDEXES as $name => [$table, $cols]) {
            self::index($db, $name, $table, $cols);
        }
        // Ορφανές εγγραφές (χωρίς γονέα) θα μπλόκαραν τα foreign keys: διαγράφονται / αποσυνδέονται πρώτα
        foreach (self::CASCADES as [$child, $cc, $parent, $pc, $on]) {
            $ccs = array_map('trim', explode(',', $cc));
            $pcs = array_map('trim', explode(',', $pc));
            $match = implode(' AND ', array_map(static fn($c, $p) => "p.$p = c.$c", $ccs, $pcs));
            $notNull = implode(' AND ', array_map(static fn($c) => "c.$c IS NOT NULL", $ccs));
            $orphan = "$notNull AND NOT EXISTS (SELECT 1 FROM $parent p WHERE $match)";
            $last = end($ccs);
            $db->pdo->exec($on === 'CASCADE'
                ? ($db->driver === 'mysql' ? "DELETE c FROM $child c WHERE $orphan" : "DELETE FROM $child AS c WHERE $orphan")
                : ($db->driver === 'mysql' ? "UPDATE $child c SET c.$last = NULL WHERE $orphan" : "UPDATE $child AS c SET $last = NULL WHERE $orphan"));
        }
        $db->driver === 'mysql' ? self::foreignKeys($db) : self::triggers($db);
    }

    private static function hasIndex(Db $db, string $table, string $name): bool
    {
        return $db->driver === 'mysql'
            ? (int) $db->value('SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?', [$table, $name]) > 0
            : (int) $db->value("SELECT COUNT(*) FROM sqlite_master WHERE type = 'index' AND name = ?", [$name]) > 0;
    }

    /** Δημιουργεί (ή ξαναφτιάχνει αν άλλαξαν οι στήλες) ένα ευρετήριο. */
    public static function index(Db $db, string $name, string $table, string $cols): void
    {
        $want = str_replace(' ', '', $cols);
        if (self::hasIndex($db, $table, $name)) {
            $have = $db->driver === 'mysql'
                ? implode(',', $db->column('SELECT column_name FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ? ORDER BY seq_in_index', [$table, $name]))
                : implode(',', array_column($db->all("PRAGMA index_info($name)"), 'name'));
            if (strcasecmp($have, $want) === 0) {
                return;
            }
            $db->pdo->exec($db->driver === 'mysql' ? "DROP INDEX $name ON $table" : "DROP INDEX $name");
        }
        $db->pdo->exec("CREATE INDEX $name ON $table ($cols)");
    }

    private static function foreignKeys(Db $db): void
    {
        foreach (self::CASCADES as $name => [$child, $cc, $parent, $pc, $on]) {
            $exists = (int) $db->value("SELECT COUNT(*) FROM information_schema.table_constraints WHERE constraint_schema = DATABASE() AND table_name = ? AND constraint_name = ? AND constraint_type = 'FOREIGN KEY'", [$child, $name]);
            if (!$exists) {
                $db->pdo->exec("ALTER TABLE $child ADD CONSTRAINT $name FOREIGN KEY ($cc) REFERENCES $parent ($pc) ON DELETE $on");
            }
        }
    }

    private static function triggers(Db $db): void
    {
        $by = [];
        foreach (self::CASCADES as [$child, $cc, $parent, $pc, $on]) {
            $ccs = array_map('trim', explode(',', $cc));
            $pcs = array_map('trim', explode(',', $pc));
            $where = implode(' AND ', array_map(static fn($c, $p) => "$c = OLD.$p", $ccs, $pcs));
            $by[$parent][] = $on === 'CASCADE' ? "DELETE FROM $child WHERE $where;" : 'UPDATE ' . $child . ' SET ' . end($ccs) . " = NULL WHERE $where;";
        }
        foreach ($by as $parent => $stmts) {
            $db->pdo->exec("DROP TRIGGER IF EXISTS trg_{$parent}_cascade");
            $db->pdo->exec("CREATE TRIGGER trg_{$parent}_cascade AFTER DELETE ON $parent FOR EACH ROW BEGIN " . implode(' ', $stmts) . ' END');
        }
    }
}
