/**
 * The friend requests of the caller.
 *
 * The count is kept for a short while, so the badge on the Friends entry
 * does not ask the server on every screen.
 */
import { api } from './api.js';

let cached = { count: null, at: 0 };
const FRESH_FOR_MS = 20000;

/**
 * How many friend requests are waiting for the caller.
 *
 * @param {{force?: boolean}} [options]
 * @returns {Promise<number>}
 */
export async function friendRequestCount(options = {}) {
  const fresh = Date.now() - cached.at < FRESH_FOR_MS;
  if (!options.force && fresh && cached.count !== null) {
    return cached.count;
  }
  try {
    const { data, meta } = await api.get('/friends/requests', { query: { limit: 1 } });
    const total = meta && meta.total !== undefined
      ? Number(meta.total)
      : ((data && data.items) || []).length;
    cached = { count: Number.isFinite(total) ? total : 0, at: Date.now() };
    return cached.count;
  } catch (_) {
    // The badge keeps the last known number when the server cannot answer.
    return cached.count === null ? 0 : cached.count;
  }
}

/** The count is asked again after a request was answered. */
export function forgetFriendRequests() {
  cached = { count: null, at: 0 };
}
