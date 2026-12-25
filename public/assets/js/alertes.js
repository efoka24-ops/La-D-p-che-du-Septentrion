// Inscription aux alertes (T083) : bouton du pied de page, affiché seulement si le navigateur sait recevoir
// des notifications web. Aucun cookie : l'inscription est faite par le navigateur lui-même.
(function () {
  'use strict';
  var button = document.querySelector('[data-alertes]');
  if (!button || !('serviceWorker' in navigator) || !('PushManager' in window) || !('Notification' in window)) return;
  var lang = document.documentElement.lang === 'en' ? 'en' : 'fr';
  var labels = lang === 'en'
    ? { on: 'Get breaking news alerts', off: 'Stop alerts', denied: 'Alerts are blocked in your browser settings' }
    : { on: 'Recevoir les alertes', off: 'Arrêter les alertes', denied: 'Les alertes sont bloquées dans les réglages du navigateur' };
  var key = button.getAttribute('data-alertes');

  function toBytes(base64) {
    var padded = (base64 + '===='.slice((base64.length + 3) % 4 + 1)).replace(/-/g, '+').replace(/_/g, '/');
    var raw = atob(padded), out = new Uint8Array(raw.length);
    for (var i = 0; i < raw.length; i++) out[i] = raw.charCodeAt(i);
    return out;
  }
  function post(path, body) {
    return fetch(path, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body), credentials: 'omit' });
  }

  navigator.serviceWorker.register('/sw.js?l=' + lang).then(function (registration) {
    return registration.pushManager.getSubscription().then(function (current) {
      var subscribed = !!current;
      function render() {
        button.textContent = Notification.permission === 'denied' ? labels.denied : (subscribed ? labels.off : labels.on);
        button.disabled = Notification.permission === 'denied';
        button.hidden = false;
      }
      render();
      button.addEventListener('click', function () {
        if (subscribed) {
          registration.pushManager.getSubscription().then(function (s) {
            if (!s) return;
            post('/alertes/retrait', { endpoint: s.endpoint });
            return s.unsubscribe();
          }).then(function () { subscribed = false; render(); });
          return;
        }
        registration.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: toBytes(key) }).then(function (s) {
          var json = s.toJSON();
          return post('/alertes/abonnement', { endpoint: json.endpoint, keys: json.keys || {}, lang: lang });
        }).then(function () { subscribed = true; render(); }, render);
      });
    });
  });
})();
