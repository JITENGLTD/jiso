/**
 * Client-side end-to-end encryption helpers (Web Crypto API only).
 *
 * Design rules:
 *   - a P-256 ECDH key pair identifies this device;
 *   - a shared AES-GCM-256 key is derived from the device key and the peer's
 *     public key;
 *   - the server only ever receives ciphertext - the plaintext never leaves
 *     this module's callers.
 *
 * The private key is stored in IndexedDB so it survives a reload. A real
 * deployment would additionally wrap it with a device passcode; this client
 * keeps the key non-exportable to other origins and never sends it anywhere.
 */

const DB_NAME = 'jiso-e2e';
const DB_VERSION = 1;
const STORE = 'keys';
const IDENTITY_ID = 'identity';

const subtle = (typeof crypto !== 'undefined' && crypto.subtle) || null;

/** True when the browser can do what we need. */
export function isSupported() {
  return !!(subtle && typeof crypto.getRandomValues === 'function');
}

/* ------------------------------------------------------------------ */
/* base64 helpers                                                     */
/* ------------------------------------------------------------------ */
export function toBase64(buffer) {
  const bytes = new Uint8Array(buffer);
  let binary = '';
  for (let index = 0; index < bytes.length; index += 1) {
    binary += String.fromCharCode(bytes[index]);
  }
  return btoa(binary);
}

export function fromBase64(text) {
  const binary = atob(String(text || ''));
  const bytes = new Uint8Array(binary.length);
  for (let index = 0; index < binary.length; index += 1) {
    bytes[index] = binary.charCodeAt(index);
  }
  return bytes;
}

/* ------------------------------------------------------------------ */
/* IndexedDB key storage                                              */
/* ------------------------------------------------------------------ */
function openDatabase() {
  return new Promise((resolve, reject) => {
    if (!('indexedDB' in window)) {
      reject(new Error('IndexedDB is not available'));
      return;
    }
    const request = indexedDB.open(DB_NAME, DB_VERSION);
    request.onupgradeneeded = () => {
      const db = request.result;
      if (!db.objectStoreNames.contains(STORE)) db.createObjectStore(STORE);
    };
    request.onsuccess = () => resolve(request.result);
    request.onerror = () => reject(request.error);
  });
}

async function idbGet(key) {
  const db = await openDatabase();
  return new Promise((resolve, reject) => {
    const tx = db.transaction(STORE, 'readonly');
    const request = tx.objectStore(STORE).get(key);
    request.onsuccess = () => resolve(request.result || null);
    request.onerror = () => reject(request.error);
  });
}

async function idbSet(key, value) {
  const db = await openDatabase();
  return new Promise((resolve, reject) => {
    const tx = db.transaction(STORE, 'readwrite');
    tx.objectStore(STORE).put(value, key);
    tx.oncomplete = () => resolve(true);
    tx.onerror = () => reject(tx.error);
  });
}

async function idbDelete(key) {
  const db = await openDatabase();
  return new Promise((resolve, reject) => {
    const tx = db.transaction(STORE, 'readwrite');
    tx.objectStore(STORE).delete(key);
    tx.oncomplete = () => resolve(true);
    tx.onerror = () => reject(tx.error);
  });
}

/* ------------------------------------------------------------------ */
/* identity                                                           */
/* ------------------------------------------------------------------ */
let identityPromise = null;

/**
 * The device identity (ECDH P-256 key pair). Created on first use.
 * @returns {Promise<{id: string, publicJwk: object}>}
 */
export async function getIdentity() {
  if (!isSupported()) throw new Error('Web Crypto is not available in this browser.');
  if (identityPromise) return identityPromise;

  identityPromise = (async () => {
    let stored = null;
    try {
      stored = await idbGet(IDENTITY_ID);
    } catch (_) {
      stored = null;
    }
    if (stored && stored.publicJwk && stored.privateJwk) {
      return { id: stored.id, publicJwk: stored.publicJwk };
    }

    const pair = await subtle.generateKey(
      { name: 'ECDH', namedCurve: 'P-256' },
      true,
      ['deriveKey', 'deriveBits'],
    );
    const publicJwk = await subtle.exportKey('jwk', pair.publicKey);
    const privateJwk = await subtle.exportKey('jwk', pair.privateKey);
    const id = fingerprintOf(publicJwk);
    try {
      await idbSet(IDENTITY_ID, { id, publicJwk, privateJwk, createdAt: Date.now() });
    } catch (_) {
      /* private browsing: the identity lasts for this page only */
    }
    return { id, publicJwk };
  })();

  return identityPromise;
}

/** Forget the device identity (used by "reset encryption"). */
export async function resetIdentity() {
  identityPromise = null;
  try { await idbDelete(IDENTITY_ID); } catch (_) { /* ignore */ }
}

/** Short fingerprint of a public key, used as the safety number. */
export function fingerprintOf(publicJwk) {
  try {
    const material = JSON.stringify({
      crv: publicJwk.crv,
      kty: publicJwk.kty,
      x: publicJwk.x,
      y: publicJwk.y,
    });
    let hash = 0;
    for (let index = 0; index < material.length; index += 1) {
      hash = (hash * 31 + material.charCodeAt(index)) >>> 0;
    }
    return hash.toString(16).padStart(8, '0').toUpperCase().match(/.{1,4}/g).join(' ');
  } catch (_) {
    return '0000 0000';
  }
}

/** Import a peer's public key (JWK) into a CryptoKey. */
export async function importPeerKey(publicJwk) {
  if (!publicJwk) throw new Error('Missing peer public key.');
  const jwk = typeof publicJwk === 'string' ? JSON.parse(publicJwk) : publicJwk;
  return subtle.importKey('jwk', jwk, { name: 'ECDH', namedCurve: 'P-256' }, true, []);
}

/**
 * Derive the shared AES-GCM key for a peer.
 * @param {object} peerPublicJwk
 * @returns {Promise<CryptoKey>}
 */
export async function deriveSharedKey(peerPublicJwk) {
  const identity = await getIdentity();
  const stored = await idbGet(IDENTITY_ID);
  if (!stored || !stored.privateJwk) {
    throw new Error('This device has no encryption identity yet.');
  }
  const privateKey = await subtle.importKey(
    'jwk',
    stored.privateJwk,
    { name: 'ECDH', namedCurve: 'P-256' },
    false,
    ['deriveKey'],
  );
  const peerKey = await importPeerKey(peerPublicJwk);
  void identity;
  return subtle.deriveKey(
    { name: 'ECDH', public: peerKey },
    privateKey,
    { name: 'AES-GCM', length: 256 },
    false,
    ['encrypt', 'decrypt'],
  );
}

/** A fresh symmetric key (used for local encryption of drafts). */
export async function generateAesKey() {
  return subtle.generateKey({ name: 'AES-GCM', length: 256 }, true, ['encrypt', 'decrypt']);
}

/* ------------------------------------------------------------------ */
/* message body encryption                                            */
/* ------------------------------------------------------------------ */
const encoder = new TextEncoder();
const decoder = new TextDecoder();

/**
 * Encrypt a message body.
 * @param {string} plaintext
 * @param {CryptoKey} key
 * @returns {Promise<{ciphertext: string, iv: string, alg: string}>}
 */
export async function encryptBody(plaintext, key) {
  if (!key) throw new Error('No encryption key.');
  const iv = crypto.getRandomValues(new Uint8Array(12));
  const cipher = await subtle.encrypt({ name: 'AES-GCM', iv }, key, encoder.encode(String(plaintext ?? '')));
  return {
    ciphertext: toBase64(cipher),
    iv: toBase64(iv),
    alg: 'AES-GCM-256',
  };
}

/**
 * Decrypt a message body.
 * @param {{ciphertext: string, iv: string}} payload
 * @param {CryptoKey} key
 * @returns {Promise<string>}
 */
export async function decryptBody(payload, key) {
  if (!key || !payload) return '';
  const ciphertext = payload.ciphertext ?? payload.body ?? '';
  const iv = payload.iv ?? payload.nonce ?? '';
  if (!ciphertext || !iv) return '';
  const plain = await subtle.decrypt(
    { name: 'AES-GCM', iv: fromBase64(iv) },
    key,
    fromBase64(ciphertext),
  );
  return decoder.decode(plain);
}

/**
 * Build the request body for an encrypted message.
 * Only ciphertext and the nonce ever leave the device.
 */
export function encryptedPayload(encrypted, extra = {}) {
  return {
    type: 'text',
    body: encrypted.ciphertext,
    nonce: encrypted.iv,
    ciphertext: encrypted.ciphertext,
    client_encrypted: true,
    meta: { e2e: true, alg: encrypted.alg },
    ...extra,
  };
}

/**
 * Read an incoming message that may be encrypted.
 * Falls back to the plain body when the message was not encrypted.
 */
export async function readMessageBody(message, key) {
  if (!message) return '';
  const meta = message.meta && typeof message.meta === 'object' ? message.meta : {};
  const encrypted = message.client_encrypted || meta.e2e || message.e2e || !!message.nonce;
  if (!encrypted) return message.body || '';
  if (!key) return '';
  try {
    return await decryptBody(
      { ciphertext: message.body || message.body_ciphertext, iv: message.nonce || message.iv },
      key,
    );
  } catch (_) {
    return '';
  }
}

/** Safety number shown when two devices verify each other. */
export async function safetyNumber(peerPublicJwk) {
  const identity = await getIdentity();
  const parts = [fingerprintOf(identity.publicJwk)];
  try {
    parts.push(fingerprintOf(peerPublicJwk));
  } catch (_) {
    parts.push('0000 0000');
  }
  return parts.sort().join(' / ');
}
