/**
 * WhatsApp-style text formatting for the chat.
 *
 * The markers travel with the message body, the way they do in WhatsApp:
 *
 *   *bold*        _italic_       ~strikethrough~      `code`
 *   # heading     - bullet        1. numbered list
 *   https://example.com          (a bare link becomes a link)
 *
 * The body is always turned into real DOM nodes, never into an HTML string,
 * so a message can never inject markup into the page.
 */

/* The inline markers. A URL is matched as well, so it can be turned into a
   link without the writer doing anything. */
const INLINE_SOURCE = '(\\*[^*\\n]+\\*|_[^_\\n]+_|~[^~\\n]+~|`[^`\\n]+`|https?:\\/\\/[^\\s<]+|www\\.[^\\s<]+)';

/* The punctuation that usually belongs to the sentence and not to the URL. */
const TRAILING_PUNCTUATION = /[.,;:!?)\]}]+$/;

/**
 * The toolbar buttons. "prefix" marks a block (a line prefix), "marker"
 * wraps the selected text.
 */
export const FORMAT_ACTIONS = [
  { id: 'bold', label: 'Bold', marker: '*', glyph: 'B', style: { 'font-weight': '800' } },
  { id: 'italic', label: 'Italic', marker: '_', glyph: 'I', style: { 'font-style': 'italic', 'font-family': 'Georgia, serif' } },
  { id: 'heading', label: 'Heading', prefix: '# ', glyph: 'H', style: { 'font-weight': '800', 'font-size': '1.1em' } },
  { id: 'strike', label: 'Strikethrough', marker: '~', glyph: 'S', style: { 'text-decoration': 'line-through' } },
  { id: 'bullet', label: 'Bulleted list', prefix: '- ', glyph: '•', style: {} },
  { id: 'numbered', label: 'Numbered list', prefix: '1. ', glyph: '1.', style: {} },
  { id: 'link', label: 'Link', glyph: '🔗', style: {} },
];

/**
 * Turn one line of text into DOM nodes: bold, italic, strikethrough, code
 * and links. Everything else stays plain text.
 */
function inlineNodes(text, parent) {
  const source = String(text === null || text === undefined ? '' : text);
  if (!source) return parent;

  const pattern = new RegExp(INLINE_SOURCE, 'g');
  let last = 0;
  let match = pattern.exec(source);

  while (match !== null) {
    if (match.index > last) {
      parent.appendChild(document.createTextNode(source.slice(last, match.index)));
    }
    last = match.index + match[0].length;

    const token = match[0];
    const first = token.charAt(0);
    const lastChar = token.charAt(token.length - 1);

    if (first === '*' && lastChar === '*' && token.length > 2) {
      appendTag(parent, 'strong', token.slice(1, -1));
    } else if (first === '_' && lastChar === '_' && token.length > 2) {
      appendTag(parent, 'em', token.slice(1, -1));
    } else if (first === '~' && lastChar === '~' && token.length > 2) {
      appendTag(parent, 's', token.slice(1, -1));
    } else if (first === '`' && lastChar === '`' && token.length > 2) {
      appendTag(parent, 'code', token.slice(1, -1));
    } else {
      // A link. The punctuation at the end belongs to the sentence.
      let url = token;
      let tail = '';
      const punctuation = TRAILING_PUNCTUATION.exec(url);
      if (punctuation) {
        tail = punctuation[0];
        url = url.slice(0, url.length - tail.length);
      }
      const href = url.indexOf('http') === 0 ? url : 'https://' + url;
      const link = document.createElement('a');
      link.href = href;
      link.textContent = url;
      link.target = '_blank';
      link.rel = 'noopener noreferrer';
      parent.appendChild(link);
      if (tail) parent.appendChild(document.createTextNode(tail));
    }

    match = pattern.exec(source);
  }

  if (last < source.length) {
    parent.appendChild(document.createTextNode(source.slice(last)));
  }
  return parent;
}

function appendTag(parent, tag, text) {
  const node = document.createElement(tag);
  node.textContent = text;
  parent.appendChild(node);
  return node;
}

/**
 * Render a message body with its formatting.
 *
 * @param {string} text
 * @param {{className?: string}} [options]
 * @returns {HTMLElement}
 */
export function renderFormatted(text, options = {}) {
  const root = document.createElement('div');
  root.className = options.className || 'formatted';

  const source = String(text === null || text === undefined ? '' : text);
  if (!source) return root;

  const lines = source.split('\n');
  let list = null;
  let listType = '';

  const closeList = () => {
    list = null;
    listType = '';
  };

  lines.forEach((line) => {
    const heading = /^#{1,3}\s+(.*)$/.exec(line);
    const bullet = /^[-•]\s+(.*)$/.exec(line);
    const numbered = /^\d+[.)]\s+(.*)$/.exec(line);

    if (bullet || numbered) {
      const type = bullet ? 'ul' : 'ol';
      if (listType !== type) {
        closeList();
        list = document.createElement(type);
        list.className = 'formatted__list';
        root.appendChild(list);
        listType = type;
      }
      const item = document.createElement('li');
      inlineNodes(bullet ? bullet[1] : numbered[1], item);
      list.appendChild(item);
      return;
    }

    closeList();

    if (heading) {
      const node = document.createElement('p');
      node.className = 'formatted__heading';
      inlineNodes(heading[1], node);
      root.appendChild(node);
      return;
    }

    if (!line.trim()) {
      root.appendChild(document.createElement('br'));
      return;
    }

    const node = document.createElement('p');
    node.className = 'formatted__line';
    inlineNodes(line, node);
    root.appendChild(node);
  });

  return root;
}

/**
 * The plain text of a formatted body: the markers are gone.
 *
 * @param {string} text
 * @returns {string}
 */
export function stripFormatting(text) {
  return String(text === null || text === undefined ? '' : text)
    .replace(/^#{1,3}\s+/gm, '')
    .replace(/^[-•]\s+/gm, '')
    .replace(/^\d+[.)]\s+/gm, '')
    .replace(/\*([^*\n]+)\*/g, '$1')
    .replace(/_([^_\n]+)_/g, '$1')
    .replace(/~([^~\n]+)~/g, '$1')
    .replace(/`([^`\n]+)`/g, '$1');
}

/**
 * Apply one toolbar action to the text of a textarea.
 *
 * The selection is kept: wrapping a selection keeps it selected, a block
 * action works on the lines the cursor is in.
 *
 * @param {HTMLTextAreaElement} textarea
 * @param {object} action one of FORMAT_ACTIONS
 */
export function applyFormatToTextarea(textarea, action) {
  if (!textarea || !action) return;

  const value = textarea.value || '';
  const start = typeof textarea.selectionStart === 'number' ? textarea.selectionStart : value.length;
  const end = typeof textarea.selectionEnd === 'number' ? textarea.selectionEnd : start;
  const selected = value.slice(start, end);
  let caret = start;

  if (action.prefix) {
    // A block action: it works on the whole line (or lines) the selection
    // touches. Tapping it twice removes the prefix again.
    const lineStart = value.lastIndexOf('\n', start - 1) + 1;
    const lineEndRaw = value.indexOf('\n', end);
    const lineEnd = lineEndRaw === -1 ? value.length : lineEndRaw;
    const block = value.slice(lineStart, lineEnd);
    const lines = block.split('\n');
    const meaningful = lines.filter((line) => line.trim());
    const allPrefixed = meaningful.length > 0
      && meaningful.every((line) => line.startsWith(action.prefix));
    const next = lines
      .map((line) => {
        if (!line.trim()) return line;
        if (allPrefixed) return line.slice(action.prefix.length);
        return action.prefix + line;
      })
      .join('\n');
    textarea.value = value.slice(0, lineStart) + next + value.slice(lineEnd);
    caret = lineStart + next.length;
  } else if (action.id === 'link') {
    // A link is just the address. The placeholder is selected so it can be
    // overwritten by pasting the real address.
    const placeholder = 'https://';
    const insert = selected ? selected + ' ' + placeholder : placeholder;
    textarea.value = value.slice(0, start) + insert + value.slice(end);
    caret = start + insert.length - placeholder.length;
  } else {
    const marker = action.marker || '';
    const wrap = selected ? marker + selected + marker : marker + marker;
    textarea.value = value.slice(0, start) + wrap + value.slice(end);
    caret = selected ? start + wrap.length : start + marker.length;
  }

  textarea.dispatchEvent(new Event('input', { bubbles: true }));
  textarea.focus();
  if (action.id === 'link' && !selected) {
    textarea.setSelectionRange(caret, caret + 'https://'.length);
  } else {
    textarea.setSelectionRange(caret, caret);
  }
}
