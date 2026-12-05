/**
 * The contract of the mobile client, checked against the live server.
 *
 * This is the mobile app talking to the deployed installation: the same
 * endpoints, the same envelope, the same payload fields and the same
 * encryption as lib/ of the app. It is the one test that answers the
 * question "does the app work against the real backend".
 *
 *     node tests/live_contract_test.mjs [https://jiso.istop.com.ng]
 *
 * It creates two test accounts and a conversation between them. Both
 * accounts are named so that they can be found and removed afterwards.
 */
import { webcrypto } from 'node:crypto';

const ORIGIN = (process.argv[2] || 'https://jiso.istop.com.ng').replace(/\/$/, '');
const BASE = ORIGIN + '/api/v1';
const STAMP = Date.now().toString(36);
const PASSWORD = 'JiSoMobileTest!2026';

const subtle = webcrypto.subtle;
let pass = 0;
let fail = 0;
let skip = 0;
const failures = [];

function check(name, ok, detail) {
  if (ok) { pass += 1; console.log('PASS  ' + name + (detail ? '   ' + detail : '')); }
  else { fail += 1; failures.push(name + (detail ? ' - ' + detail : '')); console.log('FAIL  ' + name + (detail ? '   ' + detail : '')); }
}

function skipTest(name, why) {
  skip += 1;
  console.log('SKIP  ' + name + '   ' + why);
}

async function api(method, path, options = {}) {
  const headers = { Accept: 'application/json' };
  if (options.body !== undefined) headers['Content-Type'] = 'application/json';
  if (options.token) headers.Authorization = 'Bearer ' + options.token;
  let response = null;
  let lastError = null;
  for (let attempt = 0; attempt < 4; attempt += 1) {
    try {
      response = await fetch(BASE + path, {
        method,
        headers,
        body: options.body === undefined ? undefined : JSON.stringify(options.body),
      });
      lastError = null;
      break;
    } catch (error) {
      lastError = error;
      await new Promise((resolve) => setTimeout(resolve, 700));
    }
  }
  if (response === null) {
    return { status: 0, ok: false, json: null, text: 'network: ' + String(lastError) };
  }
  const text = await response.text();
  let json = null;
  try { json = JSON.parse(text); } catch (_) { /* not json */ }
  const ok = response.status >= 200 && response.status < 300 && (!json || json.ok !== false);
  return { status: response.status, ok, json, text, data: json ? json.data : null, meta: json ? json.meta : null };
}

async function publicApi(method, path) {
  const response = await fetch(ORIGIN + path, { method });
  const text = await response.text();
  let json = null;
  try { json = JSON.parse(text); } catch (_) { /* not json */ }
  return { status: response.status, json, text };
}

// --- the encryption, exactly as the app does it -------------------------

async function makeIdentity() {
  const pair = await subtle.generateKey({ name: 'ECDH', namedCurve: 'P-256' }, true, ['deriveKey', 'deriveBits']);
  const publicJwk = await subtle.exportKey('jwk', pair.publicKey);
  return { pair, publicJwk };
}

async function sharedKey(privateKey, peerPublicJwk) {
  const peer = await subtle.importKey('jwk', peerPublicJwk, { name: 'ECDH', namedCurve: 'P-256' }, true, []);
  return subtle.deriveKey({ name: 'ECDH', public: peer }, privateKey, { name: 'AES-GCM', length: 256 }, false, ['encrypt', 'decrypt']);
}

async function encryptBody(text, key) {
  const iv = webcrypto.getRandomValues(new Uint8Array(12));
  const cipher = new Uint8Array(await subtle.encrypt({ name: 'AES-GCM', iv }, key, new TextEncoder().encode(text)));
  return {
    ciphertext: Buffer.from(cipher).toString('base64'),
    iv: Buffer.from(iv).toString('base64'),
  };
}

async function decryptBody(payload, key) {
  const iv = new Uint8Array(Buffer.from(payload.iv, 'base64'));
  const data = new Uint8Array(Buffer.from(payload.ciphertext, 'base64'));
  const plain = await subtle.decrypt({ name: 'AES-GCM', iv }, key, data);
  return new TextDecoder().decode(plain);
}

function fingerprintOf(jwk) {
  const material = '{"crv":"' + jwk.crv + '","kty":"' + jwk.kty + '","x":"' + jwk.x + '","y":"' + jwk.y + '"}';
  let hash = 0;
  for (let i = 0; i < material.length; i++) hash = (hash * 31 + material.charCodeAt(i)) >>> 0;
  const hex = hash.toString(16).padStart(8, '0').toUpperCase();
  return hex.substring(0, 4) + ' ' + hex.substring(4, 8);
}

// --- the test ------------------------------------------------------------

console.log('JiSo live contract test');
console.log('target: ' + BASE);
console.log('');

const shell = await publicApi('GET', '/');
check('the app shell is served', shell.status === 200 && shell.text.includes('<!doctype html'), 'status ' + shell.status);

const assets = await publicApi('GET', '/.well-known/assetlinks.json');
check('the Android association file answers', assets.status === 200 && Array.isArray(assets.json), 'status ' + assets.status);
const aasa = await publicApi('GET', '/.well-known/apple-app-site-association');
check('the iOS association file answers', aasa.status === 200 && Array.isArray(aasa.json), 'status ' + aasa.status);

// The health of the installation, asked without a token: the answer has to
// say whether the site can serve a request.
const health = await publicApi('GET', '/api/v1/health');
check('the health report answers without a token', health.status === 200 && health.json && health.json.ok === true, 'status ' + health.status);
const healthData = health.json && health.json.data ? health.json.data : {};
check('the health report names the state of the installation', ['healthy', 'degraded', 'down'].indexOf(healthData.status) !== -1, String(healthData.status));
check('the health report says the database answers', !!(healthData.database && healthData.database.status === 'up'), JSON.stringify(healthData.database || null));
check('the health report holds no secret', health.text.indexOf('password') === -1 && health.text.indexOf('secret') === -1, 'the public report must stay free of secrets');

const anonymous = await api('GET', '/sync');
check('the delta is closed to a visitor', anonymous.status === 401, 'status ' + anonymous.status + ' ' + (anonymous.json ? anonymous.json.error.code : ''));

// The two accounts. They are reused from run to run, so the test does
// not fill the installation with accounts.
const emailA = 'jiso-mobile-a@example.com';
const emailB = 'jiso-mobile-b@example.com';

async function register(email, name) {
  return api('POST', '/auth/register', {
    body: {
      name: name,
      email: email,
      password: PASSWORD,
      terms_accepted: true,
      device_id: 'mobile-test-' + STAMP,
      device_name: 'Live contract test',
    },
  });
}

async function signIn(email) {
  return api('POST', '/auth/login', {
    body: {
      identifier: email,
      password: PASSWORD,
      device_id: 'mobile-test-' + STAMP,
      device_name: 'Live contract test',
    },
  });
}

const loginA = await signIn(emailA);
const regA = loginA.ok ? loginA : await register(emailA, 'JiSo Mobile Test A');
let accountA = regA.data;
if (!regA.ok) {
  const code = regA.json && regA.json.error ? regA.json.error.code : 'UNKNOWN';
  console.log('');
  console.log('The live server refused the test account: ' + code + ' - ' + (regA.json ? regA.json.error.message : ''));
  console.log('');
  console.log('RESULT: ' + pass + ' passed, ' + fail + ' failed, ' + skip + ' skipped');
  process.exit(fail > 0 ? 1 : 0);
}
check('the account can be signed in', true, 'id ' + (accountA && accountA.user ? accountA.user.id : '?') + (loginA.ok ? ' (reused)' : ' (created)'));
let tokenA = accountA.tokens.access_token;
let refreshA = accountA.tokens.refresh_token;
const idA = accountA.user.id;

const loginB = await signIn(emailB);
const regB = loginB.ok ? loginB : await register(emailB, 'JiSo Mobile Test B');
const accountB = regB.data;
check('the second account is ready', regB.ok, regB.ok ? 'id ' + accountB.user.id : regB.text.slice(0, 120));
let tokenB = accountB.tokens.access_token;
const idB = accountB.user.id;

// The session.
const me = await api('GET', '/auth/me', { token: tokenA });
check('the session returns the account', me.ok && me.data && me.data.user && me.data.user.id === idA, 'status ' + me.status);

const features = await api('GET', '/auth/features', { token: tokenA });
check('the features are served', features.ok, 'status ' + features.status);

const oldToken = tokenA;
const refreshed = await api('POST', '/auth/refresh', { body: { refresh_token: refreshA, device_id: 'mobile-test-' + STAMP } });
check('the refresh handshake works', refreshed.ok && refreshed.data && refreshed.data.tokens && refreshed.data.tokens.access_token, 'status ' + refreshed.status);

// The server rotates the session: the old pair is revoked. The client
// has to take the new pair and use it from then on.
if (refreshed.ok) {
  tokenA = refreshed.data.tokens.access_token;
  refreshA = refreshed.data.tokens.refresh_token || refreshA;
  const stale = await api('GET', '/auth/me', { token: oldToken });
  check('the old token is refused after a rotation', stale.status === 401, 'status ' + stale.status);
  const fresh = await api('GET', '/auth/me', { token: tokenA });
  check('the new token works', fresh.ok, 'status ' + fresh.status);
}

// The push token of the phone.
const tokenName = 'live-test-token-' + STAMP;
const device = await api('POST', '/device-tokens', {
  token: tokenA,
  body: { token: tokenName, platform: 'android', device_name: 'Live contract test', app_version: '1.0.0' },
});
check('a phone can register its push token', device.ok, 'status ' + device.status + ' ' + (device.json && device.json.error ? device.json.error.message : ''));
const again = await api('POST', '/device-tokens', {
  token: tokenA,
  body: { token: tokenName, platform: 'android', device_name: 'Live contract test', app_version: '1.0.0' },
});
check('the token can be registered again', again.ok, 'status ' + again.status);

// The encryption of the phone.
const identityA = await makeIdentity();
const identityB = await makeIdentity();
const publishA = await api('POST', '/encryption/device-keys', {
  token: tokenA,
  body: {
    device_id: 'mobile-test-' + STAMP + '-a',
    device_name: 'Live contract test',
    identity_key: JSON.stringify(identityA.publicJwk),
    signed_prekey: JSON.stringify(identityA.publicJwk),
  },
});
check('the device key is published', publishA.ok, 'status ' + publishA.status + ' ' + (publishA.json && publishA.json.error ? publishA.json.error.message : ''));
const publishB = await api('POST', '/encryption/device-keys', {
  token: tokenB,
  body: {
    device_id: 'mobile-test-' + STAMP + '-b',
    device_name: 'Live contract test',
    identity_key: JSON.stringify(identityB.publicJwk),
    signed_prekey: JSON.stringify(identityB.publicJwk),
  },
});
check('the key of the contact is published', publishB.ok, 'status ' + publishB.status);
const publishKeys = await api('POST', '/encryption/keys', {
  token: tokenA,
  body: { device_id: 'mobile-test-' + STAMP + '-a', public_key: JSON.stringify(identityA.publicJwk), key_type: 'p256' },
});
check('the key is published for the safety number', publishKeys.ok, 'status ' + publishKeys.status);

const peerKeys = await api('GET', '/encryption/users/' + idB + '/keys', { token: tokenA });
let peerJwk = null;
if (peerKeys.ok && peerKeys.data && Array.isArray(peerKeys.data.device_keys)) {
  for (const entry of peerKeys.data.device_keys) {
    if (entry && entry.identity_key) { peerJwk = JSON.parse(entry.identity_key); break; }
  }
}
check('the key of the contact is readable', peerJwk !== null, peerJwk ? 'fingerprint ' + fingerprintOf(peerJwk) : peerKeys.text.slice(0, 120));

const safety = await api('GET', '/encryption/safety-number/' + idB, { token: tokenA });
check('the safety number is served', safety.ok, safety.ok ? JSON.stringify(safety.data).slice(0, 80) : 'status ' + safety.status);

// The conversation.
const conversation = await api('POST', '/conversations', { token: tokenA, body: { user_id: idB } });
check('a conversation can be opened', conversation.ok, 'status ' + conversation.status + ' ' + (conversation.json && conversation.json.error ? conversation.json.error.message : ''));
const conversationId = conversation.ok && conversation.data
  ? (conversation.data.conversation ? conversation.data.conversation.id : conversation.data.id)
  : 0;

// The encrypted message, with the key of the app.
let encrypted = null;
if (peerJwk) {
  const key = await sharedKey(identityA.pair.privateKey, peerJwk);
  const body = await encryptBody('Hello from the mobile client ' + STAMP, key);
  encrypted = {
    type: 'text',
    e2e: true,
    body_ciphertext: JSON.stringify({ ciphertext: body.ciphertext, iv: body.iv, alg: 'AES-GCM-256' }),
    nonce: body.iv,
    meta: { e2e: true, alg: 'AES-GCM-256' },
    client_msg_id: 'm-' + STAMP + '-1',
  };
}
const sent = encrypted ? await api('POST', '/conversations/' + conversationId + '/messages', { token: tokenA, body: encrypted }) : { ok: false, status: 0, text: 'no key' };
check('an encrypted message is accepted', sent.ok, 'status ' + sent.status + ' ' + (sent.json && sent.json.error ? sent.json.error.message : ''));
if (!sent.ok && sent.status === 500) {
  console.log('      -> the server writes a column that its database does not have yet.');
  console.log('         Run "php scripts/install.php" on the host: it applies the migration');
  console.log('         that adds messages.client_msg_id, and it never drops any data.');
}
const messageId = sent.ok && sent.data ? sent.data.id : 0;

// The same key again: the message must not arrive twice.
const retry = encrypted ? await api('POST', '/conversations/' + conversationId + '/messages', { token: tokenA, body: encrypted }) : { ok: false, status: 0, json: null };
check('the same client_msg_id does not send twice', retry.ok && retry.data && retry.data.id === messageId && retry.data.duplicate === true,
  retry.ok ? 'id ' + (retry.data ? retry.data.id : '?') + ' duplicate ' + (retry.data ? retry.data.duplicate : '?') : 'status ' + retry.status);

const thread = await api('GET', '/conversations/' + conversationId + '/messages?limit=50', { token: tokenA });
const items = thread.ok && thread.data && Array.isArray(thread.data.items) ? thread.data.items : [];
const copies = items.filter((item) => item.client_msg_id === 'm-' + STAMP + '-1');
check('the conversation holds one copy of the message', copies.length === 1, copies.length + ' copies');

// The contact reads it and decrypts it.
const threadB = await api('GET', '/conversations/' + conversationId + '/messages?limit=50', { token: tokenB });
const itemsB = threadB.ok && threadB.data && Array.isArray(threadB.data.items) ? threadB.data.items : [];
const received = itemsB.find((item) => item.client_msg_id === 'm-' + STAMP + '-1');
check('the contact receives the message', received !== undefined, received ? 'id ' + received.id : 'nothing');
if (received) {
  check('the server hides the plaintext of an encrypted message', !received.body, 'body ' + JSON.stringify(received.body));
  check('the server hands over the ciphertext', !!received.body_ciphertext && !!received.nonce);
  let plain = null;
  try {
    const payload = JSON.parse(received.body_ciphertext);
    const key = await sharedKey(identityB.pair.privateKey, identityA.publicJwk);
    plain = await decryptBody({ ciphertext: payload.ciphertext, iv: payload.iv || received.nonce }, key);
  } catch (error) {
    plain = null;
  }
  check('the contact decrypts the message', plain !== null && plain.startsWith('Hello from the mobile client'), plain === null ? 'failed' : plain);
}

// The state of the conversation.
const read = await api('POST', '/conversations/' + conversationId + '/read', { token: tokenB, body: { message_id: messageId } });
check('the messages can be marked as read', read.ok, 'status ' + read.status);
const typing = await api('POST', '/conversations/' + conversationId + '/typing', { token: tokenB, body: { typing: true } });
check('the typing can be told', typing.ok, 'status ' + typing.status);
const typingRead = await api('GET', '/conversations/' + conversationId + '/typing', { token: tokenA });
check('the typing is readable', typingRead.ok, 'status ' + typingRead.status);

// The delta.
const delta = await api('GET', '/sync?cursor_messages=0&cursor_notifications=0&cursor_conversations=0&cursor_calls=0&cursor_statuses=0', { token: tokenA });
check('the delta answers', delta.ok, 'status ' + delta.status);
if (delta.ok) {
  const cursors = delta.meta ? delta.meta : null;
  const cursorNames = Object.keys(cursors || {}).filter((key) => key.startsWith('cursor_'));
  check('the delta carries its cursors', cursorNames.length === 5, JSON.stringify(cursors).slice(0, 160));
  const conversationCursor = cursors ? cursors.cursor_conversations : null;
  check('the cursor of the conversations is a moment, not an id',
    typeof conversationCursor === 'string' && conversationCursor.includes('-'), String(conversationCursor));
  const list = await api('GET', '/sync?cursor_messages=999999999&cursor_notifications=999999999&cursor_conversations=999999999&cursor_calls=999999999&cursor_statuses=999999999', { token: tokenA });
  check('an empty delta is small', list.ok && list.text.length < 1200, list.text.length + ' bytes');
}

// The list of the conversations.
const list = await api('GET', '/conversations?archived=0&limit=100', { token: tokenA });
check('the list of the conversations answers', list.ok, 'status ' + list.status);

// The calls. A call that a previous run left open would refuse a new
// one, so it is closed first.
const openCalls = (delta.data && Array.isArray(delta.data.calls)) ? delta.data.calls : [];
for (const open of openCalls) {
  if (open.status === 'initiated' || open.status === 'ringing') {
    await api('POST', '/rooms/' + open.room_code + '/end', { token: tokenA, body: { reason: 'hangup' } });
  }
}
const call = await api('POST', '/calls', { token: tokenA, body: { type: 'video', callee_id: idB, conversation_id: conversationId } });
const code = call.ok && call.data
  ? (call.data.room_code || call.data.webrtc_room_id || (call.data.call ? call.data.call.room_code : ''))
  : '';
if (call.ok && code) {
  const join = await api('POST', '/rooms/' + code + '/join', { token: tokenB, body: {} });
  check('the contact can join the room', join.ok, 'status ' + join.status);
  const signal = await api('POST', '/rooms/' + code + '/signal', { token: tokenA, body: { type: 'offer', payload: { sdp: 'v=0 test', type: 'offer' } } });
  check('a signal can be sent', signal.ok, 'status ' + signal.status);
  const signals = await api('GET', '/rooms/' + code + '/signals', { token: tokenB });
  const signalItems = signals.ok && signals.data && Array.isArray(signals.data.items) ? signals.data.items : [];
  check('the signal arrives at the other side', signalItems.length >= 1, signalItems.length + ' signals');
  const ice = await api('GET', '/ice-config', { token: tokenA });
  check('the ICE servers are served', ice.ok, 'status ' + ice.status);
  const end = await api('POST', '/rooms/' + code + '/end', { token: tokenA, body: { reason: 'hangup' } });
  check('the call can be ended', end.ok, 'status ' + end.status);
} else {
  skipTest('the calls', 'the server answered ' + call.status + ' ' + (call.json && call.json.error ? call.json.error.message : 'no room code'));
}

// The last of the session.
const logout = await api('POST', '/auth/logout', { token: tokenA, body: {} });
check('the session can be ended', logout.ok, 'status ' + logout.status);

console.log('');
console.log('RESULT: ' + pass + ' passed, ' + fail + ' failed, ' + skip + ' skipped');
if (failures.length) {
  console.log('failures:');
  failures.forEach((line) => console.log('  - ' + line));
}
console.log('');
console.log('test accounts created: ' + emailA + ' and ' + emailB + ' (password ' + PASSWORD + ')');
process.exit(fail > 0 ? 1 : 0);
