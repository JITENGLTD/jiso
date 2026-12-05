/**
 * The parity of the encryption of the mobile client with the web client.
 *
 * The mobile client of JiSo is a port of public/assets/js/crypto.js and
 * public/assets/js/e2e.js. Two clients that encrypt differently cannot
 * read each other, and their safety numbers do not match, so the
 * agreement is measured here instead of being assumed.
 *
 * Run it with node (the WebCrypto of Node is the same one the browser
 * uses):
 *
 *     node tests/e2e_parity.mjs
 */
import { webcrypto } from 'node:crypto';

const subtle = webcrypto.subtle;

const P = BigInt('0xFFFFFFFF00000001000000000000000000000000FFFFFFFFFFFFFFFFFFFFFFFF');
const A = P - BigInt(3);
const GX = BigInt('0x6B17D1F2E12C4247F8BCE6E563A440F277037D812DEB33A0F4A13945D898C296');
const GY = BigInt('0x4FE342E2FE1A7F9B8EE7EB4A7C0F9E162BCE33576B315ECECBB6406837BF51F5');

const mod = (v) => ((v % P) + P) % P;
function egcd(a, b) {
  if (b === BigInt(0)) return [a, BigInt(1), BigInt(0)];
  const [g, x1, y1] = egcd(b, a % b);
  return [g, y1, x1 - (a / b) * y1];
}
function modInverse(a, m) {
  const g = egcd(((a % m) + m) % m, m);
  if (g[0] !== BigInt(1)) throw new Error('not invertible');
  return ((g[1] % m) + m) % m;
}
const dbl = (pt) => {
  if (pt === null || pt.y === BigInt(0)) return null;
  const lambda = mod((BigInt(3) * pt.x * pt.x + A) * modInverse(mod(BigInt(2) * pt.y), P));
  const x = mod(lambda * lambda - BigInt(2) * pt.x);
  const y = mod(lambda * (pt.x - x) - pt.y);
  return { x, y };
};
const add = (p1, p2) => {
  if (p1 === null) return p2;
  if (p2 === null) return p1;
  if (p1.x === p2.x) {
    if (mod(p1.y + p2.y) === BigInt(0)) return null;
    return dbl(p1);
  }
  const lambda = mod((p2.y - p1.y) * modInverse(mod(p2.x - p1.x), P));
  const x = mod(lambda * lambda - p1.x - p2.x);
  const y = mod(lambda * (p1.x - x) - p1.y);
  return { x, y };
};
const mul = (k, pt) => {
  let result = null;
  let addend = pt;
  for (let bit = k.toString(2).length - 1; bit >= 0; bit--) {
    result = dbl(result);
    if (((k >> BigInt(bit)) & BigInt(1)) === BigInt(1)) result = add(result, addend);
  }
  return result;
};
const toBytes = (v, len) => {
  const mask = (BigInt(1) << BigInt(len * 8)) - BigInt(1);
  let rest = v & mask;
  const out = new Uint8Array(len);
  for (let i = len - 1; i >= 0; i--) { out[i] = Number(rest & BigInt(0xFF)); rest >>= BigInt(8); }
  return out;
};
const b64url = (bytes) => Buffer.from(bytes).toString('base64url');
const b64std = (bytes) => Buffer.from(bytes).toString('base64');
const b64stdDecode = (text) => new Uint8Array(Buffer.from(text, 'base64'));
const hexOf = (value) => '0x' + Buffer.from(b64urlDecode(value)).toString('hex');
const b64urlDecode = (text) => new Uint8Array(Buffer.from(text.replace(/-/g, '+').replace(/_/g, '/'), 'base64'));

// The fingerprint of lib/crypto/e2ee.dart.
function fingerprintOf(jwk) {
  const material = '{"crv":"' + jwk.crv + '","kty":"' + jwk.kty + '","x":"' + jwk.x + '","y":"' + jwk.y + '"}';
  let hash = 0;
  for (let i = 0; i < material.length; i++) hash = (hash * 31 + material.charCodeAt(i)) >>> 0;
  const hex = hash.toString(16).padStart(8, '0').toUpperCase();
  return hex.substring(0, 4) + ' ' + hex.substring(4, 8);
}

// The fingerprint of public/assets/js/crypto.js.
function fingerprintOfWeb(jwk) {
  const material = JSON.stringify({ crv: jwk.crv, kty: jwk.kty, x: jwk.x, y: jwk.y });
  let hash = 0;
  for (let index = 0; index < material.length; index += 1) {
    hash = (hash * 31 + material.charCodeAt(index)) >>> 0;
  }
  return hash.toString(16).padStart(8, '0').toUpperCase().match(/.{1,4}/g).join(' ');
}

let failures = 0;
const check = (name, ok, extra) => {
  if (!ok) failures += 1;
  console.log((ok ? 'PASS  ' : 'FAIL  ') + name + (extra ? '   ' + extra : ''));
};

const pairA = await subtle.generateKey({ name: 'ECDH', namedCurve: 'P-256' }, true, ['deriveKey', 'deriveBits']);
const pairB = await subtle.generateKey({ name: 'ECDH', namedCurve: 'P-256' }, true, ['deriveKey', 'deriveBits']);
const jwkA = await subtle.exportKey('jwk', pairA.publicKey);
const jwkB = await subtle.exportKey('jwk', pairB.publicKey);
const privJwkA = await subtle.exportKey('jwk', pairA.privateKey);
const privJwkB = await subtle.exportKey('jwk', pairB.privateKey);

const dA = BigInt(hexOf(privJwkA.d));
const pointA = mul(dA, { x: GX, y: GY });
check('public x matches WebCrypto', b64url(toBytes(pointA.x, 32)) === jwkA.x);
check('public y matches WebCrypto', b64url(toBytes(pointA.y, 32)) === jwkA.y);
check('the JWK of WebCrypto has no base64 padding', !jwkA.x.includes('='));

const webSecret = new Uint8Array(await subtle.deriveBits({ name: 'ECDH', public: pairB.publicKey }, pairA.privateKey, 256));
const shared = mul(dA, { x: BigInt(hexOf(jwkB.x)), y: BigInt(hexOf(jwkB.y)) });
const mySecret = toBytes(shared.x, 32);
check('raw ECDH secret equals WebCrypto deriveBits', Buffer.from(mySecret).equals(Buffer.from(webSecret)));

const dB = BigInt(hexOf(privJwkB.d));
const sharedB = mul(dB, { x: BigInt(hexOf(jwkA.x)), y: BigInt(hexOf(jwkA.y)) });
check('the raw ECDH secret is symmetric', Buffer.from(toBytes(sharedB.x, 32)).equals(Buffer.from(mySecret)));

const iv = webcrypto.getRandomValues(new Uint8Array(12));
const plaintext = 'Hello JiSo, this is the body of an encrypted message.';
const webKey = await subtle.deriveKey({ name: 'ECDH', public: pairB.publicKey }, pairA.privateKey, { name: 'AES-GCM', length: 256 }, false, ['encrypt', 'decrypt']);
const webCipher = new Uint8Array(await subtle.encrypt({ name: 'AES-GCM', iv }, webKey, new TextEncoder().encode(plaintext)));
const rawKey = await subtle.importKey('raw', webSecret, { name: 'AES-GCM' }, false, ['encrypt', 'decrypt']);
const plainBack = new TextDecoder().decode(await subtle.decrypt({ name: 'AES-GCM', iv }, rawKey, webCipher));
check('the raw secret is the AES-GCM key of WebCrypto', plainBack === plaintext);
check('WebCrypto writes ciphertext+tag', webCipher.length === plaintext.length + 16);

const bodyCiphertext = JSON.stringify({ ciphertext: b64std(webCipher), iv: b64std(iv), alg: 'AES-GCM-256' });
const parsed = JSON.parse(bodyCiphertext);
check('body_ciphertext is standard base64', !b64std(webCipher).includes('-') && !b64std(webCipher).includes('_'));
check('the payload of the web client decrypts',
  new TextDecoder().decode(await subtle.decrypt({ name: 'AES-GCM', iv: b64stdDecode(parsed.iv) }, rawKey, b64stdDecode(parsed.ciphertext))) === plaintext);

check('fingerprint matches the web client (own)', fingerprintOf(jwkA) === fingerprintOfWeb(jwkA), fingerprintOf(jwkA));
check('fingerprint matches the web client (peer)', fingerprintOf(jwkB) === fingerprintOfWeb(jwkB), fingerprintOf(jwkB));
const parts = [fingerprintOf(jwkA), fingerprintOf(jwkB)].sort();
check('the safety number has two groups of four', parts.join(' / ').split(' / ').every((p) => p.length === 9));

console.log('');
console.log(failures === 0 ? 'ALL PARITY CHECKS PASSED' : failures + ' CHECK(S) FAILED');
process.exit(failures === 0 ? 0 : 1);
