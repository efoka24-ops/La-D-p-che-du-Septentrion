// Listes réordonnables (une, dossiers) : glisser-déposer, boutons au clavier, ajout depuis une liste.
(function () {
  'use strict';
  document.querySelectorAll('[data-sortable]').forEach(function (list) {
    var form = list.closest('form');
    var template = form.querySelector('[data-sortable-template]');
    var add = form.querySelector('[data-sortable-add]');
    var max = parseInt(list.dataset.max || '0', 10);
    var dragged = null;

    function ids() {
      return Array.prototype.map.call(list.querySelectorAll('input[name="article_id[]"]'), function (i) { return i.value; });
    }

    list.addEventListener('click', function (e) {
      var btn = e.target.closest('button');
      if (!btn) return;
      var item = btn.closest('li');
      if (btn.hasAttribute('data-remove')) {
        item.remove();
      } else if (btn.dataset.move === '-1' && item.previousElementSibling) {
        list.insertBefore(item, item.previousElementSibling);
        btn.focus();
      } else if (btn.dataset.move === '1' && item.nextElementSibling) {
        list.insertBefore(item.nextElementSibling, item);
        btn.focus();
      }
    });

    list.addEventListener('dragstart', function (e) {
      dragged = e.target.closest('li');
      if (dragged) dragged.classList.add('is-dragging');
    });
    list.addEventListener('dragend', function () {
      if (dragged) dragged.classList.remove('is-dragging');
      dragged = null;
    });
    list.addEventListener('dragover', function (e) {
      if (!dragged) return;
      e.preventDefault();
      var over = e.target.closest('li');
      if (!over || over === dragged) return;
      var box = over.getBoundingClientRect();
      list.insertBefore(dragged, e.clientY > box.top + box.height / 2 ? over.nextElementSibling : over);
    });

    if (add && template) {
      add.addEventListener('change', function () {
        var value = add.value;
        if (!value) return;
        if (ids().indexOf(value) !== -1) { add.value = ''; return; }
        if (max && ids().length >= max) { alert('La liste compte ' + max + ' positions au plus.'); add.value = ''; return; }
        var item = template.content.firstElementChild.cloneNode(true);
        item.querySelector('input[name="article_id[]"]').value = value;
        item.querySelector('.sortable__title').textContent = add.options[add.selectedIndex].text;
        list.appendChild(item);
        add.value = '';
      });
    }
  });
})();
