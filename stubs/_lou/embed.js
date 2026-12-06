/* Click-to-load players for oembed fields (Lou\Content\Embeds). Pages show a link with a thumbnail; nothing is
   loaded from YouTube, Vimeo, Spotify or SoundCloud until the visitor clicks it. Without JavaScript the link opens
   the provider's page instead. */
(function () {
  'use strict';
  document.addEventListener('click', function (ev) {
    if (ev.defaultPrevented || ev.button !== 0 || ev.metaKey || ev.ctrlKey || ev.shiftKey || ev.altKey) {
      return;
    }
    var link = ev.target.closest ? ev.target.closest('a[data-embed]') : null;
    var src = link ? link.getAttribute('data-embed') : '';
    if (!link || !/^https:\/\//.test(src)) {
      return;
    }
    ev.preventDefault();
    var frame = document.createElement('iframe');
    frame.className = 'embed-frame';
    frame.src = src;
    frame.title = link.getAttribute('data-embed-title') || '';
    frame.width = link.getAttribute('data-embed-width') || '560';
    frame.height = link.getAttribute('data-embed-height') || '315';
    frame.allow = 'autoplay; encrypted-media; picture-in-picture; fullscreen; clipboard-write';
    frame.allowFullscreen = true;
    // players such as YouTube's refuse to play without knowing the embedding site
    frame.referrerPolicy = 'strict-origin-when-cross-origin';
    link.parentNode.replaceChild(frame, link);
    frame.focus();
  });
})();
