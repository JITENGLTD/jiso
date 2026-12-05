/**
 * The advertising module: buy a placement with coins and read how it did.
 */

import { api, ApiError } from '../api.js';
import { featuresResolved, hasFeature } from '../store.js';
import {
  coinAmount,
  el,
  emptyState,
  errorState,
  icon,
  iconButton,
  openFormSheet,
  pendingState,
  toast,
} from '../ui.js';

const state = {
  placements: [],
  campaigns: [],
  loading: false,
  error: null,
};

let root = null;
let body = null;

function describeError(error) {
  if (error instanceof ApiError) {
    if (error.featureDisabled) return 'Advertising is switched off right now.';
    return error.message;
  }
  return 'Something went wrong.';
}

async function load() {
  state.loading = true;
  state.error = null;
  paint();

  try {
    const [placements, campaigns] = await Promise.all([
      api.get('/ads/placements'),
      api.get('/ads/campaigns'),
    ]);
    state.placements = placements.data.items || [];
    state.campaigns = campaigns.data.items || [];
  } catch (error) {
    state.error = error;
  }

  state.loading = false;
  paint();
}

/* ------------------------------------------------------------------ */
/* painting                                                           */
/* ------------------------------------------------------------------ */

function paint() {
  if (!root || !body) return;
  body.replaceChildren();

  if (featuresResolved() && (!hasFeature('ads.enabled') || !hasFeature('ads.self_serve'))) {
    body.appendChild(emptyState({
      icon: 'megaphone',
      title: 'Buying ads is switched off',
      text: 'An administrator has to switch on the advertising before a verified account can buy a placement.',
    }));
    return;
  }

  if (state.error) {
    if (state.error.featureDisabled) {
      body.appendChild(emptyState({
        icon: 'megaphone',
        title: 'Buying ads is switched off',
        text: 'An administrator has to switch on the advertising before a verified account can buy a placement.',
      }));
      return;
    }
    body.appendChild(errorState(state.error, () => { state.error = null; load(); }));
    return;
  }
  if (state.loading) {
    body.appendChild(pendingState({ title: 'Loading the advertising' }));
    return;
  }

  if (featuresResolved() && !hasFeature('ads.self_serve')) {
    body.appendChild(emptyState({
      icon: 'megaphone',
      title: 'Buying ads is switched off',
      text: 'An administrator has to switch on the self-service advertising before a verified account can buy a placement.',
    }));
    return;
  }

  if (!state.placements.length) {
    body.appendChild(emptyState({
      icon: 'megaphone',
      title: 'No placements on sale',
      text: 'When an administrator puts a placement on sale it appears here with its price.',
    }));
    return;
  }

  body.appendChild(placementsCard());
  body.appendChild(campaignsCard());
}

function placementsCard() {
  const card = el('div', { className: 'card stack' });
  card.appendChild(el('div', { className: 'strong', text: 'Buy a placement' }));
  card.appendChild(el('p', { className: 'muted small', text: 'The money comes out of your wallet. The budget is held until the ad has been shown.' }));

  const list = el('div', { className: 'list' });
  state.placements.forEach((placement) => {
    const row = el('div', { className: 'list__item' });
    row.appendChild(el('div', { className: 'grow' }, [
      el('div', { className: 'small strong', text: placement.name }),
      el('div', { className: 'tiny muted', text: placement.description || placement.surface }),
    ]));

    const price = el('div', { className: 'ads-price' });
    if (placement.allow_cpm && placement.cpm_units > 0) {
      price.appendChild(el('span', { className: 'tiny', text: coinAmount(placement.cpm_units, 'Coin').text + ' per 1000 impressions' }));
    }
    if (placement.allow_cpp && placement.cpp_units > 0) {
      price.appendChild(el('span', { className: 'tiny', text: coinAmount(placement.cpp_units, 'Coin').text + ' per person reached' }));
    }
    row.appendChild(price);

    row.appendChild(el('button', {
      className: 'btn btn--primary btn--sm',
      attrs: { type: 'button' },
      onClick: () => buy(placement),
    }, [el('span', { text: 'Buy' })]));
    list.appendChild(row);
  });
  card.appendChild(list);

  return card;
}

function campaignsCard() {
  const card = el('div', { className: 'card stack' });
  card.appendChild(el('div', { className: 'strong', text: 'Your campaigns' }));

  if (!state.campaigns.length) {
    card.appendChild(el('p', { className: 'muted small', text: 'You have not bought any advertising yet.' }));
    return card;
  }

  const list = el('div', { className: 'list' });
  state.campaigns.forEach((campaign) => {
    const row = el('div', { className: 'ads-campaign' });

    const head = el('div', { className: 'row' });
    head.appendChild(el('div', { className: 'grow' }, [
      el('div', { className: 'small strong', text: campaign.title }),
      el('div', { className: 'tiny muted', text: (campaign.placement_name || '') + ' - ' + campaign.status.replace('_', ' ') }),
    ]));
    if (campaign.status === 'live') {
      head.appendChild(iconButton('stop', 'Pause ' + campaign.title, () => act(campaign, 'pause')));
    } else if (campaign.status === 'paused') {
      head.appendChild(iconButton('play', 'Resume ' + campaign.title, () => act(campaign, 'resume')));
    }
    if (['live', 'paused', 'approved'].includes(campaign.status)) {
      head.appendChild(iconButton('trash', 'End ' + campaign.title, () => act(campaign, 'end')));
    }
    row.appendChild(head);

    const stats = el('div', { className: 'ads-stats' });
    [
      ['Impressions', campaign.impressions || 0],
      ['People reached', campaign.reach || 0],
      ['Clicks', campaign.clicks || 0],
      ['Spent', coinAmount(campaign.spent_units || 0, 'Coin').text],
    ].forEach(([label, value]) => {
      stats.appendChild(el('div', { className: 'ads-stat' }, [
        el('span', { className: 'ads-stat__value', text: String(value) }),
        el('span', { className: 'tiny muted', text: label }),
      ]));
    });
    row.appendChild(stats);

    if (campaign.status === 'pending_review') {
      row.appendChild(el('div', { className: 'notice notice--warn tiny', text: 'Waiting for an administrator to approve it.' }));
    }
    if (campaign.review_note) {
      row.appendChild(el('div', { className: 'notice tiny', text: campaign.review_note }));
    }

    list.appendChild(row);
  });
  card.appendChild(list);

  card.appendChild(el('p', { className: 'tiny muted', text: 'A viewable impression is an approximation: the ad must have been at least half in view for a second.' }));

  return card;
}

/* ------------------------------------------------------------------ */
/* actions                                                            */
/* ------------------------------------------------------------------ */

async function buy(placement) {
  const models = [];
  if (placement.allow_cpm && placement.cpm_units > 0) {
    models.push({ value: 'cpm', label: 'Pay for every thousand impressions (' + coinAmount(placement.cpm_units, 'Coin').text + ')' });
  }
  if (placement.allow_cpp && placement.cpp_units > 0) {
    models.push({ value: 'cpp', label: 'Pay for every person who sees it (' + coinAmount(placement.cpp_units, 'Coin').text + ')' });
  }
  if (!models.length) {
    toast('That placement has no price yet.', { tone: 'error' });
    return;
  }

  const values = await openFormSheet({
    title: 'Buy ' + placement.name,
    intro: 'Your budget is held when the administrator approves the campaign. What is not used comes back to you.',
    fields: [
      { name: 'title', label: 'Title of the ad', type: 'text' },
      { name: 'body', label: 'The text of the ad', type: 'textarea', rows: 3 },
      { name: 'target_url', label: 'Link to open', type: 'url' },
      { name: 'pricing_model', label: 'How you are charged', type: 'select', value: models[0].value, options: models },
      { name: 'budget_units', label: 'Budget in coin units', type: 'number', value: 1000 },
      { name: 'starts_at', label: 'Start on', type: 'date' },
      { name: 'ends_at', label: 'End on', type: 'date' },
    ],
  });
  if (!values) return;

  try {
    await api.post('/ads/campaigns', {
      placement_id: placement.id,
      title: values.title,
      body: values.body,
      target_url: values.target_url,
      pricing_model: values.pricing_model,
      budget_units: Number(values.budget_units || 0),
      starts_at: values.starts_at ? values.starts_at + ' 00:00:00' : null,
      ends_at: values.ends_at ? values.ends_at + ' 23:59:59' : null,
    });
    toast('The campaign was submitted.');
    await load();
  } catch (error) {
    toast(describeError(error), { tone: 'error' });
  }
}

async function act(campaign, action) {
  try {
    await api.post('/ads/campaigns/' + campaign.id + '/action', { action });
    toast(action === 'end' ? 'The campaign was ended.' : 'The campaign was ' + action + 'd.');
    await load();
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

  ctx.setHeader({ title: 'Advertise', subtitle: 'Buy a placement and read its performance' });

  load();

  return root;
}

export function cleanup() {
  root = null;
  body = null;
  state.campaigns = [];
  state.placements = [];
}
