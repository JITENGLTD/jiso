/**
 * Emergency help - the SOS network.
 *
 * The screen is built around one hard rule: the person in trouble must be
 * able to raise the alarm with the least possible effort, in any state they
 * can be in.
 *
 *   - one tap raises the SOS, without a form and without a confirmation
 *     (the first five seconds can still be undone, for the accidental tap);
 *   - the voice of the person is streamed to the people who are alerted, so
 *     somebody who cannot type can still be heard;
 *   - somebody who cannot speak can type the details afterwards - the alert
 *     is already out, the details only make it better;
 *   - the people who are alerted are told in a fixed order: the emergency
 *     contacts first, then the friends, then the community coordinators, then
 *     the LGA coordinators, then the state coordinators;
 *   - asking for blood, medicine or a lift is NOT an emergency, so it has
 *     its own calm flow that insists on a detailed request.
 */

import { api, ApiError } from '../api.js';
import { hasFeature } from '../store.js';
import {
  avatar, clear, el, emptyState, formatRelative, formatTime, icon, iconButton,
  mount, openFormSheet, openSheet, pendingState, shieldButton, toast,
} from '../ui.js';

/* The order in which the people are alerted. The server owns this list -
 * the screen only shows it. */
const LADDER_HINT = [
  { label: 'Your emergency contacts', detail: 'Notified the moment you raise the SOS.' },
  { label: 'Your friends', detail: 'Asked to come to you after 30 seconds.' },
  { label: 'Community coordinators', detail: 'Alerted after 60 seconds.' },
  { label: 'LGA coordinators', detail: 'Alerted after 90 seconds.' },
  { label: 'State coordinators', detail: 'Alerted after 2 minutes.' },
];

const REQUEST_CATEGORIES = [
  { value: 'blood', label: 'Blood' },
  { value: 'medicine', label: 'Medicine' },
  { value: 'food', label: 'Food' },
  { value: 'water', label: 'Water' },
  { value: 'shelter', label: 'Shelter' },
  { value: 'transport', label: 'Transport' },
  { value: 'rescue_items', label: 'Rescue equipment' },
  { value: 'other', label: 'Something else' },
];

const URGENCIES = [
  { value: 'normal', label: 'Within today' },
  { value: 'high', label: 'Urgent - within the hour' },
  { value: 'low', label: 'Whenever possible' },
];

/* The ways an alert can go out. The server owns the list - the screen only
 * shows it and sends the choice back. */
const ALERT_MODES = [
  { value: 'audio', label: 'Call them', hint: 'Your contacts are called, one after the other.', icon: 'phone' },
  { value: 'text', label: 'Text them', hint: 'A short message. No call, nothing is said out loud.', icon: 'chat' },
  { value: 'audio_text', label: 'Call and text', hint: 'Both at once - the loudest way.', icon: 'megaphone' },
  { value: 'silent', label: 'Silent and discreet', hint: 'Nothing is said and no call is made. Only the app shows it.', icon: 'eye' },
];

/* Who may see a request. */
const REQUEST_AUDIENCES = [
  { value: 'contacts', label: 'My emergency contacts' },
  { value: 'groups', label: 'The groups I am in' },
  { value: 'community', label: 'The community around me' },
];

/* The kinds of number the local directory holds. */
const DIRECTORY_KINDS = [
  { value: 'ambulance', label: 'Ambulance' },
  { value: 'hospital', label: 'Hospital' },
  { value: 'police', label: 'Police' },
  { value: 'fire', label: 'Fire service' },
  { value: 'security', label: 'Security' },
  { value: 'community', label: 'Community' },
];

const VOLUNTEER_TYPES = [
  { key: 'security', label: 'Security' },
  { key: 'first_aid', label: 'First Aid' },
  { key: 'medical', label: 'Medical responder' },
  { key: 'fire', label: 'Firefighter' },
  { key: 'community', label: 'Community volunteer' },
];

const CATEGORIES = [
  { key: 'family', label: 'Family' },
  { key: 'friend', label: 'Friend' },
  { key: 'neighbour', label: 'Neighbour' },
  { key: 'colleague', label: 'Colleague' },
  { key: 'other', label: 'Other' },
];

/* The SOS button must be held: a tap that slips must not set off the
 * alarm for everybody. */
const HOLD_MS = 1000;

const POLL_FAST = 3000;
const POLL_SLOW = 8000;
const CHUNK_MS = 4000;
const UNDO_SECONDS = 5;

export function render(ctx) {
  const root = el('div', { className: 'view__inner stack' });

  const state = {
    event: null,
    ladder: [],
    voice: null,
    types: [],
    contacts: [],
    requests: [],
    nearby: [],
    pollTimer: null,
    clockTimer: null,
    recorder: null,
    recorderTimer: null,
    undoTimer: null,
    activeTab: 'sos',
    subTab: 'mine',
    alertMode: 'audio_text',
    selectedType: '',
    groups: [],
    groupChoice: [],
    coverage: null,
    directory: [],
    isTest: false,
    position: null,
    positionState: 'idle',
    holdTimer: null,
    holdStart: 0,
    answer: '',
    volunteers: [],
    myVolunteer: null,
    viewingEventId: Number(ctx.params.id || (ctx.query && ctx.query.event) || 0) || null,
  };

  /* ------------------------------------------------------------------ */
  /* Header                                                              */
  /* ------------------------------------------------------------------ */
  const header = el('div', { className: 'row row--between' });
  header.appendChild(el('h1', { className: 'grow', text: 'Emergency help' }));
  const headerInfo = el('span', { className: 'row row--tight' });
  headerInfo.appendChild(el('span', { className: 'tiny muted', text: 'Who is told' }));
  headerInfo.appendChild(shieldButton('emergency', { size: 'sm' }));
  header.appendChild(headerInfo);
  root.appendChild(header);

  /* ------------------------------------------------------------------ */
  /* The live area - the SOS card or the running emergency                */
  /* ------------------------------------------------------------------ */
  const liveArea = el('div', { className: 'stack stack--sm' });
  root.appendChild(liveArea);

  /* ------------------------------------------------------------------ */
  /* Tabs                                                                */
  /* ------------------------------------------------------------------ */
  const tabItems = [
    { key: 'sos', label: 'Emergency SOS' },
    { key: 'support', label: 'Request Support' },
  ];

  const tabs = el('div', { className: 'row row--between' });
  const tabButtons = {};
  tabItems.forEach((tab) => {
    const btn = el('button', {
      className: 'tab-btn' + (tab.key === state.activeTab ? ' tab-btn--active' : ''),
      attrs: { type: 'button', 'aria-pressed': String(tab.key === state.activeTab) },
      text: tab.label,
      onClick: () => setTab(tab.key),
    });
    tabButtons[tab.key] = btn;
    tabs.appendChild(btn);
  });
  root.appendChild(tabs);

  const tabContent = el('div', { className: 'stack stack--sm' });
  root.appendChild(tabContent);

  // The panels of the SOS tab. The request has its own tab, because it
  // is a calm thing and not an alarm.
  const panelItems = [
    { key: 'mine', label: 'My emergencies' },
    { key: 'active', label: 'Active alerts', feature: 'emergency.dashboard' },
    { key: 'contacts', label: 'Emergency contacts' },
    { key: 'volunteer', label: 'Responder', feature: 'emergency.volunteer' },
  ];

  function setTab(key) {
    state.activeTab = key;
    Object.entries(tabButtons).forEach(([k, btn]) => {
      const active = k === key;
      btn.className = 'tab-btn' + (active ? ' tab-btn--active' : '');
      btn.setAttribute('aria-pressed', String(active));
    });
    renderTab();
  }

  function setPanel(key) {
    state.subTab = key;
    renderTab();
  }

  async function renderTab() {
    clear(tabContent);

    if (state.activeTab === 'support') {
      await renderRequests();
      return;
    }

    const bar = el('div', { className: 'row row--between' });
    panelItems.forEach((panel) => {
      if (panel.feature && !hasFeature(panel.feature)) return;
      const active = panel.key === state.subTab;
      bar.appendChild(el('button', {
        className: 'tab-btn' + (active ? ' tab-btn--active' : ''),
        attrs: { type: 'button', 'aria-pressed': String(active) },
        text: panel.label,
        onClick: () => setPanel(panel.key),
      }));
    });
    tabContent.appendChild(bar);

    if (state.subTab === 'mine') await renderMine();
    else if (state.subTab === 'active') await renderActive();
    else if (state.subTab === 'contacts') await renderContacts();
    else if (state.subTab === 'volunteer') await renderVolunteer();
  }

  /* ================================================================== */
  /* The SOS card                                                        */
  /* ================================================================== */

  function paintLiveArea() {
    clear(liveArea);

    if (state.event) {
      liveArea.appendChild(livePanel(state.event));
      return;
    }

    if (state.viewingEventId) {
      liveArea.appendChild(el('p', { className: 'small muted', text: 'Loading the alert…' }));
      return;
    }

    liveArea.appendChild(raisePanel());
  }

  /* ================================================================== */
  /* The panel that raises the alarm                                     */
  /* ================================================================== */

  /**
   * The panel before the alarm: what is happening, how it should go out,
   * who else should hear it, and the button that is held.
   */
  function raisePanel() {
    const card = el('div', { className: 'card sos-card' });

    // What is happening. One tap on a chip - no form, no typing.
    const types = state.types.length ? state.types : [{ type_key: 'other', label: 'Something else' }];
    if (!state.selectedType || !types.some((type) => type.type_key === state.selectedType)) {
      state.selectedType = types[0].type_key;
    }
    const chips = el('div', { className: 'sos-chips' });
    types.forEach((type) => {
      const on = state.selectedType === type.type_key;
      chips.appendChild(el('button', {
        className: 'sos-chip',
        attrs: { type: 'button', 'aria-pressed': String(on), 'data-on': String(on), 'data-type': type.type_key },
        text: type.label,
        onClick: () => {
          state.selectedType = type.type_key;
          paintLiveArea();
        },
      }));
    });
    card.appendChild(chips);

    // How the alert goes out. The choice is honest: a silent alert really
    // makes no sound.
    const modes = el('div', { className: 'sos-modes' });
    let modeHint = '';
    ALERT_MODES.forEach((mode) => {
      const on = state.alertMode === mode.value;
      if (on) modeHint = mode.hint;
      modes.appendChild(el('button', {
        className: 'sos-mode',
        attrs: { type: 'button', 'aria-pressed': String(on), 'data-on': String(on), 'data-mode': mode.value },
        onClick: () => {
          state.alertMode = mode.value;
          paintLiveArea();
        },
      }, [icon(mode.icon, { size: 16 }), el('span', { text: mode.label })]));
    });
    card.appendChild(modes);
    card.appendChild(el('p', { className: 'tiny muted', text: modeHint }));

    // Who else is told. The groups of the person are their choice.
    if (state.groups.length) {
      const recipients = el('div', { className: 'sos-recipients' });
      recipients.appendChild(el('span', { className: 'tiny muted', text: 'Also tell a group:' }));
      state.groups.forEach((group) => {
        const id = Number(group.id);
        const on = state.groupChoice.indexOf(id) !== -1;
        recipients.appendChild(el('button', {
          className: 'sos-recipient',
          attrs: { type: 'button', 'aria-pressed': String(on), 'data-on': String(on) },
          text: group.title || group.name || 'Group',
          onClick: () => {
            if (on) {
              state.groupChoice = state.groupChoice.filter((gid) => gid !== id);
            } else if (state.groupChoice.length < 10) {
              state.groupChoice = state.groupChoice.concat([id]);
            }
            paintLiveArea();
          },
        }));
      });
      card.appendChild(recipients);
    }

    // How many people are around to answer. It is told before it is
    // needed, so nobody is surprised later.
    const coverage = el('div', { className: 'sos-coverage' });
    coverage.appendChild(icon('people', { size: 16 }));
    const coverageText = el('span', { className: 'grow' });
    if (!state.coverage) {
      coverageText.textContent = 'Looking for the responders who are on duty around you…';
    } else {
      coverageText.textContent = state.coverage.message;
      if (state.coverage.nearby) {
        coverageText.textContent += ' (searched ' + state.coverage.radius_km + ' km around you)';
      }
    }
    coverage.appendChild(coverageText);
    card.appendChild(coverage);

    // Where you are. When the phone will not say, the screen says so
    // instead of pretending.
    const location = el('p', { className: 'tiny muted' });
    if (state.positionState === 'ok') {
      location.textContent = 'Your position is sent with the alert.';
    } else if (state.positionState === 'unavailable') {
      location.textContent = 'Your position could not be read. The alert still goes out - add the address when you can.';
    } else {
      location.textContent = 'Reading your position…';
    }
    card.appendChild(location);

    // The test. A test alert calls nobody and closes itself.
    const test = el('div', { className: 'sos-test' });
    const testBox = el('input', { className: 'input', attrs: { type: 'checkbox', 'aria-label': 'Test alert' } });
    testBox.checked = state.isTest;
    testBox.addEventListener('change', () => {
      state.isTest = testBox.checked;
      paintLiveArea();
    });
    test.appendChild(testBox);
    test.appendChild(el('span', {
      className: 'grow',
      text: 'Test alert - nobody is called, the ladder does not climb and the alert closes itself after five minutes.',
    }));
    card.appendChild(test);

    // The button that is held. A tap is not enough - the alarm must be
    // wanted, not slipped.
    const hold = el('div', { className: 'sos-hold', attrs: { 'data-role': 'sos-hold' } });
    const progress = el('div', { className: 'sos-hold__progress' });
    const track = el('div', { className: 'sos-hold__track' });
    track.appendChild(progress);
    const button = el('button', {
      className: 'sos-button',
      attrs: { type: 'button', 'aria-label': 'Hold to raise the emergency SOS', 'data-role': 'sos-button' },
    }, [
      el('span', { className: 'sos-button__label', text: 'SOS' }),
      el('span', { className: 'sos-button__hint', text: 'Hold for one second' }),
    ]);
    hold.appendChild(button);
    hold.appendChild(track);
    card.appendChild(hold);

    const beginHold = (event) => {
      if (event) event.preventDefault();
      if (state.holdTimer) return;
      state.holdStart = Date.now();
      hold.dataset.holding = 'true';
      progress.style.width = '0%';
      state.holdTimer = setInterval(() => {
        const done = Math.min(1, (Date.now() - state.holdStart) / HOLD_MS);
        progress.style.width = String(Math.round(done * 100)) + '%';
      }, 40);
      if (navigator.vibrate) navigator.vibrate(12);
    };

    const endHold = () => {
      if (!state.holdTimer) return;
      clearInterval(state.holdTimer);
      state.holdTimer = null;
      hold.dataset.holding = 'false';
      progress.style.width = '0%';
      if (Date.now() - state.holdStart >= HOLD_MS) {
        if (navigator.vibrate) navigator.vibrate([18, 40, 18]);
        raiseFromPanel();
      } else {
        toast('Hold the button for a second - a single tap is not enough.', { type: 'warning' });
      }
    };

    button.addEventListener('pointerdown', beginHold);
    button.addEventListener('pointerup', endHold);
    button.addEventListener('pointerleave', endHold);
    button.addEventListener('pointercancel', endHold);
    button.addEventListener('contextmenu', (event) => event.preventDefault());
    button.addEventListener('keydown', (event) => {
      if (event.key === 'Enter' || event.key === ' ') beginHold(event);
    });
    button.addEventListener('keyup', (event) => {
      if (event.key === 'Enter' || event.key === ' ') endHold();
    });

    // The other ways to raise the alarm.
    const actions = el('div', { className: 'sos-actions' });
    actions.appendChild(el('button', {
      className: 'btn btn--ghost btn--block',
      attrs: { type: 'button' },
      onClick: () => openSosSheet({ startVoice: false }),
    }, [icon('file', { size: 18 }), el('span', { text: 'Tell them what happened' })]));
    actions.appendChild(el('button', {
      className: 'btn btn--ghost btn--block',
      attrs: { type: 'button' },
      onClick: () => openSosSheet({ startVoice: true }),
    }, [icon('mic', { size: 18 }), el('span', { text: 'Speak instead of writing' })]));
    card.appendChild(actions);

    // The directory is reachable without sending anything: a phone with
    // no data still has a dialler.
    const directoryAction = el('div', { className: 'sos-actions' });
    directoryAction.appendChild(el('button', {
      className: 'btn btn--ghost btn--block',
      attrs: { type: 'button' },
      onClick: async () => {
        await openSheet({ title: 'The numbers of your area', body: directoryBlock() });
      },
    }, [icon('phone', { size: 18 }), el('span', { text: 'The numbers of your area' })]));
    card.appendChild(directoryAction);

    // Who is alerted, in which order.
    const order = el('div', { className: 'sos-order' });
    order.appendChild(el('div', { className: 'strong small', text: 'Who is told, in this order' }));
    LADDER_HINT.forEach((step, index) => {
      const row = el('div', { className: 'sos-order__row' });
      row.appendChild(el('span', { className: 'sos-order__index', text: String(index + 1) }));
      const text = el('div', { className: 'grow' });
      text.appendChild(el('div', { className: 'small strong', text: step.label }));
      text.appendChild(el('div', { className: 'tiny muted', text: step.detail }));
      row.appendChild(text);
      order.appendChild(row);
    });
    card.appendChild(order);

    const contactHint = state.contacts.length
      ? state.contacts.length + ' emergency contact' + (state.contacts.length === 1 ? '' : 's') + ' ready.'
      : 'No emergency contacts yet - add someone you trust so the SOS reaches them first.';
    card.appendChild(el('p', { className: 'tiny muted', text: contactHint }));

    return card;
  }

  /** The button was held: the alarm goes out with the chosen settings. */
  async function raiseFromPanel() {
    await activateSos({
      event_type: state.selectedType || (state.types[0] ? state.types[0].type_key : 'other'),
      title: '',
      description: '',
      source: 'quick',
      alert_mode: state.alertMode,
      is_test: state.isTest,
      recipients_audience: state.groupChoice,
    });
  }

  /* ================================================================== */
  /* The running emergency                                               */
  /* ================================================================== */

  function livePanel(event) {
    const panel = el('div', { className: 'card sos-live' });
    const isOwner = event.is_owner !== false;

    const head = el('div', { className: 'sos-live__head' });
    const title = el('div', { className: 'grow' });
    title.appendChild(el('div', { className: 'strong', text: isOwner ? 'Your SOS is running' : 'Emergency alert' }));
    title.appendChild(el('div', { className: 'tiny muted', text: (event.title || 'Emergency') + ' · ' + formatRelative(event.created_at) }));
    head.appendChild(title);
    if (isOwner) {
      head.appendChild(el('span', {
        className: 'sos-live__timer',
        attrs: { 'data-role': 'timer' },
        text: elapsed(event.created_at),
      }));
    }
    panel.appendChild(head);

    // The mode of the alert and the test label. A test is never allowed
    // to look like a real alarm.
    const badges = el('div', { className: 'row row--tight' });
    badges.appendChild(el('span', {
      className: 'badge badge--outline tiny',
      text: alertModeLabel(event.alert_mode),
    }));
    if (event.is_test) {
      badges.appendChild(el('span', {
        className: 'badge badge--outline tiny',
        text: 'TEST - ' + (event.test_label || 'nobody was called'),
      }));
    }
    panel.appendChild(badges);

    if (isOwner) {
      panel.appendChild(el('p', {
        className: 'small',
        text: 'Your contacts were told first. The next people on the list are alerted automatically when nobody answers.',
      }));
    }

    // The voice of the person in trouble.
    panel.appendChild(voiceBlock(event, isOwner));

    // The ladder.
    const ladder = el('div', { className: 'sos-ladder' });
    ladder.appendChild(el('div', { className: 'strong small', text: 'Who has been told' }));
    const steps = state.ladder.length ? state.ladder : [];
    if (!steps.length) {
      ladder.appendChild(el('p', { className: 'tiny muted', text: 'Loading…' }));
    }
    steps.forEach((step) => {
      const row = el('div', { className: 'sos-ladder__row', attrs: { 'data-alerted': String(!!step.alerted) } });
      const dot = el('span', { className: 'sos-ladder__dot' });
      row.appendChild(dot);
      const text = el('div', { className: 'grow' });
      text.appendChild(el('div', { className: 'small strong', text: step.label }));
      const status = step.alerted
        ? 'Alerted'
        : (typeof step.next_in === 'number' ? 'Next in ' + step.next_in + 's' : 'Waiting');
      text.appendChild(el('div', { className: 'tiny muted', text: status }));
      row.appendChild(text);
      ladder.appendChild(row);
    });
    panel.appendChild(ladder);

    // The responders who were called, and how far away they are.
    panel.appendChild(responderBlock(event));

    // The numbers of the area, right where they are needed.
    panel.appendChild(directoryBlock());

    if (isOwner) {
      const actions = el('div', { className: 'sos-actions' });
      actions.appendChild(el('button', {
        className: 'btn btn--ghost btn--block',
        attrs: { type: 'button' },
        onClick: () => openDetailsSheet(event),
      }, [icon('file', { size: 18 }), el('span', { text: 'Add details' })]));
      actions.appendChild(el('button', {
        className: 'btn btn--ghost btn--block',
        attrs: { type: 'button' },
        onClick: () => updateLocation(event),
      }, [icon('pin', { size: 18 }), el('span', { text: 'Update my location' })]));
      actions.appendChild(el('button', {
        className: 'btn btn--primary btn--block',
        attrs: { type: 'button' },
        onClick: () => resolveEvent(event),
      }, [icon('check', { size: 18 }), el('span', { text: 'It is over - I am safe' })]));
      actions.appendChild(el('button', {
        className: 'btn btn--ghost btn--block',
        attrs: { type: 'button' },
        onClick: () => reportFalseAlarm(event),
      }, [icon('warning', { size: 18 }), el('span', { text: 'It was a mistake' })]));
      actions.appendChild(el('button', {
        className: 'btn btn--danger btn--block',
        attrs: { type: 'button' },
        onClick: () => cancelSos(event),
      }, [icon('close', { size: 18 }), el('span', { text: 'Cancel the SOS' })]));
      panel.appendChild(actions);
    } else {
      // The three answers a recipient may give: I am coming, I cannot
      // help, or I am calling them.
      panel.appendChild(answerBlock(event));

      const actions = el('div', { className: 'sos-actions' });
      actions.appendChild(el('button', {
        className: 'btn btn--primary btn--block',
        attrs: { type: 'button' },
        onClick: () => updateResponderStatus(event, 'en_route'),
      }, [icon('pin', { size: 18 }), el('span', { text: "I'm on my way" })]));
      actions.appendChild(el('button', {
        className: 'btn btn--ghost btn--block',
        attrs: { type: 'button' },
        onClick: () => updateResponderStatus(event, 'on_scene'),
      }, [icon('check', { size: 18 }), el('span', { text: "I've arrived" })]));
      actions.appendChild(el('button', {
        className: 'btn btn--ghost btn--block',
        attrs: { type: 'button' },
        onClick: () => updateResponderStatus(event, 'stood_down'),
      }, [icon('close', { size: 18 }), el('span', { text: 'I stand down' })]));
      actions.appendChild(el('button', {
        className: 'btn btn--ghost btn--block',
        attrs: { type: 'button' },
        onClick: () => shareMyLocation(event),
      }, [icon('pin', { size: 18 }), el('span', { text: 'Send my position' })]));
      panel.appendChild(actions);
    }

    const more = el('div', { className: 'row row--tight' });
    more.appendChild(el('button', {
      className: 'btn btn--quiet btn--sm',
      attrs: { type: 'button' },
      text: 'Who was told',
      onClick: () => openDeliveries(event),
    }));
    more.appendChild(el('button', {
      className: 'btn btn--quiet btn--sm',
      attrs: { type: 'button' },
      text: 'Full details',
      onClick: () => openEventDetail(event),
    }));
    panel.appendChild(more);

    return panel;
  }

  /* ================================================================== */
  /* The live panel: the helpers                                         */
  /* ================================================================== */

  /** The name of an alert mode, in the language of the screen. */
  function alertModeLabel(mode) {
    const found = ALERT_MODES.find((entry) => entry.value === mode);
    return found ? found.label : 'Call and text';
  }

  /** The state of a responder, in the language of the screen. */
  function responderStateLabel(status) {
    const labels = {
      invited: 'Called',
      accepted: 'Coming',
      en_route: 'On the way',
      on_scene: 'Here',
      stood_down: 'Stood down',
    };
    return labels[status] || 'Called';
  }

  /** The responders who were called, and how far away they are. */
  function responderBlock(event) {
    const box = el('div', { className: 'sos-responders' });
    box.appendChild(el('div', { className: 'strong small', text: 'The responders near you' }));

    const responders = event.responders || [];
    if (!responders.length) {
      box.appendChild(el('p', { className: 'tiny muted', text: 'No responder has been called yet.' }));
      return box;
    }

    responders.forEach((responder) => {
      const row = el('div', {
        className: 'sos-responder',
        attrs: { 'data-state': responder.status || 'invited' },
      });
      const left = el('div', { className: 'grow' });
      left.appendChild(el('div', { className: 'small strong', text: responder.username || 'Responder' }));
      const bits = [];
      if (responder.distance_meters !== null && responder.distance_meters !== undefined) {
        bits.push(Math.round(Number(responder.distance_meters)) + ' m away');
      }
      if (responder.direction) bits.push(String(responder.direction));
      if (responder.eta_minutes !== null && responder.eta_minutes !== undefined) {
        bits.push('about ' + responder.eta_minutes + ' min');
      }
      if (bits.length) left.appendChild(el('div', { className: 'tiny muted', text: bits.join(' · ') }));
      row.appendChild(left);
      row.appendChild(el('span', { className: 'sos-responder__state', text: responderStateLabel(responder.status) }));
      box.appendChild(row);
    });

    return box;
  }

  /**
   * The directory of the area. It is shown right where it is needed and
   * it says when a number was last checked, so a stale number is obvious.
   */
  function directoryBlock() {
    const box = el('div', { className: 'sos-directory' });
    box.appendChild(el('div', { className: 'strong small', text: 'The numbers of your area' }));

    if (!state.directory.length) {
      box.appendChild(el('p', {
        className: 'tiny muted',
        text: 'The directory is still empty. The administrator fills it with the numbers that really work - this app never invents a number.',
      }));
      return box;
    }

    state.directory.slice(0, 6).forEach((entry) => {
      const row = el('div', { className: 'sos-directory__row' });
      const left = el('div', { className: 'grow' });
      left.appendChild(el('div', { className: 'small strong', text: entry.name }));
      left.appendChild(el('div', { className: 'sos-directory__kind', text: entry.kind }));
      if (entry.last_verified_at) {
        left.appendChild(el('div', { className: 'tiny muted', text: 'Checked ' + formatRelative(entry.last_verified_at) }));
      }
      row.appendChild(left);

      const right = el('div', { className: 'row row--tight' });
      right.appendChild(el('a', {
        className: 'iconbtn',
        attrs: { href: 'tel:' + entry.phone, 'aria-label': 'Call ' + entry.name },
      }, icon('phone', { size: 16 })));
      if (entry.whatsapp) {
        right.appendChild(el('a', {
          className: 'iconbtn',
          attrs: {
            href: 'https://wa.me/' + String(entry.whatsapp).replace(/[^0-9]/g, ''),
            'aria-label': 'WhatsApp ' + entry.name,
            target: '_blank',
            rel: 'noopener noreferrer',
          },
        }, icon('chat', { size: 16 })));
      }
      right.appendChild(iconButton('warning', 'Report this number', () => reportDirectory(entry), { className: 'call__button' }));
      row.appendChild(right);

      box.appendChild(row);
    });

    return box;
  }

  /** The three answers a recipient may give. */
  function answerBlock(event) {
    const box = el('div', { className: 'sos-answers' });
    box.appendChild(el('button', {
      className: 'btn btn--primary',
      attrs: { type: 'button', 'data-role': 'answer-responding' },
      text: "I'm responding",
      onClick: () => answerEvent(event, 'responding'),
    }));
    box.appendChild(el('button', {
      className: 'btn btn--ghost',
      attrs: { type: 'button', 'data-role': 'answer-cannot-help' },
      text: "Can't help",
      onClick: () => answerEvent(event, 'cannot_help'),
    }));
    box.appendChild(el('button', {
      className: 'btn btn--ghost',
      attrs: { type: 'button', 'data-role': 'answer-call' },
      text: 'Call them',
      onClick: () => answerEvent(event, 'call'),
    }));
    return box;
  }

  /** The answer of a recipient, with the extra the server accepts. */
  async function answerEvent(event, action) {
    let note = '';
    let eta = null;

    if (action === 'responding') {
      const values = await openFormSheet({
        title: 'You are responding',
        submitText: 'Send',
        intro: 'Say how long you need. The person in trouble sees it and does not have to guess.',
        fields: [
          { name: 'eta_minutes', label: 'How many minutes do you need?', type: 'text', inputmode: 'numeric', placeholder: '10' },
          { name: 'note', label: 'Something to add (optional)', type: 'text', placeholder: 'I am coming from the market' },
        ],
        validate: () => '',
      });
      if (!values) return;
      eta = parseInt(values.eta_minutes, 10);
      if (!Number.isFinite(eta) || eta < 0) eta = null;
      note = values.note || '';
    } else if (action === 'cannot_help') {
      const values = await openFormSheet({
        title: 'You cannot help',
        submitText: 'Send',
        intro: 'Say why, so the person knows that somebody was asked.',
        fields: [{ name: 'note', label: 'Why can you not come?', type: 'text', placeholder: 'I am too far away' }],
        validate: () => '',
      });
      if (!values) return;
      note = values.note || '';
    }

    try {
      const body = { action, note };
      if (eta !== null) body.eta_minutes = eta;
      await api.post('/emergency/' + event.id + '/respond', body);
      state.answer = action;
      // Calling is the point of the third answer: the dialler of the
      // phone opens with the number of the person in trouble.
      if (action === 'call' && event.owner_phone) {
        window.location.href = 'tel:' + event.owner_phone;
      }
      const messages = {
        responding: 'Thank you - the person in trouble knows somebody is coming.',
        cannot_help: 'The person was told that you cannot help.',
        call: 'The person was told that you are calling them.',
      };
      toast(messages[action] || 'The answer was sent.', { type: 'success' });
      await refreshEvent(event.id);
    } catch (error) {
      toast((error && error.message) || 'The answer could not be sent.', { type: 'error' });
    }
  }

  /** The responder moves: on the way, at the place, or standing down. */
  async function updateResponderStatus(event, status) {
    let eta = null;
    if (status === 'en_route') {
      const values = await openFormSheet({
        title: 'You are on your way',
        submitText: 'Send',
        intro: 'How long do you need? The person in trouble sees it.',
        fields: [{ name: 'eta_minutes', label: 'Minutes', type: 'text', inputmode: 'numeric', placeholder: '10' }],
        validate: () => '',
      });
      if (!values) return;
      eta = parseInt(values.eta_minutes, 10);
      if (!Number.isFinite(eta) || eta < 0) eta = null;
    }

    try {
      const body = { status };
      if (eta !== null) body.eta_minutes = eta;
      await api.post('/emergency/' + event.id + '/status', body);
      toast('Your status was sent.', { type: 'success' });
      await refreshEvent(event.id);
    } catch (error) {
      toast((error && error.message) || 'The status could not be sent.', { type: 'error' });
    }
  }

  /** The responder says where they are. */
  async function shareMyLocation(event) {
    const position = await currentPosition();
    if (!position) {
      toast('Your position could not be read.', { type: 'error' });
      return;
    }
    try {
      await api.post('/emergency/' + event.id + '/share-location', {
        latitude: position.latitude,
        longitude: position.longitude,
        accuracy_meters: position.accuracy,
      });
      toast('Your position was sent.', { type: 'success' });
      await refreshEvent(event.id);
    } catch (error) {
      toast((error && error.message) || 'The position could not be sent.', { type: 'error' });
    }
  }

  /** The person in trouble says that it is over. */
  async function resolveEvent(event) {
    const values = await openFormSheet({
      title: 'Is it over?',
      submitText: 'Close the alert',
      intro: 'Tell the people who came whether you are safe now.',
      fields: [{
        name: 'note',
        label: 'What happened (optional)',
        type: 'textarea',
        rows: 2,
        placeholder: 'The neighbours helped me and I am safe now.',
      }],
      validate: () => '',
    });
    if (!values) return;

    try {
      await api.post('/emergency/' + event.id + '/resolve', { note: values.note || '' });
      state.event = null;
      state.ladder = [];
      paintLiveArea();
      stopPolling();
      toast('The alert is closed. Thank you.', { type: 'success' });
    } catch (error) {
      toast((error && error.message) || 'The alert could not be closed.', { type: 'error' });
    }
  }

  /** The alert was a mistake. */
  async function reportFalseAlarm(event) {
    const values = await openFormSheet({
      title: 'It was a mistake',
      submitText: 'Report it',
      intro: 'A false alarm is taken seriously: the people who were called will be told.',
      fields: [{ name: 'note', label: 'What happened (optional)', type: 'textarea', rows: 2 }],
      validate: () => '',
    });
    if (!values) return;

    try {
      await api.post('/emergency/' + event.id + '/false-alarm', { note: values.note || '' });
      state.event = null;
      state.ladder = [];
      paintLiveArea();
      stopPolling();
      toast('It was reported. The people who were called will be told.', { type: 'success' });
    } catch (error) {
      toast((error && error.message) || 'The report could not be sent.', { type: 'error' });
    }
  }

  /** A number of the directory does not work. */
  async function reportDirectory(entry) {
    const values = await openFormSheet({
      title: 'Report this number',
      submitText: 'Report',
      intro: 'Tell the administrator that this number does not work. Three reports take it out of the directory.',
      fields: [{ name: 'reason', label: 'What is wrong with it?', type: 'text', placeholder: 'The number is switched off' }],
      validate: () => '',
    });
    if (!values) return;

    try {
      await api.post('/emergency/directory/' + entry.id + '/report', { reason: values.reason || '' });
      toast('Thank you - the administrator was told.', { type: 'success' });
      await loadDirectory();
      paintLiveArea();
    } catch (error) {
      toast((error && error.message) || 'The report could not be sent.', { type: 'error' });
    }
  }

  /** Load the directory of the area. */
  async function loadDirectory() {
    try {
      const { data } = await api.get('/emergency/directory');
      state.directory = (data && data.directory) || [];
    } catch (_) {
      state.directory = [];
    }
  }

  /** Load the coverage of the area: who is on duty around the person. */
  async function loadCoverage() {
    try {
      const query = state.position
        ? { latitude: state.position.latitude, longitude: state.position.longitude }
        : {};
      const { data } = await api.get('/emergency/coverage', { query });
      state.coverage = (data && data.coverage) || null;
    } catch (_) {
      state.coverage = null;
    }
  }

  /** The voice: what the recipients hear. */
  function voiceBlock(event, isOwner) {
    const block = el('div', { className: 'sos-voice' });
    const voice = state.voice || {};
    const latest = voice.latest || null;

    const head = el('div', { className: 'row row--between' });
    head.appendChild(el('div', { className: 'strong small', text: isOwner ? 'Your live voice' : 'What they are saying' }));
    if (voice.streaming) {
      head.appendChild(el('span', { className: 'sos-voice__live', text: 'Live' }));
    } else if (latest) {
      head.appendChild(el('span', { className: 'tiny muted', text: 'Last words ' + formatRelative(latest.created_at) }));
    }
    block.appendChild(head);

    if (latest) {
      const audio = el('audio', {
        className: 'sos-voice__player',
        attrs: { controls: 'controls', preload: 'none', src: '/api/v1/media/' + latest.media_id + '/file' },
      });
      block.appendChild(audio);
      block.appendChild(el('p', {
        className: 'tiny muted',
        text: 'The newest words are always at the top - press play to hear the last thing that was said.',
      }));
    } else {
      block.appendChild(el('p', {
        className: 'small muted',
        text: isOwner
          ? 'Nothing has been said yet. Start speaking and the people who are alerted hear you.'
          : 'The person has not spoken yet.',
      }));
    }

    if (isOwner) {
      const controls = el('div', { className: 'row row--tight' });
      if (state.recorder) {
        controls.appendChild(el('button', {
          className: 'btn btn--danger btn--block',
          attrs: { type: 'button' },
          onClick: () => stopRecording(),
        }, [icon('stop', { size: 18 }), el('span', { text: 'Stop speaking' })]));
      } else {
        controls.appendChild(el('button', {
          className: 'btn btn--primary btn--block',
          attrs: { type: 'button' },
          onClick: () => startRecording(),
        }, [icon('mic', { size: 18 }), el('span', { text: 'Start speaking' })]));
      }
      block.appendChild(controls);
      block.appendChild(el('p', {
        className: 'tiny muted',
        text: 'Speaking is optional. You can type the details at any time while the alarm is running.',
      }));
    }

    return block;
  }

  /* ================================================================== */
  /* Raising the alarm                                                   */
  /* ================================================================== */

  async function activateSos(options = {}) {
    const type = options.event_type || (state.types[0] ? state.types[0].type_key : 'other');
    const payload = {
      event_type: type,
      title: options.title || '',
      description: options.description || '',
      source: options.source || 'quick',
      alert_mode: options.alert_mode || state.alertMode,
      is_test: options.is_test === true,
      recipients_audience: options.recipients_audience || state.groupChoice || [],
    };
    if (options.address) {
      payload.address = options.address;
    }

    const position = state.position || await readPosition();
    if (position) {
      payload.latitude = position.latitude;
      payload.longitude = position.longitude;
      payload.accuracy_meters = position.accuracy;
    }

    try {
      const { data } = await api.post('/emergency/activate', payload);
      const event = data && data.event;
      if (!event) {
        toast('The SOS was raised but the details are missing. Please try again.', { type: 'error' });
        return;
      }
      state.event = event;
      state.viewingEventId = null;
      paintLiveArea();
      startClock();
      toast('SOS raised. Your emergency contacts were told first.', { type: 'success' });
      // Load the ladder and the voice state right away - the screen must not
      // show "loading" while the alarm is running.
      await refreshEvent(event.id);
      startPolling(true);
      offerUndo(event);

      // The voice starts by itself when the microphone is available: somebody
      // who cannot type can still be heard.
      if (options.startVoice && !options.description) {
        startRecording();
      }
    } catch (error) {
      if (error instanceof ApiError && error.notAvailable) {
        toast('SOS activation is not available yet.', { type: 'error' });
        return;
      }
      const fields = error instanceof ApiError ? error.fields() : {};
      const message = Object.values(fields).join(' ') || (error && error.message) || 'The SOS could not be raised.';
      toast(message, { type: 'error' });
    }
  }

  /** Five seconds to undo an accidental tap. */
  function offerUndo(event) {
    if (state.undoTimer) clearTimeout(state.undoTimer);
    const undo = el('div', { className: 'sos-undo' });
    undo.appendChild(el('span', { className: 'grow small', text: 'Your SOS is out. Wrong button?' }));
    undo.appendChild(el('button', {
      className: 'btn btn--sm',
      attrs: { type: 'button' },
      text: 'Cancel it',
      onClick: async () => {
        clearTimeout(state.undoTimer);
        state.undoTimer = null;
        undo.remove();
        await cancelSos(event, true);
      },
    }));
    liveArea.appendChild(undo);
    state.undoTimer = setTimeout(() => {
      undo.remove();
      state.undoTimer = null;
    }, UNDO_SECONDS * 1000);
  }

  /** The detailed SOS: type what happened, and whether to speak. */
  async function openSosSheet(options = {}) {
    const startVoice = options.startVoice === true;

    // Speaking replaces writing. There is no form: the alarm goes out and
    // the microphone starts straight away, because a person who cannot type
    // must not have to fight a form first.
    if (startVoice) {
      await activateSos({
        event_type: 'other',
        description: '',
        title: '',
        source: 'voice',
        startVoice: true,
      });
      return;
    }

    const values = await openFormSheet({
      title: 'Raise an emergency SOS',
      submitText: 'Raise the SOS',
      intro: 'Tell them what is happening. You can change the details later - the alarm goes out first.',
      fields: [
        { name: 'event_type', label: 'What is happening?', type: 'select', options: typeOptions() },
        { name: 'description', label: 'Details (optional)', type: 'textarea', rows: 3, placeholder: 'For example: I fell and cannot move my leg.' },
        { name: 'address', label: 'Where are you? (optional)', type: 'text', placeholder: 'Street, area, landmark' },
      ],
      validate: () => '',
    });
    if (!values) return;

    await activateSos({
      event_type: values.event_type,
      description: values.description,
      address: values.address,
      title: '',
      source: 'detailed',
    });
  }

  /** Add or change the details of a running emergency. */
  async function openDetailsSheet(event) {
    const values = await openFormSheet({
      title: 'Add details',
      submitText: 'Save',
      intro: 'The alarm is already out. These details tell the helpers what they are walking into.',
      fields: [
        { name: 'event_type', label: 'What is happening?', type: 'select', options: typeOptions(), value: event.event_type },
        { name: 'description', label: 'Details', type: 'textarea', rows: 3, value: event.description || '' },
        { name: 'address', label: 'Where are you?', type: 'text', value: event.address || '' },
      ],
      validate: () => '',
    });
    if (!values) return;

    try {
      const { data } = await api.post('/emergency/' + event.id + '/details', {
        event_type: values.event_type,
        description: values.description,
        address: values.address,
        source: 'text',
      });
      if (data && data.event) {
        state.event = data.event;
        paintLiveArea();
        toast('The details were sent.', { type: 'success' });
      }
    } catch (error) {
      toast((error && error.message) || 'The details could not be saved.', { type: 'error' });
    }
  }

  async function cancelSos(event, silent = false) {
    try {
      // The voice is stopped first: once the emergency is closed the server
      // does not accept another chunk of it.
      await stopRecording(true);
      await api.post('/emergency/' + event.id + '/cancel', {});
      state.event = null;
      state.voice = null;
      state.ladder = [];
      paintLiveArea();
      stopPolling();
      if (!silent) toast('The SOS was cancelled.', { type: 'success' });
    } catch (error) {
      toast((error && error.message) || 'The SOS could not be cancelled.', { type: 'error' });
    }
  }

  async function updateLocation(event) {
    const position = await currentPosition();
    if (!position) {
      toast('Your location could not be read.', { type: 'error' });
      return;
    }
    try {
      await api.post('/emergency/' + event.id + '/location', {
        latitude: position.latitude,
        longitude: position.longitude,
        accuracy_meters: position.accuracy,
      });
      toast('Your location was updated.', { type: 'success' });
    } catch (error) {
      toast((error && error.message) || 'The location could not be updated.', { type: 'error' });
    }
  }

  async function acknowledge(event, ackType) {
    try {
      await api.post('/emergency/' + event.id + '/acknowledge', { ack_type: ackType, note: '' });
      toast('Thank you - the people who were told now know somebody is on the way.', { type: 'success' });
      await refreshEvent(event.id);
    } catch (error) {
      toast((error && error.message) || 'The answer could not be sent.', { type: 'error' });
    }
  }

  async function openDeliveries(event) {
    try {
      const { data } = await api.get('/emergency/' + event.id + '/deliveries');
      const items = (data && data.deliveries) || [];
      const body = el('div', { className: 'stack stack--sm' });
      if (!items.length) {
        body.appendChild(el('p', { className: 'small muted', text: 'Nobody has been told yet.' }));
      }
      items.forEach((item) => {
        const row = el('div', { className: 'sos-delivery' });
        const left = el('div', { className: 'grow' });
        left.appendChild(el('div', { className: 'small strong', text: item.recipient_label || item.channel }));
        left.appendChild(el('div', { className: 'tiny muted', text: (item.detail || item.channel) + ' · ' + formatRelative(item.created_at) }));
        row.appendChild(left);
        row.appendChild(el('span', {
          className: 'badge badge--outline tiny',
          text: item.status === 'sent' ? 'Sent' : (item.status === 'skipped' ? 'Not sent' : 'Failed'),
        }));
        body.appendChild(row);
      });
      await openSheet({ title: 'Who was told', body });
    } catch (error) {
      toast((error && error.message) || 'The list could not be loaded.', { type: 'error' });
    }
  }

  /* ================================================================== */
  /* The live voice                                                      */
  /* ================================================================== */

  async function startRecording() {
    if (!state.event) return;
    if (!navigator.mediaDevices || typeof MediaRecorder === 'undefined') {
      toast('This browser cannot record audio.', { type: 'error' });
      return;
    }

    try {
      const stream = await navigator.mediaDevices.getUserMedia({ audio: true });
      const recorder = new MediaRecorder(stream);
      state.recorder = recorder;
      state.recorderStream = stream;

      recorder.ondataavailable = async (chunkEvent) => {
        if (!chunkEvent.data || !chunkEvent.data.size) return;
        await uploadChunk(chunkEvent.data);
      };

      recorder.start();
      state.recorderTimer = setInterval(() => {
        if (recorder.state === 'recording') recorder.requestData();
      }, CHUNK_MS);

      try {
        await api.post('/emergency/' + state.event.id + '/voice/start', {});
      } catch (_) { /* the stream still works without the flag */ }

      paintLiveArea();
      toast('Your voice is being streamed to the people who were told.', { type: 'success' });
    } catch (error) {
      toast('The microphone could not be opened - you can still type the details.', { type: 'error' });
    }
  }

  async function stopRecording(silent = false) {
    if (state.recorderTimer) {
      clearInterval(state.recorderTimer);
      state.recorderTimer = null;
    }
    if (state.recorder) {
      try { state.recorder.stop(); } catch (_) { /* already stopped */ }
      state.recorder = null;
    }
    if (state.recorderStream) {
      state.recorderStream.getTracks().forEach((track) => track.stop());
      state.recorderStream = null;
    }
    if (state.event) {
      try {
        const { data } = await api.post('/emergency/' + state.event.id + '/voice/stop', {});
        if (data && data.voice) state.voice = data.voice;
      } catch (_) { /* ignore */ }
    }
    paintLiveArea();
    if (!silent) toast('Your voice is no longer streamed.', { type: 'success' });
  }

  async function uploadChunk(blob) {
    if (!state.event) return;
    try {
      const file = new File([blob], 'sos-' + Date.now() + '.webm', { type: blob.type || 'audio/webm' });
      const { data } = await api.upload('/media', file, {
        fields: { kind: 'voice', duration_ms: String(CHUNK_MS) },
      });
      const mediaId = Number((data && data.media && data.media.id) || (data && data.id) || 0);
      if (!mediaId) return;
      const { data: voiceData } = await api.post('/emergency/' + state.event.id + '/voice', {
        media_id: mediaId,
        duration_seconds: Math.round(CHUNK_MS / 1000),
      });
      if (voiceData && voiceData.voice) state.voice = voiceData.voice;
    } catch (error) {
      if (error instanceof ApiError && error.notAvailable) {
        toast('The voice stream is not available on this server.', { type: 'error' });
      }
    }
  }

  /* ================================================================== */
  /* Polling                                                             */
  /* ================================================================== */

  function startPolling(fast = false) {
    stopPolling();
    const tick = async () => {
      await refreshEvent(state.event ? state.event.id : state.viewingEventId);
      if (state.pollTimer) state.pollTimer = setTimeout(tick, fast ? POLL_FAST : POLL_SLOW);
    };
    state.pollTimer = setTimeout(tick, fast ? POLL_FAST : POLL_SLOW);
  }

  function stopPolling() {
    if (state.pollTimer) {
      clearTimeout(state.pollTimer);
      state.pollTimer = null;
    }
    if (state.clockTimer) {
      clearInterval(state.clockTimer);
      state.clockTimer = null;
    }
  }

  async function refreshEvent(eventId) {
    if (!eventId) return;
    try {
      const { data } = await api.get('/emergency/' + eventId);
      const event = data && data.event;
      if (!event) return;
      state.event = event;
      if (data.ladder) state.ladder = data.ladder;
      if (data.voice) state.voice = data.voice;
      paintLiveArea();
    } catch (error) {
      // A finished emergency disappears from the list - that is expected.
      if (error instanceof ApiError && error.notFound) {
        state.event = null;
        paintLiveArea();
      }
    }
  }

  /* ================================================================== */
  /* Requests - not an emergency                                          */
  /* ================================================================== */

  async function openRequestSheet() {
    const items = [{ name: '', quantity: 1, unit: 'x' }];

    const values = await openRequestForm(items);
    if (!values) return;

    const position = values.use_location ? await currentPosition() : null;

    try {
      const { data } = await api.post('/emergency/requests', {
        category: values.category,
        title: values.title,
        details: values.details,
        urgency: values.urgency,
        items: values.items,
        address: values.address,
        contact_phone: values.contact_phone,
        latitude: position ? position.latitude : null,
        longitude: position ? position.longitude : null,
        notify_contacts: values.notify_contacts === '1',
        visibility: values.visibility || 'private',
        audience: values.audience || 'contacts',
        is_anonymous: values.is_anonymous === '1',
        media_id: values.media_id ? Number(values.media_id) : null,
      });
      if (data && data.request) {
        toast('Your request was sent to the coordinators of your area.', { type: 'success' });
        await renderRequests();
      }
    } catch (error) {
      const fields = error instanceof ApiError ? error.fields() : {};
      const message = Object.values(fields).join(' ') || (error && error.message) || 'The request could not be sent.';
      toast(message, { type: 'error' });
    }
  }

  /** The request form - a sheet of its own because the items are rows. */
  function openRequestForm() {
    return new Promise((resolve) => {
      const overlay = document.getElementById('overlays') || document.body;
      const backdrop = el('div', { className: 'sheet-backdrop' });
      const sheet = el('div', {
        className: 'sheet sheet--tall',
        attrs: { role: 'dialog', 'aria-modal': 'true', 'aria-label': 'Request help' },
      });
      sheet.appendChild(el('div', { className: 'sheet__handle', attrs: { 'aria-hidden': 'true' } }));
      sheet.appendChild(el('h2', { className: 'sheet__title', text: 'Ask for something specific' }));
      sheet.appendChild(el('p', {
        className: 'muted small',
        text: 'This is not an emergency, so nobody is woken up. But the request must be complete: what you need, how much, who needs it and where you are.',
      }));

      const form = el('form', { className: 'stack', attrs: { novalidate: 'novalidate' } });

      const category = el('select', { className: 'select' });
      REQUEST_CATEGORIES.forEach((option) => category.appendChild(el('option', { attrs: { value: option.value }, text: option.label })));
      const categoryField = el('label', { className: 'field' });
      categoryField.appendChild(el('span', { className: 'field__label', text: 'What do you need?' }));
      categoryField.appendChild(category);
      form.appendChild(categoryField);

      const title = el('input', { className: 'input', attrs: { type: 'text', placeholder: 'e.g. Blood type O+ for my mother' } });
      const titleField = el('label', { className: 'field' });
      titleField.appendChild(el('span', { className: 'field__label', text: 'Title' }));
      titleField.appendChild(title);
      form.appendChild(titleField);

      // The items - one row each, with an add button.
      const itemsBox = el('div', { className: 'field' });
      itemsBox.appendChild(el('span', { className: 'field__label', text: 'What exactly do you need?' }));
      const rows = el('div', { className: 'stack stack--sm' });
      itemsBox.appendChild(rows);

      const addRow = (name = '', quantity = 1, unit = 'x') => {
        const row = el('div', { className: 'request-item' });
        const nameInput = el('input', { className: 'input', attrs: { type: 'text', placeholder: 'Item' } });
        nameInput.value = name;
        const quantityInput = el('input', { className: 'input request-item__qty', attrs: { type: 'number', min: '1', inputmode: 'numeric' } });
        quantityInput.value = String(quantity);
        const unitInput = el('input', { className: 'input request-item__unit', attrs: { type: 'text', placeholder: 'unit' } });
        unitInput.value = unit;
        const remove = iconButton('trash', 'Remove this item', () => {
          row.remove();
        });
        row.appendChild(nameInput);
        row.appendChild(quantityInput);
        row.appendChild(unitInput);
        row.appendChild(remove);
        rows.appendChild(row);
      };
      addRow();

      itemsBox.appendChild(el('button', {
        className: 'btn btn--quiet btn--sm',
        attrs: { type: 'button' },
        text: 'Add another item',
        onClick: () => addRow(),
      }));
      form.appendChild(itemsBox);

      const details = el('textarea', { className: 'textarea', attrs: { rows: 4, placeholder: 'Who needs it, what happened, and anything a helper should know before they come.' } });
      const detailsField = el('label', { className: 'field' });
      detailsField.appendChild(el('span', { className: 'field__label', text: 'Describe the situation' }));
      detailsField.appendChild(details);
      detailsField.appendChild(el('span', { className: 'field__hint', text: 'At least 40 characters - this is what the helpers read.' }));
      form.appendChild(detailsField);

      const urgency = el('select', { className: 'select' });
      URGENCIES.forEach((option) => urgency.appendChild(el('option', { attrs: { value: option.value }, text: option.label })));
      const urgencyField = el('label', { className: 'field' });
      urgencyField.appendChild(el('span', { className: 'field__label', text: 'How soon is it needed?' }));
      urgencyField.appendChild(urgency);
      form.appendChild(urgencyField);

      const address = el('input', { className: 'input', attrs: { type: 'text', placeholder: 'Street, area, landmark' } });
      const addressField = el('label', { className: 'field' });
      addressField.appendChild(el('span', { className: 'field__label', text: 'Where are you?' }));
      addressField.appendChild(address);
      form.appendChild(addressField);

      const useLocation = el('input', { className: 'input', attrs: { type: 'checkbox' } });
      const locationField = el('label', { className: 'field field--inline' });
      locationField.appendChild(useLocation);
      locationField.appendChild(el('span', { className: 'small', text: 'Send my current position' }));
      form.appendChild(locationField);

      const phone = el('input', { className: 'input', attrs: { type: 'tel', placeholder: 'Phone number to call' } });
      const phoneField = el('label', { className: 'field' });
      phoneField.appendChild(el('span', { className: 'field__label', text: 'Phone number' }));
      phoneField.appendChild(phone);
      phoneField.appendChild(el('span', { className: 'field__hint', text: 'Somebody has to be able to call you back.' }));
      form.appendChild(phoneField);

      const notifyContacts = el('input', { className: 'input', attrs: { type: 'checkbox' } });
      const notifyField = el('label', { className: 'field field--inline' });
      notifyField.appendChild(notifyContacts);
      notifyField.appendChild(el('span', { className: 'small', text: 'Also tell my emergency contacts' }));
      form.appendChild(notifyField);

      // Who may see the request.
      const audience = el('select', { className: 'select' });
      REQUEST_AUDIENCES.forEach((option) => audience.appendChild(el('option', { attrs: { value: option.value }, text: option.label })));
      const audienceField = el('label', { className: 'field' });
      audienceField.appendChild(el('span', { className: 'field__label', text: 'Who should see this request?' }));
      audienceField.appendChild(audience);
      audienceField.appendChild(el('span', { className: 'field__hint', text: 'The community sees it in the feed, where anybody may answer it.' }));
      form.appendChild(audienceField);

      // Whether the name of the person stays out of it.
      const visibility = el('select', { className: 'select' });
      visibility.appendChild(el('option', { attrs: { value: 'private' }, text: 'Only the people I choose' }));
      visibility.appendChild(el('option', { attrs: { value: 'public' }, text: 'Public - anybody may answer' }));
      const visibilityField = el('label', { className: 'field' });
      visibilityField.appendChild(el('span', { className: 'field__label', text: 'Visibility' }));
      visibilityField.appendChild(visibility);
      form.appendChild(visibilityField);

      const anonymous = el('input', { className: 'input', attrs: { type: 'checkbox' } });
      const anonymousField = el('label', { className: 'field field--inline' });
      anonymousField.appendChild(anonymous);
      anonymousField.appendChild(el('span', { className: 'small', text: 'Do not show my name (only when the request is public)' }));
      form.appendChild(anonymousField);

      // A photo or a voice note. Sometimes the picture says more than the
      // writing does.
      const mediaId = { value: 0 };
      const mediaHint = el('span', { className: 'field__hint', text: 'Optional. A photo of the medicine, or a voice note.' });
      const fileInput = el('input', { className: 'input', attrs: { type: 'file', accept: 'image/*,audio/*' } });
      fileInput.addEventListener('change', async () => {
        const file = fileInput.files && fileInput.files[0];
        if (!file) return;
        mediaHint.textContent = 'Uploading ' + file.name + '…';
        try {
          const kind = String(file.type || '').indexOf('audio') === 0 ? 'voice' : 'image';
          const { data } = await api.upload('/media', file, { fields: { kind } });
          const media = (data && data.media) || data;
          mediaId.value = Number(media && media.id) || 0;
          mediaHint.textContent = mediaId.value ? 'Attached: ' + file.name : 'The file could not be attached.';
        } catch (error) {
          mediaHint.textContent = (error && error.message) || 'The file could not be attached.';
        }
      });
      const mediaField = el('label', { className: 'field' });
      mediaField.appendChild(el('span', { className: 'field__label', text: 'A photo or a voice note' }));
      mediaField.appendChild(fileInput);
      mediaField.appendChild(mediaHint);
      mediaField.appendChild(el('button', {
        className: 'btn btn--ghost btn--sm',
        attrs: { type: 'button' },
        text: 'Record a voice note',
        onClick: () => recordVoiceNote(mediaId, mediaHint),
      }));
      form.appendChild(mediaField);

      const error = el('p', { className: 'field__error', attrs: { role: 'alert' } });
      form.appendChild(error);

      const actions = el('div', { className: 'modal__actions' });
      const close = (value) => {
        backdrop.remove();
        resolve(value === undefined ? null : value);
      };
      actions.appendChild(el('button', { className: 'btn', attrs: { type: 'button' }, text: 'Cancel', onClick: () => close(null) }));
      actions.appendChild(el('button', { className: 'btn btn--primary', attrs: { type: 'submit' }, text: 'Send the request' }));
      form.appendChild(actions);

      form.addEventListener('submit', (event) => {
        event.preventDefault();
        const collected = [];
        rows.querySelectorAll('.request-item').forEach((row) => {
          const [nameInput, quantityInput, unitInput] = row.querySelectorAll('input');
          const name = nameInput.value.trim();
          if (!name) return;
          collected.push({
            name,
            quantity: Math.max(1, parseInt(quantityInput.value, 10) || 1),
            unit: unitInput.value.trim() || 'x',
          });
        });

        const payload = {
          category: category.value,
          title: title.value.trim(),
          details: details.value.trim(),
          urgency: urgency.value,
          items: collected,
          address: address.value.trim(),
          contact_phone: phone.value.trim(),
          use_location: useLocation.checked,
          notify_contacts: notifyContacts.checked ? '1' : '',
          visibility: visibility.value,
          audience: audience.value,
          is_anonymous: anonymous.checked && visibility.value === 'public' ? '1' : '',
          media_id: mediaId.value ? String(mediaId.value) : '',
        };

        if (!payload.title || payload.title.length < 5) {
          error.textContent = 'Give the request a short title.';
          return;
        }
        if (payload.details.length < 40) {
          error.textContent = 'This is not an emergency - describe the situation in at least 40 characters.';
          return;
        }
        if (!payload.items.length) {
          error.textContent = 'List at least one item you need.';
          return;
        }
        if (!payload.address && !payload.use_location) {
          error.textContent = 'Say where you are - an address or your current position.';
          return;
        }
        if (!payload.contact_phone) {
          error.textContent = 'Leave a phone number so the helper can call you.';
          return;
        }
        close(payload);
      });

      sheet.appendChild(form);
      backdrop.appendChild(sheet);
      backdrop.addEventListener('mousedown', (event) => {
        if (event.target === backdrop) close(null);
      });
      overlay.appendChild(backdrop);
      title.focus();
    });
  }

  /**
   * Record a voice note for a request. The microphone is released as soon
   * as the recording is sent.
   */
  async function recordVoiceNote(mediaId, hint) {
    if (!navigator.mediaDevices || typeof MediaRecorder === 'undefined') {
      toast('This browser cannot record audio.', { type: 'error' });
      return;
    }

    let recorder = null;
    let stream = null;
    try {
      stream = await navigator.mediaDevices.getUserMedia({ audio: true });
      recorder = new MediaRecorder(stream);
      const chunks = [];
      recorder.ondataavailable = (chunkEvent) => {
        if (chunkEvent.data && chunkEvent.data.size) chunks.push(chunkEvent.data);
      };
      recorder.start();
      hint.textContent = 'Recording… speak now.';
      await new Promise((resolve) => setTimeout(resolve, 4000));
      recorder.stop();
      await new Promise((resolve) => setTimeout(resolve, 400));
      if (!chunks.length) {
        hint.textContent = 'Nothing was recorded.';
        return;
      }
      const blob = new Blob(chunks, { type: recorder.mimeType || 'audio/webm' });
      const file = new File([blob], 'voice-note-' + Date.now() + '.webm', { type: blob.type });
      hint.textContent = 'Sending the voice note…';
      const { data } = await api.upload('/media', file, { fields: { kind: 'voice' } });
      const media = (data && data.media) || data;
      mediaId.value = Number(media && media.id) || 0;
      hint.textContent = mediaId.value ? 'Voice note attached.' : 'The voice note could not be attached.';
    } catch (error) {
      hint.textContent = (error && error.message) || 'The microphone could not be opened.';
    } finally {
      if (recorder) {
        try { recorder.stop(); } catch (_) { /* already stopped */ }
      }
      if (stream) stream.getTracks().forEach((track) => track.stop());
    }
  }

  async function renderRequests() {
    try {
      const [mine, nearby] = await Promise.all([
        api.get('/emergency/requests'),
        api.get('/emergency/requests/nearby'),
      ]);
      state.requests = (mine.data && mine.data.items) || [];
      state.nearby = (nearby.data && nearby.data.items) || [];

      tabContent.appendChild(el('button', {
        className: 'btn btn--primary btn--block',
        attrs: { type: 'button' },
        onClick: () => openRequestSheet(),
      }, [icon('plus', { size: 18 }), el('span', { text: 'Ask for something specific' })]));

      const mineCard = el('div', { className: 'card stack stack--sm' });
      mineCard.appendChild(el('h2', { className: 'card__title', text: 'My requests' }));
      if (!state.requests.length) {
        mineCard.appendChild(el('p', { className: 'small muted', text: 'You have not asked for anything yet.' }));
      }
      state.requests.forEach((request) => mineCard.appendChild(requestCard(request, true)));
      tabContent.appendChild(mineCard);

      const nearbyCard = el('div', { className: 'card stack stack--sm' });
      nearbyCard.appendChild(el('h2', { className: 'card__title', text: 'Open requests near me' }));
      nearbyCard.appendChild(el('p', { className: 'tiny muted', text: 'Somebody in your area is asking for help. You can say that you are coming.' }));
      if (!state.nearby.length) {
        nearbyCard.appendChild(el('p', { className: 'small muted', text: 'There is nothing open right now.' }));
      }
      state.nearby.forEach((request) => nearbyCard.appendChild(requestCard(request, false)));
      tabContent.appendChild(nearbyCard);
    } catch (error) {
      tabContent.appendChild(error instanceof ApiError && error.notAvailable
        ? pendingState({ title: 'Requests are not available yet' })
        : emptyState({
          icon: 'warning',
          title: 'Could not load the requests',
          text: (error && error.message) || 'Please try again.',
          actionLabel: 'Try again',
          onAction: renderRequests,
        }));
    }
  }

  function requestCard(request, mine) {
    const card = el('div', { className: 'request-card' });
    const top = el('div', { className: 'row row--between' });
    const left = el('div', { className: 'grow' });
    left.appendChild(el('div', { className: 'strong', text: request.title }));
    left.appendChild(el('div', {
      className: 'tiny muted',
      text: (request.owner_name || request.owner_username || 'Somebody') + ' · ' + request.category + ' · ' + formatRelative(request.created_at),
    }));
    top.appendChild(left);
    top.appendChild(el('span', {
      className: 'badge badge--outline tiny',
      text: request.urgency === 'high' ? 'Urgent' : (request.status || 'open'),
    }));
    card.appendChild(top);

    // Who may see it, whether the name stays out, and what was given.
    const tags = el('div', { className: 'row row--tight' });
    tags.appendChild(el('span', {
      className: 'badge badge--outline tiny',
      text: request.visibility === 'public' ? 'Public' : 'Private',
    }));
    if (request.audience) {
      const audiences = { community: 'The community', groups: 'My groups', contacts: 'My contacts' };
      tags.appendChild(el('span', {
        className: 'badge badge--outline tiny',
        text: audiences[request.audience] || request.audience,
      }));
    }
    if (request.is_anonymous) {
      tags.appendChild(el('span', { className: 'badge badge--outline tiny', text: 'Anonymous' }));
    }
    if (Number(request.contributed_units || 0) > 0) {
      tags.appendChild(el('span', {
        className: 'badge badge--outline tiny',
        text: request.contributed_units + ' coin' + (Number(request.contributed_units) === 1 ? '' : 's'),
      }));
    }
    card.appendChild(tags);

    card.appendChild(el('p', { className: 'small', text: request.details }));
    if (request.quantity_summary) {
      card.appendChild(el('p', { className: 'tiny muted', text: 'Needed: ' + request.quantity_summary }));
    }
    if (request.media_id) {
      card.appendChild(requestMedia(request));
    }
    if (mine && request.response_note) {
      card.appendChild(el('p', { className: 'tiny muted', text: 'Answer: ' + request.response_note }));
    }
    if (request.thank_you) {
      card.appendChild(el('p', { className: 'small', text: 'Thank you: ' + request.thank_you }));
    }

    if (!mine) {
      const actions = el('div', { className: 'row row--tight' });
      actions.appendChild(el('button', {
        className: 'btn btn--primary btn--sm',
        attrs: { type: 'button' },
        text: 'I can help',
        onClick: () => respondToRequest(request, 'accept'),
      }));
      actions.appendChild(el('button', {
        className: 'btn btn--ghost btn--sm',
        attrs: { type: 'button' },
        text: 'I cannot help',
        onClick: () => respondToRequest(request, 'decline'),
      }));
      actions.appendChild(el('button', {
        className: 'btn btn--ghost btn--sm',
        attrs: { type: 'button' },
        text: 'Help with coins',
        onClick: () => contributeToRequest(request),
      }));
      card.appendChild(actions);
    } else if (request.status !== 'fulfilled') {
      const actions = el('div', { className: 'row row--tight' });
      actions.appendChild(el('button', {
        className: 'btn btn--primary btn--sm',
        attrs: { type: 'button' },
        text: 'It is fulfilled - thank you',
        onClick: () => fulfilRequest(request),
      }));
      card.appendChild(actions);
    }
    return card;
  }

  /** The photo or the voice note of a request. */
  function requestMedia(request) {
    const url = '/api/v1/media/' + request.media_id + '/file';
    const kind = String(request.media_kind || 'image');
    if (kind === 'voice' || kind === 'audio') {
      return el('audio', {
        className: 'sos-voice__player',
        attrs: { controls: 'controls', preload: 'none', src: url },
      });
    }
    return el('img', {
      className: 'media-thumb',
      attrs: { src: url, alt: 'Attached to the request', loading: 'lazy' },
    });
  }

  /** A helper sends coins through the wallet of the platform. */
  async function contributeToRequest(request) {
    const values = await openFormSheet({
      title: 'Help with coins',
      submitText: 'Send',
      intro: 'The coins leave your wallet and arrive in the wallet of the person who asked. You can say why.',
      fields: [
        { name: 'amount_units', label: 'How many coins?', type: 'text', inputmode: 'numeric', value: '10' },
        { name: 'note', label: 'A word for them (optional)', type: 'text', placeholder: 'I hope this helps' },
      ],
      validate: (form) => (parseInt(form.amount_units, 10) > 0 ? '' : 'Choose how many coins to send.'),
    });
    if (!values) return;

    const amount = parseInt(values.amount_units, 10);
    if (!Number.isFinite(amount) || amount < 1) return;

    try {
      await api.post('/emergency/requests/' + request.id + '/contribute', {
        amount_units: amount,
        note: values.note || '',
      });
      toast(amount + ' coins were sent.', { type: 'success' });
      await renderRequests();
    } catch (error) {
      toast((error && error.message) || 'The coins could not be sent.', { type: 'error' });
    }
  }

  /** The person who asked closes the request and says thank you. */
  async function fulfilRequest(request) {
    const values = await openFormSheet({
      title: 'Is the request fulfilled?',
      submitText: 'Close it',
      intro: 'The helper who answered is told that you are safe, and that you are grateful.',
      fields: [
        { name: 'note', label: 'What happened (optional)', type: 'text', placeholder: 'The blood arrived and my mother is in hospital' },
        { name: 'thank_you', label: 'A word of thanks', type: 'textarea', rows: 2, placeholder: 'Thank you for coming in the night.' },
      ],
      validate: () => '',
    });
    if (!values) return;

    try {
      await api.post('/emergency/requests/' + request.id + '/fulfil', {
        note: values.note || '',
        thank_you: values.thank_you || '',
      });
      toast('The request is closed. Thank you.', { type: 'success' });
      await renderRequests();
    } catch (error) {
      toast((error && error.message) || 'The request could not be closed.', { type: 'error' });
    }
  }

  async function respondToRequest(request, action) {
    try {
      await api.post('/emergency/requests/' + request.id + '/respond', { action, note: '' });
      toast(action === 'accept' ? 'Thank you - the person was told that you are coming.' : 'The person was told that you cannot help.', { type: 'success' });
      await renderRequests();
    } catch (error) {
      toast((error && error.message) || 'The answer could not be sent.', { type: 'error' });
    }
  }

  /* ================================================================== */
  /* The other tabs                                                      */
  /* ================================================================== */

  async function renderMine() {
    try {
      const { data } = await api.get('/emergency/mine');
      const items = (data && data.items) || [];
      const active = items.find((item) => item.status === 'active');
      if (active && !state.event) {
        state.event = active;
        startPolling(true);
      }
      if (!items.length) {
        tabContent.appendChild(emptyState({
          icon: 'bell',
          title: 'No emergencies yet',
          text: 'Your activated SOS events will appear here.',
        }));
        return;
      }
      const list = el('div', { className: 'list' });
      items.forEach((item) => list.appendChild(emergencyCard(item)));
      tabContent.appendChild(list);
    } catch (error) {
      tabContent.appendChild(error instanceof ApiError && error.notAvailable
        ? pendingState({ title: 'Emergencies are not available yet' })
        : emptyState({
          icon: 'warning',
          title: 'Could not load emergencies',
          text: (error && error.message) || 'Please try again.',
          actionLabel: 'Try again',
          onAction: renderMine,
        }));
    }
  }

  async function renderActive() {
    try {
      const { data } = await api.get('/emergency/active');
      const items = (data && data.items) || [];
      if (!items.length) {
        tabContent.appendChild(emptyState({
          icon: 'bell',
          title: 'No active emergencies',
          text: 'There are no active emergencies in your area right now.',
        }));
        return;
      }
      const list = el('div', { className: 'list' });
      items.forEach((item) => list.appendChild(emergencyCard(item, { responder: true })));
      tabContent.appendChild(list);
    } catch (error) {
      tabContent.appendChild(error instanceof ApiError && error.notAvailable
        ? pendingState({ title: 'Active emergencies are not available yet' })
        : emptyState({
          icon: 'warning',
          title: 'Could not load active emergencies',
          text: (error && error.message) || 'Please try again.',
          actionLabel: 'Try again',
          onAction: renderActive,
        }));
    }
  }

  async function renderContacts() {
    try {
      const { data } = await api.get('/emergency/contacts');
      const items = (data && data.contacts) || [];
      state.contacts = items;

      if (!items.length) {
        tabContent.appendChild(emptyState({
          icon: 'people',
          title: 'No emergency contacts',
          text: 'Add the people who are told first when you raise an SOS.',
          actionLabel: 'Add contact',
          onAction: openAddContact,
        }));
        return;
      }
      const list = el('div', { className: 'list' });
      items.forEach((contact) => {
        const row = el('div', { className: 'list__item row row--between' });
        const left = el('div', { className: 'grow' });
        left.appendChild(el('div', { className: 'strong', text: contact.name }));
        const how = contact.contact_user_id
          ? 'In the app'
          : (contact.email ? 'By email' : (contact.phone ? 'Phone number only' : 'No way to reach them'));
        left.appendChild(el('div', { className: 'tiny muted', text: contact.category + ' · ' + how + (contact.phone ? ' · ' + contact.phone : '') }));
        row.appendChild(left);
        const right = el('div', { className: 'row' });
        if (contact.phone) {
          right.appendChild(el('a', {
            className: 'iconbtn',
            attrs: { href: 'tel:' + contact.phone, 'aria-label': 'Call ' + contact.name },
          }, icon('phone', { size: 16 })));
        }
        right.appendChild(iconButton('trash', 'Remove contact', async () => {
          try {
            await api.del('/emergency/contacts/' + contact.id);
            toast('Contact removed.', { type: 'success' });
            renderContacts();
          } catch (error) {
            toast((error && error.message) || 'Could not remove contact.', { type: 'error' });
          }
        }, { className: 'call__button' }));
        row.appendChild(right);
        list.appendChild(row);
      });
      tabContent.appendChild(list);
      tabContent.appendChild(el('button', {
        className: 'btn btn--primary btn--block',
        attrs: { type: 'button' },
        onClick: openAddContact,
      }, [icon('plus', { size: 18 }), el('span', { text: 'Add emergency contact' })]));
    } catch (error) {
      tabContent.appendChild(error instanceof ApiError && error.notAvailable
        ? pendingState({ title: 'Emergency contacts are not available yet' })
        : emptyState({
          icon: 'warning',
          title: 'Could not load contacts',
          text: (error && error.message) || 'Please try again.',
          actionLabel: 'Try again',
          onAction: renderContacts,
        }));
    }
  }

  async function openAddContact() {
    const values = await openFormSheet({
      title: 'Add emergency contact',
      submitText: 'Add',
      intro: 'These are the people who are told first when you raise an SOS.',
      fields: [
        { name: 'name', label: 'Name', type: 'text', required: true },
        { name: 'phone', label: 'Phone number', type: 'tel', placeholder: 'Optional' },
        { name: 'email', label: 'Email', type: 'email', placeholder: 'Optional' },
        { name: 'category', label: 'Relationship', type: 'select', options: CATEGORIES },
        { name: 'priority', label: 'Priority (1 = highest)', type: 'text', inputmode: 'numeric', placeholder: '100' },
        { name: 'notify_push', label: 'Notify by push', type: 'checkbox', value: '1' },
        { name: 'notify_in_app', label: 'Notify in-app', type: 'checkbox', value: '1' },
      ],
      validate: (form) => (form.name ? '' : 'Please enter a name.'),
    });
    if (!values) return;

    try {
      await api.post('/emergency/contacts', {
        name: values.name,
        phone: values.phone || null,
        email: values.email || null,
        category: values.category || 'family',
        priority: values.priority ? parseInt(values.priority, 10) : 100,
        notify_push: values.notify_push === '1',
        notify_in_app: values.notify_in_app === '1',
      });
      toast('Emergency contact added.', { type: 'success' });
      renderContacts();
    } catch (error) {
      toast((error && error.message) || 'Could not add contact.', { type: 'error' });
    }
  }

  async function renderVolunteer() {
    try {
      const { data } = await api.get('/emergency/volunteers');
      const items = (data && data.volunteers) || [];
      const me = (data && data.me) || null;
      state.volunteers = items;
      state.myVolunteer = me;

      if (!me) {
        tabContent.appendChild(emptyState({
          icon: 'people',
          title: 'You are not a responder yet',
          text: 'Register as a volunteer responder to help during emergencies. The administrator verifies every responder before they are called.',
          actionLabel: 'Register as volunteer',
          onAction: openRegisterVolunteer,
        }));
        return;
      }

      tabContent.appendChild(dutyPanel(me));

      // The responders around the person.
      const nearbyCard = el('div', { className: 'card stack stack--sm' });
      nearbyCard.appendChild(el('h2', { className: 'card__title', text: 'The responders around me' }));
      if (!state.position) {
        nearbyCard.appendChild(el('p', {
          className: 'small muted',
          text: 'Your position is needed to show who is around you.',
        }));
      } else {
        try {
          const near = await api.get('/emergency/volunteers/nearby', {
            query: { latitude: state.position.latitude, longitude: state.position.longitude },
          });
          const volunteers = (near.data && near.data.volunteers) || [];
          if (!volunteers.length) {
            nearbyCard.appendChild(el('p', { className: 'small muted', text: 'Nobody is on duty within the radius around you.' }));
          }
          volunteers.forEach((volunteer) => {
            const row = el('div', { className: 'sos-responder', attrs: { 'data-state': 'accepted' } });
            const left = el('div', { className: 'grow' });
            left.appendChild(el('div', { className: 'small strong', text: volunteer.username || 'Responder' }));
            left.appendChild(el('div', {
              className: 'tiny muted',
              text: volunteer.volunteer_type + ' · ' + Math.round(Number(volunteer.distance_meters || 0)) + ' m away · ' + volunteer.direction,
            }));
            row.appendChild(left);
            row.appendChild(el('span', { className: 'sos-responder__state', text: 'On duty' }));
            nearbyCard.appendChild(row);
          });
        } catch (_) {
          nearbyCard.appendChild(el('p', { className: 'small muted', text: 'The list around you could not be loaded.' }));
        }
      }
      tabContent.appendChild(nearbyCard);

      if (!items.length) {
        tabContent.appendChild(emptyState({
          icon: 'people',
          title: 'No verified volunteers yet',
          text: 'Nobody has been verified as a responder yet.',
        }));
        return;
      }
      const list = el('div', { className: 'list' });
      items.forEach((v) => {
        const row = el('div', { className: 'list__item row row--between' });
        const left = el('div', { className: 'grow' });
        left.appendChild(el('div', { className: 'strong', text: v.display_name || v.username || 'Volunteer' }));
        const facts = [
          v.volunteer_type,
          Number(v.reputation_score || 0).toFixed(1) + ' rating',
          (v.total_responses || 0) + ' responses',
          v.is_on_duty ? 'on duty' : 'off duty',
        ];
        if (v.service_area) facts.push(v.service_area);
        left.appendChild(el('div', { className: 'tiny muted', text: facts.join(' · ') }));
        row.appendChild(left);
        list.appendChild(row);
      });
      tabContent.appendChild(list);
    } catch (error) {
      tabContent.appendChild(error instanceof ApiError && error.notAvailable
        ? pendingState({ title: 'Volunteer list is not available yet' })
        : emptyState({
          icon: 'warning',
          title: 'Could not load volunteers',
          text: (error && error.message) || 'Please try again.',
          actionLabel: 'Try again',
          onAction: renderVolunteer,
        }));
    }
  }

  /**
   * The duty panel: the switch that says whether the person can be
   * called, and what they handle.
   */
  function dutyPanel(me) {
    const card = el('div', { className: 'card stack stack--sm' });
    card.appendChild(el('h2', { className: 'card__title', text: 'My duty' }));

    const on = Boolean(me.is_on_duty);
    card.appendChild(el('p', {
      className: 'small',
      text: on
        ? 'You are on duty. When somebody raises an SOS near you, you are called.'
        : 'You are not on duty, so nobody can call you right now.',
    }));

    const actions = el('div', { className: 'row row--tight' });
    actions.appendChild(el('button', {
      className: 'btn ' + (on ? 'btn--ghost' : 'btn--primary'),
      attrs: { type: 'button', 'data-role': 'duty-toggle' },
      text: on ? 'Go off duty' : 'Go on duty',
      onClick: () => setDuty(me, !on),
    }));
    actions.appendChild(el('button', {
      className: 'btn btn--ghost',
      attrs: { type: 'button' },
      text: 'My area and my types',
      onClick: () => editDuty(me),
    }));
    card.appendChild(actions);

    const facts = el('div', { className: 'sos-coverage' });
    facts.appendChild(icon('pin', { size: 16 }));
    const text = el('span', { className: 'grow' });
    const bits = [];
    bits.push(me.service_area ? me.service_area : 'No area set');
    if (me.handled_types && me.handled_types.length) bits.push(me.handled_types.join(', '));
    bits.push(me.is_verified ? 'Verified' : 'Waiting for the administrator');
    text.textContent = bits.join(' · ');
    facts.appendChild(text);
    card.appendChild(facts);

    card.appendChild(el('p', {
      className: 'tiny muted',
      text: 'Only verified responders are called, and only when they are on duty.',
    }));

    return card;
  }

  /** The duty switch. */
  async function setDuty(me, onDuty) {
    try {
      const position = onDuty ? (state.position || await readPosition()) : null;
      await api.post('/emergency/volunteers/duty', {
        is_on_duty: onDuty,
        latitude: position ? position.latitude : null,
        longitude: position ? position.longitude : null,
        service_area: me.service_area || '',
        handled_types: me.handled_types || [],
      });
      toast(onDuty ? 'You are on duty.' : 'You are off duty.', { type: 'success' });
      await renderVolunteer();
    } catch (error) {
      toast((error && error.message) || 'The duty could not be changed.', { type: 'error' });
    }
  }

  /** The area and the kinds of emergency the responder handles. */
  async function editDuty(me) {
    const values = await openFormSheet({
      title: 'Your area and your types',
      submitText: 'Save',
      intro: 'The people who raise an SOS see how far away you are and what you handle.',
      fields: [
        { name: 'service_area', label: 'The area you cover', type: 'text', value: me.service_area || '', placeholder: 'Mogadishu, Ward 3' },
        {
          name: 'handled_types',
          label: 'What you handle (comma separated)',
          type: 'text',
          value: (me.handled_types || []).join(', '),
          placeholder: 'first_aid, transport',
        },
      ],
      validate: () => '',
    });
    if (!values) return;

    const handled = String(values.handled_types || '')
      .split(',')
      .map((entry) => entry.trim())
      .filter((entry) => entry !== '')
      .slice(0, 10);

    try {
      const position = state.position || await readPosition();
      await api.post('/emergency/volunteers/duty', {
        is_on_duty: me.is_on_duty,
        latitude: position ? position.latitude : null,
        longitude: position ? position.longitude : null,
        service_area: values.service_area || '',
        handled_types: handled,
      });
      toast('Your details were saved.', { type: 'success' });
      await renderVolunteer();
    } catch (error) {
      toast((error && error.message) || 'The details could not be saved.', { type: 'error' });
    }
  }

  async function openRegisterVolunteer() {
    const values = await openFormSheet({
      title: 'Register as volunteer responder',
      submitText: 'Register',
      fields: [
        { name: 'volunteer_type', label: 'Volunteer type', type: 'select', options: VOLUNTEER_TYPES },
        { name: 'certification', label: 'Certification (optional)', type: 'text', placeholder: 'e.g. First Aid, CPR' },
        { name: 'max_radius_km', label: 'Max response radius (km)', type: 'text', inputmode: 'numeric', placeholder: '5' },
      ],
      validate: (form) => (form.volunteer_type ? '' : 'Please select a volunteer type.'),
    });
    if (!values) return;

    try {
      await api.post('/emergency/volunteers/register', {
        volunteer_type: values.volunteer_type,
        certification: values.certification || null,
        max_radius_km: values.max_radius_km ? parseInt(values.max_radius_km, 10) : 5,
      });
      toast('Registered as volunteer responder.', { type: 'success' });
      renderVolunteer();
    } catch (error) {
      toast((error && error.message) || 'Could not register.', { type: 'error' });
    }
  }

  /* ================================================================== */
  /* Cards                                                               */
  /* ================================================================== */

  function emergencyCard(item, options = {}) {
    const card = el('div', { className: 'community-card emergency-card' });
    card.onclick = () => openEventDetail(item);

    const top = el('div', { className: 'community-card__top' });
    const author = el('div', { className: 'community-card__publisher' });
    author.appendChild(avatar({ name: item.user_name || item.username || 'User' }, { size: 'sm' }));
    const meta = el('div', { className: 'grow' });
    meta.appendChild(el('div', { className: 'strong', text: item.user_name || item.username || 'Unknown' }));
    meta.appendChild(el('div', { className: 'tiny muted', text: item.event_type + ' · ' + item.status }));
    author.appendChild(meta);
    top.appendChild(author);

    const danger = item.status === 'active' ? ' badge--danger' : '';
    top.appendChild(el('span', {
      className: 'badge badge--outline tiny' + danger,
      text: (item.status || 'active').replace(/\b\w/g, (c) => c.toUpperCase()),
    }));
    card.appendChild(top);

    card.appendChild(el('div', { className: 'community-card__title', text: item.title || 'Emergency' }));
    if (item.description) {
      card.appendChild(el('div', { className: 'community-card__body', text: item.description }));
    }
    if (item.address) {
      card.appendChild(el('div', { className: 'community-card__location', text: item.address }));
    }

    const actions = el('div', { className: 'community-card__actions row row--between' });
    actions.appendChild(el('span', { className: 'tiny muted', text: formatRelative(item.created_at) }));
    if (options.responder) {
      actions.appendChild(iconButton('bell', 'Invite the responders', async () => {
        try {
          await api.post('/emergency/' + item.id + '/responders/invite', {});
          toast('The responders were invited.', { type: 'success' });
        } catch (error) {
          toast((error && error.message) || 'Could not invite the responders.', { type: 'error' });
        }
      }, { className: 'call__button' }));
    } else {
      actions.appendChild(el('button', {
        className: 'btn btn--ghost btn--sm',
        attrs: { type: 'button' },
        text: 'Details',
        onClick: () => openEventDetail(item),
      }));
    }
    card.appendChild(actions);

    return card;
  }

  async function openEventDetail(event) {
    const eventId = event && event.id;
    if (!eventId) return;

    let serverEvent = event;
    try {
      const { data } = await api.get('/emergency/' + eventId);
      serverEvent = (data && data.event) || event;
      if (data && data.voice) state.voice = data.voice;
      if (data && data.ladder) state.ladder = data.ladder;
    } catch (error) {
      if (error instanceof ApiError && error.notFound) {
        toast('This emergency is no longer available.', { type: 'warning' });
        return;
      }
    }

    const body = el('div', { className: 'stack' });
    body.appendChild(el('h2', { className: 'card__title', text: serverEvent.title || 'Emergency' }));
    body.appendChild(el('div', {
      className: 'tiny muted',
      text: (serverEvent.event_type || '') + ' · status: ' + (serverEvent.status || 'active') + ' · ' + formatRelative(serverEvent.created_at),
    }));
    if (serverEvent.description) body.appendChild(el('p', { className: 'prewrap', text: serverEvent.description }));
    if (serverEvent.address) body.appendChild(el('p', { className: 'small muted', text: 'Location: ' + serverEvent.address }));
    if (serverEvent.approximate_location) {
      body.appendChild(el('p', { className: 'small muted', text: 'Around: ' + serverEvent.approximate_location }));
    }

    const latest = state.voice && state.voice.latest;
    if (latest) {
      body.appendChild(el('h3', { className: 'card__title', text: 'The voice' }));
      body.appendChild(el('audio', {
        className: 'sos-voice__player',
        attrs: { controls: 'controls', preload: 'none', src: '/api/v1/media/' + latest.media_id + '/file' },
      }));
    }

    const actions = [];
    if (serverEvent.is_owner) {
      actions.unshift({
        label: 'Add details',
        onClick: async () => {
          await openDetailsSheet(serverEvent);
          return true;
        },
      });
      actions.unshift({
        label: 'Cancel SOS',
        danger: true,
        onClick: async () => {
          await cancelSos(serverEvent);
          return true;
        },
      });
    } else {
      actions.unshift({
        label: 'I am on my way',
        onClick: async () => {
          await acknowledge(serverEvent, 'en_route');
          return true;
        },
      });
    }

    await openSheet({ title: 'Emergency details', body, actions });
  }

  /* ================================================================== */
  /* Helpers                                                             */
  /* ================================================================== */

  function typeOptions() {
    if (state.types.length) {
      return state.types.map((type) => ({ value: type.type_key, label: type.label }));
    }
    return [
      { value: 'other', label: 'Other emergency' },
      { value: 'medical', label: 'Medical emergency' },
      { value: 'security', label: 'Security or assault' },
    ];
  }

  /** The time since the alarm went out. */
  function elapsed(createdAt) {
    const started = Date.parse(String(createdAt || '').replace(' ', 'T') + 'Z');
    const seconds = Number.isNaN(started) ? 0 : Math.max(0, Math.floor((Date.now() - started) / 1000));
    const minutes = Math.floor(seconds / 60);
    return String(minutes).padStart(2, '0') + ':' + String(seconds % 60).padStart(2, '0');
  }

  /** Keep the timer of the running emergency ticking. */
  function startClock() {
    if (state.clockTimer) clearInterval(state.clockTimer);
    state.clockTimer = setInterval(() => {
      const node = liveArea.querySelector('[data-role="timer"]');
      if (!node || !state.event) {
        return;
      }
      node.textContent = elapsed(state.event.created_at);
    }, 1000);
  }

  /**
   * Read the position once and remember it. When the phone will not say
   * where it is, the screen says so instead of sending a wrong place.
   */
  async function readPosition() {
    const position = await currentPosition();
    state.position = position;
    state.positionState = position ? 'ok' : 'unavailable';
    return position;
  }

  function currentPosition() {
    return new Promise((resolve) => {
      if (!navigator.geolocation) {
        resolve(null);
        return;
      }
      navigator.geolocation.getCurrentPosition(
        (position) => resolve({
          latitude: position.coords.latitude,
          longitude: position.coords.longitude,
          accuracy: Math.round(position.coords.accuracy || 0),
        }),
        () => resolve(null),
        { enableHighAccuracy: true, timeout: 10000, maximumAge: 30000 },
      );
    });
  }

  /* ------------------------------------------------------------------ */
  /* Boot                                                                */
  /* ------------------------------------------------------------------ */
  ctx.setHeader({ title: 'Emergency help', hidden: true });

  const boot = async () => {
    try {
      const { data } = await api.get('/emergency/types');
      state.types = (data && data.types) || [];
    } catch (_) {
      state.types = [];
    }
    try {
      const { data } = await api.get('/emergency/contacts');
      state.contacts = (data && data.contacts) || [];
    } catch (_) {
      state.contacts = [];
    }
    try {
      const { data } = await api.get('/groups', { query: { limit: 20 } });
      state.groups = (data && data.items) || [];
    } catch (_) {
      state.groups = [];
    }

    // The position is read once and kept: the alert must not wait for the
    // phone to answer.
    await readPosition();
    await Promise.all([loadCoverage(), loadDirectory()]);

    paintLiveArea();
    await renderTab();

    // A responder who opens the alert of somebody else.
    if (state.viewingEventId) {
      state.event = { id: state.viewingEventId, is_owner: false };
      await refreshEvent(state.viewingEventId);
      startPolling(true);
    }
  };

  const cleanup = () => {
    stopPolling();
    if (state.clockTimer) clearInterval(state.clockTimer);
    if (state.recorderTimer) clearInterval(state.recorderTimer);
    if (state.recorder) {
      try { state.recorder.stop(); } catch (_) { /* ignore */ }
    }
    if (state.undoTimer) clearTimeout(state.undoTimer);
  };

  activeCleanup = cleanup;

  boot();

  return root;
}

/** The cleanup of the view that is on the screen. */
let activeCleanup = null;

export function cleanup() {
  if (activeCleanup) {
    activeCleanup();
    activeCleanup = null;
  }
}
