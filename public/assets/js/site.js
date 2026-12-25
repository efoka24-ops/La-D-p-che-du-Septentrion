// Site public : mesure d'audience sans cookie (T054), vidéos, sons et cartes chargés au clic,
// publicité chargée après la page (US13).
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
  // 3. Publicité (US13) : chargée une fois la page affichée, jamais en interstitiel. Le HTML ne contient
  // que des emplacements vides ; les campagnes viennent d'un fichier statique (/pub/actives.json).
  // Formules sans publicité (Intégral, Entreprise, dès US12) : le cookie dds_sans_pub=1 coupe tout.
  var slots = document.querySelectorAll('[data-pub]');
  if (slots.length && !/(^|;\s*)dds_sans_pub=1/.test(document.cookie) && window.fetch) {
    window.addEventListener('load', function () {
      fetch('/pub/actives.json', { credentials: 'omit' })
        .then(function (r) { return r.ok ? r.json() : { campaigns: [] }; })
        .then(function (data) { showAds(data.campaigns || []); })
        .catch(function () {});
    });
  }

  function beacon(id, event) {
    if (navigator.sendBeacon) navigator.sendBeacon('/m.php?p=' + encodeURIComponent(id) + '&e=' + event);
  }

  function pick(list) {
    var total = list.reduce(function (sum, c) { return sum + (c.weight || 1); }, 0);
    var draw = Math.random() * total;
    for (var i = 0; i < list.length; i++) {
      draw -= list[i].weight || 1;
      if (draw < 0) return list[i];
    }
    return list[list.length - 1];
  }

  function showAds(campaigns) {
    var lang = document.documentElement.lang === 'en' ? 'en' : 'fr';
    var now = Date.now() / 1000;
    var live = campaigns.filter(function (c) {
      return c.from <= now && now <= c.until && (c.lang === 'tous' || c.lang === lang);
    });
    Array.prototype.forEach.call(slots, function (slot) {
      var choices = live.filter(function (c) { return c.slot === slot.getAttribute('data-pub'); });
      if (!choices.length) return;
      var c = pick(choices);
      var label = document.createElement('p');
      label.className = 'pub__label';
      label.textContent = lang === 'en' ? 'Advertisement' : 'Publicité';
      var link = document.createElement('a');
      link.href = c.href;
      link.target = '_blank';
      link.rel = 'sponsored noopener';
      var img = document.createElement('img');
      img.src = c.img;
      img.width = c.w;
      img.height = c.h;
      img.alt = (c.alt && c.alt[lang]) || '';
      img.loading = 'lazy';
      img.decoding = 'async';
      link.appendChild(img);
      link.addEventListener('click', function () { beacon(c.id, 'k'); });
      slot.appendChild(label);
      slot.appendChild(link);
      slot.hidden = false;
      if ('IntersectionObserver' in window) {
        var observer = new IntersectionObserver(function (entries) {
          if (entries.some(function (e) { return e.isIntersecting; })) {
            beacon(c.id, 'i');
            observer.disconnect();
          }
        }, { threshold: 0.5 });
        observer.observe(slot);
      } else {
        beacon(c.id, 'i');
      }
    });
  }
})();

// 4. Commentaires (US10) : la page reste en cache ; la liste et le formulaire arrivent après le texte.
(function () {
  'use strict';
  var box = document.querySelector('[data-comments]');
  if (!box || !window.fetch) return;
  var load = function () {
    fetch(box.getAttribute('data-comments'), { credentials: 'same-origin', headers: { Accept: 'text/html' } })
      .then(function (r) { return r.ok ? r.text() : ''; })
      .then(function (html) {
        if (!html) return;
        var div = document.createElement('div');
        div.className = 'comments__content';
        div.innerHTML = html; // fragment produit par le site, texte des lecteurs échappé côté serveur
        box.appendChild(div);
        if (location.hash === '#commentaires') box.scrollIntoView();
      })
      .catch(function () {});
  };
  if (document.readyState === 'complete') load(); else window.addEventListener('load', load);
})();
