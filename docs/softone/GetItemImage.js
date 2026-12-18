/*
 * Softify Picking — Web Service SoftOne: εικόνα είδους (binary → base64)
 *
 * Βάλτε τη συνάρτηση στο ίδιο script με το GetOrdersPicking (π.χ. «Softify.API»).
 * Διαδρομή για την εφαρμογή (Ρυθμίσεις → SoftOne → Εικόνες ειδών):  JS/Softify.API/GetItemImage
 *
 * Είσοδος:  { "MTRL": 27774 }                (το βασικό είδος, όχι η παραλλαγή)
 * Έξοδος:   { "success": true, "MTRL": 27774, "image": "<base64>" }
 *           { "success": true, "MTRL": 27774, "image": "" }      ← δεν υπάρχει εικόνα
 *
 * Η μετατροπή σε base64 γίνεται μέσα στον SQL Server (xs:base64Binary), οπότε το script
 * δεν χρειάζεται να διαχειριστεί binary.
 *
 * ΠΡΙΝ ΤΟ ΧΡΗΣΙΜΟΠΟΙΗΣΕΤΕ: ελέγξτε στη βάση σας σε ποιον πίνακα/στήλη είναι η εικόνα
 * (δείτε το «Έλεγχος» στο τέλος) και, αν χρειάζεται, αλλάξτε τις σταθερές παρακάτω.
 */

// --- Πού είναι αποθηκευμένη η εικόνα του είδους ---
var IMG_TABLE = "XTRDOCDATA";   // πίνακας συνημμένων / εικόνων
var IMG_DATA  = "SODATA";       // στήλη με το binary (varbinary / image)
var IMG_KEY   = "REFOBJID";     // στήλη με το MTRL του είδους
var IMG_WHERE = "D.SOSOURCE = 51"; // μόνο εγγραφές ειδών (51 = Είδη αποθήκης)· «D.» = ο πίνακας εικόνων
var IMG_ORDER = "LINENUM";      // αν υπάρχουν πολλές εικόνες, παίρνουμε την πρώτη

function GetItemImage(obj) {
    try {
        var mtrl = parseInt(obj && obj.MTRL, 10);
        if (!(mtrl > 0)) {
            return { success: false, error: "Λείπει ή είναι λάθος το MTRL." };
        }

        var sql =
            "SELECT TOP 1 " +
            "  CAST('' AS XML).value('xs:base64Binary(sql:column(\"V.BIN\"))', 'varchar(max)') AS IMG " +
            "FROM " + IMG_TABLE + " D " +
            // Η στήλη είναι τύπου image: πρώτα σε varbinary(max), αλλιώς το sql:column() δεν τη δέχεται
            "CROSS APPLY (SELECT CAST(D." + IMG_DATA + " AS varbinary(max)) AS BIN) V " +
            "WHERE D." + IMG_KEY + " = " + mtrl +
            "  AND " + IMG_WHERE + " " +
            "  AND D." + IMG_DATA + " IS NOT NULL " +
            "ORDER BY D." + IMG_ORDER;

        var ds = X.GETSQLDATASET(sql, null);
        var img = "";
        if (ds && ds.RECORDCOUNT > 0) {
            ds.FIRST;
            img = ds.IMG ? String(ds.IMG) : "";
        }
        return { success: true, MTRL: mtrl, image: img };
    } catch (e) {
        return { success: false, error: String(e && e.message ? e.message : e) };
    }
}

/*
 * ---- Έλεγχος (τρέξτε στον SQL Server, π.χ. SSMS) ----
 *
 * 1) Υπάρχουν εικόνες ειδών στον XTRDOCDATA; (βάλτε ένα MTRL που ξέρετε ότι έχει εικόνα)
 *
 *    SELECT TOP 5 SOSOURCE, REFOBJID, LINENUM, DATALENGTH(SODATA) AS BYTES
 *    FROM XTRDOCDATA WHERE REFOBJID = 27774;
 *
 *    Αν επιστρέφει γραμμή με BYTES > 0, οι σταθερές πάνω είναι σωστές.
 *
 * 2) Αν όχι, βρείτε πού είναι το binary (στήλες image / varbinary):
 *
 *    SELECT t.name AS TABLE_NAME, c.name AS COLUMN_NAME, ty.name AS TYPE
 *    FROM sys.columns c
 *    JOIN sys.tables t ON t.object_id = c.object_id
 *    JOIN sys.types ty ON ty.user_type_id = c.user_type_id
 *    WHERE ty.name IN ('image', 'varbinary')
 *    ORDER BY t.name, c.name;
 *
 *    και αλλάξτε IMG_TABLE / IMG_DATA / IMG_KEY / IMG_WHERE ανάλογα
 *    (αν η εικόνα είναι στήλη του ίδιου του MTRL: IMG_TABLE = "MTRL", IMG_KEY = "MTRL",
 *     IMG_WHERE = "1 = 1", IMG_ORDER = "MTRL").
 *
 * 3) Δοκιμή της υπηρεσίας (μετά το Login):
 *    POST {URL}/JS/Softify.API/GetItemImage   { "clientID": "...", "MTRL": 27774 }
 *    → στο "image" πρέπει να έρθει κείμενο που ξεκινά π.χ. με /9j/ (JPEG) ή iVBOR (PNG).
 */
