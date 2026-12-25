// Service worker des alertes (T083). Le serveur réveille le navigateur sans contenu ;
// on lit alors la dernière alerte dans un fichier statique, dans la langue choisie à l'inscription.
'use strict';
var lang = new URL(self.location.href).searchParams.get('l') === 'en' ? 'en' : 'fr';

self.addEventListener('push', function (event) {
  event.waitUntil(
    fetch('/alertes/' + 'derniere.json', { cache: 'no-store' })
      .then(function (r) { return r.json(); })
      .then(function (alert) {
        var item = alert[lang] || alert.fr;
        return self.registration.showNotification('La Dépêche du Septentrion', {
          body: item.title,
          icon: '/assets/img/partage.png',
          tag: 'alerte-' + alert.id,
          data: { url: item.url }
        });
      })
      .catch(function () {
        return self.registration.showNotification('La Dépêche du Septentrion', { body: lang === 'en' ? 'Breaking news' : 'Alerte info', data: { url: lang === 'en' ? '/en/' : '/' } });
      })
  );
});

self.addEventListener('notificationclick', function (event) {
  event.notification.close();
  var url = (event.notification.data && event.notification.data.url) || '/';
  if (url.charAt(0) !== '/') url = '/';
  event.waitUntil(self.clients.openWindow(url));
});
