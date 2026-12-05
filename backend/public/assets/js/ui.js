/**
 * DOM helpers, overlays and small presentational primitives.
 *
 * Everything user supplied is inserted as a text node, never as markup, so no
 * view has to think about escaping. `el()` is the only DOM builder used by
 * the views.
 */

import { api } from './api.js';
import { encryptionFor, serverSetting } from './store.js';

/* ------------------------------------------------------------------ */
/* DOM helpers                                                        */
/* ------------------------------------------------------------------ */

/**
 * Create an element.
 * @param {string} tag
 * @param {object} [props] className, text, attrs, dataset, style, on*
 * @param {...(Node|string|null|undefined|Array)} children
 */
export function el(tag, props = {}, ...children) {
  const node = document.createElement(tag);
  if (props) {
    if (props.className) node.className = props.className;
    if (props.text !== undefined && props.text !== null) node.textContent = String(props.text);
    if (props.attrs) {
      Object.keys(props.attrs).forEach((name) => {
        const value = props.attrs[name];
        if (value === false || value === null || value === undefined) return;
        node.setAttribute(name, value === true ? '' : String(value));
      });
    }
    if (props.dataset) {
      Object.keys(props.dataset).forEach((name) => { node.dataset[name] = String(props.dataset[name]); });
    }
    if (props.style) {
      Object.keys(props.style).forEach((name) => { node.style.setProperty(name, props.style[name]); });
    }
    Object.keys(props).forEach((key) => {
      if (key.startsWith('on') && typeof props[key] === 'function') {
        node.addEventListener(key.slice(2).toLowerCase(), props[key]);
      }
    });
  }
  append(node, children);
  return node;
}

export function append(parent, children) {
  const list = Array.isArray(children) ? children : [children];
  list.forEach((child) => {
    if (child === null || child === undefined || child === false) return;
    if (Array.isArray(child)) {
      append(parent, child);
      return;
    }
    parent.appendChild(child instanceof Node ? child : document.createTextNode(String(child)));
  });
  return parent;
}

export function frag(...children) {
  const fragment = document.createDocumentFragment();
  append(fragment, children);
  return fragment;
}

export function clear(node) {
  while (node && node.firstChild) node.removeChild(node.firstChild);
  return node;
}

export function mount(parent, ...children) {
  clear(parent);
  append(parent, children);
  return parent;
}

export function qs(selector, root = document) { return root.querySelector(selector); }
export function qsa(selector, root = document) { return Array.from(root.querySelectorAll(selector)); }

export function escapeHtml(value) {
  return String(value ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#39;');
}

/**
 * Is the story viewer on the screen?
 *
 * The viewer lies above every sheet, so a sheet must not close itself
 * while the viewer is open.
 */
function storyViewerIsOpen() {
  const viewer = document.querySelector('.story-viewer');
  return !!viewer && viewer.style.display !== 'none';
}

/* ------------------------------------------------------------------ */
/* icons                                                              */
/* ------------------------------------------------------------------ */
const ICONS = {
  chat: '<path d="M21 11.5a8.4 8.4 0 0 1-.9 3.8 8.5 8.5 0 0 1-7.6 4.7 8.4 8.4 0 0 1-3.8-.9L3 21l1.9-5.7a8.4 8.4 0 0 1-.9-3.8 8.5 8.5 0 0 1 4.7-7.6 8.4 8.4 0 0 1 3.8-.9h.5a8.5 8.5 0 0 1 8 8v.5z"/>',
  status: '<circle cx="12" cy="12" r="9" stroke-dasharray="3.2 3.2"/><circle cx="12" cy="12" r="3"/>',
  feed: '<path d="M12 2 2 7l10 5 10-5-10-5z"/><path d="m2 17 10 5 10-5"/><path d="m2 12 10 5 10-5"/>',
  groups: '<path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>',
  wallet: '<path d="M20 12V8H6a2 2 0 0 1 0-4h12v4"/><path d="M4 6v12a2 2 0 0 0 2 2h14v-4"/><path d="M18 12a2 2 0 0 0 0 4h4v-4z"/>',
  profile: '<path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/>',
  search: '<circle cx="11" cy="11" r="8"/><path d="m21 21-4.35-4.35"/>',
  bell: '<path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/>',
  plus: '<path d="M12 5v14M5 12h14"/>',
  back: '<path d="m15 18-6-6 6-6"/>',
  more: '<circle cx="12" cy="12" r="1.6"/><circle cx="12" cy="5" r="1.6"/><circle cx="12" cy="19" r="1.6"/>',
  send: '<path d="m22 2-7 20-4-9-9-4z"/>',
  attach: '<path d="m21.44 11.05-9.19 9.19a6 6 0 0 1-8.49-8.49l8.57-8.57A4 4 0 1 1 18 8.84l-8.59 8.57a2 2 0 0 1-2.83-2.83l8.49-8.48"/>',
  mic: '<path d="M12 1a3 3 0 0 0-3 3v8a3 3 0 0 0 6 0V4a3 3 0 0 0-3-3z"/><path d="M19 10v2a7 7 0 0 1-14 0v-2"/><path d="M12 19v4M8 23h8"/>',
  'mic-off': '<path d="M2 2l20 20"/><path d="M9 9v3a3 3 0 0 0 5.12 2.12"/><path d="M15 9.34V4a3 3 0 0 0-5.94-.6"/><path d="M17 16.95A7 7 0 0 1 5 12v-2m14 0v2a7 7 0 0 1-.11 1.23"/><path d="M12 19v4M8 23h8"/>',
  emoji: '<circle cx="12" cy="12" r="9"/><path d="M8.5 14.5s1.3 2 3.5 2 3.5-2 3.5-2"/><path d="M9 9.5h.01M15 9.5h.01"/>',
  reply: '<path d="M9 17 4 12l5-5"/><path d="M4 12h11a5 5 0 0 1 5 5v3"/>',
  star: '<path d="m12 2.5 2.9 5.9 6.5.95-4.7 4.6 1.1 6.5-5.8-3.05L6.2 20.45l1.1-6.5-4.7-4.6 6.5-.95z"/>',
  pin: '<path d="M12 17v5"/><path d="M9 10.8a2 2 0 0 1-1.1 1.8l-1.8.9A2 2 0 0 0 5 15.2V16a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1v-.8a2 2 0 0 0-1.1-1.8l-1.8-.9A2 2 0 0 1 15 10.8V7a1 1 0 0 1 1-1 2 2 0 0 0 0-4H8a2 2 0 0 0 0 4 1 1 0 0 1 1 1z"/>',
  trash: '<path d="M3 6h18"/><path d="M8 6V4a1 1 0 0 1 1-1h6a1 1 0 0 1 1 1v2"/><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/><path d="M10 11v6M14 11v6"/>',
  check: '<path d="m20 6-11 11-5-5"/>',
  checks: '<path d="m2 12 5 5L17 6"/><path d="m9 12 5 5 8-9"/>',
  lock: '<rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/>',
  shield: '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>',
  shieldLock: '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><rect x="9.4" y="10.6" width="5.2" height="4.6" rx="1"/><path d="M10.4 10.6V9.4a1.6 1.6 0 0 1 3.2 0v1.2"/>',
  shieldCheck: '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><path d="m9 12 2 2 4-4"/>',
  close: '<path d="M18 6 6 18M6 6l12 12"/>',
  right: '<path d="m9 18 6-6-6-6"/>',
  down: '<path d="m6 9 6 6 6-6"/>',
  settings: '<path d="M4 21v-7M4 10V3M12 21v-9M12 8V3M20 21v-5M20 12V3"/><path d="M1 14h6M9 8h6M17 16h6"/>',
  logout: '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><path d="m16 17 5-5-5-5"/><path d="M21 12H9"/>',
  moon: '<path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"/>',
  sun: '<circle cx="12" cy="12" r="4.5"/><path d="M12 1.5v2M12 20.5v2M4.6 4.6l1.4 1.4M18 18l1.4 1.4M1.5 12h2M20.5 12h2M4.6 19.4 6 18M18 6l1.4-1.4"/>',
  monitor: '<rect x="2.5" y="3.5" width="19" height="13" rx="2"/><path d="M8 20.5h8M12 16.5v4"/>',
  help: '<circle cx="12" cy="12" r="9"/><path d="M9.5 9a2.6 2.6 0 0 1 5 .9c0 1.8-2.5 2.3-2.5 3.6"/><path d="M12 17h.01"/>',
  gauge: '<circle cx="12" cy="12" r="9"/><path d="M12 12l4-3"/><path d="M12 3v2M21 12h-2M12 21v-2M3 12h2"/>',
  download: '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><path d="m7 10 5 5 5-5"/><path d="M12 15V3"/>',
  image: '<rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><path d="m21 15-5-5L5 21"/>',
  file: '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6"/>',
  info: '<circle cx="12" cy="12" r="9"/><path d="M12 16v-4M12 8h.01"/>',
  warning: '<path d="M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h16.9a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z"/><path d="M12 9v4M12 17h.01"/>',
  phone: '<path d="M22 16.9v3a2 2 0 0 1-2.2 2 19.8 19.8 0 0 1-8.6-3.1 19.5 19.5 0 0 1-6-6A19.8 19.8 0 0 1 2.1 4.2 2 2 0 0 1 4.1 2h3a2 2 0 0 1 2 1.7c.1 1 .4 1.9.7 2.8a2 2 0 0 1-.5 2.1L8.1 9.9a16 16 0 0 0 6 6l1.3-1.3a2 2 0 0 1 2.1-.4c.9.3 1.9.6 2.8.7A2 2 0 0 1 22 16.9z"/>',
  video: '<path d="m22 7-7 5 7 5z"/><path d="M14 5H3a2 2 0 0 0-2 2v10a2 2 0 0 0 2 2h11a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2z"/>',
  'video-off': '<path d="M16 16v1a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V7a2 2 0 0 1 2-2h2m5.66 0H14a2 2 0 0 1 2 2v3.34l1 1L22 7v10"/><path d="M2 2l20 20"/>',
  refresh: '<path d="M23 4v6h-6"/><path d="M1 20v-6h6"/><path d="M3.5 9a9 9 0 0 1 14.9-3.4L23 10"/><path d="M1 14l4.6 4.4A9 9 0 0 0 20.5 15"/>',
  arrowLeft: '<path d="M19 12H5"/><path d="m12 19-7-7 7-7"/>',
  sparkles: '<path d="m12 3 1.9 4.6L18.5 9.5l-4.6 1.9L12 16l-1.9-4.6L5.5 9.5l4.6-1.9z"/><path d="m19 15 .9 2.1L22 18l-2.1.9L19 21l-.9-2.1L16 18l2.1-.9z"/>',
  eye: '<path d="M1.5 12S5.5 5 12 5s10.5 7 10.5 7-4 7-10.5 7S1.5 12 1.5 12z"/><circle cx="12" cy="12" r="3"/>',
  flag: '<path d="M4 15s1-1 4-1 5 2 8 2 4-1 4-1V3s-1 1-4 1-5-2-8-2-4 1-4 1z"/><path d="M4 22v-7"/>',
  coin: '<circle cx="12" cy="12" r="9"/><path d="M12 7v10M9.5 9.5h5M9.5 14.5h5"/>',
  camera: '<path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z"/><circle cx="12" cy="13" r="4"/>',
  clock: '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
  dot: '<circle cx="12" cy="12" r="4" fill="currentColor" stroke="none"/>',
  people: '<circle cx="9" cy="8" r="4"/><path d="M2 21v-1a6 6 0 0 1 6-6h2a6 6 0 0 1 6 6v1"/>',
  share: '<circle cx="18" cy="5" r="3"/><circle cx="6" cy="12" r="3"/><circle cx="18" cy="19" r="3"/><path d="m8.6 13.5 6.8 4M15.4 6.5l-6.8 4"/>',
  upload: '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><path d="m17 8-5-5-5 5"/><path d="M12 3v12"/>',
  play: '<path d="m6 3 14 9-14 9z"/>',
  stop: '<rect x="5" y="5" width="14" height="14" rx="2"/>',
  wave: '<path d="M2 12h2M7 7v10M12 3v18M17 7v10M22 12h-2"/>',
  briefcase: '<rect x="2" y="7" width="20" height="14" rx="2"/><path d="M16 21V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v16"/>',
  megaphone: '<path d="m3 11 18-5v12L3 14v-3z"/><path d="M11.6 16.8a3 3 0 0 1-5.8-1.6"/>',
  vote: '<path d="M9 11l3 3L22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/>',
  edit: '<path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.1 2.1 0 0 1 3 3L12 15l-4 1 1-4z"/>',
  music: '<path d="M9 18V5l12-2v13"/><circle cx="6" cy="18" r="3"/><circle cx="18" cy="16" r="3"/>',
  globe: '<circle cx="12" cy="12" r="9"/><path d="M3 12h18"/><path d="M12 3a14 14 0 0 1 0 18 14 14 0 0 1 0-18z"/>',
  grid: '<rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/>',
  volume: '<path d="M11 5 6 9H2v6h4l5 4z"/><path d="M15.5 8.5a5 5 0 0 1 0 7"/><path d="M18.5 5.5a9 9 0 0 1 0 13"/>',
  speaker: '<path d="M11 5 6 9H2v6h4l5 4z"/><path d="M15.5 8.5a5 5 0 0 1 0 7"/>',
  headset: '<path d="M3 18v-6a9 9 0 0 1 18 0v6"/><path d="M21 19a2 2 0 0 1-2 2h-1a2 2 0 0 1-2-2v-3a2 2 0 0 1 2-2h3zM3 19a2 2 0 0 0 2 2h1a2 2 0 0 0 2-2v-3a2 2 0 0 0-2-2H3z"/>',
  'screen-share': '<rect x="2.5" y="3.5" width="19" height="13" rx="2"/><path d="M8 20.5h8M12 16.5v4"/><path d="M12 7v6M9.5 10.5 12 13l2.5-2.5"/>',
  lockOpen: '<rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 9.9-1"/>',
  clock2: '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
};

const SVG_NS = 'http://www.w3.org/2000/svg';

/** Build an inline SVG icon. */
export function icon(name, options = {}) {
  const markup = ICONS[name] || ICONS.info;
  const template = document.createElement('template');
  template.innerHTML =
    '<svg xmlns="' + SVG_NS + '" viewBox="0 0 24 24" fill="none" stroke="currentColor" ' +
    'stroke-width="' + (options.weight || '1.8') + '" stroke-linecap="round" stroke-linejoin="round"></svg>';
  const svg = template.content.firstElementChild.cloneNode(true);
  svg.innerHTML = markup;
  svg.setAttribute('aria-hidden', 'true');
  svg.setAttribute('focusable', 'false');
  if (options.size) {
    svg.style.width = options.size + 'px';
    svg.style.height = options.size + 'px';
  }
  if (options.className) svg.setAttribute('class', options.className);
  return svg;
}

/** Icon button with an accessible label. */
export function iconButton(name, label, onClick, options = {}) {
  const button = el('button', {
    className: 'iconbtn' + (options.className ? ' ' + options.className : ''),
    attrs: { type: 'button', 'aria-label': label, title: options.title || label },
    onClick,
  });
  // The class of the button belongs to the button: the icon inside it must
  // not carry it, or a rule for the button would also change the drawing.
  const { className, ...iconOptions } = options;
  button.appendChild(icon(name, iconOptions));
  return button;
}

/* ------------------------------------------------------------------ */
/* dates + numbers                                                    */
/* ------------------------------------------------------------------ */

/** Parse an API timestamp (MySQL DATETIME in UTC) into a Date. */
export function parseDate(value) {
  if (!value) return null;
  if (value instanceof Date) return Number.isNaN(value.getTime()) ? null : value;
  let text = String(value).trim();
  if (/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}$/.test(text)) {
    text = text.replace(' ', 'T') + 'Z';
  }
  const date = new Date(text);
  return Number.isNaN(date.getTime()) ? null : date;
}

const timeFormatter = new Intl.DateTimeFormat(undefined, { hour: '2-digit', minute: '2-digit' });
const dayFormatter = new Intl.DateTimeFormat(undefined, { day: 'numeric', month: 'short' });
const fullFormatter = new Intl.DateTimeFormat(undefined, { day: 'numeric', month: 'long', year: 'numeric' });

export function formatTime(value) {
  const date = parseDate(value);
  return date ? timeFormatter.format(date) : '';
}

export function formatRelative(value) {
  const date = parseDate(value);
  if (!date) return '';
  const diff = Date.now() - date.getTime();
  const minutes = Math.round(diff / 60000);
  if (minutes < 1) return 'now';
  if (minutes < 60) return minutes + 'm';
  const hours = Math.round(minutes / 60);
  if (hours < 24) return hours + 'h';
  const days = Math.round(hours / 24);
  if (days < 7) return days + 'd';
  return dayFormatter.format(date);
}

export function formatDayDivider(value) {
  const date = parseDate(value);
  if (!date) return '';
  const today = new Date();
  const yesterday = new Date(today.getTime() - 86400000);
  const sameDay = (a, b) => a.toDateString() === b.toDateString();
  if (sameDay(date, today)) return 'Today';
  if (sameDay(date, yesterday)) return 'Yesterday';
  return fullFormatter.format(date);
}

export function initials(name) {
  const text = String(name || '').trim();
  if (!text) return '?';
  const parts = text.split(/\s+/).filter(Boolean);
  if (parts.length === 1) return parts[0].slice(0, 2).toUpperCase();
  return (parts[0][0] + parts[parts.length - 1][0]).toUpperCase();
}

/** Avatar element for a user-ish object. */
export function avatar(user, options = {}) {
  const name = (user && (user.name || user.title || user.display_name)) || '';
  const url = user && (user.avatar_url || user.avatar_path);
  const node = el('div', {
    className: 'avatar' + (options.size ? ' avatar--' + options.size : '') + (options.tile ? ' avatar--tile' : ''),
    attrs: { 'aria-hidden': 'true' },
  });
  if (url) {
    const img = el('img', { attrs: { src: url, alt: '', loading: 'lazy', decoding: 'async' } });
    node.appendChild(img);
  } else {
    node.textContent = initials(name);
  }
  return node;
}

/** Convert internal coin units into a human readable amount. */
export function coinAmount(units, coinName) {
  const subunits = Number(serverSetting('wallet.coin_subunits', 100)) || 100;
  const value = (Number(units) || 0) / subunits;
  const formatted = value % 1 === 0 ? String(value) : value.toFixed(2);
  const name = coinName || serverSetting('wallet.coin_name', 'Coin');
  return { value: formatted, name, text: formatted + ' ' + name };
}

/** The symbol of the currency of the platform. */
const CURRENCY_SYMBOLS = {
  NGN: '₦',
  USD: '$',
  EUR: '€',
  GBP: '£',
  GHS: '₵',
  ZAR: 'R',
  KES: 'KSh',
};

/**
 * Format money: the small units become a real amount with the symbol of the
 * currency in front of it.
 *
 * The money of the platform is Nigerian Naira, so a package of coins that
 * costs 50,000 kobo is written as ₦500.
 *
 * @param {number} minor the amount in the small units (kobo for Naira)
 * @param {string} currency the currency code, when it is known
 */
export function money(minor, currency) {
  const code = String(currency || serverSetting('business.currency', 'NGN') || 'NGN').toUpperCase();
  const subunits = Number(serverSetting('business.currency_subunits', 100)) || 100;
  const value = (Number(minor) || 0) / subunits;
  const formatted = value % 1 === 0
    ? String(Math.round(value * 100) / 100)
    : value.toFixed(2);
  const symbol = CURRENCY_SYMBOLS[code] || (code + ' ');
  return symbol + formatted;
}

/* ------------------------------------------------------------------ */
/* toast                                                              */
/* ------------------------------------------------------------------ */
let toastHost = null;

function getToastHost() {
  if (!toastHost || !toastHost.isConnected) {
    toastHost = document.getElementById('toasts');
  }
  return toastHost;
}

export function toast(message, options = {}) {
  const host = getToastHost();
  if (!host) return () => {};
  const node = el('div', { className: 'toast' + (options.type ? ' toast--' + options.type : '') });
  node.appendChild(el('span', { className: 'grow', text: message }));
  let timer = null;
  const dismiss = () => {
    if (timer) clearTimeout(timer);
    if (node.isConnected) node.remove();
  };
  if (options.actionLabel) {
    node.appendChild(el('button', {
      className: 'toast__action',
      attrs: { type: 'button' },
      text: options.actionLabel,
      onClick: () => {
        dismiss();
        if (options.onAction) options.onAction();
      },
    }));
  }
  host.appendChild(node);
  timer = setTimeout(dismiss, options.timeout ?? 4200);
  return dismiss;
}

/* ------------------------------------------------------------------ */
/* modal + sheet                                                      */
/* ------------------------------------------------------------------ */
const FOCUSABLE = 'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';

function trapFocus(container, event) {
  if (event.key !== 'Tab') return;
  const items = Array.from(container.querySelectorAll(FOCUSABLE)).filter((node) => node.offsetParent !== null);
  if (!items.length) return;
  const first = items[0];
  const last = items[items.length - 1];
  if (event.shiftKey && document.activeElement === first) {
    event.preventDefault();
    last.focus();
  } else if (!event.shiftKey && document.activeElement === last) {
    event.preventDefault();
    first.focus();
  }
}

/**
 * Modal dialog. Resolves with the value of the pressed action (or null).
 */
export function openModal(options = {}) {
  return new Promise((resolve) => {
    const overlay = document.getElementById('overlays') || document.body;
    const backdrop = el('div', { className: 'modal-backdrop' });
    const dialog = el('div', {
      className: 'modal',
      attrs: { role: 'dialog', 'aria-modal': 'true', 'aria-label': options.title || 'Dialog' },
    });

    let settled = false;
    const close = (value) => {
      if (settled) return;
      settled = true;
      document.removeEventListener('keydown', onKey, true);
      if (backdrop.isConnected) backdrop.remove();
      resolve(value === undefined ? null : value);
    };

    const onKey = (event) => {
      if (event.key === 'Escape' && options.dismissible !== false) {
        // The story viewer lies on top of the sheet: the escape key closes
        // the viewer first, and the sheet stays where it is.
        if (storyViewerIsOpen()) return;
        event.preventDefault();
        close(null);
        return;
      }
      trapFocus(dialog, event);
    };

    if (options.title) dialog.appendChild(el('h2', { className: 'modal__title', text: options.title }));
    const body = el('div', { className: 'modal__body' });
    append(body, typeof options.body === 'string' ? el('p', { text: options.body }) : options.body);
    dialog.appendChild(body);

    if (options.actions && options.actions.length) {
      const actions = el('div', { className: 'modal__actions' });
      options.actions.forEach((action) => {
        const button = el('button', {
          className: 'btn' + (action.variant ? ' btn--' + action.variant : ''),
          attrs: { type: 'button' },
          text: action.label,
          onClick: async () => {
            if (action.onClick) {
              const result = await action.onClick(dialog);
              if (result === false) return;
              if (result !== undefined) {
                close(result);
                return;
              }
            }
            if (action.closeAfter !== false) close(action.value ?? null);
          },
        });
        actions.appendChild(button);
      });
      dialog.appendChild(actions);
    }

    backdrop.appendChild(dialog);
    backdrop.addEventListener('mousedown', (event) => {
      if (event.target === backdrop && options.dismissible !== false) close(null);
    });
    document.addEventListener('keydown', onKey, true);
    overlay.appendChild(backdrop);

    const focusTarget = dialog.querySelector(FOCUSABLE);
    if (focusTarget) focusTarget.focus();
  });
}

/**
 * Bottom sheet. Resolves with the value of the pressed action (or null).
 */
export function openSheet(options = {}) {
  return new Promise((resolve) => {
    const overlay = document.getElementById('overlays') || document.body;
    const backdrop = el('div', { className: 'sheet-backdrop' });
    const sheet = el('div', {
      className: 'sheet',
      attrs: { role: 'dialog', 'aria-modal': 'true', 'aria-label': options.title || 'Options' },
    });

    let settled = false;
    const close = (value) => {
      if (settled) return;
      settled = true;
      document.removeEventListener('keydown', onKey, true);
      if (backdrop.isConnected) backdrop.remove();
      resolve(value === undefined ? null : value);
    };

    const onKey = (event) => {
      if (event.key === 'Escape' && options.dismissible !== false) {
        // The story viewer lies on top of the sheet: the escape key closes
        // the viewer first, and the sheet stays where it is.
        if (storyViewerIsOpen()) return;
        event.preventDefault();
        close(null);
        return;
      }
      trapFocus(sheet, event);
    };

    sheet.appendChild(el('div', { className: 'sheet__handle', attrs: { 'aria-hidden': 'true' } }));
    if (options.title) sheet.appendChild(el('h2', { className: 'sheet__title', text: options.title }));
    if (options.subtitle) sheet.appendChild(el('p', { className: 'sheet__subtitle', text: options.subtitle }));

    const body = el('div', {});
    append(body, typeof options.body === 'string' ? el('p', { text: options.body }) : options.body);
    sheet.appendChild(body);

    if (options.actions && options.actions.length) {
      // The actions are shown in groups. Every group has a heading, every
      // item an icon in a badge and, when it helps, a second line that says
      // what the action does.
      const list = el('div', { className: 'sheet__actions' });
      let group = null;
      let groupNode = null;
      options.actions.forEach((action) => {
        const heading = action.group ? String(action.group) : '';
        if (heading !== group) {
          group = heading;
          groupNode = el('div', { className: 'sheet__group' });
          if (heading) {
            groupNode.appendChild(el('div', { className: 'sheet__group-title', text: heading }));
          }
          list.appendChild(groupNode);
        }

        const button = el('button', {
          className: 'menu-item'
            + (action.danger ? ' menu-item--danger' : '')
            + (action.primary ? ' menu-item--primary' : ''),
          attrs: { type: 'button' },
          onClick: async () => {
            if (action.onClick) {
              const result = await action.onClick();
              if (result === false) return;
              if (result !== undefined) {
                close(result);
                return;
              }
            }
            if (action.closeAfter !== false) close(action.value ?? null);
          },
        });
        if (action.icon) {
          button.appendChild(el('span', { className: 'menu-item__badge' }, icon(action.icon, { size: 18 })));
        }
        button.appendChild(el('span', { className: 'menu-item__text' }, [
          el('span', { className: 'menu-item__label', text: action.label }),
          action.hint ? el('span', { className: 'menu-item__hint', text: action.hint }) : null,
        ]));
        groupNode.appendChild(button);
      });
      sheet.appendChild(list);
    }

    // A sheet always has a way out that is not one of the actions: the
    // button at the bottom of the sheet. A sheet that carries actions gets
    // one by default; a sheet that only carries a body has to ask for it.
    const hasActions = Boolean(options.actions && options.actions.length);
    const wantsCancel = hasActions ? options.cancelText !== false : typeof options.cancelText === 'string';
    if (wantsCancel) {
      sheet.appendChild(el('button', {
        className: 'btn btn--block sheet__cancel',
        attrs: { type: 'button' },
        text: typeof options.cancelText === 'string' ? options.cancelText : 'Cancel',
        onClick: () => close(null),
      }));
    }

    backdrop.appendChild(sheet);
    backdrop.addEventListener('mousedown', (event) => {
      if (event.target === backdrop && options.dismissible !== false) close(null);
    });
    document.addEventListener('keydown', onKey, true);
    overlay.appendChild(backdrop);

    // The caller may need to close the sheet itself, for example when a
    // reaction has been picked inside it.
    if (typeof options.onOpen === 'function') {
      try {
        options.onOpen(close);
      } catch (_) { /* the sheet stays open */ }
    }

    const focusTarget = sheet.querySelector(FOCUSABLE);
    if (focusTarget) focusTarget.focus();
  });
}

/** Yes / no dialog. */
export async function confirmDialog(options = {}) {
  const result = await openModal({
    title: options.title || 'Are you sure?',
    body: options.message || '',
    actions: [
      { label: options.cancelText || 'Cancel', value: false },
      {
        label: options.confirmText || 'Confirm',
        variant: options.danger ? 'danger' : 'primary',
        value: true,
      },
    ],
  });
  return result === true;
}

/**
 * Small form sheet. Resolves with an object of values, or null when closed.
 */
export function openFormSheet(options = {}) {
  return new Promise((resolve) => {
    const overlay = document.getElementById('overlays') || document.body;
    const backdrop = el('div', { className: 'sheet-backdrop' });
    const sheet = el('div', {
      className: 'sheet',
      attrs: { role: 'dialog', 'aria-modal': 'true', 'aria-label': options.title || 'Form' },
    });

    const fields = {};
    const wrappers = {};
    let settled = false;
    const close = (value) => {
      if (settled) return;
      settled = true;
      document.removeEventListener('keydown', onKey, true);
      if (backdrop.isConnected) backdrop.remove();
      resolve(value === undefined ? null : value);
    };
    const onKey = (event) => {
      if (event.key === 'Escape') {
        // The story viewer lies on top of the sheet: the escape key closes
        // the viewer first, and the sheet stays where it is.
        if (storyViewerIsOpen()) return;
        event.preventDefault();
        close(null);
        return;
      }
      trapFocus(sheet, event);
    };

    sheet.appendChild(el('div', { className: 'sheet__handle', attrs: { 'aria-hidden': 'true' } }));
    if (options.title) sheet.appendChild(el('h2', { className: 'sheet__title', text: options.title }));
    if (options.intro) {
      sheet.appendChild(typeof options.intro === 'string'
        ? el('p', { className: 'muted small', text: options.intro })
        : options.intro);
    }

    const form = el('form', { className: 'stack', attrs: { novalidate: 'novalidate' } });
    (options.fields || []).forEach((field) => {
      const id = 'f_' + field.name;
      const label = el('label', { className: 'field' });
      label.appendChild(el('span', { className: 'field__label', text: field.label }));
      let input;
      if (field.type === 'toggle') {
        // A switch: the text stays on the left, the switch on the right.
        label.classList.add('field--toggle');
        input = el('input', {
          className: 'switch__input',
          attrs: { id, name: field.name, type: 'checkbox', role: 'switch' },
        });
        input.checked = field.value === true || field.value === 1 || field.value === '1' || field.value === 'true';
        const track = el('span', { className: 'switch__track', attrs: { 'aria-hidden': 'true' } });
        track.appendChild(el('span', { className: 'switch__thumb' }));
        label.appendChild(el('span', { className: 'switch' }, input, track));
      } else if (field.type === 'textarea') {
        input = el('textarea', { className: 'textarea', attrs: { id, name: field.name, rows: field.rows || 3, placeholder: field.placeholder || '' } });
      } else if (field.type === 'select') {
        input = el('select', { className: 'select', attrs: { id, name: field.name } });
        (field.options || []).forEach((option) => {
          // The value may be written as "value" or as "key". Both are
          // accepted, because a missing value once sent the literal string
          // "undefined" to the server.
          const value = option.value !== undefined && option.value !== null
            ? option.value
            : (option.key !== undefined ? option.key : '');
          input.appendChild(el('option', { attrs: { value: String(value) }, text: option.label }));
        });
      } else {
        input = el('input', {
          className: 'input',
          attrs: {
            id,
            name: field.name,
            type: field.type || 'text',
            placeholder: field.placeholder || '',
            inputmode: field.inputmode || null,
            accept: field.accept || null,
            multiple: field.multiple ? 'multiple' : null,
            min: field.min,
            max: field.max,
            step: field.step,
          },
        });
      }
      if (field.type !== 'toggle' && field.value !== undefined && field.value !== null) input.value = String(field.value);
      // A toggle already sits inside its own switch, and it has to stay
      // there: the input covers the switch with an invisible box, and a box
      // that is loose in the label would cover the whole sheet and swallow
      // every click on it.
      if (field.type !== 'toggle') {
        label.appendChild(input);
      }
      if (field.hint) label.appendChild(el('span', { className: 'field__hint', text: field.hint }));
      fields[field.name] = input;
      wrappers[field.name] = label;
      form.appendChild(label);
    });

    // A field may depend on another one: "visibleWhen" names the field it
    // watches. The field stays out of sight while the other one is off.
    const dependsOn = Object.keys(fields).filter((name) => {
      const field = (options.fields || []).find((item) => item.name === name);
      return field && field.visibleWhen;
    });
    dependsOn.forEach((name) => {
      const field = (options.fields || []).find((item) => item.name === name);
      const other = fields[field.visibleWhen];
      const wrapper = wrappers[name];
      if (!other || !wrapper) return;
      const wanted = field.visibleValue === undefined ? true : field.visibleValue;
      const refresh = () => {
        let visible;
        if (other.type === 'checkbox') {
          visible = other.checked === (wanted === true || wanted === 'true' || wanted === 1 || wanted === '1');
        } else {
          visible = other.value.trim() === (wanted === true ? '' : String(wanted));
        }
        wrapper.hidden = !visible;
      };
      other.addEventListener('input', refresh);
      other.addEventListener('change', refresh);
      refresh();
    });

    const error = el('p', { className: 'field__error', attrs: { role: 'alert' } });
    form.appendChild(error);

    const actions = el('div', { className: 'modal__actions' });
    actions.appendChild(el('button', {
      className: 'btn', attrs: { type: 'button' }, text: 'Cancel',
      onClick: () => close(null),
    }));
    actions.appendChild(el('button', {
      className: 'btn btn--primary', attrs: { type: 'submit' }, text: options.submitText || 'Save',
    }));
    form.appendChild(actions);

    form.addEventListener('submit', (event) => {
      event.preventDefault();
      const values = {};
      Object.keys(fields).forEach((name) => {
        if (fields[name].type === 'file') {
          values[name] = Array.from(fields[name].files || []);
        } else if (fields[name].type === 'checkbox') {
          values[name] = fields[name].checked;
        } else {
          values[name] = fields[name].value.trim();
        }
      });
      if (options.validate) {
        const problem = options.validate(values);
        if (problem) {
          error.textContent = problem;
          return;
        }
      }
      close(values);
    });

    sheet.appendChild(form);
    backdrop.appendChild(sheet);
    backdrop.addEventListener('mousedown', (event) => {
      if (event.target === backdrop) close(null);
    });
    document.addEventListener('keydown', onKey, true);
    overlay.appendChild(backdrop);

    const first = Object.values(fields)[0];
    if (first) first.focus();
  });
}

/* ------------------------------------------------------------------ */
/* states                                                             */
/* ------------------------------------------------------------------ */

/** Loading placeholder rows. */
export function skeletonRows(count = 5, options = {}) {
  const box = el('div', { className: 'stack stack--sm', attrs: { 'aria-hidden': 'true' } });
  for (let index = 0; index < count; index += 1) {
    const row = el('div', { className: 'skel-row' });
    row.appendChild(el('div', { className: 'skeleton', style: { width: '44px', height: '44px', 'border-radius': '50%' } }));
    const body = el('div', { className: 'grow' });
    body.appendChild(el('div', { className: 'skeleton skel-line skel-line--md' }));
    body.appendChild(el('div', { className: 'skeleton skel-line skel-line--sm' }));
    row.appendChild(body);
    box.appendChild(row);
  }
  const live = el('p', { className: 'sr-only', attrs: { role: 'status' }, text: options.label || 'Loading' });
  return el('div', {}, box, live);
}

/** Empty list state. */
export function emptyState(options = {}) {
  const box = el('div', { className: 'empty' });
  const iconBox = el('div', { className: 'empty__icon' });
  iconBox.appendChild(icon(options.icon || 'chat', { size: 26 }));
  box.appendChild(iconBox);
  if (options.title) box.appendChild(el('p', { className: 'empty__title', text: options.title }));
  if (options.text) box.appendChild(el('p', { className: 'empty__text', text: options.text }));
  if (options.actionLabel) {
    box.appendChild(el('button', {
      className: 'btn btn--primary', attrs: { type: 'button' }, text: options.actionLabel,
      onClick: options.onAction,
    }));
  }
  return box;
}

/** "This part is not available yet" state (used for missing endpoints). */
export function pendingState(options = {}) {
  const box = el('div', { className: 'pending' });
  const iconBox = el('span', { className: 'pending__icon' });
  iconBox.appendChild(icon('clock', { size: 18 }));
  box.appendChild(iconBox);
  const body = el('div', { className: 'grow' });
  body.appendChild(el('div', { className: 'strong', text: options.title || 'Not available yet' }));
  body.appendChild(el('div', { className: 'small', text: options.text || 'This part of the app has not been released yet. Everything else keeps working.' }));
  if (options.actionLabel) {
    body.appendChild(el('button', {
      className: 'btn btn--sm', attrs: { type: 'button' }, text: options.actionLabel,
      onClick: options.onAction,
    }));
  }
  box.appendChild(body);
  return box;
}

/** Error state with a retry action. */
export function errorState(error, onRetry) {
  const box = el('div', { className: 'empty' });
  const iconBox = el('div', { className: 'empty__icon' });
  iconBox.appendChild(icon('warning', { size: 26 }));
  box.appendChild(iconBox);
  box.appendChild(el('p', { className: 'empty__title', text: 'Something went wrong' }));
  box.appendChild(el('p', { className: 'empty__text', text: (error && error.message) || 'Please try again.' }));
  if (onRetry) {
    box.appendChild(el('button', {
      className: 'btn btn--primary', attrs: { type: 'button' }, text: 'Try again',
      onClick: onRetry,
    }));
  }
  return box;
}

/* ------------------------------------------------------------------ */
/* encryption indicator                                               */
/* ------------------------------------------------------------------ */

/**
 * The shield indicator. The colour comes from the server state
 * (GET /encryption/status) through store.encryptionFor().
 */
export function shieldButton(context, options = {}) {
  const state = encryptionFor(context);
  // A client that knows more than the server (a contact without a key) can
  // force the level.
  const level = options.level || state.level;
  const label = options.label || state.label;
  const button = el('button', {
    className: 'shield' + (options.size === 'sm' ? ' shield--sm' : options.size === 'lg' ? ' shield--lg' : ''),
    attrs: {
      type: 'button',
      'aria-label': 'Encryption status: ' + label,
      title: label,
      'data-level': level,
    },
    onClick: (event) => {
      event.stopPropagation();
      openEncryptionSheet(context);
    },
  });
  button.appendChild(icon(level === 'e2e' ? 'shieldLock' : 'shieldCheck', { size: options.size === 'lg' ? 24 : 16 }));
  return button;
}

/** Bottom sheet with the plain-language encryption explanation. */
export function openEncryptionSheet(context) {
  const state = encryptionFor(context);
  const body = el('div', { className: 'stack' });

  const level = el('div', { className: 'row' });
  level.appendChild(shieldButton(context, { size: 'lg' }));
  const levelText = el('div', { className: 'grow' });
  levelText.appendChild(el('div', { className: 'strong', text: state.label }));
  levelText.appendChild(el('div', {
    className: 'small muted',
    text: state.level === 'e2e'
      ? 'Only you and the other person can read the messages.'
      : 'Messages travel over an encrypted connection, but our servers can read them.',
  }));
  level.appendChild(levelText);
  body.appendChild(level);

  const notice = state.notice || 'The encryption status could not be loaded yet.';
  body.appendChild(el('p', { className: 'prewrap', text: notice }));

  body.appendChild(el('div', { className: 'card' }, [
    el('h3', { className: 'card__title', text: 'What is protected' }),
    el('p', {
      className: 'small muted',
      text: state.level === 'e2e'
        ? 'The text is encrypted on this device before it leaves it. The server only ever stores unreadable ciphertext.'
        : 'The connection between this app and the server is protected with TLS. The server receives readable content.',
    }),
    el('h3', { className: 'card__title', text: 'Who can read it' }),
    el('p', {
      className: 'small muted',
      text: state.level === 'e2e'
        ? 'You and the person you are talking to. Nobody else, not even us.'
        : 'You, the person you are talking to, and the operators of the service.',
    }),
    el('h3', { className: 'card__title', text: 'What is not protected' }),
    el('p', {
      className: 'small muted',
      text: 'Group chats, status posts, feed posts, payments and coin trades are not end-to-end encrypted. Deleted copies can still exist on the devices of the people you talked to.',
    }),
    el('h3', { className: 'card__title', text: 'If you lose your keys' }),
    el('p', {
      className: 'small muted',
      text: 'Encrypted history that cannot be unlocked is lost for good. Keep your recovery phrase somewhere safe and never share your device key.',
    }),
  ]));

  return openSheet({
    title: 'Encryption',
    body,
    actions: [
      {
        label: 'Read the user guide',
        icon: 'help',
        hint: 'How the encryption of your chats works.',
        onClick: () => {
          window.location.href = '/help';
          return true;
        },
      },
    ],
  });
}

/* ------------------------------------------------------------------ */
/* misc                                                               */
/* ------------------------------------------------------------------ */

/** Debounce helper. */
export function debounce(fn, wait = 250) {
  let timer = null;
  return (...args) => {
    if (timer) clearTimeout(timer);
    timer = setTimeout(() => fn(...args), wait);
  };
}

/* ------------------------------------------------------------------ */
/* verification badge                                                 */
/* ------------------------------------------------------------------ */

/**
 * Returns a <span> element containing a small inline SVG badge for the given
 * colour, or null when colour is falsy or unrecognised.
 *
 * @param {string|null|undefined} colour  'green' | 'yellow' | 'blue' | 'red'
 * @returns {HTMLSpanElement|null}
 */
export function verificationBadge(colour) {
  if (!colour) return null;
  const configs = {
    green:  { title: 'Verified',              fill: '#22c55e', icon: 'check' },
    yellow: { title: 'Under review',          fill: '#eab308', icon: 'warn'  },
    blue:   { title: 'Trusted',               fill: '#3b82f6', icon: 'check' },
    red:    { title: 'Flagged by admin',       fill: '#ef4444', icon: 'flag'  },
  };
  const cfg = configs[colour];
  if (!cfg) return null;

  const span = document.createElement('span');
  span.className = 'verification-badge verification-badge--' + colour;
  span.setAttribute('aria-label', cfg.title);
  span.setAttribute('title', cfg.title);

  const svgNS = 'http://www.w3.org/2000/svg';
  const svg = document.createElementNS(svgNS, 'svg');
  svg.setAttribute('viewBox', '0 0 16 16');
  svg.setAttribute('width', '14');
  svg.setAttribute('height', '14');
  svg.setAttribute('aria-hidden', 'true');
  svg.setAttribute('focusable', 'false');

  if (cfg.icon === 'flag') {
    // Red flag — no circle background
    const path = document.createElementNS(svgNS, 'path');
    path.setAttribute('d', 'M3 2v12M3 2l9 3-9 3');
    path.setAttribute('stroke', '#ef4444');
    path.setAttribute('fill', 'none');
    path.setAttribute('stroke-width', '1.6');
    path.setAttribute('stroke-linecap', 'round');
    svg.appendChild(path);
  } else {
    // Coloured circle background
    const circle = document.createElementNS(svgNS, 'circle');
    circle.setAttribute('cx', '8');
    circle.setAttribute('cy', '8');
    circle.setAttribute('r', '7');
    circle.setAttribute('fill', cfg.fill);
    svg.appendChild(circle);

    const inner = document.createElementNS(svgNS, 'path');
    if (cfg.icon === 'check') {
      inner.setAttribute('d', 'M5 8l2 2 4-4');
    } else {
      // warn: exclamation mark
      inner.setAttribute('d', 'M8 5v3M8 10h.01');
    }
    inner.setAttribute('stroke', '#fff');
    inner.setAttribute('fill', 'none');
    inner.setAttribute('stroke-width', '1.6');
    inner.setAttribute('stroke-linecap', 'round');
    inner.setAttribute('stroke-linejoin', 'round');
    svg.appendChild(inner);
  }

  span.appendChild(svg);
  return span;
}

/**
 * Open a user profile sheet by dynamically importing the userProfile view.
 *
 * @param {number|string|null|undefined} userId
 */
export async function openUserProfile(userId) {
  if (!userId) return;
  const sheetBody = document.createElement('div');
  const closeSheet = openSheet({ title: 'Profile', body: sheetBody });
  try {
    const { render } = await import('./views/userProfile.js');
    const node = render({ userId, close: () => closeSheet });
    sheetBody.appendChild(node);
  } catch (err) {
    sheetBody.textContent = 'Could not load profile.';
  }
}

/**
 * Open the direct conversation with a person.
 *
 * The caller knows the person, not the conversation: the server finds the
 * chat that is already there and opens a new one when there is none. The id
 * of the conversation comes back so the app can go straight to it.
 *
 * @param {number|string|null|undefined} userId
 * @returns {Promise<number>} the id of the conversation
 */
export async function openConversationWith(userId) {
  const id = Number(userId);
  if (!id) throw new Error('That person is not known.');
  const { data } = await api.post('/conversations', { user_id: id });
  const conversation = (data && data.conversation && typeof data.conversation === 'object')
    ? data.conversation
    : data;
  const conversationId = Number(conversation && conversation.id);
  if (!conversationId) throw new Error('The conversation could not be opened.');
  return conversationId;
}
