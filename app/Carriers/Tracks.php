<?php
declare(strict_types=1);

namespace App\Carriers;

/**
 * Μεταφορέας με παρακολούθηση αποστολής μέσω API.
 *
 * Κατάσταση (status), κοινή για όλους τους μεταφορείς:
 *   created   — καταχωρήθηκε, δεν έχει παραληφθεί ακόμη από τον μεταφορέα
 *   transit   — σε μεταφορά (παραλήφθηκε, σε κέντρο διαλογής, μεταφόρτωση)
 *   out       — βγήκε για παράδοση σήμερα
 *   locker    — περιμένει σε locker / σημείο παραλαβής
 *   failed    — ανεπιτυχής απόπειρα (απών, λάθος διεύθυνση, άρνηση) ή θέλει ενέργεια
 *   returning — επιστρέφει στον αποστολέα
 *   returned  — επεστράφη στον αποστολέα
 *   delivered — παραδόθηκε
 *   cancelled — ακυρώθηκε στον μεταφορέα
 *   unknown   — δεν αναγνωρίστηκε η απάντηση
 */
interface Tracks
{
    /**
     * $voucher: γραμμή του πίνακα vouchers (number, parcel_numbers, ext_id, carrier, …).
     * @return array{status:string, text:string, at:?string, events?:list<array{at:?string, text:string, place?:string}>}
     *   text: η τελευταία περιγραφή του μεταφορέα (όπως τη δίνει), at: ώρα τελευταίου γεγονότος 'Y-m-d H:i:s' ή null.
     * @throws CarrierException αν η κλήση αποτύχει (λάθος στοιχεία, άγνωστο voucher, δίκτυο).
     */
    public function track(array $voucher): array;
}
