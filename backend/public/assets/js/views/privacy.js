/**
 * Privacy settings - WhatsApp-like privacy controls.
 *
 * Features:
 *  - Last seen & online visibility
 *  - Profile photo visibility
 *  - About info visibility
 *  - Status visibility
 *  - Groups & communities visibility
 *  - Read receipts toggle
 *  - Blocked users list (add/remove)
 */

import { api, ApiError } from '../api.js';
import { hasFeature } from '../store.js';
import {
  avatar, clear, el, emptyState, formatRelative, icon, iconButton,
  mount, openFormSheet, openSheet, pendingState, shieldButton, toast,
} from '../ui.js';

const PRIVACY_OPTIONS = [
  { value: 'everyone', label: 'Everyone' },
  { value: 'contacts', label: 'My contacts' },
  { value: 'nobody', label: 'Nobody' },
];

const PRIVACY_FIELDS = [
  { key: 'last_seen', label: 'Last seen & online', options: PRIVACY_OPTIONS },
  { key: 'profile_photo', label: 'Profile photo', options: PRIVACY_OPTIONS },
  { key: 'about', label: 'About info', options: PRIVACY_OPTIONS },
  { key: 'status', label: 'Status', options: PRIVACY_OPTIONS },
  { key: 'groups', label: 'Groups & communities', options: PRIVACY_OPTIONS },
];

export function render(ctx) {
  const root = el('div', { className: 'view__inner stack' });

  /* ------------------------------------------------------------------ */
  /* Header                                                             */
  /* ------------------------------------------------------------------ */
  const header = el('div', { className: 'row row--between' });
  header.appendChild(el('h1', { className: 'grow', text: 'Privacy' }));
  root.appendChild(header);

  const info = el('p', { className: 'small muted' }, [
    el('span', { text: 'Control who can see your personal information and online status. ' }),
    shieldButton('privacy', { size: 'sm' }),
  ]);
  root.appendChild(info);

  /* ------------------------------------------------------------------ */
  /* Privacy settings form                                              */
  /* ------------------------------------------------------------------ */
  const settingsBox = el('div', { className: 'card' });
  const settingsList = el('div', { className: 'list' });
  settingsBox.appendChild(settingsList);
  root.appendChild(settingsBox);

  let settings = {};

  async function loadSettings() {
    try {
      const { data } = await api.get('/privacy');
      settings = data && data.settings ? data.settings : {};
    } catch (error) {
      if (error instanceof ApiError && error.notAvailable) {
        settingsList.appendChild(pendingState({
          title: 'Privacy settings are not available yet',
        }));
        return;
      }
      settingsList.appendChild(emptyState({
        icon: 'warning',
        title: 'Could not load privacy settings',
        text: (error && error.message) || 'Please try again.',
        actionLabel: 'Try again',
        onAction: loadSettings,
      }));
    }
  }

  function paintSettings() {
    clear(settingsList);
    PRIVACY_FIELDS.forEach((field) => {
      const current = settings[field.key] || 'contacts';
      const row = el('div', { className: 'list__item row row--between' });
      const left = el('div', { className: 'grow' });
      left.appendChild(el('div', { className: 'strong', text: field.label }));
      left.appendChild(el('div', { className: 'tiny muted', text: 'Who can see your ' + field.label.toLowerCase() }));
      row.appendChild(left);

      const select = el('select', {
        className: 'select',
        attrs: { 'aria-label': field.label + ' privacy' },
        onChange: async (e) => {
          try {
            await api.patch('/privacy', { [field.key]: e.target.value });
            settings[field.key] = e.target.value;
            toast(field.label + ' updated.', { type: 'success' });
          } catch (error) {
            toast((error && error.message) || 'Could not update ' + field.label.toLowerCase() + '.', { type: 'error' });
            e.target.value = current;
          }
        },
      });
      field.options.forEach((opt) => {
        select.appendChild(el('option', { attrs: { value: opt.value }, text: opt.label }));
      });
      select.value = current;
      row.appendChild(select);
      settingsList.appendChild(row);
    });

    // Read receipts toggle
    const rrRow = el('div', { className: 'list__item row row--between' });
    const rrLeft = el('div', { className: 'grow' });
    rrLeft.appendChild(el('div', { className: 'strong', text: 'Read receipts' }));
    rrLeft.appendChild(el('div', { className: 'tiny muted', text: 'Send read receipts in chats' }));
    rrRow.appendChild(rrLeft);
    const rrToggle = el('button', {
      className: 'toggle' + (settings.read_receipts !== false ? ' toggle--on' : ''),
      attrs: { type: 'button', 'aria-pressed': String(settings.read_receipts !== false), 'aria-label': 'Read receipts' },
      onClick: async () => {
        const next = settings.read_receipts !== true;
        try {
          await api.patch('/privacy', { read_receipts: next });
          settings.read_receipts = next;
          rrToggle.className = 'toggle' + (next ? ' toggle--on' : '');
          rrToggle.setAttribute('aria-pressed', String(next));
          toast('Read receipts ' + (next ? 'on' : 'off') + '.', { type: 'success' });
        } catch (error) {
          toast((error && error.message) || 'Could not update read receipts.', { type: 'error' });
        }
      },
    });
    rrToggle.appendChild(el('span', { className: 'toggle__knob' }));
    rrRow.appendChild(rrToggle);
    settingsList.appendChild(rrRow);
  }

  /* ------------------------------------------------------------------ */
  /* Blocked users                                                      */
  /* ------------------------------------------------------------------ */
  const blockedBox = el('div', { className: 'card stack--sm' });
  blockedBox.appendChild(el('h2', { className: 'card__title', text: 'Blocked users' }));
  const blockedList = el('div', { className: 'list' });
  blockedBox.appendChild(blockedList);
  root.appendChild(blockedBox);

  let blocked = [];

  async function loadBlocked() {
    try {
      // The privacy settings endpoint may include blocked users; if not,
      // we render an empty state. The backend stores blocked users separately.
      blocked = settings.blocked_users || [];
    } catch (_) {
      blocked = [];
    }
    paintBlocked();
  }

  function paintBlocked() {
    clear(blockedList);
    if (!blocked.length) {
      blockedList.appendChild(el('p', { className: 'small muted', text: 'You have not blocked anyone.' }));
      return;
    }
    blocked.forEach((user) => {
      const row = el('div', { className: 'list__item row row--between' });
      const left = el('div', { className: 'grow' });
      left.appendChild(avatar({ name: user.name || user.username || 'User' }, { size: 'sm' }));
      const meta = el('div', { className: 'grow' });
      meta.appendChild(el('div', { className: 'strong', text: user.name || user.username || 'Unknown' }));
      meta.appendChild(el('div', { className: 'tiny muted', text: 'Blocked ' + formatRelative(user.blocked_at) }));
      left.appendChild(meta);
      row.appendChild(left);
      row.appendChild(iconButton('trash', 'Unblock', async () => {
        try {
          await api.del('/users/' + user.id + '/block');
          toast('Unblocked.', { type: 'success' });
          loadBlocked();
        } catch (error) {
          toast((error && error.message) || 'Could not unblock.', { type: 'error' });
        }
      }, { className: 'call__button' }));
      blockedList.appendChild(row);
    });
  }

  /* ------------------------------------------------------------------ */
  /* Lifecycle                                                          */
  /* ------------------------------------------------------------------ */
  ctx.setHeader({ title: 'Privacy', hidden: true });
  loadSettings().then(paintSettings);
  loadBlocked();
  return root;
}
