/**
 * A very small DOM stub - just enough to boot the JiSo client in Node so
 * the whole front end can be smoke tested against the live PHP API.
 *
 * This is a test helper, it is not part of the shipped application.
 */

class StubNode {
  constructor(tag = 'div', ns = null) {
    this.tagName = String(tag).toUpperCase();
    this.nodeType = 1;
    this.namespaceURI = ns;
    this.childNodes = [];
    this.parentNode = null;
    this.attributes = {};
    this.listeners = {};
    this.dataset = {};
    this._style = new Proxy({ _props: {} }, {
      get: (target, key) => {
        if (key === 'setProperty') return (name, value) => { target._props[name] = value; };
        if (key === 'removeProperty') return (name) => { delete target._props[name]; };
        if (key === 'getPropertyValue') return (name) => target._props[name] ?? '';
        if (key === '_props') return target._props;
        return target[key] ?? '';
      },
      set: (target, key, value) => { target[key] = value; return true; },
    });
    this.style = this._style;
    this.className = '';
    this._text = '';
    this.innerHTML = '';
    this.value = '';
    this.checked = false;
    this.disabled = false;
    this.scrollTop = 0;
    this.scrollHeight = 1000;
    this.clientHeight = 600;
    this.files = null;
  }

  get classList() {
    const self = this;
    return {
      add(...names) {
        names.forEach((name) => {
          if (!self.className.split(' ').includes(name)) self.className = (self.className + ' ' + name).trim();
        });
      },
      remove(...names) {
        self.className = self.className.split(' ').filter((name) => name && !names.includes(name)).join(' ');
      },
      toggle(name, force) {
        if (force === undefined) self.classList.toggle(name, !self.classList.contains(name));
        else if (force) self.classList.add(name);
        else self.classList.remove(name);
      },
      contains(name) { return self.className.split(' ').includes(name); },
    };
  }

  get firstChild() { return this.childNodes[0] || null; }
  get firstElementChild() { return this.childNodes.find((node) => node.nodeType === 1) || null; }
  get children() { return this.childNodes.filter((node) => node.nodeType === 1); }
  get textContent() { return this._text; }
  set textContent(value) { this._text = String(value); this.childNodes = []; }
  get offsetParent() { return this.parentNode; }
  get isConnected() { return this.parentNode !== null; }

  appendChild(child) {
    if (child && child.parentNode) child.parentNode.removeChild(child);
    child.parentNode = this;
    this.childNodes.push(child);
    return child;
  }

  removeChild(child) {
    const index = this.childNodes.indexOf(child);
    if (index >= 0) this.childNodes.splice(index, 1);
    if (child) child.parentNode = null;
    return child;
  }

  remove() { if (this.parentNode) this.parentNode.removeChild(this); }
  setAttribute(name, value) { this.attributes[name] = String(value); }
  getAttribute(name) {
    return Object.prototype.hasOwnProperty.call(this.attributes, name) ? this.attributes[name] : null;
  }
  removeAttribute(name) { delete this.attributes[name]; }
  hasAttribute(name) { return Object.prototype.hasOwnProperty.call(this.attributes, name); }

  addEventListener(type, handler) { (this.listeners[type] = this.listeners[type] || []).push(handler); }

  removeEventListener(type, handler) {
    const list = this.listeners[type] || [];
    const index = list.indexOf(handler);
    if (index >= 0) list.splice(index, 1);
  }

  dispatchEvent(event) {
    if (!event.target) event.target = this;
    (this.listeners[event.type] || []).slice().forEach((handler) => handler(event));
    return true;
  }

  cloneNode() { return new StubNode(this.tagName, this.namespaceURI); }
  focus() {}
  blur() {}
  click() { this.dispatchEvent({ type: 'click', target: this, preventDefault() {}, stopPropagation() {} }); }
  querySelector() { return null; }
  querySelectorAll() { return []; }
  closest() { return null; }
  getBoundingClientRect() { return { top: 0, left: 0, width: 100, height: 40, bottom: 40, right: 100 }; }
  insertBefore(child) { return this.appendChild(child); }
}

class StubText extends StubNode {
  constructor(text) { super('#text'); this.nodeType = 3; this._text = String(text); }
  get textContent() { return this._text; }
  set textContent(value) { this._text = String(value); }
}

export function installDom(url = 'http://127.0.0.1:8107/login') {
  const registry = new Map();
  const documentListeners = {};

  const documentElement = new StubNode('html');
  const body = new StubNode('body');

  const document = {
    documentElement,
    body,
    hidden: false,
    visibilityState: 'visible',
    listeners: documentListeners,
    createElement(tag) {
      if (String(tag).toLowerCase() === 'template') {
        const template = new StubNode('template');
        const svg = new StubNode('svg', 'http://www.w3.org/2000/svg');
        Object.defineProperty(template, 'content', { get() { return { firstElementChild: svg }; } });
        return template;
      }
      return new StubNode(tag);
    },
    createElementNS(ns, tag) { return new StubNode(tag, ns); },
    createTextNode(text) { return new StubText(text); },
    createDocumentFragment() { return new StubNode('#fragment'); },
    getElementById(id) {
      if (!registry.has(id)) registry.set(id, new StubNode('div'));
      return registry.get(id);
    },
    querySelector() { return null; },
    querySelectorAll() { return []; },
    addEventListener(type, handler) { (documentListeners[type] = documentListeners[type] || []).push(handler); },
    removeEventListener(type, handler) {
      const list = documentListeners[type] || [];
      const index = list.indexOf(handler);
      if (index >= 0) list.splice(index, 1);
    },
    dispatchEvent(event) {
      (documentListeners[event.type] || []).slice().forEach((handler) => handler(event));
      return true;
    },
  };

  const location = {
    href: url,
    origin: new URL(url).origin,
    pathname: new URL(url).pathname,
    search: '',
    hash: '',
    assign(value) { this.href = value; },
    replace(value) { this.href = value; },
    reload() {},
  };

  const storage = new Map();
  const localStorage = {
    getItem: (key) => (storage.has(key) ? storage.get(key) : null),
    setItem: (key, value) => storage.set(key, String(value)),
    removeItem: (key) => storage.delete(key),
    clear: () => storage.clear(),
    key: (index) => Array.from(storage.keys())[index] ?? null,
    get length() { return storage.size; },
  };

  const windowListeners = {};
  const window = {
    location,
    localStorage,
    sessionStorage: localStorage,
    history: {
      state: null,
      pushState(state, title, target) {
        const resolved = new URL(target, location.origin);
        location.pathname = resolved.pathname;
        location.search = resolved.search;
        location.href = resolved.href;
      },
      replaceState(state, title, target) {
        const resolved = new URL(target, location.origin);
        location.pathname = resolved.pathname;
        location.search = resolved.search;
        location.href = resolved.href;
      },
    },
    matchMedia: () => ({
      matches: false,
      addEventListener() {}, removeEventListener() {}, addListener() {}, removeListener() {},
    }),
    addEventListener(type, handler) { (windowListeners[type] = windowListeners[type] || []).push(handler); },
    removeEventListener(type, handler) {
      const list = windowListeners[type] || [];
      const index = list.indexOf(handler);
      if (index >= 0) list.splice(index, 1);
    },
    dispatchEvent(event) {
      (windowListeners[event.type] || []).slice().forEach((handler) => handler(event));
      return true;
    },
    navigator: { userAgent: 'node-smoke', mediaDevices: null },
    isSecureContext: false,
    requestAnimationFrame: (fn) => setTimeout(() => fn(Date.now()), 0),
    cancelAnimationFrame: (id) => clearTimeout(id),
    CustomEvent: class CustomEvent {
      constructor(type, options = {}) { this.type = type; this.detail = options.detail; }
    },
    Event: class Event {
      constructor(type, options = {}) { this.type = type; this.defaultPrevented = false; }
      preventDefault() { this.defaultPrevented = true; }
      stopPropagation() {}
    },
    setTimeout,
    clearTimeout,
    setInterval,
    clearInterval,
    fetch,
    console,
  };
  window.window = window;

  globalThis.window = window;
  globalThis.document = document;
  globalThis.location = location;
  globalThis.localStorage = localStorage;
  globalThis.sessionStorage = localStorage;
  globalThis.history = window.history;
  // Node exposes navigator as a getter-only global.
  Object.defineProperty(globalThis, 'navigator', { value: window.navigator, configurable: true, writable: true });
  globalThis.requestAnimationFrame = window.requestAnimationFrame;
  globalThis.cancelAnimationFrame = window.cancelAnimationFrame;
  globalThis.CustomEvent = window.CustomEvent;
  globalThis.Event = window.Event;
  globalThis.matchMedia = window.matchMedia;
  globalThis.Node = StubNode;
  globalThis.HTMLElement = StubNode;

  return { document, window, location, localStorage, registry, StubNode };
}

/** Walk a tree and collect every node that matches the predicate. */
export function findAll(root, predicate) {
  const out = [];
  const visit = (node) => {
    if (!node || !node.childNodes) return;
    for (const child of node.childNodes) {
      if (predicate(child)) out.push(child);
      visit(child);
    }
  };
  visit(root);
  return out;
}
