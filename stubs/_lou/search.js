/* Site search without server code (SPEC 6.4). The build writes the index; this file fetches it the first time a
   search box is used, and matches in the browser. Same normalisation as Lou\Build\SearchIndex::normalize(). */
(function () {
  'use strict';
  var SPECIAL = { 'ß': 'ss', 'æ': 'ae', 'œ': 'oe', 'ø': 'o', 'ł': 'l', 'đ': 'd', 'ð': 'd', 'þ': 'th', 'ı': 'i' };
  var SPECIAL_RE = /[ßæœøłđðþı]/g;
  var MARKS = /\p{M}+/gu;
  var SPLIT = /[^\p{L}\p{N}]+/u;
  var WORD_CHAR = /[\p{L}\p{N}]/u;
  var W_TITLE = 10, W_HEADING = 4, W_DESC = 3; // as in SearchIndex
  var EXACT = 1, PREFIX = 0.6, INSIDE = 0.25;
  var DROPDOWN = 8;

  function norm(s) {
    return s.toLowerCase().replace(SPECIAL_RE, function (c) { return SPECIAL[c]; }).normalize('NFD').replace(MARKS, '');
  }
  function len(s) { return Array.from(s).length; }
  function words(s) { return norm(s).split(SPLIT).filter(function (w) { return len(w) > 1; }); }
  function unique(a) { return a.filter(function (w, i) { return a.indexOf(w) === i; }); }
  function hex(s) {
    return Array.from(new TextEncoder().encode(s), function (b) { return (b < 16 ? '0' : '') + b.toString(16); }).join('');
  }
  // how well a word of the page matches a query word
  function kind(word, term, inside) {
    if (word === term) return EXACT;
    if (word.lastIndexOf(term, 0) === 0) return PREFIX;
    return inside && term.length > 2 && word.indexOf(term) > 0 ? INSIDE : 0;
  }

  // ------------------------------------------------------------------ the index

  var loaded = {};
  function getJSON(url) {
    return fetch(url, { credentials: 'same-origin' }).then(function (r) {
      if (r.ok) return r.json();
      throw new Error('HTTP ' + r.status);
    });
  }
  function index(url) {
    if (!loaded[url]) {
      loaded[url] = getJSON(url).then(function (m) { return m.mode === 'shards' ? sharded(m) : single(m); });
      loaded[url].catch(function () { delete loaded[url]; }); // try again on the next use
    }
    return loaded[url];
  }

  function single(m) {
    // per page: word -> score (fields + a BM25 share of the body), as SearchIndex::postings() scores shards
    var pages = m.pages.map(function (p) { return { url: p[0], title: p[1], desc: p[2], body: p[4], counts: count(words(p[4])) }; });
    var total = 0;
    pages.forEach(function (p) { total += p.counts.n; });
    var avg = Math.max(1, total / Math.max(1, pages.length));
    pages.forEach(function (p, i) {
      var s = {};
      Object.keys(p.counts.tf).forEach(function (w) {
        var tf = p.counts.tf[w];
        s[w] = tf * 2.2 / (tf + 1.2 * (0.25 + 0.75 * p.counts.n / avg));
      });
      [[W_TITLE, p.title], [W_HEADING, m.pages[i][3]], [W_DESC, p.desc]].forEach(function (f) {
        unique(words(f[1])).forEach(function (w) { s[w] = (s[w] || 0) + f[0]; });
      });
      p.scores = s;
      p.words = Object.keys(s);
    });
    return {
      pages: pages,
      search: function (terms) {
        return Promise.resolve(combine(terms.map(function (t) {
          var best = {};
          pages.forEach(function (p, i) {
            p.words.forEach(function (w) {
              var k = kind(w, t, true);
              if (k && k * p.scores[w] > (best[i] || 0)) best[i] = k * p.scores[w];
            });
          });
          return best;
        })));
      }
    };
  }
  function count(list) {
    var tf = {};
    list.forEach(function (w) { tf[w] = (tf[w] || 0) + 1; });
    return { tf: tf, n: list.length };
  }

  function sharded(m) {
    var pages = m.pages.map(function (p) { return { url: p[0], title: p[1], desc: p[2], body: '' }; }), have = {};
    m.shards.forEach(function (k) { have[k] = true; });
    function shard(term) {
      var chars = Array.from(term), key = chars.slice(0, 2).join('');
      if (m.split.indexOf(key) >= 0 && chars.length > 2) key = chars.slice(0, 3).join('');
      if (!have[key]) return Promise.resolve({});
      var url = m.base + hex(key) + '.json';
      if (!loaded[url]) {
        loaded[url] = getJSON(url);
        loaded[url].catch(function () { delete loaded[url]; });
      }
      return loaded[url];
    }
    return {
      pages: pages,
      search: function (terms) {
        // a two-letter word whose shard is split finds only whole words; with nothing found, wait for one more letter
        var short = terms.some(function (t) { return len(t) === 2 && m.split.indexOf(t) >= 0; });
        return Promise.all(terms.map(function (t) {
          return shard(t).then(function (s) {
            var best = {};
            Object.keys(s).forEach(function (w) {
              var k = kind(w, t, false);
              if (k) s[w].forEach(function (p) { if (k * p[1] > (best[p[0]] || 0)) best[p[0]] = k * p[1]; });
            });
            return best;
          });
        })).then(function (perTerm) {
          var hits = combine(perTerm);
          return hits.length || !short ? hits : null;
        });
      }
    };
  }

  // every query word must match; the scores add up
  function combine(perTerm) {
    var out = [];
    Object.keys(perTerm[0] || {}).forEach(function (i) {
      var sum = 0;
      for (var t = 0; t < perTerm.length; t++) {
        if (!perTerm[t][i]) return;
        sum += perTerm[t][i];
      }
      out.push({ i: +i, score: sum });
    });
    return out;
  }

  function query(url, q) {
    var terms = unique(words(q));
    return index(url).then(function (ix) {
      if (!terms.length) return [];
      return ix.search(terms).then(function (hits) {
        if (!hits) return null; // keep typing
        hits.sort(function (a, b) {
          return b.score - a.score || ix.pages[a.i].title.length - ix.pages[b.i].title.length || a.i - b.i;
        });
        return hits.map(function (h) { return ix.pages[h.i]; });
      });
    });
  }

  // ------------------------------------------------------------------ showing results

  // text with the query words marked where a word starts, built from text nodes only, never parsed as HTML
  function marked(text, terms) {
    var n = '', at = [], frag = document.createDocumentFragment(), ranges = [], last = 0, pos = 0;
    Array.from(text).forEach(function (ch) {
      var c = norm(ch);
      for (var j = 0; j < c.length; j++) at.push(pos);
      n += c;
      pos += ch.length;
    });
    at.push(text.length);
    terms.forEach(function (t) {
      for (var p = n.indexOf(t); p >= 0; p = n.indexOf(t, p + 1)) {
        if (p === 0 || !WORD_CHAR.test(n.charAt(p - 1))) ranges.push([at[p], Math.max(at[p + t.length], at[p] + 1)]);
      }
    });
    ranges.sort(function (a, b) { return a[0] - b[0]; }).forEach(function (r) {
      if (r[0] < last) return;
      frag.append(text.slice(last, r[0]));
      var mark = document.createElement('mark');
      mark.textContent = text.slice(r[0], r[1]);
      frag.append(mark);
      last = r[1];
    });
    frag.append(text.slice(last));
    return frag;
  }

  // a piece of the body around the first match, else the description, else the start of the body
  function snippet(page, terms) {
    var body = page.body, nb = norm(body), best = -1;
    terms.forEach(function (t) {
      var p = nb.search(new RegExp('(^|[^\\p{L}\\p{N}])' + t.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'), 'u'));
      if (p >= 0 && (best < 0 || p < best)) best = p;
    });
    if (best < 0 || nb.length !== body.length) {
      return page.desc || cut(body, 0, 160);
    }
    var start = Math.max(0, body.lastIndexOf(' ', Math.max(0, best - 50)));
    return cut(body, start, 160);
  }
  function cut(s, start, max) {
    var out = s.slice(start, start + max), end = out.lastIndexOf(' ');
    if (start + max < s.length && end > max / 2) out = out.slice(0, end);
    return (start > 0 ? '…' : '') + out.trim() + (start + max < s.length ? '…' : '');
  }

  function result(page, terms, cls) {
    var a = document.createElement('a'), t = document.createElement('span'), s = document.createElement('span');
    a.href = page.url;
    t.className = cls + '__title';
    t.append(marked(page.title, terms));
    s.className = cls + '__snippet';
    s.append(marked(snippet(page, terms), terms));
    a.append(t, ' ', s);
    return a;
  }

  function countText(el, n) {
    if (!n) return el.dataset.none;
    return n === 1 ? el.dataset.countOne : el.dataset.count.replace('{n}', n);
  }
  function tooShort(q) { var w = norm(q).split(SPLIT).filter(Boolean); return w.length > 0 && w.every(function (x) { return len(x) < 2; }); }

  // ------------------------------------------------------------------ the search box (WAI-ARIA combobox)

  function box(form) {
    var input = form.querySelector('[role="combobox"]'), list = form.querySelector('[role="listbox"]'),
      status = form.querySelector('.search__status'), url = form.dataset.search, timer = 0, seq = 0, active = -1;
    if (!input || !list || !url) return;

    function say(text) { if (status.textContent !== text) status.textContent = text; }
    function options() { return list.querySelectorAll('[role="option"]'); }
    function open(on) {
      list.hidden = !on;
      input.setAttribute('aria-expanded', on ? 'true' : 'false');
      if (!on) move(-1);
    }
    function move(i) {
      var opts = options();
      if (active >= 0 && opts[active]) opts[active].setAttribute('aria-selected', 'false');
      active = opts.length ? Math.max(-1, Math.min(i, opts.length - 1)) : -1;
      if (active >= 0) {
        opts[active].setAttribute('aria-selected', 'true');
        opts[active].scrollIntoView({ block: 'nearest' });
        input.setAttribute('aria-activedescendant', opts[active].id);
      } else {
        input.removeAttribute('aria-activedescendant');
      }
    }
    function run() {
      var q = input.value, mine = ++seq;
      if (!q.trim()) { list.textContent = ''; open(false); say(''); return; }
      if (tooShort(q)) { list.textContent = ''; open(false); say(form.dataset.min); return; }
      query(url, q).then(function (pages) {
        if (mine !== seq) return; // a newer query is on its way
        var terms = unique(words(q));
        list.textContent = '';
        if (!pages) { open(false); say(''); return; }
        pages.slice(0, DROPDOWN).forEach(function (p, i) {
          var li = document.createElement('li'), a = result(p, terms, 'search');
          li.setAttribute('role', 'presentation');
          a.setAttribute('role', 'option');
          a.setAttribute('aria-selected', 'false');
          a.tabIndex = -1;
          a.id = input.id + '-opt-' + i;
          li.append(a);
          list.append(li);
        });
        active = -1;
        input.removeAttribute('aria-activedescendant');
        open(pages.length > 0);
        say(countText(form, pages.length));
      }, function () {
        if (mine === seq) { open(false); say(form.dataset.error); }
      });
    }

    function warm() { index(url).catch(function () {}); }
    input.addEventListener('focus', warm);
    input.addEventListener('pointerdown', warm);
    input.addEventListener('input', function () { clearTimeout(timer); timer = setTimeout(run, 80); });
    input.addEventListener('keydown', function (e) {
      var opts = options();
      if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
        if (!opts.length) return;
        e.preventDefault();
        if (list.hidden) open(true);
        move(e.key === 'ArrowDown' ? (active + 1) % opts.length : (active <= 0 ? opts.length : active) - 1);
      } else if (e.key === 'Escape') {
        if (!list.hidden) { e.preventDefault(); open(false); } else if (input.value) { e.preventDefault(); input.value = ''; run(); }
      } else if (e.key === 'Enter') {
        if (active >= 0 && opts[active]) { e.preventDefault(); location.href = opts[active].href; }
      }
    });
    form.addEventListener('submit', function (e) {
      // with a results page the form opens it; without one, Enter goes to the first result
      if (form.hasAttribute('action') && input.value.trim()) return;
      e.preventDefault();
      var first = options()[0];
      if (first) location.href = first.href;
    });
    // keep the focus in the box while a result is clicked (Safari doesn't focus links)
    list.addEventListener('pointerdown', function (e) { e.preventDefault(); });
    form.addEventListener('focusout', function (e) { if (!form.contains(e.relatedTarget)) open(false); });
    input.addEventListener('focus', function () { if (options().length && input.value.trim()) open(true); });
  }

  // ------------------------------------------------------------------ the results page

  function page(el) {
    var q = new URLSearchParams(location.search).get('q') || '', status = el.querySelector('.search-results__status'),
      list = el.querySelector('.search-results__list');
    document.querySelectorAll('form.search input[name="q"]').forEach(function (i) { i.value = q; });
    if (!q.trim()) return;
    if (tooShort(q)) { status.textContent = el.dataset.min; return; }
    query(el.dataset.search, q).then(function (pages) {
      var terms = unique(words(q));
      pages = pages || [];
      pages.forEach(function (p) {
        var li = document.createElement('li');
        li.append(result(p, terms, 'search-results'));
        list.append(li);
      });
      status.textContent = countText(el, pages.length);
    }, function () { status.textContent = el.dataset.error; });
  }

  document.querySelectorAll('form.search[data-search]').forEach(box);
  document.querySelectorAll('[data-search-results]').forEach(page);
})();
