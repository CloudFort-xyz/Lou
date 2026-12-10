/* Lou admin, entry form fields (views/_field.php, _reorder.php): rich text, repeating rows and manual order. Needs admin.js. */
(function () {
  'use strict';
  var t = window.LouAdmin.t;

  // Entry and page fields forms (views/_field.php). Rich text: the textarea (what works without JavaScript) becomes the shared
  // formatted-text editor (rich.js, the same one as in the page editor); the server sanitises what it sends.
  function cleanHtml(html) {
    var doc = new DOMParser().parseFromString('<div>' + html + '</div>', 'text/html');
    doc.querySelectorAll('script,style,iframe,object,embed,form,link,meta').forEach(function (n) { n.remove(); });
    doc.querySelectorAll('*').forEach(function (n) {
      Array.prototype.slice.call(n.attributes).forEach(function (a) {
        if (/^on/i.test(a.name) || (a.name === 'href' && /^\s*javascript:/i.test(a.value)) || a.name === 'style') n.removeAttribute(a.name);
      });
    });
    return doc.body.firstChild ? doc.body.firstChild.innerHTML : '';
  }
  var pagesByLang = {};
  function linkPages(lang) {
    return function () {
      if (!pagesByLang[lang]) {
        pagesByLang[lang] = fetch(window.LouAdmin.self + '?r=link-pages&lang=' + encodeURIComponent(lang), { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
          .then(function (r) { return r.json(); })
          .then(function (d) { if (!d.ok) throw new Error(d.message || ''); return d.pages; });
        pagesByLang[lang].catch(function () { delete pagesByLang[lang]; });
      }
      return pagesByLang[lang];
    };
  }
  function enhanceRich(area) {
    var wrap = document.createElement('div');
    wrap.className = 'rich-box';
    var box = document.createElement('div');
    box.className = 'rich-edit';
    box.contentEditable = 'true';
    box.setAttribute('role', 'textbox');
    box.setAttribute('aria-multiline', 'true');
    var label = area.closest('label');
    // the field name is the first text in the label, or in its .field-label (which also holds the * and notes)
    var name = label && (label.querySelector('.field-label') || label).firstChild;
    if (name && name.nodeType === 3) box.setAttribute('aria-label', name.nodeValue.trim());
    box.innerHTML = cleanHtml(area.value);
    var lang = area.form && area.form.elements.lang ? area.form.elements.lang.value : '';
    var rich = window.LouRich.attach(box, { t: t, block: true, pages: linkPages(lang), buttonClass: 'btn btn-small',
      onChange: function () { area.value = rich.value(); } });
    rich.toolbar.classList.add('rich-bar');
    box.addEventListener('input', function () { area.value = rich.value(); });
    // a required rich text field: the hidden textarea can't show the browser's own message, so the form says it here
    var required = area.required;
    area.required = false;
    if (required && area.form) {
      var msg = document.createElement('p');
      msg.className = 'field-error';
      msg.setAttribute('role', 'alert');
      msg.hidden = true;
      msg.textContent = t('Fill in this field.');
      wrap.appendChild(msg);
      area.form.addEventListener('submit', function (e) {
        if (!wrap.isConnected) return;
        area.value = rich.value();
        var empty = !box.textContent.trim();
        msg.hidden = !empty;
        if (empty) { e.preventDefault(); box.focus(); }
      }, true); // before admin.js marks the form busy
    } else if (area.form) {
      area.form.addEventListener('submit', function () { area.value = rich.value(); });
    }
    area.hidden = true;
    wrap.insertBefore(box, wrap.firstChild);
    wrap.insertBefore(rich.toolbar, box);
    area.parentNode.insertBefore(wrap, area);
  }
  document.querySelectorAll('textarea[data-rich]').forEach(function (area) {
    if (!area.closest('[data-spare]')) enhanceRich(area); // a spare row's are enhanced in each copy
  });
  // Repeating rows: the spare row (filled in to add a row without JavaScript) becomes an "Add row" button, and rows
  // can move up and down. Inputs are posted in page order, so moving a row changes the order that is saved.
  document.querySelectorAll('.list-field').forEach(function (list) {
    var spare = list.querySelector(':scope > .list-row[data-spare]');
    if (!spare) return;
    var name = list.dataset.list, files = list.dataset.files;
    function tools(row) {
      if (row.querySelector(':scope > .row-tools')) return;
      var box = document.createElement('div');
      box.className = 'row-tools';
      [['↑', t('Move up'), -1], ['↓', t('Move down'), 1]].forEach(function (b) {
        var btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'btn btn-small';
        btn.textContent = b[0];
        btn.setAttribute('aria-label', b[1]);
        btn.title = b[1];
        btn.addEventListener('click', function () {
          var other = b[2] < 0 ? row.previousElementSibling : row.nextElementSibling;
          if (!other || !other.classList.contains('list-row') || other === spare) return;
          b[2] < 0 ? list.insertBefore(row, other) : list.insertBefore(other, row);
        });
        box.appendChild(btn);
      });
      row.appendChild(box);
    }
    list.querySelectorAll(':scope > .list-row:not([data-spare])').forEach(tools);
    spare.hidden = true;
    var add = document.createElement('button');
    add.type = 'button';
    add.className = 'btn';
    add.textContent = t('Add row');
    add.addEventListener('click', function () {
      var i = spare.dataset.index, next = list.dataset.next;
      var row = spare.cloneNode(true);
      row.hidden = false;
      row.removeAttribute('data-spare');
      row.dataset.index = next;
      row.querySelectorAll('[name]').forEach(function (el) {
        el.name = el.name.split(name + '[' + i + ']').join(name + '[' + next + ']').split(files + i + '__').join(files + next + '__');
      });
      list.dataset.next = String(Number(next) + 1);
      list.insertBefore(row, spare);
      row.querySelectorAll('textarea[data-rich]').forEach(enhanceRich);
      tools(row);
      var first = row.querySelector('input:not([type=hidden]),textarea,select');
      if (first) first.focus();
    });
    list.appendChild(add);
  });

  // Manual order of entries (views/_reorder.php): drag an item, or use its ↑/↓ buttons. The hidden ids are posted in
  // page order, so moving an item changes the saved order. Without JavaScript the list just shows the current order.
  document.querySelectorAll('[data-reorder]').forEach(function (list) {
    var dragged = null;
    list.querySelectorAll(':scope > li').forEach(function (li) {
      var box = document.createElement('span');
      box.className = 'row-tools';
      [['↑', t('Move up'), -1], ['↓', t('Move down'), 1]].forEach(function (b) {
        var btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'btn btn-small';
        btn.textContent = b[0];
        btn.setAttribute('aria-label', b[1]);
        btn.title = b[1];
        btn.addEventListener('click', function () {
          var other = b[2] < 0 ? li.previousElementSibling : li.nextElementSibling;
          if (!other) return;
          b[2] < 0 ? list.insertBefore(li, other) : list.insertBefore(other, li);
          btn.focus();
        });
        box.appendChild(btn);
      });
      li.appendChild(box);
      li.addEventListener('dragstart', function (e) {
        dragged = li;
        li.classList.add('is-dragged');
        e.dataTransfer.effectAllowed = 'move';
        e.dataTransfer.setData('text/plain', '');
      });
      li.addEventListener('dragend', function () { li.classList.remove('is-dragged'); dragged = null; });
      li.addEventListener('dragover', function (e) {
        if (!dragged || dragged === li) return;
        e.preventDefault();
        var r = li.getBoundingClientRect();
        list.insertBefore(dragged, e.clientY > r.top + r.height / 2 ? li.nextElementSibling : li);
      });
    });
  });
})();
