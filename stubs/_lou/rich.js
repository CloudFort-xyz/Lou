/* Lou rich text: the one formatted-text editor behind the page editor (editor.js, inside the preview) and the entry and
   page fields forms (admin-fields.js). Same buttons, shortcuts, paste cleanup and link dialog everywhere.
   The server sanitises whatever arrives (Lou\Support\Html), so this only keeps the text tidy and the HTML valid.

   LouRich.attach(element, options) makes an element editable and returns {toolbar, value(), refresh(), destroy()}:
     t        translate function (English is the key)
     block    true: the spot can hold paragraphs, headings and lists; false: one line or paragraph, inline formatting only
     pages    function returning a Promise of [{id, title, group}] for "Page on this site" in the link dialog
     buttonClass  class of the toolbar buttons
     onChange called after every change */
(function () {
  'use strict';

  var INLINE_TAGS = /^(B|STRONG|I|EM|U|A|SPAN|CODE|BR|SUB|SUP|SMALL|MARK|S)$/;
  var BLOCK_TAGS = /^(P|UL|OL|H2|H3|H4|BLOCKQUOTE|PRE|HR|TABLE)$/;
  /** Elements a spot can be without room for paragraphs inside: such spots get inline formatting only. */
  var PHRASING = /^(P|H[1-6]|SPAN|A|STRONG|EM|B|I|SMALL|LABEL|BUTTON|DT|CAPTION|LEGEND|SUMMARY|Q|CITE|FIGCAPTION|TD|TH)$/;
  var SAFE_HREF = /^(https?:\/\/\S+|mailto:\S+|tel:[+\d][\d\s().-]*|\/\S*|#\S*|page:[A-Za-z0-9_\-\/:~]+(#[A-Za-z0-9_-]*)?)$/i;
  var DROP = /^(SCRIPT|STYLE|META|LINK|TITLE|HEAD|IMG|PICTURE|SVG|MATH|IFRAME|OBJECT|EMBED|VIDEO|AUDIO|CANVAS|FORM|INPUT|BUTTON|SELECT|TEXTAREA|TEMPLATE|NOSCRIPT|O:P)$/;
  var isMac = /Mac|iPhone|iPad/.test(navigator.platform || '');
  var mod = isMac ? '⌘' : 'Ctrl+';

  /** Whether a spot (the element marked editable) can hold paragraphs, headings and lists. */
  function allowsBlocks(el) { return !PHRASING.test(el.tagName); }

  function parse(html) {
    return new DOMParser().parseFromString('<div>' + html + '</div>', 'text/html').body.firstChild;
  }
  function unwrap(n) {
    while (n.firstChild) n.parentNode.insertBefore(n.firstChild, n);
    n.parentNode.removeChild(n);
  }
  function rename(n, tag) {
    var m = n.ownerDocument.createElement(tag);
    while (n.firstChild) m.appendChild(n.firstChild);
    n.parentNode.replaceChild(m, n);
    return m;
  }
  function blank(n) { return !/[^\s​]/.test(n.textContent || ''); }
  function hasBlockInside(n) { return !!n.querySelector('p,div,ul,ol,h1,h2,h3,h4,h5,h6,blockquote,pre,table,li,section,article'); }

  /**
   * Tidies HTML the browser made while editing: page links back to ids, a line typed as <div> becomes a paragraph, loose
   * text next to paragraphs gets one, a list the browser put inside a <p> comes out of it, empty formatting goes.
   */
  function normalise(html, block) {
    var root = parse(html);
    root.querySelectorAll('a[data-lou-page]').forEach(function (a) {
      a.setAttribute('href', 'page:' + a.getAttribute('data-lou-page'));
      a.removeAttribute('data-lou-page');
    });
    root.querySelectorAll('[style]').forEach(function (n) { n.removeAttribute('style'); });
    root.querySelectorAll('[class=""]').forEach(function (n) { n.removeAttribute('class'); });
    root.querySelectorAll('span:not([class])').forEach(unwrap);
    root.querySelectorAll('b,strong,i,em,u').forEach(function (n) {
      if (!n.firstChild) n.parentNode.removeChild(n);
    });
    if (block) {
      Array.prototype.slice.call(root.children).forEach(function (n) {
        if (n.tagName === 'DIV') { if (hasBlockInside(n)) unwrap(n); else rename(n, 'p'); }
      });
      wrapLoose(root);
      root.querySelectorAll('p').forEach(function (p) {
        if (blank(p) && !p.querySelector(':not(br)')) p.parentNode.removeChild(p);
      });
    } else {
      root.querySelectorAll('div,p').forEach(function (n) {
        if (n.nextSibling) n.parentNode.insertBefore(document.createElement('br'), n.nextSibling);
        unwrap(n);
      });
      var last = root.lastChild;
      if (last && last.nodeName === 'BR') root.removeChild(last); // the browser's placeholder at the end of the text
    }
    return root.innerHTML;
  }

  /** Loose text and inline formatting between blocks become paragraphs (only when there is a block at all). */
  function wrapLoose(root) {
    var kids = Array.prototype.slice.call(root.childNodes);
    if (!kids.some(function (n) { return n.nodeType === 1 && BLOCK_TAGS.test(n.tagName); })) return;
    var run = [];
    function flush() {
      var text = run.some(function (n) { return (n.nodeType === 1 && n.tagName !== 'BR') || !blank(n); });
      if (text) {
        while (run.length && run[run.length - 1].nodeName === 'BR') root.removeChild(run.pop());
        var p = root.ownerDocument.createElement('p');
        root.insertBefore(p, run[0]);
        run.forEach(function (n) { p.appendChild(n); });
      }
      run = [];
    }
    kids.forEach(function (n) {
      if (n.nodeType === 1 && BLOCK_TAGS.test(n.tagName)) flush();
      else if (n.nodeType === 1 || n.nodeType === 3) run.push(n);
    });
    flush();
  }

  /**
   * Pasted HTML (Word, Google Docs, web pages) reduced to what the toolbar can make: paragraphs, bold, italic, links,
   * and in block spots H2/H3 headings and lists. Bold and italic set with styles (Google Docs) become <b> and <i>.
   */
  function cleanPaste(html, block) {
    var src = new DOMParser().parseFromString(html, 'text/html').body;
    var doc = document.implementation.createHTMLDocument('');
    var out = doc.createElement('div');

    // read from the attribute: under the admin's CSP the browser doesn't apply style attributes, so n.style is empty
    function css(n, prop) {
      var m = (n.getAttribute('style') || '').match(new RegExp('(?:^|;)\\s*' + prop + '\\s*:\\s*([^;!]+)', 'i'));
      return m ? m[1].trim().toLowerCase() : '';
    }
    function weight(n) {
      var w = css(n, 'font-weight');
      return w === 'bold' || w === 'bolder' || parseInt(w, 10) >= 600 ? 1 : (w === 'normal' || (w && parseInt(w, 10) < 600) ? -1 : 0);
    }
    function walk(from, to) {
      Array.prototype.forEach.call(from.childNodes, function (n) {
        if (n.nodeType === 3) {
          var text = n.nodeValue.replace(/[\s ]+/g, function (s) { return / /.test(s) && s.length === 1 ? ' ' : ' '; });
          if (text) to.appendChild(doc.createTextNode(text));
          return;
        }
        if (n.nodeType !== 1) return;
        var tag = n.tagName.toUpperCase();
        if (DROP.test(tag)) return;
        var into = to, el = null;
        if (tag === 'BR') { to.appendChild(doc.createElement('br')); return; }
        if (/^H[1-6]$/.test(tag)) {
          el = block ? doc.createElement(tag === 'H1' || tag === 'H2' ? 'h2' : 'h3') : null;
        } else if (tag === 'UL' || tag === 'OL') {
          el = block ? doc.createElement(tag.toLowerCase()) : null;
        } else if (tag === 'LI') {
          el = block ? doc.createElement('li') : null;
        } else if (/^(P|DIV|SECTION|ARTICLE|BLOCKQUOTE|TR|DT|DD|FIGCAPTION|HEADER|FOOTER|ADDRESS|PRE)$/.test(tag)) {
          el = block && !hasBlockInside(n) ? doc.createElement('p') : null;
        } else if (tag === 'A') {
          var href = (n.getAttribute('href') || '').trim();
          if (SAFE_HREF.test(href) && !/^#/.test(href)) { el = doc.createElement('a'); el.setAttribute('href', href); }
        } else if (tag === 'B' || tag === 'STRONG') {
          el = weight(n) === -1 ? null : doc.createElement('b'); // Google Docs wraps everything in <b style="font-weight:normal">
        } else if (tag === 'I' || tag === 'EM') {
          el = css(n, 'font-style') === 'normal' ? null : doc.createElement('i');
        }
        if (!el) {
          // styled spans (Google Docs, Word): bold and italic from the style
          var bold = weight(n) === 1, italic = css(n, 'font-style') === 'italic';
          if (bold) { el = doc.createElement('b'); }
          if (italic) { var i = doc.createElement('i'); if (el) el.appendChild(i); else el = i; into = i; }
        }
        if (el) {
          to.appendChild(el);
          if (into === to) into = el;
          walk(n, into);
        } else {
          walk(n, to);
          if (!block && /^(P|DIV|LI|H[1-6]|TR|BLOCKQUOTE|PRE)$/.test(tag)) to.appendChild(doc.createElement('br'));
          if (/^(TD|TH)$/.test(tag)) to.appendChild(doc.createTextNode(' '));
        }
      });
    }
    walk(src, out);
    out.querySelectorAll('b b, i i, h2 b, h3 b').forEach(unwrap);
    out.querySelectorAll('b,i,a').forEach(function (n) { if (blank(n) && !n.querySelector('br')) unwrap(n); });
    return normalise(out.innerHTML, block);
  }

  /** Plain pasted text: blank lines start paragraphs (in block spots), single line breaks stay line breaks. */
  function textToHtml(text, block) {
    var esc = function (s) { return s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;'); };
    text = text.replace(/\r\n?/g, '\n').replace(/^\n+|\n+$/g, '');
    if (!block) return esc(text).replace(/\n+/g, '<br>');
    var paras = text.split(/\n\s*\n/);
    if (paras.length === 1) return esc(text).replace(/\n/g, '<br>');
    return paras.map(function (p) { return '<p>' + esc(p.trim()).replace(/\n/g, '<br>') + '</p>'; }).join('');
  }

  function attach(el, opts) {
    var t = opts.t, block = opts.block !== false, doc = el.ownerDocument, win = doc.defaultView;
    var changed = function () { if (opts.onChange) opts.onChange(); refresh(); };
    var exec = function (cmd, arg) {
      record();
      try { doc.execCommand('styleWithCSS', false, false); } catch (e) { /* not supported */ }
      try { doc.execCommand('defaultParagraphSeparator', false, 'p'); } catch (e) { /* not supported */ }
      doc.execCommand(cmd, false, arg === undefined ? null : arg);
      record();
      changed();
    };

    // ------------------------------------------------------------ undo and redo
    // Our own steps (typing pauses, each button, paste, link), the same in every browser: the browser's own undo doesn't
    // know about text put in by a paste or a link, which are inserted here directly (execCommand('insertHTML') restyles them).
    var steps = [], step = -1, typingTimer = 0;
    function caretOffset() {
      var sel = selectionIn();
      if (!sel) return -1;
      var r = doc.createRange();
      r.selectNodeContents(el);
      r.setEnd(sel.getRangeAt(0).endContainer, sel.getRangeAt(0).endOffset);
      return r.toString().length;
    }
    function placeCaret(offset) {
      var walker = doc.createTreeWalker(el, NodeFilter.SHOW_TEXT), n, left = offset, r = doc.createRange();
      r.selectNodeContents(el);
      r.collapse(false);
      while (offset >= 0 && (n = walker.nextNode())) {
        if (left <= n.nodeValue.length) { r.setStart(n, left); r.collapse(true); break; }
        left -= n.nodeValue.length;
      }
      var sel = win.getSelection();
      sel.removeAllRanges();
      sel.addRange(r);
    }
    function record() {
      clearTimeout(typingTimer);
      var html = el.innerHTML;
      if (step >= 0 && steps[step].html === html) { steps[step].caret = caretOffset(); return; }
      steps = steps.slice(0, step + 1);
      steps.push({ html: html, caret: caretOffset() });
      if (steps.length > 200) steps.shift();
      step = steps.length - 1;
    }
    function undoRedo(dir) {
      record();
      var to = step + dir;
      if (to < 0 || to >= steps.length) return;
      step = to;
      el.innerHTML = steps[step].html;
      steps[step].html = el.innerHTML; // as the browser reads it back, so the next step compares like with like
      placeCaret(steps[step].caret);
      changed();
    }

    // ------------------------------------------------------------ where the cursor is
    function selectionIn() {
      var sel = win.getSelection();
      if (!sel || !sel.rangeCount) return null;
      var n = sel.getRangeAt(0).commonAncestorContainer;
      return el.contains(n) ? sel : null;
    }
    function around(selector) {
      var sel = selectionIn();
      if (!sel) return null;
      var n = sel.anchorNode;
      n = n && n.nodeType === 3 ? n.parentNode : n;
      var hit = n && n.closest ? n.closest(selector) : null;
      return hit && el.contains(hit) && hit !== el ? hit : null;
    }
    function blockTag() {
      var b = around('h2,h3,h4,p,li,blockquote,pre');
      return b ? b.tagName.toLowerCase() : '';
    }

    // ------------------------------------------------------------ toolbar
    var buttons = [];
    var toolbar = doc.createElement('div');
    toolbar.className = 'lou-rich-bar';
    toolbar.setAttribute('role', 'toolbar');
    toolbar.setAttribute('aria-label', t('Text formatting'));

    function add(label, title, cls, run, state) {
      var b = doc.createElement('button');
      b.type = 'button';
      b.className = (opts.buttonClass || '') + ' lou-rich-' + cls;
      b.textContent = label;
      b.title = title;
      b.setAttribute('aria-label', title);
      if (state) b.setAttribute('aria-pressed', 'false');
      b.addEventListener('mousedown', function (e) { e.preventDefault(); }); // keep the text selection
      b.addEventListener('click', function (e) {
        e.preventDefault();
        e.stopPropagation();
        if (doc.activeElement !== el) el.focus();
        run();
      });
      buttons.push({ el: b, state: state });
      toolbar.appendChild(b);
    }
    function query(cmd) { try { return doc.queryCommandState(cmd); } catch (e) { return false; } }

    add('B', t('Bold') + ' (' + mod + 'B)', 'bold', function () { exec('bold'); }, function () { return query('bold'); });
    add('I', t('Italic') + ' (' + mod + 'I)', 'italic', function () { exec('italic'); }, function () { return query('italic'); });
    add('🔗', t('Link') + ' (' + mod + 'K)', 'link', function () { linkDialog(); }, function () { return !!around('a'); });
    if (block) {
      ['h2', 'h3'].forEach(function (h) {
        add(h.toUpperCase(), (h === 'h2' ? t('Heading') : t('Subheading')) + ' (' + t('click again for a paragraph') + ')', h,
          function () { exec('formatBlock', blockTag() === h ? 'p' : h); }, function () { return blockTag() === h; });
      });
      add('•', t('Bulleted list'), 'ul', function () { list('insertUnorderedList'); }, function () { return !!around('ul'); });
      add('1.', t('Numbered list'), 'ol', function () { list('insertOrderedList'); }, function () { return !!around('ol'); });
    }
    add('⌫', t('Clear formatting'), 'clear', clear);

    function list(cmd) {
      // a list made from a line that isn't in a paragraph yet would end up inside one
      if (!blockTag()) exec('formatBlock', 'p');
      exec(cmd);
    }
    function clear() {
      var sel = selectionIn();
      if (sel && sel.isCollapsed) {
        // nothing selected: the whole paragraph (or line) the cursor is in
        var b = around('p,h2,h3,h4,li,blockquote') || el;
        var r = doc.createRange();
        r.selectNodeContents(b);
        sel.removeAllRanges();
        sel.addRange(r);
      }
      exec('removeFormat');
      exec('unlink');
      if (block && /^h/.test(blockTag())) exec('formatBlock', 'p');
    }

    function refresh() {
      var inside = !!selectionIn();
      buttons.forEach(function (b) {
        if (!b.state) return;
        var on = inside && b.state();
        b.el.setAttribute('aria-pressed', on ? 'true' : 'false');
      });
    }
    var onSelection = function () { refresh(); };
    doc.addEventListener('selectionchange', onSelection);

    /**
     * Puts HTML at the cursor ourselves (Chrome's insertHTML turns pasted <b> into style attributes, which the CSP blocks):
     * inline content goes in place; blocks split the paragraph the cursor is in and go between the two halves.
     */
    function insert(html) {
      record();
      var sel = selectionIn();
      if (!sel) { el.focus(); sel = selectionIn(); }
      if (!sel) return;
      var range = sel.getRangeAt(0);
      range.deleteContents();
      var tpl = doc.createElement('template');
      tpl.innerHTML = html;
      var frag = tpl.content, last = frag.lastChild;
      if (!last) return;
      var hasBlocks = Array.prototype.some.call(frag.childNodes, function (n) { return n.nodeType === 1 && BLOCK_TAGS.test(n.tagName); });
      var top = range.startContainer;
      while (top && top.parentNode !== el) top = top.parentNode;
      if (!hasBlocks || !top || top === el || top.nodeType !== 1 || !BLOCK_TAGS.test(top.tagName) || top.tagName === 'UL' || top.tagName === 'OL') {
        if (hasBlocks && top && top.parentNode === el && top.nodeType === 1 && (top.tagName === 'UL' || top.tagName === 'OL')) {
          el.insertBefore(frag, top.nextSibling); // blocks pasted into a list go after it
        } else {
          range.insertNode(frag);
        }
      } else {
        var tail = doc.createRange();
        tail.setStart(range.startContainer, range.startOffset);
        tail.setEnd(top, top.childNodes.length);
        var rest = top.cloneNode(false);
        rest.appendChild(tail.extractContents());
        el.insertBefore(rest, top.nextSibling);
        el.insertBefore(frag, rest);
        [top, rest].forEach(function (b) { if (blank(b) && !b.querySelector(':not(br)')) b.remove(); });
      }
      var r = doc.createRange();
      if (last.nodeType === 1 && BLOCK_TAGS.test(last.tagName) && last.tagName !== 'HR') { r.selectNodeContents(last); r.collapse(false); }
      else { r.setStartAfter(last); r.collapse(true); } // after an inserted link, so typing goes on outside it
      sel.removeAllRanges();
      sel.addRange(r);
      record();
      changed();
    }

    // ------------------------------------------------------------ keys, Enter and paste
    var onKey = function (e) {
      if (dialog) return;
      var k = (e.key || '').toLowerCase();
      if ((e.ctrlKey || e.metaKey) && !e.altKey && (k === 'z' || (k === 'y' && !e.shiftKey))) {
        e.preventDefault();
        e.stopPropagation();
        undoRedo(k === 'z' && !e.shiftKey ? -1 : 1);
        return;
      }
      if ((e.ctrlKey || e.metaKey) && !e.altKey && !e.shiftKey && /^[biku]$/.test(k)) {
        // ours on purpose: browsers differ (Firefox's Ctrl+B opens the bookmarks sidebar, Ctrl+U shows the source)
        e.preventDefault();
        e.stopPropagation();
        if (k === 'b') exec('bold');
        else if (k === 'i') exec('italic');
        else if (k === 'k') linkDialog();
        return;
      }
      if (e.key === 'Enter' && !e.isComposing) {
        if (!block || e.shiftKey) {
          e.preventDefault();
          exec('insertLineBreak');
        } else if (!blockTag()) {
          // a line typed straight into the box: make it a paragraph first, so Enter starts the next one (not a <div>)
          exec('formatBlock', 'p');
        }
      }
    };
    var onPaste = function (e) {
      var data = e.clipboardData || win.clipboardData;
      if (!data) return;
      e.preventDefault();
      var html = data.getData('text/html');
      var out = html ? cleanPaste(html, block) : textToHtml(data.getData('text/plain'), block);
      if (out) insert(out);
    };
    var onInput = function () {
      clearTimeout(typingTimer);
      typingTimer = setTimeout(record, 600); // typing is undone a pause at a time
    };
    var onFocus = function () {
      if (block && blank(el) && !el.querySelector('p,ul,ol,h2,h3')) {
        // an empty box starts with a paragraph, so the first line is one too
        el.innerHTML = '<p><br></p>';
        var r = doc.createRange();
        r.setStart(el.firstChild, 0);
        r.collapse(true);
        var sel = win.getSelection();
        sel.removeAllRanges();
        sel.addRange(r);
      }
    };
    el.addEventListener('keydown', onKey);
    el.addEventListener('paste', onPaste);
    el.addEventListener('input', onInput);
    el.addEventListener('focus', onFocus);

    // ------------------------------------------------------------ link dialog
    var dialog = null;
    function closeDialog(restore) {
      if (!dialog) return;
      dialog.box.remove();
      var range = dialog.range;
      dialog = null;
      el.focus();
      if (restore && range) {
        var sel = win.getSelection();
        sel.removeAllRanges();
        sel.addRange(range);
      }
    }

    function linkDialog() {
      if (dialog) return;
      var sel = selectionIn();
      var range = sel ? sel.getRangeAt(0).cloneRange() : null;
      var link = around('a');
      var current = link ? (link.getAttribute('data-lou-page') ? 'page:' + link.getAttribute('data-lou-page') : link.getAttribute('href') || '') : '';

      var box = doc.createElement('div');
      box.className = 'lou-linkbox';
      box.setAttribute('role', 'dialog');
      box.setAttribute('aria-modal', 'true');
      box.setAttribute('aria-label', t('Link'));
      var h = doc.createElement('strong');
      h.textContent = link ? t('Change the link') : t('Add a link');
      box.appendChild(h);

      function field(text, input) {
        var l = doc.createElement('label');
        l.appendChild(doc.createTextNode(text));
        l.appendChild(input);
        box.appendChild(l);
        return input;
      }
      var select = field(t('Page on this site'), doc.createElement('select'));
      var none = doc.createElement('option');
      none.value = '';
      none.textContent = t('— a web address instead —');
      select.appendChild(none);
      var address = field(t('Web address'), doc.createElement('input'));
      address.type = 'text';
      address.placeholder = 'https://';
      address.setAttribute('inputmode', 'url');
      address.setAttribute('autocomplete', 'off');
      var note = doc.createElement('small');
      note.textContent = t('An address starts with https://, / or mailto:. A page link follows the page if its address changes.');
      box.appendChild(note);
      var error = doc.createElement('p');
      error.className = 'lou-linkbox-error';
      error.setAttribute('role', 'alert');
      error.hidden = true;
      box.appendChild(error);

      var pageId = /^page:/.test(current) ? current.slice(5) : '';
      if (!pageId) address.value = current;
      if (opts.pages) {
        var loading = doc.createElement('option');
        loading.disabled = true;
        loading.textContent = t('Loading…');
        select.appendChild(loading);
        opts.pages().then(function (pages) {
          loading.remove();
          var groups = {};
          pages.forEach(function (p) {
            var o = doc.createElement('option');
            o.value = p.id;
            o.textContent = p.title;
            if (p.group) {
              if (!groups[p.group]) { groups[p.group] = doc.createElement('optgroup'); groups[p.group].label = p.group; select.appendChild(groups[p.group]); }
              groups[p.group].appendChild(o);
            } else {
              select.insertBefore(o, Object.keys(groups).length ? groups[Object.keys(groups)[0]] : null);
            }
          });
          if (pageId) {
            select.value = pageId.split('#')[0];
            if (select.value !== pageId.split('#')[0]) address.value = current; // a page that is gone: show the id
          }
          address.disabled = select.value !== '';
        }, function () { loading.textContent = t('Failed'); });
      }
      select.addEventListener('change', function () { address.disabled = select.value !== ''; error.hidden = true; });

      var row = doc.createElement('div');
      row.className = 'lou-linkbox-actions';
      function action(text, cls, run) {
        var b = doc.createElement('button');
        b.type = 'button';
        b.className = (opts.buttonClass || '') + ' ' + cls;
        b.textContent = text;
        b.addEventListener('click', function (e) { e.preventDefault(); e.stopPropagation(); run(); });
        row.appendChild(b);
        return b;
      }
      action(link ? t('Save the link') : t('Add the link'), 'lou-linkbox-ok', apply);
      if (link) action(t('Remove the link'), 'lou-linkbox-remove', function () { closeDialog(true); selectNode(link); exec('unlink'); });
      action(t('Cancel'), 'lou-linkbox-cancel', function () { closeDialog(true); });
      box.appendChild(row);

      function apply() {
        var href = '', text = '';
        if (select.value) {
          href = 'page:' + select.value;
          text = select.options[select.selectedIndex].textContent;
        } else {
          href = address.value.trim();
          if (/^www\./i.test(href)) href = 'https://' + href;
          else if (/^[^\s@\/:]+@[^\s@\/]+\.[^\s@\/]+$/.test(href)) href = 'mailto:' + href;
          if (!SAFE_HREF.test(href)) {
            error.textContent = href === '' || href === 'https://' ? t('Choose a page or type an address.')
              : t('This address would not work as a link. Start it with https://, / or mailto:.');
            error.hidden = false;
            address.focus();
            return;
          }
          text = href.replace(/^mailto:|^tel:/, '');
        }
        closeDialog(true);
        if (link) {
          record();
          link.setAttribute('href', href);
          link.removeAttribute('data-lou-page');
          record();
          changed();
        } else if (range && !range.collapsed) {
          exec('createLink', href);
        } else {
          var a = doc.createElement('a');
          a.setAttribute('href', href);
          a.textContent = text;
          insert(a.outerHTML);
        }
      }
      function selectNode(n) {
        var r = doc.createRange();
        r.selectNodeContents(n);
        var s = win.getSelection();
        s.removeAllRanges();
        s.addRange(r);
      }

      box.addEventListener('keydown', function (e) {
        e.stopPropagation();
        if (e.key === 'Escape') { e.preventDefault(); closeDialog(true); }
        else if (e.key === 'Enter' && e.target.tagName !== 'BUTTON') { e.preventDefault(); apply(); }
      });
      box.addEventListener('mousedown', function (e) { e.stopPropagation(); });
      box.addEventListener('click', function (e) { e.stopPropagation(); });
      (opts.host || doc.body).appendChild(box);
      dialog = { box: box, range: range };
      (pageId || (!current && opts.pages) ? select : address).focus();
    }

    function value() { return normalise(el.innerHTML, block); }
    function destroy() {
      closeDialog(false);
      doc.removeEventListener('selectionchange', onSelection);
      el.removeEventListener('keydown', onKey);
      el.removeEventListener('paste', onPaste);
      el.removeEventListener('input', onInput);
      clearTimeout(typingTimer);
      el.removeEventListener('focus', onFocus);
      toolbar.remove();
    }
    function isOpen() { return !!dialog; }
    record();
    refresh();
    return { toolbar: toolbar, value: value, refresh: refresh, destroy: destroy, dialogOpen: isOpen };
  }

  window.LouRich = { attach: attach, normalise: normalise, cleanPaste: cleanPaste, allowsBlocks: allowsBlocks };
})();
