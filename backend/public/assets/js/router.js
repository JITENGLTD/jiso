/**
 * Hash-free history router.
 *
 * Routes are declared as `/chats/:id` patterns. Each handler receives
 * { params, query, path } and may return a cleanup function that runs before
 * the next navigation (used to stop polling timers, close sockets, ...).
 */

const routes = [];

/** @type {{cleanup: (() => void)|null}} */
let currentRoute = { cleanup: null };
let started = false;
let notFoundHandler = null;
let beforeEach = null;

function compile(pattern) {
  const names = [];
  const source = pattern
    .replace(/[.+?^${}()|[\]\\]/g, '\\$&')
    .replace(/:([A-Za-z_][A-Za-z0-9_]*)/g, (_, name) => {
      names.push(name);
      return '([^/]+)';
    });
  return { regex: new RegExp('^' + source + '/?$'), names };
}

/** Register a route. */
export function add(pattern, handler, options = {}) {
  const { regex, names } = compile(pattern);
  routes.push({ pattern, regex, names, handler, options });
}

/** Rendered when no route matches. */
export function setNotFound(handler) { notFoundHandler = handler; }

/** Guard executed before every navigation; may return false to cancel it. */
export function setGuard(fn) { beforeEach = fn; }

export function currentPath() {
  return window.location.pathname || '/';
}

export function currentQuery() {
  const out = {};
  const params = new URLSearchParams(window.location.search || '');
  params.forEach((value, key) => { out[key] = value; });
  return out;
}

function match(path) {
  for (const route of routes) {
    const found = route.regex.exec(path);
    if (!found) continue;
    const params = {};
    route.names.forEach((name, index) => {
      params[name] = decodeURIComponent(found[index + 1]);
    });
    return { route, params };
  }
  return null;
}

/**
 * Navigate to a path. Same-origin paths only.
 */
export function navigate(path, options = {}) {
  if (typeof path !== 'string' || !path) return;
  const url = new URL(path, window.location.origin);
  if (url.origin !== window.location.origin) {
    window.location.href = url.href;
    return;
  }
  const target = url.pathname + (url.search || '') + (url.hash || '');
  if (options.replace) window.history.replaceState({}, '', target);
  else window.history.pushState({}, '', target);
  return render();
}

/** Re-render the current location (used after a state change). */
export function render() {
  let path = currentPath();

  if (beforeEach) {
    const allowed = beforeEach(path);
    if (allowed === false) return;
    // The guard may have redirected: work with the new location.
    path = currentPath();
  }

  const found = match(path);

  if (currentRoute.cleanup) {
    try { currentRoute.cleanup(); } catch (error) { console.error('[router] cleanup failed', error); }
    currentRoute.cleanup = null;
  }

  const ctx = { params: {}, query: currentQuery(), path };

  if (!found) {
    if (notFoundHandler) {
      const result = notFoundHandler(ctx);
      currentRoute.cleanup = typeof result === 'function' ? result : null;
    }
    return;
  }

  ctx.params = found.params;
  ctx.route = found.route;

  try {
    const result = found.route.handler(ctx);
    if (result && typeof result.then === 'function') {
      result.then((value) => {
        if (typeof value === 'function') currentRoute.cleanup = value;
      }).catch((error) => {
        console.error('[router] route handler failed', error);
      });
      return;
    }
    if (typeof result === 'function') currentRoute.cleanup = result;
  } catch (error) {
    console.error('[router] route handler failed', error);
  }
}

/** Intercept in-app link clicks. */
function onDocumentClick(event) {
  if (event.defaultPrevented || event.button !== 0) return;
  if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;

  const anchor = event.target.closest ? event.target.closest('a[href]') : null;
  if (!anchor) return;
  if (anchor.target && anchor.target !== '_self') return;
  if (anchor.hasAttribute('download')) return;
  if (anchor.dataset.link === 'off') return;

  const href = anchor.getAttribute('href');
  if (!href || href.startsWith('#') || href.startsWith('mailto:') || href.startsWith('tel:')) return;

  const url = new URL(href, window.location.origin);
  if (url.origin !== window.location.origin) return;

  event.preventDefault();
  navigate(url.pathname + (url.search || '') + (url.hash || ''));
}

export function start() {
  if (started) return;
  started = true;
  window.addEventListener('popstate', render);
  document.addEventListener('click', onDocumentClick);
  render();
}

/** Everything the app needs to drive the router. */
export const router = {
  add,
  start,
  stop,
  render,
  navigate,
  setGuard,
  setNotFound,
  currentPath,
  currentQuery,
};

export function stop() {
  started = false;
  window.removeEventListener('popstate', render);
  document.removeEventListener('click', onDocumentClick);
}
