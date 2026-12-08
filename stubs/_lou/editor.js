/* Lou inline editor: runs inside the admin's preview iframe and talks to the admin via postMessage. */
(function () {
  'use strict';
  if (window.parent === window) return; // only inside the admin
  var me = document.currentScript;
  var page = me.dataset.page, lang = me.dataset.lang;
  var origin = location.origin;
  var send = function (msg) { msg.lou = msg.lou || 'save'; window.parent.postMessage(msg, origin); };

  send({ lou: 'page', page: page, lang: lang });

  // The admin's translations (I18n::JS): the preview is same-origin with the admin page, whose <body data-i18n>
  // holds them. English is the key and the fallback, as in admin.js.
  var strings = {}, uiLang = '';
  try {
    strings = JSON.parse(window.parent.document.body.dataset.i18n || '{}');
    uiLang = window.parent.document.documentElement.lang || '';
  } catch (e) { strings = {}; }
  function t(text, vars) {
    var s = strings[text] || text;
    return s.replace(/\{([a-z_]+)\}/g, function (m, k) { return vars && k in vars ? vars[k] : m; });
  }

  // previews must never submit real forms
  document.addEventListener('submit', function (e) { e.preventDefault(); }, true);

  function el(tag, cls, text) {
    var n = document.createElement(tag);
    if (cls) n.className = cls;
    if (text) n.textContent = text;
    return n;
  }
  function button(text, title, onClick) {
    var b = el('button', '', text);
    b.type = 'button';
    if (title) { b.title = title; b.setAttribute('aria-label', title); }
    b.addEventListener('click', function (e) { e.preventDefault(); e.stopPropagation(); onClick(); });
    return b;
  }
  function typeOf(node) { return node.dataset.louType || 'text'; }
  function valueOf(node) {
    if (typeOf(node) !== 'html') return node.innerText;
    var c = node.cloneNode(true); // without the editor's own highlight classes
    c.querySelectorAll('.lou-item-on, .lou-flash').forEach(function (n) {
      n.classList.remove('lou-item-on', 'lou-flash');
      if (!n.className) n.removeAttribute('class');
    });
    var R = window.LouRich; // rich.js, loaded before this script (an editing preview built by an older Lou has none)
    return R ? R.normalise(c.innerHTML, R.allowsBlocks(node)) : c.innerHTML; // page links back to ids, tidy HTML
  }

  var bar = el('div', 'lou-editbar');
  bar.hidden = true;
  document.body.appendChild(bar);

  function hint(text) {
    bar.textContent = text;
    bar.hidden = !text;
  }

  // ------------------------------------------------------------ local backup of unsaved typing
  // The text being typed is kept in localStorage until the admin confirms the server saved it
  // (admin.js removes the entry). If the tab closes or the save fails, the next load asks what to keep.

  var prefix = 'lou:unsaved:' + page + ':' + lang + ':';
  var store = {
    get: function (k) { try { return JSON.parse(localStorage.getItem(k) || 'null'); } catch (e) { return null; } },
    set: function (k, v) { try { localStorage.setItem(k, JSON.stringify(v)); } catch (e) { /* storage full or blocked */ } },
    del: function (k) { try { localStorage.removeItem(k); } catch (e) { /* ignore */ } },
    keys: function () {
      var out = [];
      try { for (var i = 0; i < localStorage.length; i++) { var k = localStorage.key(i); if (k && k.indexOf(prefix) === 0) out.push(k); } } catch (e) { /* ignore */ }
      return out;
    }
  };

  // ------------------------------------------------------------ text and image fields

  var active = null, original = null, originalText = '', originalDom = '', backupTimer = 0;

  function backup() {
    if (!active) return;
    var value = valueOf(active);
    var key = prefix + active.dataset.louField;
    if (value.trim() === (typeOf(active) === 'html' ? original : originalText).trim()) { store.del(key); return; }
    store.set(key, { field: active.dataset.louField, type: typeOf(active), value: value,
      original: typeOf(active) === 'html' ? original : originalText, at: Date.now() });
  }

  function finish(save) {
    if (!active) return;
    var node = active, type = typeOf(node);
    var value = valueOf(node);
    clearTimeout(backupTimer);
    node.removeAttribute('contenteditable');
    node.classList.remove('lou-editing');
    if (type === 'html') send({ lou: 'text-close' }); // the sidebar editor closes
    active = null;
    hint('');
    if (!save) { node.innerHTML = originalDom; store.del(prefix + node.dataset.louField); return; }
    if (value.trim() === (type === 'html' ? original : originalText).trim()) { store.del(prefix + node.dataset.louField); return; }
    store.set(prefix + node.dataset.louField, { field: node.dataset.louField, type: type, value: value,
      original: type === 'html' ? original : originalText, at: Date.now() });
    send({ field: node.dataset.louField, type: type, value: value });
    hint(t('Saving…'));
  }

  document.addEventListener('click', function (e) {
    if (e.target.closest('.lou-itembar, .lou-restore, .lou-editbar')) return; // our own toolbars
    var node = e.target.closest('[data-lou-field]');
    if (!node) {
      if (active) {
        // first click outside only saves; it doesn't follow links
        e.preventDefault();
        e.stopPropagation();
        finish(true);
      }
      return;
    }
    if (node === active) return;
    e.preventDefault();
    e.stopPropagation();
    if (active) finish(true);
    hideItemBar();
    if (node.dataset.louType === 'image') {
      // the spot's shape and size on the page, so the image dialog can say what fits and offer a crop to it
      var box = node.getBoundingClientRect();
      send({ lou: 'image', field: node.dataset.louField, src: node.currentSrc || node.src, alt: node.alt, site: !!node.dataset.louSite,
        box: [Math.round(box.width), Math.round(box.height)], natural: [node.naturalWidth || 0, node.naturalHeight || 0],
        fit: getComputedStyle(node).objectFit || '', ratio: node.dataset.louRatio || '', content: node.dataset.louSrc || '' });
      return;
    }
    active = node;
    original = valueOf(node);
    originalText = node.innerText;
    originalDom = node.innerHTML;
    hideItemBar();
    if (typeOf(node) === 'html') {
      // Rich text opens in the admin's sidebar, in the same editor as the entry forms (rich.js): a proper toolbar, and the
      // page shows each change as it is typed (text-live). Spots that can hold paragraphs (a <div>) get headings and lists too.
      node.classList.add('lou-editing');
      send({ lou: 'text-open', field: node.dataset.louField, html: original, block: !window.LouRich || window.LouRich.allowsBlocks(node) });
      hint(t('Editing in the sidebar. Click outside or Done to save, Esc to cancel.'));
      return;
    }
    try { node.contentEditable = 'plaintext-only'; } catch (err) { node.contentEditable = 'true'; }
    if (node.contentEditable !== 'plaintext-only') node.contentEditable = 'true';
    node.focus();
    var shared = node.dataset.louSite ? t('This text is on every page.') + ' ' : '';
    hint(shared + t('Editing text. Enter or click outside to save, Esc to cancel.'));
  }, true);

  document.addEventListener('input', function () {
    if (!active) return;
    clearTimeout(backupTimer);
    backupTimer = setTimeout(backup, 400);
  });

  document.addEventListener('keydown', function (e) {
    if (!active) {
      // Ctrl+Z / Ctrl+Shift+Z / Ctrl+Y outside a field: undo/redo saved changes (done by the admin)
      if ((e.ctrlKey || e.metaKey) && !e.altKey) {
        var k = e.key.toLowerCase();
        var action = k === 'z' ? (e.shiftKey ? 'redo' : 'undo') : (k === 'y' && !e.shiftKey ? 'redo' : '');
        if (action) { e.preventDefault(); send({ lou: 'key', action: action }); }
      }
      return;
    }
    if ((e.ctrlKey || e.metaKey) && !e.altKey && !e.shiftKey && /^[biu]$/i.test(e.key)) {
      e.preventDefault(); // plain text has no formatting (and Firefox's Ctrl+B would open the bookmarks sidebar)
      return;
    }
    if (e.key === 'Escape') { e.preventDefault(); finish(false); }
    else if (e.key === 'Enter' && typeOf(active) === 'text') { e.preventDefault(); finish(true); }
  }, true);

  // paste as plain text into plain fields
  document.addEventListener('paste', function (e) {
    if (!active || typeOf(active) !== 'text') return;
    e.preventDefault();
    var text = (e.clipboardData || window.clipboardData).getData('text/plain');
    document.execCommand('insertText', false, text.replace(/\s+/g, ' '));
  });

  // ------------------------------------------------------------ repeating items and paragraphs
  // A small toolbar on the thing under the pointer: duplicate, move, delete.
  // - data-lou-item elements (list items in the JSON): the admin does the work on the server.
  // - paragraphs (any top-level block) inside a rich-text field: done right here in the HTML, then saved like a text edit.

  var itemBar = el('div', 'lou-itembar');
  itemBar.hidden = true;
  itemBar.setAttribute('role', 'toolbar');
  document.body.appendChild(itemBar);
  var current = null, kind = '', hideTimer = 0;

  function listOf(path) { return path.slice(0, path.lastIndexOf('.')); }
  function siblings(node) {
    if (kind === 'block') return Array.prototype.slice.call(node.parentNode.children);
    var list = listOf(node.dataset.louItem);
    return Array.prototype.filter.call(document.querySelectorAll('[data-lou-item]'), function (n) {
      var p = n.dataset.louItem;
      return listOf(p) === list && /^\d+$/.test(p.slice(list.length + 1));
    });
  }

  /** The top-level block (paragraph, list, heading…) of a rich-text field that contains target. */
  function blockOf(target) {
    var field = target.closest && target.closest('[data-lou-field][data-lou-type="html"]');
    if (!field || target === field) return null;
    var n = target;
    while (n && n.parentNode !== field) n = n.parentNode;
    return n && n.nodeType === 1 ? n : null;
  }

  function placeItemBar() {
    if (!current) return;
    var r = current.getBoundingClientRect();
    itemBar.style.top = Math.max(0, r.top + window.scrollY - itemBar.offsetHeight - 4) + 'px';
    itemBar.style.left = Math.max(0, r.right + window.scrollX - itemBar.offsetWidth) + 'px';
  }

  function flash(node) {
    var r = node.getBoundingClientRect();
    if (r.top < 0 || r.bottom > window.innerHeight) node.scrollIntoView({ block: 'center' });
    node.classList.add('lou-flash');
    setTimeout(function () { node.classList.remove('lou-flash'); }, 1600);
  }

  function blockAct(node, action) {
    var field = node.parentNode;
    var before = valueOf(field);
    var focus = node;
    if (action === 'duplicate') { focus = node.cloneNode(true); field.insertBefore(focus, node.nextSibling); }
    else if (action === 'up' && node.previousElementSibling) field.insertBefore(node, node.previousElementSibling);
    else if (action === 'down' && node.nextElementSibling) field.insertBefore(node.nextElementSibling, node);
    else if (action === 'delete') { focus = null; field.removeChild(node); }
    if (focus) focus.classList.remove('lou-item-on');
    var value = valueOf(field);
    store.set(prefix + field.dataset.louField, { field: field.dataset.louField, type: 'html', value: value, original: before, at: Date.now() });
    send({ field: field.dataset.louField, type: 'html', value: value });
    hint(t('Saving…'));
    if (focus) flash(focus);
  }

  function act(action) {
    var node = current, k = kind;
    hideItemBar();
    if (k === 'block') blockAct(node, action);
    else send({ lou: 'item', item: node.dataset.louItem, action: action });
  }

  /** The item toolbar's texts, for a list item or a paragraph (whole sentences, so they translate well). */
  function words() {
    return kind === 'block' ? {
      ask: t('Delete this paragraph?'), del: t('Delete this paragraph'), keep: t('Keep this paragraph'),
      dup: t('Duplicate this paragraph'), last: t('The last paragraph can\'t be deleted')
    } : {
      ask: t('Delete this item?'), del: t('Delete this item'), keep: t('Keep this item'),
      dup: t('Duplicate this item'), last: t('The last item can\'t be deleted')
    };
  }

  function fillItemBar(confirming) {
    var w = words();
    itemBar.textContent = '';
    if (confirming) {
      itemBar.appendChild(el('span', '', w.ask));
      itemBar.appendChild(button(t('Delete'), w.del, function () { act('delete'); }));
      itemBar.lastChild.className = 'lou-danger';
      itemBar.appendChild(button(t('Keep'), w.keep, function () { fillItemBar(false); }));
      itemBar.lastChild.focus();
      return;
    }
    var sib = siblings(current);
    var i = sib.indexOf(current);
    var other = sib[i + 1] || sib[i - 1];
    var horizontal = false;
    if (other && kind === 'item') {
      var a = current.getBoundingClientRect(), b = other.getBoundingClientRect();
      horizontal = Math.abs(a.top - b.top) < a.height / 2;
    }
    itemBar.appendChild(button('⧉ ' + t('Duplicate'), w.dup, function () { act('duplicate'); }));
    var up = button(horizontal ? '←' : '↑', horizontal ? t('Move left') : t('Move up'), function () { act('up'); });
    var down = button(horizontal ? '→' : '↓', horizontal ? t('Move right') : t('Move down'), function () { act('down'); });
    up.disabled = i <= 0;
    down.disabled = i === -1 || i >= sib.length - 1;
    itemBar.appendChild(up);
    itemBar.appendChild(down);
    var del = button('🗑', w.del, function () { fillItemBar(true); });
    del.disabled = sib.length <= 1;
    if (del.disabled) { del.title = w.last; del.setAttribute('aria-label', w.last); }
    itemBar.appendChild(del);
  }

  function showItemBar(node, k) {
    clearTimeout(hideTimer);
    if (node === current) return;
    // not while a text is being edited (rich text is edited in the sidebar, which would no longer match the page)
    if (active) { if (current) hideItemBar(); return; }
    if (current) current.classList.remove('lou-item-on');
    current = node;
    kind = k;
    current.classList.add('lou-item-on');
    fillItemBar(false);
    itemBar.hidden = false;
    placeItemBar();
  }

  function hideItemBar() {
    clearTimeout(hideTimer);
    if (current) current.classList.remove('lou-item-on');
    current = null;
    itemBar.hidden = true;
  }

  function track(target) {
    if (itemBar.contains(target)) { clearTimeout(hideTimer); return; }
    var block = blockOf(target);
    var item = target.closest && target.closest('[data-lou-item]');
    if (block && block.parentNode.children.length > 0) showItemBar(block, 'block');
    else if (item) showItemBar(item, 'item');
    else if (current) { clearTimeout(hideTimer); hideTimer = setTimeout(hideItemBar, 300); }
  }
  document.addEventListener('mouseover', function (e) { track(e.target); });
  document.addEventListener('focusin', function (e) { track(e.target); });
  window.addEventListener('resize', placeItemBar);

  // from the admin: point at an item after a change (e.g. the new copy), and the sidebar's rich text editor
  window.addEventListener('message', function (e) {
    if (e.origin !== origin || e.source !== window.parent || !e.data) return;
    var m = e.data;
    if (m.lou === 'flash') {
      var node = document.querySelector('[data-lou-item="' + CSS.escape(String(m.item)) + '"]');
      if (node) flash(node);
    } else if (active && typeOf(active) === 'html' && m.field === active.dataset.louField) {
      if (m.lou === 'text-live' && typeof m.html === 'string') {
        active.innerHTML = m.html; // the server sanitises it on save; this is the admin's own editor, same origin
        clearTimeout(backupTimer);
        backupTimer = setTimeout(backup, 400);
      } else if (m.lou === 'text-done') {
        finish(true);
      } else if (m.lou === 'text-cancel') {
        finish(false);
      }
    }
  });

  // ------------------------------------------------------------ restore unsaved typing after a reload

  function askRestore() {
    var keys = store.keys();
    for (var i = 0; i < keys.length; i++) {
      var saved = store.get(keys[i]);
      var node = saved && document.querySelector('[data-lou-field="' + CSS.escape(String(saved.field)) + '"]');
      if (!node || typeof saved.value !== 'string' || saved.value.trim() === valueOf(node).trim()) {
        store.del(keys[i]); // already saved, or the field is gone
        continue;
      }
      showRestore(keys[i], saved, node);
      return;
    }
  }

  function showRestore(key, saved, node) {
    var box = el('div', 'lou-restore');
    box.setAttribute('role', 'alertdialog');
    var when = new Date(saved.at || Date.now());
    var snippet = (saved.type === 'html' ? (new DOMParser().parseFromString(saved.value, 'text/html').body.textContent || '') : saved.value).trim();
    box.appendChild(el('strong', '', t('You have unsaved text from {time}.', { time: when.toLocaleString(uiLang || undefined) })));
    box.appendChild(el('q', '', snippet.length > 120 ? snippet.slice(0, 117) + '…' : snippet));
    if (typeof saved.original === 'string' && saved.original.trim() !== valueOf(node).trim()) {
      box.appendChild(el('p', '', t('The saved version of this text has changed since you started typing.')));
    }
    var row = el('div', 'lou-restore-actions');
    function close() { node.classList.remove('lou-flash'); box.remove(); askRestore(); }
    row.appendChild(button(t('Restore my text'), '', function () {
      send({ field: saved.field, type: saved.type === 'html' ? 'html' : 'text', value: saved.value });
      hint(t('Saving…'));
      box.remove();
    }));
    row.appendChild(button(t('Keep the saved version'), '', function () { store.del(key); close(); }));
    box.appendChild(row);
    document.body.appendChild(box);
    node.scrollIntoView({ block: 'center' });
    node.classList.add('lou-flash');
    row.firstChild.focus();
  }

  askRestore();
})();
