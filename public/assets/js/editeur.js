/*
 * Éditeur d'article (BO-Editeur, US2).
 * - Editor.js servi localement, un éditeur par langue (onglets Français et Anglais).
 * - Brouillon automatique toutes les 30 s ; copie de secours dans le navigateur à chaque frappe,
 *   proposée au retour si la connexion a coupé avant l'enregistrement.
 * - Verrou d'édition prolongé toutes les minutes ; une autre personne est prévenue.
 * Le serveur nettoie et valide tout : ce script ne fait foi de rien.
 */
(function () {
  'use strict';

  var root = document.getElementById('editeur');
  if (!root || !window.EditorJS) { return; }

  var id = root.dataset.article;
  var csrf = root.dataset.csrf;
  var editable = root.dataset.editable === '1';
  var interval = (parseInt(root.dataset.autosave, 10) || 30) * 1000;
  var serverUpdated = Date.parse((root.dataset.updated || '').replace(' ', 'T') + 'Z') || 0;
  var langs = ['fr', 'en'];
  var editors = {};
  var dirty = { fr: false, en: false };
  var commonDirty = false;
  var slugTouched = { fr: false, en: false };
  var current = 'fr';
  var saving = false;
  var lost = false;
  var savedLabel = root.querySelector('[data-saved]');
  var errorBox = root.querySelector('[data-error]');

  // ---------- Outils ----------

  function $(sel, el) { return (el || root).querySelector(sel); }
  function $$(sel, el) { return Array.prototype.slice.call((el || root).querySelectorAll(sel)); }
  function panel(lang) { return $('.editor__lang[data-lang="' + lang + '"]'); }
  function field(lang, name) { return $('[name="' + name + '"]', panel(lang)); }
  function storageKey(lang) { return 'dds-brouillon-' + id + '-' + lang; }
  function el(tag, attrs, text) {
    var n = document.createElement(tag);
    Object.keys(attrs || {}).forEach(function (k) { n.setAttribute(k, attrs[k]); });
    if (text) { n.textContent = text; }
    return n;
  }
  function store(key, value) { try { value === null ? localStorage.removeItem(key) : localStorage.setItem(key, value); } catch (e) { /* stockage indisponible */ } }
  function read(key) { try { return localStorage.getItem(key); } catch (e) { return null; } }

  function post(url, data) {
    return fetch(url, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-Token': csrf },
      body: JSON.stringify(data || {})
    }).then(function (r) {
      return r.json().catch(function () { return { ok: false, message: 'Réponse inattendue du serveur (' + r.status + ').' }; })
        .then(function (body) { return { status: r.status, body: body }; });
    });
  }

  function showError(message) {
    errorBox.textContent = message;
    errorBox.hidden = !message;
  }

  function status(text) { savedLabel.textContent = text; }

  // ---------- Blocs propres au journal ----------

  function icon(path) { return '<svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">' + path + '</svg>'; }

  /** Champ de saisie d'un outil (lien, légende). */
  function input(holder, value, placeholder, readOnly) {
    var i = el('input', { type: 'text', 'class': 'cdx-input', placeholder: placeholder });
    i.value = value || '';
    i.readOnly = !!readOnly;
    holder.appendChild(i);
    return i;
  }

  function LinkTool(kind) {
    var conf = {
      embed: {
        title: 'Vidéo ou son', placeholder: 'Lien YouTube, Facebook ou SoundCloud',
        hint: 'Aucun fichier n’est hébergé : collez le lien de la vidéo ou du son.',
        test: /^https:\/\/((www|m)\.)?(youtube\.com|youtu\.be|facebook\.com|fb\.watch|soundcloud\.com)\//i,
        refused: 'Seuls les liens YouTube, Facebook ou SoundCloud sont acceptés.',
        icon: icon('<polygon points="6 4 20 12 6 20 6 4"/>')
      },
      map: {
        title: 'Carte', placeholder: 'Lien OpenStreetMap (avec #map=zoom/lat/lon)',
        hint: 'Sur openstreetmap.org, cadrez la carte puis copiez l’adresse.',
        test: /^https:\/\/(www\.)?openstreetmap\.org\//i,
        refused: 'Seul un lien OpenStreetMap est accepté.',
        icon: icon('<path d="M9 3 3 6v15l6-3 6 3 6-3V3l-6 3-6-3z"/><path d="M9 3v15M15 6v15"/>')
      }
    }[kind];

    function Tool(opts) { this.data = opts.data || {}; this.readOnly = opts.readOnly; }
    Tool.toolbox = { title: conf.title, icon: conf.icon };
    Tool.isReadOnlySupported = true;
    Tool.prototype.render = function () {
      var wrap = el('div', { 'class': 'tool tool--' + kind });
      this.url = input(wrap, this.data.url, conf.placeholder, this.readOnly);
      this.caption = input(wrap, this.data.caption, 'Légende (facultatif)', this.readOnly);
      var hint = el('p', { 'class': 'hint' }, conf.hint);
      wrap.appendChild(hint);
      var url = this.url;
      url.addEventListener('blur', function () {
        var ok = !url.value || conf.test.test(url.value.trim());
        hint.textContent = ok ? conf.hint : conf.refused;
        hint.classList.toggle('hint--error', !ok);
      });
      return wrap;
    };
    Tool.prototype.save = function () { return { url: this.url.value.trim(), caption: this.caption.value.trim() }; };
    Tool.prototype.validate = function (data) { return !!data.url; };
    return Tool;
  }

  function BoxTool(opts) { this.data = opts.data || {}; this.readOnly = opts.readOnly; }
  BoxTool.toolbox = { title: 'Encadré', icon: icon('<rect x="4" y="4" width="16" height="16" rx="2"/><path d="M8 9h8M8 13h8M8 17h5"/>') };
  BoxTool.isReadOnlySupported = true;
  BoxTool.sanitize = { title: false, text: { b: true, strong: true, i: true, em: true, a: { href: true }, br: true } };
  BoxTool.prototype.render = function () {
    var wrap = el('aside', { 'class': 'tool tool--box' });
    this.title = input(wrap, this.data.title, 'Titre de l’encadré', this.readOnly);
    this.text = el('div', { 'class': 'cdx-input tool__text', contenteditable: this.readOnly ? 'false' : 'true', 'data-placeholder': 'Texte de l’encadré' });
    this.text.innerHTML = this.data.text || '';
    wrap.appendChild(this.text);
    return wrap;
  };
  BoxTool.prototype.save = function () { return { title: this.title.value.trim(), text: this.text.innerHTML }; };

  function RelatedTool(opts) { this.data = opts.data || {}; this.readOnly = opts.readOnly; }
  RelatedTool.toolbox = { title: 'Article lié', icon: icon('<path d="M10 13a5 5 0 0 0 7 0l3-3a5 5 0 0 0-7-7l-1 1"/><path d="M14 11a5 5 0 0 0-7 0l-3 3a5 5 0 0 0 7 7l1-1"/>') };
  RelatedTool.isReadOnlySupported = true;
  RelatedTool.prototype.render = function () {
    var self = this;
    var wrap = el('div', { 'class': 'tool tool--related' });
    var chosen = el('p', { 'class': 'tool__chosen' }, this.data.article_id ? 'Article lié n° ' + this.data.article_id + (this.data.title ? ' : ' + this.data.title : '') : 'Aucun article choisi');
    wrap.appendChild(chosen);
    if (!this.readOnly) {
      var search = input(wrap, '', 'Chercher un article publié par son titre');
      var results = el('ul', { 'class': 'tool__results' });
      wrap.appendChild(results);
      var timer;
      search.addEventListener('input', function () {
        clearTimeout(timer);
        timer = setTimeout(function () {
          fetch('/redaction/articles/recherche?q=' + encodeURIComponent(search.value), { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (rows) {
              results.innerHTML = '';
              rows.forEach(function (row) {
                var li = el('li');
                var b = el('button', { type: 'button', 'class': 'btn btn--ghost btn--small' }, row.title);
                b.addEventListener('click', function () {
                  self.data = { article_id: row.id, title: row.title };
                  chosen.textContent = 'Article lié : ' + row.title;
                  results.innerHTML = '';
                  search.value = '';
                  markDirty(self.lang || current);
                });
                li.appendChild(b);
                results.appendChild(li);
              });
            });
        }, 300);
      });
    }
    return wrap;
  };
  RelatedTool.prototype.save = function () { return { article_id: this.data.article_id || 0, title: this.data.title || '' }; };
  RelatedTool.prototype.validate = function (data) { return data.article_id > 0; };

  function ImageTool(opts) { this.data = opts.data || {}; this.readOnly = opts.readOnly; }
  ImageTool.toolbox = { title: 'Image', icon: icon('<rect x="3" y="5" width="18" height="14" rx="2"/><circle cx="9" cy="10" r="2"/><path d="m21 17-5-5-8 8"/>') };
  ImageTool.isReadOnlySupported = true;
  ImageTool.prototype.render = function () {
    var self = this;
    var wrap = el('figure', { 'class': 'tool tool--image' });
    var preview = el('div', { 'class': 'tool__image' });
    wrap.appendChild(preview);
    function show(media) {
      preview.innerHTML = '';
      if (!media) { preview.appendChild(el('p', { 'class': 'hint' }, 'Aucune image choisie.')); return; }
      var img = el('img', { src: media.thumb || '', alt: media.alt_fr || '' });
      preview.appendChild(img);
      preview.appendChild(el('p', { 'class': 'hint' }, (media.credit ? 'Crédit : ' + media.credit : 'Crédit manquant') + (media.alt_fr ? '' : ' · texte alternatif manquant')));
    }
    if (this.data.media_id) {
      fetch('/redaction/medias/' + this.data.media_id + '.json', { credentials: 'same-origin' })
        .then(function (r) { return r.ok ? r.json() : null; }).then(show).catch(function () { show(null); });
    } else { show(null); }
    this.caption = input(wrap, this.data.caption, 'Légende propre à cet article (facultatif)', this.readOnly);
    if (!this.readOnly) {
      var pick = el('button', { type: 'button', 'class': 'btn btn--ghost btn--small' }, 'Choisir dans la médiathèque');
      pick.addEventListener('click', function () {
        openMediaPicker(function (media) {
          self.data.media_id = media.id;
          show(media);
          markDirty(current);
        });
      });
      wrap.appendChild(pick);
    }
    return wrap;
  };
  ImageTool.prototype.save = function () { return { media_id: this.data.media_id || 0, caption: this.caption.value.trim() }; };
  ImageTool.prototype.validate = function (data) { return data.media_id > 0; };

  /** Sélecteur de la médiathèque (US5) : liste des images, recherche par légende ou crédit. */
  function openMediaPicker(onPick) {
    var dialog = document.getElementById('choix-media');
    if (!dialog) {
      dialog = el('dialog', { id: 'choix-media', 'class': 'picker' });
      dialog.innerHTML = '<form method="dialog" class="picker__head"><input type="search" class="cdx-input" placeholder="Chercher (légende, crédit)"><button class="btn btn--ghost">Fermer</button></form><ul class="picker__grid"></ul>';
      document.body.appendChild(dialog);
    }
    var grid = $('.picker__grid', dialog);
    var q = $('input', dialog);
    function load() {
      fetch('/redaction/medias/choisir?q=' + encodeURIComponent(q.value), { credentials: 'same-origin' })
        .then(function (r) { return r.ok ? r.json() : []; })
        .then(function (rows) {
          grid.innerHTML = '';
          if (!rows.length) { grid.appendChild(el('li', { 'class': 'hint' }, 'Aucune image. Importez-en depuis la médiathèque.')); }
          rows.forEach(function (m) {
            var li = el('li');
            var b = el('button', { type: 'button', 'class': 'picker__item' });
            b.appendChild(el('img', { src: m.thumb, alt: m.alt_fr || '' }));
            b.appendChild(el('span', {}, m.caption_fr || m.credit || ('Média ' + m.id)));
            b.addEventListener('click', function () { dialog.close(); onPick(m); });
            li.appendChild(b);
            grid.appendChild(li);
          });
        });
    }
    q.oninput = function () { clearTimeout(q._t); q._t = setTimeout(load, 300); };
    load();
    dialog.showModal();
  }

  // ---------- Éditeurs ----------

  var i18n = {
    messages: {
      ui: {
        blockTunes: { toggler: { 'Click to tune': 'Réglages', 'or drag to move': 'ou glisser pour déplacer' } },
        inlineToolbar: { converter: { 'Convert to': 'Convertir en' } },
        toolbar: { toolbox: { Add: 'Ajouter' } },
        popover: { Filter: 'Filtrer', 'Nothing found': 'Rien trouvé' }
      },
      toolNames: { Text: 'Paragraphe', Heading: 'Intertitre', 'Unordered List': 'Liste', 'Ordered List': 'Liste numérotée', Quote: 'Citation', Bold: 'Gras', Italic: 'Italique', Link: 'Lien' },
      tools: {
        link: { 'Add a link': 'Coller un lien' },
        header: { 'Heading 2': 'Intertitre', 'Heading 3': 'Sous-intertitre', 'Heading 4': 'Petit intertitre' },
        quote: { 'Enter a quote': 'Citation', 'Enter a caption': 'Auteur de la citation' }
      },
      blockTunes: { delete: { Delete: 'Supprimer', 'Click to delete': 'Confirmer' }, moveUp: { 'Move up': 'Monter' }, moveDown: { 'Move down': 'Descendre' } }
    }
  };

  function tools() {
    return {
      header: { 'class': window.Header, config: { levels: [2, 3, 4], defaultLevel: 2, placeholder: 'Intertitre' }, inlineToolbar: true },
      list: { 'class': window.EditorjsList, inlineToolbar: true, config: { defaultStyle: 'unordered' } },
      quote: { 'class': window.Quote, inlineToolbar: true, config: { quotePlaceholder: 'Citation', captionPlaceholder: 'Qui parle ?' } },
      image: ImageTool,
      embed: LinkTool('embed'),
      map: LinkTool('map'),
      box: BoxTool,
      related: RelatedTool
    };
  }

  function initialData(lang) {
    var node = $('script[data-blocks="' + lang + '"]');
    try { return JSON.parse(node.textContent || '{}'); } catch (e) { return { blocks: [] }; }
  }

  function makeEditor(lang, data) {
    return new window.EditorJS({
      holder: $('[data-holder="' + lang + '"]'),
      data: data,
      readOnly: !editable,
      tools: tools(),
      i18n: i18n,
      placeholder: lang === 'fr' ? 'Écrivez ici. « / » pour ajouter un bloc.' : 'Write the English version here.',
      onChange: function () { markDirty(lang); }
    });
  }

  langs.forEach(function (lang) { editors[lang] = makeEditor(lang, initialData(lang)); });

  // ---------- Champs, compteurs, onglets ----------

  function counter(area) {
    var out = area.parentNode.querySelector('[data-counter]');
    var limit = parseInt(area.dataset.limit, 10);
    var n = area.value.length;
    out.textContent = n + ' / ' + limit + ' caractères conseillés';
    out.classList.toggle('counter--over', n > limit);
  }
  $$('[data-limit]').forEach(function (area) {
    counter(area);
    area.addEventListener('input', function () { counter(area); });
  });

  langs.forEach(function (lang) {
    $$('input, textarea', panel(lang)).forEach(function (input) {
      input.addEventListener('input', function () {
        if (input.name === 'slug') { slugTouched[lang] = true; }
        markDirty(lang);
      });
    });
  });
  $$('[data-common] select, [data-common] input').forEach(function (input) {
    input.addEventListener('change', function () { commonDirty = true; markDirty(current); });
  });

  $$('[data-tab]').forEach(function (tab) {
    tab.addEventListener('click', function () {
      current = tab.dataset.tab;
      $$('[data-tab]').forEach(function (t) { t.setAttribute('aria-selected', t === tab ? 'true' : 'false'); });
      langs.forEach(function (l) { panel(l).hidden = l !== current; });
      $('[data-preview]').href = '/redaction/articles/' + id + '/apercu/' + current;
    });
  });

  // ---------- Enregistrement ----------

  var backupTimer = {};
  function markDirty(lang) {
    if (!editable || lost) { return; }
    dirty[lang] = true;
    status('Modifications non enregistrées');
    clearTimeout(backupTimer[lang]);
    backupTimer[lang] = setTimeout(function () {
      payload(lang).then(function (data) { store(storageKey(lang), JSON.stringify({ at: Date.now(), data: data })); });
    }, 1000);
  }

  function payload(lang) {
    return editors[lang].save().then(function (blocks) {
      var data = { lang: lang, blocks: blocks };
      ['kicker', 'title', 'lede', 'description'].forEach(function (name) { data[name] = field(lang, name).value; });
      if (slugTouched[lang]) { data.slug = field(lang, 'slug').value; }
      return data;
    });
  }

  // Image principale : choisie dans la médiathèque
  var heroPick = $('[data-hero-pick]');
  if (heroPick) {
    var heroInput = $('[name="hero_media_id"]');
    var heroPreview = $('[data-hero-preview]');
    heroPick.addEventListener('click', function () {
      openMediaPicker(function (media) {
        heroInput.value = media.id;
        heroPreview.innerHTML = '';
        heroPreview.appendChild(el('img', { src: media.thumb, alt: media.alt_fr || '', width: '160' }));
        commonDirty = true;
        markDirty(current);
      });
    });
    $('[data-hero-clear]').addEventListener('click', function () {
      heroInput.value = '';
      heroPreview.innerHTML = '<span class="hint">Aucune</span>';
      commonDirty = true;
      markDirty(current);
    });
  }

  function common() {
    var data = { section_id: $('[data-common] [name="section_id"]').value, hero_media_id: ($('[name="hero_media_id"]') || {}).value || '' };
    $$('[data-common] input[type="checkbox"]').forEach(function (c) { data[c.name] = c.checked ? 1 : 0; });
    var tags = $('[data-common] [name="tags"]');
    if (tags) { data.tags = tags.value; }
    var signed = $('[data-common] [name="author_ids"]');
    if (signed) { data.author_ids = Array.prototype.filter.call(signed.options, function (o) { return o.selected; }).map(function (o) { return o.value; }); }
    return data;
  }

  function save(lang, autosave) {
    return payload(lang).then(function (data) {
      data.autosave = autosave ? '1' : '0';
      if (commonDirty) { Object.assign(data, common()); }
      dirty[lang] = false;
      return post('/redaction/articles/' + id + '/enregistrer', data).then(function (res) {
        if (res.status === 200 && res.body.ok) {
          commonDirty = false;
          store(storageKey(lang), null);
          if (res.body.slug !== undefined && !slugTouched[lang]) { field(lang, 'slug').value = res.body.slug; }
          status('Enregistré à ' + res.body.saved_at);
          showError(res.body.rejected && res.body.rejected.length ? res.body.rejected.join(' ') : '');
          if (res.body.status && res.body.status !== root.dataset.status) { root.dataset.status = res.body.status; }
          return true;
        }
        dirty[lang] = true;
        if (res.status === 409) { lockLost(res.body.message); }
        else { showError(res.body.message || 'Enregistrement impossible.'); }
        return false;
      });
    }).catch(function () {
      dirty[lang] = true;
      status('Hors connexion : brouillon gardé dans ce navigateur');
      return false;
    });
  }

  function saveAll(autosave) {
    if (saving || !editable || lost) { return Promise.resolve(false); }
    var todo = langs.filter(function (l) { return dirty[l] || (!autosave && l === current); });
    if (!todo.length && commonDirty) { todo = [current]; }
    if (!todo.length) { return Promise.resolve(true); }
    saving = true;
    status('Enregistrement…');
    return todo.reduce(function (p, lang) {
      return p.then(function (ok) { return save(lang, autosave).then(function (r) { return ok && r; }); });
    }, Promise.resolve(true)).then(function (ok) { saving = false; return ok; });
  }

  function lockLost(message) {
    lost = true;
    showError(message || 'Une autre personne a repris l’article. Vos dernières modifications sont gardées dans ce navigateur.');
    status('Lecture seule');
    langs.forEach(function (l) { if (editors[l].readOnly) { editors[l].readOnly.toggle(true); } });
  }

  if (editable) {
    setInterval(function () { saveAll(true); }, interval);
    // Verrou prolongé toutes les minutes, même sans frappe
    setInterval(function () {
      if (lost) { return; }
      post('/redaction/articles/' + id + '/verrou', {}).then(function (res) {
        if (res.status === 409) { lockLost('Article repris par ' + (res.body.holder || 'une autre personne') + '.'); }
      });
    }, 60000);
    var saveButton = $('[data-save]');
    if (saveButton) { saveButton.addEventListener('click', function () { saveAll(false); }); }
    document.addEventListener('keydown', function (e) {
      if ((e.ctrlKey || e.metaKey) && e.key === 's') { e.preventDefault(); saveAll(false); }
    });
    window.addEventListener('beforeunload', function (e) {
      if (dirty.fr || dirty.en || commonDirty) { e.preventDefault(); e.returnValue = ''; }
    });
    window.addEventListener('pagehide', function () {
      var form = new FormData();
      form.append('_csrf', csrf);
      if (navigator.sendBeacon) { navigator.sendBeacon('/redaction/articles/' + id + '/liberer', form); }
    });
  }

  // Aperçu : enregistrer d'abord ce qui est en cours
  $('[data-preview]').addEventListener('click', function (e) {
    if (!(dirty.fr || dirty.en)) { return; }
    e.preventDefault();
    var win = window.open('about:blank', '_blank');
    var href = this.href;
    saveAll(true).then(function () { if (win) { win.location = href; } });
  });

  var take = $('[data-take-lock]');
  if (take) {
    take.addEventListener('click', function () {
      post('/redaction/articles/' + id + '/verrou', { force: '1' }).then(function () { window.location.reload(); });
    });
  }

  // ---------- Copie de secours après coupure ----------

  var backups = langs.map(function (lang) {
    var raw = read(storageKey(lang));
    if (!raw) { return null; }
    try { var b = JSON.parse(raw); return b.at > serverUpdated ? { lang: lang, data: b.data } : null; } catch (e) { return null; }
  }).filter(Boolean);
  if (editable && backups.length) {
    var notice = $('[data-restore]');
    notice.hidden = false;
    $('[data-restore-yes]').addEventListener('click', function () {
      backups.forEach(function (b) {
        ['kicker', 'title', 'lede', 'description'].forEach(function (name) { if (b.data[name] !== undefined) { field(b.lang, name).value = b.data[name]; } });
        editors[b.lang].isReady.then(function () { return editors[b.lang].render(b.data.blocks); }).then(function () { markDirty(b.lang); });
      });
      notice.hidden = true;
    });
    $('[data-restore-no]').addEventListener('click', function () {
      backups.forEach(function (b) { store(storageKey(b.lang), null); });
      notice.hidden = true;
    });
  }

  // ---------- Commentaires internes ----------

  function currentBlockId() {
    var editor = editors[current];
    try {
      var index = editor.blocks.getCurrentBlockIndex();
      var block = index >= 0 ? editor.blocks.getBlockByIndex(index) : null;
      return block ? block.id : null;
    } catch (e) { return null; }
  }

  var noteAdd = $('[data-note-add]');
  if (noteAdd) {
    var blockId = null;
    root.addEventListener('focusin', function (e) { if (e.target.closest('.editor__blocks')) { blockId = currentBlockId(); } });
    noteAdd.addEventListener('click', function () {
      var body = $('[data-note-body]');
      if (!body.value.trim()) { return; }
      post('/redaction/articles/' + id + '/notes', { body: body.value, lang: current, block_id: blockId }).then(function (res) {
        if (!res.body.ok) { showError(res.body.message); return; }
        var list = $('[data-notes-list]');
        var empty = $('[data-empty]', list);
        if (empty) { empty.remove(); }
        var li = el('li', { 'class': 'note', 'data-note': res.body.id });
        li.appendChild(el('p', {}, body.value));
        li.appendChild(el('p', { 'class': 'hint' }, res.body.author + ', à l’instant · ' + current.toUpperCase()));
        list.appendChild(li);
        body.value = '';
      });
    });
  }
  $$('[data-resolve]').forEach(function (button) {
    button.addEventListener('click', function () {
      post('/redaction/articles/' + id + '/notes/' + button.dataset.resolve + '/resoudre', {}).then(function (res) {
        if (!res.body.ok) { showError(res.body.message); return; }
        button.closest('.note').classList.add('note--resolved');
        button.remove();
      });
    });
  });
})();
