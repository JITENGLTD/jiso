/**
 * The "More" tab on mobile: everything that does not get its own tab
 * (wallet, profile, help, admin).
 */

import { hasFeature, isAdmin, currentUser } from '../store.js';
import { friendRequestCount } from '../social.js';
import { avatar, el, icon } from '../ui.js';

export function render(ctx) {
  const root = el('div', { className: 'view__inner stack' });
  const user = currentUser() || {};

  const header = el('div', { className: 'card row' });
  header.appendChild(avatar({
    name: (user.profile && user.profile.name) || user.name || user.username || '?',
    avatar_url: (user.profile && user.profile.avatar_url) || user.avatar_url,
  }));
  const identity = el('div', { className: 'grow' });
  identity.appendChild(el('div', { className: 'strong', text: (user.profile && user.profile.name) || user.name || user.username || 'You' }));
  identity.appendChild(el('div', { className: 'tiny muted', text: user.username ? '@' + user.username : (user.email || '') }));
  header.appendChild(identity);
  root.appendChild(header);

  const list = el('div', { className: 'card' });
  const items = el('div', { className: 'list' });

  if (hasFeature('wallet.enabled')) {
    items.appendChild(row('wallet', 'Wallet', 'Balance, coins and transfers', '/wallet'));
  }
  items.appendChild(row('profile', 'Profile and settings', 'Theme, privacy, password', '/profile'));
  if (hasFeature('contacts.friends')) {
    const friends = row('people', 'Friends', 'Requests, contacts and mutual friends', '/friends');
    // The number of friend requests that wait for an answer.
    friendRequestCount().then((count) => {
      if (!count || count < 1) return;
      const badge = el('span', {
        className: 'badge menu__badge',
        text: count > 99 ? '99+' : String(count),
        attrs: { 'aria-label': count + ' friend requests waiting' },
      });
      friends.insertBefore(badge, friends.lastElementChild);
    });
    items.appendChild(friends);
  }
  if (hasFeature('community_statuses.view')) {
    items.appendChild(row('groups', 'Community status', 'The status of your neighbourhood', '/community'));
  }
  if (hasFeature('emergency.sos')) {
    items.appendChild(row('bell', 'Emergency SOS', 'Your emergency contacts and the alert', '/emergency'));
  }
  if (hasFeature('business.enabled')) {
    items.appendChild(row('briefcase', 'Business', 'Your shop-front, catalogue and records', '/business'));
  }
  if (hasFeature('ads.enabled')) {
    items.appendChild(row('megaphone', 'Advertise', 'Buy a placement and read its performance', '/ads'));
  }
  if (hasFeature('governance.enabled')) {
    items.appendChild(row('vote', 'Community governance', 'Elections, nominations and results', '/governance'));
  }
  if (hasFeature('help.enabled')) {
    items.appendChild(row('help', 'Help centre', 'Search the user guide', '/help'));
  }
  if (isAdmin()) {
    items.appendChild(row('gauge', 'Admin console', 'Users, flags, settings, reports', '/admin'));
  }

  list.appendChild(items);
  root.appendChild(list);

  ctx.setHeader({ title: 'You', hidden: true });
  return root;
}

function row(iconName, label, hint, href) {
  const node = el('a', {
    className: 'list__item list__item--button',
    attrs: { href, 'data-link': 'app' },
  });
  node.appendChild(el('span', { className: 'sidebar__icon' }, icon(iconName, { size: 18 })));
  const text = el('div', { className: 'grow' });
  text.appendChild(el('div', { className: 'small strong', text: label }));
  text.appendChild(el('div', { className: 'tiny muted', text: hint }));
  node.appendChild(text);
  node.appendChild(icon('right', { size: 16 }));
  return node;
}
