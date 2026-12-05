/**
 * Chats: the conversation list and the conversation pane.
 *
 * Polling rules implemented here:
 *   - every 2 s while the tab is visible and the user is active;
 *   - every 6 s while the tab is hidden or the user is idle;
 *   - completely stopped once the tab has been hidden for more than 60 s,
 *     resumed as soon as the tab becomes visible again;
 *   - in-flight requests are aborted when the user switches conversation.
 */

import { api, ApiError } from '../api.js';
import { decryptMessage, deviceKeyIsPublished, encryptText, publishDeviceKey, sharedKeyFor } from '../e2e.js';
import { FORMAT_ACTIONS, applyFormatToTextarea, renderFormatted, stripFormatting } from '../format.js';
import { resolveMediaUrl } from '../media.js';
import { navigate } from '../router.js';
import {
  appendMessages,
  currentUserId,
  emit,
  hasFeature,
  messagesFor,
  saveConversationSnapshot,
  setConversations,
  setTyping,
  store,
  upsertConversation,
} from '../store.js';
import {
  avatar,
  clear,
  coinAmount,
  confirmDialog,
  debounce,
  el,
  emptyState,
  formatDayDivider,
  formatRelative,
  formatTime,
  icon,
  iconButton,
  mount,
  openFormSheet,
  openModal,
  openSheet,
  openUserProfile,
  pendingState,
  shieldButton,
  skeletonRows,
  toast,
  verificationBadge,
} from '../ui.js';

const POLL_FAST = 2000;
const POLL_SLOW = 6000;
const IDLE_AFTER_MS = 45000;
const HIDE_STOP_AFTER_MS = 60000;

const REACTION_EMOJI = ['👍', '❤️', '😂', '😮', '😢', '🙏'];

/* ------------------------------------------------------------------ */
/* local draft persistence                                            */
/* ------------------------------------------------------------------ */
const DRAFT_KEY_PREFIX = 'jiso.draft.';

function getDraftKey(conversationId) {
  return DRAFT_KEY_PREFIX + conversationId;
}

function saveDraft(conversationId, draft) {
  if (!conversationId) return;
  try {
    localStorage.setItem(getDraftKey(conversationId), JSON.stringify({
      body: draft.body || '',
      replyToId: draft.replyToId || null,
      updatedAt: Date.now(),
    }));
  } catch (_) { /* quota or private mode */ }
}

function loadDraft(conversationId) {
  if (!conversationId) return null;
  try {
    const raw = localStorage.getItem(getDraftKey(conversationId));
    if (!raw) return null;
    const parsed = JSON.parse(raw);
    if (!parsed || typeof parsed !== 'object') return null;
    return {
      body: parsed.body || '',
      replyToId: parsed.replyToId || null,
      updatedAt: parsed.updatedAt || 0,
    };
  } catch (_) {
    return null;
  }
}

function clearDraft(conversationId) {
  if (!conversationId) return;
  try { localStorage.removeItem(getDraftKey(conversationId)); } catch (_) { /* ignore */ }
}

const saveDraftDebounced = debounce(async (conversationId, draft) => {
  saveDraft(conversationId, draft);
  await syncDraftToServer(conversationId, draft);
}, 500);

/* ------------------------------------------------------------------ */
/* server draft sync (multi-device)                                   */
/* ------------------------------------------------------------------ */

async function syncDraftToServer(conversationId, draft) {
  if (!conversationId || !hasFeature('chat.drafts')) return;
  try {
    await api.put('/conversations/' + conversationId + '/draft', {
      body: draft.body || '',
      updated_at: draft.updatedAt || Date.now(),
    });
  } catch (_) { /* sync failed, keep local */ }
}

async function fetchServerDraft(conversationId) {
  if (!conversationId || !hasFeature('chat.drafts')) return null;
  try {
    const { data } = await api.get('/conversations/' + conversationId + '/draft');
    const draft = data && data.draft;
    if (!draft) return null;
    return {
      body: draft.body || '',
      replyToId: null, // server doesn't store replyToId yet
      updatedAt: draft.updated_at ? new Date(draft.updated_at).getTime() : 0,
    };
  } catch (_) {
    return null;
  }
}

async function clearServerDraft(conversationId) {
  if (!conversationId || !hasFeature('chat.drafts')) return;
  try {
    await api.del('/conversations/' + conversationId + '/draft');
  } catch (_) { /* ignore */ }
}

/* ------------------------------------------------------------------ */
/* helpers                                                            */
/* ------------------------------------------------------------------ */

/** Normalise the many shapes a reaction list can arrive in. */
export function reactionList(message) {
  const raw = message && message.reactions;
  if (!raw) return [];
  const me = currentUserId();
  // The server sends one row per person, so the same emoji is gathered into
  // one chip with a counter.
  const groups = new Map();
  const add = (emoji, mine) => {
    if (!groups.has(emoji)) groups.set(emoji, { emoji, count: 0, mine: false });
    const group = groups.get(emoji);
    group.count += 1;
    if (mine) group.mine = true;
  };

  if (Array.isArray(raw)) {
    raw.forEach((entry) => {
      if (typeof entry === 'string') {
        add(entry, false);
        return;
      }
      const emoji = entry.reaction || entry.emoji || '👍';
      const mine = !!(entry.is_mine || entry.mine || (me && Number(entry.user_id) === me));
      const count = Number(entry.count || 0);
      if (count > 1) {
        // A grouped entry: the count says how many people used it.
        for (let i = 0; i < count; i += 1) add(emoji, mine && i === 0);
        return;
      }
      add(emoji, mine);
    });
  } else if (typeof raw === 'object') {
    Object.keys(raw).forEach((emoji) => {
      const value = raw[emoji];
      const count = Number((value && value.count) ? value.count : value) || 1;
      const mine = !!(value && (value.is_mine || value.mine));
      for (let i = 0; i < count; i += 1) add(emoji, mine && i === 0);
    });
  }
  return Array.from(groups.values());
}

/** sent / delivered / read tick state. */
export function tickState(message) {
  if (!message) return 'sent';
  if (message.deleted_at) return 'sent';
  const receipts = message.receipts;
  if (Array.isArray(receipts) && receipts.length) {
    const mine = receipts.find((receipt) => Number(receipt.user_id) === currentUserId()) || receipts[0];
    if (mine.read_at) return 'read';
    if (mine.delivered_at) return 'delivered';
    return 'sent';
  }
  const status = message.status || message.receipt_status || message.state;
  if (status === 'read') return 'read';
  if (status === 'delivered') return 'delivered';
  if (message.read_at) return 'read';
  if (message.delivered_at) return 'delivered';
  return 'sent';
}

function senderName(message) {
  const sender = message.sender || message.sender_user || message.from;
  if (sender) return sender.name || sender.display_name || sender.username || 'Unknown';
  return message.sender_name || message.from_name || '';
}

/* ------------------------------------------------------------------ */
/* media                                                              */
/* ------------------------------------------------------------------ */

/* ------------------------------------------------------------------ */
/* shared message actions                                             */
/* ------------------------------------------------------------------ */

/** Report a user (scam, harassment, ...). */
export async function reportUser(userId, options = {}) {
  if (!hasFeature('reports.enabled')) {
    toast('Reporting is not available on your account.', { type: 'error' });
    return false;
  }
  const category = options.category || 'scam';
  try {
    await api.post('/reports', {
      target_type: 'user',
      target_id: Number(userId),
      category,
      details: options.details || '',
    });
    toast('Thanks - our moderators will look into it.', { type: 'success' });
    return true;
  } catch (error) {
    if (error instanceof ApiError && error.notAvailable) {
      toast('Reporting is not available yet.', { type: 'error' });
      return false;
    }
    toast((error && error.message) || 'The report could not be sent.', { type: 'error' });
    return false;
  }
}

/**
 * The "first shared by @user" notice for duplicated media.
 * Offers: view the original, share the reference, upload anyway.
 */
export async function showDuplicateNotice(duplicate, handlers = {}) {
  const data = duplicate || {};
  const owner = data.first_shared_by || data.user || data.shared_by || data.owner || {};
  const ownerName = owner.name || owner.username || owner.display_name || 'another member';
  const handle = owner.username ? '@' + owner.username : ownerName;
  const originalId = data.original_media_id || data.media_id || data.id;

  const result = await openSheet({
    title: 'Shared before',
    body: el('div', { className: 'stack' }, [
      el('p', { className: 'small', text: 'This was first shared by ' + handle + '. Publishing it again may look like you are passing their work off as your own.' }),
      data.sha256 || data.fingerprint
        ? el('p', { className: 'tiny faint', text: 'Fingerprint: ' + String(data.sha256 || data.fingerprint).slice(0, 24) + '…' })
        : null,
    ]),
    actions: [
      {
        label: 'View original',
        icon: 'eye',
        onClick: async () => {
          if (handlers.onViewOriginal) await handlers.onViewOriginal(originalId, data);
          return 'view';
        },
      },
      {
        label: 'Share the original reference',
        icon: 'share',
        onClick: async () => {
          if (handlers.onShareReference) await handlers.onShareReference(originalId, data);
          return 'share';
        },
      },
      {
        label: 'Upload anyway',
        icon: 'upload',
        onClick: async () => {
          if (handlers.onUploadAnyway) await handlers.onUploadAnyway();
          return 'upload';
        },
      },
      { label: 'Cancel', value: null },
    ],
  });
  return result;
}

/* ------------------------------------------------------------------ */
/* view                                                               */
/* ------------------------------------------------------------------ */
export function render(ctx) {
  const root = el('div', { className: 'chats' });

  const state = {
    activeId: ctx.params.id || null,
    controller: null,
    timer: null,
    hiddenAt: null,
    lastInteraction: Date.now(),
    lastId: null,
    replyTo: null,
    replyToId: null,
    typingUsers: [],
    activeIsGroup: false,
    typingSentAt: 0,
    scrollAway: false,
    pendingScroll: false,
    pendingJump: null,
    listTicks: 0,
    messages: [],
    sosEvent: null,
    sosTicks: 0,
  };

  /* --- left: conversation list ------------------------------------- */
  const listPane = el('div', { className: 'chats__list' });
  const listHead = el('div', { className: 'chats__listhead' });
  listHead.appendChild(el('h1', { className: 'grow', text: 'Chats' }));
  const listActions = el('div', { className: 'row' });
  if (hasFeature('calls.history')) {
    listActions.appendChild(iconButton('phone', 'Call history', () => navigate('/calls')));
  }
  if (hasFeature('chat.search')) {
    listActions.appendChild(iconButton('search', 'Search messages', openSearch));
  }
  listActions.appendChild(iconButton('plus', 'Start a new chat', startNewChat));
  listHead.appendChild(listActions);
  listPane.appendChild(listHead);

  let searchBox = null;
  let searchInput = null;
  if (hasFeature('chat.search')) {
    searchBox = el('div', { className: 'chats__search' });
    const search = el('div', { className: 'searchbar' });
    search.appendChild(el('span', { className: 'searchbar__icon' }, icon('search', { size: 16 })));
    searchInput = el('input', {
      className: 'input input--search',
      attrs: { type: 'search', placeholder: 'Search messages', 'aria-label': 'Search messages' },
    });
    searchInput.addEventListener('input', debounce(() => runSearch(searchInput.value.trim()), 350));
    search.appendChild(searchInput);
    searchBox.appendChild(search);
    listPane.appendChild(searchBox);
  }

  /** Focus the search field (or open it when it is not on screen). */
  function openSearch() {
    if (searchInput) {
      searchInput.focus();
      searchInput.scrollIntoView({ block: 'nearest' });
    }
  }

  const listBody = el('div', { className: 'chats__listbody' });
  listPane.appendChild(listBody);

  /* --- right: conversation pane ------------------------------------ */
  const pane = el('div', { className: 'chats__pane' });
  const chatHead = el('div', { className: 'chathead' });
  const msgs = el('div', { className: 'msgs' });
  // The emergency of this conversation, pinned to the top of the thread.
  const sosPin = el('div', { className: 'msgs__sos' });
  const msgsInner = el('div', { className: 'msgs__inner' });
  msgs.appendChild(sosPin);
  msgs.appendChild(msgsInner);
  const typingRow = el('div', { className: 'typing', attrs: { 'aria-live': 'polite' } });
  const composer = el('div', { className: 'composer' });

  // The reference of the message that is replied to. It is a row of its
  // own, above the text box, so the text box keeps its full width.
  const replyBar = el('div', { className: 'composer__reply hidden' });
  // The formatting tools of the text box (bold, italic, heading, ...).
  const formatBar = el('div', { className: 'composer__format hidden' });

  const scrollBtn = el('button', {
    className: 'scrollbtn',
    attrs: { type: 'button', 'aria-label': 'Scroll to the newest message' },
    onClick: () => scrollToBottom(true),
  });
  scrollBtn.appendChild(icon('down', { size: 18 }));

  pane.appendChild(chatHead);
  pane.appendChild(msgs);
  pane.appendChild(typingRow);
  pane.appendChild(replyBar);
  pane.appendChild(formatBar);
  pane.appendChild(composer);
  pane.appendChild(scrollBtn);

  root.appendChild(listPane);
  root.appendChild(pane);

  /* --- helpers ----------------------------------------------------- */
  function scrollToBottom(force) {
    const nearBottom = msgs.scrollHeight - msgs.scrollTop - msgs.clientHeight < 120;
    if (!force && !nearBottom) {
      state.scrollAway = true;
      updateScrollButton();
      return;
    }
    msgs.scrollTop = msgs.scrollHeight;
    state.scrollAway = false;
    updateScrollButton();
  }

  function updateScrollButton() {
    scrollBtn.dataset.show = state.scrollAway ? 'true' : 'false';
  }

  msgs.addEventListener('scroll', () => {
    const nearBottom = msgs.scrollHeight - msgs.scrollTop - msgs.clientHeight < 120;
    state.scrollAway = !nearBottom;
    updateScrollButton();
  });

  function isIdle() {
    return Date.now() - state.lastInteraction > IDLE_AFTER_MS;
  }

  function touchInteraction() {
    state.lastInteraction = Date.now();
  }

  /* --- conversation list ------------------------------------------- */
  function conversationButton(conversation) {
    const button = el('button', {
      className: 'convo',
      attrs: {
        type: 'button',
        'aria-current': String(String(conversation.id) === String(state.activeId)),
      },
      onClick: () => openConversation(conversation.id),
    });

    const other = conversation.other_user || {};
    button.appendChild(avatar({
      name: conversation.title || other.name || other.username || '?',
      avatar_url: conversation.avatar_url || other.avatar_url,
    }));

    const body = el('div', { className: 'convo__body' });
    const top = el('div', { className: 'convo__top' });
    top.appendChild(el('span', { className: 'convo__name', text: conversation.title || other.name || other.username || 'Conversation' }));

    // A group is a group - the list says so.
    if (conversation.type === 'group') {
      top.appendChild(el('span', { className: 'chip chip--sm', text: 'Group' }));
    }

    // The encryption indicator: green for a 1-on-1 chat, amber for the rest.
    const encryption = conversation.encryption || {};
    if (encryption.e2e) {
      top.appendChild(el('span', { className: 'chip chip--sm chip--success', text: 'E2E' }));
    } else {
      top.appendChild(el('span', {
        className: 'chip chip--sm chip--warning',
        text: 'not E2E',
        attrs: { title: 'This chat is not end-to-end encrypted.' },
      }));
    }

    // A mention that has not been read yet is marked with an @ sign. The
    // sign goes away as soon as the conversation is opened and read.
    if (conversation.has_mention) {
      top.appendChild(el('span', {
        className: 'convo__mention',
        text: '@',
        attrs: { title: 'You were mentioned', 'aria-label': 'You were mentioned' },
      }));
    }

    top.appendChild(el('span', { className: 'convo__time', text: formatRelative(conversation.last_activity_at) }));
    body.appendChild(top);

    const preview = el('div', { className: 'convo__preview' });
    const last = conversation.last_message || {};
    const previewText = typeof last === 'string' ? last : (last.body || last.text || '');
    const encryptedLast = !previewText && typeof last === 'object' && !!last.e2e;
    preview.appendChild(el('span', {
      className: 'truncate',
      text: previewText || (encryptedLast ? 'Encrypted message' : 'No messages yet'),
    }));
    if (Number(conversation.unread_count || 0) > 0) {
      preview.appendChild(el('span', { className: 'badge convo__unread', text: String(conversation.unread_count) }));
    }
    body.appendChild(preview);
    button.appendChild(body);

    if (conversation.pinned) {
      button.appendChild(el('span', { className: 'convo__pin', attrs: { 'aria-label': 'Pinned' } }, icon('pin', { size: 14 })));
    }
    return button;
  }

  function paintList() {
    const conversations = store.conversations.slice().sort((a, b) => {
      if (!!a.pinned !== !!b.pinned) return a.pinned ? -1 : 1;
      return String(b.last_activity_at || '').localeCompare(String(a.last_activity_at || ''));
    });

    clear(listBody);
    if (!conversations.length) {
      listBody.appendChild(emptyState({
        icon: 'chat',
        title: 'No conversations yet',
        text: 'Start a chat and it will show up here.',
        actionLabel: 'Start a new chat',
        onAction: startNewChat,
      }));
      return;
    }

    const pinned = conversations.filter((conversation) => conversation.pinned);
    const rest = conversations.filter((conversation) => !conversation.pinned);

    if (pinned.length) {
      listBody.appendChild(el('div', { className: 'section-title' }, [
        el('span', { text: 'Pinned' }),
      ]));
      pinned.forEach((conversation) => listBody.appendChild(conversationButton(conversation)));
    }
    if (rest.length) {
      if (pinned.length) listBody.appendChild(el('div', { className: 'section-title' }, [el('span', { text: 'All chats' })]));
      rest.forEach((conversation) => listBody.appendChild(conversationButton(conversation)));
    }
  }

  /* --- loading the list -------------------------------------------- */
  let listLoading = false;
  async function loadConversations() {
    if (listLoading) return;
    listLoading = true;
    if (!store.conversations.length) listBody.appendChild(skeletonRows(6));
    try {
      const { data } = await api.get('/conversations', { query: { archived: 0 } });
      const items = (data && data.items) || [];
      setConversations(items);
      paintList();
      // Read the encrypted last messages in the background so the list shows
      // a real preview instead of "Encrypted message".
      if (await hydratePreviews(items)) paintList();
    } catch (error) {
      clear(listBody);
      if (error instanceof ApiError && error.notAvailable) {
        listBody.appendChild(pendingState({
          title: 'Chats are not available yet',
          text: 'The messaging service has not been released on this server yet. Your app still works - everything else is unaffected.',
        }));
        return;
      }
      if (error instanceof ApiError && error.isOffline) {
        listBody.appendChild(emptyState({
          icon: 'clock',
          title: 'You are offline',
          text: 'Showing the conversations you opened last.',
        }));
        const cached = store.cachedConversations || [];
        cached.forEach((conversation) => listBody.appendChild(conversationButton(conversation)));
        return;
      }
      listBody.appendChild(emptyState({
        icon: 'warning',
        title: 'Could not load your chats',
        text: (error && error.message) || 'Please try again.',
        actionLabel: 'Try again',
        onAction: loadConversations,
      }));
    } finally {
      listLoading = false;
    }
  }

  /* --- conversation pane ------------------------------------------- */
  function conversationById(id) {
    return store.conversations.find((conversation) => String(conversation.id) === String(id)) || null;
  }

  /**
   * The other person of a 1-on-1 chat, or null for a group. The id is
   * needed for the shared encryption key and for the profile link.
   */
  function peerIdFor(conversationId) {
    const conversation = conversationById(conversationId);
    if (!conversation || conversation.type === 'group') return null;
    const other = conversation.other_user || {};
    const id = Number(other.id || other.user_id || 0);
    if (id > 0) return id;
    const me = Number(currentUserId() || 0);
    const participants = conversation.participants || [];
    const peer = participants.find((entry) => Number(entry.id) !== me);
    return peer ? Number(peer.id) : null;
  }

  /**
   * Send a message. When the contact published an encryption key the text is
   * encrypted on this device and the server only ever sees the ciphertext.
   */
  async function postMessage(conversationId, payload) {
    const peerId = peerIdFor(conversationId);
    if (peerId && payload && typeof payload.body === 'string' && payload.body !== '') {
      const encrypted = await encryptText(peerId, payload.body);
      if (encrypted) {
        const encryptedPayload = { ...payload };
        delete encryptedPayload.body;
        encryptedPayload.e2e = true;
        encryptedPayload.body_ciphertext = encrypted.body_ciphertext;
        encryptedPayload.nonce = encrypted.nonce;
        encryptedPayload.meta = { ...(payload.meta || {}), alg: 'AES-GCM-256' };
        return api.post('/conversations/' + conversationId + '/messages', encryptedPayload);
      }
    }
    return api.post('/conversations/' + conversationId + '/messages', payload);
  }

  /** Read the encrypted messages of a conversation. */
  async function hydrateMessages(conversationId, messages) {
    const peerId = peerIdFor(conversationId);
    if (!peerId) return messages;
    const encrypted = (messages || []).filter((message) => message && message.e2e);
    if (!encrypted.length) return messages;
    await Promise.all(encrypted.map(async (message) => {
      const plain = await decryptMessage(peerId, message);
      if (plain !== null && plain !== undefined) {
        message.body = plain;
        message.decrypted = true;
      }
    }));
    return messages;
  }

  /** Read the last message of every 1-on-1 chat so the list shows a preview. */
  async function hydratePreviews(conversations) {
    const pending = (conversations || []).filter((conversation) => {
      if (!conversation || conversation.type === 'group') return false;
      const last = conversation.last_message || {};
      return !!(last && last.e2e && !last.body);
    });
    if (!pending.length) return false;

    let changed = false;
    await Promise.all(pending.map(async (conversation) => {
      const peerId = peerIdFor(conversation.id);
      if (!peerId) return;
      const plain = await decryptMessage(peerId, conversation.last_message);
      if (plain) {
        conversation.last_message.body = plain;
        changed = true;
      }
    }));
    return changed;
  }

  /**
   * Make the encryption label honest.
   *
   * A 1-on-1 chat is encrypted on this device when the contact published a
   * key. When the contact has not done that yet, the label says so and
   * waits for them - the key of this device is published by the app itself.
   */
  async function refreshEncryptionChip(conversation, chip, shield) {
    const peerId = peerIdFor(conversation.id);
    const peer = conversation.other_user || {};
    const peerName = peer.name || peer.username || 'your contact';

    if (!peerId || !conversation.encryption || !conversation.encryption.e2e) {
      // A group chat is never end-to-end encrypted.
      chip.className = 'chip chip--sm chip--warning';
      chip.textContent = 'Not end-to-end encrypted';
      chip.title = 'Group chats and broadcasts are not end-to-end encrypted.';
      return;
    }

    let key = null;
    try {
      key = await sharedKeyFor(peerId);
    } catch (_) {
      key = null;
    }
    if (key) {
      chip.className = 'chip chip--sm chip--success';
      chip.textContent = 'End-to-end encrypted';
      chip.title = 'The text is encrypted on this device. The server only stores ciphertext.';
      chip.disabled = false;
      return;
    }

    // The contact has no key yet. Our own key is published by the app the
    // moment we sign in, so there is nothing left for the reader to do.
    const published = await deviceKeyIsPublished();
    chip.className = 'chip chip--sm chip--warning';
    if (!published) {
      chip.textContent = 'Set up encryption';
      chip.title = 'Publish the encryption key of this device.';
      chip.disabled = false;
      chip.onclick = async () => {
        await publishDeviceKey();
        refreshEncryptionChip(conversation, chip, shield);
      };
    } else {
      chip.textContent = 'Waiting for ' + peerName;
      chip.title = peerName + ' has not published an encryption key yet, so the messages travel in the clear until they do.';
      chip.disabled = true;
    }
    if (shield) {
      // The shield must not promise more than the chat can deliver.
      shield.setAttribute('data-level', 'transport');
      shield.setAttribute('title', 'Encryption is not set up yet');
      shield.setAttribute('aria-label', 'Encryption status: waiting for ' + peerName);
    }
  }

  function paintChatHead(conversation) {
    clear(chatHead);
    if (!conversation) {
      chatHead.appendChild(el('div', { className: 'grow muted small', text: 'Select a conversation to start reading' }));
      return;
    }
    const other = conversation.other_user || {};
    chatHead.appendChild(iconButton('back', 'Back to the chat list', () => {
      window.history.pushState({}, '', '/chats');
      openConversation(null);
    }, { className: 'chats__back' }));

    const otherUserId = other.id || other.user_id || null;
    const isDirect = conversation.type !== 'group';

    const avatarEl = avatar({
      name: conversation.title || other.name || other.username || '?',
      avatar_url: conversation.avatar_url || other.avatar_url,
      size: 'sm',
    });
    if (isDirect && otherUserId) {
      avatarEl.style.cursor = 'pointer';
      avatarEl.addEventListener('click', () => openUserProfile(otherUserId));
    }
    chatHead.appendChild(avatarEl);

    const titles = el('div', { className: 'grow' });
    const nameRow = el('div', { className: 'row chathead__name-row' });
    if (isDirect && otherUserId) {
      const nameBtn = el('button', {
        className: 'chathead__name btn-reset link-btn',
        attrs: { type: 'button' },
        text: conversation.title || other.name || other.username || 'Conversation',
        onClick: () => openUserProfile(otherUserId),
      });
      nameRow.appendChild(nameBtn);
      const chatBadge = verificationBadge(other.badge_colour);
      if (chatBadge) nameRow.appendChild(chatBadge);
    } else {
      nameRow.appendChild(el('div', { className: 'chathead__name', text: conversation.title || other.name || other.username || 'Conversation' }));
    }
    titles.appendChild(nameRow);

    // The readable encryption state. The shield button next to it opens the
    // details, this label says the plain truth.
    const encryption = conversation.encryption || {};
    const statusRow = el('div', { className: 'chathead__status row row--wrap' });
    let encryptionChip = null;
    if (encryption.e2e) {
      // A button, so the reader can set the encryption up when this device
      // has not published its key yet.
      encryptionChip = el('button', {
        className: 'chip chip--sm chip--success',
        attrs: { type: 'button' },
        text: 'End-to-end encrypted',
      });
      statusRow.appendChild(encryptionChip);
    } else {
      encryptionChip = el('span', {
        className: 'chip chip--sm chip--warning',
        text: 'Not end-to-end encrypted',
        attrs: { title: 'Group chats and broadcasts are not end-to-end encrypted.' },
      });
      statusRow.appendChild(encryptionChip);
    }
    if (conversation.type === 'group') {
      statusRow.appendChild(el('span', { className: 'chip chip--sm', text: 'Group chat' }));
    }
    // The shield colour comes from the server (GET /encryption/status).
    const context = conversation.type === 'group' ? 'group_chat' : 'direct_chat';
    const shield = shieldButton(context, { size: 'sm' });

    chatHead.appendChild(titles);
    // The status row is a direct child of the header so it can take the
    // full width on its own line.
    chatHead.appendChild(statusRow);
    // The shield may only promise encryption when the contact published a
    // key and the messages really are encrypted on this device.
    if (encryptionChip) refreshEncryptionChip(conversation, encryptionChip, shield);
    chatHead.appendChild(shield);

    if (hasFeature('calls.audio') || hasFeature('calls.video')) {
      chatHead.appendChild(iconButton('phone', 'Start a call', () => startCall(conversation)));
    }
    chatHead.appendChild(iconButton('more', 'More actions', () => openConversationMenu(conversation)));
  }

  function messageNode(message) {
    const mine = Number(message.sender_id) === currentUserId();
    const node = el('div', {
      className: 'msg ' + (mine ? 'msg--out' : 'msg--in'),
      attrs: { 'data-mid': String(message.id) },
    });
    const bubble = el('div', { className: 'msg__bubble' });

    const author = senderName(message);
    if (!mine && author && !state.activeIsGroup) {
      bubble.appendChild(el('div', { className: 'msg__author', text: author }));
    }

    // Quote / reply preview
    if (message.reply_to_id || message.reply_to) {
      const quoted = message.reply_to && typeof message.reply_to === 'object'
        ? message.reply_to
        : findMessage(message.reply_to_id);
      if (quoted) {
        bubble.appendChild(el('div', { className: 'quote' }, [
          el('div', { className: 'quote__author', text: senderName(quoted) || 'Message' }),
          el('div', { className: 'quote__text truncate', text: stripFormatting(quoted.body || quoted.plaintext || quoted.text || quoted.content || '') }),
        ]));
      }
    }

    const type = message.type || 'text';
    const messageBody = message.body || message.plaintext || message.text || message.content || '';

    if (type === 'coin_transfer' || type === 'trade' || type === 'coin_request' || type === 'coin_trade' || type === 'transfer') {
      bubble.appendChild(tradeCard(message));
    } else if (message.locked || (message.premium && message.premium.locked)) {
      bubble.appendChild(premiumPreview(message));
    } else if (message.media_id || message.media) {
      bubble.appendChild(mediaBlock(message));
      if (messageBody) bubble.appendChild(messageText(messageBody));
    } else {
      bubble.appendChild(messageText(messageBody));
    }

    const meta = el('div', { className: 'msg__meta' });
    if (message.edited_at) meta.appendChild(el('span', { className: 'faint', text: 'edited' }));
    meta.appendChild(el('span', { text: formatTime(message.created_at) }));
    if (mine && hasFeature('chat.read_receipts')) {
      const tick = tickState(message);
      const iconName = tick === 'sent' ? 'check' : 'checks';
      const ticks = el('span', {
        className: 'msg__ticks',
        attrs: { 'data-state': tick, 'aria-label': 'Message ' + tick },
      });
      ticks.appendChild(icon(iconName, { size: 14 }));
      meta.appendChild(ticks);
    }
    bubble.appendChild(meta);

    node.appendChild(bubble);

    // A message that carries a shared post links back to the post it came
    // from.
    const sharedPostId = Number((message.meta && message.meta.shared_post_id) || 0);
    if (sharedPostId > 0) {
      bubble.appendChild(sharedPostCard(sharedPostId));
    }

    const reactions = reactionList(message);
    if (reactions.length && hasFeature('chat.reactions')) {
      const row = el('div', { className: 'reactions' });
      reactions.forEach((reaction) => {
        row.appendChild(el('button', {
          className: 'reaction',
          attrs: { type: 'button', 'data-mine': String(!!reaction.mine), 'aria-label': reaction.emoji + ' ' + reaction.count },
          text: reaction.emoji + ' ' + reaction.count,
          // Tapping a reaction opens the menu again, so that the reaction can
          // be replaced by another one.
          onClick: () => openReactionPicker(message),
        }));
      });
      node.appendChild(row);
    }

    const actions = el('div', { className: 'msg__actions' });
    if (hasFeature('chat.reactions')) {
      actions.appendChild(iconButton('emoji', 'React to this message', () => openReactionPicker(message)));
    }
    if (hasFeature('chat.replies')) {
      actions.appendChild(iconButton('reply', 'Reply to this message', () => {
        state.replyTo = message;
        state.replyToId = message.id;
        renderComposer();
      }));
    }
    if (hasFeature('chat.starred')) {
      actions.appendChild(iconButton(
        'star',
        message.is_starred ? 'Remove the star' : 'Star this message',
        () => toggleStar(message),
        { className: message.is_starred ? 'iconbtn--starred' : '' }
      ));
    }
    if (mine && hasFeature('chat.edit_delete')) {
      actions.appendChild(iconButton('trash', 'Delete this message', () => deleteMessage(message), { className: 'iconbtn--danger' }));
    }
    if (actions.childNodes.length) node.appendChild(actions);

    return node;
  }

  function findMessage(id) {
    if (!id) return null;
    const list = state.messages;
    return list.find((message) => Number(message.id) === Number(id)) || null;
  }

  /**
   * The text of a message, with its formatting: bold, italic, heading,
   * strikethrough, lists and links.
   */
  function messageText(body) {
    return renderFormatted(body, { className: 'msg__text formatted' });
  }

  /**
   * The card of the post a shared message points back to.
   */
  function sharedPostCard(postId) {
    const card = el('button', {
      className: 'msg__shared',
      attrs: { type: 'button', 'aria-label': 'Open the shared post' },
      onClick: () => openSharedPost(postId),
    });
    card.appendChild(el('span', { className: 'chip chip--sm', text: 'Shared post' }));
    const label = el('span', { className: 'msg__shared-text tiny' });
    label.textContent = 'Open the post';
    card.appendChild(label);
    return card;
  }

  /**
   * Open the post a message was shared from.
   */
  async function openSharedPost(postId) {
    try {
      const { data } = await api.get('/posts/' + Number(postId));
      const post = (data && data.post) ? data.post : data;
      const author = post.author || {};
      const body = el('div', { className: 'stack' });
      body.appendChild(el('div', {
        className: 'small muted',
        text: 'By ' + (author.name || author.username || 'a member') + ' · ' + formatRelative(post.created_at),
      }));
      if (post.body) body.appendChild(el('div', { className: 'prewrap small', text: post.body }));
      await openSheet({ title: 'Shared post', body });
    } catch (error) {
      toast((error && error.message) || 'The post could not be opened.', { type: 'error' });
    }
  }

  function mediaBlock(message) {
    const wrapper = el('div', { className: 'msg__image' });
    const media = message.media || {};
    const mediaId = media.id || message.media_id;
    const kind = media.kind || (message.type === 'audio' ? 'audio' : message.type === 'video' ? 'video' : 'image');
    const placeholder = el('div', { className: 'skeleton', style: { width: '220px', height: '140px' } });
    wrapper.appendChild(placeholder);

    if (mediaId) {
      resolveMediaUrl(mediaId).then((url) => {
        clear(wrapper);
        if (kind === 'audio' || kind === 'voice') {
          const audio = el('audio', { attrs: { controls: 'controls', src: url, preload: 'none' } });
          wrapper.appendChild(audio);
        } else if (kind === 'video') {
          const video = el('video', { attrs: { controls: 'controls', src: url, playsinline: 'playsinline', preload: 'metadata' } });
          wrapper.appendChild(video);
        } else if (kind === 'file' || kind === 'document') {
          wrapper.appendChild(el('div', { className: 'msg__file' }, [
            icon('file', { size: 20 }),
            el('span', { className: 'grow truncate', text: media.original_name || 'Attachment' }),
            el('a', { className: 'btn btn--sm', attrs: { href: url, download: '' }, text: 'Open' }),
          ]));
        } else {
          const img = el('img', { attrs: { src: url, alt: media.original_name || 'Attachment', loading: 'lazy', decoding: 'async' } });
          wrapper.appendChild(img);
        }
      }).catch(() => {
        clear(wrapper);
        wrapper.appendChild(el('div', { className: 'small muted', text: 'The attachment could not be loaded.' }));
      });
    }
    return wrapper;
  }

  function tradeCard(message) {
    const meta = message.meta && typeof message.meta === 'object' ? message.meta : {};
    const amount = meta.amount_units !== undefined ? meta.amount_units : (message.amount_units || 0);
    const coin = coinAmount(amount);
    const other = meta.user_id || message.trade_user_id || (message.sender_id && message.sender_id !== currentUserId() ? message.sender_id : null);

    const tradeId = Number(meta.trade_request_id || 0);
    const status = String(meta.status || 'pending');
    const receiverId = Number(meta.receiver_id || 0);
    const isReceiver = receiverId > 0 && receiverId === currentUserId();
    const isPending = status === 'pending';

    const card = el('div', { className: 'tradecard' });
    card.appendChild(el('div', { className: 'tradecard__head' }, [
      icon('coin', { size: 16 }),
      el('span', { text: isPending ? 'Coin request' : (status === 'completed' ? 'Coin transfer' : 'Coin transfer declined') }),
    ]));
    card.appendChild(el('div', { className: 'tradecard__amount', text: coin.text }));
    if (meta.note) card.appendChild(el('div', { className: 'tradecard__note', text: meta.note }));

    card.appendChild(el('div', { className: 'tradecard__warn' }, [
      meta.warning || 'The platform does not hold cash or mediate trades; only trade with people you trust.',
    ]));

    const actions = el('div', { className: 'tradecard__actions' });

    // Only the receiver answers, and only while the request is open.
    if (tradeId > 0 && isPending && isReceiver) {
      actions.appendChild(el('button', {
        className: 'btn btn--sm btn--ghost',
        attrs: { type: 'button' },
        text: 'Decline',
        onClick: () => answerTrade(tradeId, 'decline'),
      }));
      actions.appendChild(el('button', {
        className: 'btn btn--sm btn--primary',
        attrs: { type: 'button' },
        text: 'Accept',
        onClick: () => answerTrade(tradeId, 'accept'),
      }));
    }

    if (hasFeature('reports.enabled') && other) {
      actions.appendChild(el('button', {
        className: 'btn btn--sm btn--danger',
        attrs: { type: 'button' },
        text: 'Report scam',
        onClick: () => reportUser(other, { category: 'scam' }),
      }));
    }
    if (actions.childNodes.length) card.appendChild(actions);
    return card;
  }

  async function answerTrade(tradeId, action) {
    try {
      await api.post('/wallet/transfers/' + tradeId + '/respond', { action });
      toast(action === 'accept' ? 'The coins were sent.' : 'The request was declined.', { type: 'success' });
      await fetchMessages({ force: true });
    } catch (error) {
      toast((error && error.message) || 'The request could not be answered.', { type: 'error' });
    }
  }

  function premiumPreview(message) {
    const meta = message.meta && typeof message.meta === 'object' ? message.meta : {};
    const premium = message.premium && typeof message.premium === 'object' ? message.premium : {};
    const priceUnits = premium.price_units !== undefined
      ? premium.price_units
      : (message.price_units !== undefined ? message.price_units : (meta.price_units || 0));
    const coin = coinAmount(priceUnits);
    const box = el('div', { className: 'premium' });
    box.appendChild(el('div', { className: 'premium__preview' }, [
      el('div', { className: 'premium__lock' }, icon('lock', { size: 20 })),
      el('div', { className: 'strong', text: 'Locked content' }),
      el('div', { className: 'small', text: 'Unlock to see what this member shared.' }),
      el('div', { className: 'premium__price' }, [
        el('span', { className: 'coin__icon', text: 'C' }),
        el('span', { text: coin.text }),
      ]),
      el('button', {
        className: 'btn btn--primary btn--sm',
        attrs: { type: 'button' },
        text: 'Unlock',
        onClick: () => unlockPremium(message),
      }),
    ]));
    return box;
  }

  async function unlockPremium(message) {
    if (!hasFeature('premium.content')) {
      toast('Paid content is not available on your account.', { type: 'error' });
      return;
    }
    try {
      const mediaId = Number(message.media_id || 0);
      if (!mediaId) {
        toast('This content cannot be unlocked.', { type: 'error' });
        return;
      }
      await api.post('/premium/items/media/' + mediaId + '/unlock', {});
      toast('Unlocked. The content will appear with the next message update.', { type: 'success' });
      await fetchMessages({ force: true });
    } catch (error) {
      if (error instanceof ApiError && error.notAvailable) {
        toast('Unlocking is not available yet.', { type: 'error' });
        return;
      }
      toast((error && error.message) || 'The content could not be unlocked.', { type: 'error' });
    }
  }

  function paintMessages() {
    const wasAtBottom = msgs.scrollHeight - msgs.scrollTop - msgs.clientHeight < 120;
    // The list is built again, so the place of the reader is kept here and
    // restored at the end.
    const keepScroll = msgs.scrollTop;
    clear(msgsInner);
    if (!state.messages.length) {
      msgsInner.appendChild(emptyState({
        icon: 'emoji',
        title: 'No messages yet',
        text: 'Say hello - this is the beginning of the conversation.',
      }));
      return;
    }
    let lastDay = '';
    state.messages.forEach((message) => {
      const day = formatDayDivider(message.created_at);
      if (day && day !== lastDay) {
        lastDay = day;
        msgsInner.appendChild(el('div', { className: 'msgs__day', text: day }));
      }
      msgsInner.appendChild(messageNode(message));
    });

    // The conversation opens at the last message the user has seen.
    if (state.pendingJump) {
      if (scrollToMessage(state.pendingJump)) state.pendingJump = null;
      return;
    }

    if (wasAtBottom) {
      requestAnimationFrame(() => { msgs.scrollTop = msgs.scrollHeight; });
      return;
    }
    // The reader is further up in the history: keep that place.
    msgs.scrollTop = keepScroll;
  }

  /**
   * Scroll to one message.
   *
   * The message ends near the bottom of the window, so the messages that
   * came after it are visible right away - the way WhatsApp opens a
   * conversation.
   *
   * @param {number|string} messageId
   * @returns {boolean} true when the message was on the screen
   */
  function scrollToMessage(messageId) {
    if (!messageId) return false;
    const node = msgsInner.querySelector('[data-mid="' + Number(messageId) + '"]');
    if (!node) return false;
    const box = msgs.getBoundingClientRect();
    const item = node.getBoundingClientRect();
    const delta = (item.top - box.top) + msgs.scrollTop;
    // The jump itself must not be animated.
    const previous = msgs.style.scrollBehavior;
    msgs.style.scrollBehavior = 'auto';
    msgs.scrollTop = Math.max(0, delta - msgs.clientHeight + item.height + 12);
    requestAnimationFrame(() => { msgs.style.scrollBehavior = previous; });
    state.scrollAway = true;
    updateScrollButton();
    return true;
  }

  /**
   * The last message the user has seen can be older than the page that was
   * loaded. The page that ends with that message is fetched and put in
   * front, so the conversation opens where the user left it.
   *
   * @param {number} messageId
   * @returns {Promise<boolean>} true when older messages were loaded
   */
  async function loadWindowAround(messageId) {
    if (!state.activeId || !messageId) return false;
    try {
      const { data } = await api.get('/conversations/' + state.activeId + '/messages', {
        query: { before_id: Number(messageId) + 1, limit: 50 },
      });
      const items = (data && data.items) || [];
      if (!items.length) return false;
      await hydrateMessages(state.activeId, items);
      const known = new Set(state.messages.map((message) => Number(message.id)));
      const older = items.filter((message) => !known.has(Number(message.id)));
      if (!older.length) return false;
      state.messages = older.concat(state.messages).sort((a, b) => Number(a.id) - Number(b.id));
      paintMessages();
      return true;
    } catch (_) {
      return false;
    }
  }

  /**
   * Paint one message again, without touching the rest of the conversation.
   */
  function repaintMessage(messageId) {
    const node = msgsInner.querySelector('[data-mid="' + messageId + '"]');
    if (!node) {
      paintMessages();
      return;
    }
    const message = findMessage(messageId);
    if (!message) {
      paintMessages();
      return;
    }
    const fresh = messageNode(message);
    node.replaceWith(fresh);
  }

  function paintTyping() {
    clear(typingRow);
    if (!hasFeature('chat.typing_indicator')) return;
    const ids = state.typingUsers || [];
    if (!ids.length) return;
    const dots = el('span', { className: 'typing__dots' }, [el('span'), el('span'), el('span')]);
    typingRow.appendChild(dots);
    typingRow.appendChild(el('span', { text: ids.length === 1 ? 'someone is typing…' : ids.length + ' people are typing…' }));
  }

  /* --- composer ---------------------------------------------------- */
  const composerInput = el('textarea', {
    className: 'composer__input',
    attrs: {
      rows: '1',
      placeholder: 'Write a message',
      'aria-label': 'Write a message',
      enterkeyhint: 'send',
    },
  });

  /**
   * Show or hide the formatting tools.
   */
  function showFormatBar(visible) {
    formatBar.classList.toggle('hidden', !visible);
    const toggle = composer.querySelector('.composer__format-toggle');
    if (toggle) toggle.setAttribute('aria-pressed', visible ? 'true' : 'false');
  }

  /**
   * The formatting tools of the text box.
   *
   * They work on the text that is selected, the way they do in WhatsApp:
   * bold, italic, heading, strikethrough, a bulleted list, a numbered list
   * and a link.
   */
  function renderFormatBar() {
    clear(formatBar);
    if (!hasFeature('chat.text')) {
      formatBar.classList.add('hidden');
      return;
    }
    FORMAT_ACTIONS.forEach((action) => {
      const button = el('button', {
        className: 'formatbtn',
        attrs: {
          type: 'button',
          'aria-label': action.label,
          title: action.label,
          'data-format': action.id,
        },
        onClick: () => {
          applyFormatToTextarea(composerInput, action);
          showFormatBar(true);
        },
      });
      // The text box keeps the focus (and with it the selection) when a
      // tool is pressed.
      button.addEventListener('mousedown', (event) => { event.preventDefault(); });
      button.appendChild(el('span', {
        className: 'formatbtn__glyph',
        text: action.glyph,
        style: action.style || {},
      }));
      formatBar.appendChild(button);
    });
  }

  function renderComposer() {
    clear(composer);

    // The reference of the message that is replied to. It is a row of its
    // own, above the text box, so the text box keeps its full width.
    clear(replyBar);
    if (state.replyTo) {
      replyBar.classList.remove('hidden');
      replyBar.appendChild(icon('reply', { size: 14 }));
      replyBar.appendChild(el('span', {
        className: 'grow truncate',
        text: 'Replying to: ' + stripFormatting(state.replyTo.body || '').slice(0, 80),
      }));
      replyBar.appendChild(iconButton('close', 'Cancel the reply', () => {
        state.replyTo = null;
        state.replyToId = null;
        if (state.activeId) clearDraft(state.activeId);
        renderComposer();
      }));
    } else {
      replyBar.classList.add('hidden');
    }

    renderFormatBar();

    // The small tools of the text box. They live in a group of their own,
    // so that they never take the width away from the text box: on a
    // phone the group gets a row of its own and the text box keeps the
    // whole width of the screen.
    const tools = el('div', { className: 'composer__tools' });

    if (hasFeature('chat.media')) {
      tools.appendChild(iconButton('attach', 'Send a photo or document', pickFile));
    }
    if (hasFeature('chat.text')) {
      const formatToggle = el('button', {
        className: 'iconbtn composer__format-toggle',
        attrs: {
          type: 'button',
          'aria-label': 'Text formatting',
          'aria-pressed': formatBar.classList.contains('hidden') ? 'false' : 'true',
          title: 'Text formatting',
        },
        onClick: () => showFormatBar(formatBar.classList.contains('hidden')),
      });
      formatToggle.appendChild(el('span', { className: 'iconbtn__text', text: 'Aa' }));
      tools.appendChild(formatToggle);
      tools.appendChild(iconButton('emoji', 'Insert an emoji', openEmoji));
    }
    if (hasFeature('chat.voice_notes')) {
      tools.appendChild(iconButton('mic', 'Record a voice note', recordVoiceNote));
    }
    if (hasFeature('chat.scheduled_messages')) {
      tools.appendChild(iconButton('clock', 'Schedule message', scheduleMessage, { className: 'composer__opt' }));
    }
    if (tools.childElementCount) {
      composer.appendChild(tools);
    }

    // The text box takes the whole width of the typing area. The send
    // button lies on its right end.
    const hasText = hasFeature('chat.text');
    if (hasText) {
      composer.appendChild(composerInput);
    }
    composer.appendChild(el('button', {
      className: 'btn btn--primary composer__send' + (hasText ? '' : ' composer__send--inline'),
      attrs: { type: 'button', 'aria-label': 'Send message' },
      onClick: sendMessage,
    }, icon('send', { size: 18 })));

    // Restore draft for this conversation (merge local + server)
    if (state.activeId) {
      loadAndMergeDraft(state.activeId);
    }
  }

  async function loadAndMergeDraft(conversationId) {
    const localDraft = loadDraft(conversationId);
    const serverDraft = await fetchServerDraft(conversationId);
    if (String(state.activeId) !== String(conversationId)) return;

    // Pick the newer draft (by updatedAt)
    let draft = null;
    if (localDraft && serverDraft) {
      draft = localDraft.updatedAt >= serverDraft.updatedAt ? localDraft : serverDraft;
    } else {
      draft = localDraft || serverDraft;
    }

    if (draft && draft.body) {
      composerInput.value = draft.body;
      autoGrow();
      // Restore reply state if the draft has a replyToId and we can find the message
      if (draft.replyToId && !state.replyTo) {
        const quoted = findMessage(draft.replyToId);
        if (quoted) {
          state.replyTo = quoted;
          state.replyToId = draft.replyToId;
        }
      }
      // If server draft was newer, save it locally
      if (serverDraft && serverDraft.updatedAt > (localDraft?.updatedAt || 0)) {
        saveDraft(conversationId, serverDraft);
      }
    }
  }

  function autoGrow() {
    composerInput.style.height = 'auto';
    composerInput.style.height = Math.min(composerInput.scrollHeight, 140) + 'px';
  }

  composerInput.addEventListener('input', () => {
    autoGrow();
    touchInteraction();
    sendTyping();
    // The tools are shown while there is something to format.
    if (composerInput.value.trim()) showFormatBar(true);
    // Save draft to localStorage (debounced)
    if (state.activeId) {
      saveDraftDebounced(state.activeId, {
        body: composerInput.value,
        replyToId: state.replyToId,
      });
    }
  });
  composerInput.addEventListener('focus', () => {
    showFormatBar(true);
  });
  composerInput.addEventListener('blur', () => {
    // The tools go away again when the text box is empty and the focus went
    // somewhere else.
    window.setTimeout(() => {
      if (document.activeElement === composerInput) return;
      if (formatBar.contains(document.activeElement)) return;
      if (!composerInput.value.trim()) showFormatBar(false);
    }, 200);
  });
  composerInput.addEventListener('keydown', (event) => {
    if (event.key === 'Enter' && !event.shiftKey) {
      event.preventDefault();
      sendMessage();
    }
  });

/* --- scheduling -------------------------------------------------- */
  async function scheduleMessage() {
    const text = composerInput.value.trim();
    if (!text || !state.activeId) {
      toast('Write a message first.', { type: 'error' });
      return;
    }
    const conversationId = state.activeId;
    const replyToId = state.replyTo ? state.replyTo.id : null;

    const values = await openFormSheet({
      title: 'Schedule message',
      submitText: 'Schedule',
      fields: [
        { name: 'date', label: 'Date', type: 'date', placeholder: 'YYYY-MM-DD' },
        { name: 'time', label: 'Time', type: 'time', placeholder: 'HH:MM' },
      ],
      validate: (form) => {
        if (!form.date) return 'Please pick a date.';
        if (!form.time) return 'Please pick a time.';
        const when = new Date(form.date + 'T' + form.time);
        if (isNaN(when.getTime())) return 'Invalid date or time.';
        if (when.getTime() <= Date.now()) return 'Pick a time in the future.';
        return '';
      },
    });
    if (!values) return;

    const sendAt = values.date + ' ' + values.time;
    try {
      const payload = {
        body: text,
        type: 'text',
        send_at: sendAt,
      };
      if (replyToId) payload.reply_to_id = replyToId;
      const { data } = await api.post('/conversations/' + conversationId + '/scheduled-messages', payload);
      if (data && data.scheduled_message) {
        toast('Message scheduled.', { type: 'success' });
        composerInput.value = '';
        autoGrow();
        state.replyTo = null;
        state.replyToId = null;
        renderComposer();
        clearDraft(conversationId);
        clearServerDraft(conversationId);
      }
    } catch (error) {
      if (error instanceof ApiError && error.notAvailable) {
        toast('Scheduling is not available yet.', { type: 'error' });
        return;
      }
      toast((error && error.message) || 'Could not schedule message.', { type: 'error' });
    }
  }

  /* --- sending ----------------------------------------------------- */
  async function sendMessage() {
    const text = composerInput.value.trim();
    if (!text || !state.activeId) return;
    const conversationId = state.activeId;
    const replyToId = state.replyTo ? state.replyTo.id : null;

    composerInput.value = '';
    autoGrow();
    state.replyTo = null;
    state.replyToId = null;
    renderComposer();
    try {
      const payload = { type: 'text', body: text };
      if (replyToId) payload.reply_to_id = replyToId;
      const { data } = await postMessage(conversationId, payload);
      const message = data && data.message;
      if (message) {
        await hydrateMessages(conversationId, [message]);
        appendMessages(conversationId, [message]);
      }
      clearDraft(conversationId);
      await clearServerDraft(conversationId);
      if (data && data.similarity_warning) {
        openSimilarityWarning(conversationId, text, data.similarity_warning);
      }
      await fetchMessages({ force: true });
    } catch (error) {
      composerInput.value = text;
      state.replyToId = replyToId;
      state.replyTo = replyToId ? findMessage(replyToId) : null;
      autoGrow();
      // Restore draft on send failure so user doesn't lose their text
      saveDraft(conversationId, { body: text, replyToId });
      if (error instanceof ApiError && error.notAvailable) {
        toast('Sending messages is not available yet.', { type: 'error' });
        return;
      }
      toast((error && error.message) || 'The message could not be sent.', { type: 'error' });
    }
  }

  /**
   * The server flagged the text as very similar to something already sent.
   * Offer to rephrase or to quote the original.
   */
  async function openSimilarityWarning(conversationId, text, warning) {
    const originalId = warning.original_message_id || warning.message_id || warning.id;
    const originalText = warning.original_text || warning.text || '';
    const result = await openModal({
      title: 'This looks very similar to a message that already exists',
      body: el('div', { className: 'stack' }, [
        el('p', { className: 'small', text: 'Someone may have posted this text before. You can write it in your own words, or quote the original so the author gets credit.' }),
        originalText ? el('div', { className: 'quote' }, [
          el('div', { className: 'quote__author', text: warning.original_author || 'Original message' }),
          el('div', { className: 'quote__text', text: originalText }),
        ]) : null,
      ]),
      actions: [
        {
          label: 'Rephrase',
          onClick: () => {
            composerInput.value = text;
            autoGrow();
            composerInput.focus();
            return 'rephrase';
          },
        },
        {
          label: 'Quote the original',
          variant: 'primary',
          onClick: async () => {
            try {
              const { data } = await postMessage(conversationId, {
                type: 'text',
                body: text,
                quote_original_message_id: originalId ? Number(originalId) : null,
              });
              if (data && data.message) {
                await hydrateMessages(conversationId, [data.message]);
                appendMessages(conversationId, [data.message]);
              }
              toast('Posted with a reference to the original.', { type: 'success' });
            } catch (error) {
              toast((error && error.message) || 'The message could not be sent.', { type: 'error' });
            }
            return 'quote';
          },
        },
      ],
    });
    void result;
  }

  /* --- attachments ------------------------------------------------- */
  function pickFile() {
    const input = el('input', { attrs: { type: 'file', accept: 'image/*,video/*,audio/*,.pdf,.txt,.doc,.docx', style: 'display:none' } });
    input.addEventListener('change', () => {
      const file = input.files && input.files[0];
      if (file) uploadAndSend(file);
    });
    document.body.appendChild(input);
    input.click();
    setTimeout(() => input.remove(), 0);
  }

  async function uploadAndSend(file) {
    if (!state.activeId) return;
    const conversationId = state.activeId;
    const progress = toast('Uploading ' + file.name + '…', { timeout: 20000 });
    try {
      const { data } = await api.upload('/media', file);
      progress();
      const media = data && data.media ? data.media : data;
      const duplicate = detectDuplicate(data);
      if (duplicate) {
        const decision = await showDuplicateNotice(duplicate, {
          onViewOriginal: async (originalId) => {
            try {
              const url = await resolveMediaUrl(originalId);
              openSheet({ title: 'First shared by', body: el('img', { attrs: { src: url, alt: 'Original', style: 'width:100%;border-radius:12px' } }) });
            } catch (_) {
              toast('The original could not be loaded.', { type: 'error' });
            }
          },
          onShareReference: async (originalId) => {
            try {
              const { data: sent } = await postMessage(conversationId, {
                type: 'text',
                body: 'Originally shared by another member.',
                original_media_id: originalId ? Number(originalId) : null,
              });
              if (sent && sent.message) {
                await hydrateMessages(conversationId, [sent.message]);
                appendMessages(conversationId, [sent.message]);
              }
              toast('The original reference was shared.', { type: 'success' });
            } catch (error) {
              toast((error && error.message) || 'The reference could not be shared.', { type: 'error' });
            }
          },
          onUploadAnyway: async () => {
            await sendMedia(conversationId, media);
          },
        });
        if (decision === 'view' || decision === 'share') return;
        await sendMedia(conversationId, media);
        return;
      }
      await sendMedia(conversationId, media);
    } catch (error) {
      progress();
      if (error instanceof ApiError && error.notAvailable) {
        toast('Uploading files is not available yet.', { type: 'error' });
        return;
      }
      toast((error && error.message) || 'The file could not be uploaded.', { type: 'error' });
    }
  }

  function detectDuplicate(payload) {
    if (!payload || typeof payload !== 'object') return null;
    if (payload.duplicate) return payload.duplicate;
    if (payload.is_duplicate && payload.origin) return payload.origin;
    if (payload.first_shared_by) return payload;
    if (payload.origin && (payload.origin.first_shared_by || payload.origin.is_duplicate)) return payload.origin;
    return null;
  }

  async function sendMedia(conversationId, media) {
    try {
      const { data } = await api.post('/conversations/' + conversationId + '/messages', {
        type: media && media.kind === 'audio' ? 'audio' : (media && media.kind === 'video' ? 'video' : 'image'),
        body: '',
        media_id: media ? Number(media.id) : null,
      });
      if (data && data.message) appendMessages(conversationId, [data.message]);
    } catch (error) {
      toast((error && error.message) || 'The attachment could not be sent.', { type: 'error' });
    }
  }

  /* --- voice note -------------------------------------------------- */
  let recorder = null;
  let recordingChunks = [];
  async function recordVoiceNote() {
    if (!navigator.mediaDevices || !window.MediaRecorder) {
      toast('Voice notes are not supported in this browser.', { type: 'error' });
      return;
    }
    try {
      const stream = await navigator.mediaDevices.getUserMedia({ audio: true });
      recordingChunks = [];
      recorder = new MediaRecorder(stream);
      recorder.ondataavailable = (event) => { if (event.data.size) recordingChunks.push(event.data); };
      recorder.onstop = async () => {
        stream.getTracks().forEach((track) => track.stop());
        const blob = new Blob(recordingChunks, { type: recorder.mimeType || 'audio/webm' });
        const file = new File([blob], 'voice-note.webm', { type: blob.type });
        await uploadAndSend(file);
        recorder = null;
      };
      recorder.start();
      toast('Recording - tap the microphone again to stop.', {
        actionLabel: 'Stop',
        onAction: () => { if (recorder && recorder.state === 'recording') recorder.stop(); },
        timeout: 20000,
      });
      setTimeout(() => { if (recorder && recorder.state === 'recording') recorder.stop(); }, 15000);
    } catch (_) {
      toast('The microphone could not be started.', { type: 'error' });
    }
  }

  /* --- emoji ------------------------------------------------------- */
  async function openEmoji() {
    const grid = el('div', { className: 'emoji-grid' });
    const list = ['😀', '😄', '😂', '🥲', '😊', '😍', '😎', '🤔', '😴', '😢', '😭', '😡', '👍', '🙏', '👏', '💪', '🔥', '✨', '🎉', '❤️', '💔', '✅', '❌', '⭐', '🎁', '☕', '🚗', '🏡', '📌', '✅'];
    list.forEach((emoji) => {
      grid.appendChild(el('button', {
        attrs: { type: 'button', 'aria-label': 'Insert ' + emoji },
        text: emoji,
        onClick: () => {
          composerInput.value += emoji;
          composerInput.focus();
          autoGrow();
        },
      }));
    });
    await openSheet({ title: 'Emoji', body: grid });
  }

  /* --- message actions --------------------------------------------- */
  async function toggleReaction(message, emoji) {
    try {
      const { data } = await api.post('/messages/' + message.id + '/reactions', { reaction: emoji });
      // The reaction is put into the message right away. The poll only asks
      // for newer messages, so an older message would keep its old state
      // until the conversation is opened again.
      if (data && Array.isArray(data.reactions)) {
        message.reactions = data.reactions;
        repaintMessage(message.id);
      }
    } catch (error) {
      if (error instanceof ApiError && error.notAvailable) {
        toast('Reactions are not available yet.', { type: 'error' });
        return;
      }
      toast((error && error.message) || 'The reaction could not be saved.', { type: 'error' });
    }
  }

  /**
   * The reaction menu.
   *
   * The menu closes as soon as a reaction is chosen, the chosen reaction
   * appears under the message, and choosing it again replaces the old one.
   * The menu can be opened again by tapping the reaction itself.
   */
  async function openReactionPicker(message) {
    const mine = reactionList(message).find((reaction) => reaction.mine);
    const grid = el('div', { className: 'emoji-grid' });
    let closeSheet = null;

    REACTION_EMOJI.forEach((emoji) => {
      grid.appendChild(el('button', {
        className: mine && mine.emoji === emoji ? 'is-current' : '',
        attrs: { type: 'button', 'aria-label': 'React with ' + emoji },
        text: emoji,
        onClick: async () => {
          // The menu closes first: the reaction is then saved in the
          // background and the message is repainted when it is done.
          if (closeSheet) closeSheet(null);
          await toggleReaction(message, emoji);
        },
      }));
    });

    await openSheet({
      title: 'React',
      body: grid,
      onOpen: (close) => { closeSheet = close; },
    });
  }

  async function toggleStar(message) {
    try {
      if (message.is_starred) {
        await api.delete('/messages/' + message.id + '/star');
        message.is_starred = false;
        toast('The star is gone.', { type: 'success' });
      } else {
        await api.post('/messages/' + message.id + '/star', {});
        message.is_starred = true;
        toast('Starred.', { type: 'success' });
      }
      // The star is painted again right away, so the button shows that the
      // message is starred without waiting for the next poll.
      repaintMessage(message.id);
    } catch (error) {
      if (error instanceof ApiError && error.notAvailable) {
        toast('Starring is not available yet.', { type: 'error' });
        return;
      }
      toast((error && error.message) || 'The message could not be starred.', { type: 'error' });
    }
  }

  async function deleteMessage(message) {
    const confirmed = await confirmDialog({
      title: 'Delete this message?',
      message: 'It will be removed for everyone in this conversation.',
      confirmText: 'Delete',
      danger: true,
    });
    if (!confirmed) return;
    try {
      await api.del('/messages/' + message.id);
      state.messages = state.messages.filter((item) => Number(item.id) !== Number(message.id));
      paintMessages();
    } catch (error) {
      toast((error && error.message) || 'The message could not be deleted.', { type: 'error' });
    }
  }

  async function openConversationMenu(conversation) {
    const actions = [];
    if (hasFeature('chat.pinned_chats')) {
      actions.push({
        group: 'Conversation',
        label: conversation.pinned ? 'Unpin the conversation' : 'Pin the conversation',
        hint: conversation.pinned
          ? 'It goes back to the top of your list.'
          : 'It stays at the top of your list.',
        icon: 'pin',
        onClick: async () => {
          try {
            await api.post('/conversations/' + conversation.id + '/pin', { pinned: !conversation.pinned });
            upsertConversation({ ...conversation, pinned: !conversation.pinned });
            paintList();
          } catch (error) {
            toast((error && error.message) || 'The conversation could not be pinned.', { type: 'error' });
          }
        },
      });
    }
    if (hasFeature('chat.archive')) {
      actions.push({
        group: 'Conversation',
        label: 'Archive the conversation',
        hint: 'It leaves your list, and you can bring it back later.',
        icon: 'file',
        onClick: async () => {
          try {
            await api.post('/conversations/' + conversation.id + '/archive', { archived: true });
            toast('Conversation archived.', { type: 'success' });
            loadConversations();
          } catch (error) {
            toast((error && error.message) || 'The conversation could not be archived.', { type: 'error' });
          }
        },
      });
    }
    if (hasFeature('chat.e2e') && conversation.other_user && conversation.other_user.id) {
      actions.push({
        group: 'Safety',
        label: 'Verify encryption',
        hint: 'Compare the safety number with your contact.',
        icon: 'lock',
        onClick: async () => {
          const contactId = conversation.other_user.id;
          try {
            const { data } = await api.get('/encryption/safety-number/' + encodeURIComponent(contactId));
            const safetyNum = data && data.safety_number ? data.safety_number : (data && data.number) || '';
            const body = el('div', { className: 'stack' }, [
              el('p', { className: 'small', text: 'Compare this safety number with ' + (conversation.other_user.name || conversation.other_user.username || 'your contact') + ' in person or over a video call.' }),
              el('div', { className: 'quote', style: { padding: '16px', textAlign: 'center', fontFamily: 'monospace', fontSize: '16px', letterSpacing: '1px' }, text: safetyNum || 'No safety number available' }),
              el('p', { className: 'tiny muted', text: 'If the numbers match, your communication is end-to-end encrypted and secure.' }),
            ]);
            await openModal({ title: 'Verify encryption', body, dismissible: true });
          } catch (error) {
            toast((error && error.message) || 'Could not verify encryption.', { type: 'error' });
          }
        },
      });
    }
    if (hasFeature('reports.enabled') && conversation.other_user && conversation.other_user.id) {
      actions.push({
        group: 'Safety',
        label: 'Report this person',
        hint: 'The moderators read the report.',
        icon: 'flag',
        danger: true,
        onClick: () => reportUser(conversation.other_user.id, { category: 'scam' }),
      });
    }
    await openSheet({
      title: conversation.title || 'Conversation',
      subtitle: conversation.other_user && conversation.other_user.username
        ? '@' + conversation.other_user.username
        : '',
      actions,
    });
  }

  /* --- new chat ---------------------------------------------------- */
  async function startNewChat() {
    const result = await openFormSheet({
      title: 'Start a new chat',
      intro: 'Enter the username, email address or user id of the person you want to talk to.',
      submitText: 'Start chat',
      fields: [
        { name: 'identifier', label: 'Username, email or user id', placeholder: 'e.g. ada or 42' },
      ],
      validate: (values) => (values.identifier ? '' : 'Please enter who you want to chat with.'),
    });
    if (!result || !result.identifier) return;

    try {
      const numeric = /^\d+$/.test(result.identifier) ? Number(result.identifier) : null;
      const payload = numeric
        ? { user_id: numeric }
        : { username: result.identifier };
      const { data } = await api.post('/conversations', payload);
      const conversation = data && data.conversation ? data.conversation : data;
      if (conversation && conversation.id) {
        upsertConversation(conversation);
        openConversation(conversation.id);
      } else {
        toast('The conversation could not be created.', { type: 'error' });
      }
    } catch (error) {
      if (error instanceof ApiError && error.notAvailable) {
        toast('Starting chats is not available yet.', { type: 'error' });
        return;
      }
      if (error instanceof ApiError && error.validation) {
        const fields = error.fields();
        toast(Object.keys(fields).map((key) => fields[key]).join(' ') || error.message, { type: 'error' });
        return;
      }
      toast((error && error.message) || 'The conversation could not be created.', { type: 'error' });
    }
  }

  /* --- search ------------------------------------------------------ */
  async function runSearch(query) {
    if (!query) {
      paintList();
      return;
    }
    try {
      const { data } = await api.get('/messages/search', { query: { q: query } });
      const items = (data && data.items) || [];
      clear(listBody);
      if (!items.length) {
        listBody.appendChild(emptyState({ icon: 'search', title: 'No matches', text: 'Nothing in your chats matches "' + query + '".' }));
        return;
      }
      listBody.appendChild(el('div', { className: 'section-title' }, [el('span', { text: items.length + ' result' + (items.length === 1 ? '' : 's') })]));
      items.forEach((message) => {
        const button = el('button', {
          className: 'convo',
          attrs: { type: 'button' },
          onClick: () => openConversation(message.conversation_id),
        });
        button.appendChild(el('span', { className: 'convo__icon' }, icon('chat', { size: 18 })));
        const body = el('div', { className: 'convo__body' });
        body.appendChild(el('div', { className: 'convo__name small', text: senderName(message) || 'Message' }));
        body.appendChild(el('div', { className: 'convo__preview' }, el('span', { className: 'truncate', text: message.body || '' })));
        button.appendChild(body);
        button.appendChild(el('span', { className: 'convo__time', text: formatRelative(message.created_at) }));
        listBody.appendChild(button);
      });
    } catch (error) {
      if (error instanceof ApiError && error.notAvailable) {
        clear(listBody);
        listBody.appendChild(pendingState({ title: 'Search is not available yet', text: 'Message search has not been released on this server.' }));
        return;
      }
      toast((error && error.message) || 'The search failed.', { type: 'error' });
    }
  }

  /* --- calls ------------------------------------------------------- */
  async function startCall(conversation) {
    const other = conversation.other_user || {};
    if (!other.id) {
      toast('This conversation cannot be called.', { type: 'error' });
      return;
    }
    const kind = hasFeature('calls.video') ? 'video' : 'voice';
    try {
      // One call is one record and one room: the server answers with the
      // room code that both sides meet in.
      const { data } = await api.post('/calls', {
        type: kind,
        callee_id: Number(other.id),
        conversation_id: conversation.id ? Number(conversation.id) : null,
      });
      const code = data && (data.room_code || data.webrtc_room_id || (data.call && data.call.room_code));
      if (!code) {
        toast('The call could not be started.', { type: 'error' });
        return;
      }
      window.location.href = '/call/' + encodeURIComponent(code);
    } catch (error) {
      if (error instanceof ApiError && error.notAvailable) {
        toast('Calls are not available yet.', { type: 'error' });
        return;
      }
      toast((error && error.message) || 'The call could not be started.', { type: 'error' });
    }
  }

  /* --- polling ----------------------------------------------------- */
  async function fetchMessages(options = {}) {
    if (!state.activeId) return;
    const conversationId = state.activeId;
    const controller = new AbortController();
    if (state.controller) state.controller.abort();
    state.controller = controller;

    try {
      const { data, meta } = await api.get('/conversations/' + conversationId + '/messages', {
        query: { since_id: state.lastId || undefined, limit: 50 },
        signal: controller.signal,
      });
      if (String(conversationId) !== String(state.activeId)) return;

      const items = (data && data.items) || [];
      await hydrateMessages(conversationId, items);
      const lastId = () => Number((meta && meta.last_id) || (items.length ? items[items.length - 1].id : 0));
      if (items.length) {
        if (!state.messages.length) {
          state.messages = items.slice();
          state.lastId = lastId();
          paintMessages();
        } else {
          state.messages = appendMessages(conversationId, items);
          state.lastId = lastId();
          paintMessages();
        }
        saveConversationSnapshot(conversationId, {
          title: (conversationById(conversationId) || {}).title,
          messages: state.messages.slice(-40),
        });
        markRead();
      } else if (!state.messages.length && options.force) {
        paintMessages();
      }
    } catch (error) {
      if (error && error.name === 'AbortError') return;
      if (error instanceof ApiError && error.notAvailable) {
        const cached = store.messages.get(String(conversationId));
        if (!cached || !cached.length) {
          clear(msgsInner);
          msgsInner.appendChild(pendingState({
            title: 'Messages are not available yet',
            text: 'The messaging service has not been released on this server yet.',
          }));
        }
        return;
      }
      if (error instanceof ApiError && error.isOffline) {
        const snapshot = readSnapshot(conversationId);
        if (snapshot) {
          state.messages = snapshot.messages || [];
          paintMessages();
          toast('You are offline - showing the last messages you read.', { timeout: 3000 });
        }
        return;
      }
    } finally {
      if (state.controller === controller) state.controller = null;
    }
  }

  function readSnapshot(conversationId) {
    try {
      const raw = localStorage.getItem('jiso.cache.conversation.' + conversationId);
      return raw ? JSON.parse(raw) : null;
    } catch (_) {
      return null;
    }
  }

  async function markRead() {
    if (!state.activeId || !state.lastId) return;
    if (document.hidden) return;
    try {
      await api.post('/conversations/' + state.activeId + '/read', { message_id: state.lastId });
    } catch (_) { /* read receipts are best effort */ }
    // The conversation has been read: the counter and the mention sign are
    // gone right away, without waiting for the next poll.
    const conversation = conversationById(state.activeId);
    if (conversation && (Number(conversation.unread_count || 0) > 0 || conversation.has_mention)) {
      conversation.unread_count = 0;
      conversation.has_mention = false;
      paintList();
      emit('conversations', store.conversations);
    }
  }

  /**
   * The counters of the list.
   *
   * The unread counter and the mention sign come from the server, so the
   * list is asked for them again from time to time. The previews are not
   * read again, only the counters are copied over.
   */
  async function syncListBadges() {
    try {
      const { data } = await api.get('/conversations', { query: { archived: 0, limit: 100 } });
      const items = (data && data.items) || [];
      let changed = false;
      items.forEach((item) => {
        const existing = conversationById(item.id);
        if (!existing) {
          upsertConversation(item);
          changed = true;
          return;
        }
        if (Number(existing.unread_count || 0) !== Number(item.unread_count || 0)
          || !!existing.has_mention !== !!item.has_mention
          || Number(existing.last_read_message_id || 0) !== Number(item.last_read_message_id || 0)) {
          existing.unread_count = Number(item.unread_count || 0);
          existing.has_mention = !!item.has_mention;
          existing.last_read_message_id = item.last_read_message_id;
          existing.last_message_id = item.last_message_id;
          changed = true;
        }
      });
      if (changed) {
        paintList();
        emit('conversations', store.conversations);
      }
    } catch (_) { /* the counters keep the value they had */ }
  }

  const sendTyping = debounce(async () => {
    if (!state.activeId || !hasFeature('chat.typing_indicator')) return;
    const now = Date.now();
    if (now - state.typingSentAt < 3000) return;
    state.typingSentAt = now;
    try {
      await api.post('/conversations/' + state.activeId + '/typing', { typing: true });
    } catch (_) { /* typing is best effort */ }
  }, 500);

  async function pollTyping() {
    if (!state.activeId || !hasFeature('chat.typing_indicator')) return;
    try {
      const { data } = await api.get('/conversations/' + state.activeId + '/typing');
      const items = (data && data.items) || [];
      const ids = items.filter((entry) => entry.typing).map((entry) => Number(entry.user_id));
      state.typingUsers = ids;
      paintTyping();
    } catch (_) { /* ignore */ }
  }

  /* ------------------------------------------------------------------ */
  /* The emergency pinned to the top of the conversation                 */
  /* ------------------------------------------------------------------ */

  /**
   * The rescue thread carries the alert itself. The card is pinned to the
   * top of the thread so nobody has to scroll to find it, and the three
   * answers are right there.
   */
  async function loadSosPin() {
    const conversationId = state.activeId;
    if (!conversationId || !hasFeature('emergency.sos')) {
      clear(sosPin);
      state.sosEvent = null;
      return;
    }
    try {
      const { data } = await api.get('/emergency/thread/' + conversationId);
      state.sosEvent = (data && data.event) || null;
    } catch (_) {
      // Most conversations carry no emergency. That is the normal case.
      state.sosEvent = null;
    }
    paintSosPin();
  }

  /** Paint the pinned card. */
  function paintSosPin() {
    clear(sosPin);
    const event = state.sosEvent;
    if (!event) return;

    const card = el('div', { className: 'chat-sos' });
    const text = el('div', { className: 'chat-sos__text' });
    text.appendChild(el('div', {
      className: 'strong',
      text: event.is_owner ? 'Your SOS is running' : (event.title || 'Emergency alert'),
    }));
    const facts = [];
    if (event.event_type) facts.push(String(event.event_type).replace(/_/g, ' '));
    facts.push(formatRelative(event.created_at));
    const responders = event.responders || [];
    const coming = responders.filter((entry) => entry.status === 'accepted' || entry.status === 'en_route' || entry.status === 'on_scene').length;
    if (coming) facts.push(coming + ' on the way');
    text.appendChild(el('div', { className: 'tiny muted', text: facts.join(' · ') }));
    card.appendChild(text);

    const answers = el('div', { className: 'chat-sos__answers' });
    if (event.is_owner) {
      answers.appendChild(el('button', {
        className: 'chat-sos__answer',
        attrs: { type: 'button' },
        text: 'Open the alert',
        onClick: () => navigate('/emergency?event=' + event.id),
      }));
    } else {
      answers.appendChild(el('button', {
        className: 'chat-sos__answer',
        attrs: { type: 'button', 'data-role': 'sos-answer-responding' },
        text: "I'm responding",
        onClick: () => answerSos(event, 'responding'),
      }));
      answers.appendChild(el('button', {
        className: 'chat-sos__answer',
        attrs: { type: 'button', 'data-role': 'sos-answer-cannot-help' },
        text: "Can't help",
        onClick: () => answerSos(event, 'cannot_help'),
      }));
      answers.appendChild(el('button', {
        className: 'chat-sos__answer',
        attrs: { type: 'button', 'data-role': 'sos-answer-call' },
        text: 'Call them',
        onClick: () => answerSos(event, 'call'),
      }));
    }
    card.appendChild(answers);
    sosPin.appendChild(card);
  }

  /** The answer of a recipient, straight from the pinned card. */
  async function answerSos(event, action) {
    const messages = {
      responding: 'Thank you - the person in trouble knows somebody is coming.',
      cannot_help: 'The person was told that you cannot help.',
      call: 'The person was told that you are calling them.',
    };
    try {
      await api.post('/emergency/' + event.id + '/respond', { action, note: '' });
      // Calling is the point of the third answer: the dialler of the
      // phone opens with the number of the person in trouble.
      if (action === 'call' && event.owner_phone) {
        window.location.href = 'tel:' + event.owner_phone;
      }
      toast(messages[action] || 'The answer was sent.', { type: 'success' });
      await loadSosPin();
    } catch (error) {
      toast((error && error.message) || 'The answer could not be sent.', { type: 'error' });
    }
  }

  function schedulePoll(delay) {
    if (state.timer) clearTimeout(state.timer);
    state.timer = setTimeout(pollTick, delay);
  }

  async function pollTick() {
    if (document.hidden) {
      if (state.hiddenAt && Date.now() - state.hiddenAt > HIDE_STOP_AFTER_MS) {
        return; // polling stops completely while the tab stays hidden
      }
      schedulePoll(POLL_SLOW);
      return;
    }
    if (state.activeId) {
      await fetchMessages();
      await pollTyping();
      // The pinned card is refreshed with the messages, but not on every
      // round: it changes rarely and every call costs the server.
      state.sosTicks = (state.sosTicks || 0) + 1;
      if (state.sosTicks >= 2 || state.sosEvent) {
        state.sosTicks = 0;
        await loadSosPin();
      }
    }
    // The counters of the list are refreshed every few rounds, so the
    // unread number and the mention sign stay correct - also when no
    // conversation is open.
    state.listTicks = (state.listTicks || 0) + 1;
    if (state.listTicks >= 4) {
      state.listTicks = 0;
      await syncListBadges();
    }
    schedulePoll(isIdle() ? POLL_SLOW : POLL_FAST);
  }

  function onVisibility() {
    if (document.hidden) {
      state.hiddenAt = Date.now();
      return;
    }
    state.hiddenAt = null;
    touchInteraction();
    if (state.activeId) {
      if (state.timer) clearTimeout(state.timer);
      schedulePoll(0);
    }
  }

  /* --- opening a conversation -------------------------------------- */
  async function openConversation(id) {
    if (id === null || id === undefined) {
      state.activeId = null;
      state.messages = [];
      state.lastId = null;
      state.pendingJump = null;
      root.classList.remove('is-open');
      paintChatHead(null);
      clear(sosPin);
      state.sosEvent = null;
      clear(msgsInner);
      msgsInner.appendChild(emptyState({
        icon: 'chat',
        title: 'Pick a conversation',
        text: 'Your messages will show up here.',
      }));
      if (state.timer) clearTimeout(state.timer);
      state.timer = null;
      return;
    }

    const conversationId = String(id);
    if (state.activeId !== conversationId) {
      // Abort whatever is still in flight for the previous conversation.
      if (state.controller) state.controller.abort();
      state.controller = null;
      state.messages = [];
      state.lastId = null;
      state.replyTo = null;
      state.replyToId = null;
      state.scrollAway = false;
      state.typingUsers = [];
      state.pendingJump = null;
    }
    state.activeId = conversationId;
    root.classList.add('is-open');
    paintList();

    const conversation = conversationById(conversationId);
    state.activeIsGroup = !!(conversation && conversation.type === 'group');
    paintChatHead(conversation);

    // The conversation opens at the last message the user has seen. The id
    // is remembered before the messages are marked as read.
    const lastReadId = Number((conversation && conversation.last_read_message_id) || 0);
    state.pendingJump = lastReadId > 0 ? lastReadId : null;

    clear(msgsInner);
    msgsInner.appendChild(skeletonRows(4, { label: 'Loading messages' }));

    if (state.timer) clearTimeout(state.timer);
    await fetchMessages({ force: true });
    if (state.pendingJump) {
      // The last seen message was older than the page that was loaded: the
      // page that ends with it is fetched and the conversation opens there.
      const loaded = await loadWindowAround(state.pendingJump);
      if (!loaded && state.pendingJump) {
        scrollToMessage(state.pendingJump);
        state.pendingJump = null;
      }
    }
    await pollTyping();
    await loadSosPin();
    schedulePoll(isIdle() ? POLL_SLOW : POLL_FAST);
    // Re-render composer to load draft for the new conversation
    renderComposer();
  }

  /* --- lifecycle --------------------------------------------------- */
  const interactionEvents = ['pointerdown', 'keydown', 'wheel', 'touchstart'];
  interactionEvents.forEach((name) => window.addEventListener(name, touchInteraction, { passive: true }));
  document.addEventListener('visibilitychange', onVisibility);

  renderComposer();

  activeCleanup = () => {
    if (state.timer) clearTimeout(state.timer);
    if (state.controller) state.controller.abort();
    interactionEvents.forEach((name) => window.removeEventListener(name, interactionEvents));
    document.removeEventListener('visibilitychange', onVisibility);
  };

  // Load the list, then the conversation from the URL (if any).
  loadConversations().then(() => {
    if (state.activeId) {
      const conversation = conversationById(state.activeId);
      if (conversation) {
        paintChatHead(conversation);
        state.activeIsGroup = !!(conversation.type === 'group');
      }
      openConversation(state.activeId);
    } else {
      paintChatHead(null);
      clear(msgsInner);
      msgsInner.appendChild(emptyState({
        icon: 'chat',
        title: 'Pick a conversation',
        text: 'Your messages will show up here.',
      }));
      // The list keeps polling, so the unread counter stays correct.
      schedulePoll(POLL_FAST);
    }
  });

  ctx.setHeader({ hidden: true });
  return root;
}

/* The cleanup of the view that is on the screen: the polling stops when the
   user leaves the chats. */
let activeCleanup = null;

export function cleanup() {
  if (activeCleanup) {
    activeCleanup();
    activeCleanup = null;
  }
}
