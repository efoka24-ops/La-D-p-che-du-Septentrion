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

// Direct (US14, V3) : la page du direct et le bandeau relisent un fichier JSON statique toutes les 15 s.
// Aucun appel à PHP ; rien n'est lu quand l'onglet est caché (économie de données en 3G).
(function () {
  'use strict';
  if (!window.fetch) return;
  var EVERY = 15000;
  var poll = function (url, onData) {
    var timer = null;
    var run = function () {
      if (document.hidden) return;
      fetch(url + '?t=' + Date.now(), { cache: 'no-store' })
        .then(function (r) { return r.ok ? r.json() : null; })
        .then(function (data) { if (data && onData(data) === false) clearInterval(timer); })
        .catch(function () {});
    };
    run();
    timer = setInterval(run, EVERY);
    document.addEventListener('visibilitychange', function () { if (!document.hidden) run(); });
  };
  var el = function (tag, className, text) {
    var node = document.createElement(tag);
    if (className) node.className = className;
    if (text) node.textContent = text;
    return node;
  };
  var paragraph = function (text) {
    var p = el('p');
    String(text).split('\n').forEach(function (line, i) {
      if (i) p.appendChild(document.createElement('br'));
      p.appendChild(document.createTextNode(line));
    });
    return p;
  };

  // 1. Bandeau « En direct » sur toutes les pages
  var banner = document.querySelector('[data-live-banner]');
  if (banner) {
    var lang = banner.getAttribute('data-lang') === 'en' ? 'en' : 'fr';
    poll('/direct/bandeau.json', function (data) {
      if (!data.active) { banner.hidden = true; banner.textContent = ''; return; }
      banner.textContent = '';
      var link = el('a', 'live-banner__link');
      link.href = data.url[lang];
      link.appendChild(el('strong', 'live-banner__label', lang === 'en' ? 'Live' : 'En direct'));
      link.appendChild(el('span', 'live-banner__title', data.title[lang]));
      banner.appendChild(link);
      banner.hidden = false;
    });
  }

  // 2. Page du direct : entrées réaffichées seulement si le fichier a changé
  var live = document.querySelector('[data-live]');
  if (live) {
    var lng = live.getAttribute('data-lang') === 'en' ? 'en' : 'fr';
    var list = live.querySelector('[data-live-entries]');
    var status = live.querySelector('[data-live-status]');
    var updated = live.querySelector('[data-live-updated]');
    var last = null;
    poll(live.getAttribute('data-live'), function (data) {
      if (data.updated === last) return true;
      last = data.updated;
      list.textContent = '';
      data.entries.forEach(function (e) {
        var item = el('li', 'live-entry' + (e.pinned ? ' live-entry--pinned' : ''));
        item.id = 'entree-' + e.id;
        var time = el('time', 'live-entry__time', e.time);
        time.setAttribute('datetime', e.at);
        var body = el('div', 'live-entry__text');
        if (e.pinned) body.appendChild(el('p', 'live-entry__pin', lng === 'en' ? 'Pinned' : 'Épinglé'));
        body.appendChild(paragraph(e.text[lng]));
        if (e.corrected) body.appendChild(el('p', 'live-entry__corrected', (lng === 'en' ? 'Corrected at ' : 'Corrigé à ') + e.corrected));
        item.appendChild(time);
        item.appendChild(body);
        list.appendChild(item);
      });
      if (updated && data.updated) {
        var d = new Date(data.updated);
        var hh = d.toLocaleTimeString(lng === 'en' ? 'en-GB' : 'fr-FR', { hour: '2-digit', minute: '2-digit', timeZone: 'Africa/Douala' });
        updated.textContent = (lng === 'en' ? 'Updated ' : 'Mis à jour ') + hh;
      }
      if (data.status !== 'ouvert') {
        status.textContent = lng === 'en' ? 'Live ended' : 'Direct terminé';
        status.classList.add('live__kicker--closed');
        return false; // direct clos : on arrête de relire
      }
      return true;
    });
  }
})();
