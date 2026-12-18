<?php
// Αντιγράψτε σε config/config.php και συμπληρώστε. Το config.php δεν μπαίνει σε git.
return [
    'app' => [
        'name'     => 'Softify Picking',
        'timezone' => 'Europe/Athens',
        'debug'    => true,
    ],

    // Βάση: 'mysql' (MySQL 8 / MariaDB 10.6+, προτεινόμενο) ή 'sqlite' (μόνο για δοκιμές). Βλ. docs/PLESK.md
    'db' => [
        'driver' => 'mysql',
        'sqlite' => __DIR__ . '/../storage/app.sqlite',
        'mysql'  => ['host' => '127.0.0.1', 'port' => 3306, 'database' => 'mys_picking', 'username' => 'mys', 'password' => ''],
    ],

    // SoftOne Web Services
    'soft1' => [
        'mode'     => 'demo',            // 'demo' = δοκιμαστικά δεδομένα, 'live' = πραγματικό SoftOne
        'url'      => 'https://XXXX.oncloud.gr/s1services',
        'username' => '',
        'password' => '',                // μόνο εδώ — ποτέ σε chat ή email
        'appId'    => '',
        'company'  => 1000,
        'branch'   => 1000,
        'module'   => 0,
        'refid'    => 1,
        'timeout'  => 30,

        // Custom SQL (SqlData) που επιστρέφει μία γραμμή ανά γραμμή εκκρεμούς παραγγελίας
        'pending_sql'  => 'PickingPendingOrders',
        'api'          => 'custom',          // custom: Login + custom υπηρεσίες · standard: SqlData / setData
        'auth'         => 'login',           // login: μόνο Login για το clientID · authenticate: Login + Authenticate
        'endpoints'    => ['orders' => '', 'convert' => '', 'print' => '', 'stock' => ''],

        // Εκτέλεση: νέο παραστατικό που «διαβάζει» την παραγγελία
        'execute' => [
            'object' => 'SALDOC',
            'series' => 7021,
            'header' => [],              // επιπλέον σταθερά πεδία FINDOC, π.χ. ['WHOUSE' => 1000]
        ],
    ],
];
