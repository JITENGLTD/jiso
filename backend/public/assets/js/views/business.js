/**
 * The business module: the shop-front, its catalogue, its records and the
 * documents it produces.
 *
 * The whole area lives under one route. The screen keeps a small state
 * object and re-renders the active tab whenever something changes.
 */

import { api, ApiError, getTokens } from '../api.js';
import { hasFeature, serverSetting } from '../store.js';
import {
  coinAmount,
  el,
  emptyState,
  errorState,
  formatRelative,
  icon,
  iconButton,
  openFormSheet,
  pendingState,
  toast,
} from '../ui.js';

const TABS = [
  { key: 'profile', label: 'Profile', icon: 'briefcase' },
  { key: 'catalogue', label: 'Catalogue', icon: 'file', feature: 'business.catalog' },
  { key: 'portfolio', label: 'Portfolio', icon: 'image', feature: 'business.catalog' },
  { key: 'records', label: 'Records', icon: 'people', feature: 'business.records' },
  { key: 'documents', label: 'Documents', icon: 'download', feature: 'business.documents' },
  { key: 'slots', label: 'Extra profiles', icon: 'coin', feature: 'business.extra_profiles' },
];

const RECORD_TABS = [
  { key: 'customers', label: 'Customers' },
  { key: 'staff', label: 'Staff' },
  { key: 'projects', label: 'Projects' },
  { key: 'schedule', label: 'Schedule' },
];

const state = {
  profiles: [],
  eligibility: null,
  slots: null,
  profile: null,
  detail: null,
  tab: 'profile',
  recordTab: 'customers',
  loading: false,
  error: null,
};

let root = null;
let body = null;

/* ------------------------------------------------------------------ */
/* helpers                                                            */
/* ------------------------------------------------------------------ */

/**
 * The money of the platform: Nigerian Naira, written with its symbol.
 *
 * The amount is in the small units (kobo), and the number of units in one
 * naira is a setting of the server.
 */
function money(units, currency) {
  const subunits = Number(serverSetting('business.currency_subunits', 100)) || 100;
  const value = Number(units || 0) / subunits;
  const code = String(currency || serverSetting('business.currency', 'NGN') || 'NGN').toUpperCase();
  const symbols = { NGN: '\u20A6', USD: '$', EUR: '\u20AC', GBP: '\u00A3' };
  const symbol = symbols[code] || (code + ' ');
  return symbol + value.toLocaleString('en-NG', {
    minimumFractionDigits: value % 1 === 0 ? 0 : 2,
    maximumFractionDigits: 2,
  });
}

function describeError(error) {
  if (error instanceof ApiError) {
    if (error.featureDisabled) return 'This part of the business module is switched off.';
    return error.message;
  }
  return 'Something went wrong.';
}

/**
 * Fetch the PDF of a document and hand it to the browser.
 *
 * The endpoint needs the bearer token, so it cannot be a plain link.
 */
async function downloadPdf(documentId, number) {
  const tokens = getTokens();
  const headers = {};
  if (tokens && tokens.access_token) headers.Authorization = 'Bearer ' + tokens.access_token;

  const response = await fetch('/api/v1/business/documents/' + documentId + '/pdf', {
    headers,
    credentials: 'same-origin',
    cache: 'no-store',
  });

  if (!response.ok) {
    toast('The PDF could not be produced.', { tone: 'error' });
    return;
  }

  const blob = await response.blob();
  const url = URL.createObjectURL(blob);
  const link = el('a', { attrs: { href: url, download: (number || 'document') + '.pdf' } });
  document.body.appendChild(link);
  link.click();
  link.remove();
  setTimeout(() => URL.revokeObjectURL(url), 2000);
  toast('The PDF was downloaded.');
}

/* ------------------------------------------------------------------ */
/* loading                                                            */
/* ------------------------------------------------------------------ */

async function loadIndex() {
  state.loading = true;
  state.error = null;
  paint();

  try {
    const { data } = await api.get('/business/profiles');
    state.profiles = data.items || [];
    state.eligibility = data.eligibility || null;
    state.slots = data.slots || null;
    state.profile = state.profiles[0] || null;
  } catch (error) {
    state.error = error;
  }

  state.loading = false;
  paint();

  if (state.profile) await loadProfile();
}

async function loadProfile() {
  if (!state.profile) {
    state.detail = null;
    paint();
    return;
  }
  try {
    const { data } = await api.get('/business/profiles/' + state.profile.id);
    state.detail = data;
  } catch (error) {
    state.error = error;
  }
  paint();
}

/* ------------------------------------------------------------------ */
/* painting                                                           */
/* ------------------------------------------------------------------ */

function paint() {
  if (!root || !body) return;

  body.replaceChildren();

  if (state.error) {
    body.appendChild(errorState(state.error, () => { state.error = null; loadIndex(); }));
    return;
  }
  if (state.loading) {
    body.appendChild(pendingState({ title: 'Loading your business' }));
    return;
  }

  if (!state.profiles.length) {
    body.appendChild(emptyState({
      icon: 'briefcase',
      title: 'No business profile yet',
      text: state.eligibility && state.eligibility.allowed
        ? 'Open a shop-front for your business or your freelance work.'
        : (state.eligibility ? state.eligibility.reason : ''),
      actionLabel: state.eligibility && state.eligibility.allowed ? 'Create a business profile' : null,
      onAction: () => createProfile(),
    }));
    return;
  }

  body.appendChild(profileSwitcher());

  const tabs = TABS.filter((tab) => !tab.feature || hasFeature(tab.feature));
  const bar = el('div', { className: 'biz-tabs' });
  tabs.forEach((tab) => {
    const button = el('button', {
      className: 'biz-tab' + (state.tab === tab.key ? ' biz-tab--active' : ''),
      attrs: { type: 'button', 'aria-current': state.tab === tab.key ? 'page' : null },
      onClick: () => { state.tab = tab.key; paint(); },
    });
    button.appendChild(icon(tab.icon, { size: 16 }));
    button.appendChild(el('span', { text: tab.label }));
    bar.appendChild(button);
  });
  body.appendChild(bar);

  const panel = el('div', { className: 'biz-panel' });
  body.appendChild(panel);

  switch (state.tab) {
    case 'catalogue': panel.appendChild(catalogueTab()); break;
    case 'portfolio': panel.appendChild(portfolioTab()); break;
    case 'records': panel.appendChild(recordsTab()); break;
    case 'documents': panel.appendChild(documentsTab()); break;
    case 'slots': panel.appendChild(slotsTab()); break;
    default: panel.appendChild(profileTab()); break;
  }
}

function profileSwitcher() {
  const wrap = el('div', { className: 'biz-switcher' });

  state.profiles.forEach((profile) => {
    const active = state.profile && state.profile.id === profile.id;
    const button = el('button', {
      className: 'biz-switch' + (active ? ' biz-switch--active' : ''),
      attrs: { type: 'button' },
      onClick: async () => {
        state.profile = profile;
        state.detail = null;
        paint();
        await loadProfile();
      },
    });
    button.appendChild(el('span', { className: 'biz-switch__name', text: profile.name }));
    button.appendChild(el('span', { className: 'tiny muted', text: profile.status.replace('_', ' ') }));
    wrap.appendChild(button);
  });

  wrap.appendChild(iconButton('plus', 'Add another business', async () => { await createProfile(); }));

  return wrap;
}

function profileTab() {
  const card = el('div', { className: 'card stack' });
  const profile = state.profile || {};

  card.appendChild(el('div', { className: 'row' }, [
    el('div', { className: 'grow' }, [
      el('div', { className: 'strong', text: profile.name || 'Business' }),
      el('div', { className: 'tiny muted', text: profile.tagline || 'No tagline yet' }),
    ]),
    statusPill(profile.status),
  ]));

  const details = el('div', { className: 'biz-details' });
  addDetail(details, 'Category', profile.category);
  addDetail(details, 'Phone', profile.phone);
  addDetail(details, 'WhatsApp', profile.whatsapp);
  addDetail(details, 'Email', profile.email);
  addDetail(details, 'Address', [profile.address, profile.city].filter(Boolean).join(', '));
  addDetail(details, 'Opening hours', profile.opening_hours);
  addDetail(details, 'Tax id', profile.tax_id);
  addDetail(details, 'Registration number', profile.registration_number);
  addDetail(details, 'Public page', profile.slug ? '/b/' + profile.slug : null);
  card.appendChild(details);

  if (profile.skills && profile.skills.length) {
    const skills = el('div', { className: 'row row--tight' });
    profile.skills.forEach((skill) => {
      skills.appendChild(el('span', { className: 'chip', text: skill }));
    });
    card.appendChild(skills);
  }

  const actions = el('div', { className: 'row row--tight' });
  actions.appendChild(el('button', {
    className: 'btn btn--ghost',
    attrs: { type: 'button' },
    onClick: () => editProfile(),
  }, [icon('settings', { size: 16 }), el('span', { text: 'Edit' })]));

  if (profile.status === 'draft') {
    actions.appendChild(el('button', {
      className: 'btn btn--primary',
      attrs: { type: 'button' },
      onClick: async () => {
        try {
          await api.post('/business/profiles/' + profile.id + '/submit', {});
          toast('Sent to the administrator for review.');
          await loadIndex();
        } catch (error) {
          toast(describeError(error), { tone: 'error' });
        }
      },
    }, [icon('check', { size: 16 }), el('span', { text: 'Submit for review' })]));
  }
  card.appendChild(actions);

  if (profile.review_note) {
    card.appendChild(el('div', { className: 'notice notice--warn tiny', text: profile.review_note }));
  }

  const counts = el('div', { className: 'biz-counters' });
  const detail = state.detail || {};
  const counter = profile.counts || {};
  [
    ['Products', counter.products || 0],
    ['Portfolio', counter.portfolio || 0],
    ['Customers', counter.customers || 0],
    ['Projects', counter.projects || 0],
    ['Documents', counter.documents || 0],
    ['Views', profile.view_count || 0],
  ].forEach(([label, value]) => {
    counts.appendChild(el('div', { className: 'biz-counter' }, [
      el('div', { className: 'biz-counter__value', text: String(value) }),
      el('div', { className: 'tiny muted', text: label }),
    ]));
  });
  card.appendChild(counts);

  if (profile.slug) {
    const link = el('a', {
      className: 'btn btn--ghost',
      attrs: { href: '/b/' + profile.slug, target: '_blank', rel: 'noopener' },
    }, [icon('eye', { size: 16 }), el('span', { text: 'Open the public page' })]);
    card.appendChild(link);
  }

  void detail;
  return card;
}

function statusPill(status) {
  const map = {
    draft: 'Draft',
    pending_review: 'In review',
    active: 'Published',
    suspended: 'Suspended',
  };
  const tone = status === 'active' ? 'success' : (status === 'suspended' ? 'danger' : 'warning');
  return el('span', { className: 'badge badge--' + tone, text: map[status] || status });
}

function addDetail(parent, label, value) {
  if (!value) return;
  parent.appendChild(el('div', { className: 'biz-detail' }, [
    el('span', { className: 'tiny muted', text: label }),
    el('span', { className: 'small', text: String(value) }),
  ]));
}

/* ------------------------------------------------------------------ */
/* the catalogue                                                      */
/* ------------------------------------------------------------------ */

function catalogueTab() {
  const card = el('div', { className: 'card stack' });
  const items = (state.detail && state.detail.products) || [];

  card.appendChild(el('div', { className: 'row' }, [
    el('div', { className: 'grow' }, [
      el('div', { className: 'strong', text: 'Catalogue' }),
      el('div', { className: 'tiny muted', text: 'What you sell' }),
    ]),
    iconButton('plus', 'Add an item', () => addProduct()),
  ]));

  if (!items.length) {
    card.appendChild(el('p', { className: 'muted small', text: 'Nothing in the catalogue yet.' }));
    return card;
  }

  const list = el('div', { className: 'list' });
  items.forEach((item) => {
    const row = el('div', { className: 'list__item' });
    row.appendChild(el('div', { className: 'grow' }, [
      el('div', { className: 'small strong', text: item.name }),
      el('div', { className: 'tiny muted', text: item.description || (item.is_service ? 'Service' : 'Product') }),
    ]));
    row.appendChild(el('span', { className: 'small', text: item.price_units ? money(item.price_units, item.currency) : 'Ask for a price' }));
    row.appendChild(iconButton('settings', 'Edit ' + item.name, () => addProduct(item)));
    list.appendChild(row);
  });
  card.appendChild(list);

  return card;
}

/* ------------------------------------------------------------------ */
/* the portfolio                                                      */
/* ------------------------------------------------------------------ */

function portfolioTab() {
  const card = el('div', { className: 'card stack' });
  const items = (state.detail && state.detail.portfolio) || [];

  card.appendChild(el('div', { className: 'row' }, [
    el('div', { className: 'grow' }, [
      el('div', { className: 'strong', text: 'Portfolio' }),
      el('div', { className: 'tiny muted', text: 'Work you have already done' }),
    ]),
    iconButton('plus', 'Add a piece of work', () => addPortfolioItem()),
  ]));

  if (!items.length) {
    card.appendChild(el('p', { className: 'muted small', text: 'No portfolio entries yet.' }));
    return card;
  }

  const list = el('div', { className: 'list' });
  items.forEach((item) => {
    const row = el('div', { className: 'list__item' });
    row.appendChild(el('div', { className: 'grow' }, [
      el('div', { className: 'small strong', text: item.title }),
      el('div', { className: 'tiny muted', text: [item.client_name, item.completed_at].filter(Boolean).join(' - ') || item.description || '' }),
    ]));
    row.appendChild(iconButton('settings', 'Edit ' + item.title, () => addPortfolioItem(item)));
    list.appendChild(row);
  });
  card.appendChild(list);

  return card;
}

/* ------------------------------------------------------------------ */
/* the records                                                        */
/* ------------------------------------------------------------------ */

function recordsTab() {
  const wrap = el('div', { className: 'stack' });

  const bar = el('div', { className: 'biz-tabs biz-tabs--sub' });
  RECORD_TABS.forEach((tab) => {
    bar.appendChild(el('button', {
      className: 'biz-tab' + (state.recordTab === tab.key ? ' biz-tab--active' : ''),
      attrs: { type: 'button' },
      onClick: () => { state.recordTab = tab.key; paint(); },
    }, [el('span', { text: tab.label })]));
  });
  wrap.appendChild(bar);

  const card = el('div', { className: 'card stack' });
  const detail = state.detail || {};

  if (state.recordTab === 'customers') {
    card.appendChild(sectionHeader('Customers', 'Who you serve', 'plus', () => addCustomer()));
    const list = el('div', { className: 'list' });
    (detail.customers || []).forEach((customer) => {
      const row = el('div', { className: 'list__item' });
      row.appendChild(el('div', { className: 'grow' }, [
        el('div', { className: 'small strong', text: customer.name }),
        el('div', { className: 'tiny muted', text: [customer.phone, customer.email].filter(Boolean).join(' - ') }),
      ]));
      row.appendChild(iconButton('settings', 'Edit ' + customer.name, () => addCustomer(customer)));
      list.appendChild(row);
    });
    if (!(detail.customers || []).length) {
      list.appendChild(el('div', { className: 'list__item' }, [el('span', { className: 'muted small', text: 'No customers yet.' })]));
    }
    card.appendChild(list);
  }

  if (state.recordTab === 'staff') {
    card.appendChild(sectionHeader('Staff', 'The people who work with you', 'plus', () => addStaff()));
    const list = el('div', { className: 'list' });
    (detail.staff || []).forEach((person) => {
      const row = el('div', { className: 'list__item' });
      row.appendChild(el('div', { className: 'grow' }, [
        el('div', { className: 'small strong', text: person.name }),
        el('div', { className: 'tiny muted', text: [person.role, person.phone].filter(Boolean).join(' - ') }),
      ]));
      row.appendChild(el('span', { className: 'tiny muted', text: person.status }));
      row.appendChild(iconButton('settings', 'Edit ' + person.name, () => addStaff(person)));
      list.appendChild(row);
    });
    if (!(detail.staff || []).length) {
      list.appendChild(el('div', { className: 'list__item' }, [el('span', { className: 'muted small', text: 'No staff yet.' })]));
    }
    card.appendChild(list);
  }

  if (state.recordTab === 'projects') {
    card.appendChild(sectionHeader('Projects', 'The work in flight', 'plus', () => addProject()));
    const list = el('div', { className: 'list' });
    (detail.projects || []).forEach((project) => {
      const row = el('div', { className: 'list__item' });
      row.appendChild(el('div', { className: 'grow' }, [
        el('div', { className: 'small strong', text: project.title }),
        el('div', { className: 'tiny muted', text: (project.task_done || 0) + '/' + (project.task_count || 0) + ' tasks done' }),
      ]));
      row.appendChild(el('span', { className: 'tiny muted', text: project.status }));
      row.appendChild(iconButton('right', 'Open ' + project.title, () => openProject(project)));
      list.appendChild(row);
    });
    if (!(detail.projects || []).length) {
      list.appendChild(el('div', { className: 'list__item' }, [el('span', { className: 'muted small', text: 'No projects yet.' })]));
    }
    card.appendChild(list);
  }

  if (state.recordTab === 'schedule') {
    card.appendChild(sectionHeader('Schedule', 'Your appointments', 'plus', () => addAppointment()));
    const list = el('div', { className: 'list' });
    (detail.appointments || []).forEach((appointment) => {
      const row = el('div', { className: 'list__item' });
      row.appendChild(el('div', { className: 'grow' }, [
        el('div', { className: 'small strong', text: appointment.title }),
        el('div', { className: 'tiny muted', text: formatRelative(appointment.starts_at) }),
      ]));
      row.appendChild(el('span', { className: 'tiny muted', text: appointment.customer_name || appointment.staff_name || '' }));
      list.appendChild(row);
    });
    if (!(detail.appointments || []).length) {
      list.appendChild(el('div', { className: 'list__item' }, [el('span', { className: 'muted small', text: 'Nothing booked yet.' })]));
    }
    card.appendChild(list);
  }

  wrap.appendChild(card);
  return wrap;
}

function sectionHeader(title, hint, iconName, onClick) {
  return el('div', { className: 'row' }, [
    el('div', { className: 'grow' }, [
      el('div', { className: 'strong', text: title }),
      el('div', { className: 'tiny muted', text: hint }),
    ]),
    iconButton(iconName, 'Add', onClick),
  ]);
}

/* ------------------------------------------------------------------ */
/* the documents                                                      */
/* ------------------------------------------------------------------ */

function documentsTab() {
  const card = el('div', { className: 'card stack' });
  const documents = (state.detail && state.detail.documents) || [];

  card.appendChild(el('div', { className: 'row' }, [
    el('div', { className: 'grow' }, [
      el('div', { className: 'strong', text: 'Invoices and receipts' }),
      el('div', { className: 'tiny muted', text: 'Numbered in order, never reused' }),
    ]),
    iconButton('plus', 'New document', () => addDocument()),
  ]));

  if (!documents.length) {
    card.appendChild(el('p', { className: 'muted small', text: 'No documents yet.' }));
    return card;
  }

  const list = el('div', { className: 'list' });
  documents.forEach((document) => {
    const row = el('div', { className: 'list__item' });
    row.appendChild(el('div', { className: 'grow' }, [
      el('div', { className: 'small strong', text: document.number }),
      el('div', { className: 'tiny muted', text: [document.kind, document.customer_name, document.issue_date].filter(Boolean).join(' - ') }),
    ]));
    row.appendChild(el('span', { className: 'small', text: money(document.total_units, document.currency) }));
    row.appendChild(el('span', { className: 'tiny muted', text: document.status }));
    row.appendChild(iconButton('download', 'Download the PDF of ' + document.number, async () => {
      await downloadPdf(document.id, document.number);
    }));
    if (document.status !== 'paid') {
      row.appendChild(iconButton('check', 'Mark ' + document.number + ' as paid', async () => {
        try {
          await api.patch('/business/profiles/' + state.profile.id + '/documents/' + document.id, { status: 'paid' });
          toast('Marked as paid.');
          await loadProfile();
        } catch (error) {
          toast(describeError(error), { tone: 'error' });
        }
      }));
    }
    list.appendChild(row);
  });
  card.appendChild(list);

  return card;
}

/* ------------------------------------------------------------------ */
/* the slots                                                          */
/* ------------------------------------------------------------------ */

function slotsTab() {
  const card = el('div', { className: 'card stack' });
  const slots = state.slots || {};

  card.appendChild(el('div', { className: 'strong', text: 'Extra business profiles' }));
  card.appendChild(el('p', { className: 'muted small', text: 'An extra profile needs an administrator to grant you a slot, and then you pay for it with coins. The grant is the decision; the payment is the money.' }));

  card.appendChild(el('div', { className: 'biz-counters' }, [
    el('div', { className: 'biz-counter' }, [
      el('div', { className: 'biz-counter__value', text: String(slots.profiles_used || 0) }),
      el('div', { className: 'tiny muted', text: 'Profiles open' }),
    ]),
    el('div', { className: 'biz-counter' }, [
      el('div', { className: 'biz-counter__value', text: String(slots.max_profiles || 0) }),
      el('div', { className: 'tiny muted', text: 'Maximum' }),
    ]),
    el('div', { className: 'biz-counter' }, [
      el('div', { className: 'biz-counter__value', text: coinAmount(slots.extra_price_units || 0, 'Coin').text || '0' }),
      el('div', { className: 'tiny muted', text: 'Price of an extra' }),
    ]),
  ]));

  const list = el('div', { className: 'list' });
  (slots.items || []).forEach((slot) => {
    const row = el('div', { className: 'list__item' });
    row.appendChild(el('div', { className: 'grow' }, [
      el('div', { className: 'small strong', text: 'Slot ' + slot.slot_index }),
      el('div', { className: 'tiny muted', text: slot.source + (slot.profile_name ? ' - ' + slot.profile_name : '') }),
    ]));
    row.appendChild(el('span', { className: 'tiny muted', text: slot.status }));
    if (slot.source === 'granted' && slot.status === 'available') {
      row.appendChild(el('button', {
        className: 'btn btn--primary btn--sm',
        attrs: { type: 'button' },
        onClick: async () => {
          try {
            await api.post('/business/slots/' + slot.id + '/pay', {});
            toast('Paid. You can open another business now.');
            await loadIndex();
          } catch (error) {
            toast(describeError(error), { tone: 'error' });
          }
        },
      }, [el('span', { text: 'Pay ' + coinAmount(slot.price_units, 'Coin').text })]));
    }
    list.appendChild(row);
  });
  card.appendChild(list);

  return card;
}

/* ------------------------------------------------------------------ */
/* the forms                                                          */
/* ------------------------------------------------------------------ */

async function createProfile() {
  const values = await openFormSheet({
    title: 'Create a business profile',
    intro: 'Your shop-front. You can change everything later.',
    fields: [
      { name: 'name', label: 'Business name', type: 'text', required: true },
      { name: 'tagline', label: 'One line about it', type: 'text' },
      { name: 'category', label: 'Category', type: 'text', value: 'general' },
      { name: 'phone', label: 'Phone', type: 'tel' },
      { name: 'whatsapp', label: 'WhatsApp', type: 'tel' },
      { name: 'email', label: 'Email', type: 'email' },
      { name: 'address', label: 'Address', type: 'textarea', rows: 2 },
      { name: 'opening_hours', label: 'Opening hours', type: 'text' },
      { name: 'skills', label: 'Skills, separated by commas', type: 'text' },
    ],
  });
  if (!values) return;

  try {
    const { data } = await api.post('/business/profiles', values);
    state.profile = data.profile;
    toast('The business profile was created.');
    await loadIndex();
  } catch (error) {
    toast(describeError(error), { tone: 'error' });
  }
}

async function editProfile() {
  const profile = state.profile || {};
  const values = await openFormSheet({
    title: 'Edit the business profile',
    fields: [
      { name: 'name', label: 'Business name', type: 'text', value: profile.name },
      { name: 'tagline', label: 'One line about it', type: 'text', value: profile.tagline },
      { name: 'category', label: 'Category', type: 'text', value: profile.category },
      { name: 'phone', label: 'Phone', type: 'tel', value: profile.phone },
      { name: 'whatsapp', label: 'WhatsApp', type: 'tel', value: profile.whatsapp },
      { name: 'email', label: 'Email', type: 'email', value: profile.email },
      { name: 'address', label: 'Address', type: 'textarea', rows: 2, value: profile.address },
      { name: 'city', label: 'City', type: 'text', value: profile.city },
      { name: 'opening_hours', label: 'Opening hours', type: 'text', value: profile.opening_hours },
      { name: 'skills', label: 'Skills', type: 'text', value: (profile.skills || []).join(', ') },
      { name: 'tax_id', label: 'Tax id', type: 'text', value: profile.tax_id },
      { name: 'registration_number', label: 'Registration number', type: 'text', value: profile.registration_number },
    ],
  });
  if (!values) return;

  try {
    await api.patch('/business/profiles/' + profile.id, values);
    toast('Saved.');
    await loadIndex();
  } catch (error) {
    toast(describeError(error), { tone: 'error' });
  }
}

async function addProduct(existing) {
  const values = await openFormSheet({
    title: existing ? 'Edit the item' : 'Add an item',
    fields: [
      { name: 'name', label: 'Name', type: 'text', value: existing ? existing.name : '' },
      { name: 'description', label: 'Description', type: 'textarea', rows: 2, value: existing ? existing.description : '' },
      { name: 'price_units', label: 'Price in kobo', type: 'number', value: existing ? existing.price_units : 0 },
      { name: 'sku', label: 'Code', type: 'text', value: existing ? existing.sku : '' },
      { name: 'stock', label: 'Stock', type: 'number', value: existing && existing.stock !== null ? existing.stock : '' },
    ],
  });
  if (!values) return;

  try {
    if (existing) {
      await api.patch('/business/profiles/' + state.profile.id + '/catalogue/' + existing.id, values);
    } else {
      await api.post('/business/profiles/' + state.profile.id + '/catalogue', values);
    }
    await loadProfile();
  } catch (error) {
    toast(describeError(error), { tone: 'error' });
  }
}

async function addPortfolioItem(existing) {
  const values = await openFormSheet({
    title: existing ? 'Edit the work' : 'Add a piece of work',
    fields: [
      { name: 'title', label: 'Title', type: 'text', value: existing ? existing.title : '' },
      { name: 'description', label: 'What did you do?', type: 'textarea', rows: 3, value: existing ? existing.description : '' },
      { name: 'client_name', label: 'Client', type: 'text', value: existing ? existing.client_name : '' },
      { name: 'completed_at', label: 'Finished on', type: 'date', value: existing ? existing.completed_at : '' },
    ],
  });
  if (!values) return;

  try {
    if (existing) {
      await api.patch('/business/profiles/' + state.profile.id + '/portfolio/' + existing.id, values);
    } else {
      await api.post('/business/profiles/' + state.profile.id + '/portfolio', values);
    }
    await loadProfile();
  } catch (error) {
    toast(describeError(error), { tone: 'error' });
  }
}

async function addCustomer(existing) {
  const values = await openFormSheet({
    title: existing ? 'Edit the customer' : 'Add a customer',
    fields: [
      { name: 'name', label: 'Name', type: 'text', value: existing ? existing.name : '' },
      { name: 'phone', label: 'Phone', type: 'tel', value: existing ? existing.phone : '' },
      { name: 'email', label: 'Email', type: 'email', value: existing ? existing.email : '' },
      { name: 'address', label: 'Address', type: 'textarea', rows: 2, value: existing ? existing.address : '' },
      { name: 'tax_id', label: 'Tax id', type: 'text', value: existing ? existing.tax_id : '' },
    ],
  });
  if (!values) return;

  try {
    if (existing) {
      await api.patch('/business/profiles/' + state.profile.id + '/customers/' + existing.id, values);
    } else {
      await api.post('/business/profiles/' + state.profile.id + '/customers', values);
    }
    await loadProfile();
  } catch (error) {
    toast(describeError(error), { tone: 'error' });
  }
}

async function addStaff(existing) {
  const values = await openFormSheet({
    title: existing ? 'Edit the staff member' : 'Add a staff member',
    fields: [
      { name: 'name', label: 'Name', type: 'text', value: existing ? existing.name : '' },
      { name: 'role', label: 'Role', type: 'text', value: existing ? existing.role : '' },
      { name: 'phone', label: 'Phone', type: 'tel', value: existing ? existing.phone : '' },
      { name: 'email', label: 'Email', type: 'email', value: existing ? existing.email : '' },
    ],
  });
  if (!values) return;

  try {
    if (existing) {
      await api.patch('/business/profiles/' + state.profile.id + '/staff/' + existing.id, values);
    } else {
      await api.post('/business/profiles/' + state.profile.id + '/staff', values);
    }
    await loadProfile();
  } catch (error) {
    toast(describeError(error), { tone: 'error' });
  }
}

async function addProject(existing) {
  const values = await openFormSheet({
    title: existing ? 'Edit the project' : 'Add a project',
    fields: [
      { name: 'title', label: 'Title', type: 'text', value: existing ? existing.title : '' },
      { name: 'description', label: 'What is the work?', type: 'textarea', rows: 3, value: existing ? existing.description : '' },
      { name: 'status', label: 'Status', type: 'select', value: existing ? existing.status : 'planning', options: [
        { value: 'planning', label: 'Planning' },
        { value: 'active', label: 'Active' },
        { value: 'on_hold', label: 'On hold' },
        { value: 'completed', label: 'Completed' },
      ] },
      { name: 'due_date', label: 'Due on', type: 'date', value: existing ? existing.due_date : '' },
    ],
  });
  if (!values) return;

  try {
    if (existing) {
      await api.patch('/business/profiles/' + state.profile.id + '/projects/' + existing.id, values);
    } else {
      await api.post('/business/profiles/' + state.profile.id + '/projects', values);
    }
    await loadProfile();
  } catch (error) {
    toast(describeError(error), { tone: 'error' });
  }
}

async function openProject(project) {
  const sheet = await openFormSheet({
    title: project.title,
    intro: 'The tasks of this project.',
    fields: [
      { name: 'note', label: 'Add a task', type: 'text' },
    ],
  });
  if (!sheet || !sheet.note) return;

  try {
    await api.post('/business/projects/' + project.id + '/tasks', { title: sheet.note });
    toast('The task was added.');
    await loadProfile();
  } catch (error) {
    toast(describeError(error), { tone: 'error' });
  }
}

async function addAppointment() {
  const values = await openFormSheet({
    title: 'Book an appointment',
    fields: [
      { name: 'title', label: 'What is it?', type: 'text' },
      { name: 'starts_at', label: 'Starts at', type: 'datetime-local' },
      { name: 'ends_at', label: 'Ends at', type: 'datetime-local' },
      { name: 'notes', label: 'Notes', type: 'textarea', rows: 2 },
    ],
  });
  if (!values) return;

  try {
    await api.post('/business/profiles/' + state.profile.id + '/schedule', values);
    await loadProfile();
  } catch (error) {
    toast(describeError(error), { tone: 'error' });
  }
}

/**
 * The document form.
 *
 * A document is a list of lines, so it gets its own sheet rather than the
 * simple form helper.
 */
async function addDocument() {
  const sheet = await openFormSheet({
    title: 'New document',
    fields: [
      { name: 'kind', label: 'Kind', type: 'select', value: 'invoice', options: [
        { value: 'invoice', label: 'Invoice' },
        { value: 'receipt', label: 'Receipt' },
        { value: 'quote', label: 'Quote' },
      ] },
      { name: 'customer_id', label: 'Customer (the id, leave empty for a walk-in)', type: 'text' },
      { name: 'issue_date', label: 'Date', type: 'date', value: new Date().toISOString().slice(0, 10) },
      { name: 'due_date', label: 'Due on', type: 'date' },
      { name: 'is_taxable', label: 'Charge tax (1 for yes)', type: 'number', value: 0 },
      { name: 'tax_percent', label: 'Tax rate', type: 'number', step: '0.1', value: 7.5 },
      { name: 'description', label: 'First line', type: 'text' },
      { name: 'quantity', label: 'Quantity', type: 'number', value: 1 },
      { name: 'unit_price_units', label: 'Unit price in kobo', type: 'number', value: 0 },
      { name: 'discount_units', label: 'Discount in kobo', type: 'number', value: 0 },
      { name: 'notes', label: 'Notes', type: 'textarea', rows: 2 },
    ],
  });
  if (!sheet) return;

  const items = [];
  if (sheet.description) {
    items.push({
      description: sheet.description,
      quantity: Number(sheet.quantity || 1),
      unit_price_units: Number(sheet.unit_price_units || 0),
    });
  }
  if (!items.length) {
    toast('A document needs at least one line.', { tone: 'error' });
    return;
  }

  const body = {
    kind: sheet.kind,
    issue_date: sheet.issue_date,
    due_date: sheet.due_date || null,
    is_taxable: Number(sheet.is_taxable || 0),
    tax_percent: Number(sheet.tax_percent || 0),
    discount_units: Number(sheet.discount_units || 0),
    notes: sheet.notes,
    items,
  };
  if (sheet.customer_id) body.customer_id = Number(sheet.customer_id);

  try {
    const { data } = await api.post('/business/profiles/' + state.profile.id + '/documents', body);
    toast('The document ' + data.document.number + ' was created.');
    await loadProfile();
  } catch (error) {
    toast(describeError(error), { tone: 'error' });
  }
}

/* ------------------------------------------------------------------ */
/* the view                                                           */
/* ------------------------------------------------------------------ */

export function render(ctx) {
  root = el('div', { className: 'view__inner stack' });
  body = el('div', { className: 'stack' });
  root.appendChild(body);

  ctx.setHeader({ title: 'Business', subtitle: 'Your shop-front and your records' });

  loadIndex();

  return root;
}

export function cleanup() {
  root = null;
  body = null;
  state.profile = null;
  state.detail = null;
}
