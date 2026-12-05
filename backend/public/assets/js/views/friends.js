/**
 * Friends: friend list, incoming requests and sent requests.
 */

import { api, ApiError } from '../api.js';
import { forgetFriendRequests, friendRequestCount } from '../social.js';
import {
  avatar,
  clear,
  el,
  emptyState,
  formatRelative,
  icon,
  mount,
  openUserProfile,
  pendingState,
  toast,
  verificationBadge,
} from '../ui.js';

export function render(ctx) {
  const root = el('div', { className: 'view__inner stack' });

  /**
   * Open the conversation with a person.
   *
   * The person is known, the conversation id is not: the server finds the
   * chat that is already there and opens a new one when there is none.
   */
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
    } catch (err) {
      toast((err && err.message) || 'The conversation could not be opened.', { type: 'error' });
    }
  }

  root.appendChild(el('h1', { text: 'Friends' }));

  // Tab switcher
  const TABS = [
    { key: 'friends',  label: 'Friends'  },
    { key: 'requests', label: 'Requests' },
    { key: 'sent',     label: 'Sent'     },
    { key: 'add',      label: 'Add Contact' },
  ];
  let activeTab = 'friends';

  const tabBar  = el('div', { className: 'tabs', attrs: { role: 'tablist' } });
  const tabBody = el('div', { className: 'tab-body' });

  TABS.forEach((tab) => {
    const btn = el('button', {
      className: 'tabs__btn' + (tab.key === activeTab ? ' tabs__btn--active' : ''),
      attrs: { type: 'button', role: 'tab', 'aria-selected': String(tab.key === activeTab) },
      text: tab.label,
      onClick: () => switchTab(tab.key),
    });
    btn.dataset.tabKey = tab.key;
    tabBar.appendChild(btn);
  });

  root.appendChild(tabBar);
  root.appendChild(tabBody);

  /**
   * The number of friend requests that wait for an answer is written on the
   * tab, so the user sees it without opening the screen.
   */
  async function paintRequestCount() {
    const count = await friendRequestCount();
    const button = tabBar.querySelector('[data-tab-key="requests"]');
    if (!button) return;
    const label = button.textContent || 'Requests';
    button.textContent = count > 0 ? 'Requests (' + count + ')' : 'Requests';
    button.setAttribute('aria-label', count > 0 ? count + ' friend requests waiting' : label);
  }
  paintRequestCount();

  function switchTab(key) {
    activeTab = key;
    tabBar.querySelectorAll('.tabs__btn').forEach((btn) => {
      const isActive = btn.dataset.tabKey === key;
      btn.classList.toggle('tabs__btn--active', isActive);
      btn.setAttribute('aria-selected', String(isActive));
    });
    clear(tabBody);
    tabBody.appendChild(el('p', { className: 'small muted', text: 'Loading…' }));
    if (key === 'friends')  loadFriends();
    if (key === 'requests') loadRequests();
    if (key === 'sent')     loadSent();
    if (key === 'add')      loadAddContact();
  }

  /* ------------------------------------------------------------------ */
  /* Friends tab                                                         */
  /* ------------------------------------------------------------------ */
  async function loadFriends() {
    try {
      const { data } = await api.get('/friends', { query: { limit: 50 } });
      const items = (data && data.items) || [];
      mount(tabBody);
      if (!items.length) {
        tabBody.appendChild(emptyState({ icon: 'people', title: 'No friends yet', text: 'Send friend requests and they will appear here.' }));
        return;
      }
      const list = el('div', { className: 'list' });
      items.forEach((friend) => {
        const row = el('div', { className: 'list__item' });
        row.appendChild(avatar({ name: friend.name || friend.username, avatar_url: friend.avatar_url }, { size: 'sm' }));
        const info = el('div', { className: 'grow' });
        const nameRow = el('div', { className: 'row' });
        nameRow.appendChild(el('span', { className: 'strong', text: friend.name || friend.username || 'User' }));
        const badge = verificationBadge(friend.badge_colour);
        if (badge) nameRow.appendChild(badge);
        info.appendChild(nameRow);
        info.appendChild(el('div', { className: 'tiny muted', text: friend.username ? '@' + friend.username : '' }));
        row.appendChild(info);

        const actions = el('div', { className: 'row' });
        // The conversation with this person is found or opened by the
        // server, so the reader never has to know a conversation id.
        actions.appendChild(el('button', {
          className: 'btn btn--sm btn--ghost',
          attrs: { type: 'button', 'aria-label': 'Message ' + (friend.name || friend.username || 'the friend') },
          onClick: () => openConversation(friend.id),
        }, [icon('chat', { size: 16 }), el('span', { text: 'Message' })]));
        actions.appendChild(el('button', {
          className: 'btn btn--sm btn--ghost',
          attrs: { type: 'button', 'aria-label': 'The profile of ' + (friend.name || friend.username || 'the friend') },
          onClick: () => openUserProfile(friend.id),
        }, [icon('profile', { size: 16 }), el('span', { text: 'Profile' })]));
        actions.appendChild(el('button', {
          className: 'btn btn--sm btn--danger',
          attrs: { type: 'button', 'aria-label': 'Remove ' + (friend.name || friend.username || 'the friend') },
          onClick: async () => {
            if (!confirm('Remove ' + (friend.name || 'this person') + ' from your friends?')) return;
            try {
              await api.delete('/friends/' + friend.id);
              toast('Removed from friends.', { type: 'success' });
              switchTab('friends');
            } catch (err) {
              toast((err && err.message) || 'Could not unfriend.', { type: 'error' });
            }
          },
        }, [icon('trash', { size: 16 }), el('span', { text: 'Unfriend' })]));
        row.appendChild(actions);
        list.appendChild(row);
      });
      tabBody.appendChild(list);
    } catch (err) {
      mount(tabBody);
      if (err instanceof ApiError && err.notAvailable) {
        tabBody.appendChild(pendingState({ title: 'Friends not available', text: 'This feature has not been enabled.' }));
        return;
      }
      tabBody.appendChild(emptyState({ icon: 'warning', title: 'Could not load', text: (err && err.message) || 'Please try again.', actionLabel: 'Retry', onAction: () => switchTab('friends') }));
    }
  }

  /* ------------------------------------------------------------------ */
  /* Requests tab                                                        */
  /* ------------------------------------------------------------------ */
  async function loadRequests() {
    try {
      const { data } = await api.get('/friends/requests');
      const items = (data && data.items) || [];
      mount(tabBody);
      if (!items.length) {
        tabBody.appendChild(emptyState({ icon: 'people', title: 'No pending requests', text: 'When someone sends you a friend request it will appear here.' }));
        return;
      }
      const list = el('div', { className: 'list' });
      items.forEach((req) => {
        const row = el('div', { className: 'list__item' });
        row.appendChild(avatar({ name: req.name || req.username, avatar_url: req.avatar_url }, { size: 'sm' }));
        const info = el('div', { className: 'grow' });
        info.appendChild(el('div', { className: 'strong', text: req.name || req.username || 'User' }));
        if (req.message) info.appendChild(el('div', { className: 'small muted', text: req.message }));
        info.appendChild(el('div', { className: 'tiny muted', text: formatRelative(req.created_at) }));
        row.appendChild(info);

        const actions = el('div', { className: 'row' });
        actions.appendChild(el('button', {
          className: 'btn btn--sm btn--primary',
          attrs: { type: 'button' },
          text: 'Accept',
          onClick: async () => {
            try {
              await api.post('/friends/requests/' + (req.id || req.invited_by) + '/accept', {});
              toast('Friend request accepted.', { type: 'success' });
              forgetFriendRequests();
              paintRequestCount();
              switchTab('requests');
            } catch (err) {
              toast((err && err.message) || 'Could not accept.', { type: 'error' });
            }
          },
        }));
        actions.appendChild(el('button', {
          className: 'btn btn--sm btn--ghost',
          attrs: { type: 'button' },
          text: 'Decline',
          onClick: async () => {
            try {
              await api.post('/friends/requests/' + (req.id || req.invited_by) + '/decline', {});
              toast('Request declined.', { type: 'success' });
              forgetFriendRequests();
              paintRequestCount();
              switchTab('requests');
            } catch (err) {
              toast((err && err.message) || 'Could not decline.', { type: 'error' });
            }
          },
        }));
        row.appendChild(actions);
        list.appendChild(row);
      });
      tabBody.appendChild(list);
    } catch (err) {
      mount(tabBody);
      tabBody.appendChild(emptyState({ icon: 'warning', title: 'Could not load', text: (err && err.message) || 'Please try again.', actionLabel: 'Retry', onAction: () => switchTab('requests') }));
    }
  }

  /* ------------------------------------------------------------------ */
  /* Sent tab                                                            */
  /* ------------------------------------------------------------------ */
  async function loadSent() {
    try {
      const { data } = await api.get('/friends/requests/sent');
      const items = (data && data.items) || [];
      mount(tabBody);
      if (!items.length) {
        tabBody.appendChild(emptyState({ icon: 'people', title: 'No sent requests', text: 'Your outgoing friend requests will appear here.' }));
        return;
      }
      const list = el('div', { className: 'list' });
      items.forEach((req) => {
        const row = el('div', { className: 'list__item' });
        row.appendChild(avatar({ name: req.name || req.username, avatar_url: req.avatar_url }, { size: 'sm' }));
        const info = el('div', { className: 'grow' });
        info.appendChild(el('div', { className: 'strong', text: req.name || req.username || 'User' }));
        if (req.message) info.appendChild(el('div', { className: 'small muted', text: req.message }));
        info.appendChild(el('div', { className: 'tiny muted', text: formatRelative(req.created_at) }));
        row.appendChild(info);

        row.appendChild(el('button', {
          className: 'btn btn--sm btn--ghost',
          attrs: { type: 'button' },
          text: 'Cancel',
          onClick: async () => {
            try {
              // The request id for cancel is the other user's id (params.id)
              const otherId = req.other_user_id || (req.id);
              await api.delete('/friends/requests/' + otherId);
              toast('Request cancelled.', { type: 'success' });
              switchTab('sent');
            } catch (err) {
              toast((err && err.message) || 'Could not cancel.', { type: 'error' });
            }
          },
        }));
        list.appendChild(row);
      });
      tabBody.appendChild(list);
    } catch (err) {
      mount(tabBody);
      tabBody.appendChild(emptyState({ icon: 'warning', title: 'Could not load', text: (err && err.message) || 'Please try again.', actionLabel: 'Retry', onAction: () => switchTab('sent') }));
    }
  }

  /* ------------------------------------------------------------------ */
  /* Add Contact tab                                                    */
  /* ------------------------------------------------------------------ */
  async function loadAddContact() {
    let searchResults = [];
    let searchQuery = '';

    mount(tabBody);

    const searchWrap = el('div', { className: 'row row--between' });
    const searchInput = el('input', {
      attrs: {
        type: 'search',
        placeholder: 'Search by name or username…',
        'aria-label': 'Search users to add as contact',
      },
      className: 'input input--sm grow',
      onInput: (e) => {
        searchQuery = e.target.value.trim();
        if (searchQuery.length >= 2) {
          runSearch();
        } else {
          searchResults = [];
          renderResults();
        }
      },
    });
    searchWrap.appendChild(searchInput);
    tabBody.appendChild(searchWrap);

    const resultsWrap = el('div', { className: 'stack' });
    tabBody.appendChild(resultsWrap);

    async function runSearch() {
      try {
        const { data } = await api.get('/users', { query: { q: searchQuery, limit: 25 } });
        searchResults = (data && data.items) || [];
        renderResults();
      } catch (err) {
        if (err instanceof ApiError && err.notAvailable) {
          resultsWrap.appendChild(pendingState({ title: 'User search is not available.' }));
          return;
        }
        resultsWrap.appendChild(emptyState({ icon: 'warning', title: 'Search failed', text: (err && err.message) || 'Please try again.' }));
      }
    }

    function renderResults() {
      clear(resultsWrap);
      if (!searchQuery) {
        resultsWrap.appendChild(el('p', { className: 'small muted', text: 'Type a name or username to find people.' }));
        return;
      }
      if (!searchResults.length) {
        resultsWrap.appendChild(emptyState({ icon: 'people', title: 'No results', text: 'No matching users found.' }));
        return;
      }
      const list = el('div', { className: 'list' });
      searchResults.forEach((user) => {
        const alreadyContact = user.is_contact;
        const row = el('div', { className: 'list__item row row--between' });
        row.appendChild(avatar({ name: user.name || user.username, avatar_url: user.avatar_url }, { size: 'sm' }));
        const info = el('div', { className: 'grow' });
        info.appendChild(el('div', { className: 'strong', text: user.name || user.username || 'User' }));
        if (user.username) info.appendChild(el('div', { className: 'tiny muted', text: '@' + user.username }));
        row.appendChild(info);
        if (alreadyContact) {
          row.appendChild(el('span', { className: 'small muted', text: 'Already a contact' }));
        } else {
          row.appendChild(el('button', {
            className: 'btn btn--sm btn--primary',
            attrs: { type: 'button' },
            text: 'Add Friend',
            onClick: async () => {
              try {
                await api.post('/users/' + user.id + '/contact', {});
                toast('Friend request sent.', { type: 'success' });
                runSearch();
              } catch (err) {
                toast((err && err.message) || 'Could not send request.', { type: 'error' });
              }
            },
          }));
        }
        list.appendChild(row);
      });
      resultsWrap.appendChild(list);
    }
  }

  if (ctx && ctx.setHeader) ctx.setHeader({ title: 'Friends' });

  // Load initial tab
  switchTab('friends');

  return root;
}
