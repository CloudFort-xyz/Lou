/* Lou admin, entry form fields (views/_field.php, _reorder.php): rich text, repeating rows and manual order. Needs admin.js. */
(function () {
  'use strict';
  var t = window.LouAdmin.t;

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
})();
