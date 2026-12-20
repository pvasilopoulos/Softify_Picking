/* Softify Picking — service worker για τα τερματικά picking χωρίς σύνδεση.
   Κρατά την τελευταία έκδοση κάθε σελίδας picking (/pick/{id}) και τα αρχεία /assets/, ώστε η σελίδα να ανοίγει και χωρίς δίκτυο.
   Οι σαρώσεις χωρίς σύνδεση κρατούνται από τη σελίδα (localStorage) και στέλνονται όταν επανέλθει το δίκτυο. */
'use strict';
var CACHE = 'mys-pick-v1';
self.addEventListener('install', function () { self.skipWaiting(); });
self.addEventListener('activate', function (e) {
  e.waitUntil(caches.keys().then(function (ks) { return Promise.all(ks.filter(function (k) { return k !== CACHE; }).map(function (k) { return caches.delete(k); })); }).then(function () { return self.clients.claim(); }));
});
var OFFLINE = '<!doctype html><html lang="el"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Χωρίς σύνδεση</title>' +
  '<body style="font-family:system-ui,sans-serif;padding:28px;max-width:520px;margin:auto;color:#1d2433"><h2>📴 Χωρίς σύνδεση</h2>' +
  '<p>Αυτή η σελίδα δεν έχει ανοίξει ακόμη σε αυτή τη συσκευή. Όταν επανέλθει το δίκτυο, ανοίξτε το picking μία φορά· μετά λειτουργεί και χωρίς σύνδεση.</p>' +
  '<p><button onclick="location.reload()" style="font-size:16px;padding:10px 18px">Δοκιμή ξανά</button></p></body></html>';
self.addEventListener('fetch', function (e) {
  var r = e.request;
  if (r.method !== 'GET') { return; }
  var u = new URL(r.url);
  if (u.origin !== self.location.origin) { return; }
  var page = r.mode === 'navigate' && /^\/pick\/\d+\/?$/.test(u.pathname);
  var asset = u.pathname.indexOf('/assets/') === 0;
  if (!page && !asset) { return; }
  // Πρώτα το δίκτυο (πάντα η τρέχουσα έκδοση)· αν δεν υπάρχει, η αποθηκευμένη
  e.respondWith(fetch(r).then(function (res) {
    if (res.ok && !res.redirected && res.type === 'basic') {
      var copy = res.clone();
      caches.open(CACHE).then(function (c) { return c.put(page ? u.pathname : r, copy); });
    }
    return res;
  }).catch(function () {
    return caches.open(CACHE).then(function (c) { return c.match(page ? u.pathname : r, { ignoreSearch: true }); }).then(function (m) {
      return m || (page ? new Response(OFFLINE, { headers: { 'Content-Type': 'text/html; charset=utf-8' } }) : Response.error());
    });
  }));
});
