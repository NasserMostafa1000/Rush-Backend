/* Rush AI agent — turns the agent's reply marks into safe HTML (text is escaped first). */
(function (RA) {
  'use strict';
  const esc = (s) => String(s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);

  function inline(text) {
    const codes = [];
    let html = esc(text).replace(/`([^`\n]+)`/g, (_, v) => {
      codes.push('<button type="button" class="ra-chip" data-copy="' + v + '" title="Copy">' + v + '</button>');
      return '\u0000' + (codes.length - 1) + '\u0000';
    });
    html = html
      .replace(/==(\S(?:.*?\S)?)==/g, '<mark class="ra-figure">$1</mark>')
      .replace(/\*\*(\S(?:.*?\S)?)\*\*/g, '<strong>$1</strong>')
      .replace(/(^|[^\w*])\*(\S(?:[^*]*?\S)?)\*(?!\w)/g, '$1<em>$2</em>')
      .replace(/(^|[\s(])_(\S(?:[^_]*?\S)?)_(?=[\s.,!?؟،)]|$)/g, '$1<em>$2</em>')
      .replace(/\[([^\]]+)\]\((https?:\/\/[^\s)]+)\)/g, '<a href="$2" target="_blank" rel="noopener noreferrer">$1</a>')
      .replace(/&lt;(https?:\/\/[^\s&]+)&gt;/g, '<a href="$1" target="_blank" rel="noopener noreferrer">$1</a>')
      .replace(/(^|[\s(])(https?:\/\/[^\s<]+[^\s<.,!?)])/g, '$1<a href="$2" target="_blank" rel="noopener noreferrer">$2</a>');
    return html.replace(/\u0000(\d+)\u0000/g, (_, i) => codes[Number(i)]);
  }

  const cells = (line) => line.trim().replace(/^\||\|$/g, '').split('|').map((c) => c.trim());

  function render(reply) {
    const html = [];
    let list = null;
    const close = () => { if (list) { html.push('</' + list + '>'); list = null; } };
    const parts = String(reply || '').split(/```[\w-]*\n?/);
    parts.forEach((part, i) => {
      if (i % 2 === 1) {
        close();
        html.push('<div class="ra-code"><button type="button" class="ra-code-copy" data-copy="' + esc(part.trim()) + '">' +
          RA.t('copy') + '</button><pre dir="ltr"><code>' + esc(part.replace(/\n$/, '')) + '</code></pre></div>');
        return;
      }
      const lines = part.split('\n');
      for (let n = 0; n < lines.length; n++) {
        const line = lines[n];
        let m;
        if (/^\s*\|.*\|\s*$/.test(line) && /^\s*\|?\s*:?-{2,}/.test(lines[n + 1] || '')) {
          close();
          const head = cells(line);
          n += 2;
          const rows = [];
          while (n < lines.length && /^\s*\|.*\|\s*$/.test(lines[n])) rows.push(cells(lines[n++]));
          n--;
          html.push('<div class="ra-table"><table><thead><tr>' + head.map((c) => '<th>' + inline(c) + '</th>').join('') +
            '</tr></thead><tbody>' + rows.map((r) => '<tr>' + r.map((c) => '<td>' + inline(c) + '</td>').join('') + '</tr>').join('') +
            '</tbody></table></div>');
        } else if ((m = line.match(/^(#{1,4})\s+(.+)/))) { close(); html.push('<h4 dir="auto">' + inline(m[2]) + '</h4>'); }
        else if ((m = line.match(/^\s*(?:[-*•]|(\d+)[.)])\s+(.+)/))) {
          const kind = m[1] ? 'ol' : 'ul';
          if (list !== kind) { close(); html.push('<' + kind + ' dir="auto">'); list = kind; }
          html.push('<li>' + inline(m[2]) + '</li>');
        } else if ((m = line.match(/^\s*>\s?(.*)/))) { close(); html.push('<blockquote dir="auto">' + inline(m[1]) + '</blockquote>'); }
        else if (/^\s*([-*_])\1{2,}\s*$/.test(line)) { close(); html.push('<hr>'); }
        else if (line.trim()) { close(); html.push('<p dir="auto">' + inline(line) + '</p>'); }
        else close();
      }
    });
    close();
    return html.join('');
  }

  RA.esc = esc;
  RA.renderMarkdown = render;
})(window.RushAgent = window.RushAgent || {});
