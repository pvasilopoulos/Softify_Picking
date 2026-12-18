<?php
declare(strict_types=1);

namespace App\Carriers;

interface Carrier
{
    /**
     * Έκδοση voucher. $shipment: findoc, ref, name, phone, email, address, city, zip, country, cod, value, parcels, weight, locker, comments
     * @return array{number:string, parcels:list<string>, test:bool, ext_id?:string}
     */
    public function create(array $shipment): array;

    /** Ακύρωση voucher στον μεταφορέα. $voucher: γραμμή του πίνακα vouchers με parcel_list. */
    public function cancel(array $voucher): void;

    /** Ετικέτες του μεταφορέα για ένα ή περισσότερα voucher (λίστα αρχείων PDF). */
    public function labels(array $vouchers): array;

    /** Έλεγχος σύνδεσης χωρίς δημιουργία αποστολής· επιστρέφει μήνυμα επιτυχίας. */
    public function test(): string;
}
