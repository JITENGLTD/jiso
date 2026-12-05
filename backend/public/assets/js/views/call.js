/**
 * Call screen: 1-on-1 WebRTC calls over the signalling API.
 *
 * The screen degrades gracefully: when the rooms endpoints are not released
 * yet it shows a clear "not available yet" state instead of failing.
 *
 * Two roles share this screen:
 *   - the caller waits until the other side has joined the room and then
 *     sends the offer;
 *   - the callee waits for that offer and answers it.
 *
 * Only one side offers, so the two peers never argue over the session.
 *
 * The sound
 *   The voice of the other side is played by a separate <audio> element
 *   and not by the <video> element: a video element that carries no
 *   picture is muted by the browser, so the person would be seen but not
 *   heard. The video element therefore stays silent and the audio element
 *   carries the voice.
 *
 * The speaker
 *   The person chooses where the sound comes from (the loudspeaker of the
 *   phone, the earpiece or a headset) with the speaker button in the head
 *   of the call. Browsers that allow it change the output device right
 *   away; the others show what has to be done on the phone itself.
 */

import { api, ApiError } from '../api.js';
import { hasFeature } from '../store.js';
import { clear, el, icon, iconButton, openSheet, pendingState, shieldButton, toast } from '../ui.js';

/** Where the chosen speaker is remembered. */
const SINK_KEY = 'jiso.call.sink';

export function render(ctx) {
  const root = el('div', { className: 'call' });
  const code = ctx.params.code;
  const role = String(ctx.params.role || '').toLowerCase() === 'callee' ? 'callee' : 'caller';

  const stage = el('div', { className: 'call__stage' });
  const localVideo = el('video', { className: 'call__video call__video--local', attrs: { autoplay: 'true', muted: 'true', playsinline: 'true' } });
  const remoteVideo = el('video', { className: 'call__video', attrs: { autoplay: 'true', muted: 'true', playsinline: 'true' } });
  const remoteAudio = el('audio', { className: 'call__audio', attrs: { autoplay: 'true' } });
  const overlay = el('div', { className: 'call__overlay' });
  const controls = el('div', { className: 'call__controls' });

  // The hint that asks for a tap when the browser holds the sound back.
  const soundHint = el('button', {
    className: 'call__sound',
    attrs: { type: 'button' },
    onClick: () => enableSound(),
  }, [icon('volume', { size: 16 }), el('span', { text: 'Tap for sound' })]);
  soundHint.classList.add('hidden');

  stage.appendChild(remoteVideo);
  stage.appendChild(remoteAudio);
  stage.appendChild(localVideo);
  stage.appendChild(soundHint);
  stage.appendChild(overlay);

  const state = {
    pc: null,
    localStream: null,
    pollTimer: null,
    stateTimer: null,
    lastSignalId: 0,
    muted: false,
    cameraOff: false,
    sharing: false,
    ended: false,
    offered: false,
    peerJoined: false,
    connected: false,
    sinkId: '',
    soundBlocked: false,
  };

  /** The number of the last attempt to play the sound. */
  let soundAttempt = 0;

  /* ------------------------------------------------------------------ */
  /* The overlay                                                         */
  /* ------------------------------------------------------------------ */

  function paintOverlay(text, sub) {
    clear(overlay);
    overlay.appendChild(el('div', { className: 'call__status' }, [
      el('div', { className: 'call__avatar' }, icon('phone', { size: 26 })),
      el('div', { className: 'strong', text: text }),
      sub ? el('div', { className: 'small muted', text: sub }) : null,
    ]));
    overlay.classList.remove('hidden');
  }

  /**
   * The overlay is only in the way once the call is there: as soon as the
   * two sides are connected it goes away, so that the video or the shared
   * screen is seen without anything on top of it.
   */
  function hideOverlay() {
    overlay.classList.add('hidden');
    clear(overlay);
  }

  /* ------------------------------------------------------------------ */
  /* The sound                                                           */
  /* ------------------------------------------------------------------ */

  /**
   * The voice of the other side.
   *
   * The stream is split: the picture stays on the video element and the
   * voice goes to the audio element, which is the only way to be sure that
   * the person is heard.
   */
  function attachRemoteAudio(stream) {
    let audioStream = stream;
    try {
      const tracks = typeof stream.getAudioTracks === 'function' ? stream.getAudioTracks() : [];
      if (tracks.length) audioStream = new MediaStream(tracks);
    } catch (_) {
      audioStream = stream;
    }
    remoteAudio.srcObject = audioStream;
    enableSound();
  }

  /**
   * Play the voice.
   *
   * The picture element stays silent: the voice is played by the audio
   * element, so the person is not heard twice.
   *
   * A browser that does not allow a page to make noise on its own holds
   * the sound back until the person touches the screen. The hint asks for
   * that tap; the picture element keeps the voice as a backup in the
   * meantime, so the person is never left without sound.
   *
   * @returns {Promise<void>}
   */
  function enableSound() {
    if (!remoteAudio.srcObject) return Promise.resolve();
    // Every attempt carries a number. Only the newest attempt has the
    // floor: an older promise that settles late must not undo what the
    // newest one has already achieved.
    const token = ++soundAttempt;
    // The picture element never speaks: the voice belongs to the audio
    // element alone, so the person is not heard twice.
    remoteVideo.muted = true;
    let attempt;
    try {
      attempt = remoteAudio.play();
    } catch (_) {
      attempt = null;
    }
    if (!attempt || typeof attempt.then !== 'function') {
      soundHint.classList.remove('hidden');
      return Promise.resolve();
    }
    return attempt.then(() => {
      if (token !== soundAttempt) return;
      remoteVideo.muted = true;
      soundHint.classList.add('hidden');
    }).catch((error) => {
      if (token !== soundAttempt) return;
      // The browser holds the sound back until the person touches the
      // screen: the hint asks for that tap, and the tap plays the voice.
      state.soundBlocked = true;
      soundHint.classList.remove('hidden');
      if (window.console && typeof window.console.info === 'function') {
        window.console.info('[call] the sound is held back:', error && error.name);
      }
    });
  }

  /* ------------------------------------------------------------------ */
  /* The speaker                                                         */
  /* ------------------------------------------------------------------ */

  /** The outputs this browser knows about. */
  async function listOutputs() {
    if (!navigator.mediaDevices || !navigator.mediaDevices.enumerateDevices) return [];
    try {
      const devices = await navigator.mediaDevices.enumerateDevices();
      return devices
        .filter((device) => device.kind === 'audiooutput')
        .map((device, index) => ({
          deviceId: device.deviceId,
          label: device.label || ('Speaker ' + (index + 1)),
        }));
    } catch (_) {
      return [];
    }
  }

  /** Send the sound to one output. */
  async function selectOutput(deviceId, label) {
    try {
      if (typeof remoteAudio.setSinkId === 'function') await remoteAudio.setSinkId(deviceId);
      if (typeof remoteVideo.setSinkId === 'function') await remoteVideo.setSinkId(deviceId);
      state.sinkId = deviceId || '';
      try { window.localStorage.setItem(SINK_KEY, state.sinkId); } catch (_) { /* private mode */ }
      toast('The sound now goes to ' + (label || 'the default speaker'), { type: 'success' });
    } catch (_) {
      toast('The speaker could not be changed.', { type: 'error' });
    }
  }

  /** The sheet that lets the person choose where the sound comes from. */
  async function openSpeakerPicker() {
    const supported = typeof remoteAudio.setSinkId === 'function';

    if (!supported) {
      await openSheet({
        title: 'Choose the speaker',
        body: 'This browser does not let the page pick the audio output. The phone chooses the route: use the system settings to switch between the loudspeaker, the earpiece and a headset.',
        actions: [{ label: 'Close', value: null }],
      });
      return;
    }

    const outputs = await listOutputs();
    const actions = [
      {
        group: 'Where the sound comes from',
        label: 'The default speaker',
        hint: 'The loudspeaker of the phone',
        icon: 'speaker',
        onClick: () => selectOutput('', 'the default speaker'),
      },
    ];

    outputs.forEach((output, index) => {
      const label = output.label || ('Speaker ' + (index + 1));
      const lower = label.toLowerCase();
      let hint = 'Output ' + (index + 1);
      if (lower.includes('head') || lower.includes('headset') || lower.includes('earphone') || lower.includes('bluetooth')) {
        hint = 'A headset';
      } else if (lower.includes('earpiece') || lower.includes('receiver')) {
        hint = 'The earpiece of the phone';
      } else if (lower.includes('speaker') || lower.includes('loudspeaker')) {
        hint = 'The loudspeaker of the phone';
      }
      actions.push({
        group: 'Where the sound comes from',
        label: label,
        hint: hint,
        icon: hint === 'A headset' ? 'headset' : 'speaker',
        onClick: () => selectOutput(output.deviceId, label),
      });
    });

    actions.push({ label: 'Close', value: null });

    await openSheet({ title: 'Choose the speaker', actions });
  }

  /** The speaker that was chosen the last time. */
  function savedSink() {
    try { return window.localStorage.getItem(SINK_KEY) || ''; } catch (_) { return ''; }
  }

  /* ------------------------------------------------------------------ */
  /* The controls                                                        */
  /* ------------------------------------------------------------------ */

  /**
   * A button of the call.
   *
   * The colour says what the button is doing: red when the microphone or
   * the camera is off, green while the screen is shared.
   */
  function callButton(iconName, label, onClick, tone) {
    const button = iconButton(iconName, label, onClick, {
      className: 'call__button' + (tone ? ' call__button--' + tone : ''),
    });
    button.setAttribute('aria-pressed', tone === 'on' ? 'true' : 'false');
    return button;
  }

  function paintControls() {
    clear(controls);
    controls.appendChild(callButton(
      state.muted ? 'mic-off' : 'mic',
      state.muted ? 'Unmute' : 'Mute',
      toggleMute,
      state.muted ? 'off' : ''
    ));
    if (hasFeature('calls.video')) {
      controls.appendChild(callButton(
        state.cameraOff ? 'video-off' : 'video',
        state.cameraOff ? 'Turn the camera on' : 'Turn the camera off',
        toggleCamera,
        state.cameraOff ? 'off' : ''
      ));
    }
    if (hasFeature('calls.screen_share')) {
      controls.appendChild(callButton(
        'screen-share',
        state.sharing ? 'Stop sharing your screen' : 'Share your screen',
        shareScreen,
        state.sharing ? 'on' : ''
      ));
    }
    const end = el('button', {
      className: 'btn btn--danger call__button call__button--end',
      attrs: { type: 'button', 'aria-label': 'End the call' },
      text: 'End call',
      onClick: endCall,
    });
    controls.appendChild(end);
  }

  function toggleMute() {
    if (!state.localStream) return;
    state.muted = !state.muted;
    state.localStream.getAudioTracks().forEach((track) => { track.enabled = !state.muted; });
    paintControls();
  }

  function toggleCamera() {
    if (!state.localStream) return;
    state.cameraOff = !state.cameraOff;
    state.localStream.getVideoTracks().forEach((track) => { track.enabled = !state.cameraOff; });
    paintControls();
  }

  async function shareScreen() {
    if (state.sharing) {
      // The person stops the sharing: the camera takes the place again.
      const sender = state.pc && state.pc.getSenders().find((item) => item.track && item.track.kind === 'video');
      const camera = state.localStream && state.localStream.getVideoTracks()[0];
      if (sender && camera) await sender.replaceTrack(camera);
      state.sharing = false;
      paintControls();
      return;
    }
    if (!navigator.mediaDevices || !navigator.mediaDevices.getDisplayMedia) {
      toast('Screen sharing is not supported in this browser.', { type: 'error' });
      return;
    }
    try {
      const stream = await navigator.mediaDevices.getDisplayMedia({ video: true });
      const track = stream.getVideoTracks()[0];
      if (!state.pc) return;
      const sender = state.pc.getSenders().find((item) => item.track && item.track.kind === 'video');
      if (sender) await sender.replaceTrack(track);
      state.sharing = true;
      paintControls();
      track.addEventListener('ended', () => {
        state.sharing = false;
        paintControls();
      });
      toast('You are sharing your screen.', { type: 'success' });
    } catch (_) {
      toast('The screen could not be shared.', { type: 'error' });
    }
  }

  async function sendSignal(type, payload) {
    try {
      await api.post('/rooms/' + encodeURIComponent(code) + '/signal', { type, payload });
    } catch (error) {
      if (error instanceof ApiError && error.notAvailable) return;
      // eslint-disable-next-line no-console
      console.warn('[call] signal failed', error);
    }
  }

  async function pollSignals() {
    if (state.ended) return;
    try {
      const { data } = await api.get('/rooms/' + encodeURIComponent(code) + '/signals', {
        query: { since_id: state.lastSignalId || undefined },
      });
      const items = (data && data.items) || [];
      for (const signal of items) {
        state.lastSignalId = Number(signal.id) || state.lastSignalId;
        await handleSignal(signal);
      }
    } catch (error) {
      if (error instanceof ApiError && error.notAvailable) {
        state.ended = true;
        clear(stage);
        stage.appendChild(pendingState({
          title: 'Calls are not available yet',
          text: 'The calling service has not been released on this server.',
        }));
        return;
      }
    }
    if (!state.ended) {
      state.pollTimer = setTimeout(pollSignals, 2000);
    }
  }

  /**
   * The state of the room.
   *
   * It tells the caller when the other side has joined (the offer may go
   * out then) and it tells both sides when the call is over.
   */
  async function pollRoom() {
    if (state.ended) return;
    try {
      const { data } = await api.get('/rooms/' + encodeURIComponent(code));
      const room = data || {};

      if (room.status === 'ended') {
        const reason = room.end_reason || '';
        if (reason === 'declined') {
          paintOverlay('The call was refused', 'The other side did not take the call.');
        } else {
          paintOverlay('The call ended', 'The other side hung up.');
        }
        state.ended = true;
        if (state.stateTimer) clearTimeout(state.stateTimer);
        setTimeout(() => { window.location.href = '/chats'; }, 2200);
        return;
      }

      // The other side has joined: the caller may send the offer now.
      if (!state.peerJoined && room.peer_id) {
        state.peerJoined = true;
        if (role === 'caller') {
          paintOverlay('Connecting…', 'The other side picked up.');
          await sendOffer();
        }
      }
    } catch (_) {
      // The room may be gone already; the signals poll keeps the call alive.
    }
    if (!state.ended) {
      state.stateTimer = setTimeout(pollRoom, 2000);
    }
  }

  async function handleSignal(signal) {
    const type = signal.type;
    const payload = signal.payload || {};
    if (!state.pc) return;

    if (type === 'offer') {
      const description = payload.sdp && typeof payload.sdp === 'object'
        ? payload.sdp
        : payload;
      await state.pc.setRemoteDescription(new RTCSessionDescription({
        type: description.type || 'offer',
        sdp: description.sdp || '',
      }));
      const answer = await state.pc.createAnswer();
      await state.pc.setLocalDescription(answer);
      await sendSignal('answer', { type: answer.type, sdp: answer.sdp });
    } else if (type === 'answer') {
      const description = payload.sdp && typeof payload.sdp === 'object'
        ? payload.sdp
        : payload;
      await state.pc.setRemoteDescription(new RTCSessionDescription({
        type: description.type || 'answer',
        sdp: description.sdp || '',
      }));
    } else if (type === 'ice' || type === 'candidate') {
      const candidate = payload.candidate && typeof payload.candidate === 'object'
        ? payload.candidate
        : payload;
      try {
        await state.pc.addIceCandidate(new RTCIceCandidate(candidate));
      } catch (_) { /* ignore late candidates */ }
    } else if (type === 'end' || type === 'bye') {
      endCall(false);
    }
  }

  /**
   * The offer. Only the caller sends it, and only once the other side is in
   * the room: a signal for a peer that is not there yet is refused.
   */
  async function sendOffer() {
    if (state.offered || !state.pc) return;
    state.offered = true;
    try {
      const offer = await state.pc.createOffer();
      await state.pc.setLocalDescription(offer);
      await sendSignal('offer', { type: offer.type, sdp: offer.sdp });
    } catch (error) {
      state.offered = false;
      // eslint-disable-next-line no-console
      console.warn('[call] the offer could not be sent', error);
    }
  }

  /**
   * The microphone and the camera.
   *
   * When the camera is not allowed the microphone is asked for on its own:
   * a phone that refuses the camera must still let the other side hear.
   */
  async function openLocalMedia() {
    const wantsVideo = hasFeature('calls.video');
    try {
      state.localStream = await navigator.mediaDevices.getUserMedia({
        video: wantsVideo,
        audio: true,
      });
    } catch (_) {
      if (!wantsVideo) {
        state.localStream = null;
        return;
      }
      try {
        state.localStream = await navigator.mediaDevices.getUserMedia({
          video: false,
          audio: true,
        });
        state.cameraOff = true;
      } catch (_) {
        state.localStream = null;
      }
    }
    if (!state.localStream) return;
    localVideo.srcObject = state.localStream;
  }

  async function setupPeer() {
    let iceConfig = {};
    try {
      const { data } = await api.get('/ice-config');
      iceConfig = data || {};
    } catch (_) {
      iceConfig = {};
    }

    const servers = iceConfig.iceServers || iceConfig.ice_servers || iceConfig.servers
      || [{ urls: 'stun:stun.l.google.com:19302' }];

    const pc = new RTCPeerConnection({ iceServers: servers });
    state.pc = pc;

    pc.addEventListener('icecandidate', (event) => {
      if (event.candidate) {
        const candidate = event.candidate.toJSON ? event.candidate.toJSON() : event.candidate;
        sendSignal('candidate', candidate);
      }
    });
    pc.addEventListener('track', (event) => {
      const stream = (event.streams && event.streams[0]) || new MediaStream([event.track]);
      remoteVideo.srcObject = stream;
      // The picture element stays silent: the voice is played by the
      // audio element, otherwise a browser that sees no picture in the
      // video element keeps the sound back.
      remoteVideo.muted = true;
      attachRemoteAudio(stream);
      if (state.connected) hideOverlay();
    });
    pc.addEventListener('connectionstatechange', () => {
      if (pc.connectionState === 'connected') {
        state.connected = true;
        // The call is there: the overlay goes away and the picture or the
        // shared screen is seen without anything on top of it.
        hideOverlay();
      }
      if (pc.connectionState === 'failed') {
        paintOverlay('The call failed', 'There is no route between the two phones.');
      }
      if (pc.connectionState === 'disconnected') {
        paintOverlay('The other side dropped off', 'The connection was lost.');
      }
    });

    await openLocalMedia();

    if (state.localStream) {
      state.localStream.getTracks().forEach((track) => pc.addTrack(track, state.localStream));
    } else {
      paintOverlay('No camera or microphone', 'The other side can watch, but nobody can hear.');
    }

    // The speaker that was chosen the last time.
    const sink = savedSink();
    if (sink && typeof remoteAudio.setSinkId === 'function') {
      try {
        await remoteAudio.setSinkId(sink);
        state.sinkId = sink;
      } catch (_) { /* the device may be gone */ }
    }
  }

  async function endCall(notifyServer = true) {
    if (state.ended) return;
    state.ended = true;
    if (state.pollTimer) clearTimeout(state.pollTimer);
    if (state.stateTimer) clearTimeout(state.stateTimer);
    if (state.pc) {
      state.pc.getSenders().forEach((sender) => { try { sender.track && sender.track.stop(); } catch (_) { /* ignore */ } });
      state.pc.close();
      state.pc = null;
    }
    if (state.localStream) {
      state.localStream.getTracks().forEach((track) => track.stop());
      state.localStream = null;
    }
    if (notifyServer) {
      // The other side is told that the call is over.
      try { await sendSignal('bye', { reason: 'hangup' }); } catch (_) { /* the room may be gone */ }
      try {
        await api.post('/rooms/' + encodeURIComponent(code) + '/end', { reason: 'hangup' });
      } catch (_) { /* the room may already be gone */ }
    }
    window.location.href = '/chats';
  }

  async function start() {
    paintOverlay(role === 'callee' ? 'Joining the call…' : 'Calling…', role === 'callee' ? 'Setting up the call.' : 'Waiting for the other side to pick up.');
    paintControls();
    try {
      await api.post('/rooms/' + encodeURIComponent(code) + '/join', {});
    } catch (error) {
      if (error instanceof ApiError && error.notAvailable) {
        clear(stage);
        stage.appendChild(pendingState({
          title: 'Calls are not available yet',
          text: 'The calling service has not been released on this server.',
        }));
        clear(controls);
        controls.appendChild(el('button', {
          className: 'btn btn--danger btn--block',
          attrs: { type: 'button' },
          text: 'Leave',
          onClick: () => { window.location.href = '/chats'; },
        }));
        return;
      }
      toast((error && error.message) || 'The call could not be joined.', { type: 'error' });
    }

    if (typeof RTCPeerConnection === 'undefined') {
      paintOverlay('Calls are not supported here', 'This browser cannot make WebRTC calls.');
      return;
    }
    try {
      await setupPeer();
    } catch (error) {
      // eslint-disable-next-line no-console
      console.error('[call] setup failed', error);
      paintOverlay('The call could not be set up', (error && error.message) || '');
    }
    pollSignals();
    pollRoom();
  }

  const cleanup = () => {
    state.ended = true;
    if (state.pollTimer) clearTimeout(state.pollTimer);
    if (state.stateTimer) clearTimeout(state.stateTimer);
    if (state.pc) {
      state.pc.getSenders().forEach((sender) => { try { sender.track && sender.track.stop(); } catch (_) { /* ignore */ } });
      state.pc.close();
    }
    if (state.localStream) state.localStream.getTracks().forEach((track) => track.stop());
  };

  /* --- the head of the call ----------------------------------------- */
  const head = el('div', { className: 'call__head' }, [
    el('div', { className: 'grow' }, [
      el('h1', { style: { 'font-size': '1.05rem', margin: '0' }, text: 'Call' }),
      el('div', { className: 'tiny muted', text: 'Room ' + String(code || '').slice(0, 8) }),
    ]),
  ]);
  const headActions = el('div', { className: 'call__head-actions' });
  headActions.appendChild(iconButton('speaker', 'Choose the speaker', openSpeakerPicker, { className: 'call__button' }));
  headActions.appendChild(shieldButton('call', { size: 'sm' }));
  head.appendChild(headActions);

  root.appendChild(head);
  root.appendChild(stage);
  root.appendChild(controls);

  ctx.setHeader({ hidden: true });
  start();
  return root;
}
