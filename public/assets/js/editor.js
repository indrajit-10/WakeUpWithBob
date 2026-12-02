/**
 * Admin composer toolbar — Bold / Italic / Underline + an emoji picker.
 *
 * The post box stays an ordinary <textarea>: the buttons wrap the selected text in
 * the same markers the server understands (**bold**, *italic*, ++underline++), so
 * what you write is what format_post_text() renders. Nothing here is trusted by the
 * server — it is a typing convenience only.
 *
 * Styles STACK: bolding italic text gives ***both***, and each button toggles only
 * its own style back off. The markers are re-emitted in a fixed order the renderer
 * always understands.
 *
 * No inline JS anywhere (the site's CSP is script-src 'self'); everything is wired
 * by event delegation on data-* attributes, matching app.js.
 *
 *   data-editor-cmd="bold|italic|underline"   toolbar button, wraps the selection
 *   data-editor-emoji="😀"                    inserts that character at the cursor
 *   data-editor-target="ID"                   set on the toolbar: which textarea it drives
 */
(function () {
  'use strict';

  var MARKERS = { bold: '**', italic: '*', underline: '++' };
  // Peel order: ** before * so a bold edge is never misread as italic.
  var PEEL  = [['bold', '**'], ['underline', '++'], ['italic', '*']];
  var CANON = ['underline', 'bold', 'italic'];   // outer -> inner when re-emitting

  /** The textarea a toolbar control belongs to. */
  function targetOf(el) {
    var bar = el.closest('[data-editor-target]');
    return bar ? document.getElementById(bar.getAttribute('data-editor-target')) : null;
  }

  /** Put `value` into the field, keeping undo history working where supported. */
  function replaceRange(field, start, end, value) {
    field.focus();
    field.setSelectionRange(start, end);
    // execCommand keeps the browser's native undo stack intact; setRangeText is the
    // modern fallback (undo is coarser there, but nothing breaks).
    var ok = false;
    try { ok = document.execCommand('insertText', false, value); } catch (e) { ok = false; }
    if (!ok) {
      if (typeof field.setRangeText === 'function') {
        field.setRangeText(value, start, end, 'end');
      } else {
        field.value = field.value.slice(0, start) + value + field.value.slice(end);
      }
      field.dispatchEvent(new Event('input', { bubbles: true }));
    }
  }

  /** Toggle one style on a single line's text, stacking/unstacking cleanly.
   *  Leading/trailing whitespace is kept OUTSIDE the markers (the renderer needs
   *  the markers to hug the text), and any markers already wrapping the text are
   *  parsed so the requested style can be flipped without disturbing the others. */
  function toggleOnLine(line, styleName) {
    var lead = line.match(/^\s*/)[0];
    var tail = line.match(/\s*$/)[0];
    var core = line.slice(lead.length, line.length - tail.length);
    if (core === '') { return line; }            // blank / spaces only

    var styles = { bold: false, italic: false, underline: false };
    var changed = true;
    while (changed) {
      changed = false;
      for (var i = 0; i < PEEL.length; i++) {
        var name = PEEL[i][0], m = PEEL[i][1], L = m.length;
        if (core.length >= 2 * L && core.slice(0, L) === m && core.slice(-L) === m) {
          styles[name] = !styles[name];
          core = core.slice(L, core.length - L);
          changed = true;
          break;
        }
      }
    }

    styles[styleName] = !styles[styleName];       // flip the button that was clicked

    var open = '', close = '';
    for (var j = 0; j < CANON.length; j++) {
      var n = CANON[j];
      if (styles[n]) { open += MARKERS[n]; close = MARKERS[n] + close; }
    }
    return lead + open + core + close + tail;
  }

  /**
   * Toggle `mark`'s style on the current selection.
   *  • styles stack — Bold on italic text becomes ***both***;
   *  • each button removes only its own style;
   *  • spaces are kept outside the markers;
   *  • a multi-line selection is handled line by line (the renderer never matches
   *    across a newline).
   */
  function applyMark(field, mark) {
    var styleName = mark === '**' ? 'bold' : (mark === '++' ? 'underline' : 'italic');
    var value = field.value;
    var start = field.selectionStart;
    var end   = field.selectionEnd;

    // Nothing selected: drop in an empty pair and park the cursor in the middle.
    if (start === end) {
      replaceRange(field, start, end, mark + mark);
      field.setSelectionRange(start + mark.length, start + mark.length);
      return;
    }

    // Single-line selection: make the toggle FORGIVING of imprecise selections.
    // A drag across bold text often grabs one stray marker char but not the other
    // (e.g. "word*"), which used to defeat un-bolding and pile on more markers.
    if (value.slice(start, end).indexOf('\n') === -1) {
      // (1) Snap: trim any stray marker characters (* or +) off the selection edges,
      //     so "word*", "*word", "**word*" etc. all become just "word".
      var ts = start, te = end;
      while (ts < te && (value.charAt(ts) === '*' || value.charAt(ts) === '+')) { ts++; }
      while (te > ts && (value.charAt(te - 1) === '*' || value.charAt(te - 1) === '+')) { te--; }
      if (ts < te) { start = ts; end = te; }   // keep the snap only if text remains

      // (2) Expand outward to include whole markers hugging the selection, so the
      //     toggle sees the full token (e.g. the **…** around the word you grabbed).
      var grew = true;
      while (grew) {
        grew = false;
        for (var k = 0; k < PEEL.length; k++) {
          var mm = PEEL[k][1], LL = mm.length;
          if (value.slice(start - LL, start) === mm && value.slice(end, end + LL) === mm) {
            start -= LL; end += LL; grew = true; break;
          }
        }
      }
    }

    var selected = value.slice(start, end);
    var out = selected.split('\n').map(function (line) {
      return line.trim() === '' ? line : toggleOnLine(line, styleName);
    }).join('\n');

    replaceRange(field, start, end, out);
    field.setSelectionRange(start, start + out.length);
  }

  /** Insert a plain character (emoji) at the cursor. */
  function insertText(field, text) {
    var start = field.selectionStart;
    var end = field.selectionEnd;
    replaceRange(field, start, end, text);
    var at = start + text.length;
    field.setSelectionRange(at, at);
  }

  // --- toolbar + emoji clicks ------------------------------------------------
  document.addEventListener('click', function (event) {
    var cmd = event.target.closest('[data-editor-cmd]');
    if (cmd) {
      event.preventDefault();
      var field = targetOf(cmd);
      var mark = MARKERS[cmd.getAttribute('data-editor-cmd')];
      if (field && mark) { applyMark(field, mark); }
      return;
    }

    var emoji = event.target.closest('[data-editor-emoji]');
    if (emoji) {
      event.preventDefault();
      var f = targetOf(emoji);
      if (f) { insertText(f, emoji.getAttribute('data-editor-emoji')); }
      return;
    }

    // Clicking outside an open emoji panel closes it.
    if (!event.target.closest('.emoji-wrap')) {
      Array.prototype.forEach.call(document.querySelectorAll('.emoji-panel.visible'), function (p) {
        p.classList.remove('visible');
      });
    }
  });

  // --- Ctrl/Cmd + B / I / U inside a composer textarea ----------------------
  document.addEventListener('keydown', function (event) {
    if (!(event.ctrlKey || event.metaKey) || event.altKey) { return; }
    var field = event.target;
    if (!field || field.tagName !== 'TEXTAREA' || !field.hasAttribute('data-editor-field')) { return; }
    var key = event.key.toLowerCase();
    var mark = key === 'b' ? MARKERS.bold : key === 'i' ? MARKERS.italic : key === 'u' ? MARKERS.underline : null;
    if (!mark) { return; }
    event.preventDefault();
    applyMark(field, mark);
  });

  // --- emoji search filter --------------------------------------------------
  document.addEventListener('input', function (event) {
    var box = event.target;
    if (!box.hasAttribute || !box.hasAttribute('data-emoji-search')) { return; }
    var panel = box.closest('.emoji-panel');
    if (!panel) { return; }
    var q = box.value.trim().toLowerCase();
    Array.prototype.forEach.call(panel.querySelectorAll('[data-editor-emoji]'), function (btn) {
      var name = (btn.getAttribute('aria-label') || '').toLowerCase();
      btn.hidden = q !== '' && name.indexOf(q) === -1;
    });
    // hide a category heading whose emoji are all filtered out
    Array.prototype.forEach.call(panel.querySelectorAll('.emoji-group'), function (group) {
      var any = group.querySelector('[data-editor-emoji]:not([hidden])');
      group.hidden = !any;
    });
  });

  /** Bold / italic / underline of one pasted element, from its tag or inline style. */
  function styleOf(el) {
    var b = false, i = false, u = false, tag = el.tagName.toLowerCase();
    if (tag === 'b' || tag === 'strong') { b = true; }
    if (tag === 'i' || tag === 'em')     { i = true; }
    if (tag === 'u' || tag === 'ins')    { u = true; }
    var st = (el.getAttribute('style') || '').toLowerCase();
    var fw = st.match(/font-weight\s*:\s*([a-z0-9]+)/);
    if (fw) { var v = fw[1]; if (v === 'bold' || v === 'bolder' || parseInt(v, 10) >= 600) { b = true; } }
    if (/font-style\s*:\s*italic/.test(st)) { i = true; }
    if (/text-decoration[^;]*underline/.test(st)) { u = true; }
    return { b: b, i: i, u: u };
  }

  /** Convert pasted HTML (Word / WordPress / etc.) into the app's plain-text
   *  markers, preserving only bold / italic / underline. The HTML is parsed in a
   *  DETACHED document — never inserted into the page, never executed — so this
   *  adds no XSS surface. Richer formatting (lists, headings, links, colours)
   *  simply falls through as plain text. */
  function htmlToMarkers(html) {
    var doc = new DOMParser().parseFromString(html, 'text/html');
    var SKIP  = /^(script|style|head|title|meta|link)$/;
    var BLOCK = /^(p|div|br|li|tr|h[1-6]|blockquote|section|article|ul|ol|table|pre)$/;
    var tokens = [];
    (function walk(node, cur) {
      for (var n = node.firstChild; n; n = n.nextSibling) {
        if (n.nodeType === 3) {
          var t = n.nodeValue.replace(/\s+/g, ' ');
          if (t) { tokens.push({ text: t, b: cur.b, i: cur.i, u: cur.u }); }
        } else if (n.nodeType === 1) {
          var tag = n.tagName.toLowerCase();
          if (SKIP.test(tag)) { continue; }
          if (tag === 'br') { tokens.push({ br: true }); continue; }
          var s = styleOf(n), isBlock = BLOCK.test(tag);
          if (isBlock) { tokens.push({ br: true }); }
          walk(n, { b: cur.b || s.b, i: cur.i || s.i, u: cur.u || s.u });
          if (isBlock) { tokens.push({ br: true }); }
        }
      }
    })(doc.body, { b: false, i: false, u: false });
    function wrapRun(text, st) {
      var lead = (text.match(/^\s*/) || [''])[0];
      var tail = (text.match(/\s*$/) || [''])[0];
      var core = text.slice(lead.length, text.length - tail.length);
      if (core === '') { return text; }
      var open = '', close = '';
      if (st.u) { open += MARKERS.underline; close = MARKERS.underline + close; }
      if (st.b) { open += MARKERS.bold;      close = MARKERS.bold + close; }
      if (st.i) { open += MARKERS.italic;    close = MARKERS.italic + close; }
      return lead + open + core + close + tail;
    }
    var parts = [], cur = null;
    function flush() { if (cur) { parts.push(wrapRun(cur.text, cur)); cur = null; } }
    tokens.forEach(function (tk) {
      if (tk.br) { flush(); parts.push('\n'); return; }
      if (cur && cur.b === tk.b && cur.i === tk.i && cur.u === tk.u) { cur.text += tk.text; }
      else { flush(); cur = { text: tk.text, b: tk.b, i: tk.i, u: tk.u }; }
    });
    flush();
    return parts.join('').replace(/[ \t]+\n/g, '\n').replace(/\n{3,}/g, '\n\n').replace(/ {2,}/g, ' ').trim();
  }

  /** Does this plain text look like HTML code or a [caption] shortcode (copied from
   *  WordPress's Text tab, a code editor, an email)? Then it is pasted exactly as is. */
  function looksLikeSource(text) {
    return /<\/?(div|p|a|img|figure|figcaption|span|br|h[2-4]|ul|ol|li|blockquote|strong|em|b|i|u)\b[^>]*>/i.test(text) ||
      /\[caption[\s\]]/i.test(text);
  }

  /** Convert pasted HTML that holds images or links (WordPress's Visual tab, a web
   *  page) into the HTML this site accepts: links, https:// images with their alt
   *  text, captions, and centred / right-aligned blocks. Bold, italic and underline
   *  become **, * and ++ as before; other formatting falls away. Parsed in a
   *  DETACHED document — never inserted into the page, never executed. The server
   *  cleans the result again when the post is shown, so nothing here is trusted. */
  function htmlToSource(html) {
    var doc = new DOMParser().parseFromString(html, 'text/html');
    var SKIP  = /^(script|style|head|title|meta|link|noscript|template|iframe|object|embed|svg|math|form|button|input|select|textarea)$/;
    var BLOCK = /^(p|div|li|tr|h[1-6]|blockquote|section|article|ul|ol|table|pre|dl|dt|figure)$/;
    var KEEP  = /^(alignleft|aligncenter|alignright|alignnone|wp-caption|wp-caption-text)$/;
    function esc(v) { return v.replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;').replace(/>/g, '&gt;'); }
    function classes(el) {
      return (el.getAttribute('class') || '').split(/\s+/).filter(function (c) { return KEEP.test(c); });
    }
    function textAlign(el) {
      var m = (el.getAttribute('style') || '').toLowerCase().match(/text-align\s*:\s*(center|right)/);
      return m ? m[1] : (classes(el).indexOf('aligncenter') !== -1 && !/^img$/i.test(el.tagName) ? 'center' : '');
    }
    function wrapStyle(text, st) {
      var lead = (text.match(/^\s*/) || [''])[0], tail = (text.match(/\s*$/) || [''])[0];
      var core = text.slice(lead.length, text.length - tail.length);
      var k = (st.u ? 'u' : '') + (st.b ? 'b' : '') + (st.i ? 'i' : '');
      if (core === '' || k === '' || /[<>]/.test(core)) { return text; }   // never put markers around tags
      return lead + '\uE000' + k + '\uE002' + core + '\uE001' + k + '\uE002' + tail;   // placeholders, see the end
    }
    function marks(k, closing) {
      var m = { u: MARKERS.underline, b: MARKERS.bold, i: MARKERS.italic }, s = '';
      k.split('').forEach(function (c) { s = closing ? m[c] + s : s + m[c]; });
      return s;
    }
    function walk(node, st) {
      var out = '';
      for (var n = node.firstChild; n; n = n.nextSibling) {
        if (n.nodeType === 3) { out += wrapStyle(n.nodeValue.replace(/[\uE000-\uE002]/g, '').replace(/\s+/g, ' ').replace(/</g, '&lt;').replace(/>/g, '&gt;'), st); continue; }
        if (n.nodeType !== 1) { continue; }
        var tag = n.tagName.toLowerCase();
        if (SKIP.test(tag)) { continue; }
        if (tag === 'br') { out += '\n'; continue; }
        if (tag === 'img') {
          var src = n.getAttribute('src') || '';
          if (!/^https:\/\//i.test(src)) { continue; }        // the site shows https:// images only
          var a = '';
          if (classes(n).length) { a += ' class="' + classes(n).join(' ') + '"'; }
          a += ' src="' + esc(src) + '" alt="' + esc(n.getAttribute('alt') || '') + '"';
          ['width', 'height'].forEach(function (k) {
            var v = n.getAttribute(k);
            if (v && /^\d{1,4}$/.test(v)) { a += ' ' + k + '="' + v + '"'; }
          });
          out += '<img' + a + ' />';
          continue;
        }
        var s = styleOf(n), inner;
        var cur = { b: st.b || s.b, i: st.i || s.i, u: st.u || s.u };
        if (tag === 'a') {
          var href = n.getAttribute('href') || '';
          inner = walk(n, cur);
          if (!/^(https?:\/\/|mailto:|\/[^\/\\]|#)/i.test(href)) { out += inner; continue; }
          var at = (n.getAttribute('title') ? ' title="' + esc(n.getAttribute('title')) + '"' : '') + ' href="' + esc(href) + '"';
          if ((n.getAttribute('target') || '').toLowerCase() === '_blank') { at += ' target="_blank" rel="noopener"'; }
          out += '<a' + at + '>' + inner + '</a>';
          continue;
        }
        var cls = classes(n);
        // a captioned image: <figure> on a page, <dl class="wp-caption"> in WordPress's Visual tab
        if (tag === 'figure' || ((tag === 'div' || tag === 'dl') && cls.indexOf('wp-caption') !== -1)) {
          var w = (n.getAttribute('style') || '').match(/(?:^|;|\s)width\s*:\s*(\d{1,4})px/i);
          out += '\n<figure' + (cls.length ? ' class="' + cls.join(' ') + '"' : '') + (w ? ' style="width: ' + w[1] + 'px"' : '') + '>'
            + walk(n, cur).replace(/\s*\n\s*/g, '') + '</figure>\n';
          continue;
        }
        if (tag === 'figcaption' || tag === 'dd' || cls.indexOf('wp-caption-text') !== -1) {
          inner = walk(n, cur).trim();
          if (inner !== '') { out += '<figcaption>' + inner + '</figcaption>'; }
          continue;
        }
        inner = walk(n, cur);
        var align = BLOCK.test(tag) ? textAlign(n) : '';
        if (align) { out += '\n<div style="text-align: ' + align + ';">' + inner.trim() + '</div>\n'; continue; }
        out += BLOCK.test(tag) ? '\n' + inner + '\n' : inner;
      }
      return out;
    }
    return walk(doc.body, { b: false, i: false, u: false })
      // one run split over two elements (<i>Good mor</i><i>ning</i>) stays one run: *Good morning*
      .replace(/\uE001([ubi]+)\uE002\uE000\1\uE002/g, '')
      .replace(/\uE000([ubi]+)\uE002/g, function (m, k) { return marks(k, false); })
      .replace(/\uE001([ubi]+)\uE002/g, function (m, k) { return marks(k, true); })
      .replace(/[ \t]+\n/g, '\n').replace(/\n[ \t]+/g, '\n').replace(/\n{3,}/g, '\n\n').replace(/ {2,}/g, ' ').trim();
  }

  // --- rich paste from Word / WordPress ---------------------------------------
  //  - HTML code itself (WordPress's Text tab, a code editor): pasted exactly as is;
  //  - a copied page or WordPress's Visual tab with images or links: turned into
  //    the HTML this site accepts (htmlToSource);
  //  - anything else: bold / italic / underline kept as markers, the rest plain text.
  document.addEventListener('paste', function (event) {
    var field = event.target;
    if (!field || field.tagName !== 'TEXTAREA' || !field.hasAttribute('data-editor-field')) { return; }
    var cd = event.clipboardData || window.clipboardData;
    if (!cd) { return; }
    var plain = cd.getData('text/plain');
    if (plain && looksLikeSource(plain)) { return; }   // the browser pastes the code as plain text
    var html = cd.getData('text/html');
    if (!html) { return; }                         // plain-text paste — let the browser handle it
    var markers = /<(img|a)\b/i.test(html) ? htmlToSource(html) : '';
    if (markers.indexOf('<') === -1) { markers = htmlToMarkers(html); }   // no link or image survived: plain rules
    if (markers === '') { return; }
    event.preventDefault();
    var start = field.selectionStart, end = field.selectionEnd;
    replaceRange(field, start, end, markers);
    field.setSelectionRange(start + markers.length, start + markers.length);
  });

})();
