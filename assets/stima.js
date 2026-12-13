/* PaccoMeno Spedizioni: il CAP nella pagina del prodotto, «Spedizione a 90133: 9,90 €». */
(function () {
  'use strict';
  var cfg = window.paccomenoStima || {};
  // Il riquadro si veste come il tema: copia forma e colori dal bottone «Aggiungi al carrello» e dal campo quantita.
  function vesti(box, cap) {
    try {
      var b = document.querySelector('form.cart .single_add_to_cart_button') || document.querySelector('.single_add_to_cart_button, .wp-element-button');
      var q = document.querySelector('form.cart input.qty'), s = box.style, vuoto = /^(rgba\(0, 0, 0, 0\)|transparent)$/;
      if (b) {
        var c = getComputedStyle(b);
        if (!vuoto.test(c.backgroundColor)) { s.setProperty('--pms-btn-bg', c.backgroundColor); s.setProperty('--pms-btn-fg', c.color); s.setProperty('--pms-a', c.backgroundColor); }
        else { s.setProperty('--pms-a', c.color); }
        s.setProperty('--pms-btn-bd', c.borderTopWidth + ' ' + c.borderTopStyle + ' ' + c.borderTopColor);
        s.setProperty('--pms-btn-r', c.borderTopLeftRadius);
        s.setProperty('--pms-btn-w', c.fontWeight);
        s.setProperty('--pms-btn-tt', c.textTransform);
        s.setProperty('--pms-btn-ls', c.letterSpacing);
        s.setProperty('--pms-r', Math.min(parseFloat(c.borderTopLeftRadius) || 0, 14) + 'px');
      }
      if (q) {
        var d = getComputedStyle(q);
        if (!vuoto.test(d.backgroundColor)) { s.setProperty('--pms-in-bg', d.backgroundColor); cap.style.color = d.color; }
      }
    } catch (e) {}
  }
  document.querySelectorAll('.pms-stima').forEach(function (box) {
    var cap = box.querySelector('input'), out = box.querySelector('.pms-stima-esito');
    vesti(box, cap);
    try { cap.value = localStorage.getItem('paccomeno_cap') || ''; } catch (e) {}
    function vai() {
      var c = cap.value.replace(/\D/g, '');
      if (c.length !== 5) { out.textContent = 'Scrivi le cinque cifre del CAP.'; return; }
      try { localStorage.setItem('paccomeno_cap', c); } catch (e) {}
      var f = document.querySelector('form.cart'), q = f && f.querySelector('[name=quantity]'), v = f && f.querySelector('[name=variation_id]');
      out.textContent = 'Calcolo…'; box.classList.add('pms-attesa');
      var u = cfg.ajax + '?action=paccomeno_stima&cap=' + c + '&p=' + ((v && +v.value) || box.dataset.p) + '&q=' + ((q && +q.value) || 1);
      fetch(u).then(function (r) { return r.json(); }).then(function (j) { out.innerHTML = j.html || 'Non riesco a calcolarla adesso.'; })
        .catch(function () { out.textContent = 'Non riesco a calcolarla adesso.'; })
        .then(function () { box.classList.remove('pms-attesa'); });
    }
    box.querySelector('.pms-stima-vai').addEventListener('click', vai);
    cap.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); vai(); } });
  });
})();
