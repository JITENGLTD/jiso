/**
 * Groups: list, detail and members.
 */

import { api, ApiError } from '../api.js';
import { hasFeature } from '../store.js';
import {
  avatar,
  clear,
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

export function render(ctx) {
  const root = el('div', { className: 'view__inner stack' });
  const groups = [];

  const header = el('div', { className: 'row row--between' });
  header.appendChild(el('h1', { className: 'grow', text: 'Groups' }));
  if (hasFeature('groups.create')) {
    header.appendChild(el('button', {
      className: 'btn btn--primary',
      attrs: { type: 'button' },
      onClick: openCreate,
    }, [icon('plus', { size: 18 }), el('span', { text: 'New group' })]));
  }
  root.appendChild(header);

  root.appendChild(el('p', { className: 'small muted row' }, [
    el('span', { text: 'Group chats are not end-to-end encrypted. ' }),
    shieldButton('group_chat', { size: 'sm' }),
  ]));

  const body = el('div', { className: 'card' });
  root.appendChild(body);

  function paint() {
    clear(body);
    if (!groups.length) {
      body.appendChild(emptyState({
        icon: 'groups',
        title: 'You are not in any groups',
        text: 'Create a group or join one with an invite code to see it here.',
        actionLabel: hasFeature('groups.create') ? 'Create a group' : null,
        onAction: openCreate,
      }));
      body.appendChild(groupProfileCard());
      return;
    }
    const list = el('div', { className: 'list groups-grid' });
    groups.forEach((group) => {
      const item = el('button', {
        className: 'list__item list__item--button',
        attrs: { type: 'button' },
        onClick: () => openDetail(group.id),
      });
      item.appendChild(avatar({ name: group.title || group.name || '?', avatar_url: group.avatar_url }, { size: 'lg' }));

      const text = el('div', { className: 'grow' });

      // The name and the price of a paid group.
      const nameRow = el('div', { className: 'row row--wrap' });
      nameRow.appendChild(el('span', { className: 'strong', text: group.title || group.name || 'Group' }));
      if (group.is_premium && group.join_price_coins) {
        nameRow.appendChild(el('span', {
          className: 'chip chip--sm chip--warning',
          text: Number(group.join_price_coins) + ' coins',
        }));
      }
      text.appendChild(nameRow);

      // "128 members - admins 3"
      const members = Number(group.member_count || 0);
      const admins = Number(group.admin_count || 0);
      const counts = el('div', { className: 'tiny muted' });
      counts.appendChild(el('span', { text: members + ' member' + (members === 1 ? '' : 's') }));
      if (admins > 0) {
        counts.appendChild(el('span', { text: ' - ' + admins + ' admin' + (admins === 1 ? '' : 's') }));
      }
      text.appendChild(counts);

      // What the group carries: podcast, library, paid, breakouts.
      const pills = el('div', { className: 'row row--wrap', style: { 'margin-top': '4px' } });
      if (group.is_premium) {
        pills.appendChild(el('span', { className: 'chip chip--sm', text: 'Paid to join' }));
      }
      if (Number(group.podcast_count || 0) > 0) {
        pills.appendChild(el('span', { className: 'chip chip--sm chip--accent', text: 'Podcast' }));
      }
      if (Number(group.media_count || 0) > 0) {
        pills.appendChild(el('span', { className: 'chip chip--sm', text: 'Library' }));
      }
      if (Number(group.subgroup_count || 0) > 0) {
        pills.appendChild(el('span', { className: 'chip chip--sm', text: 'Breakouts' }));
      }
      if (Number(group.announcement_count || 0) > 0) {
        pills.appendChild(el('span', { className: 'chip chip--sm', text: 'Announcement' }));
      }
      if (pills.childNodes.length) text.appendChild(pills);

      item.appendChild(text);
      if (group.last_activity_at) {
        item.appendChild(el('span', { className: 'tiny muted', text: formatRelative(group.last_activity_at) }));
      }
      item.appendChild(icon('right', { size: 16 }));
      list.appendChild(item);
    });
    body.appendChild(list);

    body.appendChild(groupProfileCard());
  }

  async function openDetail(id) {
    const sheetBody = el('div', {}, el('p', { className: 'small muted', text: 'Loading the group…' }));
    const done = openSheet({ title: 'Group', body: sheetBody });

    try {
      const { data } = await api.get('/groups/' + id);
      const group = data && data.group ? data.group : data;
      const summary = (data && data.members) || {};
      mount(sheetBody);

      const header = el('div', { className: 'row' }, [
        avatar({ name: group.title || group.name || '?', avatar_url: group.avatar_url }, { size: 'lg' }),
        el('div', { className: 'grow' }, [
          el('div', { className: 'strong', text: group.title || group.name || 'Group' }),
          el('div', { className: 'small muted', text: (summary.total || 0) + ' members' }),
        ]),
      ]);
      sheetBody.appendChild(header);

      sheetBody.appendChild(el('div', { className: 'row' }, [
        shieldButton('group_chat', { size: 'sm' }),
        el('span', { className: 'small muted', text: 'Not end-to-end encrypted' }),
      ]));

      sheetBody.appendChild(el('button', {
        className: 'btn btn--primary btn--block',
        attrs: { type: 'button' },
        text: 'Open the chat',
        onClick: () => {
          window.location.href = '/chats/' + id;
        },
      }));

      // --- Announcement ------------------------------------------------
      const announcementCard = el('div', { className: 'card stack' });
      announcementCard.appendChild(el('h3', { className: 'card__title', text: 'Announcement' }));
      const announcementBody = el('div', { className: 'small muted', text: 'Loading…' });
      announcementCard.appendChild(announcementBody);
      sheetBody.appendChild(announcementCard);
      loadAnnouncements(id, announcementBody);

      // --- Members -----------------------------------------------------
      const membersCard = el('div', { className: 'card stack' });
      const roles = [];
      if (Number(summary.owner || 0) > 0) roles.push(Number(summary.owner) + ' owner');
      if (Number(summary.admin || 0) > 0) roles.push(Number(summary.admin) + ' admins');
      if (Number(summary.moderator || 0) > 0) roles.push(Number(summary.moderator) + ' moderators');
      membersCard.appendChild(el('h3', { className: 'card__title' }, [
        el('span', { text: 'Members' }),
        roles.length ? el('span', { className: 'small muted', text: ' - ' + roles.join(', ') }) : null,
      ]));

      // The four numbers of the wireframe: members, joined this month,
      // admins and media items.
      const statsRow = el('div', { className: 'grid4' });
      const statCell = (value, label) => el('div', { className: 'stat stat--center' }, [
        el('b', { text: String(value) }),
        el('span', { text: label }),
      ]);
      const joinedThisMonth = el('span', { className: 'muted', text: '…' });
      const mediaStat = statCell(0, 'Media items');
      statsRow.appendChild(statCell(summary.total || 0, 'Members'));
      statsRow.appendChild(el('div', { className: 'stat stat--center' }, [
        el('b', {}, [joinedThisMonth]),
        el('span', { text: 'Joined this month' }),
      ]));
      statsRow.appendChild(statCell((Number(summary.owner || 0) + Number(summary.admin || 0)), 'Admins'));
      statsRow.appendChild(mediaStat);
      membersCard.appendChild(statsRow);
      sheetBody.appendChild(membersCard);

      // The numbers that need a second query.
      loadGroupStats(id, joinedThisMonth, mediaStat);

      // --- Breakouts, library and podcasts ------------------------------
      const contentCard = el('div', { className: 'card stack' });
      contentCard.appendChild(el('h3', { className: 'card__title', text: 'Breakout chats, media library and podcasts' }));
      const contentBody = el('div', { className: 'small muted', text: 'Loading…' });
      contentCard.appendChild(contentBody);
      sheetBody.appendChild(contentCard);
      loadGroupContent(id, contentBody);

      const membersList = el('div', { className: 'card stack' });
      membersList.appendChild(el('h3', { className: 'card__title', text: 'Member list' }));
      const membersPlaceholder = el('div', { className: 'muted small', text: 'Loading members…' });
      membersList.appendChild(membersPlaceholder);
      sheetBody.appendChild(membersList);

      try {
        const { data: memberData } = await api.get('/groups/' + id + '/members');
        const members = (memberData && (memberData.items || memberData)) || [];
        const placeholder = membersPlaceholder;
        if (placeholder) {
          const list = el('div', { className: 'list' });
          if (!members.length) list.appendChild(el('p', { className: 'small muted', text: 'No members yet.' }));
          members.forEach((member) => {
            const user = member.user || member;
            const row = el('div', { className: 'list__item' });
            row.appendChild(avatar({ name: user.name || user.username || '?' }, { size: 'sm' }));
            const memberId = user.id || member.user_id;
            const nameSpan = el('button', {
              className: 'grow btn-reset link-btn',
              attrs: { type: 'button' },
              text: user.name || user.username || 'Member',
              onClick: () => { if (memberId) openUserProfile(memberId); },
            });
            row.appendChild(nameSpan);
            const memberBadge = verificationBadge(user.badge_colour);
            if (memberBadge) row.appendChild(memberBadge);
            if (member.role) row.appendChild(el('span', { className: 'chip', text: member.role }));
            list.appendChild(row);
          });
          placeholder.replaceWith(list);
        }
      } catch (_) {
        const placeholder = sheetBody.querySelector('.muted.small');
        if (placeholder) placeholder.textContent = 'The member list is not available yet.';
      }
    } catch (error) {
      mount(sheetBody, el('p', {
        className: 'small muted',
        text: error instanceof ApiError && error.notAvailable
          ? 'Group details are not available yet.'
          : ((error && error.message) || 'The group could not be loaded.'),
      }));
    }
    await done;
  }

  /**
   * The group profile card of the wireframe: description, rules and the way
   * to the member summary.
   */
  function groupProfileCard() {
    const profile = el('div', { className: 'card stack' });
    profile.appendChild(el('h2', { className: 'card__title', text: 'Group profile' }));
    const first = groups[0];
    if (first) {
      if (first.description) {
        profile.appendChild(el('p', { className: 'small', text: first.description }));
      }
      if (first.rules) {
        profile.appendChild(el('p', { className: 'small muted', text: first.rules }));
      }
    }
    profile.appendChild(el('p', {
      className: 'small muted',
      text: 'Open a group to see its members, the announcement, the breakouts and the media library.',
    }));
    return profile;
  }

  async function loadGroupStats(groupId, joinedTarget, mediaCell) {
    try {
      const { data } = await api.get('/groups/' + groupId + '/stats');
      const stats = (data && data.stats) ? data.stats : (data || {});
      const joins = stats.joins_per_day || [];
      const month = joins.reduce((sum, day) => sum + Number(day.count || 0), 0);
      joinedTarget.textContent = (month > 0 ? '+' : '') + month;
      const mediaValue = mediaCell.querySelector('b');
      if (mediaValue) mediaValue.textContent = String(Number(stats.media_count || 0));
    } catch (_) {
      joinedTarget.textContent = '0';
    }
  }

  async function loadAnnouncements(groupId, target) {
    try {
      const { data } = await api.get('/groups/' + groupId + '/announcements');
      const items = (data && (data.items || data)) || [];
      if (!items.length) {
        target.textContent = 'No announcement yet.';
        return;
      }
      const first = items[0];
      target.textContent = (first.body || first.text || '') + (first.created_at ? ' - ' + formatRelative(first.created_at) : '');
    } catch (_) {
      target.textContent = 'The announcement is not available.';
    }
  }

  async function loadGroupContent(groupId, target) {
    const lines = [];
    try {
      const { data: subgroups } = await api.get('/groups/' + groupId + '/subgroups');
      const groupList = (subgroups && (subgroups.items || subgroups)) || [];
      if (groupList.length) {
        lines.push('Breakout chats: ' + groupList.map((g) => (g.title || g.name || 'Chat')
          + ' - ' + (Number(g.member_count || 0)) + ' members').join('; '));
      }
    } catch (_) { /* the module may be switched off */ }
    try {
      const { data: media } = await api.get('/groups/' + groupId + '/media');
      const mediaList = (media && (media.items || media)) || [];
      if (mediaList.length) {
        lines.push('Media library: ' + mediaList.length + ' items.');
      }
    } catch (_) { /* the module may be switched off */ }
    try {
      const { data: podcasts } = await api.get('/groups/' + groupId + '/podcasts');
      const podcastList = (podcasts && (podcasts.items || podcasts)) || [];
      if (podcastList.length) {
        lines.push('Podcasts: ' + podcastList.length + '.');
      }
    } catch (_) { /* the module may be switched off */ }
    target.textContent = lines.length ? lines.join(' ') : 'No breakouts, media or podcasts yet.';
  }

  async function openCreate() {
    const values = await openFormSheet({
      title: 'Create a group',
      submitText: 'Create group',
      fields: [
        { name: 'title', label: 'Group name', placeholder: 'Weekend plans' },
        { name: 'description', label: 'Description', type: 'textarea', rows: 2 },
      ],
      validate: (form) => (form.title ? '' : 'Please give the group a name.'),
    });
    if (!values) return;
    try {
      await api.post('/groups', { title: values.title, description: values.description });
      toast('Group created.', { type: 'success' });
      load();
    } catch (error) {
      toast(
        error instanceof ApiError && error.notAvailable
          ? 'Creating groups is not available yet.'
          : ((error && error.message) || 'The group could not be created.'),
        { type: 'error' },
      );
    }
  }

  async function load() {
    clear(body);
    body.appendChild(el('p', { className: 'muted small', text: 'Loading your groups…' }));
    try {
      const { data } = await api.get('/groups');
      groups.length = 0;
      (data && (data.items || data) || []).forEach((group) => groups.push(group));
      paint();
    } catch (error) {
      clear(body);
      if (error instanceof ApiError && error.notAvailable) {
        body.appendChild(pendingState({
          title: 'Groups are not available yet',
          text: 'The groups module has not been released on this server.',
        }));
        return;
      }
      body.appendChild(emptyState({
        icon: 'warning',
        title: 'Could not load the groups',
        text: (error && error.message) || 'Please try again.',
        actionLabel: 'Try again',
        onAction: load,
      }));
    }
  }

  ctx.setHeader({ title: 'Groups', hidden: true });
  load();
  return root;
}
