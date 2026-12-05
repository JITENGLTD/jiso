/**
 * Community Statuses - official status updates from verified coordinators,
 * groups and organisations visible within jurisdiction.
 *
 * Features:
 *  - Feed of community statuses (filter by publisher type)
 *  - Publisher detail page
 *  - View recording (read receipts)
 *  - Publish (coordinators/groups/organisations only)
 *  - Deactivate own community status
 */

import { api, ApiError } from '../api.js';
import { hasFeature } from '../store.js';
import {
  avatar, clear, el, emptyState, formatRelative, icon, iconButton,
  mount, openFormSheet, openSheet, pendingState, qsa, shieldButton, toast,
} from '../ui.js';

const PUBLISHER_TYPES = [
  { value: 'community', label: 'Community Coordinators' },
  { value: 'lga', label: 'LGA Coordinators' },
  { value: 'state', label: 'State Coordinators' },
  { value: 'group', label: 'Groups' },
  { value: 'organisation', label: 'Organisations' },
];

export function render(ctx) {
  const root = el('div', { className: 'view__inner stack' });

  /* ------------------------------------------------------------------ */
  /* Header                                                             */
  /* ------------------------------------------------------------------ */
  const header = el('div', { className: 'row row--between' });
  header.appendChild(el('h1', { className: 'grow', text: 'Community Status' }));
  const canPublish = hasFeature('community_statuses.publish');
  let publishBtn = null;
  if (canPublish) {
    publishBtn = el('button', {
      className: 'btn btn--primary',
      attrs: { type: 'button' },
      onClick: openPublisher,
    }, [icon('plus', { size: 18 }), el('span', { text: 'Publish update' })]);
    header.appendChild(publishBtn);
  }
  root.appendChild(header);

  const info = el('p', { className: 'small muted' }, [
    el('span', { text: 'Official updates from verified coordinators and organisations within your jurisdiction. ' }),
    shieldButton('community_status', { size: 'sm' }),
    el('span', { text: ' Community statuses are not end-to-end encrypted.' }),
  ]);
  root.appendChild(info);

  /* ------------------------------------------------------------------ */
  /* Filter chips                                                       */
  /* ------------------------------------------------------------------ */
  const filterStrip = el('div', { className: 'row row--wrap stack--sm' });
  const allChip = el('button', {
    className: 'chip chip--active',
    attrs: { type: 'button', 'aria-pressed': 'true' },
    text: 'All',
    onClick: () => { setFilter(''); load(); },
  });
  filterStrip.appendChild(allChip);
  const chips = {};
  PUBLISHER_TYPES.forEach((type) => {
    const chip = el('button', {
      className: 'chip',
      attrs: { type: 'button', 'aria-pressed': 'false' },
      text: type.label,
      onClick: () => { setFilter(type.value); load(); },
    });
    chips[type.value] = chip;
    filterStrip.appendChild(chip);
  });
  root.appendChild(filterStrip);

  let activeFilter = '';

  function setFilter(value) {
    activeFilter = value;
    qsa('.chip', filterStrip).forEach((chip) => {
      const pressed = chip.textContent === 'All' ? value === '' : chip.textContent.trim().toLowerCase().includes(value);
      chip.className = 'chip' + (pressed ? ' chip--active' : '');
      chip.setAttribute('aria-pressed', String(pressed));
    });
  }

  /* ------------------------------------------------------------------ */
  /* Feed                                                               */
  /* ------------------------------------------------------------------ */
  const body = el('div', { className: 'community-list stack--sm' });
  root.appendChild(body);

  let items = [];
  // The publisher types the caller may use. A member who is not a
  // coordinator never gets the option to publish as one.
  let publishTypes = [];

  async function load() {
    clear(body);
    try {
      const { data } = await api.get('/community-statuses');
      items = (data && data.items) || [];
      publishTypes = Array.isArray(data && data.publish_types) ? data.publish_types : [];
      // The button only stays when the caller may publish something.
      if (publishBtn) publishBtn.classList.toggle('hidden', publishTypes.length === 0);
    } catch (error) {
      if (error instanceof ApiError && error.notAvailable) {
        body.appendChild(pendingState({
          title: 'Community statuses are not available yet',
          text: 'This feature has not been released on this server.',
        }));
        return;
      }
      body.appendChild(emptyState({
        icon: 'warning',
        title: 'Could not load community statuses',
        text: (error && error.message) || 'Please try again.',
        actionLabel: 'Try again',
        onAction: load,
      }));
      return;
    }

    const filtered = activeFilter
      ? items.filter((i) => i.publisher_type === activeFilter)
      : items;

    if (!filtered.length) {
      body.appendChild(emptyState({
        icon: 'status',
        title: 'No community updates',
        text: activeFilter ? 'No updates from this publisher type right now.' : 'There are no community statuses visible in your jurisdiction yet.',
        actionLabel: canPublish && publishTypes.length ? 'Publish an update' : null,
        onAction: openPublisher,
      }));
      return;
    }

    filtered.forEach((item) => {
      const card = el('div', { className: 'community-card' });
      card.onclick = () => openDetail(item);

      const top = el('div', { className: 'community-card__top' });

      const publisher = el('div', { className: 'community-card__publisher' });
      publisher.appendChild(avatar({
        name: item.publisher_name || item.publisher_title || 'Community',
        avatar_url: null,
      }, { size: 'sm' }));
      const meta = el('div', { className: 'grow' });
      meta.appendChild(el('div', { className: 'strong', text: item.publisher_name || item.publisher_title || 'Unknown' }));
      const typeBadge = el('span', {
        className: 'badge badge--outline tiny',
        text: (item.publisher_type || '').replace('_', ' ').replace(/\b\w/g, (c) => c.toUpperCase()),
      });
      meta.appendChild(typeBadge);
      publisher.appendChild(meta);
      top.appendChild(publisher);

      const time = el('div', { className: 'tiny muted', text: formatRelative(item.created_at) });
      top.appendChild(time);

      card.appendChild(top);

      if (item.title) {
        card.appendChild(el('div', { className: 'community-card__title', text: item.title }));
      }
      if (item.body) {
        card.appendChild(el('div', { className: 'community-card__body', text: item.body }));
      }
      if (item.location_name) {
        card.appendChild(el('div', { className: 'community-card__location', text: item.location_name }));
      }

      const actions = el('div', { className: 'community-card__actions row row--between' });
      actions.appendChild(el('span', { className: 'tiny muted', text: (item.view_count || 0) + ' views' }));
      const viewBtn = el('button', {
        className: 'btn btn--ghost btn--sm',
        attrs: { type: 'button' },
        text: 'View',
        onClick: (e) => { e.stopPropagation(); openDetail(item); },
      });
      actions.appendChild(viewBtn);
      card.appendChild(actions);

      body.appendChild(card);
    });
  }

  /* ------------------------------------------------------------------ */
  /* Publisher detail (bottom sheet)                                    */
  /* ------------------------------------------------------------------ */
  async function openDetail(item) {
    const sheetBody = el('div', { className: 'stack' });

    const headerRow = el('div', { className: 'row row--between stack--sm' });
    headerRow.appendChild(avatar({
      name: item.publisher_name || item.publisher_title || 'Community',
      avatar_url: null,
    }, { size: 'lg' }));
    const info = el('div', { className: 'grow' });
    info.appendChild(el('h2', { className: 'strong', text: item.publisher_name || item.publisher_title || 'Unknown' }));
    info.appendChild(el('div', { className: 'small muted', text: item.publisher_type ? item.publisher_type.replace('_', ' ') : '' }));
    headerRow.appendChild(info);
    sheetBody.appendChild(headerRow);

    if (item.jurisdiction_label) {
      sheetBody.appendChild(el('div', { className: 'small muted', text: 'Jurisdiction: ' + item.jurisdiction_label }));
    }

    if (item.title) {
      sheetBody.appendChild(el('h3', { className: 'card__title', text: item.title }));
    }
    if (item.body) {
      sheetBody.appendChild(el('p', { className: 'prewrap', text: item.body }));
    }
    if (item.location_name) {
      sheetBody.appendChild(el('p', { className: 'small muted', text: 'Location: ' + item.location_name }));
    }
    sheetBody.appendChild(el('div', { className: 'tiny muted', text: 'Posted ' + formatRelative(item.created_at) + ' \u00b7 ' + (item.view_count || 0) + ' views' }));

    try {
      await api.post('/community-statuses/' + item.id + '/view', {});
    } catch (_) { /* view recording is best-effort */ }

    await openSheet({
      title: 'Community update',
      body: sheetBody,
    });
  }

  /* ------------------------------------------------------------------ */
  /* Publisher form (bottom sheet)                                      */
  /* ------------------------------------------------------------------ */
  async function openPublisher() {
    // Only the kinds that belong to the caller are offered.
    const allowed = publishTypes.length
      ? PUBLISHER_TYPES.filter((t) => publishTypes.includes(t.value))
      : [];
    if (!allowed.length) {
      toast('You are not a coordinator, so you cannot publish a community update.', { type: 'error' });
      return;
    }
    const types = allowed.map((t) => ({ value: t.value, label: t.label }));
    const values = await openFormSheet({
      title: 'Publish community update',
      submitText: 'Publish',
      fields: [
        { name: 'publisher_type', label: 'Publisher type', type: 'select', options: types },
        { name: 'publisher_name', label: 'Publisher name', type: 'text', placeholder: 'e.g. North Central Community' },
        { name: 'title', label: 'Title', type: 'text', placeholder: 'Boil water advisory' },
        { name: 'body', label: 'Update', type: 'textarea', rows: 4, placeholder: 'What is the update?' },
        { name: 'location_name', label: 'Location (optional)', type: 'text', placeholder: 'e.g. Main Street, Ward 4' },
        { name: 'jurisdiction_level', label: 'Jurisdiction level', type: 'select', options: [
          { value: 'community', label: 'Community' },
          { value: 'ward', label: 'Ward' },
          { value: 'lga', label: 'LGA' },
          { value: 'state', label: 'State' },
        ] },
        { name: 'jurisdiction_id', label: 'Jurisdiction ID (optional)', type: 'text', placeholder: 'e.g. ward-12' },
        { name: 'expires_at', label: 'Expires at (optional)', type: 'text', inputmode: 'datetime-local', placeholder: 'Leave blank for 24 hours' },
      ],
      validate: (form) => {
        if (!form.publisher_type) return 'Please select a publisher type.';
        if (!form.title) return 'Please enter a title.';
        if (!form.body) return 'Please enter an update.';
        return '';
      },
    });
    if (!values) return;

    try {
      const payload = {
        publisher_type: values.publisher_type,
        publisher_name: values.publisher_name || null,
        title: values.title,
        body: values.body,
        location_name: values.location_name || null,
        jurisdiction_level: values.jurisdiction_level,
        jurisdiction_id: values.jurisdiction_id || null,
      };
      if (values.expires_at) payload.expires_at = values.expires_at;

      await api.post('/community-statuses', payload);
      toast('Community update published.', { type: 'success' });
      load();
    } catch (error) {
      if (error instanceof ApiError && error.notAvailable) {
        toast('Publishing is not available yet.', { type: 'error' });
        return;
      }
      toast((error && error.message) || 'Could not publish the update.', { type: 'error' });
    }
  }

  ctx.setHeader({ title: 'Community Status', hidden: true });
  load();
  return root;
}
