/* Lou admin, the parent side of the inline page editor (views/edit.php); the preview side is editor.js. Needs admin.js and admin-media.js. */
(function () {
  'use strict';
  var L = window.LouAdmin, csrf = L.csrf, self = L.self, t = L.t, copyText = L.copyText, parseRatio = L.parseRatio;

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

  // Phones: ☰ in the slim top bar opens the other panels as a sheet (admin.css), and closes it again.
  var panel = editor.querySelector('.panel'), panelToggle = document.getElementById('panel-toggle');
  if (panelToggle) panelToggle.addEventListener('click', function () {
    var open = panel.classList.toggle('sheet-open');
    panelToggle.setAttribute('aria-expanded', open ? 'true' : 'false');
    if (open) panel.scrollTop = 0;
  });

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
    var tab = L.presence ? '&tab=' + encodeURIComponent(L.presence.tab) : '';
    fetch(self + '?r=meta&page=' + encodeURIComponent(state.page) + '&lang=' + encodeURIComponent(state.lang) + tab, {
      headers: { Accept: 'application/json' }, credentials: 'same-origin'
    }).then(function (r) { return r.json(); }).then(function (m) {
      if (!m.ok) return;
      ['title', 'description', 'menu_label', 'slug'].forEach(function (k) {
        if (metaForm.elements[k]) metaForm.elements[k].value = m[k] || '';
      });
      if (metaForm.elements.slug) metaForm.elements.slug.closest('label').hidden = m.special || !m.can_slug;
      if (metaForm.elements.in_menu) {
        metaForm.elements.in_menu.checked = !!m.in_menu;
        metaForm.elements.in_menu.closest('label').hidden = !m.menuable;
        metaForm.elements.in_menu_sent.value = m.menuable ? '1' : '';
      }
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
      if (L.presence) L.presence.show(m.presence);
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

  // Rich text from the page opens here, in the same editor as the entry forms (rich.js). Each change is shown on the page
  // right away (text-live); the preview saves it (and keeps the unsaved-text backup) when Done or a click outside closes it.
  var textBox = document.getElementById('text-box'), textHost = document.getElementById('text-box-editor');
  var text = null, linkPagesPromise = null;
  function linkPages() {
    if (!linkPagesPromise) {
      linkPagesPromise = fetch(self + '?r=link-pages&lang=' + encodeURIComponent(state.lang), { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
        .then(function (r) { return r.json(); })
        .then(function (d) { if (!d.ok) throw new Error(d.message || ''); return d.pages; });
      linkPagesPromise.catch(function () { linkPagesPromise = null; });
    }
    return linkPagesPromise;
  }
  function toFrame(msg) { if (frame.contentWindow) frame.contentWindow.postMessage(msg, location.origin); }
  function closeText() {
    if (!text) return;
    text.rich.destroy();
    text = null;
    textHost.textContent = '';
    textBox.hidden = true;
  }
  function openText(m) {
    closeText();
    var wrap = document.createElement('div');
    wrap.className = 'rich-box';
    var box = document.createElement('div');
    box.className = 'rich-edit';
    box.contentEditable = 'true';
    box.setAttribute('role', 'textbox');
    box.setAttribute('aria-multiline', m.block ? 'true' : 'false');
    box.setAttribute('aria-labelledby', 'text-box-title');
    box.innerHTML = m.html || '';
    var field = m.field;
    var live = function () { if (text) toFrame({ lou: 'text-live', field: field, html: text.rich.value() }); };
    var rich = window.LouRich.attach(box, { t: t, block: !!m.block, pages: linkPages, buttonClass: 'btn btn-small', onChange: live });
    rich.toolbar.classList.add('rich-bar');
    box.addEventListener('input', live);
    box.addEventListener('keydown', function (e) {
      if (e.key === 'Escape' && !rich.dialogOpen()) { e.preventDefault(); toFrame({ lou: 'text-cancel', field: field }); }
      else if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) { e.preventDefault(); live(); toFrame({ lou: 'text-done', field: field }); }
    });
    wrap.appendChild(rich.toolbar);
    wrap.appendChild(box);
    textHost.appendChild(wrap);
    text = { field: field, rich: rich };
    textBox.hidden = false;
    textBox.scrollIntoView({ block: 'nearest' });
    box.focus();
    var range = document.createRange(); // the cursor at the end of the text
    range.selectNodeContents(box);
    range.collapse(false);
    var sel = window.getSelection();
    sel.removeAllRanges();
    sel.addRange(range);
  }
  document.getElementById('text-done').addEventListener('click', function () {
    if (text) { toFrame({ lou: 'text-live', field: text.field, html: text.rich.value() }); toFrame({ lou: 'text-done', field: text.field }); }
  });
  document.getElementById('text-cancel').addEventListener('click', function () {
    if (text) toFrame({ lou: 'text-cancel', field: text.field });
  });

  // messages from the preview (editor.js)
  window.addEventListener('message', function (e) {
    if (e.origin !== location.origin || e.source !== frame.contentWindow || !e.data || !e.data.lou) return;
    var m = e.data;
    if (m.lou === 'text-open') {
      openText(m);
    } else if (m.lou === 'text-close') {
      closeText();
    } else if (m.lou === 'page') {
      closeText(); // a new page load: nothing is open in it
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
