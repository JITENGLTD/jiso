/**
 * Feed: posts from the people and groups you follow.
 */

import { api, ApiError } from '../api.js';
import { resolveMediaUrl } from '../media.js';
import { currentUser, hasFeature, serverSetting } from '../store.js';
import {
  avatar,
  clear,
  coinAmount,
  confirmDialog,
  debounce,
  el,
  emptyState,
  formatRelative,
  icon,
  mount,
  openFormSheet,
  openSheet,
  openUserProfile,
  pendingState,
  shieldButton,
  toast,
  verificationBadge,
} from '../ui.js';

const REACTIONS = [
  { emoji: '👍', label: 'like' },
  { emoji: '❤️', label: 'love' },
  { emoji: '😂', label: 'haha' },
  { emoji: '😮', label: 'wow' },
  { emoji: '😢', label: 'sad' },
  { emoji: '😠', label: 'angry' },
];

export function render(ctx) {
  const root = el('div', { className: 'view__inner' });
  const posts = [];
  let cursor = null;
  let query = '';

  // On a big screen the feed is a reading column with a second column
  // beside it. On a small screen the second column is not shown at all.
  const desk = el('div', { className: 'desk' });
  const main = el('div', { className: 'desk__main stack' });
  const rail = el('div', { className: 'desk__rail' });
  desk.appendChild(main);
  desk.appendChild(rail);
  root.appendChild(desk);

  const header = el('div', { className: 'row row--between' });
  header.appendChild(el('h1', { className: 'grow', text: 'Feed' }));
  if (hasFeature('feed.posts')) {
    header.appendChild(el('button', {
      className: 'btn btn--primary',
      attrs: { type: 'button' },
      onClick: openComposer,
    }, [icon('plus', { size: 18 }), el('span', { text: 'New post' })]));
  }
  main.appendChild(header);

  const search = el('div', { className: 'searchbar' });
  search.appendChild(el('span', { className: 'searchbar__icon' }, icon('search', { size: 16 })));
  const searchInput = el('input', {
    className: 'input input--search',
    attrs: { type: 'search', placeholder: 'Search the feed', 'aria-label': 'Search the feed' },
  });
  searchInput.addEventListener('input', debounce(() => {
    query = searchInput.value.trim();
    load();
  }, 400));
  search.appendChild(searchInput);
  main.appendChild(search);

  main.appendChild(el('p', { className: 'small muted row' }, [
    el('span', { text: 'Feed posts are not end-to-end encrypted. ' }),
    shieldButton('feed', { size: 'sm' }),
  ]));

  const list = el('div', { className: 'stack' });
  main.appendChild(list);

  const moreButton = el('button', {
    className: 'btn btn--ghost btn--block',
    attrs: { type: 'button' },
    text: 'Load more',
    onClick: () => load({ append: true }),
  });
  main.appendChild(moreButton);

  /* ------------------------------------------------------------------ */
  /* The second column of a big screen                                    */
  /* ------------------------------------------------------------------ */

  /**
   * The rail carries what is next to the feed: who you are, the groups
   * you are in and the friends you can write to.
   */
  async function paintRail() {
    clear(rail);

    const me = currentUser() || {};
    const you = el('div', { className: 'rail-card' });
    const youRow = el('div', { className: 'rail-card__row' });
    youRow.appendChild(avatar({ name: me.name || me.username || 'You', avatar_url: me.avatar_url }, { size: 'sm' }));
    const youInfo = el('div', { className: 'grow' });
    youInfo.appendChild(el('div', { className: 'rail-card__name', text: me.name || me.username || 'You' }));
    if (me.username) youInfo.appendChild(el('div', { className: 'rail-card__sub', text: '@' + me.username }));
    youRow.appendChild(youInfo);
    you.appendChild(youRow);
    rail.appendChild(you);

    // The groups of the reader.
    try {
      const { data } = await api.get('/groups');
      const groups = (data && data.items) || [];
      if (groups.length) {
        const card = el('div', { className: 'rail-card' });
        card.appendChild(el('h3', { className: 'rail-card__title' }, [
          icon('groups', { size: 14 }),
          el('span', { text: 'Your groups' }),
        ]));
        const listNode = el('div', { className: 'rail-card__list' });
        groups.slice(0, 5).forEach((group) => {
          const row = el('button', {
            className: 'rail-card__row',
            attrs: { type: 'button' },
            onClick: () => {
              window.history.pushState({}, '', '/groups');
              window.dispatchEvent(new PopStateEvent('popstate'));
            },
          });
          row.appendChild(avatar({ name: group.title || group.name || 'Group', avatar_url: group.avatar_url }, { size: 'sm' }));
          const info = el('div', { className: 'grow' });
          info.appendChild(el('div', { className: 'rail-card__name', text: group.title || group.name || 'Group' }));
          info.appendChild(el('div', { className: 'rail-card__sub', text: (group.member_count || 0) + ' members' }));
          row.appendChild(info);
          listNode.appendChild(row);
        });
        card.appendChild(listNode);
        rail.appendChild(card);
      }
    } catch (_) {
      // The rail is a help, not a must: a failure here stays quiet.
    }

    // The friends of the reader, with a button that opens the chat.
    try {
      const { data } = await api.get('/friends', { query: { limit: 5 } });
      const friends = (data && data.items) || [];
      if (friends.length) {
        const card = el('div', { className: 'rail-card' });
        card.appendChild(el('h3', { className: 'rail-card__title' }, [
          icon('people', { size: 14 }),
          el('span', { text: 'Your friends' }),
        ]));
        const listNode = el('div', { className: 'rail-card__list' });
        friends.forEach((friend) => {
          const row = el('div', { className: 'rail-card__row' });
          row.appendChild(avatar({ name: friend.name || friend.username || 'Friend', avatar_url: friend.avatar_url }, { size: 'sm' }));
          const info = el('div', { className: 'grow' });
          info.appendChild(el('div', { className: 'rail-card__name', text: friend.name || friend.username || 'Friend' }));
          row.appendChild(info);
          const write = el('button', {
            className: 'iconbtn',
            attrs: { type: 'button', 'aria-label': 'Message ' + (friend.name || friend.username || 'the friend'), title: 'Message' },
            onClick: () => openConversation(friend.id),
          });
          write.appendChild(icon('chat', { size: 16 }));
          row.appendChild(write);
          listNode.appendChild(row);
        });
        card.appendChild(listNode);
        rail.appendChild(card);
      }
    } catch (_) {
      // The rail is a help, not a must: a failure here stays quiet.
    }
  }

  /** Open the conversation with a person. */
  async function openConversation(userId) {
    try {
      const { data } = await api.post('/conversations', { user_id: Number(userId) });
      const conversation = (data && data.conversation && typeof data.conversation === 'object')
        ? data.conversation
        : data;
      const conversationId = Number(conversation && conversation.id);
      if (!conversationId) throw new Error('The conversation could not be opened.');
      window.history.pushState({}, '', '/chats/' + conversationId);
      window.dispatchEvent(new PopStateEvent('popstate'));
    } catch (error) {
      toast(notReady(error, 'The conversation could not be opened.'), { type: 'error' });
    }
  }

  function paint() {
    clear(list);
    if (!posts.length) {
      list.appendChild(emptyState({
        icon: 'feed',
        title: query ? 'Nothing matches your search' : 'Your feed is quiet',
        text: query
          ? 'No posts match "' + query + '". Try another word.'
          : 'Posts from people and groups you follow will show up here.',
        actionLabel: hasFeature('feed.posts') && !query ? 'Write the first post' : null,
        onAction: openComposer,
      }));
      return;
    }
    posts.forEach((post, index) => {
      list.appendChild(postNode(post));
      if ((index + 1) % 4 === 0) {
        const ad = adNode();
        if (ad) list.appendChild(ad);
      }
    });
  }

  function adNode() {
    if (!serverSetting('ads.enabled', false)) return null;
    const provider = String(serverSetting('ads.provider', 'manual')).toLowerCase();
    const card = el('aside', { className: 'card feed-ad', attrs: { 'aria-label': 'Advertisement' } });
    card.appendChild(el('div', { className: 'tiny muted', text: 'Advertisement' }));
    if (provider === 'adsense' && serverSetting('ads.client_id', '') && serverSetting('ads.slot_feed', '')) {
      const slot = el('ins', {
        className: 'adsbygoogle',
        attrs: {
          style: 'display:block',
          'data-ad-client': String(serverSetting('ads.client_id', '')),
          'data-ad-slot': String(serverSetting('ads.slot_feed', '')),
          'data-ad-format': 'auto',
          'data-full-width-responsive': 'true',
        },
      });
      card.appendChild(slot);
      if (!document.querySelector('script[data-jiso-adsense]')) {
        const script = el('script', { attrs: { async: '', crossorigin: 'anonymous', 'data-jiso-adsense': '1', src: 'https://pagead2.googlesyndication.com/pagead/js/adsbygoogle.js?client=' + encodeURIComponent(String(serverSetting('ads.client_id', ''))) } });
        document.head.appendChild(script);
      }
      try { (window.adsbygoogle = window.adsbygoogle || []).push({}); } catch (_) { /* provider may load after render */ }
      return card;
    }
    const manual = String(serverSetting('ads.manual_html', '') || '').trim();
    if (manual) {
      // Manual copy is rendered as text by default; this avoids turning an
      // admin setting into an XSS sink while still supporting plain ads.
      card.appendChild(el('div', { className: 'small', text: manual }));
      return card;
    }
    return null;
  }

  function postNode(post) {
    const author = post.author || post.user || {};
    const node = el('article', { className: 'post' });

    const head = el('div', { className: 'post__author' });
    head.appendChild(avatar({ name: author.name || author.username || '?', avatar_url: author.avatar_url }, { size: 'sm' }));
    const names = el('div', { className: 'grow' });
    const authorId = author.id || author.author_id;
    const nameBtn = el('button', {
      className: 'strong btn-reset link-btn',
      attrs: { type: 'button' },
      text: author.name || author.username || 'Unknown',
      onClick: () => { if (authorId) openUserProfile(authorId); },
    });
    names.appendChild(nameBtn);
    const authorBadge = verificationBadge(author.badge_colour);
    if (authorBadge) names.appendChild(authorBadge);
    const meta = el('div', { className: 'tiny muted' });
    meta.appendChild(el('span', { text: formatRelative(post.created_at) }));
    if (post.visibility) {
      meta.appendChild(el('span', { text: ' · ' + post.visibility }));
    }
    // The notice of the edit: the post was corrected after it was published.
    if (post.edited) {
      meta.appendChild(el('span', { className: 'post__edited', text: ' · Edited' }));
    }
    names.appendChild(meta);
    head.appendChild(names);
    node.appendChild(head);

    // Only a paid post that was not unlocked yet shows the lock. A free
    // post is never locked, whatever the price block of the server says.
    const premium = post.premium && typeof post.premium === 'object' ? post.premium : null;
    const price = Number(post.price_units || (premium && premium.price_units) || 0);
    const locked = post.is_paid === true
      || (post.locked === true && price > 0)
      || (premium && premium.locked === true && price > 0);

    // A post that was shared from another post carries a card that links
    // back to the source.
    if (post.shared_post) {
      node.appendChild(sharedPostCard(post.shared_post));
    }

    if (locked) {
      // The content of a locked post is not shown at all.
      node.appendChild(el('div', { className: 'premium' }, el('div', { className: 'premium__preview' }, [
        el('div', { className: 'premium__lock' }, icon('lock', { size: 20 })),
        el('div', { className: 'strong', text: 'Locked post' }),
        el('div', { className: 'premium__price' }, [
          el('span', { className: 'coin__icon', text: 'C' }),
          el('span', { text: coinAmount(price).value + ' coins' }),
        ]),
        el('button', {
          className: 'btn btn--primary btn--sm',
          attrs: { type: 'button' },
          text: 'Unlock',
          onClick: () => unlock(post),
        }),
      ])));
      node.appendChild(statsNode(post));
      node.appendChild(actionNode(post));
      return node;
    }

    const body = post.body || post.plaintext || post.text || post.content || '';
    if (body) node.appendChild(el('div', { className: 'post__body', text: body }));

    // Who shared this content first. The wireframe shows the attribution
    // under the post: "Photo shared by @original_photographer".
    const origin = post.origin;
    if (origin && typeof origin === 'object') {
      const first = origin.first_sender || {};
      const attribution = el('div', { className: 'post__origin' });
      attribution.appendChild(el('span', { className: 'chip chip--sm', text: '@' + (first.username || 'unknown') }));
      attribution.appendChild(el('span', {
        className: 'tiny muted',
        text: origin.is_disputed
          ? 'This content is disputed.'
          : 'Shared here first on ' + formatRelative(origin.first_shared_at),
      }));
      const originId = Number(origin.id || 0);
      if (originId) {
        attribution.appendChild(el('button', {
          className: 'btn btn--sm btn--quiet',
          attrs: { type: 'button' },
          text: 'View original',
          onClick: async () => {
            try {
              const { data } = await api.get('/origin/' + originId);
              const record = (data && data.origin) ? data.origin : (data || {});
              const body = el('div', { className: 'stack small' });
              body.appendChild(el('p', { text: 'First shared by @' + ((record.first_sender && record.first_sender.username) || 'unknown') }));
              body.appendChild(el('p', { className: 'muted', text: 'Status: ' + (record.status || 'unknown') + ' - ' + Number(record.links_count || 0) + ' shares.' }));
              await openSheet({ title: 'Original', body });
            } catch (error) {
              toast((error && error.message) || 'The original could not be loaded.', { type: 'error' });
            }
          },
        }));
      }
      node.appendChild(attribution);
    }

    const media = post.media || (Array.isArray(post.media_ids) ? post.media_ids : []);
    if (media && (Array.isArray(media) ? media.length : true)) {
      const box = el('div', { className: 'post__media' });
      const list = Array.isArray(media) ? media : [media];
      list.forEach((item) => {
        const media = typeof item === 'string' ? { url: item } : (item || {});
        const id = media.id || media.media_id;
        const mime = String(media.mime_type || media.mime || '').toLowerCase();
        const kind = String(media.kind || (mime.startsWith('video/') ? 'video' : mime.startsWith('audio/') ? 'audio' : 'image')).toLowerCase();
        const target = el('div', { className: 'post__media-item' });
        const render = (url) => {
          if (kind === 'video') target.appendChild(el('video', { attrs: { controls: 'controls', playsinline: 'playsinline', preload: 'metadata', src: url } }));
          else if (kind === 'audio') target.appendChild(el('audio', { attrs: { controls: 'controls', preload: 'none', src: url } }));
          else target.appendChild(el('img', { attrs: { src: url, alt: '', loading: 'lazy', decoding: 'async' } }));
        };
        const url = media.url || media.thumb_url || media.path;
        if (url && !id) render(url);
        else if (id) resolveMediaUrl(id).then(render).catch(() => target.appendChild(el('span', { className: 'small muted', text: 'Attachment unavailable' })));
        box.appendChild(target);
      });
      if (box.childNodes.length) node.appendChild(box);
    }

    node.appendChild(statsNode(post));
    node.appendChild(actionNode(post));
    return node;
  }

  /** The counters of a post. */
  function statsNode(post) {
    const stats = el('div', { className: 'post__stats' });
    const counts = post.counts || {};
    stats.appendChild(el('span', { className: 'row' }, [
      icon('eye', { size: 14 }),
      el('span', { text: String(counts.views || 0) }),
    ]));
    if (post.price_units > 0 || (post.premium && post.premium.price_units > 0)) {
      const premium = post.premium && typeof post.premium === 'object' ? post.premium : null;
      const paid = Number(post.price_units || (premium && premium.price_units) || 0);
      const locked = post.locked === true || post.is_paid === true;
      const parts = [icon('coin', { size: 14 }), el('span', { text: 'Paid post' })];
      // The price is only repeated here for the people who already see the
      // post: a locked post carries it in its own block.
      if (!locked) {
        parts.push(el('span', { text: coinAmount(paid).value + ' coins' }));
      }
      stats.appendChild(el('span', { className: 'row post__stats--paid' }, parts));
    }
    return stats;
  }

  /**
   * One button of the action row: an icon and, when there is one, the
   * number behind it. The text of the button is only for the screen reader.
   */
  function actionButton(iconName, label, count, onClick) {
    const button = el('button', {
      className: 'post__action',
      attrs: { type: 'button', 'aria-label': label, title: label },
      onClick,
    });
    button.appendChild(icon(iconName, { size: 18 }));
    if (count !== undefined && count !== null) {
      button.appendChild(el('span', { className: 'post__action-count', text: String(count) }));
    }
    return button;
  }

  /** The buttons of a post. */
  function actionNode(post) {
    const actions = el('div', { className: 'post__actions' });
    const counts = post.counts || {};
    if (hasFeature('feed.reactions')) {
      actions.appendChild(actionButton('emoji', 'React', counts.likes || 0, () => openReactionPicker(post)));
    }
    if (hasFeature('feed.comments')) {
      actions.appendChild(actionButton('chat', 'Comments', counts.comments || 0, () => openComments(post)));
    }
    if (hasFeature('feed.share')) {
      actions.appendChild(actionButton('share', 'Share', counts.shares || 0, () => sharePost(post)));
    }
    if (post.can_edit) {
      actions.appendChild(actionButton('edit', 'Edit the post', null, () => openEditor(post)));
      actions.appendChild(actionButton('more', 'More options', null, () => openPostMenu(post)));
    }
    return actions;
  }

  /** The menu of a post that belongs to the reader. */
  async function openPostMenu(post) {
    await openSheet({
      title: 'Your post',
      actions: [
        {
          label: 'Edit the post',
          icon: 'edit',
          onClick: () => { openEditor(post); },
        },
        {
          label: 'Remove the post',
          icon: 'trash',
          danger: true,
          onClick: async () => {
            const confirmed = await confirmDialog({
              title: 'Remove the post?',
              message: 'The post disappears from the feed. This cannot be undone.',
              danger: true,
            });
            if (!confirmed) return false;
            try {
              await api.delete('/posts/' + post.id);
              toast('The post was removed.', { type: 'success' });
              load();
            } catch (error) {
              toast(notReady(error, 'The post could not be removed.'), { type: 'error' });
            }
          },
        },
        { label: 'Cancel', value: null },
      ],
    });
  }

  /**
   * The card of the post a share points back to.
   */
  function sharedPostCard(shared) {
    const author = shared.author || {};
    const card = el('div', { className: 'post__shared' });
    const head = el('div', { className: 'row' });
    head.appendChild(el('span', { className: 'chip chip--sm', text: 'Shared post' }));
    head.appendChild(el('span', {
      className: 'tiny muted',
      text: 'by ' + (author.name || author.username || 'a member'),
    }));
    card.appendChild(head);
    if (shared.excerpt) {
      card.appendChild(el('div', { className: 'small post__shared-excerpt truncate', text: shared.excerpt }));
    }
    card.appendChild(el('button', {
      className: 'btn btn--sm btn--quiet',
      attrs: { type: 'button' },
      text: 'View the original',
      onClick: () => openPost(shared.id),
    }));
    return card;
  }

  /** Open one post on its own. */
  async function openPost(postId) {
    if (!postId) return;
    try {
      const { data } = await api.get('/posts/' + Number(postId));
      const post = (data && data.post) ? data.post : data;
      const author = post.author || {};
      const body = el('div', { className: 'stack' });
      body.appendChild(el('div', { className: 'small muted', text: 'By ' + (author.name || author.username || 'a member') + ' · ' + formatRelative(post.created_at) }));
      if (post.body) body.appendChild(el('div', { className: 'post__body', text: post.body }));
      await openSheet({ title: 'Shared post', body });
    } catch (error) {
      toast(notReady(error, 'The post could not be opened.'), { type: 'error' });
    }
  }

  async function openReactionPicker(post) {
    const grid = el('div', { className: 'emoji-grid' });
    REACTIONS.forEach(({ emoji, label }) => {
      grid.appendChild(el('button', {
        attrs: { type: 'button', 'aria-label': 'React with ' + emoji },
        text: emoji,
        onClick: async () => {
          try {
            await api.post('/posts/' + post.id + '/reactions', { reaction: label });
            await load();
          } catch (error) {
            toast(notReady(error, 'Reactions are not available yet.'), { type: 'error' });
          }
        },
      }));
    });
    await openSheet({ title: 'React to this post', body: grid });
  }

  /**
   * Correct a comment of the reader.
   *
   * @param {object} comment
   * @param {() => void} after called when the comment is saved
   */
  async function editComment(comment, after) {
    const values = await openFormSheet({
      title: 'Edit the comment',
      submitText: 'Save',
      fields: [
        { name: 'body', label: 'The comment', type: 'textarea', rows: 3, value: comment.body || '' },
      ],
      validate: (form) => (form.body ? '' : 'A comment cannot be empty.'),
    });
    if (!values) return;
    try {
      await api.patch('/comments/' + comment.id, { body: values.body });
      toast('The comment was saved.', { type: 'success' });
      if (after) after();
    } catch (error) {
      toast(notReady(error, 'The comment could not be saved.'), { type: 'error' });
    }
  }

  async function openComments(post) {
    const listNode = el('div', { className: 'stack stack--sm' });
    const input = el('textarea', {
      className: 'textarea',
      attrs: { rows: '2', placeholder: 'Write a comment', 'aria-label': 'Write a comment' },
    });
    const send = el('button', { className: 'btn btn--primary btn--sm', attrs: { type: 'button' }, text: 'Post comment' });
    const body = el('div', { className: 'stack' }, [
      listNode,
      el('div', { className: 'stack stack--sm' }, [input, send]),
    ]);

    async function loadComments() {
      mount(listNode, el('p', { className: 'small muted', text: 'Loading comments…' }));
      try {
        const { data } = await api.get('/posts/' + post.id + '/comments');
        const comments = (data && data.items) || [];
        mount(listNode);
        if (!comments.length) {
          listNode.appendChild(el('p', { className: 'small muted', text: 'No comments yet.' }));
        }
        comments.forEach((comment) => {
          const author = comment.author || comment.user || {};
          const row = el('div', { className: 'comment' });
          row.appendChild(avatar({ name: author.name || author.username || '?' }, { size: 'sm' }));
          const text = el('div', { className: 'grow' });
          text.appendChild(el('div', { className: 'strong small', text: author.name || author.username || 'Member' }));
          text.appendChild(el('div', { className: 'small', text: comment.body || '' }));
          const meta = el('div', { className: 'tiny muted row' });
          meta.appendChild(el('span', { text: formatRelative(comment.created_at) }));
          // The notice of the edit.
          if (comment.edited) {
            meta.appendChild(el('span', { className: 'post__edited', text: '· Edited' }));
          }
          if (comment.can_edit) {
            meta.appendChild(el('button', {
              className: 'btn btn--sm btn--quiet',
              attrs: { type: 'button', 'aria-label': 'Edit the comment' },
              onClick: () => editComment(comment, loadComments),
            }, [icon('edit', { size: 14 })]));
          }
          text.appendChild(meta);
          row.appendChild(text);
          listNode.appendChild(row);
        });
      } catch (error) {
        mount(listNode, el('p', { className: 'small muted', text: notReady(error, 'Comments are not available yet.') }));
      }
    }

    send.addEventListener('click', async () => {
      const text = input.value.trim();
      if (!text) return;
      send.disabled = true;
      try {
        await api.post('/posts/' + post.id + '/comments', { body: text });
        input.value = '';
        toast('Comment posted.', { type: 'success' });
        await loadComments();
      } catch (error) {
        toast(notReady(error, 'The comment could not be posted.'), { type: 'error' });
      } finally {
        send.disabled = false;
      }
    });

    loadComments();
    await openSheet({ title: 'Comments', body });
  }

  /**
   * The share sheet.
   *
   * The kind of share comes first: a group, a friend, the own profile or a
   * status. For a group or a friend the lists of the caller are shown, so
   * nobody has to know the id of a conversation.
   */
  async function sharePost(post) {
    const caption = el('textarea', {
      className: 'textarea',
      attrs: { rows: '2', placeholder: 'Say something about this post (optional)' },
    });

    const kindRow = el('div', { className: 'row row--wrap' });
    const targetBox = el('div', { className: 'stack' });
    const targets = { groups: [], friends: [] };
    let kind = 'group';
    let closeSheet = null;

    try {
      const { data } = await api.get('/share/targets');
      targets.groups = (data && data.groups) || [];
      targets.friends = (data && data.friends) || [];
    } catch (_) { /* the sheet still opens, the lists stay empty */ }

    const kinds = [
      { id: 'group', label: 'A group' },
      { id: 'user', label: 'A friend' },
      { id: 'self', label: 'My profile' },
      { id: 'status', label: 'A status' },
    ];

    const paintKinds = () => {
      clear(kindRow);
      kinds.forEach((entry) => {
        kindRow.appendChild(el('button', {
          className: 'chip' + (kind === entry.id ? ' chip--accent' : ''),
          attrs: { type: 'button', 'data-share-kind': entry.id },
          text: entry.label,
          onClick: () => { kind = entry.id; paintKinds(); paintTargets(); },
        }));
      });
    };

    const paintTargets = () => {
      clear(targetBox);
      if (kind === 'group') {
        if (!targets.groups.length) {
          targetBox.appendChild(el('p', { className: 'small muted', text: 'You are not a member of a group yet.' }));
          return;
        }
        const list = el('div', { className: 'list' });
        targets.groups.forEach((group) => {
          list.appendChild(el('button', {
            className: 'list__item list__item--button',
            attrs: { type: 'button' },
            onClick: () => doShare({ target: 'group', group_id: group.id }),
          }, [
            el('div', { className: 'grow' }, [
              el('div', { className: 'small strong', text: group.name || 'Group' }),
              el('div', { className: 'tiny muted', text: (group.member_count || 0) + ' members' }),
            ]),
            icon('right', { size: 16 }),
          ]));
        });
        targetBox.appendChild(list);
        return;
      }

      if (kind === 'user') {
        if (!targets.friends.length) {
          targetBox.appendChild(el('p', { className: 'small muted', text: 'You have no friends yet.' }));
          return;
        }
        const list = el('div', { className: 'list' });
        targets.friends.forEach((friend) => {
          list.appendChild(el('button', {
            className: 'list__item list__item--button',
            attrs: { type: 'button' },
            onClick: () => doShare({ target: 'user', user_id: friend.id }),
          }, [
            avatar({ name: friend.name || friend.username || '?', avatar_url: friend.avatar_url }, { size: 'sm' }),
            el('div', { className: 'grow' }, [
              el('div', { className: 'small strong', text: friend.name || friend.username || 'Member' }),
              el('div', { className: 'tiny muted', text: friend.username ? '@' + friend.username : '' }),
            ]),
            icon('right', { size: 16 }),
          ]));
        });
        targetBox.appendChild(list);
        return;
      }

      targetBox.appendChild(el('p', {
        className: 'small muted',
        text: kind === 'self'
          ? 'The post appears on your own profile and keeps a link back to the original.'
          : 'The post becomes a status of your own and keeps a link back to the original.',
      }));
    };

    const doShare = async (payload) => {
      try {
        await api.post('/posts/' + post.id + '/share', {
          ...payload,
          caption: caption.value.trim() || undefined,
        });
        toast(sharedMessage(payload.target), { type: 'success' });
        load();
        if (closeSheet) closeSheet(null);
      } catch (error) {
        toast(notReady(error, 'The post could not be shared.'), { type: 'error' });
      }
    };

    paintKinds();
    paintTargets();

    const body = el('div', { className: 'stack' }, [
      el('div', { className: 'field__label', text: 'Where do you want to share it?' }),
      kindRow,
      targetBox,
      el('div', { className: 'field__label', text: 'Say something (optional)' }),
      caption,
      el('button', {
        className: 'btn btn--ghost btn--sm',
        attrs: { type: 'button' },
        text: 'Share outside the app',
        onClick: () => shareOutside(post),
      }),
    ]);

    await openSheet({
      title: 'Share this post',
      body,
      actions: [
        {
          label: 'Share to my profile',
          icon: 'profile',
          onClick: async () => {
            await doShare({ target: 'self' });
            return false;
          },
        },
        { label: 'Cancel', value: null },
      ],
      onOpen: (close) => { closeSheet = close; },
    });
  }

  function sharedMessage(target) {
    if (target === 'group') return 'Shared into the group.';
    if (target === 'user') return 'Shared with your friend.';
    if (target === 'status') return 'Shared as a status.';
    return 'Shared on your profile.';
  }

  /**
   * Share the post with another app.
   *
   * The mobile app uses the same sheet, so the link has to work outside
   * JiSo as well.
   */
  async function shareOutside(post) {
    const url = location.origin + '/feed?post=' + Number(post.id);
    const text = (post.body || 'A post on JiSo').slice(0, 120);
    if (navigator.share) {
      try {
        await navigator.share({ title: 'JiSo', text, url });
        return;
      } catch (_) { /* the person closed the sheet of the phone */ }
    }
    try {
      await navigator.clipboard.writeText(url);
      toast('The link of the post is on the clipboard.', { type: 'success' });
    } catch (_) {
      await openSheet({
        title: 'Share outside the app',
        body: el('div', { className: 'stack' }, [
          el('p', { className: 'small', text: 'Copy this link to share the post:' }),
          el('div', { className: 'quote', text: url }),
        ]),
      });
    }
  }

  /**
   * Buy a locked post.
   *
   * The person is asked first, the wallet is only used when it holds enough
   * coins, and the post stays locked when it does not.
   */
  async function unlock(post) {
    if (!hasFeature('premium.content')) {
      toast('Paid content is not available on your account.', { type: 'error' });
      return;
    }
    const premium = post.premium && typeof post.premium === 'object' ? post.premium : null;
    const price = Number(post.price_units || (premium && premium.price_units) || 0);
    const coin = coinAmount(price);

    const confirmed = await confirmDialog({
      title: 'Unlock this post?',
      message: 'You are about to buy this post for ' + coin.text + '. The coins are taken from your wallet and the post is shown right away.',
      confirmText: 'Buy for ' + coin.text,
    });
    if (!confirmed) return;

    try {
      await api.post('/premium/items/post/' + Number(post.id) + '/unlock', {});
      toast('Unlocked. The post is yours.', { type: 'success' });
      load();
    } catch (error) {
      const details = (error && error.details) || {};
      if (details.balance_units !== undefined && details.required_units !== undefined) {
        const balance = coinAmount(Number(details.balance_units));
        toast('You do not have enough coins. The post stays locked. Your wallet holds ' + balance.text + '.', { type: 'error' });
        return;
      }
      if (error instanceof ApiError && error.status === 400 && /enough coins/i.test(error.message || '')) {
        toast('You do not have enough coins. The post stays locked.', { type: 'error' });
        return;
      }
      toast(notReady(error, 'The post could not be unlocked.'), { type: 'error' });
    }
  }

  // Text-to-image generator (Facebook-style status background)
function textToImage(text) {
  return new Promise((resolve) => {
    const canvas = document.createElement('canvas');
    canvas.width = 1080;
    canvas.height = 1080;
    const ctx = canvas.getContext('2d');
    // Gradient background
    const grad = ctx.createLinearGradient(0, 0, canvas.width, canvas.height);
    const colors = ['#667eea', '#764ba2', '#f093fb', '#4facfe'];
    const c1 = colors[Math.floor(Math.random() * colors.length)];
    const c2 = colors[Math.floor(Math.random() * colors.length)];
    grad.addColorStop(0, c1);
    grad.addColorStop(1, c2);
    ctx.fillStyle = grad;
    ctx.fillRect(0, 0, canvas.width, canvas.height);
    // Text
    ctx.fillStyle = '#ffffff';
    ctx.font = 'bold 48px sans-serif';
    ctx.textAlign = 'center';
    ctx.textBaseline = 'middle';
    // Wrap text
    const words = text.split(' ');
    const lines = [];
    let current = '';
    for (const word of words) {
      const test = current ? current + ' ' + word : word;
      if (ctx.measureText(test).width > canvas.width - 120) {
        if (current) lines.push(current);
        current = word;
      } else {
        current = test;
      }
    }
    if (current) lines.push(current);
    const lineHeight = 60;
    const startY = canvas.height / 2 - (lines.length * lineHeight) / 2;
    lines.forEach((line, i) => {
      ctx.fillText(line, canvas.width / 2, startY + i * lineHeight);
    });
    canvas.toBlob((blob) => resolve(blob), 'image/png');
  });
}
  async function openComposer() {
    // Only a verified member may put a price on a post, so only a verified
    // member is asked for a price.
    const user = currentUser() || {};
    const isVerified = Number(user.verified || 0) === 1;

    const fields = [
      { name: 'body', label: 'What is on your mind?', type: 'textarea', rows: 4, placeholder: 'Share something' },
      {
          name: 'visibility',
          label: 'Who can see it',
          type: 'select',
          value: 'public',
          options: [
          { value: 'public', label: 'Everyone' },
          { value: 'friends', label: 'Contacts only' },
          { value: 'private', label: 'Only me' },
        ],
      },
      {
        name: 'attachments',
        label: 'Photo, video or audio',
        type: 'file',
        accept: 'image/*,video/*,audio/*',
        multiple: true,
        hint: 'You can select more than one file.',
      },
    ];

    if (isVerified) {
      // The paid switch comes first, and the price and the kind of access
      // only show up when the post is paid.
      fields.push({
        name: 'paid',
        label: 'Paid post',
        type: 'toggle',
        value: false,
        hint: 'A paid post shows only its lock until somebody buys it. The coins go to you.',
      });
      fields.push({
        name: 'price',
        label: 'Price in coins',
        type: 'number',
        min: 1,
        step: 1,
        placeholder: '10',
        visibleWhen: 'paid',
        hint: 'How many coins somebody has to pay to see the post.',
      });
      fields.push({
        name: 'access_mode',
        label: 'How long the access lasts',
        type: 'select',
        value: 'permanent',
        options: [
          { value: 'permanent', label: 'Lifetime access' },
          { value: 'timed', label: 'One time access' },
        ],
        visibleWhen: 'paid',
      });
      fields.push({
        name: 'duration_hours',
        label: 'Hours the access lasts',
        type: 'number',
        min: 1,
        step: 1,
        value: 24,
        visibleWhen: 'paid',
        hint: 'Only used for the one time access. One day is 24 hours.',
      });
    }

    const values = await openFormSheet({
      title: 'New post',
      submitText: 'Post',
      fields,
      validate: (form) => (form.body || (form.attachments && form.attachments.length) ? '' : 'Write something or attach a file.'),
    });
    if (!values) return;
    try {
      const mediaIds = [];
      for (const file of values.attachments || []) {
        const { data } = await api.upload('/media', file);
        const media = data && data.media ? data.media : data;
        const mediaId = Number(media && (media.id || media.media_id));
        if (mediaId > 0) mediaIds.push(mediaId);
      }

      const subunits = Number(serverSetting('wallet.coin_subunits', 100)) || 100;
      const paid = isVerified && values.paid === true;
      const coins = paid ? Number(values.price || 0) : 0;
      const priceUnits = coins > 0 ? Math.round(coins * subunits) : 0;
      const accessMode = paid && values.access_mode === 'timed' ? 'timed' : 'permanent';
      const durationHours = accessMode === 'timed'
        ? Math.max(1, Number(values.duration_hours || 24))
        : 0;

      const payload = {
        body: values.body || '',
        visibility: values.visibility,
        media_ids: mediaIds,
        price_units: priceUnits,
        access_mode: accessMode,
      };
      // The hours are only sent for the one time access.
      if (durationHours > 0) payload.duration_hours = durationHours;

      await api.post('/posts', payload);
      toast('Posted.', { type: 'success' });
      load();
    } catch (error) {
      toast(notReady(error, 'The post could not be published.'), { type: 'error' });
    }
  }

  /**
   * Correct a post that belongs to the reader.
   *
   * The text, the audience and the billing can be changed. The notice of
   * the edit is added by the server when the text really changes.
   */
  async function openEditor(post) {
    const user = currentUser() || {};
    const isVerified = Number(user.verified || 0) === 1;
    const subunits = Number(serverSetting('wallet.coin_subunits', 100)) || 100;

    const premium = (post.premium && typeof post.premium === 'object') ? post.premium : {};
    const currentUnits = Number(post.price_units || premium.price_units || 0);
    const currentCoins = currentUnits > 0 ? Math.round(currentUnits / subunits) : 0;
    const currentMode = String(premium.access_mode || 'permanent');
    const currentHours = Number(premium.duration_hours || 24);

    const fields = [
      { name: 'body', label: 'The post', type: 'textarea', rows: 4, value: post.body || '' },
      {
        name: 'visibility',
        label: 'Who can see it',
        type: 'select',
        value: post.visibility || 'public',
        options: [
          { value: 'public', label: 'Everyone' },
          { value: 'friends', label: 'Contacts only' },
          { value: 'private', label: 'Only me' },
        ],
      },
    ];

    if (isVerified) {
      fields.push({
        name: 'paid',
        label: 'Paid post',
        type: 'toggle',
        value: currentCoins > 0,
        hint: 'The price can be changed, or the post can be made free again.',
      });
      fields.push({
        name: 'price',
        label: 'Price in coins',
        type: 'number',
        min: 0,
        step: 1,
        value: currentCoins,
        visibleWhen: 'paid',
        hint: 'A price of zero makes the post free again.',
      });
      fields.push({
        name: 'access_mode',
        label: 'How long the access lasts',
        type: 'select',
        value: currentMode,
        options: [
          { value: 'permanent', label: 'Lifetime access' },
          { value: 'timed', label: 'One time access' },
        ],
        visibleWhen: 'paid',
      });
      fields.push({
        name: 'duration_hours',
        label: 'Hours the access lasts',
        type: 'number',
        min: 1,
        step: 1,
        value: currentHours,
        visibleWhen: 'paid',
        hint: 'Only used for the one time access. One day is 24 hours.',
      });
    }

    const values = await openFormSheet({
      title: 'Edit the post',
      submitText: 'Save',
      fields,
      validate: (form) => (form.body ? '' : 'A post needs a text or a file.'),
    });
    if (!values) return;

    const payload = {
      body: values.body || '',
      visibility: values.visibility,
    };
    if (isVerified) {
      const paid = values.paid === true;
      const coins = paid ? Number(values.price || 0) : 0;
      payload.price_units = coins > 0 ? Math.round(coins * subunits) : 0;
      payload.access_mode = paid && values.access_mode === 'timed' ? 'timed' : 'permanent';
      if (payload.access_mode === 'timed') {
        payload.duration_hours = Math.max(1, Number(values.duration_hours || 24));
      }
    }

    try {
      await api.patch('/posts/' + post.id, payload);
      toast('The post was saved.', { type: 'success' });
      load();
    } catch (error) {
      toast(notReady(error, 'The post could not be saved.'), { type: 'error' });
    }
  }

  function notReady(error, fallback) {
    if (error instanceof ApiError && error.notAvailable) return fallback;
    return (error && error.message) || fallback;
  }

  async function load(options = {}) {
    if (!options.append) {
      clear(list);
      list.appendChild(el('p', { className: 'muted small', text: 'Loading the feed…' }));
    }
    try {
      const { data } = await api.get('/feed', {
        query: { cursor: options.append ? cursor : undefined, limit: 20, q: query || undefined },
      });
      const items = (data && data.items) || [];
      if (!options.append) posts.length = 0;
      posts.push(...items);
      cursor = (data && data.meta && (data.meta.next_cursor || data.meta.cursor)) || null;
      paint();
      moreButton.classList.toggle('hidden', !cursor);
    } catch (error) {
      clear(list);
      if (error instanceof ApiError && error.notAvailable) {
        list.appendChild(pendingState({
          title: 'The feed is not available yet',
          text: 'Posts have not been released on this server. Your chats keep working.',
        }));
        moreButton.classList.add('hidden');
        return;
      }
      list.appendChild(emptyState({
        icon: 'warning',
        title: 'Could not load the feed',
        text: (error && error.message) || 'Please try again.',
        actionLabel: 'Try again',
        onAction: () => load(),
      }));
    }
  }

  ctx.setHeader({ title: 'Feed', hidden: true });
  load();
  paintRail();
  return root;
}
