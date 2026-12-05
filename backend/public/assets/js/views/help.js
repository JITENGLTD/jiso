/**
 * Help centre: a searchable list of user guide articles.
 */

import { api, ApiError } from '../api.js';
import { hasFeature } from '../store.js';
import {
  clear,
  debounce,
  el,
  emptyState,
  icon,
  mount,
  openSheet,
  pendingState,
  toast,
} from '../ui.js';

/**
 * The articles of the help centre are written in Markdown. This turns them
 * into real elements - headings, lists, paragraphs, bold text and code -
 * so an article reads like a guide and not like a source file.
 *
 * Everything is turned into text nodes and elements, never into an HTML
 * string, so an article can never inject markup into the page.
 */
function inlineMarkdown(text) {
  const out = [];
  const source = String(text || '');
  const pattern = /(\*\*[^*]+\*\*|`[^`]+`)/g;
  let last = 0;
  let match = pattern.exec(source);

  while (match !== null) {
    if (match.index > last) out.push(source.slice(last, match.index));
    const token = match[0];
    if (token.slice(0, 2) === '**') {
      out.push(el('strong', { text: token.slice(2, -2) }));
    } else {
      out.push(el('code', { text: token.slice(1, -1) }));
    }
    last = match.index + token.length;
    match = pattern.exec(source);
  }

  if (last < source.length) out.push(source.slice(last));
  return out;
}

function renderMarkdown(text) {
  const root = el('div', { className: 'prose__body' });
  const source = String(text || '');
  let list = null;
  let listType = '';

  const closeList = () => {
    list = null;
    listType = '';
  };

  source.split('\n').forEach((line) => {
    const heading = /^(#{1,3})\s+(.*)$/.exec(line);
    const bullet = /^[-•]\s+(.*)$/.exec(line);
    const numbered = /^\d+[.)]\s+(.*)$/.exec(line);

    if (bullet || numbered) {
      const type = bullet ? 'ul' : 'ol';
      if (listType !== type) {
        closeList();
        list = el(type, { className: 'prose__list' });
        root.appendChild(list);
        listType = type;
      }
      list.appendChild(el('li', {}, inlineMarkdown(bullet ? bullet[1] : numbered[1])));
      return;
    }

    closeList();

    if (heading) {
      const level = heading[1].length;
      root.appendChild(el('h' + level, { className: 'prose__h' }, inlineMarkdown(heading[2])));
      return;
    }

    if (!line.trim()) return;
    root.appendChild(el('p', { className: 'prose__p' }, inlineMarkdown(line)));
  });

  return root;
}

export function render(ctx) {  const root = el('div', { className: 'view__inner stack' });

  const header = el('div', { className: 'row row--between' });
  header.appendChild(el('h1', { className: 'grow', text: 'Help centre' }));
  root.appendChild(header);

  if (!hasFeature('help.enabled')) {
    root.appendChild(emptyState({
      icon: 'help',
      title: 'The help centre is switched off',
      text: 'The user guide is not available on your account.',
    }));
    ctx.setHeader({ title: 'Help', hidden: true });
    return root;
  }

  const search = el('div', { className: 'searchbar' });
  search.appendChild(el('span', { className: 'searchbar__icon' }, icon('search', { size: 16 })));
  const input = el('input', {
    className: 'input input--search',
    attrs: { type: 'search', placeholder: 'Search the user guide', 'aria-label': 'Search the user guide' },
  });
  search.appendChild(input);
  root.appendChild(search);

  const body = el('div', { className: 'card' });
  root.appendChild(body);

  let query = '';

  input.addEventListener('input', debounce(() => {
    query = input.value.trim();
    load();
  }, 350));

  async function openArticle(article) {
    const content = el('div', {}, el('p', { className: 'small muted', text: 'Loading…' }));
    const done = openSheet({ title: article.title || 'Article', body: content });
    try {
      const key = article.key || article.slug || article.id;
      const { data } = await api.get('/pages/' + encodeURIComponent(key));
      const page = data && data.page ? data.page : data;
      const sheet = el('div', { className: 'prose' }, [
        el('h3', { className: 'prose__title', text: page.title || article.title || 'Article' }),
        renderMarkdown(page.body || page.content || 'This article has no content yet.'),
      ]);
      mount(content, sheet);
    } catch (error) {
      mount(content, el('p', {
        className: 'small muted',
        text: error instanceof ApiError && error.notAvailable
          ? 'This article is not available yet.'
          : ((error && error.message) || 'The article could not be loaded.'),
      }));
    }
    await done;
  }

  async function load() {
    clear(body);
    body.appendChild(el('p', { className: 'muted small', text: 'Loading articles…' }));
    try {
      const { data } = await api.get('/help/articles', { query: { q: query || undefined } });
      const items = (data && (data.items || data)) || [];
      clear(body);
      if (!items.length) {
        body.appendChild(emptyState({
          icon: 'search',
          title: query ? 'Nothing matches "' + query + '"' : 'No articles yet',
          text: query ? 'Try a different word.' : 'The user guide is being written.',
        }));
        return;
      }
      const list = el('div', { className: 'list' });
      items.forEach((article) => {
        const row = el('button', {
          className: 'list__item list__item--button',
          attrs: { type: 'button' },
          onClick: () => openArticle(article),
        });
        row.appendChild(el('span', { className: 'sidebar__icon' }, icon('file', { size: 18 })));
        const text = el('div', { className: 'grow' });
        text.appendChild(el('div', { className: 'small strong', text: article.title || article.key }));
        if (article.summary) text.appendChild(el('div', { className: 'tiny muted', text: article.summary }));
        row.appendChild(text);
        row.appendChild(icon('right', { size: 16 }));
        list.appendChild(row);
      });
      body.appendChild(list);
    } catch (error) {
      clear(body);
      if (error instanceof ApiError && error.notAvailable) {
        body.appendChild(pendingState({
          title: 'The help centre is not available yet',
          text: 'The user guide has not been released on this server.',
        }));
        return;
      }
      body.appendChild(emptyState({
        icon: 'warning',
        title: 'Could not load the articles',
        text: (error && error.message) || 'Please try again.',
        actionLabel: 'Try again',
        onAction: load,
      }));
    }
  }

  ctx.setHeader({ title: 'Help', hidden: true });
  load();
  return root;
}
