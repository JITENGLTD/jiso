/**
 * The full screen story viewer.
 *
 * The viewer is used in two places: the Status page, where it plays the
 * stories of the people you follow, and the profile of a person, where it
 * plays the statuses that person published. It behaves the same in both
 * places: tap left and right to walk through the story, hold to pause, and
 * the text is written as big as it fits.
 *
 * The module owns the overlay, the progress bars, the zoom of the pictures
 * and the timer that moves on by itself.
 *
 *   const viewer = createStoryViewer({ loadStories });
 *   viewer.setStories(stories);
 *   viewer.open(0, 0);
 */

import { api } from '../api.js';
import { mediaKind, resolveMediaUrl } from '../media.js';
import { avatar, clear, el, icon, iconButton, openFormSheet, openSheet, toast } from '../ui.js';

/** WhatsApp-style emoji reaction set. */
const REACTIONS = ['❤️', '😂', '😮', '😢', '😡', '🎉'];

/** The smallest size a text may have and still be read. */
const TEXT_MIN_SIZE = 15;
/** The biggest size that still looks balanced on the screen. */
const TEXT_MAX_SIZE = 42;
/** How many lines the status shows before it has to be opened. */
export const TEXT_MAX_LINES = 10;

  /* ------------------------------------------------------------------ */
/* The post a status was shared from                                   */
/* ------------------------------------------------------------------ */

export async function openSharedPost(postId) {
  try {
    const { data } = await api.get('/posts/' + Number(postId));
    const post = (data && data.post) ? data.post : data;
    const author = post.author || {};
    const body = el('div', { className: 'stack' });
    body.appendChild(el('div', {
      className: 'small muted',
      text: 'By ' + (author.name || author.username || 'a member'),
    }));
    if (post.body) body.appendChild(el('div', { className: 'prewrap small', text: post.body }));
    await openSheet({ title: 'Shared post', body });
  } catch (error) {
    toast((error && error.message) || 'The post could not be opened.', { type: 'error' });
  }
}

/* ------------------------------------------------------------------ */
/* Reactions and replies                                               */
/* ------------------------------------------------------------------ */

export async function openReactionPicker(status) {
  const rows = el('div', { className: 'stack' });
  REACTIONS.forEach((emoji) => {
    const btn = el('button', {
      className: 'btn btn--ghost btn--sm',
      attrs: { type: 'button' },
      text: emoji,
      onClick: async () => {
        try {
          await api.post('/statuses/' + status.id + '/react', { emoji });
          toast('Reaction added.', { type: 'success' });
          openSheet({ title: 'Reactions', body: await buildReactionsList(status.id) });
        } catch (error) {
          toast((error && error.message) || 'Could not add reaction.', { type: 'error' });
        }
      },
    });
    rows.appendChild(btn);
  });
  await openSheet({ title: 'React', body: rows });
}

async function buildReactionsList(statusId) {
  try {
    const { data } = await api.get('/statuses/' + statusId + '/reactions');
    const reactions = (data && data.reactions) || [];
    const list = el('div', { className: 'list' });
    reactions.forEach((r) => {
      const row = el('div', { className: 'list__item' });
      row.appendChild(el('span', { className: 'strong', text: r.emoji }));
      row.appendChild(el('span', { className: 'grow', text: r.count + ' reactions' }));
      list.appendChild(row);
    });
    return list;
  } catch (_) {
    return el('div', { className: 'muted small', text: 'Could not load reactions.' });
  }
}

export async function openReply(status) {
  const values = await openFormSheet({
    title: 'Reply to ' + ((status.author && (status.author.name || status.author.username)) || 'the status'),
    submitText: 'Send',
    fields: [
      { name: 'body', label: 'Message', type: 'textarea', placeholder: 'Write a reply…' },
    ],
  });
  if (!values) return;

  try {
    await api.post('/statuses/' + status.id + '/reply', { body: values.body });
    toast('Reply sent.', { type: 'success' });
  } catch (error) {
    toast((error && error.message) || 'Could not send reply.', { type: 'error' });
  }
}

/**
 * Build a story viewer.
 *
 * @param {object} options
 * @param {() => Promise<Array>} [options.loadStories] the stories to play
 * @param {() => void} [options.onChanged] called when the list should be reloaded
 */
export function createStoryViewer(options = {}) {
  const loadStories = typeof options.loadStories === 'function' ? options.loadStories : async () => [];
  const onChanged = typeof options.onChanged === 'function' ? options.onChanged : () => {};

  let viewerIndex = 0;
  let viewerStoryIndex = 0;
  let viewerStories = [];
  let animationFrame = null;
  let startTime = 0;
  let paused = false;
  let pausedAt = 0;

  const viewerOverlay = ensureOverlay();

  /* ------------------------------------------------------------------ */
  /* Opening and closing                                                */
  /* ------------------------------------------------------------------ */

  /** Replace the stories the viewer walks through. */
  function setStories(stories) {
    viewerStories = Array.isArray(stories) ? stories : [];
  }

  /**
   * Open the viewer.
   *
   * @param {number} storyIndex which person
   * @param {number} statusIndex which status of that person
   */
  async function open(storyIndex = 0, statusIndex = 0) {
    try {
      if (viewerStories.length === 0) {
        await loadStories();
      }
      viewerStoryIndex = storyIndex;
      viewerIndex = Math.max(0, statusIndex);
      renderViewer();
      if (!viewerOverlay) return;
      activeViewer = { close };
      viewerOverlay.style.display = 'flex';
      startCurrentStory();
    } catch (error) {
      // A story that cannot be shown must not break the page it was opened
      // from.
      console.error('[story] the viewer could not be opened', error);
    }
  }

  function close() {
    stopCurrentStory();
    if (viewerOverlay) viewerOverlay.style.display = 'none';
    if (activeViewer && activeViewer.close === close) activeViewer = null;
  }

  /** Take this viewer out of the way. */
  function destroy() {
    close();
  }

  /* ------------------------------------------------------------------ */
  /* The text of a status                                                */
  /* ------------------------------------------------------------------ */

  /**
   * Fit the text of a status into the panel.
   *
   * The size follows the amount of text: a short status is written big, a
   * long one smaller. The size never falls below the smallest readable one
   * and never rises above the biggest one that still looks balanced.
   *
   * @returns {boolean} true when the text did not fit and was cut
   */
  function fitText(body, panel, fitOptions = {}) {
    const maxSize = fitOptions.max || TEXT_MAX_SIZE;
    const minSize = fitOptions.min || TEXT_MIN_SIZE;
    const maxLines = fitOptions.lines || TEXT_MAX_LINES;
    const style = window.getComputedStyle(panel);
    const available = panel.clientHeight
      - (parseFloat(style.paddingTop) || 0)
      - (parseFloat(style.paddingBottom) || 0);
    if (available <= 0) return false;

    const fits = (size) => {
      // The cut is lifted while measuring, so the real height of the text
      // is measured and not the height of the cut text.
      body.classList.remove('is-clamped');
      body.style.fontSize = size + 'px';
      const lineHeight = size * 1.25;
      const budget = Math.min(available, maxLines * lineHeight);
      return body.scrollHeight <= budget + 1;
    };

    if (!fits(minSize)) {
      // Even the smallest size does not fit in the lines: the text is cut.
      body.style.fontSize = minSize + 'px';
    } else {
      let low = minSize;
      let high = maxSize;
      // The biggest size that still fits.
      for (let i = 0; i < 9; i += 1) {
        const middle = (low + high) / 2;
        if (fits(middle)) low = middle; else high = middle;
      }
      body.style.fontSize = Math.round(low) + 'px';
    }

    // Is the text still longer than the lines? The measurement is done
    // with the cut lifted, because a cut text reports the height of the
    // cut and not the height of the whole text.
    const cut = !fits(parseFloat(body.style.fontSize));

    body.style.setProperty('--story-lines', String(maxLines));
    body.classList.add('is-clamped');
    return cut;
  }

  /* ------------------------------------------------------------------ */
  /* The zoom of a picture                                               */
  /* ------------------------------------------------------------------ */

  /* ------------------------------------------------------------------ */
  /* Painting the viewer                                                 */
  /* ------------------------------------------------------------------ */

  function renderViewer() {
    clear(viewerOverlay);
    const story = viewerStories[viewerStoryIndex];
    if (!story) return;

    const status = story.statuses[viewerIndex];
    if (!status) return;

    resetZoom();

    const isOwner = status.is_owner;
    const now = Date.now();
    const expiresAt = new Date(status.expires_at).getTime();
    const remaining = Math.max(0, expiresAt - now);

    /* Header bar */
    const headerBar = el('div', { className: 'story-header' });
    const left = el('div', { className: 'story-header__left' });
    left.appendChild(avatar({
      name: (status.author && (status.author.name || status.author.username)) || 'Status',
      avatar_url: null,
    }, { size: 'sm' }));
    left.appendChild(el('div', { className: 'grow', children: [
      el('div', { className: 'strong', text: (status.author && (status.author.name || status.author.username)) || 'Status' }),
      el('div', { className: 'tiny muted', text: remaining > 0 ? 'Expires in ' + formatRemaining(remaining) : 'Expired' }),
    ] }));
    headerBar.appendChild(left);

    const right = el('div', { className: 'story-header__right' });
    // The close button sits in the header, where it can be reached. As a
    // free-floating element it fell behind the footer of the viewer.
    const closeBtn = el('button', {
      className: 'btn btn--ghost btn--sm story-close',
      attrs: { type: 'button', 'aria-label': 'Close' },
      onClick: close,
    }, [icon('close', { size: 20 })]);
    right.appendChild(closeBtn);
    if (!isOwner) {
      right.appendChild(iconButton('more', 'More options', () => showStatusMenu(status), { size: 20 }));
    }
    headerBar.appendChild(right);
    viewerOverlay.appendChild(headerBar);

    /* Progress strip */
    const progressStrip = el('div', { className: 'story-progress' });
    story.statuses.forEach((s, si) => {
      const bar = el('div', { className: 'story-progress__bar' + (si < viewerIndex ? ' story-progress__bar--done' : si === viewerIndex ? ' story-progress__bar--active' : '') });
      progressStrip.appendChild(bar);
    });
    viewerOverlay.appendChild(progressStrip);

    /* Media / content */
    const content = el('div', { className: 'story-content' });
    const mediaItems = status.media || [];
    const picture = mediaItems.find((item) => mediaKind(item) === 'image');
    const movie = mediaItems.find((item) => mediaKind(item) === 'video');
    const sound = mediaItems.find((item) => mediaKind(item) === 'audio');

    if (picture || movie) {
      // The picture or the video fills the whole screen.
      const stage = el('div', { className: 'story-stage' });
      if (picture) {
        const image = el('img', {
          className: 'story-image',
          attrs: { alt: status.caption || 'Status picture' },
        });
        stage.appendChild(image);
        zoomTarget = image;
        resolveMediaUrl(picture.id).then((url) => { image.src = url; }).catch(() => {
          image.replaceWith(el('div', { className: 'story-missing', text: 'The picture could not be loaded.' }));
        });
      }
      if (movie) {
        const video = el('video', {
          className: 'story-video',
          attrs: { controls: 'controls', playsinline: '', preload: 'metadata' },
        });
        stage.appendChild(video);
        resolveMediaUrl(movie.id).then((url) => {
          video.src = url;
          video.play().catch(() => { /* the browser may refuse to play it */ });
        }).catch(() => {
          video.replaceWith(el('div', { className: 'story-missing', text: 'The video could not be loaded.' }));
        });
      }
      content.appendChild(stage);

      // A picture can carry a recording of its own.
      if (sound) {
        const track = el('div', { className: 'story-track' });
        const audio = el('audio', {
          className: 'story-player',
          attrs: { controls: 'controls', preload: 'metadata' },
        });
        track.appendChild(el('span', { className: 'story-track__label', text: 'Sound of this status' }));
        track.appendChild(audio);
        content.appendChild(track);
        resolveMediaUrl(sound.id).then((url) => { audio.src = url; }).catch(() => {
          track.replaceWith(el('div', { className: 'story-missing', text: 'The sound could not be loaded.' }));
        });
      }
    } else if (sound) {
      // A status that is only a sound.
      const panel = el('div', { className: 'story-audio' });
      panel.appendChild(icon('wave', { size: 56 }));
      panel.appendChild(el('div', { className: 'small', text: 'Voice status' }));
      const audio = el('audio', {
        className: 'story-player',
        attrs: { controls: 'controls', preload: 'metadata' },
      });
      panel.appendChild(audio);
      content.appendChild(panel);
      resolveMediaUrl(sound.id).then((url) => {
        audio.src = url;
        audio.play().catch(() => { /* the browser may refuse to play it */ });
      }).catch(() => {
        panel.replaceWith(el('div', { className: 'story-missing', text: 'The sound could not be loaded.' }));
      });
    } else {
      // A text status: the panel takes the whole screen and the text is
      // written as big as it fits.
      const textPanel = el('div', {
        className: 'story-text',
        attrs: { style: 'background:' + (status.background || '#128C7E') },
      });
      const textBody = el('div', { className: 'story-text__body', text: status.body || '' });
      textPanel.appendChild(textBody);
      // A status that was shared from a post links back to the post.
      if (Number(status.shared_post_id || 0) > 0) {
        textPanel.appendChild(el('button', {
          className: 'story-openpost',
          attrs: { type: 'button' },
          text: 'Open the shared post',
          onClick: (event) => { event.stopPropagation(); openSharedPost(status.shared_post_id); },
        }));
      }
      content.appendChild(textPanel);

      // The size can only be measured when the panel is on the screen.
      requestAnimationFrame(() => {
        const cut = fitText(textBody, textPanel);
        if (!cut) return;
        const more = el('button', {
          className: 'story-more',
          attrs: { type: 'button' },
          text: 'Show more',
          onClick: (event) => {
            event.stopPropagation();
            const openState = textBody.classList.toggle('is-open');
            more.textContent = openState ? 'Show less' : 'Show more';
          },
        });
        textPanel.appendChild(more);
      });
    }

    /* Caption */
    if (status.caption && (picture || movie || sound)) {
      content.appendChild(el('div', { className: 'story-caption', text: status.caption }));
    }

    viewerOverlay.appendChild(content);

    /* Footer: views, reactions, reply */
    const footer = el('div', { className: 'story-footer' });

    const views = el('div', { className: 'story-footer__views', text: (status.view_count || 0) + ' views' });
    footer.appendChild(views);

    const actions = el('div', { className: 'story-footer__actions' });

    // Reaction button
    const reactBtn = el('button', {
      className: 'btn btn--ghost btn--sm',
      attrs: { type: 'button', 'aria-label': 'React' },
      onClick: (e) => { e.stopPropagation(); openReactionPicker(status); },
    }, [el('span', { text: '💬' })]);
    actions.appendChild(reactBtn);

    // Reply button
    const replyBtn = el('button', {
      className: 'btn btn--ghost btn--sm',
      attrs: { type: 'button', 'aria-label': 'Reply' },
      onClick: (e) => { e.stopPropagation(); openReply(status); },
    }, [icon('send', { size: 18 })]);
    actions.appendChild(replyBtn);

    footer.appendChild(actions);
    viewerOverlay.appendChild(footer);

    /* Tap zones for navigation */
    const tapLeft = el('div', { className: 'story-tap story-tap--left' });
    const tapRight = el('div', { className: 'story-tap story-tap--right' });
    const tapCenter = el('div', { className: 'story-tap story-tap--center' });

    // A tap with two fingers belongs to the zoom, not to the story.
    tapLeft.onclick = (e) => { e.stopPropagation(); if (e.touches && e.touches.length > 1) return; prevStory(); };
    tapRight.onclick = (e) => { e.stopPropagation(); if (e.touches && e.touches.length > 1) return; nextStory(); };
    tapCenter.onclick = (e) => { e.stopPropagation(); if (e.touches && e.touches.length > 1) return; togglePause(); };

    viewerOverlay.appendChild(tapLeft);
    viewerOverlay.appendChild(tapRight);
    viewerOverlay.appendChild(tapCenter);
  }

  function formatRemaining(ms) {
    const min = Math.floor(ms / 60000);
    const sec = Math.floor((ms % 60000) / 1000);
    return min > 0 ? min + 'm ' + sec + 's' : sec + 's';
  }

  /* ------------------------------------------------------------------ */
  /* The timer                                                           */
  /* ------------------------------------------------------------------ */

  function startCurrentStory() {
    stopCurrentStory();
    const story = viewerStories[viewerStoryIndex];
    if (!story) return;
    const status = story.statuses[viewerIndex];
    if (!status) return;

    const expiresAt = new Date(status.expires_at).getTime();
    const now = Date.now();
    const remaining = Math.max(0, expiresAt - now);

    // Auto-advance based on media type or 5 seconds for text
    const mediaItems = status.media || [];
    let duration = 5000;
    if (mediaItems.length > 0) {
      const mime = mediaItems[0].mime_type || '';
      if (mime.startsWith('video/') && mediaItems[0].duration_ms) {
        duration = mediaItems[0].duration_ms;
      } else if (mime.startsWith('image/')) {
        duration = 5000;
      }
    }

    paused = false;
    startTime = Date.now();
    pausedAt = 0;

    animationFrame = requestAnimationFrame(function loop() {
      if (paused) {
        animationFrame = requestAnimationFrame(loop);
        return;
      }
      const elapsed = Date.now() - startTime;
      if (elapsed >= duration) {
        nextStory();
        return;
      }
      animationFrame = requestAnimationFrame(loop);
    });
  }

  function stopCurrentStory() {
    if (animationFrame) {
      cancelAnimationFrame(animationFrame);
      animationFrame = null;
    }
    paused = false;
  }

  function togglePause() {
    paused = !paused;
    if (!paused) {
      startTime = Date.now() - (Date.now() - startTime - pausedAt);
    } else {
      pausedAt = Date.now() - startTime;
    }
  }

  function nextStory() {
    stopCurrentStory();
    const story = viewerStories[viewerStoryIndex];
    if (!story) return;
    if (viewerIndex + 1 < story.statuses.length) {
      viewerIndex++;
    } else if (viewerStoryIndex + 1 < viewerStories.length) {
      viewerStoryIndex++;
      viewerIndex = 0;
    } else {
      close();
      return;
    }
    renderViewer();
    startCurrentStory();
  }

  function prevStory() {
    stopCurrentStory();
    if (viewerIndex > 0) {
      viewerIndex--;
    } else if (viewerStoryIndex > 0) {
      viewerStoryIndex--;
      viewerIndex = viewerStories[viewerStoryIndex].statuses.length - 1;
    }
    renderViewer();
    startCurrentStory();
  }

  /* ------------------------------------------------------------------ */
  /* The menu of a status                                                */
  /* ------------------------------------------------------------------ */

  async function showStatusMenu(status) {
    const authorName = (status.author && (status.author.name || status.author.username)) || 'this person';
    const actions = [
      { label: 'Mute ' + authorName, onClick: async () => {
        try {
          await api.post('/statuses/mute', { user_id: status.user_id });
          toast('Muted.', { type: 'success' });
          close();
          onChanged();
        } catch (error) {
          toast((error && error.message) || 'Could not mute.', { type: 'error' });
        }
      } },
      { label: 'Report', danger: true, onClick: async () => {
        const note = await openFormSheet({
          title: 'Report status',
          submitText: 'Send report',
          fields: [{ name: 'reason', label: 'Reason', type: 'select', options: [
            { value: 'spam', label: 'Spam' },
            { value: 'scam', label: 'Scam or fraud' },
            { value: 'harassment', label: 'Harassment or bullying' },
            { value: 'hate', label: 'Hate speech' },
            { value: 'nudity', label: 'Nudity or sexual content' },
            { value: 'violence', label: 'Violence or threats' },
            { value: 'child_safety', label: 'Child safety' },
            { value: 'illegal', label: 'Illegal goods or services' },
            { value: 'other', label: 'Something else' },
          ] }],
          validate: (form) => (form.reason ? '' : 'Please select a reason.'),
        });
        if (!note) return;
        try {
          await api.post('/statuses/' + status.id + '/report', { reason: note.reason, note: note.note || '' });
          toast('Report sent.', { type: 'success' });
          close();
        } catch (error) {
          toast((error && error.message) || 'Could not send report.', { type: 'error' });
        }
      } },
      { label: 'Cancel', value: null },
    ];

    await openSheet({ title: 'Options', actions });
  }

  /* ------------------------------------------------------------------ */
  /* The overlay element                                                 */
  /* ------------------------------------------------------------------ */

  return { open, close, destroy, setStories };
}

/* The overlay is one for the whole application: the Status page and the
   profile of a person both play their stories in it. */
let sharedOverlay = null;
/** The viewer that is on the screen, so the escape key can close it. */
let activeViewer = null;
let escapeInstalled = false;

/** The overlay of the viewer, made the first time it is needed. */
function ensureOverlay() {
  if (sharedOverlay) return sharedOverlay;

  sharedOverlay = el('div', {
    className: 'story-viewer',
    attrs: { style: 'display:none' },
    onclick: (e) => { if (e.target === sharedOverlay && activeViewer) activeViewer.close(); },
  });
  // The zoom of a picture. The handlers sit on the whole viewer, because the
  // tap zones lie above the picture.
  sharedOverlay.addEventListener('touchstart', onTouchStart, { passive: true });
  sharedOverlay.addEventListener('touchmove', onTouchMove, { passive: false });
  sharedOverlay.addEventListener('touchend', onTouchEnd, { passive: true });
  sharedOverlay.addEventListener('wheel', onWheel, { passive: false });
  sharedOverlay.addEventListener('dblclick', onDoubleClick);
  document.body.appendChild(sharedOverlay);

  if (!escapeInstalled) {
    escapeInstalled = true;
    document.addEventListener('keydown', (event) => {
      if (event.key === 'Escape' && activeViewer) activeViewer.close();
    });
  }

  return sharedOverlay;
}

/* The zoom handlers sit on the overlay, so they live outside the viewer
   that owns it. */
let zoomTarget = null;
let zoomScale = 1;
let zoomX = 0;
let zoomY = 0;
let zoomStartDistance = 0;
let zoomStartScale = 1;
let zoomLastX = 0;
let zoomLastY = 0;

function applyZoom() {
  if (!zoomTarget) return;
  zoomTarget.style.transform =
    'translate(' + Math.round(zoomX) + 'px, ' + Math.round(zoomY) + 'px) scale(' + zoomScale + ')';
}

function resetZoom() {
  zoomTarget = null;
  zoomScale = 1;
  zoomX = 0;
  zoomY = 0;
  zoomStartDistance = 0;
  applyZoom();
}

function touchDistance(touches) {
  const dx = touches[0].clientX - touches[1].clientX;
  const dy = touches[0].clientY - touches[1].clientY;
  return Math.sqrt(dx * dx + dy * dy);
}

/**
 * Two fingers zoom the picture, one finger moves it while it is zoomed.
 * A double tap and the wheel of the mouse do the same.
 */
function onTouchStart(event) {
  if (!zoomTarget) return;
  if (event.touches.length === 2) {
    zoomStartDistance = touchDistance(event.touches);
    zoomStartScale = zoomScale;
  } else if (event.touches.length === 1 && zoomScale > 1) {
    zoomLastX = event.touches[0].clientX;
    zoomLastY = event.touches[0].clientY;
  }
}

function onTouchMove(event) {
  if (!zoomTarget) return;
  if (event.touches.length === 2 && zoomStartDistance > 0) {
    event.preventDefault();
    const factor = touchDistance(event.touches) / zoomStartDistance;
    zoomScale = Math.min(4, Math.max(1, zoomStartScale * factor));
    if (zoomScale <= 1) {
      zoomX = 0;
      zoomY = 0;
    }
    applyZoom();
    return;
  }
  if (event.touches.length === 1 && zoomScale > 1) {
    event.preventDefault();
    zoomX += event.touches[0].clientX - zoomLastX;
    zoomY += event.touches[0].clientY - zoomLastY;
    zoomLastX = event.touches[0].clientX;
    zoomLastY = event.touches[0].clientY;
    applyZoom();
  }
}

function onTouchEnd(event) {
  if (!zoomTarget) return;
  zoomStartDistance = 0;
  if (event.touches.length === 0 && zoomScale <= 1.02) {
    zoomScale = 1;
    zoomX = 0;
    zoomY = 0;
    applyZoom();
  }
}

function onWheel(event) {
  if (!zoomTarget) return;
  if (!event.ctrlKey && !event.metaKey) return;
  event.preventDefault();
  zoomScale = Math.min(4, Math.max(1, zoomScale * (event.deltaY < 0 ? 1.15 : 0.87)));
  if (zoomScale <= 1) {
    zoomX = 0;
    zoomY = 0;
  }
  applyZoom();
}

function onDoubleClick(event) {
  if (!zoomTarget) return;
  event.preventDefault();
  zoomScale = zoomScale > 1.05 ? 1 : 2.5;
  if (zoomScale === 1) {
    zoomX = 0;
    zoomY = 0;
  }
  applyZoom();
}
