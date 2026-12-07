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

  // Media picker (SPEC 8): a button with data-media-pick="image|video|file|any" and data-media-target="<input id>"
  // opens the library's files in a dialog; picking one puts its address into that input (and its thumbnail into
  // the <img> named by data-media-preview, its name into data-media-label). Without JavaScript the button stays hidden.
  var picker = null;
  function el(tag, cls, text) {
    var n = document.createElement(tag);
    if (cls) n.className = cls;
    if (text) n.textContent = text;
    return n;
  }
  function tile(it) {
    var span = el('span', 'media-thumb media-tile media-tile-' + it.type);
    span.appendChild(el('span', '', it.ext.toUpperCase()));
    return span;
  }
  function openPicker(button) {
    var target = document.getElementById(button.dataset.mediaTarget);
    if (!target) return;
    if (!picker) {
      picker = el('dialog', 'media-picker');
      var form = el('form', 'media-picker-form');
      form.method = 'dialog';
      var head = el('div', 'media-picker-head');
      head.appendChild(el('h2', '', t('Choose from Media')));
      var search = el('input');
      search.type = 'search';
      search.placeholder = t('Search by name');
      search.setAttribute('aria-label', t('Search'));
      head.appendChild(search);
      var bodyBox = el('div', 'media-picker-body');
      bodyBox.appendChild(el('p', 'muted'));
      bodyBox.appendChild(el('ul', 'media-grid media-pick-grid'));
      var foot = el('div', 'media-picker-foot');
      var cancel = el('button', 'btn', t('Cancel'));
      cancel.value = 'cancel';
      foot.appendChild(cancel);
      form.appendChild(head); form.appendChild(bodyBox); form.appendChild(foot);
      picker.appendChild(form);
      body.appendChild(picker);
      search.addEventListener('input', function () {
        var q = search.value.toLowerCase();
        picker.querySelectorAll('.media-pick-grid li').forEach(function (li) { li.hidden = q !== '' && li.dataset.name.indexOf(q) < 0; });
      });
      search.addEventListener('keydown', function (e) { if (e.key === 'Enter') e.preventDefault(); });
    }
    var list = picker.querySelector('.media-pick-grid');
    var note = picker.querySelector('.media-picker-body > p');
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
          var li = el('li', 'media-card');
          li.dataset.name = it.name.toLowerCase();
          var b = el('button');
          b.type = 'button';
          b.title = it.name;
          var thumb = el('span', 'media-card-thumb');
          if (it.thumb) {
            var img = el('img', 'media-thumb');
            img.src = it.thumb; img.alt = ''; img.loading = 'lazy';
            if (it.width) { img.width = it.width; img.height = it.height; }
            thumb.appendChild(img);
          } else {
            thumb.appendChild(tile(it));
          }
          b.appendChild(thumb);
          b.appendChild(el('span', 'media-name', it.name));
          b.addEventListener('click', function () {
            target.value = it.src;
            // for the image hints and the crop box (data-image-slot)
            target.dataset.url = it.thumb || '';
            target.dispatchEvent(new Event('change', { bubbles: true }));
            var preview = button.dataset.mediaPreview && document.getElementById(button.dataset.mediaPreview);
            if (preview && it.thumb) { preview.src = it.thumb; preview.hidden = false; }
            var label = button.dataset.mediaLabel && document.getElementById(button.dataset.mediaLabel);
            if (label) label.textContent = t('Chosen: {name}', { name: it.name });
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

  // Image hints and cropping (SPEC 8). A box with data-image-slot holds an image input: a file input, a hidden
  // data-slot-media input (the Media picker's address) and a hidden data-slot-crop input. It knows the shape the design
  // shows the picture at (data-ratio, or what the page editor measured), says so in plain words, checks a chosen picture's
  // shape and size before it is uploaded, and offers a crop box. Only the rectangle is sent ("x,y,w,h", fractions of the
  // picture); the server cuts it with GD before resizing, so the picture is encoded once. Without JavaScript none of it shows.
  var imageMax = parseInt(body.dataset.imageMax, 10) || 1920;
  var COMMON = [[1, 1], [4, 3], [3, 2], [16, 9], [2, 1], [21, 9], [5, 4], [3, 4], [2, 3], [4, 5], [9, 16]];
  function parseRatio(s) {
    var m = /^(\d+(?:\.\d+)?):(\d+(?:\.\d+)?)$/.exec(s || '');
    return m && +m[1] > 0 && +m[2] > 0 ? +m[1] / +m[2] : 0;
  }
  function ratioName(r) {
    for (var i = 0; i < COMMON.length; i++) {
      if (Math.abs(COMMON[i][0] / COMMON[i][1] - r) / r < 0.02) return COMMON[i][0] + ':' + COMMON[i][1];
    }
    return r >= 1 ? (Math.round(r * 100) / 100) + ':1' : '1:' + (Math.round(100 / r) / 100);
  }
  function differs(a, b) { return Math.abs(a - b) / b > 0.03; }
  function px(w, h) { return t('{w} × {h} pixels', { w: Math.round(w), h: Math.round(h) }); }

  // one crop dialog for the whole page
  var cropper = null;
  function cropDialog() {
    if (cropper) return cropper;
    var d = el('dialog', 'crop-dialog');
    var form = el('form', 'stack');
    form.method = 'dialog';
    form.appendChild(el('h2', '', t('Crop the picture')));
    form.appendChild(el('p', 'muted', t('Drag the frame to move it, or a corner to resize it. The arrow keys move it too, and + and − change its size.')));
    var stage = el('div', 'crop-stage');
    var img = el('img', 'crop-img');
    img.alt = '';
    var frame = el('div', 'crop-frame');
    frame.tabIndex = 0;
    frame.setAttribute('role', 'group');
    frame.setAttribute('aria-label', t('Part of the picture to keep'));
    ['nw', 'ne', 'sw', 'se'].forEach(function (h) { var s = el('span', 'crop-handle crop-' + h); s.dataset.h = h; frame.appendChild(s); });
    stage.appendChild(img); stage.appendChild(frame);
    var stageBox = el('div', 'crop-stage-box');
    stageBox.appendChild(stage);
    form.appendChild(stageBox);
    var row = el('div', 'row crop-tools');
    var label = el('label', '', t('Shape') + ' ');
    var select = el('select');
    label.appendChild(select);
    row.appendChild(label);
    var size = el('span', 'muted');
    row.appendChild(size);
    form.appendChild(row);
    var buttons = el('div', 'row');
    var use = el('button', 'btn btn-primary', t('Use this crop'));
    use.type = 'button';
    var cancel = el('button', 'btn btn-link', t('Cancel'));
    cancel.value = 'cancel';
    buttons.appendChild(use); buttons.appendChild(cancel);
    form.appendChild(buttons);
    d.appendChild(form);
    body.appendChild(d);

    var st = { r: 0, box: null, nw: 1, nh: 1, done: null };
    function fr() { return st.r ? st.r * st.nh / st.nw : 0; } // the locked shape as width/height in fractions
    function whole(r) {
      if (!r) return { x: 0, y: 0, w: 1, h: 1 };
      var f = r * st.nh / st.nw, w = 1, h = 1;
      if (f > 1) h = 1 / f; else w = f;
      return { x: (1 - w) / 2, y: (1 - h) / 2, w: w, h: h };
    }
    function draw() {
      var b = st.box;
      frame.style.left = (b.x * 100) + '%';
      frame.style.top = (b.y * 100) + '%';
      frame.style.width = (b.w * 100) + '%';
      frame.style.height = (b.h * 100) + '%';
      size.textContent = px(b.w * st.nw, b.h * st.nh);
    }
    function clamp(v, lo, hi) { return Math.min(hi, Math.max(lo, v)); }
    var MIN = 0.03;
    var drag = null;
    frame.addEventListener('pointerdown', function (e) {
      e.preventDefault();
      frame.focus();
      var r = stage.getBoundingClientRect();
      drag = { h: e.target.dataset.h || '', x: e.clientX, y: e.clientY, rect: r, box: { x: st.box.x, y: st.box.y, w: st.box.w, h: st.box.h } };
      frame.setPointerCapture(e.pointerId);
    });
    frame.addEventListener('pointermove', function (e) {
      if (!drag) return;
      var r = drag.rect, s = drag.box, b = st.box;
      if (!drag.h) {
        b.x = clamp(s.x + (e.clientX - drag.x) / r.width, 0, 1 - s.w);
        b.y = clamp(s.y + (e.clientY - drag.y) / r.height, 0, 1 - s.h);
      } else {
        var west = drag.h.indexOf('w') >= 0, north = drag.h.indexOf('n') >= 0;
        var ax = west ? s.x + s.w : s.x, ay = north ? s.y + s.h : s.y;
        var sx = west ? -1 : 1, sy = north ? -1 : 1;
        var p = { x: clamp((e.clientX - r.left) / r.width, 0, 1), y: clamp((e.clientY - r.top) / r.height, 0, 1) };
        var w = Math.max(MIN, (p.x - ax) * sx), h = Math.max(MIN, (p.y - ay) * sy);
        var maxW = sx > 0 ? 1 - ax : ax, maxH = sy > 0 ? 1 - ay : ay;
        var f = fr();
        if (f) {
          if (w / h > f) h = w / f; else w = h * f;
          if (w > maxW) { w = maxW; h = w / f; }
          if (h > maxH) { h = maxH; w = h * f; }
        } else {
          w = Math.min(w, maxW); h = Math.min(h, maxH);
        }
        b.w = w; b.h = h;
        b.x = sx > 0 ? ax : ax - w;
        b.y = sy > 0 ? ay : ay - h;
      }
      draw();
    });
    function end() { drag = null; }
    frame.addEventListener('pointerup', end);
    frame.addEventListener('pointercancel', end);
    frame.addEventListener('keydown', function (e) {
      var b = st.box, step = e.shiftKey ? 0.1 : 0.01, k = e.key;
      if (k === 'ArrowLeft' || k === 'ArrowRight') b.x = clamp(b.x + (k === 'ArrowLeft' ? -step : step), 0, 1 - b.w);
      else if (k === 'ArrowUp' || k === 'ArrowDown') b.y = clamp(b.y + (k === 'ArrowUp' ? -step : step), 0, 1 - b.h);
      else if (k === '+' || k === '=' || k === '-' || k === '−') {
        var grow = k === '+' || k === '=' ? 1.05 : 1 / 1.05;
        var cx = b.x + b.w / 2, cy = b.y + b.h / 2;
        var w = b.w * grow, h = b.h * grow;
        var fit = Math.min(1, 1 / w, 1 / h); // never larger than the picture, keeping the shape
        w *= fit; h *= fit;
        if (w < MIN || h < MIN) return;
        b.w = w; b.h = h;
        b.x = clamp(cx - w / 2, 0, 1 - w);
        b.y = clamp(cy - h / 2, 0, 1 - h);
      } else return;
      e.preventDefault();
      draw();
    });
    select.addEventListener('change', function () {
      st.r = select.value === 'free' ? 0 : parseFloat(select.value);
      st.box = whole(st.r);
      draw();
    });
    use.addEventListener('click', function () {
      var b = st.box;
      var x = clamp(b.x, 0, 1), y = clamp(b.y, 0, 1);
      var rect = [x, y, Math.min(b.w, 1 - x), Math.min(b.h, 1 - y)];
      d.close();
      if (st.done) st.done(rect);
    });

    cropper = {
      // url: the picture; w, h: its size; target: {r, label} or null; box: the earlier crop or null; done(rect)
      open: function (url, w, h, target, box, done) {
        st.nw = w; st.nh = h; st.done = done;
        select.textContent = '';
        var opts = [];
        if (target) opts.push([String(target.r), target.label]);
        opts.push(['free', t('Free')]);
        COMMON.slice(0, 4).concat([[3, 4], [2, 3]]).forEach(function (c) {
          var r = c[0] / c[1];
          if (!target || differs(r, target.r)) opts.push([String(r), c[0] + ':' + c[1]]);
        });
        opts.forEach(function (o) { var op = el('option', '', o[1]); op.value = o[0]; select.appendChild(op); });
        st.r = target ? target.r : 0;
        st.box = box ? { x: box[0], y: box[1], w: box[2], h: box[3] } : whole(st.r);
        img.onload = function () { draw(); };
        img.src = url;
        draw();
        d.showModal();
        frame.focus();
      }
    };
    return cropper;
  }

  function imageSlot(root) {
    var file = root.querySelector('input[type=file]');
    var media = root.querySelector('[data-slot-media]');
    var crop = root.querySelector('[data-slot-crop]');
    var preview = root.querySelector('[data-slot-preview]');
    if (!crop) return null;
    // data-crop-only: no new picture, just a crop of the current one (Media → an image → Crop), saved by the form's own button
    var cropOnly = root.hasAttribute('data-crop-only');
    var save = root.querySelector('[data-slot-save]');
    if (cropOnly) { var section = root.closest('section'); if (section) section.hidden = false; }
    var status = el('div', 'slot-status');
    status.setAttribute('aria-live', 'polite');
    var anchor = file ? file.closest('label') || file : crop;
    anchor.parentNode.insertBefore(status, anchor.nextSibling);
    var d = root.dataset;
    var cfg = {
      ratio: parseRatio(d.ratio), boxW: +d.boxW || 0, boxH: +d.boxH || 0, fit: d.fit || '',
      curW: +d.currentW || 0, curH: +d.currentH || 0, curSrc: d.currentSrc || '', curUrl: d.currentUrl || ''
    };
    var chosen = null; // {url, w, h, mine}: the new picture (a file or a Media pick)
    var rect = null; // the crop, fractions
    var usedCurrent = false; // the crop is of the current picture, sent as its Media address

    // The shape the design shows the picture at: declared, or measured in the editor, or the current picture's.
    function target() {
      if (cropOnly) return null;
      if (cfg.ratio) return { r: cfg.ratio, from: 'design' };
      if (cfg.boxW && cfg.boxH) {
        var r = cfg.boxW / cfg.boxH;
        // object-fit fill (the default) with the box in the picture's own shape: the picture sets the shape
        if (cfg.fit !== 'cover' && cfg.fit !== 'contain' && cfg.curW && !differs(cfg.curW / cfg.curH, r)) return { r: cfg.curW / cfg.curH, from: 'current' };
        return { r: r, from: cfg.fit === 'cover' ? 'cover' : 'design' };
      }
      if (cfg.curW && cfg.curH) return { r: cfg.curW / cfg.curH, from: 'current' };
      return null;
    }
    function shapeText(r, current) {
      var vars = { ratio: ratioName(r) };
      if (current) return r > 1.05 ? t('The current picture is wide ({ratio}). A new one in the same shape keeps the layout as it is.', vars)
        : r < 0.95 ? t('The current picture is tall ({ratio}). A new one in the same shape keeps the layout as it is.', vars)
        : t('The current picture is square ({ratio}). A new one in the same shape keeps the layout as it is.', vars);
      return r > 1.05 ? t('This spot shows pictures in a wide shape ({ratio}).', vars)
        : r < 0.95 ? t('This spot shows pictures in a tall shape ({ratio}).', vars)
        : t('This spot shows pictures in a square shape ({ratio}).', vars);
    }
    // the smallest size that looks sharp: twice the size on screen (for sharp screens), at most what uploads are kept at
    function sharp(tg) {
      if (cfg.boxW && tg) {
        var w = Math.min(imageMax, Math.ceil(cfg.boxW * 2));
        return { w: w, h: Math.round(w / tg.r) };
      }
      return null;
    }
    function line(cls, text) { var p = el('p', 'slot-line ' + cls, text); status.appendChild(p); return p; }
    function render() {
      status.textContent = '';
      if (save) save.hidden = !rect;
      var tg = target();
      var s = sharp(tg);
      if (!chosen) {
        if (rect) line('notice notice-ok', t('Cropped to {size}.', { size: px(cfg.curW * rect[2], cfg.curH * rect[3]) }));
        else if (tg && !cropOnly) line('muted', shapeText(tg.r, tg.from === 'current') + (s ? ' ' + t('For a sharp result, use at least {size}.', { size: px(s.w, s.h) }) : ''));
      } else {
        var w = chosen.w, h = chosen.h;
        if (rect) { w = Math.round(w * rect[2]); h = Math.round(h * rect[3]); }
        var r = w / h, ok = true;
        if (tg && differs(r, tg.r)) {
          ok = false;
          line('notice notice-warn', tg.from === 'cover'
            ? t('This picture is a different shape ({ratio}) from the spot ({target}), so part of it will be cut off on the page. Crop it to choose which part shows.', { ratio: ratioName(r), target: ratioName(tg.r) })
            : t('This picture is a different shape ({ratio}) from the spot ({target}), so the page may not look as designed. Crop it to fit.', { ratio: ratioName(r), target: ratioName(tg.r) }));
        }
        var need = cfg.boxW ? cfg.boxW : 0;
        if (need && w < need) {
          ok = false;
          line('notice notice-warn', t('This picture is quite small ({size}) and may look blurry here.', { size: px(w, h) }));
        }
        if (ok) line('notice notice-ok', rect ? t('Cropped to {size}.', { size: px(w, h) }) + (tg ? ' ' + t('It fits the spot.') : '')
          : tg ? t('Good fit: the right shape, {size}.', { size: px(w, h) }) : px(w, h));
        else if (rect) line('muted', t('Cropped to {size}.', { size: px(w, h) }));
      }
      var src = chosen || (cfg.curUrl && cfg.curW ? { url: cfg.curUrl, w: cfg.curW, h: cfg.curH } : null);
      if (!src) return;
      var row = el('p', 'row slot-actions');
      var mismatch = chosen && tg && !rect && differs(chosen.w / chosen.h, tg.r);
      var b = el('button', 'btn' + (mismatch ? ' btn-primary' : ''), rect ? t('Change the crop') : chosen ? (mismatch ? t('Crop to fit') : t('Crop')) : cropOnly ? t('Choose the part to keep') : t('Crop the current picture'));
      b.type = 'button';
      b.addEventListener('click', function () {
        var label = tg ? (tg.from === 'current' ? t('Same as now ({ratio})', { ratio: ratioName(tg.r) }) : t('Fit the spot ({ratio})', { ratio: ratioName(tg.r) })) : '';
        cropDialog().open(src.url, src.w, src.h, tg ? { r: tg.r, label: label } : null, rect, function (r) {
          rect = r;
          lastThumb = null;
          crop.value = r.map(function (v) { return v.toFixed(6); }).join(',');
          if (!chosen && media && cfg.curSrc) { media.value = cfg.curSrc; usedCurrent = true; }
          render();
          thumb(src.url, r);
        });
      });
      row.appendChild(b);
      if (rect) {
        var undo = el('button', 'btn btn-link', t('Don\'t crop'));
        undo.type = 'button';
        undo.addEventListener('click', function () { clearCrop(); render(); });
        row.appendChild(undo);
      }
      status.appendChild(row);
      if (rect && lastThumb) status.appendChild(lastThumb);
    }
    var lastThumb = null;
    // a small picture of the cropped part (drawn on a canvas, so it works for files not uploaded yet)
    function thumb(url, r) {
      var im = new Image();
      im.onload = function () {
        var sw = im.naturalWidth * r[2], sh = im.naturalHeight * r[3];
        var scale = Math.min(1, 320 / sw, 180 / sh);
        var c = el('canvas', 'crop-preview');
        c.width = Math.max(1, Math.round(sw * scale)); c.height = Math.max(1, Math.round(sh * scale));
        c.getContext('2d').drawImage(im, im.naturalWidth * r[0], im.naturalHeight * r[1], sw, sh, 0, 0, c.width, c.height);
        c.setAttribute('role', 'img');
        c.setAttribute('aria-label', t('The cropped part'));
        if (rect !== r) return;
        // the form's own picture shows the cropped part; without one, the small picture goes under the buttons
        if (preview) { preview.src = c.toDataURL('image/png'); preview.hidden = false; return; }
        lastThumb = c;
        status.appendChild(c);
      };
      im.src = url;
    }
    var original = preview ? preview.getAttribute('src') : null; // what the form's picture showed before a crop
    function clearCrop() {
      if (rect && preview) preview.src = chosen ? chosen.url : (cfg.curUrl || original || '');
      rect = null; crop.value = ''; lastThumb = null;
      if (usedCurrent && media) { media.value = ''; usedCurrent = false; }
    }
    function choose(url, mine) {
      var im = new Image();
      im.onload = function () {
        chosen = { url: url, w: im.naturalWidth, h: im.naturalHeight, mine: mine };
        if (preview) { preview.src = url; preview.hidden = false; }
        render();
      };
      im.onerror = function () { chosen = null; render(); };
      im.src = url;
    }
    function forget() {
      if (chosen && chosen.mine) URL.revokeObjectURL(chosen.url);
      chosen = null;
      usedCurrent = false;
      clearCrop();
    }
    if (file) file.addEventListener('change', function () {
      forget();
      if (media) media.value = '';
      var f = file.files && file.files[0];
      if (f && /^image\/(jpeg|png|webp|gif)$/.test(f.type)) choose(URL.createObjectURL(f), true);
      else render();
    });
    if (media) media.addEventListener('change', function () {
      if (usedCurrent) return;
      forget();
      file.value = '';
      if (media.value && media.dataset.url) choose(media.dataset.url, false);
      else render();
    });
    var form = root.closest('form');
    if (form) form.addEventListener('reset', function () { forget(); setTimeout(render, 0); });
    render();
    return {
      // the page editor: what it measured about the clicked picture
      set: function (o) {
        forget();
        for (var k in o) cfg[k] = o[k];
        render();
      }
    };
  }
  document.querySelectorAll('[data-image-slot]').forEach(function (root) { root.imageSlot = imageSlot(root); });

  // Buttons only needed without JavaScript (Upload, Filter): the forms below send themselves.
  document.querySelectorAll('[data-js-hide]').forEach(function (b) { b.hidden = true; });
  // Filter forms that apply as soon as a choice changes (and the search on Enter)
  document.querySelectorAll('form[data-autosubmit]').forEach(function (f) {
    f.querySelectorAll('select').forEach(function (s) { s.addEventListener('change', function () { f.submit(); }); });
  });

  // Media page: the folder list folds away on small screens
  var folders = document.querySelector('[data-media-folders]');
  if (folders && window.matchMedia('(max-width: 48rem)').matches) folders.open = false;

  // Media page: files dropped on the upload box, or chosen with its button, are uploaded at once.
  document.querySelectorAll('[data-media-upload]').forEach(function (form) {
    var input = form.querySelector('input[type=file]');
    var status = form.querySelector('.media-drop-status');
    input.addEventListener('change', function () {
      if (!input.files.length) return;
      form.classList.add('is-busy');
      if (status) status.textContent = t('Uploading…') + ' (' + input.files.length + ')';
      form.submit();
    });
    ['dragenter', 'dragover'].forEach(function (ev) {
      form.addEventListener(ev, function (e) { e.preventDefault(); form.classList.add('is-over'); });
    });
    ['dragleave', 'drop'].forEach(function (ev) {
      form.addEventListener(ev, function (e) { if (ev === 'drop' || !form.contains(e.relatedTarget)) form.classList.remove('is-over'); });
    });
    form.addEventListener('drop', function (e) {
      e.preventDefault();
      if (e.dataTransfer && e.dataTransfer.files.length) {
        input.files = e.dataTransfer.files;
        input.dispatchEvent(new Event('change'));
      }
    });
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
      // what the preview measured: the shape of the spot, so the dialog can say what fits and offer a crop
      var content = m.content || '';
      if (!content && m.src) {
        // a template that marks its own <img>: take the address from /assets/ on, without the ?v= hash
        var at = m.src.indexOf('/assets/');
        content = at >= 0 ? m.src.slice(at).split('?')[0].split('#')[0] : '';
      }
      if (imageForm.imageSlot) {
        imageForm.imageSlot.set({
          ratio: parseRatio(m.ratio), boxW: m.box ? m.box[0] : 0, boxH: m.box ? m.box[1] : 0, fit: m.fit || '',
          curW: m.natural ? m.natural[0] : 0, curH: m.natural ? m.natural[1] : 0,
          curSrc: /^\/assets\/[^?#]+\.(jpe?g|png|webp|gif)$/i.test(content) ? content : '', curUrl: m.src || ''
        });
      }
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
