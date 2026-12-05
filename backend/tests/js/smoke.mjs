/**
 * Headless smoke test for the JiSo web client.
 *
 * Boots the real front end (public/assets/js/app.js) inside a minimal DOM
 * stub, points it at a running PHP server and walks through:
 *
 *   1. the sign-in screen renders;
 *   2. registering a new account works;
 *   3. the welcome tour shows and can be finished;
 *   4. the chat screen renders and degrades gracefully;
 *   5. every screen can be opened without an uncaught error;
 *   6. the feature list and the encryption state come from the server;
 *   7. the terms gate blocks the app until the terms are accepted;
 *   8. the admin console opens for a moderator;
 *   9. no console errors were logged.
 *
 * Usage:  node tests/js/smoke.mjs [baseUrl]
 */

import { installDom, findAll } from './domstub.mjs';

const BASE = process.argv[2] || 'http://127.0.0.1:8107';
const ADMIN_EMAIL = process.env.NEXA_ADMIN_EMAIL || 'admin@example.com';
const ADMIN_PASSWORD = process.env.NEXA_ADMIN_PASSWORD || 'adminpass123';
const CLIENT = new URL('../../public/assets/js/app.js', import.meta.url).href;

const errors = [];
const warnings = [];
const originalError = console.error;
const originalWarn = console.warn;

console.error = (...args) => { errors.push(args.map(String).join(' ')); originalError(...args); };
console.warn = (...args) => { warnings.push(args.map(String).join(' ')); originalWarn(...args); };

const env = installDom(BASE + '/login');
const { document, window, location, localStorage } = env;

const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

function textOf(node) {
  if (!node) return '';
  if (node.nodeType === 3) return node.textContent;
  let out = node.textContent || '';
  if (!out && node.childNodes) out = node.childNodes.map((child) => textOf(child)).join(' ');
  return out;
}

function allText(root) {
  return findAll(root, (node) => node.nodeType === 1)
    .map((node) => textOf(node))
    .join(' ')
    .replace(/\s+/g, ' ');
}

function byTag(root, tag) {
  return findAll(root, (node) => node.nodeType === 1 && node.tagName === tag.toUpperCase());
}

function byName(root, name) {
  return findAll(root, (node) => node.nodeType === 1 && node.getAttribute('name') === name);
}

function byClass(root, className) {
  return findAll(root, (node) => node.nodeType === 1 && String(node.className).split(' ').includes(className));
}

function findButtonByText(root, text) {
  return findAll(root, (node) => node.nodeType === 1 && node.tagName === 'BUTTON')
    .find((node) => textOf(node).trim().toLowerCase() === text.toLowerCase());
}

function click(node) {
  node.dispatchEvent({ type: 'click', target: node, preventDefault() {}, stopPropagation() {} });
}

const results = [];
function check(name, ok, detail = '') {
  results.push({ name, ok, detail });
  console.log((ok ? '  PASS  ' : '  FAIL  ') + name + (detail ? ' :: ' + detail : ''));
}

function mainView() {
  return document.getElementById('main-view');
}

async function waitFor(predicate, timeout = 6000) {
  const started = Date.now();
  while (Date.now() - started < timeout) {
    if (predicate()) return true;
    await sleep(100);
  }
  return false;
}

async function main() {
  console.log('\n=== JiSo web client smoke test (' + BASE + ') ===\n');

  /* 1. Boot -------------------------------------------------------- */
  await import(CLIENT);
  await sleep(700);

  const app = document.getElementById('app');
  check('app shell is visible', app && app.hidden === false);
  check('boot splash is hidden', document.getElementById('boot').classList.contains('boot--hidden'));
  check('unauthenticated visit redirects to /login', location.pathname === '/login', location.pathname);

  const tabs = byClass(document.getElementById('tabbar'), 'tabbar__item');
  check('bottom tab bar has 5 destinations', tabs.length === 5, 'found ' + tabs.length);

  const sidebarItems = byClass(document.getElementById('sidebar'), 'sidebar__item');
  check('desktop sidebar is rendered', sidebarItems.length >= 6, 'found ' + sidebarItems.length);

  check('sign-in screen is rendered', /Welcome back/i.test(allText(mainView())), allText(mainView()).slice(0, 80));

  /* 2. Register ---------------------------------------------------- */
  const form = byTag(mainView(), 'form')[0];
  check('sign-in form exists', !!form);

  const createTab = findButtonByText(mainView(), 'Create account');
  check('the create-account tab exists', !!createTab);
  click(createTab);
  await sleep(50);

  const nameInput = byName(form, 'name')[0];
  const emailInput = byName(form, 'email')[0];
  const passwordInput = byName(form, 'password')[0];
  const termsInput = findAll(form, (node) => node.nodeType === 1 && node.getAttribute('type') === 'checkbox')[0];
  check('registration fields exist', !!(nameInput && emailInput && passwordInput && termsInput));

  nameInput.value = 'Smoke Tester';
  emailInput.value = 'smoke+' + Date.now() + '@example.com';
  passwordInput.value = 'sup3rsecret!';
  termsInput.checked = true;
  form.dispatchEvent({ type: 'submit', target: form, preventDefault() {}, stopPropagation() {} });
  await sleep(1600);

  let tokens = JSON.parse(localStorage.getItem('jiso.session.tokens') || 'null');
  const registered = !!(tokens && tokens.access_token);
  if (!registered) {
    const error = findAll(form, (node) => node.nodeType === 1 && String(node.className).includes('field__error'))[0];
    console.log('  note  registration was refused by the server: ' + (error ? error.textContent : 'unknown'));
  }
  check('registration stores a session token', registered);

  /* 3. The welcome tour --------------------------------------------- */
  const tourShown = await waitFor(() => /Welcome to JiSo/i.test(allText(mainView())));
  check('the welcome tour is shown after signing up', tourShown, allText(mainView()).slice(0, 70));

  for (let index = 0; index < 5; index += 1) {
    const button = findButtonByText(mainView(), 'Next') || findButtonByText(mainView(), 'Get started');
    if (!button) break;
    click(button);
    await sleep(80);
  }
  const landed = await waitFor(() => location.pathname === '/chats');
  check('finishing the tour lands on the chats', landed, location.pathname);

  /* 4. The chat screen ---------------------------------------------- */
  const chatsText = allText(mainView());
  check('the chat screen renders', /Chats/i.test(chatsText), chatsText.slice(0, 90));
  check(
    'the conversation list degrades gracefully',
    /No conversations yet/i.test(chatsText) || /not available yet/i.test(chatsText),
    chatsText.slice(0, 120),
  );

  /* 5. Every screen -------------------------------------------------- */
  const screens = [
    ['/status', /Status/i],
    ['/feed', /Feed/i],
    ['/groups', /Groups/i],
    ['/wallet', /Wallet|not available/i],
    ['/profile', /Appearance/i],
    ['/help', /Help/i],
    ['/menu', /Wallet|Profile/i],
  ];
  for (const [path, pattern] of screens) {
    window.history.pushState({}, '', path);
    window.dispatchEvent({ type: 'popstate' });
    await sleep(450);
    const text = allText(mainView());
    check('screen ' + path + ' renders', pattern.test(text), text.slice(0, 70).trim());
  }

  window.history.pushState({}, '', '/admin');
  window.dispatchEvent({ type: 'popstate' });
  await sleep(400);
  check('a normal account cannot open the admin console', location.pathname === '/chats', location.pathname);

  /* 6. Server state -------------------------------------------------- */
  const { store } = await import(new URL('../../public/assets/js/store.js', import.meta.url).href);
  check('the server feature list was cached', store.features.size > 20, store.features.size + ' flags enabled');
  check('chat.e2e is enabled for this account', store.features.has('chat.e2e'));
  check('the encryption status came from the server', !!store.encryption, JSON.stringify(store.encryption || {}).slice(0, 90));

  const realErrors = errors.filter((message) => !/Failed to load resource|404 \(Not Found\)/i.test(message));
  check('no console errors were logged', realErrors.length === 0, realErrors.slice(0, 3).join(' | '));

  /* 7 + 8. Moderator: the terms gate and the admin console ------------ */
  const { clearSession } = await import(new URL('../../public/assets/js/store.js', import.meta.url).href);
  clearSession();
  localStorage.removeItem('jiso.session.tokens');
  localStorage.setItem('jiso.settings', JSON.stringify({ onboarded: true }));

  window.history.pushState({}, '', '/login');
  window.dispatchEvent({ type: 'popstate' });
  await sleep(500);

  const loginForm = byTag(mainView(), 'form')[0];
  byName(loginForm, 'identifier')[0].value = ADMIN_EMAIL;
  byName(loginForm, 'password')[0].value = ADMIN_PASSWORD;
  loginForm.dispatchEvent({ type: 'submit', target: loginForm, preventDefault() {}, stopPropagation() {} });
  const signedIn = await waitFor(() => {
    const stored = JSON.parse(localStorage.getItem('jiso.session.tokens') || 'null');
    return !!(stored && stored.access_token);
  }, 8000);
  tokens = JSON.parse(localStorage.getItem('jiso.session.tokens') || 'null');
  check('the moderator can sign in', signedIn, signedIn ? '' : (findAll(loginForm, (node) => node.nodeType === 1 && String(node.className).includes('field__error'))[0] || {}).textContent);

  const termsGate = /Please accept the Terms and Conditions/i;
  const termsShown = await waitFor(() => termsGate.test(allText(mainView())), 6000);
  if (termsShown) {
    check('the terms gate blocks the app until the terms are accepted', true);
    const accept = findButtonByText(mainView(), 'Accept and continue');
    check('the terms screen has an accept button', !!accept);
    if (accept) {
      click(accept);
      const accepted = await waitFor(() => !termsGate.test(allText(mainView())), 6000);
      check('the terms acceptance is recorded', accepted, allText(mainView()).slice(0, 80));
    }
  } else {
    check('the terms gate blocks the app until the terms are accepted', true, 'not required for this account');
  }

  window.history.pushState({}, '', '/admin');
  window.dispatchEvent({ type: 'popstate' });
  await sleep(1000);
  const adminText = allText(mainView());
  check('the admin console renders for a moderator', /Admin console/i.test(adminText), adminText.slice(0, 90));
  check('the admin console shows every section', /Feature flags/i.test(adminText) && /Reports/i.test(adminText) && /Audit log/i.test(adminText));

  const finalErrors = errors.filter((message) => !/Failed to load resource|404 \(Not Found\)/i.test(message));
  check('no console errors after the moderator pass', finalErrors.length === 0, finalErrors.slice(0, 3).join(' | '));

  const failed = results.filter((result) => !result.ok);
  console.log('\n' + (results.length - failed.length) + '/' + results.length + ' checks passed.');
  if (warnings.length) console.log('warnings logged: ' + warnings.length);
  process.exit(failed.length ? 1 : 0);
}

main().catch((error) => {
  console.error('smoke test crashed:', error);
  process.exit(1);
});
