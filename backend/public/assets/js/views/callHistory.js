/**
 * Call history: every call the reader took part in.
 *
 * The list shows who called, whether the call was taken, and how long it
 * lasted. A missed call is marked, because "who called me and did not pick
 * up" is the question people ask most.
 */

import { api, ApiError } from '../api.js';
import {
  avatar,
  el,
  emptyState,
  formatRelative,
  icon,
  mount,
  openUserProfile,
  pendingState,
} from '../ui.js';

/** How a call ended, in words. */
function outcome(call) {
  switch (String(call.status || '')) {
    case 'answered':
    case 'completed':
      return { label: 'Call ended', tone: '' };
    case 'missed':
      return { label: 'Missed', tone: 'callrow__outcome--missed' };
    case 'rejected':
      return { label: 'Refused', tone: 'callrow__outcome--missed' };
    case 'cancelled':
      return { label: 'Cancelled', tone: 'callrow__outcome--missed' };
    case 'busy':
      return { label: 'Busy', tone: 'callrow__outcome--missed' };
    case 'timed_out':
      return { label: 'No answer', tone: 'callrow__outcome--missed' };
    default:
      return { label: 'Calling…', tone: '' };
  }
}

/** The length of a call in words. */
function duration(seconds) {
  const total = Number(seconds || 0);
  if (total <= 0) return '';
  const minutes = Math.floor(total / 60);
  const rest = total % 60;
  if (minutes <= 0) return rest + 's';
  return minutes + 'm ' + String(rest).padStart(2, '0') + 's';
}

export function render(ctx) {
  const root = el('div', { className: 'view__inner stack' });
  root.appendChild(el('h1', { className: 'row', text: 'Call history' }));
  const body = el('div', { className: 'stack' });
  root.appendChild(body);

  body.appendChild(pendingState({ title: 'Loading the calls…', text: '' }));

  api.get('/calls/history', { query: { limit: 50 } })
    .then(({ data }) => {
      const items = (data && data.items) || [];
      mount(body);

      if (!items.length) {
        body.appendChild(emptyState({
          title: 'No calls yet',
          text: 'The calls you take part in are listed here.',
        }));
        return;
      }

      const list = el('div', { className: 'stack' });
      items.forEach((call) => {
        const peer = call.peer || {};
        const incoming = String(call.direction || '') === 'incoming';
        const state = outcome(call);

        const row = el('button', {
          className: 'callrow',
          attrs: { type: 'button' },
          onClick: () => {
            if (peer.id) openUserProfile(peer.id);
          },
        }, [
          el('span', { className: 'callrow__icon ' + (incoming ? 'callrow__icon--in' : 'callrow__icon--out') },
            icon(incoming ? 'phone' : 'phone', { size: 16 })),
          avatar({
            name: peer.name || peer.username || '?',
            avatar_url: peer.avatar_url,
          }, { size: 'sm' }),
          el('span', { className: 'grow' }, [
            el('span', { className: 'strong', text: peer.name || peer.username || 'Unknown caller' }),
            el('span', { className: 'tiny muted', text: (incoming ? 'Incoming ' : 'Outgoing ') + (call.type === 'video' ? 'video' : 'voice') + ' · ' + formatRelative(call.created_at) }),
          ]),
          el('span', { className: 'callrow__outcome ' + state.tone, text: state.label }),
          duration(call.duration_seconds)
            ? el('span', { className: 'tiny muted', text: duration(call.duration_seconds) })
            : null,
        ]);
        list.appendChild(row);
      });
      body.appendChild(list);
    })
    .catch((error) => {
      mount(body);
      if (error instanceof ApiError && error.notAvailable) {
        body.appendChild(emptyState({
          title: 'Calls are not available yet',
          text: 'The calling service has not been released on this server.',
        }));
        return;
      }
      body.appendChild(emptyState({
        title: 'The calls could not be loaded',
        text: (error && error.message) || '',
      }));
    });

  return root;
}
