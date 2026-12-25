/* US12 : suite d'un article payant, demandée après le chargement (la page en cache est la même pour tous).
   Abonné : la suite remplace l'offre ; sinon le serveur renvoie l'offre adaptée (archives, connexion). */
(function () {
  'use strict';
  document.querySelectorAll('[data-paywall-url]').forEach(function (box) {
    var rest = box.querySelector('.paywall__rest');
    if (!rest || !window.fetch) { return; }
    fetch(box.getAttribute('data-paywall-url'), { credentials: 'same-origin', headers: { 'Accept': 'text/html' } })
      .then(function (r) { return r.text().then(function (html) { return { ok: r.ok, html: html }; }); })
      .then(function (res) {
        rest.innerHTML = res.html;
        box.classList.toggle('paywall--open', res.ok);
      })
      .catch(function () { /* hors ligne : l'offre reste affichée */ });
  });
}());
