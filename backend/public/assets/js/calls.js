/**
 * The call watcher.
 *
 * The app listens for incoming calls while it is open: it polls the server
 * for the calls that are ringing, shows who is calling and offers the two
 * answers - take the call or refuse it.
 *
 * The watcher stops by itself when the app is hidden and starts again when it
 * comes back, so a phone that is asleep does not burn the battery.
 */

import { api, ApiError } from './api.js';
import { avatar, clear, el, icon } from './ui.js';

/** How often the server is asked for a ringing call. */
const POLL_MS = 4000;

/** The call that is ringing right now (null when there is none). */
let ringing = null;

/** The timer of the poll. */
let timer = null;

/** The overlay that shows the incoming call. */
let overlay = null;

/** The sound of the ring (an AudioContext, stopped on close). */
let audio = null;
let ringTimer = null;

/** The call the watcher already showed, so it is not shown twice. */
let shownCallId = 0;

/* ------------------------------------------------------------------ */
/* The ring                                                            */
/* ------------------------------------------------------------------ */

/**
 * A short two-tone ring, made with the Web Audio API so the app needs no
 * sound file. Browsers that refuse to play it are simply quiet.
 */
function startRing() {
  stopRing();
  try {
    const Ctx = window.AudioContext || window.webkitAudioContext;
    if (!Ctx) return;
    audio = new Ctx();
    if (audio.state === 'suspended' && audio.resume) audio.resume();
  } catch (_) {
    audio = null;
    return;
  }

  const beep = () => {
    if (!audio) return;
    try {
      const now = audio.currentTime;
      const oscillator = audio.createOscillator();
      const gain = audio.createGain();
      oscillator.type = 'sine';
      oscillator.frequency.setValueAtTime(660, now);
      oscillator.frequency.setValueAtTime(880, now + 0.18);
      gain.gain.setValueAtTime(0.0001, now);
      gain.gain.exponentialRampToValueAtTime(0.25, now + 0.04);
      gain.gain.exponentialRampToValueAtTime(0.0001, now + 0.55);
      oscillator.connect(gain).connect(audio.destination);
      oscillator.start(now);
      oscillator.stop(now + 0.6);
    } catch (_) { /* the browser refused to play */ }
  };

  beep();
  ringTimer = setInterval(beep, 2200);
}

/** Stop the ring. */
function stopRing() {
  if (ringTimer) {
    clearInterval(ringTimer);
    ringTimer = null;
  }
  if (audio) {
    try { audio.close(); } catch (_) { /* already closed */ }
    audio = null;
  }
}

/* ------------------------------------------------------------------ */
/* The incoming call overlay                                           */
/* ------------------------------------------------------------------ */

function closeOverlay() {
  stopRing();
  if (overlay && overlay.isConnected) overlay.remove();
  overlay = null;
  ringing = null;
}

/**
 * Show the incoming call.
 *
 * @param {object} call
 */
function showOverlay(call) {
  closeOverlay();
  ringing = call;
  shownCallId = Number(call.id) || 0;

  const peer = call.peer || {};
  const isVideo = String(call.type || 'voice') === 'video';

  overlay = el('div', { className: 'callring', attrs: { role: 'dialog', 'aria-modal': 'true' } });
  overlay.appendChild(el('div', { className: 'callring__inner' }, [
    el('div', { className: 'callring__pulse' }, avatar({
      name: peer.name || peer.username || '?',
      avatar_url: peer.avatar_url,
    }, { size: 'xl' })),
    el('h2', { className: 'callring__name', text: peer.name || peer.username || 'Unknown caller' }),
    el('div', { className: 'callring__kind' }, [
      icon(isVideo ? 'video' : 'phone', { size: 18 }),
      el('span', { text: isVideo ? 'Incoming video call' : 'Incoming voice call' }),
    ]),
    el('div', { className: 'callring__actions' }, [
      el('button', {
        className: 'callring__button callring__button--decline',
        attrs: { type: 'button', 'aria-label': 'Refuse the call' },
        onClick: () => refuse(call),
      }, icon('phone', { size: 22 })),
      el('button', {
        className: 'callring__button callring__button--accept',
        attrs: { type: 'button', 'aria-label': 'Take the call' },
        onClick: () => accept(call),
      }, icon('phone', { size: 22 })),
    ]),
  ]));

  document.body.appendChild(overlay);
  startRing();
}

/**
 * Take the call: the server joins the room and the call screen takes over.
 *
 * @param {object} call
 */
async function accept(call) {
  closeOverlay();
  try {
    const { data } = await api.post('/calls/' + Number(call.id) + '/accept', {});
    const code = (data && (data.room_code || (data.call && data.call.room_code))) || call.room_code;
    if (!code) return;
    window.location.href = '/call/' + encodeURIComponent(code) + '?role=callee';
  } catch (error) {
    if (error instanceof ApiError && error.status === 404) return;
    // eslint-disable-next-line no-console
    console.warn('[calls] the call could not be taken', error);
  }
}

/**
 * Refuse the call.
 *
 * @param {object} call
 */
async function refuse(call) {
  closeOverlay();
  try {
    await api.post('/calls/' + Number(call.id) + '/decline', {});
  } catch (_) {
    // The call may have ended already; nothing to do.
  }
}

/* ------------------------------------------------------------------ */
/* The watcher                                                         */
/* ------------------------------------------------------------------ */

/**
 * Ask the server whether a call is ringing.
 */
async function poll() {
  if (document.hidden) return;
  try {
    const { data } = await api.get('/calls/incoming');
    const calls = (data && data.calls) || [];
    const call = calls[0] || null;
    if (!call) {
      shownCallId = 0;
      return;
    }
    if (Number(call.id) === shownCallId) return;
    showOverlay(call);
  } catch (error) {
    // A server that does not know the endpoint simply has no calls.
    if (!(error instanceof ApiError && error.notAvailable)) {
      // eslint-disable-next-line no-console
      console.warn('[calls] the incoming call check failed', error);
    }
  }
}

/** Start watching for incoming calls. */
export function startCallWatcher() {
  if (timer) return;
  poll();
  timer = setInterval(poll, POLL_MS);
}

/** Stop watching for incoming calls. */
export function stopCallWatcher() {
  if (timer) {
    clearInterval(timer);
    timer = null;
  }
  closeOverlay();
}

/** True while a call is ringing. */
export function callIsRinging() {
  return ringing !== null;
}

/** The ringing call (null when there is none). */
export function ringingCall() {
  return ringing;
}
