/* Lou admin: confirmations, busy buttons, copy buttons, local times, the mobile menu, and the parent side of the inline editor. */
(function () {
  'use strict';
  var body = document.body;
  var csrf = body.dataset.csrf;
  var self = body.dataset.self;

  // Translations for the admin language (I18n::JS in PHP); English is the key and the fallback.
  var strings = {};
  try { strings = JSON.parse(body.dataset.i18n || '{}'); } catch (e) { strings = {}; }
  function t(text, vars) {
    var s = strings[text] || text;
    return s.replace(/\{([a-z_]+)\}/g, function (m, k) { return vars && k in vars ? vars[k] : m; });
  }

  // A confirm on a single button (forms with several actions, such as a redirect row).
  document.querySelectorAll('button[data-confirm]').forEach(function (b) {
    b.addEventListener('click', function (e) { if (!window.confirm(b.dataset.confirm)) e.preventDefault(); });
  });

  // Confirm, then mark the form busy: publishing, backups and updates take a few seconds, and a second
  // click would send the request again. The button is disabled a tick later, after the browser has read
  // its name/value into the request.
  document.querySelectorAll('form').forEach(function (f) {
    f.addEventListener('submit', function (e) {
      if (f.dataset.confirm && !window.confirm(f.dataset.confirm)) { e.preventDefault(); return; }
      if (e.defaultPrevented || f.method.toLowerCase() !== 'post' || f.hasAttribute('data-no-busy')) return;
      var button = e.submitter || f.querySelector('button[type=submit]');
      if (!button || button.disabled) return;
      setTimeout(function () {
        button.dataset.label = button.textContent;
        button.textContent = t('Working…');
        button.disabled = true;
        f.setAttribute('aria-busy', 'true');
      }, 0);
    });
  });
  // Entry form (views/entry.php). Rich text: the textarea (what works without JavaScript) becomes a small
  // formatted-text box with a toolbar; the server sanitises what it sends, as for the inline editor.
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
  function enhanceRich(area) {
    var box = document.createElement('div');
    box.className = 'rich-box';
    box.contentEditable = 'true';
    box.setAttribute('role', 'textbox');
    box.setAttribute('aria-multiline', 'true');
    box.innerHTML = cleanHtml(area.value);
    var bar = document.createElement('div');
    bar.className = 'rich-bar';
    bar.setAttribute('role', 'toolbar');
    [['bold', 'B', t('Bold')], ['italic', 'I', t('Italic')], ['h2', 'H2', t('Heading')], ['h3', 'H3', t('Subheading')],
     ['insertUnorderedList', '•', t('Bulleted list')], ['insertOrderedList', '1.', t('Numbered list')],
     ['createLink', '🔗', t('Link')], ['removeFormat', '⌫', t('Plain text')]].forEach(function (b) {
      var btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'btn btn-small';
      btn.textContent = b[1];
      btn.title = b[2];
      btn.setAttribute('aria-label', b[2]);
      btn.addEventListener('click', function () {
        box.focus();
        if (b[0] === 'h2' || b[0] === 'h3') {
          document.execCommand('formatBlock', false, b[0]);
        } else if (b[0] === 'createLink') {
          var url = window.prompt(t('Link address (https://… or /page/)'), 'https://');
          if (url && !/^\s*javascript:/i.test(url)) document.execCommand('createLink', false, url);
        } else if (b[0] === 'removeFormat') {
          document.execCommand('removeFormat');
          document.execCommand('formatBlock', false, 'p');
        } else {
          document.execCommand(b[0]);
        }
        area.value = box.innerHTML;
      });
      bar.appendChild(btn);
    });
    box.addEventListener('input', function () { area.value = box.innerHTML; });
    area.hidden = true;
    area.removeAttribute('required');
    area.parentNode.insertBefore(bar, area);
    area.parentNode.insertBefore(box, area);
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

  // Media picker (views/media.php, SPEC 8): a button with data-media-pick="image|video|file|any" and
  // data-media-target="<input id>" opens a list of the library's files; picking one puts its address into that
  // input (and into the <img> named by data-media-preview). Without JavaScript the button stays hidden.
  var picker = null;
  function openPicker(button) {
    var target = document.getElementById(button.dataset.mediaTarget);
    if (!target) return;
    if (!picker) {
      picker = document.createElement('dialog');
      picker.className = 'media-picker';
      picker.innerHTML = '<form method="dialog" class="stack"><h2></h2><label><span></span> <input type="search"></label>'
        + '<p class="muted" hidden></p><ul class="media-grid media-pick-grid"></ul><div class="row"><button class="btn btn-link" value="cancel"></button></div></form>';
      picker.querySelector('h2').textContent = t('Choose from Media');
      picker.querySelector('label span').textContent = t('Search');
      picker.querySelector('button').textContent = t('Cancel');
      body.appendChild(picker);
      picker.querySelector('input').addEventListener('input', function () {
        var q = this.value.toLowerCase();
        picker.querySelectorAll('.media-pick-grid li').forEach(function (li) { li.hidden = q !== '' && li.dataset.name.indexOf(q) < 0; });
      });
    }
    var list = picker.querySelector('.media-pick-grid');
    var note = picker.querySelector('p');
    list.textContent = '';
    note.hidden = false;
    note.textContent = t('Loading…');
    picker.querySelector('input').value = '';
    picker.showModal();
    fetch(self + '?r=media-list&type=' + encodeURIComponent(button.dataset.mediaPick || 'any'), { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
      .then(function (r) { return r.json(); })
      .then(function (res) {
        var items = res.items || [];
        note.hidden = items.length > 0;
        note.textContent = t('No files of this kind yet. Upload them on the Media page.');
        items.forEach(function (it) {
          var li = document.createElement('li');
          li.className = 'media-card';
          li.dataset.name = it.name.toLowerCase();
          var b = document.createElement('button');
          b.type = 'button';
          if (it.thumb) {
            var img = document.createElement('img');
            img.src = it.thumb; img.alt = ''; img.loading = 'lazy';
            if (it.width) { img.width = it.width; img.height = it.height; }
            b.appendChild(img);
          } else {
            var tile = document.createElement('span');
            tile.className = 'media-tile media-tile-' + it.type;
            tile.textContent = it.ext.toUpperCase();
            b.appendChild(tile);
          }
          var name = document.createElement('span');
          name.className = 'media-name';
          name.textContent = it.name;
          b.appendChild(name);
          b.addEventListener('click', function () {
            target.value = it.src;
            target.dispatchEvent(new Event('change', { bubbles: true }));
            var preview = button.dataset.mediaPreview && document.getElementById(button.dataset.mediaPreview);
            if (preview && it.thumb) { preview.src = it.thumb; preview.hidden = false; }
            var label = button.dataset.mediaLabel && document.getElementById(button.dataset.mediaLabel);
            if (label) label.textContent = it.name;
            picker.close();
          });
          li.appendChild(b);
          list.appendChild(li);
        });
      }, function () { note.textContent = t('Failed'); });
  }
  document.querySelectorAll('[data-media-pick]').forEach(function (b) {
    b.hidden = false;
    b.addEventListener('click', function () { openPicker(b); });
  });

  // Media page: files dropped on the upload box are uploaded at once (choosing them in the file dialog too).
  document.querySelectorAll('[data-media-upload]').forEach(function (form) {
    var input = form.querySelector('input[type=file]');
    var drop = form.querySelector('.media-drop');
    input.addEventListener('change', function () { if (input.files.length) form.requestSubmit ? form.requestSubmit() : form.submit(); });
    ['dragenter', 'dragover'].forEach(function (ev) {
      drop.addEventListener(ev, function (e) { e.preventDefault(); drop.classList.add('is-over'); });
    });
    ['dragleave', 'drop'].forEach(function (ev) {
      drop.addEventListener(ev, function () { drop.classList.remove('is-over'); });
    });
    drop.addEventListener('drop', function (e) {
      e.preventDefault();
      if (e.dataTransfer && e.dataTransfer.files.length) {
        input.files = e.dataTransfer.files;
        input.dispatchEvent(new Event('change'));
      }
    });
  });

  // Profile: show a colour theme as soon as it is picked. It is kept only when the form is saved.
  document.querySelectorAll('input[name=accent]').forEach(function (r) {
    r.addEventListener('change', function () {
      if (r.value) document.documentElement.dataset.accent = r.value;
      else delete document.documentElement.dataset.accent;
    });
  });
  // Coming back with the browser's Back button can show the page as it was left: undo the busy state.
  window.addEventListener('pageshow', function (e) {
    if (!e.persisted) return;
    document.querySelectorAll('button[data-label]').forEach(function (b) {
      b.textContent = b.dataset.label; b.disabled = false; delete b.dataset.label;
      b.form && b.form.removeAttribute('aria-busy');
    });
  });

  // Copy buttons: data-copy="<id>" copies that element's value (inputs) or its text, exactly as shown.
  function copyText(text) {
    if (navigator.clipboard && window.isSecureContext) return navigator.clipboard.writeText(text);
    // Plain http (no Clipboard API): copy through a temporary, off-screen text area.
    return new Promise(function (resolve, reject) {
      var t = document.createElement('textarea');
      t.value = text;
      t.setAttribute('readonly', '');
      t.className = 'sr';
      body.appendChild(t);
      t.select();
      var ok = false;
      try { ok = document.execCommand('copy'); } catch (err) { ok = false; }
      body.removeChild(t);
      ok ? resolve() : reject(new Error('copy failed'));
    });
  }
  document.addEventListener('click', function (e) {
    var b = e.target.closest ? e.target.closest('[data-copy]') : null;
    if (!b) return;
    var src = document.getElementById(b.dataset.copy);
    if (!src) return;
    var label = b.dataset.copyLabel || b.textContent;
    b.dataset.copyLabel = label;
    copyText('value' in src && src.tagName !== 'BUTTON' ? src.value : src.textContent).then(function () {
      b.textContent = t('Copied');
      b.classList.add('is-done');
    }, function () {
      b.textContent = t('Press Ctrl+C');
      if (src.select) src.select();
    }).then(function () {
      clearTimeout(b._t);
      b._t = setTimeout(function () { b.textContent = label; b.classList.remove('is-done'); }, 1600);
    });
  });

  // Accordions: "Expand all / Collapse all" for a group of <details>, and open the one a #link points at.
  // data-fold-items limits the button to some of them (the folding sections of a settings page, not the
  // "Technical details" inside them).
  function foldItems(b) {
    var box = document.querySelector(b.dataset.foldAll);
    return box ? box.querySelectorAll(b.dataset.foldItems ? 'details' + b.dataset.foldItems : 'details') : [];
  }
  function syncFoldButtons() {
    document.querySelectorAll('[data-fold-all]').forEach(function (b) {
      var items = foldItems(b);
      var closed = Array.prototype.filter.call(items, function (d) { return !d.open; }).length;
      b.textContent = closed ? t('Expand all') : t('Collapse all');
      b.hidden = !items.length;
    });
  }
  document.querySelectorAll('[data-fold-all]').forEach(function (b) {
    b.addEventListener('click', function () {
      var items = foldItems(b);
      var open = Array.prototype.some.call(items, function (d) { return !d.open; });
      items.forEach(function (d) { d.open = open; });
      syncFoldButtons();
    });
  });
  // Folding settings sections (Lou\Admin\FoldCard) stay as they were left on each page, in this browser only.
  var foldKey = 'lou.folds.' + (new URLSearchParams(location.search).get('r') || 'dashboard');
  var foldState = {};
  try { foldState = JSON.parse(localStorage.getItem(foldKey) || '{}') || {}; } catch (e) { /* storage blocked */ }
  document.querySelectorAll('details.fold-card[id]').forEach(function (d) {
    if (typeof foldState[d.id] === 'boolean') d.open = foldState[d.id];
  });
  document.addEventListener('toggle', function (e) {
    syncFoldButtons();
    var d = e.target;
    if (!d.classList || !d.classList.contains('fold-card') || !d.id) return;
    // only what differs from the page's own default is kept, so a section the page opens by itself still does
    if (d.open === d.hasAttribute('data-open')) delete foldState[d.id]; else foldState[d.id] = d.open;
    try { localStorage.setItem(foldKey, JSON.stringify(foldState)); } catch (err) { /* storage blocked */ }
  }, true); // toggle doesn't bubble, so listen while capturing
  syncFoldButtons();
  function openHash() {
    var target = location.hash.length > 1 ? document.getElementById(decodeURIComponent(location.hash.slice(1))) : null;
    var opened = false;
    for (var el = target; el; el = el.parentElement) if (el.tagName === 'DETAILS' && !el.open) { el.open = true; opened = true; }
    if (opened) target.scrollIntoView({ block: 'start' });
  }
  window.addEventListener('hashchange', openHash);
  openHash();

  // Times without a chosen time zone are rendered in UTC: show them in the browser's time zone, in the
  // user's date format (<body data-date data-time>, the PHP tokens Y m d H i g A). UTC stays in the tooltip.
  // Times with data-fixed were already rendered in the time zone picked under Profile.
  var pad = function (n) { return (n < 10 ? '0' : '') + n; };
  function format(d, pattern) {
    return pattern.replace(/[YmdHigA]/g, function (c) {
      switch (c) {
        case 'Y': return d.getFullYear();
        case 'm': return pad(d.getMonth() + 1);
        case 'd': return pad(d.getDate());
        case 'H': return pad(d.getHours());
        case 'i': return pad(d.getMinutes());
        case 'g': return d.getHours() % 12 || 12;
        default: return d.getHours() < 12 ? 'AM' : 'PM';
      }
    });
  }
  var datePattern = body.dataset.date || 'Y-m-d';
  var timePattern = body.dataset.time || 'H:i';
  document.querySelectorAll('time[datetime]:not([data-fixed])').forEach(function (el) {
    var d = new Date(el.getAttribute('datetime'));
    if (isNaN(d.getTime())) return;
    el.title = el.textContent;
    el.textContent = format(d, el.hasAttribute('data-date') ? datePattern : datePattern + ' ' + timePattern);
  });

  // small screens: the side menu opens from the top bar button
  var toggle = document.getElementById('menu-toggle');
  if (toggle) {
    toggle.addEventListener('click', function () {
      var open = body.classList.toggle('menu-open');
      toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
    });
    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape' && body.classList.contains('menu-open')) { body.classList.remove('menu-open'); toggle.setAttribute('aria-expanded', 'false'); toggle.focus(); }
    });
  }

  // admins: the daily update check runs in the background, so no page waits for GitHub (Updater::autoCheckDue)
  if (body.hasAttribute('data-update-check')) {
    var fd = new FormData();
    fd.append('_csrf', csrf);
    fetch(self + '?r=update-auto', { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'Accept': 'application/json', 'X-Lou-CSRF': csrf } })
      .catch(function () {});
  }

  // SMTP settings: follow the usual port when the encryption changes (only if the port is still a default one)
  var secure = document.getElementById('smtp-secure');
  var port = document.getElementById('smtp-port');
  if (secure && port) {
    secure.addEventListener('change', function () {
      if (['', '25', '465', '587'].indexOf(port.value) !== -1) port.value = { tls: '587', ssl: '465', '': '25' }[secure.value];
    });
  }

  // Email settings: the sender address is only required when emails are really sent (MailSettings::fromInput)
  var transport = document.getElementById('mail-transport');
  var from = document.getElementById('mail-from');
  if (transport && from) {
    var syncFrom = function () { from.required = transport.value !== 'log'; };
    transport.addEventListener('change', syncFrom);
    syncFrom();
  }

  document.querySelectorAll('[data-select]').forEach(function (i) {
    i.addEventListener('focus', function () { i.select(); });
  });

  // Menu editor (Pages → Menu): move, nest and remove items with buttons, then save the structure as JSON.
  var menuForm = document.getElementById('menu-form');
  if (menuForm) {
    var tree = menuForm.querySelector('.menu-tree');
    var outside = menuForm.querySelector('.menu-outside');
    var maxDepth = parseInt(tree.dataset.maxDepth, 10) || 2;
    var dirty = false;
    var kids = function (list) { return list ? Array.prototype.filter.call(list.children, function (n) { return n.tagName === 'LI'; }) : []; };
    var sub = function (li, create) {
      var ol = li.querySelector(':scope > ol');
      if (!ol && create) { ol = document.createElement('ol'); li.appendChild(ol); }
      return ol;
    };
    var depthOf = function (li) { var d = 0; for (var n = li; n && n !== tree; n = n.parentElement) if (n.tagName === 'LI') d++; return d; };
    var height = function (li) { return 1 + kids(sub(li)).reduce(function (m, c) { return Math.max(m, height(c)); }, 0); };
    var walk = function (list) {
      return kids(list).map(function (li) {
        var extra = {};
        try { extra = JSON.parse(li.dataset.extra || '{}'); } catch (e) { extra = {}; }
        return { page: li.dataset.page, extra: extra, children: walk(sub(li)) };
      });
    };
    var refresh = function () {
      tree.querySelectorAll('ol').forEach(function (ol) { if (!kids(ol).length) ol.remove(); });
      tree.querySelectorAll('li').forEach(function (li) {
        var prev = li.previousElementSibling;
        var b = function (act) { return li.querySelector(':scope > .menu-row [data-act="' + act + '"]'); };
        b('up').disabled = !prev;
        b('down').disabled = !li.nextElementSibling;
        b('out').disabled = li.parentElement === tree;
        b('in').disabled = !prev || depthOf(prev) + height(li) > maxDepth;
      });
      menuForm.querySelector('.menu-empty').hidden = kids(tree).length > 0;
      menuForm.elements.menu.value = JSON.stringify(walk(tree));
    };
    var announce = function (text) { document.getElementById('menu-status').textContent = text; };
    menuForm.addEventListener('click', function (e) {
      var btn = e.target.closest('button[data-act]');
      if (!btn) return;
      var li = btn.closest('li');
      var act = btn.dataset.act;
      var prev = li.previousElementSibling, next = li.nextElementSibling;
      if (act === 'up' && prev) li.parentElement.insertBefore(li, prev);
      else if (act === 'down' && next) li.parentElement.insertBefore(next, li);
      else if (act === 'in' && prev) sub(prev, true).appendChild(li);
      else if (act === 'out' && li.parentElement !== tree) { var parent = li.parentElement.closest('li'); parent.parentElement.insertBefore(li, parent.nextElementSibling); }
      else if (act === 'remove') {
        // its submenu stays in the menu, in its place
        kids(sub(li)).forEach(function (c) { li.parentElement.insertBefore(c, li); });
        outside.appendChild(li);
      } else if (act === 'add') tree.appendChild(li);
      else return;
      dirty = true;
      refresh();
      announce(act === 'remove' ? t('Removed from the menu.') : act === 'add' ? t('Added to the menu.') : t('Moved.'));
      // keep the keyboard where it was: the same button, or the first one that still works
      var target = btn.disabled || btn.offsetParent === null ? Array.prototype.filter.call(
        li.querySelectorAll(':scope > .menu-row button'), function (b) { return !b.disabled && b.offsetParent !== null; })[0] : btn;
      if (target) target.focus();
    });
    menuForm.addEventListener('input', function () { dirty = true; });
    menuForm.addEventListener('submit', function () { dirty = false; });
    window.addEventListener('beforeunload', function (e) { if (dirty) { e.preventDefault(); e.returnValue = ''; } });
    refresh();
  }

  var editor = document.querySelector('.editor');
  if (!editor) return;
  var frame = document.getElementById('preview');
  var status = document.getElementById('status');
  var state = { page: editor.dataset.page, lang: editor.dataset.lang };

  function post(route, data) {
    var fd = data instanceof FormData ? data : new FormData();
    if (!(data instanceof FormData)) Object.keys(data).forEach(function (k) { fd.append(k, data[k]); });
    fd.append('page', state.page);
    fd.append('lang', state.lang);
    return fetch(self + '?r=' + route, {
      method: 'POST', body: fd, credentials: 'same-origin',
      headers: { 'Accept': 'application/json', 'X-Lou-CSRF': csrf }
    }).then(function (r) { return r.json().catch(function () { return { ok: false, message: t('Server error ({status})', { status: r.status }) }; }); });
  }

  function say(text, error) {
    status.textContent = text;
    status.className = error ? 'alert alert-error' : 'muted';
  }

  // undo / redo (server side, per page; see EditHistory.php)
  var undoBtn = document.getElementById('undo');
  var redoBtn = document.getElementById('redo');
  function setHistory(h) {
    if (!h) return;
    [[undoBtn, h.undo, t('Undo: {label}'), t('Nothing to undo')], [redoBtn, h.redo, t('Redo: {label}'), t('Nothing to redo')]].forEach(function (b) {
      b[0].disabled = !b[1];
      b[0].title = b[1] ? b[2].replace('{label}', b[1]) : b[3];
    });
  }
  setHistory({ undo: undoBtn.dataset.label || null, redo: redoBtn.dataset.label || null });
  function undoRedo(which) {
    var btn = which === 'undo' ? undoBtn : redoBtn;
    if (btn.disabled) return;
    btn.disabled = true;
    say(which === 'undo' ? t('Undoing…') : t('Redoing…'));
    post(which, {}).then(function (res) {
      if (res.ok) {
        done(res);
        var label = res.done.label + (res.done.lang !== state.lang ? ' (' + res.done.lang.toUpperCase() + ')' : '');
        say(which === 'undo' ? t('Undone: {label}.', { label: label }) : t('Redone: {label}.', { label: label }));
      } else {
        say(res.message || t('Failed'), true);
        refreshHistory();
      }
    });
  }
  undoBtn.addEventListener('click', function () { undoRedo('undo'); });
  redoBtn.addEventListener('click', function () { undoRedo('redo'); });
  function shortcut(e) {
    if (!(e.ctrlKey || e.metaKey) || e.altKey) return null;
    var k = e.key.toLowerCase();
    if (k === 'z') return e.shiftKey ? 'redo' : 'undo';
    if (k === 'y' && !e.shiftKey) return 'redo';
    return null;
  }
  document.addEventListener('keydown', function (e) {
    var el = e.target;
    if (el && (el.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(el.tagName))) return; // let fields undo their own typing
    var which = shortcut(e);
    if (which) { e.preventDefault(); undoRedo(which); }
  });

  // text being typed is kept in localStorage by editor.js until the server has it
  function unsavedKey(field) { return 'lou:unsaved:' + state.page + ':' + state.lang + ':' + field; }
  function forget(field) { try { localStorage.removeItem(unsavedKey(field)); } catch (e) { /* storage blocked */ } }

  function reloadPreview(path, flash) {
    var win = frame.contentWindow;
    var y = win ? win.scrollY : 0;
    var url = new URL(frame.src, location.href);
    if (path) {
      var prefix = url.pathname.match(/^\/[a-z0-9_-]+\/p\/[a-f0-9]{32}/)[0];
      url.pathname = prefix + path;
    } else if (win) {
      url = new URL(win.location.href);
    }
    url.searchParams.set('_', Date.now());
    frame.addEventListener('load', function once() {
      frame.removeEventListener('load', once);
      try { frame.contentWindow.scrollTo(0, y); } catch (e) { /* ignore */ }
      if (flash) frame.contentWindow.postMessage({ lou: 'flash', item: flash }, location.origin);
    });
    frame.src = url.toString();
  }

  function done(res, path, flash) {
    if (res.ok) {
      say(res.draft ? t('Saved to your draft.') : t('Saved.'));
      setHistory(res.history);
      reloadPreview(path, flash);
    } else {
      say(res.message || t('Saving failed'), true);
      reloadPreview();
    }
  }

  // page settings
  var metaForm = document.getElementById('meta-form');
  metaForm.addEventListener('submit', function (e) {
    e.preventDefault();
    say(t('Saving…'));
    post('meta', new FormData(metaForm)).then(function (res) { done(res, res.path); });
  });

  function refreshHistory() { loadMeta(); }

  function loadMeta() {
    fetch(self + '?r=meta&page=' + encodeURIComponent(state.page) + '&lang=' + encodeURIComponent(state.lang), {
      headers: { Accept: 'application/json' }, credentials: 'same-origin'
    }).then(function (r) { return r.json(); }).then(function (m) {
      if (!m.ok) return;
      ['title', 'description', 'menu_label', 'slug'].forEach(function (k) {
        if (metaForm.elements[k]) metaForm.elements[k].value = m[k] || '';
      });
      if (metaForm.elements.slug) metaForm.elements.slug.closest('label').hidden = m.special;
      if (m.seo) {
        seo = m.seo;
        metaForm.elements.seo_title.value = seo.seo_title || '';
        noindexBox.checked = !!seo.noindex;
        if (metaForm.elements.nosearch) {
          document.querySelector('#seo-box input[type=checkbox][name=nosearch]').checked = !!seo.nosearch;
        }
        renderSeo();
      }
      setHistory(m.history);
      document.title = t('Edit: {title}', { title: m.title }) + ' · Lou';
      document.querySelectorAll('.langs a').forEach(function (a) {
        var u = new URL(a.href);
        u.searchParams.set('page', state.page);
        a.href = u.toString();
      });
      history.replaceState(null, '', self + '?r=edit&page=' + encodeURIComponent(state.page) + '&lang=' + encodeURIComponent(state.lang));
    });
  }

  // search engines box: result and share card previews, updated while typing
  var seo = JSON.parse(editor.dataset.seo || '{}');
  var noindexBox = document.querySelector('#seo-box input[type=checkbox][name=noindex]');
  function setText(id, text) { document.getElementById(id).textContent = text; }
  function cut(text, max) { return text.length > max ? text.slice(0, max - 1).trim() + '…' : text; }
  function renderSeo() {
    var f = metaForm.elements;
    var title = f.title.value.trim(), own = f.seo_title.value.trim(), desc = f.description.value.trim();
    var site = seo.site_name || '', pattern = seo.pattern || '';
    var full = own || (pattern && site && pattern.indexOf('{page}') >= 0 && title.toLowerCase().indexOf(site.toLowerCase()) < 0
      ? pattern.replace('{page}', title).replace('{site}', site).trim() : title);
    var hidden = noindexBox.checked;
    setText('serp-url', seo.url || '');
    setText('serp-title', cut(full, 70));
    setText('serp-desc', cut(desc, 160));
    document.querySelector('#seo-box .serp').classList.toggle('serp-hidden', hidden);
    setText('serp-note', hidden ? t('This page is hidden from search engines.')
      : t('Title: {t}/60 characters. Description: {d}/160 characters.', { t: (own || title).length, d: desc.length }));
    var host = '';
    try { host = new URL(seo.url).host; } catch (e) { /* no site address yet */ }
    setText('share-domain', host);
    setText('share-title', own || title);
    setText('share-desc', cut(desc, 110));
    var img = document.getElementById('share-img');
    img.hidden = !seo.image;
    if (seo.image) img.src = (seo.image.charAt(0) === '/' ? editor.dataset.assets : '') + seo.image;
    var from = { page: t('set on this page'), content: t('first image of the page'), site: t('site default') };
    setText('seo-canonical', seo.url || '');
    setText('seo-robots', hidden ? 'noindex' : 'index, follow');
    setText('seo-image', seo.image ? seo.image + ' (' + (from[seo.image_from] || '') + ')' : t('none'));
    setText('seo-structured', (!hidden && seo.structured) || t('none'));
  }
  ['title', 'description', 'seo_title'].forEach(function (k) { metaForm.elements[k].addEventListener('input', renderSeo); });
  noindexBox.addEventListener('change', renderSeo);
  renderSeo();

  // image dialog
  var dialog = document.getElementById('image-dialog');
  var imageForm = document.getElementById('image-form');
  var imageField = null;
  document.getElementById('image-cancel').addEventListener('click', function () { dialog.close(); });
  imageForm.addEventListener('submit', function (e) {
    e.preventDefault();
    var fd = new FormData(imageForm);
    fd.append('field', imageField);
    dialog.close();
    say(t('Uploading…'));
    post('image', fd).then(function (res) { done(res); imageForm.reset(); imageForm.elements.media.value = ''; });
  });

  // messages from the preview (editor.js)
  window.addEventListener('message', function (e) {
    if (e.origin !== location.origin || e.source !== frame.contentWindow || !e.data || !e.data.lou) return;
    var m = e.data;
    if (m.lou === 'page') {
      if (m.page !== state.page || m.lang !== state.lang) {
        state.page = m.page; state.lang = m.lang;
        loadMeta();
      }
    } else if (m.lou === 'save') {
      say(t('Saving…'));
      post('save', { field: m.field, type: m.type, value: m.value }).then(function (res) {
        if (res.ok) forget(m.field);
        done(res);
      });
    } else if (m.lou === 'item') {
      say(m.action === 'delete' ? t('Deleting…') : m.action === 'duplicate' ? t('Duplicating…') : t('Moving…'));
      post('item', { item: m.item, action: m.action }).then(function (res) {
        done(res, null, res.ok && res.action !== 'delete' ? res.item : null);
        if (res.ok) {
          var what = { duplicate: t('Duplicated.'), delete: t('Deleted.'), up: t('Moved.'), down: t('Moved.') }[res.action];
          say(what + ' ' + (res.skipped.length ? t('Not changed in {langs}, because that list is different there.', { langs: res.skipped.join(', ').toUpperCase() }) : t('Saved to your draft.')));
        }
      });
    } else if (m.lou === 'key') {
      undoRedo(m.action);
    } else if (m.lou === 'image') {
      imageField = m.field;
      document.getElementById('image-site-note').hidden = !m.site;
      document.getElementById('image-current').src = m.src || '';
      imageForm.elements.alt.value = m.alt || '';
      imageForm.elements.media.value = '';
      document.getElementById('image-picked').textContent = '';
      dialog.showModal();
    }
  });

  // shareable preview links (live: the viewer reloads by itself as you save)
  function share(live) {
    var path = '/';
    try {
      path = new URL(frame.contentWindow.location.href).pathname.replace(/^\/[a-z0-9_-]+\/p\/[a-f0-9]{32}/, '') || '/';
    } catch (e) { /* ignore */ }
    var box = document.getElementById('share-result');
    var field = document.getElementById('share-url');
    var note = document.getElementById('share-note');
    note.textContent = t('Creating the link…');
    post('share', live ? { live: '1', path: path } : { days: 7 }).then(function (res) {
      if (res.ok) {
        field.value = res.url;
        box.hidden = false;
        var valid = res.live ? t('Live viewer link, valid for a day') : t('Preview link, valid for {days} days', { days: res.days });
        note.textContent = valid + '.';
        copyText(res.url).then(function () { note.textContent = t('{text}, copied to the clipboard.', { text: valid }); }, function () {});
      } else {
        note.textContent = res.message || t('Failed');
      }
    });
  }
  document.getElementById('share').addEventListener('click', function () { share(false); });
  document.getElementById('share-live').addEventListener('click', function () { share(true); });
})();
