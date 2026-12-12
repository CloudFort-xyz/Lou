/* Lou admin: confirmations, busy buttons, copy buttons, local times, folding sections, the mobile menu and the menu editor.
   Loaded on every admin page. The rest is in files the layout adds only to pages that need them (Lou\Admin\Scripts):
   admin-fields.js (entry form fields), admin-media.js (Media, picker, image hints and cropping), admin-editor.js (the page editor). */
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

  // what the other admin scripts share (they load after this one)
  window.LouAdmin = { body: body, csrf: csrf, self: self, t: t, copyText: copyText };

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
  // A publish or rebuild in progress (Lou\Build\Job): ask for the next part until it is done, moving the bar.
  // One request at a time; when the connection drops, wait 2, 4, 8, then every 10 seconds and try again
  // (the work is saved on the server between parts). Without JavaScript the page reloads itself instead.
  // While it runs, leaving the page asks first: the work pauses then, and the live site waits until someone continues.
  var job = document.querySelector('[data-job]');
  if (job) {
    var jobBar = job.querySelector('progress'), jobPercent = job.querySelector('.job-percent'), jobStep = job.querySelector('.job-step');
    var jobWait = 0, jobRunning = true;
    window.addEventListener('beforeunload', function (e) { if (jobRunning) { e.preventDefault(); e.returnValue = ''; } });
    job.querySelectorAll('form').forEach(function (f) {   // Cancel (after its confirm) leaves on purpose
      f.addEventListener('submit', function (e) { if (!e.defaultPrevented) jobRunning = false; });
    });
    var jobNext = function () {
      var fd = new FormData();
      fd.append('job', job.dataset.job);
      fetch(self + '?r=job-step', { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'Accept': 'application/json', 'X-Lou-CSRF': csrf } })
        .then(function (r) { return r.json(); })
        .then(function (d) {
          if (!d.ok) { jobRunning = false; jobStep.textContent = d.message || t('Failed'); return; }
          jobWait = 0;
          jobBar.value = d.percent;
          jobBar.textContent = d.percent + '%';
          jobPercent.textContent = d.percent + '%';
          jobStep.textContent = d.label;
          if (d.finished) { jobRunning = false; window.location.href = d.url; return; }
          jobNext();
        })
        .catch(function () {
          jobWait = Math.min(jobWait ? jobWait * 2 : 2000, 10000);
          jobStep.textContent = t('The connection was lost. Trying again…');
          setTimeout(jobNext, jobWait);
        });
    };
    jobNext();
  }

  // Code boxes (Custom CSS): Tab indents and Shift+Tab outdents the line or the selected lines by two spaces.
  // Escape gives Tab back to the page for one press, so keyboard users can still leave the box.
  document.querySelectorAll('textarea[data-tab-indent]').forEach(function (area) {
    var release = false;
    area.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') { release = true; return; }
      if (e.key !== 'Tab' || e.ctrlKey || e.altKey || e.metaKey) { release = false; return; }
      if (release) { release = false; return; }
      e.preventDefault();
      var v = area.value, start = area.selectionStart, end = area.selectionEnd;
      var lineStart = v.lastIndexOf('\n', start - 1) + 1;
      if (!e.shiftKey && start === end) {
        area.setRangeText('  ', start, end, 'end');
      } else {
        var blockEnd = end > start && v[end - 1] === '\n' ? end - 1 : end;
        var lines = v.slice(lineStart, blockEnd).split('\n');
        var first = 0, total = 0;
        lines = lines.map(function (line, i) {
          var d;
          if (e.shiftKey) { d = -Math.min(2, line.length - line.replace(/^ +/, '').length); line = line.slice(-d); }
          else { d = 2; line = '  ' + line; }
          if (i === 0) first = d;
          total += d;
          return line;
        });
        area.setRangeText(lines.join('\n'), lineStart, blockEnd, 'preserve');
        area.selectionStart = Math.max(lineStart, start + first);
        area.selectionEnd = Math.max(area.selectionStart, end + total);
      }
      area.dispatchEvent(new Event('input', { bubbles: true }));
    });
  });

  // List tables turn into cards on phones (admin.css): each cell shows its column name, taken from the header row.
  document.querySelectorAll('table.list').forEach(function (table) {
    var names = Array.prototype.map.call(table.querySelectorAll('thead th'), function (th) {
      return { text: th.textContent.trim(), span: th.colSpan || 1 };
    });
    table.querySelectorAll('tbody tr').forEach(function (tr) {
      var col = 0, i = 0, left = names[0] ? names[0].span : 0;
      Array.prototype.forEach.call(tr.children, function (td) {
        while (names[i] && col >= left) { i++; left += names[i] ? names[i].span : 0; }
        if (!td.hasAttribute('data-label') && names[i]) td.setAttribute('data-label', names[i].text);
        col += td.colSpan || 1;
      });
    });
  });

  // File pickers that look like the Media upload box (Lou\Admin\FileDrop): a file can be dropped on the box,
  // and the box shows the chosen file's name instead of its hint.
  document.querySelectorAll('[data-file-drop]').forEach(function (box) {
    var input = box.querySelector('input[type=file]');
    var name = box.querySelector('[data-file-name]');
    var hint = name.innerHTML;
    input.addEventListener('change', function () {
      var files = Array.prototype.map.call(input.files, function (f) { return f.name; });
      name.textContent = files.join(', ');
      if (!files.length) name.innerHTML = hint;
      box.classList.toggle('has-file', files.length > 0);
    });
    ['dragenter', 'dragover'].forEach(function (ev) {
      box.addEventListener(ev, function (e) { e.preventDefault(); box.classList.add('is-over'); });
    });
    ['dragleave', 'drop'].forEach(function (ev) {
      box.addEventListener(ev, function (e) { if (ev === 'drop' || !box.contains(e.relatedTarget)) box.classList.remove('is-over'); });
    });
    box.addEventListener('drop', function (e) {
      e.preventDefault();
      if (!e.dataTransfer || !e.dataTransfer.files.length) return;
      input.files = e.dataTransfer.files;
      input.dispatchEvent(new Event('change', { bubbles: true }));
    });
  });

  // Buttons only needed without JavaScript (Upload, Filter): the forms below send themselves.
  document.querySelectorAll('[data-js-hide]').forEach(function (b) { b.hidden = true; });
  // Filter forms that apply as soon as a choice changes (and the search on Enter)
  document.querySelectorAll('form[data-autosubmit]').forEach(function (f) {
    f.querySelectorAll('select').forEach(function (s) { s.addEventListener('change', function () { f.submit(); }); });
  });


  // Media selection (grid, list, clean up) and the backup clean up: ticked files light up, the action bar shows how many are ticked,
  // and a header box ticks them all.
  document.querySelectorAll('form[data-media-select]').forEach(function (form) {
    var boxes = Array.prototype.slice.call(form.querySelectorAll('input[name="src[]"][type=checkbox], input[name="file[]"][type=checkbox]'));
    var all = form.querySelector('[data-select-all]');
    var bar = form.querySelector('[data-media-bulk]');
    var count = form.querySelector('[data-media-count]');
    var none = form.querySelector('[data-select-none]');
    form.classList.add('js-select');
    function update() {
      var n = boxes.filter(function (b) { return b.checked; }).length;
      boxes.forEach(function (b) {
        var card = b.closest('.media-card, tr');
        if (card) card.classList.toggle('is-selected', b.checked);
      });
      form.classList.toggle('has-selection', n > 0);
      if (bar) bar.classList.toggle('is-active', n > 0);
      if (count) count.textContent = t('{n} selected', { n: n });
      if (none) none.hidden = n === 0;
      if (all) { all.checked = n === boxes.length && n > 0; all.indeterminate = n > 0 && n < boxes.length; }
    }
    boxes.forEach(function (b) { b.addEventListener('change', update); });
    if (all) all.addEventListener('change', function () { boxes.forEach(function (b) { b.checked = all.checked; }); update(); });
    if (none) none.addEventListener('click', function () { boxes.forEach(function (b) { b.checked = false; }); update(); });
    update();
  });

  // Backup clean up: typing a date or a number picks its rule, and the date is sent along as UTC too, so the
  // server reads it in this computer's time zone when no time zone is picked under Profile.
  document.querySelectorAll('form[data-cleanup-rule]').forEach(function (form) {
    form.querySelectorAll('.choices li > input').forEach(function (input) {
      input.addEventListener('focus', function () { input.closest('li').querySelector('input[type=radio]').checked = true; });
    });
    form.addEventListener('submit', function () {
      var local = form.querySelector('[data-local-time]');
      var d = local && local.value ? new Date(local.value) : null;
      form.elements.before_utc.value = d && !isNaN(d) ? d.toISOString() : '';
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

  // wide screens: a section's flyout is position:fixed, so it starts level with its item
  // but moves up when it would run past the bottom of the window; admin.css caps its height and lets it scroll
  var sidebar = document.getElementById('sidebar');
  if (sidebar) {
    var place = function (li) {
      var sub = li.querySelector(':scope > .sub');
      if (!sub) return;
      var item = li.firstElementChild.getBoundingClientRect();
      // never under the fixed top bar (the menu scrolls under it)
      var bar = document.querySelector('.topbar'), ceiling = bar ? bar.getBoundingClientRect().bottom : 0;
      var top = Math.max(item.top, ceiling);
      sub.style.setProperty('--sub-top', top + 'px');
      if (getComputedStyle(sub).position !== 'fixed') return; // the open section, or a narrow screen
      var gap = 8, over = sub.getBoundingClientRect().bottom - (window.innerHeight - gap);
      if (over > 0) sub.style.setProperty('--sub-top', Math.max(top - over, ceiling + gap) + 'px');
    };
    sidebar.querySelectorAll('.has-sub').forEach(function (li) {
      li.addEventListener('mouseenter', function () { place(li); });
      li.addEventListener('focusin', function () { place(li); });
    });
    // a flyout that is showing follows its item when the page (or the slide-in menu) scrolls
    var follow = function () { sidebar.querySelectorAll('.has-sub:hover, .has-sub:focus-within').forEach(place); };
    window.addEventListener('scroll', follow, { passive: true });
    sidebar.addEventListener('scroll', follow, { passive: true });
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
    // drag by the handle: the top of a row drops before it, the bottom after it, the middle into its submenu;
    // dropping on "Not in the menu" takes it out (its submenu stays, as with Remove)
    var dragged = null, drop = null;
    var unmark = function () {
      menuForm.querySelectorAll('.drop-before,.drop-after,.drop-into').forEach(function (n) { n.classList.remove('drop-before', 'drop-after', 'drop-into'); });
    };
    menuForm.addEventListener('dragstart', function (e) {
      var grip = e.target.closest && e.target.closest('.menu-grip');
      if (!grip) return;
      dragged = grip.closest('li');
      dragged.classList.add('is-dragged');
      e.dataTransfer.effectAllowed = 'move';
      e.dataTransfer.setData('text/plain', dragged.dataset.page);
      e.dataTransfer.setDragImage(grip.parentElement, 12, 12);
    });
    menuForm.addEventListener('dragend', function () {
      if (dragged) dragged.classList.remove('is-dragged');
      dragged = null; drop = null; unmark();
    });
    menuForm.addEventListener('dragover', function (e) {
      if (!dragged) return;
      var row = e.target.closest('.menu-row');
      var li = row ? row.parentElement : null;
      var spot = null;
      if (li && li !== dragged && !dragged.contains(li) && tree.contains(li)) {
        var r = row.getBoundingClientRect(), y = (e.clientY - r.top) / r.height;
        var pos = y < 0.3 ? 'before' : y > 0.7 ? 'after' : 'into';
        if (pos === 'into' && depthOf(li) + height(dragged) > maxDepth) pos = 'after';
        if (pos !== 'into' && depthOf(li) - 1 + height(dragged) > maxDepth) pos = null;
        if (pos) spot = { el: row, li: li, pos: pos };
      } else if (e.target.closest('.menu-outside') && tree.contains(dragged)) {
        spot = { el: outside, pos: 'into', out: true };
      } else if (!li && e.target.closest('.menu-tree, .menu-empty')) {
        spot = { el: tree, pos: 'into', end: true };
      }
      unmark();
      drop = spot;
      if (!spot) return;
      e.preventDefault();
      e.dataTransfer.dropEffect = 'move';
      spot.el.classList.add('drop-' + spot.pos);
    });
    menuForm.addEventListener('drop', function (e) {
      if (!dragged || !drop) return;
      e.preventDefault();
      var li = dragged, wasOutside = !tree.contains(li);
      if (drop.out) {
        kids(sub(li)).forEach(function (c) { li.parentElement.insertBefore(c, li); });
        outside.appendChild(li);
      } else if (drop.end) tree.appendChild(li);
      else if (drop.pos === 'before') drop.li.parentElement.insertBefore(li, drop.li);
      else if (drop.pos === 'after') drop.li.parentElement.insertBefore(li, drop.li.nextElementSibling);
      else sub(drop.li, true).appendChild(li);
      var out = drop.out;
      unmark(); drop = null;
      dirty = true;
      refresh();
      announce(out ? t('Removed from the menu.') : wasOutside ? t('Added to the menu.') : t('Moved.'));
    });
    menuForm.addEventListener('input', function () { dirty = true; });
    menuForm.addEventListener('submit', function () { dirty = false; });
    window.addEventListener('beforeunload', function (e) { if (dirty) { e.preventDefault(); e.returnValue = ''; } });
    refresh();
  }

  // Who else is on this page (views/_presence.php, Lou\Content\Presence): the editor and entry forms say "still here"
  // every data-ping seconds while the tab is visible, show who else is on the page, and say "left" when the tab closes.
  // Only a heads-up: nothing is locked. A hidden tab stops pinging, so it drops off the others' list by itself.
  var presence = document.querySelector('[data-presence]');
  if (presence) {
    var ping = Math.max(15, parseInt(presence.dataset.ping, 10) || 60) * 1000;
    var timer = null;
    var form = function (extra) {
      var fd = new FormData();
      fd.append('_csrf', csrf);
      fd.append('page', presence.dataset.page);
      fd.append('lang', presence.dataset.lang);
      fd.append('tab', presence.dataset.tab);
      Object.keys(extra || {}).forEach(function (k) { fd.append(k, extra[k]); });
      return fd;
    };
    var show = function (p) {
      if (!p || !p.lines) return;
      if (p.page) presence.dataset.page = p.page;
      if (p.lang) presence.dataset.lang = p.lang;
      var list = presence.querySelector('.presence-lines');
      list.textContent = '';
      p.lines.forEach(function (line) {
        var li = document.createElement('li');
        li.textContent = line;
        list.appendChild(li);
      });
      presence.hidden = p.lines.length === 0;
    };
    var beat = function () {
      if (document.hidden) return;
      fetch(self + '?r=presence', { method: 'POST', body: form(), credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
        .then(function (r) { return r.json(); }).then(show).catch(function () { /* offline: try again next time */ });
    };
    var start = function () { if (!timer) timer = setInterval(beat, ping); };
    start();
    document.addEventListener('visibilitychange', function () {
      if (document.hidden) { clearInterval(timer); timer = null; } else { beat(); start(); }
    });
    window.addEventListener('pagehide', function () {
      if (navigator.sendBeacon) navigator.sendBeacon(self + '?r=presence', form({ leave: '1' }));
    });
    window.LouAdmin.presence = { show: show, tab: presence.dataset.tab };
  }
})();
