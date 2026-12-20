<?php
declare(strict_types=1);

namespace App\Soft1;

/**
 * Σύμβαση επικοινωνίας με το SoftOne.
 *
 * pendingOrders(): γραμμές εκκρεμών παραγγελιών από Custom SQL (service SqlData), μία γραμμή ανά MTRLINES,
 * με τα πεδία: FINDOC, FINCODE, SERIES, TRNDATE, TRDR, CUST_CODE, CUST_NAME, PHONE, SHIP_ADDRESS, SHIP_CITY, SHIP_ZIP,
 * COURIER_CODE, COURIER_NAME, PAYMENT_NAME, PRIORITY, COMMENTS, MTRLINES, LINENUM, MTRL, ITEM_CODE, ITEM_NAME,
 * BARCODE, MODEL_CODE, COLOR_NAME, SIZE_NAME, SIZE_SORT, BIN (θέση είδους· στη μορφή HEADER / DETAILS το ItemPosition), IMAGE_URL, QTY_ORDERED, QTY_OPEN, PRICE, LINEVAL, STOCK.
 * Προαιρετικά: COD_AMOUNT (ποσό αντικαταβολής), LOCKER_ID (locker BOX NOW / σημείο παραλαβής), EMAIL, CATEGORY_NAME (κατηγορία είδους, για φίλτρα).
 */
interface Client
{
    /** @return list<array<string,mixed>> */
    public function pendingOrders(): array;

    /**
     * Ανοιχτές παραγγελίες σε προμηθευτή (ή μία, με $findoc): γραμμές με FINDOC, FINCODE, TRNDATE, TRDR, SUPPLIER_NAME,
     * MTRLINES, MTRL, MTRDIM1-3, ITEM_CODE, ITEM_NAME, BARCODE, COLOR_NAME, SIZE_NAME, BIN, QTY_ORDERED, QTY_OPEN (ή μορφή HEADER / DETAILS).
     * @return list<array<string,mixed>>
     */
    public function purchaseOrders(?int $findoc = null): array;

    /**
     * Δημιουργία παραστατικού (setData). @return array{id:string, fincode?:string}
     * @throws Soft1Exception
     */
    public function setData(string $object, array $data, ?string $key = null): array;

    /**
     * PDF του παραστατικού (απόδειξη / τιμολόγιο) με τη φόρμα εκτύπωσης του SoftOne.
     * @return string περιεχόμενο PDF
     * @throws Soft1Exception
     */
    public function printDoc(string $object, string $key): string;

    /**
     * Απόθεμα ανά είδος από ξεχωριστή υπηρεσία (αν έχει οριστεί)· null = το απόθεμα έρχεται με τις παραγγελίες (στήλη STOCK).
     * @return array<int,float>|null  MTRL => διαθέσιμη ποσότητα
     */
    public function stock(): ?array;

    /**
     * Εικόνα είδους από το SoftOne (αποθηκευμένη ως binary): custom υπηρεσία «image» που επιστρέφει base64.
     * @return string|null τα bytes της εικόνας· null αν δεν υπάρχει υπηρεσία ή εικόνα
     */
    public function itemImage(int $mtrl): ?string;

    /** Υπάρχει υπηρεσία εικόνων; */
    public function hasImages(): bool;

    /**
     * Σειρές παραστατικών ενός object (π.χ. ITEDOC), για επιλογή στις ρυθμίσεις.
     * @return list<array<string,mixed>> γραμμές με SERIES / CODE και NAME
     * @throws Soft1Exception
     */
    public function series(string $object, ?int $sosource): array;

    /** @return array{ok:bool, message:string, companies?:array} */
    public function test(): array;

    public function mode(): string;

    /** Τρόπος κλήσης: «custom» (δικές μας υπηρεσίες) ή «standard» (setData). */
    public function api(): string;
}
