/**
 * First-run tour and the blocking Terms acceptance screen.
 */

import { api, ApiError } from '../api.js';
import { getSetting, setSetting, updateSession } from '../store.js';
import { el, icon, mount, toast } from '../ui.js';

const TOUR_STEPS = [
  {
    icon: 'chat',
    title: 'Welcome to JiSo',
    text: 'Message the people you care about, share a status, follow the feed and join groups - all from one app.',
  },
  {
    icon: 'shieldLock',
    title: 'Your 1-on-1 chats are private',
    text: 'One-to-one messages are encrypted on this device before they are sent. The server only stores ciphertext it cannot read.',
  },
  {
    icon: 'gauge',
    title: 'You decide what is switched on',
    text: 'Every feature can be turned off for your account. The app only shows what you are allowed to use.',
  },
  {
    icon: 'phone',
    title: 'Ready when you are',
    text: 'Install the app to your home screen for offline reading of your recent chats, and pick a theme that suits you.',
  },
];

/** Welcome tour (3-4 screens). Shown once per device. */
export function renderTour(ctx) {
  const root = el('div', { className: 'tour' });
  let index = 0;

  const art = el('div', { className: 'tour__art' });
  const title = el('h1', { className: 'tour__title' });
  const text = el('p', { className: 'muted' });
  const dots = el('div', { className: 'tour__dots', attrs: { 'aria-hidden': 'true' } });
  const progress = el('div', { className: 'tour__progress' });

  const back = el('button', { className: 'btn btn--ghost', attrs: { type: 'button' }, text: 'Back' });
  const next = el('button', { className: 'btn btn--primary', attrs: { type: 'button' }, text: 'Next' });
  const skip = el('button', { className: 'btn btn--quiet', attrs: { type: 'button' }, text: 'Skip the tour' });

  root.appendChild(art);
  root.appendChild(title);
  root.appendChild(text);
  root.appendChild(dots);
  root.appendChild(progress);

  const actions = el('div', { className: 'tour__actions' }, [back, next]);
  root.appendChild(actions);
  root.appendChild(skip);

  function paint() {
    const step = TOUR_STEPS[index];
    mount(art, icon(step.icon, { size: 46 }));
    art.setAttribute('data-step', String(index + 1));
    title.textContent = step.title;
    text.textContent = step.text;

    mount(dots, TOUR_STEPS.map((_, position) => el('span', {
      className: 'tour__dot' + (position === index ? ' is-active' : ''),
      attrs: { 'aria-hidden': 'true' },
    })));

    const percent = Math.round(((index + 1) / TOUR_STEPS.length) * 100);
    progress.setAttribute('role', 'progressbar');
    progress.setAttribute('aria-valuemin', '1');
    progress.setAttribute('aria-valuemax', String(TOUR_STEPS.length));
    progress.setAttribute('aria-valuenow', String(index + 1));
    progress.setAttribute('aria-label', 'Step ' + (index + 1) + ' of ' + TOUR_STEPS.length);
    mount(progress, el('span', { style: { width: percent + '%' } }));

    back.disabled = index === 0;
    next.textContent = index === TOUR_STEPS.length - 1 ? 'Get started' : 'Next';
  }

  function finish() {
    setSetting('onboarded', true);
    window.dispatchEvent(new CustomEvent('jiso:onboarding-done'));
  }

  back.addEventListener('click', () => {
    if (index === 0) return;
    index -= 1;
    paint();
  });
  next.addEventListener('click', () => {
    if (index === TOUR_STEPS.length - 1) {
      finish();
      return;
    }
    index += 1;
    paint();
  });
  skip.addEventListener('click', finish);

  paint();
  ctx.setHeader({ hidden: true });
  return root;
}

/** True when the tour still has to be shown. */
export function needsTour() {
  return !getSetting('onboarded');
}

/**
 * Blocking Terms & Conditions screen.
 * The API answers with 403 TERMS_REQUIRED until the current version is
 * accepted - this screen is what the client shows in that case.
 */
export function renderTerms(ctx) {
  const root = el('div', { className: 'terms' });
  const card = el('div', { className: 'card terms__card' });

  const heading = el('h1', { className: 'terms__title', text: 'Please accept the Terms and Conditions' });
  const lead = el('p', { className: 'muted' });
  const body = el('div', { className: 'terms__body' });
  const errorBox = el('p', { className: 'field__error', attrs: { role: 'alert' } });
  const accept = el('button', { className: 'btn btn--primary btn--block', attrs: { type: 'button' }, text: 'Accept and continue' });

  card.appendChild(el('div', { className: 'auth__brand' }, [
    el('div', { className: 'sidebar__mark' }, icon('file', { size: 18 })),
    heading,
  ]));
  card.appendChild(lead);
  card.appendChild(body);
  card.appendChild(errorBox);
  card.appendChild(accept);
  root.appendChild(card);

  const version = ctx && ctx.session ? ctx.session.termsVersion : null;
  lead.textContent = version
    ? 'We updated our Terms. Version ' + version + ' has to be accepted before you can continue.'
    : 'We updated our Terms. You have to accept them before you can continue.';

  body.appendChild(el('p', { className: 'small muted', text: 'Loading the full text…' }));

  api.get('/pages/terms')
    .then(({ data }) => {
      mount(body, el('div', { className: 'prewrap small' }, [
        el('h3', { text: (data && data.title) || 'Terms and Conditions' }),
        el('p', { text: (data && (data.body || data.content)) || 'The full terms are not available offline. Please continue online to read them.' }),
      ]));
    })
    .catch((error) => {
      if (error instanceof ApiError && error.notAvailable) {
        mount(body, el('p', { className: 'small muted', text: 'The full text of the Terms is not available yet. You can still accept the current version below.' }));
        return;
      }
      mount(body, el('p', { className: 'small muted', text: 'The Terms could not be loaded. Check your connection and try again.' }));
    });

  accept.addEventListener('click', async () => {
    errorBox.textContent = '';
    accept.disabled = true;
    accept.textContent = 'Accepting…';
    try {
      const { data } = await api.post('/auth/terms/accept', version ? { version } : {});
      updateSession({ requiresTermsAcceptance: false, termsVersion: (data && data.version) || version });
      toast('Thanks - your acceptance has been recorded.', { type: 'success' });
      window.dispatchEvent(new CustomEvent('jiso:terms-accepted'));
    } catch (error) {
      errorBox.textContent = (error && error.message) || 'We could not record your acceptance. Please try again.';
      accept.disabled = false;
      accept.textContent = 'Accept and continue';
    }
  });

  ctx.setHeader({ hidden: true });
  return root;
}
