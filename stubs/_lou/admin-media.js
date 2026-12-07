/* Lou admin, Media (SPEC 8): the picker, image hints and cropping, and the Media page's folders and uploads. Needs admin.js. */
(function () {
  'use strict';
  var L = window.LouAdmin, body = L.body, self = L.self, t = L.t;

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

  L.parseRatio = parseRatio;   // the page editor's image dialog (admin-editor.js)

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
})();
