/**
 * Public user profile sheet.
 *
 * Exported as:
 *   render(ctx)   — where ctx = { userId, close }
 *
 * Used by ui.js openUserProfile() to populate a bottom sheet.
 *
 * The profile carries four tabs:
 *   Posts   the posts the person published
 *   Status  the statuses that have not expired yet - they open in the same
 *           viewer as on the Status page
 *   Media   the pictures, the videos and the sound the person published
 *   Groups  the groups the person belongs to
 *
 * A friend sees more than a stranger: the statuses and the posts for the
 * contacts are there as well.
 */

import { api, ApiError } from '../api.js';
import { mediaKind, resolveMediaUrl } from '../media.js';
import { createStoryViewer } from './storyViewer.js';
import {
  avatar,
  clear,
  confirmDialog,
  el,
  emptyState,
  formatRelative,
  icon,
  iconButton,
  mount,
  openFormSheet,
  openSheet,
  toast,
  verificationBadge,
} from '../ui.js';

export function render(ctx) {
  const root = el('div', { className: 'user-profile stack' });

  /* The viewer of the statuses of this person. */
  const viewer = createStoryViewer({
    loadStories: async () => {
      const { data } = await api.get('/users/' + ctx.userId + '/statuses');
      const items = (data && data.items) || [];
      return [{ author: profileAuthor(), statuses: items }];
    },
  });

  /** The name of the person, used by the viewer. */
  let author = { id: ctx.userId, name: '', username: '' };
  function profileAuthor() {
    return { id: Number(ctx.userId), name: author.name, username: author.username };
  }

  root.appendChild(el('p', { className: 'small muted', text: 'Loading profile…' }));
  load();
  return root;

  async function load() {
    try {
      const { data } = await api.get('/users/' + ctx.userId + '/profile');
      paint(data);
    } catch (err) {
      mount(root, emptyState({
        icon: 'warning',
        title: 'Profile unavailable',
        text: (err instanceof ApiError && err.notAvailable)
          ? 'Public profiles are not available on this server.'
          : ((err && err.message) || 'Could not load this profile.'),
      }));
    }
  }

  function paint(data) {
    mount(root);
    author = {
      id: Number(data.id || ctx.userId),
      name: data.name || '',
      username: data.username || '',
    };

    // Header
    const header = el('div', { className: 'row' });
    header.appendChild(avatar({ name: data.name || data.username, avatar_url: data.avatar_url }, { size: 'lg' }));
    const headerInfo = el('div', { className: 'grow' });
    const nameRow = el('div', { className: 'row' });
    nameRow.appendChild(el('span', { className: 'strong', text: data.name || data.username || 'User' }));
    const badge = verificationBadge(data.badge_colour);
    if (badge) nameRow.appendChild(badge);
    // The responder badge: the administrator checked this person as a
    // responder. It says nothing about the identity.
    if (Array.isArray(data.badges) && data.badges.indexOf('verified_responder') !== -1) {
      nameRow.appendChild(el('span', {
        className: 'chip chip--sm chip--success',
        attrs: { title: 'Checked and verified as a responder' },
        text: 'Verified responder',
      }));
    }
    headerInfo.appendChild(nameRow);
    if (data.username) headerInfo.appendChild(el('div', { className: 'small muted', text: '@' + data.username }));
    if (data.about)    headerInfo.appendChild(el('div', { className: 'small muted', text: data.about }));
    header.appendChild(headerInfo);

    // Overflow menu
    const overflowBtn = el('button', {
      className: 'iconbtn',
      attrs: { type: 'button', 'aria-label': 'More options' },
      onClick: () => openOverflow(data),
    });
    overflowBtn.appendChild(icon('more', { size: 20 }));
    header.appendChild(overflowBtn);

    root.appendChild(header);

    // Info row
    if (data.mutual_friends_count > 0) {
      root.appendChild(el('p', { className: 'small muted', text: data.mutual_friends_count + ' mutual friend' + (data.mutual_friends_count === 1 ? '' : 's') }));
    }

    // The groups both people are in.
    const sharedGroups = data.shared_groups || [];
    if (sharedGroups.length) {
      const groupsRow = el('div', { className: 'row row--wrap' });
      sharedGroups.slice(0, 5).forEach((g) => {
        groupsRow.appendChild(el('span', { className: 'chip chip--sm', text: g.title || 'Group' }));
      });
      if (sharedGroups.length > 5) {
        groupsRow.appendChild(el('span', { className: 'chip chip--sm muted', text: '+' + (sharedGroups.length - 5) + ' more' }));
      }
      root.appendChild(groupsRow);
    }

    // Action bar
    root.appendChild(actionBar(data));

    // Tab panel
    const tabPanel = renderTabs(data);
    root.appendChild(tabPanel);
  }

  function actionBar(data) {
    const bar   = el('div', { className: 'row' });
    const status = data.friendship_status || 'none';

    if (status === 'none') {
      bar.appendChild(el('button', {
        className: 'btn btn--primary btn--sm',
        attrs: { type: 'button' },
        onClick: async () => {
          try {
            await api.post('/friends/requests', { user_id: ctx.userId });
            toast('Friend request sent.', { type: 'success' });
            const { data: fresh } = await api.get('/users/' + ctx.userId + '/profile');
            paint(fresh);
          } catch (err) {
            toast((err && err.message) || 'Could not send request.', { type: 'error' });
          }
        },
      }, [icon('people', { size: 16 }), el('span', { text: 'Add Friend' })]));
    } else if (status === 'pending_sent') {
      bar.appendChild(el('span', { className: 'small muted', text: 'Request sent' }));
      bar.appendChild(el('button', {
        className: 'btn btn--sm btn--ghost',
        attrs: { type: 'button' },
        text: 'Cancel',
        onClick: async () => {
          try {
            await api.delete('/friends/requests/' + ctx.userId);
            toast('Request cancelled.', { type: 'success' });
            const { data: fresh } = await api.get('/users/' + ctx.userId + '/profile');
            paint(fresh);
          } catch (err) {
            toast((err && err.message) || 'Could not cancel.', { type: 'error' });
          }
        },
      }));
    } else if (status === 'pending_received') {
      bar.appendChild(el('button', {
        className: 'btn btn--primary btn--sm',
        attrs: { type: 'button' },
        text: 'Accept',
        onClick: async () => {
          try {
            await api.post('/friends/requests/' + ctx.userId + '/accept', {});
            toast('Friend request accepted.', { type: 'success' });
            const { data: fresh } = await api.get('/users/' + ctx.userId + '/profile');
            paint(fresh);
          } catch (err) {
            toast((err && err.message) || 'Could not accept.', { type: 'error' });
          }
        },
      }));
      bar.appendChild(el('button', {
        className: 'btn btn--sm btn--ghost',
        attrs: { type: 'button' },
        text: 'Decline',
        onClick: async () => {
          try {
            await api.post('/friends/requests/' + ctx.userId + '/decline', {});
            toast('Friend request declined.', { type: 'success' });
            const { data: fresh } = await api.get('/users/' + ctx.userId + '/profile');
            paint(fresh);
          } catch (err) {
            toast((err && err.message) || 'Could not decline.', { type: 'error' });
          }
        },
      }));
    } else if (status === 'friends') {
      bar.appendChild(el('button', {
        className: 'btn btn--sm btn--primary',
        attrs: { type: 'button' },
        onClick: () => openConversation(),
      }, [icon('chat', { size: 16 }), el('span', { text: 'Message' })]));
      bar.appendChild(el('button', {
        className: 'btn btn--sm btn--ghost',
        attrs: { type: 'button' },
        onClick: async () => {
          const confirmed = await confirmDialog({ title: 'Unfriend', message: 'Remove this person from your friends?', danger: true });
          if (!confirmed) return;
          try {
            await api.delete('/friends/' + ctx.userId);
            toast('Removed from friends.', { type: 'success' });
            const { data: fresh } = await api.get('/users/' + ctx.userId + '/profile');
            paint(fresh);
          } catch (err) {
            toast((err && err.message) || 'Could not unfriend.', { type: 'error' });
          }
        },
      }, [icon('people', { size: 16 }), el('span', { text: 'Unfriend' })]));
    }
    // 'blocked' — show nothing (endpoint returns 404 for blocked users)

    return bar;
  }

  /**
   * Open the conversation with this person.
   *
   * The person is known, the conversation id is not: the server finds the
   * chat that is already there and opens a new one when there is none.
   */
  async function openConversation() {
    try {
      const { data } = await api.post('/conversations', { user_id: Number(ctx.userId) });
      const conversation = (data && data.conversation && typeof data.conversation === 'object')
        ? data.conversation
        : data;
      const conversationId = Number(conversation && conversation.id);
      if (!conversationId) throw new Error('The conversation could not be opened.');
      if (ctx.close) ctx.close();
      window.history.pushState({}, '', '/chats/' + conversationId);
      window.dispatchEvent(new PopStateEvent('popstate'));
    } catch (err) {
      toast((err && err.message) || 'The conversation could not be opened.', { type: 'error' });
    }
  }

  function renderTabs(data) {
    const TABS = [
      { key: 'posts',  label: 'Posts',  icon: 'feed' },
      { key: 'status', label: 'Status', icon: 'status' },
      { key: 'media',  label: 'Media',  icon: 'image' },
      { key: 'groups', label: 'Groups', icon: 'groups' },
    ];
    let activeKey = 'posts';

    const container = el('div', { className: 'stack' });
    const tabBar    = el('div', { className: 'tabs', attrs: { role: 'tablist' } });
    const tabBody   = el('div', { className: 'tab-body' });

    TABS.forEach((tab) => {
      const btn = el('button', {
        className: 'tabs__btn' + (tab.key === activeKey ? ' tabs__btn--active' : ''),
        attrs: { type: 'button', role: 'tab', 'aria-selected': String(tab.key === activeKey) },
        onClick: () => {
          activeKey = tab.key;
          tabBar.querySelectorAll('.tabs__btn').forEach((b) => {
            const isActive = b.dataset.tabKey === tab.key;
            b.classList.toggle('tabs__btn--active', isActive);
            b.setAttribute('aria-selected', String(isActive));
          });
          paintTabBody(tab.key, data);
        },
      }, [icon(tab.icon, { size: 16 }), el('span', { text: tab.label })]);
      btn.dataset.tabKey = tab.key;
      tabBar.appendChild(btn);
    });

    container.appendChild(tabBar);
    container.appendChild(tabBody);

    function paintTabBody(key, profileData) {
      clear(tabBody);
      if (key === 'posts') {
        const posts = (profileData.posts && profileData.posts.items) || [];
        if (!posts.length) {
          tabBody.appendChild(el('p', { className: 'small muted', text: 'No public posts.' }));
          return;
        }
        posts.forEach((post) => {
          const card = el('div', { className: 'post card' });
          if (post.body) card.appendChild(el('p', { className: 'small', text: post.body }));
          card.appendChild(el('div', { className: 'tiny muted', text: formatRelative(post.created_at) }));
          tabBody.appendChild(card);
        });
        return;
      }
      if (key === 'status') {
        paintStatuses(tabBody);
        return;
      }
      if (key === 'media') {
        paintMedia(tabBody);
        return;
      }
      paintGroups(tabBody);
    }

    /* ------------------------------------------------------------------ */
    /* The statuses                                                        */
    /* ------------------------------------------------------------------ */

    async function paintStatuses(host) {
      host.appendChild(el('p', { className: 'small muted', text: 'Loading the statuses…' }));
      try {
        const { data } = await api.get('/users/' + ctx.userId + '/statuses');
        const items = (data && data.items) || [];
        clear(host);
        if (!items.length) {
          host.appendChild(emptyState({
            icon: 'status',
            title: 'No statuses yet',
            text: 'The statuses of this person have all expired.',
          }));
          return;
        }
        const story = { author: profileAuthor(), statuses: items };
        items.forEach((status, index) => {
          const card = el('button', {
            className: 'status-card status-card--button',
            attrs: { type: 'button' },
            onClick: () => {
              viewer.setStories([story]);
              viewer.open(0, index);
            },
          });
          const author = el('div', { className: 'status-card__author' });
          author.appendChild(avatar({ name: authorName(), avatar_url: null }, { size: 'sm' }));
          const names = el('div', { className: 'grow' });
          names.appendChild(el('div', { className: 'strong', text: authorName() }));
          names.appendChild(el('div', { className: 'tiny muted', text: formatRelative(status.created_at) }));
          author.appendChild(names);
          card.appendChild(author);

          if (status.body) {
            card.appendChild(el('div', { className: 'status-card__body', text: status.body }));
          }
          if (status.caption) {
            card.appendChild(el('div', { className: 'status-card__caption', text: status.caption }));
          }
          (status.media || []).forEach((item) => {
            const kind = mediaKind(item);
            const media = el('div', { className: 'status-card__media' });
            if (kind === 'image') {
              const image = el('img', { attrs: { alt: '', loading: 'lazy' } });
              media.appendChild(image);
              resolveMediaUrl(item.id).then((url) => { image.src = url; }).catch(() => {
                media.appendChild(el('span', { className: 'small muted', text: 'The picture could not be loaded.' }));
              });
            } else if (kind === 'video') {
              const video = el('video', { className: 'status-video', attrs: { controls: 'controls', playsinline: '', preload: 'metadata' } });
              media.appendChild(video);
              resolveMediaUrl(item.id).then((url) => { video.src = url; }).catch(() => {
                media.appendChild(el('span', { className: 'small muted', text: 'The video could not be loaded.' }));
              });
            } else if (kind === 'audio') {
              const audio = el('audio', { className: 'story-player', attrs: { controls: 'controls', preload: 'metadata' } });
              media.appendChild(audio);
              resolveMediaUrl(item.id).then((url) => { audio.src = url; }).catch(() => {
                media.appendChild(el('span', { className: 'small muted', text: 'The sound could not be loaded.' }));
              });
            }
            card.appendChild(media);
          });

          if (status.edited) {
            card.appendChild(el('div', { className: 'tiny muted post__edited', text: 'Edited' }));
          }
          host.appendChild(card);
        });
      } catch (err) {
        clear(host);
        host.appendChild(emptyState({
          icon: 'warning',
          title: 'Could not load the statuses',
          text: (err && err.message) || 'Please try again.',
        }));
      }
    }

    function authorName() {
      return author.name || author.username || 'This person';
    }

    /* ------------------------------------------------------------------ */
    /* The media                                                           */
    /* ------------------------------------------------------------------ */

    async function paintMedia(host) {
      host.appendChild(el('p', { className: 'small muted', text: 'Loading the media…' }));
      try {
        const { data } = await api.get('/users/' + ctx.userId + '/media');
        const images = (data && data.images) || [];
        const videos = (data && data.videos) || [];
        const audio  = (data && data.audio) || [];
        clear(host);

        if (!images.length && !videos.length && !audio.length) {
          host.appendChild(emptyState({
            icon: 'image',
            title: 'No media yet',
            text: 'This person has not published a picture, a video or a sound.',
          }));
          return;
        }

        if (images.length) {
          host.appendChild(mediaSection('Images', 'image', images, 'image'));
        }
        if (videos.length) {
          host.appendChild(mediaSection('Videos', 'video', videos, 'video'));
        }
        if (audio.length) {
          host.appendChild(mediaSection('Podcasts', 'music', audio, 'audio'));
        }
      } catch (err) {
        clear(host);
        host.appendChild(emptyState({
          icon: 'warning',
          title: 'Could not load the media',
          text: (err && err.message) || 'Please try again.',
        }));
      }
    }

    function mediaSection(title, iconName, items, kind) {
      const section = el('div', { className: 'stack stack--sm' });
      const head = el('div', { className: 'row row--between' });
      head.appendChild(el('div', { className: 'row' }, [
        icon(iconName, { size: 16 }),
        el('span', { className: 'strong', text: title }),
      ]));
      head.appendChild(el('span', { className: 'tiny muted', text: String(items.length) }));
      section.appendChild(head);

      if (kind === 'image') {
        const grid = el('div', { className: 'media-grid' });
        items.forEach((item) => {
          const tile = el('div', { className: 'media-grid__tile' });
          const image = el('img', { attrs: { alt: '', loading: 'lazy', decoding: 'async' } });
          tile.appendChild(image);
          resolveMediaUrl(item.id).then((url) => { image.src = url; }).catch(() => {
            tile.appendChild(el('span', { className: 'tiny muted', text: 'No picture' }));
          });
          grid.appendChild(tile);
        });
        section.appendChild(grid);
      } else if (kind === 'video') {
        const grid = el('div', { className: 'media-grid' });
        items.forEach((item) => {
          const tile = el('div', { className: 'media-grid__tile media-grid__tile--video' });
          const video = el('video', { attrs: { controls: 'controls', playsinline: '', preload: 'metadata' } });
          tile.appendChild(video);
          resolveMediaUrl(item.id).then((url) => { video.src = url; }).catch(() => {
            tile.appendChild(el('span', { className: 'tiny muted', text: 'No video' }));
          });
          grid.appendChild(tile);
        });
        section.appendChild(grid);
      } else {
        const list = el('div', { className: 'list' });
        items.forEach((item) => {
          const row = el('div', { className: 'list__item' });
          const mark = el('div', { className: 'row' }, [icon('music', { size: 18 })]);
          row.appendChild(mark);
          const body = el('div', { className: 'grow' });
          body.appendChild(el('div', { className: 'small strong', text: item.original_name || 'Sound' }));
          body.appendChild(el('div', { className: 'tiny muted', text: formatRelative(item.created_at) }));
          row.appendChild(body);
          const audio = el('audio', { className: 'story-player', attrs: { controls: 'controls', preload: 'none' } });
          resolveMediaUrl(item.id).then((url) => { audio.src = url; }).catch(() => {
            audio.replaceWith(el('span', { className: 'tiny muted', text: 'Not available' }));
          });
          row.appendChild(audio);
          list.appendChild(row);
        });
        section.appendChild(list);
      }

      return section;
    }

    /* ------------------------------------------------------------------ */
    /* The groups                                                          */
    /* ------------------------------------------------------------------ */

    async function paintGroups(host) {
      host.appendChild(el('p', { className: 'small muted', text: 'Loading the groups…' }));
      try {
        const { data } = await api.get('/users/' + ctx.userId + '/groups');
        const items = (data && data.items) || [];
        clear(host);
        if (!items.length) {
          host.appendChild(emptyState({
            icon: 'groups',
            title: 'No groups yet',
            text: 'This person is not in a group you can see.',
          }));
          return;
        }
        paintGroupRows(host, items);
      } catch (err) {
        clear(host);
        host.appendChild(emptyState({
          icon: 'warning',
          title: 'Could not load the groups',
          text: (err && err.message) || 'Please try again.',
        }));
      }
    }

    /**
     * The list of groups of this person.
     *
     * Every row is an action: a group that can be joined is a button, a
     * private group says so, and a group the reader is in opens the chat.
     */
    function paintGroupRows(host, items) {
      clear(host);
      if (!items.length) {
        host.appendChild(emptyState({
          icon: 'groups',
          title: 'No groups yet',
          text: 'This person is not in a group you can see.',
        }));
        return;
      }
      const list = el('div', { className: 'list' });
      items.forEach((group) => {
        const name = group.name || 'Group';
        const price = Number(group.join_price_coins || 0);
        const isMember = Boolean(group.is_member);
        const isPrivate = group.privacy && group.privacy !== 'public';

        const row = el('button', {
          className: 'list__item list__item--button',
          attrs: { type: 'button' },
          onClick: () => (isMember ? openGroup(group) : joinGroup(group)),
        });
        row.appendChild(avatar({ name, avatar_url: group.avatar_url }, { size: 'sm' }));
        const info = el('div', { className: 'grow' });
        const titleRow = el('div', { className: 'row row--wrap' });
        titleRow.appendChild(el('span', { className: 'strong', text: name }));
        if (group.is_premium && price > 0) {
          titleRow.appendChild(el('span', {
            className: 'chip chip--sm chip--warning',
            text: price + ' coins',
          }));
        }
        if (isPrivate) {
          titleRow.appendChild(el('span', { className: 'chip chip--sm', text: 'Private' }));
        }
        info.appendChild(titleRow);
        if (group.description) {
          info.appendChild(el('div', { className: 'tiny muted', text: group.description }));
        }
        info.appendChild(el('div', {
          className: 'tiny muted',
          text: (group.member_count || 0) + ' members'
            + (isMember ? ' - you are in it' : (isPrivate ? '' : (price > 0 ? ' - ' + price + ' coins to join' : ' - tap to join'))),
        }));
        row.appendChild(info);
        row.appendChild(icon(isMember ? 'right' : (isPrivate ? 'lock' : 'plus'), { size: 16 }));
        list.appendChild(row);
      });
      host.appendChild(list);
    }

    /**
     * Join a group of this person.
     *
     * A private group is not for everybody: the owner has to invite you. A
     * paid group asks first and the coins are taken when the join is
     * granted; when the wallet is too light the server refuses it and the
     * reason is shown.
     */
    async function joinGroup(group) {
      const name = group.name || 'the group';
      if (group.privacy && group.privacy !== 'public') {
        toast('This group is private. Ask ' + (author.name || author.username || 'the owner') + ' for an invitation.', { type: 'info' });
        return;
      }

      const price = Number(group.join_price_coins || 0);
      if (price > 0) {
        const confirmed = await confirmDialog({
          title: 'Join ' + name + '?',
          message: 'This group costs ' + price + ' coins. The coins are taken when the join is granted.',
          confirmText: 'Join for ' + price + ' coins',
        });
        if (!confirmed) return;
      }

      try {
        await api.post('/groups/' + Number(group.id) + '/join', {});
        toast('You are in ' + name + ' now.', { type: 'success' });
        // The list is painted again so the group shows as "you are in it".
        const { data: fresh } = await api.get('/users/' + ctx.userId + '/groups');
        paintGroupRows(container.querySelector('.tab-body'), (fresh && fresh.items) || []);
      } catch (err) {
        toast((err && err.message) || 'You could not join this group.', { type: 'error' });
      }
    }

    /**
     * Open a group the reader is a member of.
     */
    function openGroup(group) {
      const sheetBody = el('div', {}, el('p', { className: 'small muted', text: 'Loading the group\u2026' }));
      openSheet({ title: group.name || 'Group', body: sheetBody });
      api.get('/groups/' + Number(group.id))
        .then(({ data }) => {
          const detail = (data && data.group) ? data.group : (data || {});
          const summary = (data && data.members) || {};
          mount(sheetBody);
          sheetBody.appendChild(el('div', { className: 'row' }, [
            avatar({ name: detail.title || detail.name || 'Group', avatar_url: detail.avatar_url }, { size: 'lg' }),
            el('div', { className: 'grow' }, [
              el('div', { className: 'strong', text: detail.title || detail.name || 'Group' }),
              el('div', { className: 'small muted', text: (summary.total || 0) + ' members' }),
            ]),
          ]));
          sheetBody.appendChild(el('button', {
            className: 'btn btn--primary btn--block',
            attrs: { type: 'button' },
            text: 'Open the chat',
            onClick: () => {
              if (ctx.close) ctx.close();
              window.location.href = '/chats/' + Number(group.id);
            },
          }));
        })
        .catch((err) => {
          mount(sheetBody, el('p', { className: 'small muted', text: (err && err.message) || 'The group could not be loaded.' }));
        });
    }

    paintTabBody('posts', data);

    return container;
  }

  async function openOverflow(data) {
    await openSheet({
      title: 'Options',
      actions: [
        {
          label: 'Message',
          icon: 'chat',
          onClick: () => { openConversation(); },
        },
        {
          label: 'Block',
          icon: 'lock',
          danger: true,
          onClick: async () => {
            const confirmed = await confirmDialog({ title: 'Block user?', message: 'They will not be able to contact you.', danger: true });
            if (!confirmed) return false;
            try {
              await api.post('/users/' + ctx.userId + '/block', {});
              toast('User blocked.', { type: 'success' });
              if (ctx.close) ctx.close();
            } catch (err) {
              toast((err && err.message) || 'Could not block.', { type: 'error' });
            }
          },
        },
        {
          label: 'Report',
          icon: 'flag',
          onClick: async () => {
            const values = await openFormSheet({
              title: 'Report user',
              submitText: 'Send report',
              fields: [
                {
                  name: 'note',
                  label: 'What is the problem?',
                  type: 'textarea',
                  rows: 3,
                  placeholder: 'Describe the issue…',
                },
              ],
            });
            if (!values) return false;
            try {
              await api.post('/reports', {
                target_type: 'user',
                target_id: Number(ctx.userId),
                note: values.note || '',
              });
              toast('Report sent. Thank you.', { type: 'success' });
            } catch (err) {
              toast((err && err.message) || 'Could not send report.', { type: 'error' });
            }
          },
        },
        { label: 'Cancel', value: null },
      ],
    });
  }
}
