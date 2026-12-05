/**
 * API client for the /api/v1 JSON envelope.
 *
 * Every backend response looks like one of:
 *   { "ok": true,  "data": {...}, "meta": {...} }
 *   { "ok": false, "error": { "code": "...", "message": "...", "details": {...} } }
 *
 * This module owns the bearer token, the refresh handshake and the mapping of
 * HTTP failures onto a single ApiError type so views never have to inspect a
 * raw response.
 */

export const API_BASE = '/api/v1';

const TOKEN_STORAGE_KEY = 'jiso.session.tokens';
const OFFLINE_QUEUE_DB = 'jiso-offline-queue';
const OFFLINE_QUEUE_STORE = 'requests';

/** @type {{access_token: string, refresh_token: string}|null} */
let tokens = null;

/** @type {(() => void)|null} */
let sessionExpiredHandler = null;

/** @type {(() => void)|null} */
let networkChangeHandler = null;

/** Single-flight refresh promise so parallel 401s trigger one refresh. */
let refreshPromise = null;

try {
  const raw = localStorage.getItem(TOKEN_STORAGE_KEY);
  if (raw) {
    const parsed = JSON.parse(raw);
    if (parsed && typeof parsed.access_token === 'string') tokens = parsed;
  }
} catch (_) {
  tokens = null;
}

export class ApiError extends Error {
  /**
   * @param {string} message
   * @param {{status?: number, code?: string, details?: object, cause?: any}} [opts]
   */
  constructor(message, opts = {}) {
    super(message);
    this.name = 'ApiError';
    this.status = opts.status ?? 0;
    this.code = opts.code ?? 'UNKNOWN';
    this.details = opts.details ?? {};
    if (opts.cause !== undefined) this.cause = opts.cause;
  }

  /** No network / the request never reached the server. */
  get isOffline() { return this.status === 0; }

  /** The endpoint is not implemented on the server yet. */
  get notAvailable() {
    if (this.code === 'ENDPOINT_NOT_AVAILABLE' || this.code === 'NOT_AVAILABLE') return true;
    return this.status === 404 && /endpoint not found/i.test(this.message);
  }

  /** The resource itself does not exist (distinct from a missing endpoint). */
  get notFound() { return this.status === 404 && !this.notAvailable; }

  get unauthorized() { return this.status === 401; }
  get forbidden() { return this.status === 403; }
  get termsRequired() { return this.code === 'TERMS_REQUIRED'; }
  get featureDisabled() { return this.code === 'FEATURE_DISABLED'; }
  get validation() { return this.status === 422; }
  get rateLimited() { return this.status === 429; }

  /** Field level validation errors, when the server sent them. */
  fields() {
    const fields = this.details && this.details.fields;
    return fields && typeof fields === 'object' ? fields : {};
  }

  /** The feature flag a FEATURE_DISABLED error refers to. */
  feature() {
    return this.details && typeof this.details.feature === 'string' ? this.details.feature : '';
  }
}

export function getTokens() { return tokens; }

export function setTokens(next) {
  if (!next || !next.access_token) {
    tokens = null;
    try { localStorage.removeItem(TOKEN_STORAGE_KEY); } catch (_) { /* private mode */ }
    return;
  }
  tokens = { access_token: next.access_token, refresh_token: next.refresh_token ?? '' };
  try { localStorage.setItem(TOKEN_STORAGE_KEY, JSON.stringify(tokens)); } catch (_) { /* private mode */ }
}

export function clearTokens() { setTokens(null); }

export function onSessionExpired(fn) { sessionExpiredHandler = fn; }
/* ------------------------------------------------------------------ */
/* Offline queue (IndexedDB)                                          */
/* ------------------------------------------------------------------ */

let offlineQueueDB = null;

function openOfflineQueueDB() {
  return new Promise((resolve, reject) => {
    if (offlineQueueDB) { resolve(offlineQueueDB); return; }
    if (!('indexedDB' in window)) { reject(new Error('IndexedDB not available')); return; }
    const request = indexedDB.open(OFFLINE_QUEUE_DB, 1);
    request.onupgradeneeded = () => {
      const db = request.result;
      if (!db.objectStoreNames.contains(OFFLINE_QUEUE_STORE)) {
        db.createObjectStore(OFFLINE_QUEUE_STORE, { keyPath: 'id', autoIncrement: true });
      }
    };
    request.onsuccess = () => { offlineQueueDB = request.result; resolve(offlineQueueDB); };
    request.onerror = () => reject(request.error);
  });
}

async function queueRequest(entry) {
  try {
    const db = await openOfflineQueueDB();
    return new Promise((resolve, reject) => {
      const tx = db.transaction(OFFLINE_QUEUE_STORE, 'readwrite');
      tx.objectStore(OFFLINE_QUEUE_STORE).add({ method: entry.method, path: entry.path, body: entry.body, createdAt: Date.now() });
      tx.oncomplete = () => resolve(true);
      tx.onerror = () => reject(tx.error);
    });
  } catch (_) { return false; }
}

async function getQueuedRequests() {
  try {
    const db = await openOfflineQueueDB();
    return new Promise((resolve, reject) => {
      const tx = db.transaction(OFFLINE_QUEUE_STORE, 'readonly');
      const request = tx.objectStore(OFFLINE_QUEUE_STORE).getAll();
      request.onsuccess = () => resolve(request.result || []);
      request.onerror = () => reject(request.error);
    });
  } catch (_) { return []; }
}

async function removeQueuedRequest(id) {
  try {
    const db = await openOfflineQueueDB();
    return new Promise((resolve, reject) => {
      const tx = db.transaction(OFFLINE_QUEUE_STORE, 'readwrite');
      tx.objectStore(OFFLINE_QUEUE_STORE).delete(id);
      tx.oncomplete = () => resolve(true);
      tx.onerror = () => reject(tx.error);
    });
  } catch (_) { return false; }
}

export async function processOfflineQueue() {
  const queued = await getQueuedRequests();
  if (!queued.length) return;
  queued.sort((a, b) => a.id - b.id);
  for (const entry of queued) {
    try {
      await request(entry.method, entry.path, { body: entry.body, retry: false });
      await removeQueuedRequest(entry.id);
    } catch (error) {
      if (error instanceof ApiError && (error.isOffline || error.unauthorized)) break;
      await removeQueuedRequest(entry.id);
    }
  }
}

export function onNetworkStatus(fn) { networkChangeHandler = fn; }

/** Build a query string, skipping null/undefined values. */
function buildQuery(query) {
  if (!query) return '';
  const params = new URLSearchParams();
  Object.keys(query).forEach((key) => {
    const value = query[key];
    if (value === undefined || value === null || value === '') return;
    if (Array.isArray(value)) {
      value.forEach((entry) => params.append(key + '[]', String(entry)));
      return;
    }
    params.set(key, String(value));
  });
  const out = params.toString();
  return out ? '?' + out : '';
}

async function readEnvelope(response) {
  const text = await response.text();
  if (!text) return null;
  try {
    return JSON.parse(text);
  } catch (_) {
    return null;
  }
}

function defaultMessage(status) {
  if (status === 401) return 'Your session has expired. Please sign in again.';
  if (status === 403) return 'You are not allowed to do that.';
  if (status === 404) return 'That endpoint is not available yet.';
  if (status === 429) return 'You are going a bit fast. Please try again shortly.';
  if (status >= 500) return 'Something went wrong on our side. Please try again.';
  return 'The request could not be completed.';
}

/**
 * Perform one API call.
 * @returns {Promise<{data: any, meta: object}>}
 */
async function request(method, path, options = {}) {
  // Absolute URL: works in the browser and in the head-less test harness.
  const url = new URL(API_BASE + path + buildQuery(options.query), location.origin);
  const headers = { Accept: 'application/json' };
  let body;

  if (options.formData) {
    body = options.formData; // the browser sets the multipart boundary
  } else if (options.body !== undefined) {
    headers['Content-Type'] = 'application/json';
    body = JSON.stringify(options.body);
  }

  const current = tokens;
  if (current && current.access_token) headers.Authorization = 'Bearer ' + current.access_token;
  Object.assign(headers, options.headers || {});

  let response;
  try {
    response = await fetch(url, {
      method,
      headers,
      body,
      signal: options.signal || undefined,
      credentials: 'same-origin',
      cache: 'no-store',
    });
  } catch (error) {
    if (error && error.name === 'AbortError') throw error;
    if (networkChangeHandler) networkChangeHandler(false);
    // Queue write requests for offline replay (excluding DELETE for safety)
    if (method !== 'GET' && method !== 'DELETE') {
      await queueRequest({ method, path, body: options.body });
      // Try to register background sync if available
      if ('serviceWorker' in navigator && 'SyncManager' in window) {
        try {
          const reg = await navigator.serviceWorker.ready;
          await reg.sync.register('jiso-offline-queue');
        } catch (_) { /* ignore */ }
      }
    }
    throw new ApiError('You appear to be offline. Reconnect to continue.', {
      status: 0,
      code: 'OFFLINE',
      cause: error,
    });
  }

  if (networkChangeHandler) networkChangeHandler(true);

  const envelope = await readEnvelope(response);

  if (!response.ok || (envelope && envelope.ok === false)) {
    const error = (envelope && envelope.error) || {};
    const apiError = new ApiError(error.message || defaultMessage(response.status), {
      status: response.status,
      code: error.code || 'HTTP_' + response.status,
      details: error,
    });

    // One transparent refresh + replay for expired access tokens.
    const isRefreshCall = path === '/auth/refresh';
    if (response.status === 401 && options.retry !== false && !isRefreshCall && tokens && tokens.refresh_token) {
      const refreshed = await refreshTokens();
      if (refreshed) {
        return request(method, path, { ...options, retry: false });
      }
      clearTokens();
      if (sessionExpiredHandler) sessionExpiredHandler();
      throw apiError;
    }

    if (response.status === 401 && isRefreshCall) {
      clearTokens();
      if (sessionExpiredHandler) sessionExpiredHandler();
    }

    throw apiError;
  }

  return {
    data: envelope ? envelope.data ?? null : null,
    meta: (envelope && envelope.meta) || {},
  };
}

async function refreshTokens() {
  if (!tokens || !tokens.refresh_token) return false;
  if (!refreshPromise) {
    refreshPromise = (async () => {
      try {
        const { data } = await request('POST', '/auth/refresh', {
          body: { refresh_token: tokens.refresh_token, device_id: deviceId() },
          retry: false,
        });
        if (data && data.tokens) {
          setTokens(data.tokens);
          if (data.features) {
            try { sessionStorage.setItem('jiso.features', JSON.stringify(data.features)); } catch (_) { /* ignore */ }
          }
          return true;
        }
        return false;
      } catch (_) {
        return false;
      } finally {
        refreshPromise = null;
      }
    })();
  }
  return refreshPromise;
}

/** A stable per-browser device id (used for session bookkeeping). */
export function deviceId() {
  const key = 'jiso.device_id';
  try {
    let id = localStorage.getItem(key);
    if (!id) {
      id = 'web-' + Math.random().toString(36).slice(2, 10) + Date.now().toString(36);
      localStorage.setItem(key, id);
    }
    return id;
  } catch (_) {
    return 'web-anonymous';
  }
}

export function deviceName() {
  const ua = (typeof navigator !== 'undefined' && navigator.userAgent) || 'Browser';
  if (/iPhone|iPad/i.test(ua)) return 'iOS browser';
  if (/Android/i.test(ua)) return 'Android browser';
  if (/Macintosh/i.test(ua)) return 'macOS browser';
  if (/Windows/i.test(ua)) return 'Windows browser';
  return 'Web browser';
}

export const api = {
  request,
  get: (path, options) => request('GET', path, options),
  post: (path, body, options) => request('POST', path, { ...options, body }),
  put: (path, body, options) => request('PUT', path, { ...options, body }),
  patch: (path, body, options) => request('PATCH', path, { ...options, body }),
  del: (path, options) => request('DELETE', path, options),

  /** Alias for `del` (DELETE requests). */
  delete: (path, options) => request('DELETE', path, options),

  /** Multipart upload (field name "file"). */
  upload: (path, file, options = {}) => {
    const form = new FormData();
    form.append('file', file, file.name || 'upload');
    if (options.fields) {
      Object.keys(options.fields).forEach((key) => form.append(key, String(options.fields[key])));
    }
    return request('POST', path, { ...options, formData: form });
  },
};
