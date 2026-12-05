/**
 * End-to-end encryption for 1-on-1 chats.
 *
 * The browser holds the only copy of the private key. The server stores the
 * public half so a contact can derive the same shared key, and nothing else:
 * a message that leaves this module is already ciphertext.
 *
 *   this device  --ECDH P-256-->  shared AES-GCM-256 key
 *   peer device  --ECDH P-256-->  (same key, never sent)
 *
 * When a contact has not published a key yet there is nothing to encrypt
 * with, so the message is sent in the clear and the conversation stays in the
 * amber state. Nothing is ever sent in the clear *while* a key exists.
 */

import { api } from './api.js';
import { currentUser } from './store.js';
import {
  isSupported as cryptoSupported,
  getIdentity,
  deriveSharedKey,
  encryptBody,
  decryptBody,
} from './crypto.js';

const DEVICE_ID_KEY = 'jiso.device.id';
const DEVICE_NAME_KEY = 'jiso.device.name';

/** @type {Promise<any>|null} */
let publishPromise = null;

/** The account the published key belongs to. */
let publishedFor = 0;

/** peerUserId -> CryptoKey */
const keyCache = new Map();

/** peers we already know have no published key: user id -> checked at */
const withoutKey = new Map();

/** How long a "this contact has no key" answer is trusted. */
const MISSING_KEY_TTL = 60000;

/** True when the browser can do the crypto. */
export function isSupported() {
  return cryptoSupported();
}

/** A stable id for this browser profile. */
export function deviceId() {
  try {
    let id = localStorage.getItem(DEVICE_ID_KEY);
    if (!id) {
      id = 'web-' + Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 10);
      localStorage.setItem(DEVICE_ID_KEY, id);
    }
    return id;
  } catch (_) {
    return 'web-' + Math.random().toString(36).slice(2, 12);
  }
}

/** A readable name for this device, shown to the contact. */
export function deviceName() {
  try {
    let name = localStorage.getItem(DEVICE_NAME_KEY);
    if (!name) {
      const agent = (typeof navigator !== 'undefined' && navigator.userAgent) || 'Web browser';
      name = agent.replace(/Mozilla\/[\d.]+/, '').replace(/\s+/g, ' ').trim().slice(0, 80) || 'Web browser';
      localStorage.setItem(DEVICE_NAME_KEY, name);
    }
    return name;
  } catch (_) {
    return 'Web browser';
  }
}

/**
 * Publish the identity key of this device. Safe to call often - the server
 * upserts the key of the device id.
 *
 * The key belongs to the account that is signed in, so a different account
 * publishes its own key and forgets the keys of the last one. A failed
 * attempt is not remembered: the next call tries again.
 *
 * @returns {Promise<any>} the identity, or null when it could not be published
 */
export function publishDeviceKey() {
  if (!isSupported()) return Promise.resolve(null);

  const user = currentUser() || {};
  const userId = Number(user.id || 0);
  if (userId && publishedFor && publishedFor !== userId) {
    // Another account is signed in: the caches of the last one are useless.
    publishPromise = null;
    keyCache.clear();
    withoutKey.clear();
  }
  if (userId) publishedFor = userId;
  if (publishPromise) return publishPromise;

  publishPromise = (async () => {
    try {
      const identity = await getIdentity();
      const publicKey = JSON.stringify(identity.publicJwk);
      await api.post('/encryption/device-keys', {
        device_id: deviceId(),
        device_name: deviceName(),
        identity_key: publicKey,
        // The device publishes one key; the server keeps it as the identity
        // of the device and as the prekey a contact encrypts to.
        signed_prekey: publicKey,
      });
      // The safety number is built from the keys of this table, so the key is
      // published there as well. Without it "Verify encryption" can never
      // show a number.
      await api.post('/encryption/keys', {
        device_id: deviceId(),
        public_key: publicKey,
        key_type: 'p256',
      });
      return identity;
    } catch (_) {
      // A failed attempt is not remembered: the next call tries again.
      publishPromise = null;
      return null;
    }
  })();

  return publishPromise;
}

/**
 * True when this device has a key that the server knows.
 */
export async function deviceKeyIsPublished() {
  if (!isSupported()) return false;
  try {
    const { data } = await api.get('/encryption/keys');
    const deviceKeys = (data && data.device_keys) || [];
    return deviceKeys.some((entry) => entry && entry.device_id === deviceId() && entry.identity_key);
  } catch (_) {
    return false;
  }
}

/**
 * The shared key with a contact.
 *
 * @param {number|string} peerUserId
 * @returns {Promise<CryptoKey|null>}
 */
export async function sharedKeyFor(peerUserId) {
  const id = Number(peerUserId);
  if (!id || id <= 0) return null;
  if (keyCache.has(id)) return keyCache.get(id);
  const checkedAt = withoutKey.get(id);
  if (checkedAt && Date.now() - checkedAt < MISSING_KEY_TTL) return null;

  try {
    const { data } = await api.get('/encryption/users/' + id + '/keys');
    const keys = (data && data.device_keys) || [];
    const usable = keys.filter((entry) => entry && entry.identity_key);
    if (!usable.length) {
      withoutKey.set(id, Date.now());
      return null;
    }
    const jwk = JSON.parse(usable[0].identity_key);
    const key = await deriveSharedKey(jwk);
    keyCache.set(id, key);
    return key;
  } catch (_) {
    return null;
  }
}

/**
 * Encrypt a text for a contact.
 *
 * @param {number|string} peerUserId
 * @param {string} text
 * @returns {Promise<{body_ciphertext: string, nonce: string}|null>}
 */
export async function encryptText(peerUserId, text) {
  const key = await sharedKeyFor(peerUserId);
  if (!key) return null;
  try {
    const encrypted = await encryptBody(String(text ?? ''), key);
    return {
      body_ciphertext: JSON.stringify({
        ciphertext: encrypted.ciphertext,
        iv: encrypted.iv,
        alg: encrypted.alg,
      }),
      nonce: encrypted.iv,
    };
  } catch (_) {
    return null;
  }
}

/**
 * Read an incoming message.
 *
 * @param {number|string} peerUserId
 * @param {object} message
 * @returns {Promise<string|null>} the plaintext, or null when it cannot be read
 */
export async function decryptMessage(peerUserId, message) {
  if (!message) return null;
  if (!message.e2e) return message.body || '';

  const raw = message.body_ciphertext || '';
  if (!raw) return null;

  let payload = null;
  try {
    payload = JSON.parse(raw);
  } catch (_) {
    payload = { ciphertext: raw, iv: message.nonce };
  }

  const key = await sharedKeyFor(peerUserId);
  if (!key) return null;

  try {
    return await decryptBody(
      { ciphertext: payload.ciphertext, iv: payload.iv || message.nonce },
      key,
    );
  } catch (_) {
    return null;
  }
}

/** Forget a cached shared key (used when a contact publishes a new device). */
export function forgetKey(peerUserId) {
  keyCache.delete(Number(peerUserId));
  withoutKey.delete(Number(peerUserId));
}

/** Forget every cached key (after a reset of the device identity). */
export function forgetAll() {
  keyCache.clear();
  withoutKey.clear();
}
