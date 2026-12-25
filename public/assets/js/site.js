// Site public : mesure d'audience sans cookie (T054) et vidéos, sons et cartes chargés au clic.
(function () {
  'use strict';

  // 1. Mesure : « lecture » à l'ouverture, « lecture complète » en fin d'article. Aucun cookie ni identifiant.
  var article = document.querySelector('[data-measure]');
  if (article && navigator.sendBeacon) {
    var id = article.getAttribute('data-measure');
    var source = (function () {
      if (/[?&]utm_medium=e-?mail/i.test(location.search)) return 'newsletter';
      var ref = document.referrer;
      if (!ref) return 'direct';
      var host;
      try { host = new URL(ref).hostname; } catch (e) { return 'other'; }
      if (host === location.hostname) return 'direct';
      if (/(^|\.)(google|bing|duckduckgo|yahoo|qwant|ecosia|yandex)\./.test(host)) return 'search';
      if (/(^|\.)(facebook|fb|instagram|twitter|x|t|linkedin|whatsapp|wa|tiktok|youtube)\.(com|co|me)$/.test(host)) return 'social';
      return 'other';
    })();
    var send = function (event) {
      navigator.sendBeacon('/m.php?a=' + encodeURIComponent(id) + '&e=' + event + '&s=' + source);
    };
    send('v');
    var end = article.querySelector('.article__body > :last-child') || article;
    if ('IntersectionObserver' in window) {
      var seen = false;
      var observer = new IntersectionObserver(function (entries) {
        if (!seen && entries.some(function (e) { return e.isIntersecting; })) {
          seen = true;
          send('c');
          observer.disconnect();
        }
      });
      observer.observe(end);
    }
  }

  // 2. Intégrations : rien n'est chargé depuis YouTube, Facebook, SoundCloud ou OpenStreetMap avant le clic.
  document.addEventListener('click', function (e) {
    var link = e.target.closest && e.target.closest('a[data-embed]');
    if (!link) return;
    e.preventDefault();
    var frame = document.createElement('iframe');
    frame.src = link.getAttribute('data-embed');
    frame.loading = 'lazy';
    frame.allowFullscreen = true;
    frame.setAttribute('allow', 'autoplay; encrypted-media; picture-in-picture; fullscreen');
    frame.setAttribute('title', link.textContent);
    frame.className = 'embed__frame';
    link.replaceWith(frame);
  });
})();
