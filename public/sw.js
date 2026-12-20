/* Softify Picking — service worker για τα τερματικά picking χωρίς σύνδεση.
   Κρατά την τελευταία έκδοση κάθε σελίδας picking (/pick/{id}) και τα αρχεία /assets/, ώστε η σελίδα να ανοίγει και χωρίς δίκτυο.
   Οποιαδήποτε άλλη σελίδα ανοίξει χωρίς δίκτυο δείχνει σελίδα «Χωρίς σύνδεση» με τα picking που υπάρχουν στη συσκευή.
   Οι σαρώσεις χωρίς σύνδεση κρατούνται από τη σελίδα (localStorage) και στέλνονται όταν επανέλθει το δίκτυο. */
'use strict';
var CACHE = 'mys-pick-v2';
self.addEventListener('install', function () { self.skipWaiting(); });
self.addEventListener('activate', function (e) {
  e.waitUntil(caches.keys().then(function (ks) { return Promise.all(ks.filter(function (k) { return k.indexOf('mys-pick') === 0 && k !== CACHE; }).map(function (k) { return caches.delete(k); })); }).then(function () { return self.clients.claim(); }));
});
function offline(links) {
  var list = links.length
    ? '<p>Picking αποθηκευμένα σε αυτή τη συσκευή — λειτουργούν και χωρίς δίκτυο:</p><ul style="padding:0;list-style:none">' + links.map(function (p) {
      return '<li style="margin:8px 0"><a href="' + p + '" style="display:block;padding:14px 16px;border-radius:10px;background:#eef0ff;color:#4338ca;font-weight:700;text-decoration:none">▶ Picking #' + p.split('/')[2] + '</a></li>'; }).join('') + '</ul>'
    : '<p>Δεν υπάρχει αποθηκευμένο picking σε αυτή τη συσκευή. Όταν επανέλθει το δίκτυο, ανοίξτε το picking μία φορά· μετά λειτουργεί και χωρίς σύνδεση.</p>';
  return new Response('<!doctype html><html lang="el"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Χωρίς σύνδεση</title>' +
    '<body style="font-family:system-ui,sans-serif;padding:28px;max-width:520px;margin:auto;color:#1d2433"><h2>📴 Χωρίς σύνδεση</h2>' +
    '<p style="color:#6b7385">Αυτή η σελίδα χρειάζεται δίκτυο.</p>' + list +
    '<p><button onclick="location.reload()" style="font-size:16px;padding:10px 18px;border-radius:10px;border:1px solid #ccd">⟳ Δοκιμή ξανά</button></p></body></html>',
    { headers: { 'Content-Type': 'text/html; charset=utf-8' } });
}
self.addEventListener('fetch', function (e) {
  var r = e.request;
  if (r.method !== 'GET') { return; }
  var u = new URL(r.url);
  if (u.origin !== self.location.origin) { return; }
  var nav = r.mode === 'navigate';
  var page = nav && /^\/pick\/\d+\/?$/.test(u.pathname);
  var asset = u.pathname.indexOf('/assets/') === 0;
  if (!nav && !asset) { return; }
  // Πρώτα το δίκτυο (πάντα η τρέχουσα έκδοση)· αν δεν υπάρχει, η αποθηκευμένη
  e.respondWith(fetch(r).then(function (res) {
    if ((page || asset) && res.ok && !res.redirected && res.type === 'basic') {
      var copy = res.clone();
      caches.open(CACHE).then(function (c) { return c.put(page ? u.pathname : r, copy); });
    }
    return res;
  }).catch(function () {
    return caches.open(CACHE).then(function (c) {
      if (asset) { return c.match(r, { ignoreSearch: true }).then(function (m) { return m || Response.error(); }); }
      return (page ? c.match(u.pathname) : Promise.resolve(null)).then(function (m) {
        if (m) { return m; }
        return c.keys().then(function (ks) {
          var links = ks.map(function (k) { return new URL(k.url).pathname; }).filter(function (p) { return /^\/pick\/\d+\/?$/.test(p); });
          return offline(links);
        });
      });
    });
  }));
});
