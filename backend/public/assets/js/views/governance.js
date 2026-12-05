/**
 * Community governance: the elections that concern the caller, the
 * nominations, the ballot and the result.
 *
 * The screen never pretends that an election here is a government
 * election: it is an internal community process and it says so.
 */

import { api, ApiError } from '../api.js';
import { featuresResolved, hasFeature } from '../store.js';
import {
  el,
  emptyState,
  errorState,
  formatRelative,
  icon,
  openFormSheet,
  pendingState,
  toast,
} from '../ui.js';

const state = {
  elections: [],
  election: null,
  result: null,
  receipts: [],
  loading: false,
  error: null,
};

let root = null;
let body = null;

function describeError(error) {
  if (error instanceof ApiError) {
    if (error.featureDisabled) return 'Community governance is switched off right now.';
    return error.message;
  }
  return 'Something went wrong.';
}

async function load() {
  state.loading = true;
  state.error = null;
  paint();

  try {
    const { data } = await api.get('/governance/elections');
    state.elections = data.items || [];
    if (state.elections.length && !state.election) {
      // The list does not carry the positions and the candidates, so the
      // first election is opened properly.
      await openElection(state.elections[0]);
    }
  } catch (error) {
    state.error = error;
  }

  state.loading = false;
  paint();
}

async function openElection(election) {
  state.election = election;
  state.result = null;
  state.receipts = [];
  paint();

  try {
    const { data } = await api.get('/governance/elections/' + election.id);
    state.election = data.election;
  } catch (error) {
    state.error = error;
  }
  await loadResult();
  paint();
}

async function loadResult() {
  if (!state.election) return;
  try {
    const { data } = await api.get('/governance/elections/' + state.election.id + '/results');
    state.result = data.result;
  } catch (error) {
    state.result = null;
  }
}

/* ------------------------------------------------------------------ */
/* painting                                                           */
/* ------------------------------------------------------------------ */

function paint() {
  if (!root || !body) return;
  body.replaceChildren();

  if (featuresResolved() && !hasFeature('governance.enabled')) {
    body.appendChild(emptyState({
      icon: 'vote',
      title: 'Community governance is switched off',
      text: 'An administrator switches it on when the community is ready for it.',
    }));
    return;
  }

  if (state.error) {
    if (state.error.featureDisabled) {
      body.appendChild(emptyState({
        icon: 'vote',
        title: 'Community governance is switched off',
        text: 'An administrator switches it on when the community is ready for it.',
      }));
      return;
    }
    body.appendChild(errorState(state.error, () => { state.error = null; load(); }));
    return;
  }
  if (state.loading) {
    body.appendChild(pendingState({ title: 'Loading the elections' }));
    return;
  }
  if (featuresResolved() && !hasFeature('governance.enabled')) {
    body.appendChild(emptyState({
      icon: 'vote',
      title: 'Community governance is switched off',
      text: 'An administrator switches it on when the community is ready for it.',
    }));
    return;
  }

  body.appendChild(el('div', { className: 'notice notice--warn tiny', text: 'These are community elections run inside JiSo. They are not government elections and they have no legal status.' }));

  if (!state.elections.length) {
    body.appendChild(emptyState({
      icon: 'vote',
      title: 'No election is running',
      text: 'When an administrator schedules an election for your area it appears here.',
    }));
    return;
  }

  body.appendChild(electionList());
  if (state.election) {
    body.appendChild(electionCard());
  }
}

function electionList() {
  const card = el('div', { className: 'card stack' });
  card.appendChild(el('div', { className: 'strong', text: 'Elections' }));

  const list = el('div', { className: 'list' });
  state.elections.forEach((election) => {
    const row = el('button', {
      className: 'list__item list__item--button',
      attrs: { type: 'button' },
      onClick: () => openElection(election),
    });
    const active = state.election && state.election.id === election.id;
    row.appendChild(el('div', { className: 'grow' }, [
      el('div', { className: 'small strong', text: election.title }),
      el('div', { className: 'tiny muted', text: (election.scope_name || election.scope_type) + ' - ' + stageLabel(election.status) }),
    ]));
    if (!election.eligibility || !election.eligibility.allowed) {
      row.appendChild(el('span', { className: 'badge badge--warning', text: 'Not your area' }));
    }
    if (active) {
      row.style.background = 'var(--surface-2)';
    }
    list.appendChild(row);
  });
  card.appendChild(list);

  return card;
}

function stageLabel(status) {
  const map = {
    draft: 'Not started',
    nomination_open: 'Nominations are open',
    voting_open: 'The ballot is open',
    closed: 'The ballot is closed',
    published: 'The result is out',
  };
  return map[status] || status;
}

function electionCard() {
  const election = state.election;
  const card = el('div', { className: 'card stack' });

  card.appendChild(el('div', { className: 'row' }, [
    el('div', { className: 'grow' }, [
      el('div', { className: 'strong', text: election.title }),
      el('div', { className: 'tiny muted', text: stageLabel(election.status) }),
    ]),
    el('span', {
      className: 'badge badge--' + (election.ballot_secrecy === 'secret' ? 'accent' : 'warning'),
      text: election.ballot_secrecy === 'secret' ? 'Secret ballot' : 'Transparent ballot',
    }),
  ]));

  if (election.description) {
    card.appendChild(el('p', { className: 'small', text: election.description }));
  }

  const schedule = el('div', { className: 'gov-schedule' });
  [
    ['Nominations', election.nomination_opens_at, election.nomination_closes_at],
    ['Voting', election.voting_opens_at, election.voting_closes_at],
  ].forEach(([label, from, to]) => {
    schedule.appendChild(el('div', { className: 'gov-schedule__item' }, [
      el('span', { className: 'tiny muted', text: label }),
      el('span', { className: 'small', text: from ? formatRelative(from) + (to ? ' - ' + formatRelative(to) : '') : 'Not set' }),
    ]));
  });
  card.appendChild(schedule);

  if (election.eligibility && !election.eligibility.allowed) {
    card.appendChild(el('div', { className: 'notice notice--warn tiny', text: election.eligibility.reason }));
  }

  (election.positions || []).forEach((position) => {
    card.appendChild(positionBlock(position, election));
  });

  if (state.result) {
    card.appendChild(resultBlock(state.result));
  }

  return card;
}

function positionBlock(position, election) {
  const block = el('div', { className: 'gov-position' });
  block.appendChild(el('div', { className: 'row' }, [
    el('div', { className: 'grow' }, [
      el('div', { className: 'small strong', text: position.title }),
      el('div', { className: 'tiny muted', text: position.seats + (position.seats === 1 ? ' seat' : ' seats') }),
    ]),
  ]));

  const list = el('div', { className: 'list' });
  const nominees = (position.candidates || []).filter((c) => c.status !== 'withdrawn');
  if (!nominees.length) {
    list.appendChild(el('div', { className: 'list__item' }, [el('span', { className: 'muted small', text: 'No candidates yet.' })]));
  }

  nominees.forEach((candidate) => {
    const row = el('div', { className: 'list__item' });
    row.appendChild(el('div', { className: 'grow' }, [
      el('div', { className: 'small strong', text: candidate.name }),
      el('div', { className: 'tiny muted', text: candidate.slogan || '' }),
    ]));
    if (candidate.status === 'elected') {
      row.appendChild(el('span', { className: 'badge badge--success', text: 'Elected' }));
    }
    if (candidate.status === 'disqualified') {
      row.appendChild(el('span', { className: 'badge badge--danger', text: 'Disqualified' }));
    }
    if (election.status === 'voting_open' && candidate.status === 'nominee') {
      row.appendChild(el('button', {
        className: 'btn btn--primary btn--sm',
        attrs: { type: 'button' },
        onClick: () => castVote(election, position, candidate),
      }, [el('span', { text: 'Vote' })]));
    }
    list.appendChild(row);
  });
  block.appendChild(list);

  if (election.status === 'nomination_open' && election.eligibility && election.eligibility.allowed) {
    block.appendChild(el('button', {
      className: 'btn btn--ghost',
      attrs: { type: 'button' },
      onClick: () => nominate(election, position),
    }, [icon('plus', { size: 16 }), el('span', { text: 'Stand for this position' })]));
  }

  return block;
}

function resultBlock(result) {
  const block = el('div', { className: 'gov-result' });

  if (result.sealed) {
    block.appendChild(el('div', { className: 'notice tiny', text: result.message || 'The result stays sealed until the ballot closes.' }));
    return block;
  }

  block.appendChild(el('div', { className: 'notice notice--warn tiny', text: result.ballot_note || '' }));

  (result.positions || []).forEach((position) => {
    const group = el('div', { className: 'gov-result__group' });
    group.appendChild(el('div', { className: 'small strong', text: position.title }));

    const total = (position.candidates || []).reduce((sum, c) => sum + c.votes, 0) || 1;
    (position.candidates || []).forEach((candidate) => {
      const row = el('div', { className: 'gov-candidate' });
      row.appendChild(el('div', { className: 'row' }, [
        el('span', { className: 'small grow', text: candidate.name + (candidate.is_winner ? '  (winner)' : '') }),
        el('span', { className: 'small', text: candidate.votes + ' - ' + candidate.share_percent + '%' }),
      ]));
      const bar = el('div', { className: 'gov-bar' });
      const fill = el('div', { className: 'gov-bar__fill' });
      fill.style.width = Math.round((candidate.votes / total) * 100) + '%';
      bar.appendChild(fill);
      row.appendChild(bar);
      group.appendChild(row);
    });
    block.appendChild(group);
  });

  const turnout = el('div', { className: 'gov-turnout' });
  turnout.appendChild(el('span', { className: 'small', text: 'Turnout: ' + result.votes_cast + ' of ' + result.eligible + ' (' + result.turnout_percent + '%)' }));
  if (result.quorum_met === false) {
    turnout.appendChild(el('span', { className: 'badge badge--warning', text: 'Below the quorum of ' + result.quorum_percent + '%' }));
  }
  block.appendChild(turnout);

  return block;
}

/* ------------------------------------------------------------------ */
/* actions                                                            */
/* ------------------------------------------------------------------ */

async function nominate(election, position) {
  const values = await openFormSheet({
    title: 'Stand for ' + position.title,
    intro: 'There are no parties here. You are standing as yourself.',
    fields: [
      { name: 'slogan', label: 'Your slogan', type: 'text' },
      { name: 'manifesto', label: 'What you will do', type: 'textarea', rows: 5 },
    ],
  });
  if (!values) return;

  try {
    await api.post('/governance/elections/' + election.id + '/nominations', {
      position_id: position.id,
      slogan: values.slogan,
      manifesto: values.manifesto,
    });
    toast('Your candidacy was accepted.');
    await openElection(state.election);
  } catch (error) {
    toast(describeError(error), { tone: 'error' });
  }
}

async function castVote(election, position, candidate) {
  try {
    const { data } = await api.post('/governance/elections/' + election.id + '/vote', {
      position_id: position.id,
      candidate_id: candidate.id,
    });
    const vote = data.vote || {};
    toast(vote.already_voted ? 'You had already voted. Your receipt is ' + vote.receipt_code : 'Your vote was recorded. Receipt ' + vote.receipt_code);
    state.receipts.push(vote);
    await openElection(state.election);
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

  ctx.setHeader({ title: 'Governance', subtitle: 'Elections for the leaders of your area' });

  load();

  return root;
}

export function cleanup() {
  root = null;
  body = null;
  state.election = null;
  state.result = null;
  state.receipts = [];
}
