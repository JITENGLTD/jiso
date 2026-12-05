/**
 * Application entry point.
 *
 * Boot order:
 *   1. apply the saved theme / font scale before the first paint;
 *   2. build the shell (sidebar, tab bar, top bar);
 *   3. restore the session (tokens -> /auth/me) or show the sign-in screen;
 *   4. register the routes and start the router.
 *
 * The first paint never waits for the API.
 */

import { api, ApiError, clearTokens, getTokens, onNetworkStatus, onSessionExpired, processOfflineQueue } from './api.js';
import { startCallWatcher, stopCallWatcher } from './calls.js';
import { publishDeviceKey } from './e2e.js';
import { router } from './router.js';
import {
  applyTheme,
  clearSession,
  currentUser,
  emit,
  hasFeature,
  isAdmin,
  isSignedIn,
  on,
  setEncryption,
  setFeatures,
  setServerSettings,
  setSession,
  store,
  updateSession,
} from './store.js';
import { clear, el, emptyState, icon, mount, toast } from './ui.js';

/* ------------------------------------------------------------------ */
/* shell                                                              */
/* ------------------------------------------------------------------ */
const appRoot = document.getElementById('app');
const sidebar = document.getElementById('sidebar');
const tabbar = document.getElementById('tabbar');
const topbar = document.getElementById('topbar');
const viewHost = document.getElementById('main-view');
const boot = document.getElementById('boot');

// The five tabs of the wireframe. Everything that does not get its own tab
// (wallet, profile, friends, help, admin) is reachable from the "You" tab.
const TABS = [
  { key: 'chats', label: 'Chats', icon: 'chat', href: '/chats' },
  { key: 'status', label: 'Status', icon: 'status', href: '/status' },
  { key: 'feed', label: 'Feed', icon: 'feed', href: '/feed' },
  { key: 'groups', label: 'Groups', icon: 'groups', href: '/groups' },
  { key: 'menu', label: 'You', icon: 'more', href: '/menu' },
];

const SIDEBAR_ITEMS = [
  { key: 'chats', label: 'Chats', icon: 'chat', href: '/chats' },
  { key: 'status', label: 'Status', icon: 'status', href: '/status' },
  { key: 'feed', label: 'Feed', icon: 'feed', href: '/feed' },
  { key: 'groups', label: 'Groups', icon: 'groups', href: '/groups' },
  { key: 'friends', label: 'Friends', icon: 'people', href: '/friends', feature: 'contacts.friends' },
  { key: 'community', label: 'Community', icon: 'groups', href: '/community', feature: 'community_statuses.view' },
  { key: 'emergency', label: 'SOS', icon: 'bell', href: '/emergency', feature: 'emergency.sos' },
  { key: 'business', label: 'Business', icon: 'briefcase', href: '/business', feature: 'business.enabled' },
  { key: 'ads', label: 'Ads', icon: 'megaphone', href: '/ads', feature: 'ads.enabled' },
  { key: 'governance', label: 'Governance', icon: 'vote', href: '/governance', feature: 'governance.enabled' },
  { key: 'wallet', label: 'Wallet', icon: 'wallet', href: '/wallet', feature: 'wallet.enabled' },
  { key: 'profile', label: 'Profile', icon: 'profile', href: '/profile' },
  { key: 'menu', label: 'You', icon: 'more', href: '/menu' },
];

/** Lazily loaded view modules - only the screen you open is downloaded. */
const VIEW_LOADERS = {
  auth: () => import('./views/auth.js'),
  onboarding: () => import('./views/onboarding.js'),
  chats: () => import('./views/chats.js'),
  status: () => import('./views/status.js'),
  feed: () => import('./views/feed.js'),
  groups: () => import('./views/groups.js'),
  friends: () => import('./views/friends.js'),
  wallet: () => import('./views/wallet.js'),
  profile: () => import('./views/profile.js'),
  help: () => import('./views/help.js'),
  admin: () => import('./views/admin.js'),
  call: () => import('./views/call.js'),
  callHistory: () => import('./views/callHistory.js'),
  community_status: () => import('./views/community_status.js'),
  emergency: () => import('./views/emergency.js'),
  business: () => import('./views/business.js'),
  ads: () => import('./views/ads.js'),
  governance: () => import('./views/governance.js'),
  privacy: () => import('./views/privacy.js'),
  menu: () => import('./views/menu.js'),
};

let headerState = { title: '', subtitle: '', hidden: false, actions: [] };

function setHeader(next = {}) {
  headerState = { ...headerState, ...next };
  paintTopbar();
}

function paintTopbar() {
  clear(topbar);
  if (headerState.hidden) {
    topbar.classList.add('hidden');
    return;
  }
  topbar.classList.remove('hidden');
  const titles = el('div', { className: 'grow' });
  titles.appendChild(el('div', { className: 'topbar__title', text: headerState.title || 'JiSo' }));
  if (headerState.subtitle) titles.appendChild(el('span', { className: 'topbar__sub', text: headerState.subtitle }));
  topbar.appendChild(titles);
  const actions = el('div', { className: 'topbar__actions' });
  (headerState.actions || []).forEach((node) => actions.appendChild(node));
  topbar.appendChild(actions);
}

function paintSidebar() {
  clear(sidebar);
  sidebar.appendChild(el('div', { className: 'sidebar__brand' }, [
    el('img', {
      className: 'sidebar__logo',
      attrs: { src: '/assets/img/logo.png', alt: '', width: '32', height: '32' },
    }),
    el('span', { text: 'JiSo' }),
  ]));

  const visible = SIDEBAR_ITEMS.filter((item) => !item.feature || hasFeature(item.feature));
  visible.forEach((item) => {
    const button = el('button', {
      className: 'sidebar__item',
      attrs: { type: 'button', 'aria-current': String(isActive(item)) },
      onClick: () => navigate(item.href),
    });
    button.appendChild(el('span', { className: 'sidebar__icon' }, icon(item.icon, { size: 19 })));
    button.appendChild(el('span', { className: 'grow', text: item.label }));
    if (item.key === 'chats') {
      const unread = store.conversations.reduce((sum, conversation) => sum + Number(conversation.unread_count || 0), 0);
      if (unread > 0) button.appendChild(el('span', { className: 'badge sidebar__badge', text: unread > 99 ? '99+' : String(unread) }));
    }
    sidebar.appendChild(button);
  });

  sidebar.appendChild(el('div', { className: 'sidebar__section', text: 'Support' }));
  if (hasFeature('help.enabled')) {
    sidebar.appendChild(sidebarButton('help', 'Help centre', '/help'));
  }
  if (isAdmin()) {
    sidebar.appendChild(sidebarButton('gauge', 'Admin console', '/admin'));
  }

  const foot = el('div', { className: 'sidebar__foot' });
  const user = currentUser() || {};
  foot.appendChild(el('div', { className: 'tiny muted', text: (user.profile && user.profile.name) || user.name || user.username || 'Signed in' }));
  foot.appendChild(el('button', {
    className: 'sidebar__item',
    attrs: { type: 'button' },
    onClick: signOut,
  }, [el('span', { className: 'sidebar__icon' }, icon('logout', { size: 18 })), el('span', { text: 'Sign out' })]));
  sidebar.appendChild(foot);
}

function sidebarButton(iconName, label, href) {
  const button = el('button', {
    className: 'sidebar__item',
    attrs: { type: 'button', 'aria-current': String(isActive({ href })) },
    onClick: () => navigate(href),
  });
  button.appendChild(el('span', { className: 'sidebar__icon' }, icon(iconName, { size: 19 })));
  button.appendChild(el('span', { className: 'grow', text: label }));
  return button;
}

/**
 * The navigation belongs to the signed-in app. On the sign-in screen, the
 * registration screen and the welcome tour the visitor gets the screen alone.
 */
function setChrome(visible) {
  tabbar.classList.toggle('hidden', !visible);
  sidebar.classList.toggle('hidden', !visible);
  // Without the sidebar the shell has one column, so the sign-in card
  // stands in the middle of the screen instead of in the column of the
  // navigation.
  appRoot.classList.toggle('app--solo', !visible);
  const indicator = document.getElementById('sync-indicator');
  if (indicator) indicator.classList.toggle('hidden', !visible);
}

function paintTabbar() {
  clear(tabbar);
  TABS.forEach((tab) => {
    const button = el('button', {
      className: 'tabbar__item',
      attrs: { type: 'button', 'aria-current': String(isActive(tab)) },
      onClick: () => navigate(tab.href),
    });
    const iconBox = el('span', { className: 'tabbar__icon' }, icon(tab.icon, { size: 22 }));
    button.appendChild(iconBox);
    button.appendChild(el('span', { text: tab.label }));
    if (tab.key === 'chats') {
      const unread = store.conversations.reduce((sum, conversation) => sum + Number(conversation.unread_count || 0), 0);
      if (unread > 0) {
        iconBox.appendChild(el('span', { className: 'badge tabbar__badge', text: unread > 99 ? '99+' : String(unread) }));
      }
    }
    tabbar.appendChild(button);
  });
}

function isActive(item) {
  const path = window.location.pathname;
  if (item.href === '/chats') return path === '/chats' || path.startsWith('/chats/');
  if (item.href === '/menu') return path === '/menu' || path === '/wallet' || path === '/profile';
  return path === item.href || path.startsWith(item.href + '/');
}

function navigate(href) {
  window.history.pushState({}, '', href);
  router.render();
  paintSidebar();
  paintTabbar();
}

/* ------------------------------------------------------------------ */
/* sessions                                                           */
/* ------------------------------------------------------------------ */
function signOut() {
  api.post('/auth/logout', {}).catch(() => { /* the local session is cleared anyway */ });
  stopCallWatcher();
  clearSession();
  navigate('/login');
  router.render();
}

async function refreshFeatures() {
  if (!isSignedIn()) return;
  try {
    const { data } = await api.get('/auth/features');
    setFeatures(data && data.features ? data.features : []);
    setServerSettings((data && data.settings) || {});
    if (data && data.version) store.featureVersion = data.version;
    paintSidebar();
    paintTabbar();
  } catch (error) {
    if (error instanceof ApiError && error.unauthorized) return;
    console.warn('[app] feature refresh failed', error);
  }
}

async function refreshEncryption() {
  // Publish the encryption identity of this device first: a contact can only
  // encrypt to us when the server knows our public key.
  try {
    await publishDeviceKey();
  } catch (error) {
    console.warn('[app] could not publish the device key', error);
  }
  try {
    const { data } = await api.get('/encryption/status');
    setEncryption(data);
  } catch (error) {
    // The endpoint may not be released yet - the shield then shows the
    // "transport encryption only" state, never a wrong promise.
    if (!(error instanceof ApiError && error.notAvailable)) {
      console.warn('[app] encryption status failed', error);
    }
    setEncryption(null);
  }
}

/** Restore the session from the stored tokens. */
async function restoreSession() {
  if (!getTokens() || !getTokens().access_token) return false;
  try {
    const { data } = await api.get('/auth/me');
    setSession({
      user: data.user,
      tokens: getTokens(),
      features: data.features,
      permissions: data.permissions,
      terms_version: data.terms_version,
      requires_terms_acceptance: data.requires_terms_acceptance,
    });
    setServerSettings({});
    return true;
  } catch (error) {
    if (error instanceof ApiError && error.unauthorized) {
      clearTokens();
      return false;
    }
    if (error instanceof ApiError && error.isOffline) {
      // Offline start: keep the cached identity so the shell still renders.
      return true;
    }
    console.warn('[app] could not restore the session', error);
    return false;
  }
}

/* ------------------------------------------------------------------ */
/* routing                                                            */
/* ------------------------------------------------------------------ */
let pendingRoute = null;

/**
 * Route guard. It normalises the URL and always lets the render continue so
 * the router can pick up the (possibly rewritten) path.
 */
function guard(path) {
  const signedIn = isSignedIn();
  const isAuthRoute = path === '/login' || path === '/register';

  if (!signedIn) {
    if (!isAuthRoute) {
      pendingRoute = path;
      window.history.replaceState({}, '', '/login');
    }
    return true;
  }
  if (isAuthRoute) {
    window.history.replaceState({}, '', pendingRoute || '/chats');
    pendingRoute = null;
    return true;
  }
  if (path.startsWith('/admin') && !isAdmin()) {
    window.history.replaceState({}, '', '/chats');
    return true;
  }
  return true;
}

async function renderRoute(ctx) {
  const path = ctx.path;
  let viewName = 'chats';
  let params = ctx.params;

  if (path === '/' || path === '') {
    window.history.replaceState({}, '', isSignedIn() ? '/chats' : '/login');
    return;
  }
  if (path === '/login' || path === '/register') viewName = 'auth';
  else if (path === '/welcome') viewName = 'welcome';
  else if (path === '/chats' || path.startsWith('/chats/')) viewName = 'chats';
  else if (path === '/status') viewName = 'status';
  else if (path === '/feed') viewName = 'feed';
  else if (path === '/groups') viewName = 'groups';
  else if (path === '/wallet') viewName = 'wallet';
  else if (path === '/profile' || path === '/settings') viewName = 'profile';
  else if (path === '/help') viewName = 'help';
  else if (path === '/admin') viewName = 'admin';
  else if (path === '/calls') viewName = 'callHistory';
  else if (path === '/call/') viewName = 'call';
  else if (path.startsWith('/call/')) {
    viewName = 'call';
    const code = path.slice('/call/'.length);
    // The role says who opened the call: the caller offers, the callee waits
    // for that offer.
    const role = new URLSearchParams(window.location.search).get('role');
    params = { code, role: role === 'callee' ? 'callee' : 'caller' };
  }
  else if (path === '/menu') viewName = 'menu';
  else if (path === '/friends') viewName = 'friends';
  else if (path === '/community') viewName = 'community_status';
  else if (path === '/emergency') viewName = 'emergency';
  else if (path === '/business') viewName = 'business';
  else if (path === '/ads') viewName = 'ads';
  else if (path === '/governance') viewName = 'governance';
  else if (path === '/privacy') viewName = 'privacy';

  // The public screens stand on their own: no navigation for a visitor who
  // is not signed in.
  setChrome(!['auth', 'welcome'].includes(viewName));

  // The Terms gate blocks the whole app until the current version is accepted.
  if (viewName !== 'auth' && store.session && store.session.requiresTermsAcceptance) {
    const onboarding = await VIEW_LOADERS.onboarding();
    setHeader({ hidden: true });
    setChrome(false);
    mount(viewHost, onboarding.renderTerms({ ...ctx, setHeader, session: store.session }));
    return;
  }

  if (viewName === 'welcome') {
    const onboarding = await VIEW_LOADERS.onboarding();
    setHeader({ hidden: true });
    setChrome(false);
    mount(viewHost, onboarding.renderTour({ ...ctx, setHeader, session: store.session }));
    return;
  }

  const loader = VIEW_LOADERS[viewName];
  if (!loader) {
    setHeader({ title: 'Not found', hidden: true });
    mount(viewHost, emptyState({
      icon: 'search',
      title: 'This page does not exist',
      text: 'The link may be out of date.',
      actionLabel: 'Back to the chats',
      onAction: () => navigate('/chats'),
    }));
    return;
  }

  // The view that is on the screen is cleaned up before the next one is
  // built: a screen that polls or records has to stop when it is left.
  runViewCleanup();

  const module = await loader();
  const node = module.render({ ...ctx, params, setHeader, session: store.session });
  if (typeof module.cleanup === 'function') {
    viewCleanup = module.cleanup;
  }
  mount(viewHost, node);
  viewHost.scrollTop = 0;
}

/** The cleanup of the view that is currently on the screen. */
let viewCleanup = null;

function runViewCleanup() {
  if (!viewCleanup) return;
  try {
    viewCleanup();
  } catch (error) {
    console.error('[app] view cleanup failed', error);
  }
  viewCleanup = null;
}

router.setGuard(guard);
router.setNotFound(() => {
  setHeader({ title: 'Not found', hidden: true });
  mount(viewHost, emptyState({
    icon: 'search',
    title: 'This page does not exist',
    text: 'The link may be out of date.',
    actionLabel: 'Back to the chats',
    onAction: () => navigate('/chats'),
  }));
});

router.add('/login', renderRoute);
router.add('/register', renderRoute);
router.add('/welcome', renderRoute);
router.add('/', renderRoute);
router.add('/chats', renderRoute);
router.add('/chats/:id', renderRoute);
router.add('/status', renderRoute);
router.add('/feed', renderRoute);
router.add('/groups', renderRoute);
router.add('/wallet', renderRoute);
router.add('/profile', renderRoute);
router.add('/settings', renderRoute);
router.add('/help', renderRoute);
router.add('/admin', renderRoute);
router.add('/call/:code', renderRoute);
router.add('/calls', renderRoute);
router.add('/menu', renderRoute);
router.add('/friends', renderRoute);
router.add('/community', renderRoute);
router.add('/emergency', renderRoute);
router.add('/business', renderRoute);
router.add('/ads', renderRoute);
router.add('/governance', renderRoute);
router.add('/privacy', renderRoute);

/* ------------------------------------------------------------------ */
/* service worker + install prompt                                    */
/* ------------------------------------------------------------------ */
let installPrompt = null;

window.addEventListener('beforeinstallprompt', (event) => {
  event.preventDefault();
  installPrompt = event;
  window.__jisoInstallPrompt = event;
});

async function registerServiceWorker() {
  if (!('serviceWorker' in navigator)) return;
  if (!window.isSecureContext) return;
  try {
    await navigator.serviceWorker.register('/sw.js', { scope: '/' });
  } catch (error) {
    console.warn('[app] service worker registration failed', error);
  }
}

async function subscribeToPush() {
  if (!('serviceWorker' in navigator) || !('PushManager' in window)) return;
  if (!window.isSecureContext) return;
  try {
    const reg = await navigator.serviceWorker.ready;
    let sub = await reg.pushManager.getSubscription();
    if (!sub) {
      // VAPID public key must be provided by the server; fetch it
      const vapidKey = await getVapidPublicKey();
      if (!vapidKey) return;
      sub = await reg.pushManager.subscribe({
        userVisibleOnly: true,
        applicationServerKey: urlBase64ToUint8Array(vapidKey),
      });
    }
    // A browser subscription does not fit in the token of a native app,
    // so it has a table of its own.
    const raw = sub.toJSON();
    await api.post('/push/subscribe', {
      subscription: {
        endpoint: raw.endpoint,
        keys: {
          p256dh: raw.keys && raw.keys.p256dh,
          auth: raw.keys && raw.keys.auth,
        },
      },
    });
  } catch (error) {
    console.warn('[app] push subscription failed', error);
  }
}

function urlBase64ToUint8Array(base64String) {
  const padding = '='.repeat((4 - (base64String.length % 4)) % 4);
  const base64 = (base64String + padding).replace(/-/g, '+').replace(/_/g, '/');
  const raw = atob(base64);
  const output = new Uint8Array(raw.length);
  for (let i = 0; i < raw.length; ++i) output[i] = raw.charCodeAt(i);
  return output;
}

async function getVapidPublicKey() {
  try {
    const { data } = await api.get('/notifications/vapid-public-key');
    return data && data.public_key ? data.public_key : null;
  } catch (e) {
    return null;
  }
}

/* ------------------------------------------------------------------ */
/* boot                                                               */
/* ------------------------------------------------------------------ */
async function boot0() {
  applyTheme();

  // React to the theme changing in the system settings.
  const media = window.matchMedia('(prefers-color-scheme: dark)');
  const onSchemeChange = () => {
    applyTheme();
    emit('settings', { key: 'theme', value: null });
  };
  if (media.addEventListener) media.addEventListener('change', onSchemeChange);
  else if (media.addListener) media.addListener(onSchemeChange);

  const restored = await restoreSession();

  if (restored && isSignedIn()) {
    await refreshFeatures();
    await refreshEncryption();
    // The app listens for incoming calls as long as it is open.
    startCallWatcher();
  }

  appRoot.hidden = false;
  if (boot) boot.classList.add('boot--hidden');
  paintSidebar();
  paintTabbar();
  paintTopbar();

  // The unread counter of the tab bar and of the sidebar follows the
  // conversations of the store.
  on('conversations', () => {
    paintSidebar();
    paintTabbar();
  });

  router.start();

  if (isSignedIn()) {
    const onboarding = await VIEW_LOADERS.onboarding();
    if (store.session && store.session.requiresTermsAcceptance) {
      navigate('/chats');
    } else if (onboarding.needsTour()) {
      navigate('/welcome');
    }
  }

  registerServiceWorker();
}

/** After a successful sign-in: features, encryption, tour, then the chats. */
async function afterLogin() {
  await refreshFeatures();
  await refreshEncryption();
  // The app listens for incoming calls as long as it is open.
  startCallWatcher();
  const onboarding = await VIEW_LOADERS.onboarding();
  if (store.session && store.session.requiresTermsAcceptance) {
    navigate('/chats');
  } else if (onboarding.needsTour()) {
    navigate('/welcome');
  } else {
    navigate('/chats');
  }
}

window.addEventListener('jiso:session', () => {
  afterLogin();
});

window.addEventListener('jiso:terms-required', () => {
  if (store.session) updateSession({ requiresTermsAcceptance: true });
  navigate('/chats');
  router.render();
});

window.addEventListener('jiso:terms-accepted', () => {
  updateSession({ requiresTermsAcceptance: false });
  router.render();
});

window.addEventListener('jiso:onboarding-done', () => {
  navigate('/chats');
});

onSessionExpired(() => {
  toast('Your session has expired. Please sign in again.', { type: 'error' });
  clearSession();
  navigate('/login');
  router.render();
});
onNetworkStatus((online) => {
  store.online = online;
  const indicator = document.getElementById('sync-indicator');
  if (indicator) {
    indicator.classList.toggle('sync-indicator--offline', !online);
    indicator.classList.toggle('sync-indicator--online', online);
    indicator.title = online ? 'Online' : 'Offline';
  }
  if (!online) {
    // no toast
  } else if (isSignedIn()) {
    processOfflineQueue().then(() => {
      if (indicator) {
        indicator.classList.add('sync-indicator--synced');
        setTimeout(() => indicator.classList.remove('sync-indicator--synced'), 2000);
      }
    });
  }
});

function ensureSyncIndicator() {
  if (document.getElementById('sync-indicator')) return;
  const el = document.createElement('div');
  el.id = 'sync-indicator';
  el.className = 'sync-indicator sync-indicator--online';
  el.title = 'Online';
  document.body.appendChild(el);
}

// Create on boot
if (document.readyState === 'loading') {
  document.addEventListener('DOMContentLoaded', ensureSyncIndicator);
} else {
  ensureSyncIndicator();
}
document.addEventListener('visibilitychange', () => {
  if (!document.hidden && isSignedIn()) {
    refreshFeatures();
    refreshEncryption();
    // A call that came in while the app was hidden is waiting for us.
    startCallWatcher();
  }
});
window.addEventListener('focus', () => {
  if (isSignedIn()) refreshFeatures();
});

// Listen for service worker messages
if ('serviceWorker' in navigator) {
  navigator.serviceWorker.addEventListener('message', (event) => {
    if (event.data && event.data.type === 'PROCESS_OFFLINE_QUEUE') {
      if (isSignedIn()) processOfflineQueue();
    }
  });
}

boot0().catch((error) => {
  console.error('[app] boot failed', error);
  if (boot) boot.classList.add('boot--hidden');
  appRoot.hidden = false;
  mount(viewHost, emptyState({
    icon: 'warning',
    title: 'JiSo could not start',
    text: (error && error.message) || 'Please reload the page.',
    actionLabel: 'Reload',
    onAction: () => window.location.reload(),
  }));
});
