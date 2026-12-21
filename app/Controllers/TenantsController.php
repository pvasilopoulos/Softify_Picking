<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\LicenseIssuer;
use App\Core\Tenant;
use App\Services\LicenseChange;
use App\Services\Tenants;

/** Εταιρείες (tenants) — μόνο ο super admin. */
final class TenantsController
{
    private static function guard(): void
    {
        if (!Tenants::allowed()) {
            abort(403, 'Η διαχείριση εταιρειών γίνεται μόνο από την εταιρεία super admin.');
        }
    }

    public function index(): string
    {
        self::guard();
        $old = $_SESSION['tenant_old'] ?? [];
        unset($_SESSION['tenant_old']);
        $issued = $_SESSION['tenant_issued'] ?? null;
        unset($_SESSION['tenant_issued']);
        $tenants = Tenants::overview();
        return view('tenants/index', ['title' => 'Εταιρείες', 'nav' => 'tenants', 'tenants' => $tenants, 'matrix' => LicenseChange::matrix(array_column($tenants, 'id')), 'access' => \App\Services\TenantAccess::all(), 'old' => $old, 'issued' => $issued,
            'issuer' => ['available' => LicenseIssuer::available(), 'unlocked' => LicenseIssuer::unlocked(), 'minutes' => LicenseIssuer::minutesLeft()]]);
    }

    public function create(): never
    {
        self::guard();
        $in = array_intersect_key($_POST, array_flip(['code', 'name', 'admin_user', 'admin_name', 'admin_password', 'note']));
        $r = Tenants::create($in);
        if (!$r['ok']) {
            unset($in['admin_password']);
            $_SESSION['tenant_old'] = $in;
            flash('error', $r['error']);
            redirect('/tenants#new');
        }
        flash('success', 'Η εταιρεία δημιουργήθηκε. Ο διαχειριστής της συνδέεται με κωδικό εταιρείας «' . $in['code'] . '» και αλλάζει κωδικό στην πρώτη σύνδεση.');
        redirect('/tenants#t' . $r['id']);
    }

    public function update(string $id): never
    {
        self::guard();
        $in = array_intersect_key($_POST, array_flip(['code', 'name', 'note', 'active']));
        if (!isset($in['active']) && input('toggle') === null) {
            $in['active'] = 0;
        }
        if (input('toggle') !== null) {
            $in = ['active' => (int) input('toggle')] + (\App\Core\Tenant::find((int) $id) ?? []);
        }
        $err = Tenants::update((int) $id, $in);
        flash($err ? 'error' : 'success', $err ?? 'Αποθηκεύτηκε.');
        redirect('/tenants#t' . (int) $id);
    }

    public function brand(string $id): never
    {
        self::guard();
        if (!\App\Core\Tenant::find((int) $id)) {
            abort(404);
        }
        $err = \App\Core\Tenant::as((int) $id, static fn() => \App\Core\Brand::save($_POST, $_FILES['brand_logo'] ?? null));
        flash($err ? 'error' : 'success', $err ?? 'Η εμφάνιση της εταιρείας αποθηκεύτηκε.');
        redirect('/tenants#t' . (int) $id);
    }

    public function password(string $id): never
    {
        self::guard();
        $err = Tenants::setPassword((int) $id, (int) input('user_id', 0), (string) input('password', ''), (string) input('password2', ''), (bool) input('must_change'), (string) input('pin', ''), (string) input('pin2', ''));
        flash($err ? 'error' : 'success', $err ?? 'Τα στοιχεία σύνδεσης άλλαξαν· οι ανοιχτές συνδέσεις του χρήστη έκλεισαν.');
        redirect('/tenants#t' . (int) $id);
    }

    public function userActive(string $id, string $user): never
    {
        self::guard();
        $on = (bool) input('active');
        $err = Tenants::setUserActive((int) $id, (int) $user, $on);
        flash($err ? 'error' : 'success', $err ?? ($on ? 'Ο χρήστης ενεργοποιήθηκε.' : 'Ο χρήστης απενεργοποιήθηκε και αποσυνδέθηκε.'));
        redirect('/tenants#t' . (int) $id);
    }

    /* ---- Ρόλοι & δικαιώματα άλλης εταιρείας (ίδια σελίδα με /roles, μέσα στο scope της εταιρείας) ---- */

    private static function roleCtrl(int $id): SecurityController
    {
        self::guard();
        if (!Tenant::find($id)) {
            abort(404);
        }
        $c = new SecurityController();
        $c->base = '/tenants/' . $id . '/roles';
        $c->back = '/tenants#t' . $id;
        return $c;
    }

    public function role(string $id, ?string $code = null): string
    {
        $c = self::roleCtrl((int) $id);
        $data = Tenant::as((int) $id, static fn() => $c->roleData($code));
        return view('security/role', $data + ['nav' => 'tenants', 'base' => $c->base, 'back' => $c->back, 'tenantName' => Tenant::find((int) $id)['name']]);
    }

    public function roleNew(string $id): string
    {
        return $this->role($id);
    }

    public function roleSave(string $id): never
    {
        $c = self::roleCtrl((int) $id);
        redirect(Tenant::as((int) $id, static fn() => $c->saveRoleTo()));
    }

    public function roleDelete(string $id, string $code): never
    {
        $c = self::roleCtrl((int) $id);
        redirect(Tenant::as((int) $id, static fn() => $c->deleteRoleTo($code)));
    }

    /* ---- Πρόσβαση χρήστη σε πολλές εταιρείες ---- */

    public function accessSave(): never
    {
        self::guard();
        [$ht, $hu] = array_map('intval', explode(':', (string) input('user', '0:0')) + [0, 0]);
        $err = \App\Services\TenantAccess::grant($ht, $hu, (int) input('target', 0), (string) input('role', ''));
        flash($err ? 'error' : 'success', $err ?? 'Η πρόσβαση αποθηκεύτηκε· ο χρήστης αλλάζει εταιρεία από το μενού του (κάτω αριστερά).');
        redirect('/tenants#access');
    }

    public function accessDelete(string $id): never
    {
        self::guard();
        $err = \App\Services\TenantAccess::revoke((int) $id);
        flash($err ? 'error' : 'success', $err ?? 'Η πρόσβαση αφαιρέθηκε και ο χρήστης αποσυνδέθηκε από εκείνη την εταιρεία.');
        redirect('/tenants#access');
    }

    public function userRole(string $id, string $user): never
    {
        self::guard();
        $err = Tenants::setUserRole((int) $id, (int) $user, (string) input('role', ''));
        flash($err ? 'error' : 'success', $err ?? 'Ο ρόλος του χρήστη άλλαξε.');
        redirect('/tenants#t' . (int) $id);
    }

    public function logo(string $id): never
    {
        self::guard();
        \App\Core\Tenant::as((int) $id, static fn() => \App\Core\Brand::serveLogo());
    }

    /** Άδεια εταιρείας: τρέχουσα, αλλαγή (με «Τι αλλάζει»), ιστορικό, επαναφορά. */
    public function licensePage(string $id): string
    {
        self::guard();
        $id = (int) $id;
        $t = Tenant::find($id) ?? abort(404, 'Δεν βρέθηκε η εταιρεία.');
        $info = Tenant::as($id, static fn() => \App\Core\License::info());
        $cur = LicenseChange::current($info);
        $hist = LicenseChange::tenantHistory($id);
        $preview = $_SESSION['tenant_lic_preview'] ?? null;
        unset($_SESSION['tenant_lic_preview']);
        if ($preview && (int) $preview['id'] !== $id) {
            $preview = null;
        }
        $issued = $_SESSION['tenant_issued'] ?? null;
        unset($_SESSION['tenant_issued']);
        $restore = null;
        if ($from = (int) ($_GET['from'] ?? 0)) {
            foreach ($hist as $h) {
                if ($h['id'] === $from) {
                    $restore = $h;
                }
            }
        }
        // Τιμές φόρμας: προεπισκόπηση → επαναφορά → τρέχουσα άδεια → προεπιλογές νέας
        $vals = $preview['vals'] ?? ($restore ? LicenseChange::formValues(LicenseChange::asData($restore)) + ['restore' => (string) $restore['id']]
            : ($cur ? LicenseChange::formValues($cur) : ['users' => '5', 'terminals' => '6', 'named' => '0', 'expires' => date('Y-m-d', strtotime('+1 year')), 'modules_limit' => '1', 'modules' => array_keys(\App\Core\Modules::all())]));
        return view('tenants/license', ['title' => 'Άδεια · ' . $t['name'], 'nav' => 'tenants', 't' => $t, 'info' => $info, 'cur' => $cur, 'hist' => $hist,
            'preview' => $preview, 'issued' => $issued && (int) $issued['id'] === $id ? $issued : null, 'vals' => $vals, 'restore' => $restore,
            'mods' => LicenseChange::matrix([$id])[$id], 'unlocked' => LicenseIssuer::unlocked(), 'available' => LicenseIssuer::available(), 'minutes' => LicenseIssuer::minutesLeft()]);
    }

    /** Βήμα 1: «Τι αλλάζει» (χωρίς έκδοση). Βήμα 2 (step=issue): έκδοση και εγκατάσταση. */
    public function license(string $id): never
    {
        self::guard();
        $id = (int) $id;
        if (input('step') === 'issue') {
            $r = Tenants::license($id, $_POST);
            if (!$r['ok']) {
                flash('error', $r['error']);
                redirect('/tenants/' . $id . '/license');
            }
            $_SESSION['tenant_issued'] = ['id' => $id, 'key' => $r['key'], 'kind' => $r['kind'], 'changes' => $r['changes']];
            flash('success', (LicenseChange::KINDS[$r['kind']][0] ?? 'Έκδοση') . ': η άδεια εκδόθηκε και εγκαταστάθηκε στην εταιρεία.');
            redirect('/tenants/' . $id . '/license');
        }
        $p = Tenants::licensePreview($id, $_POST);
        if (!$p['ok']) {
            flash('error', $p['error']);
        }
        $_SESSION['tenant_lic_preview'] = $p + ['id' => $id];
        redirect('/tenants/' . $id . '/license' . ($p['ok'] ? '#preview' : ''));
    }
}
