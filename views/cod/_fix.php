<script>
// Τακτοποίηση γραμμής διαφοράς αντικαταβολής (με σημείωση)
document.addEventListener('click', function (e) {
  var b = e.target.closest('[data-cod-fix]'); if (!b) { return; }
  var tr = b.closest('tr[data-l]'), note = prompt('Τι έγινε με αυτή τη διαφορά; (π.χ. «θα αποδοθεί στην επόμενη πληρωμή», «λάθος ποσό στην παραγγελία»)', '');
  if (note === null) { return; }
  fetch('/cod/lines/' + tr.dataset.l + '/fix', { method: 'POST', credentials: 'same-origin', headers: { 'X-CSRF-Token': document.querySelector('meta[name=csrf]').content, 'Accept': 'application/json', 'Content-Type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams({ note: note }).toString() })
    .then(function (r) { return r.json(); }).then(function (r) { if (r.ok) { tr.classList.add('cod-done'); b.outerHTML = '<span class="badge">Τακτοποιήθηκε</span>'; } else { alert(r.error); } });
});
</script>
