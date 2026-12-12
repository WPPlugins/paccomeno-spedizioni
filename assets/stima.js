/* PaccoMeno Spedizioni: il CAP nella pagina del prodotto, «Spedizione a 90133: 9,90 €». */
(function () {
  'use strict';
  var cfg = window.paccomenoStima || {};
  document.querySelectorAll('.pms-stima').forEach(function (box) {
    var cap = box.querySelector('input'), out = box.querySelector('.pms-stima-esito');
    try { cap.value = localStorage.getItem('paccomeno_cap') || ''; } catch (e) {}
    function vai() {
      var c = cap.value.replace(/\D/g, '');
      if (c.length !== 5) { out.textContent = 'Scrivi le cinque cifre del CAP.'; return; }
      try { localStorage.setItem('paccomeno_cap', c); } catch (e) {}
      var f = document.querySelector('form.cart'), q = f && f.querySelector('[name=quantity]'), v = f && f.querySelector('[name=variation_id]');
      out.textContent = 'Calcolo…';
      var u = cfg.ajax + '?action=paccomeno_stima&cap=' + c + '&p=' + ((v && +v.value) || box.dataset.p) + '&q=' + ((q && +q.value) || 1);
      fetch(u).then(function (r) { return r.json(); }).then(function (j) { out.innerHTML = j.html || 'Non riesco a calcolarla adesso.'; })
        .catch(function () { out.textContent = 'Non riesco a calcolarla adesso.'; });
    }
    box.querySelector('.pms-stima-vai').addEventListener('click', vai);
    cap.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); vai(); } });
  });
})();
