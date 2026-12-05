/**
 * Application state.
 *
 * A tiny observable store: views subscribe to named events and re-render.
 * Nothing here talks to the network - api.js owns that - so the state can be
 * reasoned about (and cached for offline reading) in one place.
 */

import { clearTokens, getTokens, setTokens } from './api.js';

/* ------------------------------------------------------------------ */
/* events                                                             */
/* ------------------------------------------------------------------ */
const listeners = new Map();

/** Subscribe to a store event. Returns an unsubscribe function. */
export function on(event, handler) {
  if (!listeners.has(event)) listeners.set(event, new Set());
  listeners.get(event).add(handler);
  return () => off(event, handler);
}

export function off(event, handler) {
  const set = listeners.get(event);
  if (set) set.delete(handler);
}

export function emit(event, payload) {
  const set = listeners.get(event);
  if (set) {
    for (const handler of Array.from(set)) {
      try {
        handler(payload);
      } catch (error) {
        console.error('[store] handler for "' + event + '" failed', error);
      }
    }
  }
  const all = listeners.get('*');
  if (all) {
    for (const handler of Array.from(all)) {
      try { handler(event, payload); } catch (_) { /* ignore */ }
    }
  }
}

/* ------------------------------------------------------------------ */
/* settings (client side, persisted)                                   */
/* ------------------------------------------------------------------ */
const SETTINGS_KEY = 'jiso.settings';

const defaultSettings = {
  theme: 'system',          // system | light | dark
  fontScale: 1,             // 0.9 - 1.4
  reduceMotion: false,
  dataSaver: false,
  onboarded: false,
  lastConversationId: null,
};

function loadSettings() {
  let stored = {};
  try {
    stored = JSON.parse(localStorage.getItem(SETTINGS_KEY) || '{}') || {};
  } catch (_) {
    stored = {};
  }
  const merged = { ...defaultSettings, ...stored };
  if (merged.theme !== 'light' && merged.theme !== 'dark') merged.theme = 'system';
  merged.fontScale = Math.min(1.4, Math.max(0.9, Number(merged.fontScale) || 1));
  merged.reduceMotion = !!merged.reduceMotion;
  merged.dataSaver = !!merged.dataSaver;
  merged.onboarded = !!merged.onboarded;
  return merged;
}

const settings = loadSettings();

function persistSettings() {
  try { localStorage.setItem(SETTINGS_KEY, JSON.stringify(settings)); } catch (_) { /* private mode */ }
}

/** Apply theme + font scale to the document root. */
export function applyTheme() {
  const root = document.documentElement;
  root.setAttribute('data-theme', settings.theme);
  root.setAttribute('data-font-scale', String(settings.fontScale));
  root.style.setProperty('--font-scale', String(settings.fontScale));
  root.classList.toggle('reduce-motion', settings.reduceMotion);
  const meta = document.querySelector('meta[name="theme-color"]:not([media])');
  if (meta) {
    const dark = settings.theme === 'dark' ||
      (settings.theme === 'system' && window.matchMedia('(prefers-color-scheme: dark)').matches);
    meta.setAttribute('content', dark ? '#0b141a' : '#ffffff');
  }
}

export function getSetting(key) { return settings[key]; }

export function setSetting(key, value) {
  if (settings[key] === value) return value;
  settings[key] = value;
  persistSettings();
  applyTheme();
  emit('settings', { key, value });
  return value;
}

/* ------------------------------------------------------------------ */
/* store                                                               */
/* ------------------------------------------------------------------ */
export const store = {
  /** @type {{user: any, termsVersion: number|null, requiresTermsAcceptance: boolean}|null} */
  session: null,

  /** Enabled feature-flag keys. Empty until /auth/features resolves. */
  features: new Set(),

  /** Raw feature descriptors from the server (label, description, mode...). */
  featureMeta: new Map(),

  featureVersion: null,

  /** Settings the server exposes to the client (limits, coin name, ...). */
  serverSettings: {},

  /** @type {any[]} */
  conversations: [],

  /** @type {Map<string, any[]>} conversation id -> messages */
  messages: new Map(),

  /** @type {Map<string, number[]>} conversation id -> user ids currently typing */
  typing: new Map(),

  /** @type {any[]} */
  notifications: [],

  /** Raw payload of GET /encryption/status. */
  encryption: null,

  online: true,

  /** Last known list of conversations (used for the offline screen). */
  cachedConversations: readConversationList(),
};

/* ------------------------------------------------------------------ */
/* session                                                            */
/* ------------------------------------------------------------------ */
export function isSignedIn() {
  return !!(store.session && getTokens() && getTokens().access_token);
}

export function currentUser() {
  return store.session ? store.session.user : null;
}

export function currentUserId() {
  const user = currentUser();
  return user && user.id ? Number(user.id) : null;
}

export function isAdmin() {
  const role = (currentUser() && currentUser().role) || '';
  return role === 'super_admin' || role === 'moderator';
}

/** The permission keys of the signed-in account. */
export function myPermissions() {
  return store.session && Array.isArray(store.session.permissions) ? store.session.permissions : [];
}

/** Whether the signed-in account holds a permission. */
export function can(permission) {
  if (!permission) return true;
  const role = (currentUser() && currentUser().role) || '';
  if (role === 'super_admin') return true;
  return myPermissions().indexOf(permission) !== -1;
}

export function setSession(payload) {
  const data = payload || {};
  if (data.tokens) setTokens(data.tokens);
  store.session = {
    user: data.user || null,
    termsVersion: data.terms_version ?? null,
    requiresTermsAcceptance: !!(data.requires_terms_acceptance ?? false),
    // The permission keys the signed-in account holds. The interface uses
    // them to show a section only to the roles that may use it; the server
    // checks every call regardless.
    permissions: Array.isArray(data.permissions)
      ? data.permissions.map((permission) => (permission && permission.key) || permission).filter(Boolean)
      : [],
  };
  if (data.features) setFeatures(data.features);
  emit('session', store.session);
  return store.session;
}

export function updateSession(patch) {
  if (!store.session) return null;
  store.session = { ...store.session, ...patch };
  emit('session', store.session);
  return store.session;
}

export function clearSession() {
  store.session = null;
  store.features = new Set();
  store.featureMeta = new Map();
  store.serverSettings = {};
  store.conversations = [];
  store.messages.clear();
  store.typing.clear();
  store.notifications = [];
  store.encryption = null;
  clearTokens();
  try {
    Object.keys(localStorage)
      .filter((key) => key.indexOf('jiso.cache.') === 0)
      .forEach((key) => localStorage.removeItem(key));
  } catch (_) { /* private mode */ }
  emit('session', null);
}

/* ------------------------------------------------------------------ */
/* feature flags                                                      */
/* ------------------------------------------------------------------ */

/**
 * Normalise the many shapes a feature list can take:
 *   ["chat.text"] | [{key, enabled}] | {features: [...]} | {chat.text: true}
 */
export function setFeatures(input) {
  const list = Array.isArray(input) ? input : (input && Array.isArray(input.features) ? input.features : []);
  const enabled = new Set();
  const meta = new Map();

  list.forEach((entry) => {
    if (typeof entry === 'string') {
      enabled.add(entry);
      return;
    }
    if (!entry || typeof entry !== 'object') return;
    const key = entry.key || entry.flag_key || entry.name;
    if (!key) return;
    meta.set(key, entry);
    const isEnabled = entry.enabled === undefined ? true : !!entry.enabled;
    if (isEnabled) enabled.add(key);
  });

  // Object form: { "chat.text": true, ... }
  if (!Array.isArray(input) && input && typeof input === 'object') {
    Object.keys(input).forEach((key) => {
      if (key === 'features' || key === 'settings' || key === 'version') return;
      if (input[key]) enabled.add(key);
    });
  }

  store.features = enabled;
  store.featureMeta = meta;
  emit('features', { features: enabled, meta });
}

/** True when the flag is switched on for this account. */
export function hasFeature(key) {
  if (!key) return false;
  return store.features.has(key);
}

/**
 * Whether the feature list has been fetched from the server.
 *
 * A screen that shows "switched off" must not say it before the answer
 * arrives, or it would flash the wrong thing on a slow connection.
 */
export function featuresResolved() {
  return store.featureVersion !== null;
}

/** Any of the listed flags is enough. */
export function hasAnyFeature(keys) {
  return (keys || []).some((key) => hasFeature(key));
}

/** Label / description of a flag, for the admin and settings screens. */
export function featureInfo(key) {
  return store.featureMeta.get(key) || null;
}

export function setServerSettings(settings) {
  store.serverSettings = settings || {};
  emit('settings:servers', store.serverSettings);
}

/** A client setting exposed by the server (limits, coin name, thresholds). */
export function serverSetting(key, fallback) {
  const value = store.serverSettings ? store.serverSettings[key] : undefined;
  return value === undefined || value === null ? fallback : value;
}

/* ------------------------------------------------------------------ */
/* encryption status (server driven)                                   */
/* ------------------------------------------------------------------ */

/**
 * Decide the shield level for a context.
 *
 * The colour is never decided by a screen: it is derived from the payload of
 * GET /encryption/status. When the server sends an explicit context map we
 * use it verbatim; otherwise the documented protocol rules apply (only 1-on-1
 * chats and calls can be end-to-end encrypted).
 *
 * @param {'direct_chat'|'group_chat'|'status'|'feed'|'call'|'premium'|'groups'|'general'} context
 */
export function encryptionFor(context) {
  const raw = store.encryption;
  const fallbackNotice = 'The encryption status has not been loaded yet. Refresh to check whether this chat is end-to-end encrypted.';
  if (!raw) {
    return { level: 'transport', label: 'Transport encryption only', notice: fallbackNotice, available: false };
  }

  const contexts = raw.contexts && typeof raw.contexts === 'object' ? raw.contexts : null;
  let level = null;
  if (contexts && typeof contexts[context] === 'string') {
    level = contexts[context] === 'e2e' ? 'e2e' : 'transport';
  } else {
    const e2e = raw.e2e_enabled === true || raw.e2e_enabled === 1;
    const chats = raw.chats_encrypted === true || raw.chats_encrypted === 1;
    const calls = raw.calls_encrypted === true || raw.calls_encrypted === 1;
    if (context === 'direct_chat') level = e2e && chats ? 'e2e' : 'transport';
    else if (context === 'call') level = e2e && calls ? 'e2e' : 'transport';
    else level = 'transport';
  }

  return {
    level,
    label: level === 'e2e' ? 'End-to-end encrypted' : 'Transport encryption only',
    notice: raw.notice || '',
    available: true,
  };
}

export function setEncryption(payload) {
  store.encryption = payload || null;
  emit('encryption', store.encryption);
}

/* ------------------------------------------------------------------ */
/* conversations + messages                                            */
/* ------------------------------------------------------------------ */
export function setConversations(items) {
  store.conversations = Array.isArray(items) ? items : [];
  saveConversationList(store.conversations);
  emit('conversations', store.conversations);
}

export function upsertConversation(conversation) {
  if (!conversation || !conversation.id) return;
  const id = String(conversation.id);
  const index = store.conversations.findIndex((item) => String(item.id) === id);
  if (index === -1) store.conversations.unshift(conversation);
  else store.conversations[index] = { ...store.conversations[index], ...conversation };
  emit('conversations', store.conversations);
}

export function messagesFor(conversationId) {
  const key = String(conversationId);
  if (!store.messages.has(key)) store.messages.set(key, []);
  return store.messages.get(key);
}

export function setMessages(conversationId, messages) {
  store.messages.set(String(conversationId), Array.isArray(messages) ? messages : []);
  emit('messages', { conversationId: String(conversationId) });
}

export function appendMessages(conversationId, messages) {
  const key = String(conversationId);
  const current = messagesFor(key);
  const seen = new Set(current.map((message) => Number(message.id)));
  const merged = current.slice();
  (messages || []).forEach((message) => {
    if (!message || seen.has(Number(message.id))) return;
    seen.add(Number(message.id));
    merged.push(message);
  });
  merged.sort((a, b) => Number(a.id) - Number(b.id));
  store.messages.set(key, merged);
  emit('messages', { conversationId: key });
  return merged;
}

export function setTyping(conversationId, userIds) {
  store.typing.set(String(conversationId), Array.isArray(userIds) ? userIds : []);
  emit('typing', { conversationId: String(conversationId) });
}

export function totalUnread() {
  return store.conversations.reduce((sum, conversation) => sum + Number(conversation.unread_count || 0), 0);
}

/* ------------------------------------------------------------------ */
/* offline cache (last rendered conversations)                         */
/* ------------------------------------------------------------------ */
const CONVO_LIST_KEY = 'jiso.cache.conversations';
const CONVO_KEY_PREFIX = 'jiso.cache.conversation.';

export function saveConversationList(items) {
  try {
    localStorage.setItem(CONVO_LIST_KEY, JSON.stringify({ savedAt: Date.now(), items }));
  } catch (_) { /* quota or private mode */ }
}

export function readConversationList() {
  try {
    const raw = localStorage.getItem(CONVO_LIST_KEY);
    if (!raw) return [];
    const parsed = JSON.parse(raw);
    return Array.isArray(parsed.items) ? parsed.items : [];
  } catch (_) {
    return [];
  }
}

/** Keep the last rendered conversation so it can be read while offline. */
export function saveConversationSnapshot(conversationId, snapshot) {
  try {
    localStorage.setItem(
      CONVO_KEY_PREFIX + conversationId,
      JSON.stringify({ savedAt: Date.now(), ...snapshot }),
    );
  } catch (_) { /* quota or private mode */ }
}

export function readConversationSnapshot(conversationId) {
  try {
    const raw = localStorage.getItem(CONVO_KEY_PREFIX + conversationId);
    if (!raw) return null;
    const parsed = JSON.parse(raw);
    if (!parsed || !parsed.savedAt) return null;
    return parsed;
  } catch (_) {
    return null;
  }
}

export function clearConversationSnapshot(conversationId) {
  try { localStorage.removeItem(CONVO_KEY_PREFIX + conversationId); } catch (_) { /* ignore */ }
}

/* ------------------------------------------------------------------ */
/* notifications                                                       */
/* ------------------------------------------------------------------ */
export function setNotifications(items) {
  store.notifications = Array.isArray(items) ? items : [];
  emit('notifications', store.notifications);
}

export function unreadNotifications() {
  return store.notifications.filter((item) => !item.read_at && !item.read).length;
}
