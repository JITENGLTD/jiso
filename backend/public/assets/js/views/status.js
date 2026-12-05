/**
 * Status (stories) - WhatsApp-style story viewer and composer.
 *
 * Features:
 *  - Story rings at the top of the feed (unseen first)
 *  - Full-screen story viewer with progress bars
 *  - Tap left/right to navigate, hold to pause
 *  - Emoji reactions, direct replies, mentions
 *  - Granular privacy controls
 *  - Status composer with text, image, video
 */

import { api, ApiError } from '../api.js';
import { mediaKind, resolveMediaUrl } from '../media.js';
import { currentUserId, hasFeature } from '../store.js';
import { createStoryViewer, openReply, TEXT_MAX_LINES } from './storyViewer.js';
import {
  avatar, clear, el, emptyState, formatRelative, icon, iconButton,
  mount, openFormSheet, openSheet, pendingState, shieldButton, toast,
} from '../ui.js';

/** Background colors for text statuses. */
const BACKGROUNDS = [
  '#128C7E', '#E15564', '#4CAF50', '#FF9800', '#9C27B0', '#3F51B5',
  '#009688', '#FF5722', '#795548', '#607D8B', '#E91E63', '#00BCD4',
];

export function render(ctx) {
  const root = el('div', { className: 'view__inner stack' });

  /* ------------------------------------------------------------------ */
  /* Header                                                             */
  /* ------------------------------------------------------------------ */
  const header = el('div', { className: 'row row--between' });
  header.appendChild(el('h1', { className: 'grow', text: 'Status' }));
  const addButton = el('button', {
    className: 'btn btn--primary',
    attrs: { type: 'button' },
    onClick: openComposer,
  }, [icon('plus', { size: 18 }), el('span', { text: 'Add status' })]);
  header.appendChild(addButton);
  root.appendChild(header);

  const info = el('p', { className: 'small muted' }, [
    el('span', { text: 'Statuses disappear after 24 hours. ' }),
    shieldButton('status', { size: 'sm' }),
    el('span', { text: ' Status posts are not end-to-end encrypted.' }),
  ]);
  root.appendChild(info);

  /* ------------------------------------------------------------------ */
  /* Story rings strip (top)                                            */
  /* ------------------------------------------------------------------ */
  const stripLabel = el('div', { className: 'row', attrs: { style: 'font-size:12px;color:#666;margin-bottom:8px' }, text: 'Recent updates' });
  root.appendChild(stripLabel);

  const strip = el('div', { className: 'status-strip' });
  root.appendChild(strip);

  /* ------------------------------------------------------------------ */
  /* Status list (bottom)                                               */
  /* ------------------------------------------------------------------ */
  const body = el('div', { className: 'status-list' });
  root.appendChild(body);

  let items = [];

  /* ------------------------------------------------------------------ */
  /* Story viewer (full-screen overlay)                                 */
  /* ------------------------------------------------------------------ */
  /* The viewer lives in its own module, so the profile of a person can
     play the statuses of that person in exactly the same way. */
  const viewer = createStoryViewer({
    loadStories: loadStories,
    onChanged: () => load(),
  });

  /* ------------------------------------------------------------------ */
  /* Data loading                                                       */
  /* ------------------------------------------------------------------ */

  /**
   * The picture of a status in a list.
   *
   * @param {HTMLElement} container
   * @param {array} media
   * @returns {boolean} true when a picture was put into the container
   */
  function mediaThumbnail(container, media) {
    const picture = (media || []).find((item) => mediaKind(item) === 'image');
    if (!picture) return false;
    const image = el('img', { attrs: { alt: '', loading: 'lazy' } });
    container.appendChild(image);
    resolveMediaUrl(picture.id).then((url) => { image.src = url; }).catch(() => { image.remove(); });
    return true;
  }

  async function loadStories() {
    let stories = [];
    try {
      const { data } = await api.get('/statuses/story/me');
      stories = (data && data.story) || [];
    } catch (_) {
      stories = [];
    }
    viewer.setStories(stories);
    return stories;
  }

  async function load() {
    clear(strip);
    clear(body);

    try {
      const { data } = await api.get('/statuses');
      items = (data && data.items) || [];
    } catch (error) {
      if (error instanceof ApiError && error.notAvailable) {
        body.appendChild(pendingState({
          title: 'Statuses are not available yet',
          text: 'The status feature has not been released on this server.',
        }));
        return;
      }
      body.appendChild(emptyState({
        icon: 'warning',
        title: 'Could not load statuses',
        text: (error && error.message) || 'Please try again.',
        actionLabel: 'Try again',
        onAction: load,
      }));
      return;
    }

    // Build story groups: group by author, order unseen first.
    const byAuthor = new Map();
    items.forEach((item) => {
      const authorId = item.user_id;
      if (!byAuthor.has(authorId)) {
        byAuthor.set(authorId, {
          author: item.author,
          statuses: [],
          seen: false,
        });
      }
      byAuthor.get(authorId).statuses.push(item);
      // Mark unseen if viewer hasn't viewed this specific status
      // (we don't have per-status view info in feed, so treat all as unseen)
    });

    const storyEntries = Array.from(byAuthor.values());
    storyEntries.sort((a, b) => {
      const aLatest = Math.max(...a.statuses.map(s => new Date(s.created_at).getTime()));
      const bLatest = Math.max(...b.statuses.map(s => new Date(s.created_at).getTime()));
      return bLatest - aLatest;
    });

    // My own status comes first: the wireframe puts it at the top of the
    // strip so the "Add" button is always one tap away.
    const myId = currentUserId();
    const myEntry = myId > 0 ? storyEntries.find((entry) => Number(entry.author.id) === myId) : null;
    if (!myEntry) {
      const addRing = el('div', { className: 'story-ring' });
      addRing.setAttribute('role', 'button');
      addRing.setAttribute('tabindex', '0');
      addRing.setAttribute('aria-label', 'Add your own status');
      const addInner = el('div', { className: 'story-ring__inner story-ring__inner--add' });
      addInner.appendChild(icon('plus', { size: 20 }));
      addRing.appendChild(addInner);
      addRing.appendChild(el('div', { className: 'story-ring__name', text: 'My status' }));
      addRing.appendChild(el('div', { className: 'story-ring__hint', text: 'Add' }));
      const openAdd = (e) => { e.stopPropagation(); openComposer(); };
      addRing.addEventListener('click', openAdd);
      addRing.addEventListener('keydown', (e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); openAdd(e); } });
      strip.appendChild(addRing);
    }

    // Paint story rings strip
    storyEntries.forEach((entry, idx) => {
      const ring = el('div', { className: 'story-ring' });
      ring.onclick = (e) => { e.stopPropagation(); viewer.setStories(storyEntries); viewer.open(idx); };

      const latest = entry.statuses[0];
      const media = latest.media || [];
      const inner = el('div', { className: 'story-ring__inner' });
      if (!mediaThumbnail(inner, media)) {
        inner.appendChild(avatar({ name: entry.author.name || entry.author.username }, { size: 'sm' }));
      }
      ring.appendChild(inner);
      const isMine = Number(entry.author.id) === myId;
      ring.appendChild(el('div', {
        className: 'story-ring__name',
        text: isMine ? 'My status' : (entry.author.name || entry.author.username || 'You'),
      }));

      strip.appendChild(ring);
    });

    // Paint list
    if (!items.length) {
      body.appendChild(emptyState({
        icon: 'status',
        title: 'No statuses yet',
        text: 'When people you follow post a status it shows up here.',
        actionLabel: hasFeature('status.text') || hasFeature('status.image') ? 'Add your own status' : null,
        onAction: openComposer,
      }));
      return;
    }

    items.forEach((entry) => {
      const user = entry.author || {};
      const card = el('div', { className: 'status-card' });
      card.onclick = () => {
        // Find which story group this belongs to
        viewer.setStories(storyEntries);
        const si = storyEntries.findIndex(se => se.author.id === entry.user_id);
        if (si < 0) return;
        // The card stands for one status, so that status is the one that is
        // opened - not the newest one of the same person.
        const statuses = storyEntries[si].statuses || [];
        const statusAt = statuses.findIndex(st => Number(st.id) === Number(entry.id));
        viewer.open(si, statusAt >= 0 ? statusAt : 0);
      };

      const author = el('div', { className: 'status-card__author' });
      author.appendChild(avatar({ name: user.name || user.username || '?', avatar_url: null }, { size: 'sm' }));
      const names = el('div', { className: 'grow' });
      names.appendChild(el('div', { className: 'strong', text: user.name || user.username || 'Unknown' }));
      const meta = el('div', { className: 'tiny muted' });
      meta.appendChild(el('span', { text: formatRelative(entry.created_at) }));
      // The notice of the edit.
      if (entry.edited) {
        meta.appendChild(el('span', { className: 'post__edited', text: ' · Edited' }));
      }
      names.appendChild(meta);
      author.appendChild(names);
      card.appendChild(author);

      if (entry.body) {
        card.appendChild(el('div', { className: 'status-card__body', text: entry.body }));
      }
      if (entry.caption) {
        card.appendChild(el('div', { className: 'status-card__caption', text: entry.caption }));
      }

      const mediaItems = entry.media || [];
      mediaItems.forEach((m) => {
        const kind = mediaKind(m);
        const mediaEl = el('div', { className: 'status-card__media' });
        if (kind === 'image') {
          const image = el('img', { attrs: { alt: '', loading: 'lazy' } });
          mediaEl.appendChild(image);
          resolveMediaUrl(m.id).then((url) => { image.src = url; }).catch(() => {
            mediaEl.appendChild(el('span', { className: 'small muted', text: 'The picture could not be loaded.' }));
          });
        } else if (kind === 'video') {
          const video = el('video', { attrs: { controls: 'controls', playsinline: '', preload: 'metadata' }, className: 'status-video' });
          mediaEl.appendChild(video);
          resolveMediaUrl(m.id).then((url) => { video.src = url; }).catch(() => {
            mediaEl.appendChild(el('span', { className: 'small muted', text: 'The video could not be loaded.' }));
          });
        } else if (kind === 'audio') {
          const audio = el('audio', { className: 'story-player', attrs: { controls: 'controls', preload: 'metadata' } });
          mediaEl.appendChild(audio);
          resolveMediaUrl(m.id).then((url) => { audio.src = url; }).catch(() => {
            mediaEl.appendChild(el('span', { className: 'small muted', text: 'The sound could not be loaded.' }));
          });
        }
        card.appendChild(mediaEl);
      });

      const actions = el('div', { className: 'status-card__actions' });
      actions.appendChild(el('span', { className: 'tiny muted', text: (entry.view_count || 0) + ' views' }));
      actions.appendChild(el('span', { className: 'tiny muted', text: '·' }));
      actions.appendChild(el('button', {
        className: 'btn btn--sm btn--ghost',
        attrs: { type: 'button', 'aria-label': 'Reply to this status' },
        onClick: (e) => { e.stopPropagation(); openReply(entry); },
      }, [icon('reply', { size: 15 }), el('span', { text: 'Reply' })]));
      // The author of a status may correct it.
      if (entry.is_owner) {
        actions.appendChild(el('button', {
          className: 'btn btn--sm btn--ghost',
          attrs: { type: 'button', 'aria-label': 'Edit this status' },
          onClick: (e) => { e.stopPropagation(); openStatusEditor(entry); },
        }, [icon('edit', { size: 15 }), el('span', { text: 'Edit' })]));
      }
      card.appendChild(actions);

      body.appendChild(card);
    });
  }

  /* ------------------------------------------------------------------ */
  /* Correcting a status                                                 */
  /* ------------------------------------------------------------------ */

  /**
   * Correct a status of the reader.
   *
   * The text and the audience can be changed. The notice of the edit is
   * added by the server when the text really changes.
   */
  async function openStatusEditor(entry) {
    const values = await openFormSheet({
      title: 'Edit the status',
      submitText: 'Save',
      fields: [
        { name: 'body', label: 'The status', type: 'textarea', rows: 3, value: entry.body || '' },
        { name: 'caption', label: 'Caption', type: 'text', value: entry.caption || '' },
        {
          name: 'privacy_mode',
          label: 'Who can see it',
          type: 'select',
          value: entry.privacy_mode || 'contacts',
          options: [
            { value: 'everyone', label: 'Everyone' },
            { value: 'contacts', label: 'My contacts' },
            { value: 'friends', label: 'My friends' },
            { value: 'friends_except', label: 'My friends except the list' },
            { value: 'only_share_with', label: 'Only the people I choose' },
            { value: 'nobody', label: 'Nobody' },
          ],
        },
      ],
      validate: (form) => (form.body ? '' : 'The status cannot be empty.'),
    });
    if (!values) return;

    try {
      await api.patch('/statuses/' + entry.id, {
        body: values.body,
        caption: values.caption || '',
        privacy_mode: values.privacy_mode,
      });
      toast('The status was saved.', { type: 'success' });
      load();
    } catch (error) {
      toast((error && error.message) || 'The status could not be saved.', { type: 'error' });
    }
  }

  /* ------------------------------------------------------------------ */
  /* The files of a status                                                */
  /* ------------------------------------------------------------------ */

  /** The biggest text a status may carry. */
  const BODY_MAX = 700;

  /** Ask the person for a file. Resolves with the file, or null. */
  function pickFile(accept) {
    return new Promise((resolve) => {
      const input = el('input', { attrs: { type: 'file', accept, style: 'display:none' } });
      input.addEventListener('change', () => {
        const file = input.files && input.files[0];
        input.remove();
        resolve(file || null);
      });
      document.body.appendChild(input);
      input.click();
    });
  }

  /** Upload a file and return the media the server made of it. */
  async function uploadFile(file) {
    const { data } = await api.upload('/media', file);
    return data && data.media ? data.media : data;
  }

  /** Record a short sound. Resolves with the file, or null. */
  function recordSound() {
    return new Promise((resolve) => {
      if (!navigator.mediaDevices || !window.MediaRecorder) {
        toast('Recording is not supported in this browser.', { type: 'error' });
        resolve(null);
        return;
      }
      let stream = null;
      let recorder = null;
      navigator.mediaDevices.getUserMedia({ audio: true }).then((s) => {
        stream = s;
        const chunks = [];
        recorder = new MediaRecorder(s);
        recorder.ondataavailable = (event) => { if (event.data.size) chunks.push(event.data); };
        recorder.onstop = () => {
          stream.getTracks().forEach((track) => track.stop());
          const blob = new Blob(chunks, { type: (recorder && recorder.mimeType) || 'audio/webm' });
          resolve(new File([blob], 'recording.webm', { type: blob.type }));
        };
        recorder.start();
        toast('Recording - tap Stop to finish.', {
          actionLabel: 'Stop',
          onAction: () => { if (recorder && recorder.state === 'recording') recorder.stop(); },
          timeout: 20000,
        });
        setTimeout(() => { if (recorder && recorder.state === 'recording') recorder.stop(); }, 15000);
      }).catch(() => {
        toast('The microphone could not be started.', { type: 'error' });
        resolve(null);
      });
    });
  }

  /* ------------------------------------------------------------------ */
  /* Composer                                                           */
  /* ------------------------------------------------------------------ */
  /**
   * The composer of a status.
   *
   * A status is a text, a picture, a video or a recording. A picture can
   * carry a recording of its own.
   */
  async function openComposer() {
    const kinds = [];
    if (hasFeature('status.text')) kinds.push({ value: 'text', label: 'Text' });
    if (hasFeature('status.image')) kinds.push({ value: 'image', label: 'Photo' });
    if (hasFeature('status.video')) kinds.push({ value: 'video', label: 'Video' });
    if (hasFeature('status.gif')) kinds.push({ value: 'gif', label: 'GIF' });
    if (hasFeature('status.voice')) kinds.push({ value: 'voice', label: 'Voice' });
    if (!kinds.length) {
      toast('Posting a status is not available on your account.', { type: 'error' });
      return;
    }

    const privacyModes = [
      { value: 'contacts', label: 'My Friends' },
      { value: 'everyone', label: 'Everyone' },
      { value: 'nobody', label: 'Only Share With...' },
    ];

    const draft = {
      type: kinds[0].value,
      mediaId: null,
      soundId: null,
      body: '',
      background: BACKGROUNDS[0],
      privacy: 'contacts',
    };

    const body = el('div', { className: 'stack' });

    /* The kind of the status */
    const kindRow = el('div', { className: 'row row--wrap' });
    const paintKinds = () => {
      clear(kindRow);
      kinds.forEach((kind) => {
        kindRow.appendChild(el('button', {
          className: 'chip' + (draft.type === kind.value ? ' chip--accent' : ''),
          attrs: { type: 'button', 'data-kind': kind.value },
          text: kind.label,
          onClick: () => {
            draft.type = kind.value;
            draft.mediaId = null;
            draft.soundId = null;
            paintKinds();
            paintMedia();
          },
        }));
      });
    };
    body.appendChild(el('div', { className: 'field__label', text: 'What do you want to post?' }));
    body.appendChild(kindRow);
    paintKinds();

    /* The picture, the video or the recording */
    const mediaBox = el('div', { className: 'stack' });
    body.appendChild(mediaBox);

    const paintMedia = () => {
      clear(mediaBox);
      if (draft.type === 'text') {
        mediaBox.appendChild(el('p', {
          className: 'small muted',
          text: 'A text status fills the screen. The text is written as big as it fits.',
        }));
        return;
      }
      if (draft.type === 'voice') {
        mediaBox.appendChild(el('button', {
          className: 'btn btn--ghost',
          attrs: { type: 'button' },
          text: draft.mediaId ? 'Record again' : 'Record a voice status',
          onClick: async () => {
            const file = await recordSound();
            if (!file) return;
            try {
              const media = await uploadFile(file);
              draft.mediaId = Number(media.id);
              paintMedia();
            } catch (error) {
              toast((error && error.message) || 'The recording could not be uploaded.', { type: 'error' });
            }
          },
        }));
        if (draft.mediaId) {
          mediaBox.appendChild(el('p', { className: 'small muted', text: 'The recording is ready.' }));
        }
        return;
      }

      // A picture or a video.
      mediaBox.appendChild(el('button', {
        className: 'btn btn--ghost',
        attrs: { type: 'button' },
        text: draft.mediaId
          ? 'Choose another file'
          : (draft.type === 'video' ? 'Choose a video' : 'Choose a picture'),
        onClick: async () => {
          const accept = draft.type === 'video' ? 'video/*' : 'image/*';
          const file = await pickFile(accept);
          if (!file) return;
          try {
            const media = await uploadFile(file);
            draft.mediaId = Number(media.id);
            draft.soundId = null;
            paintMedia();
          } catch (error) {
            toast((error && error.message) || 'The file could not be uploaded.', { type: 'error' });
          }
        },
      }));
      if (!draft.mediaId) return;
      mediaBox.appendChild(el('p', { className: 'small muted', text: 'The file is ready.' }));

      // A picture can carry a recording of its own.
      mediaBox.appendChild(el('button', {
        className: 'btn btn--ghost btn--sm',
        attrs: { type: 'button' },
        text: draft.soundId ? 'Replace the sound of this status' : 'Add a sound to this status',
        onClick: async () => {
          const file = await recordSound();
          if (!file) return;
          try {
            const media = await uploadFile(file);
            draft.soundId = Number(media.id);
            paintMedia();
          } catch (error) {
            toast((error && error.message) || 'The recording could not be uploaded.', { type: 'error' });
          }
        },
      }));
    };
    paintMedia();

    /* The text */
    const textArea = el('textarea', {
      className: 'input',
      attrs: {
        rows: '3',
        maxlength: String(BODY_MAX),
        placeholder: draft.type === 'text' ? 'What is happening?' : 'A caption for your status (optional)',
      },
    });
    const counter = el('div', { className: 'tiny muted' });
    const paintCounter = () => {
      const length = textArea.value.length;
      counter.textContent = length + ' / ' + BODY_MAX + ' characters';
      counter.className = length > BODY_MAX - 40 ? 'tiny muted story-counter--warn' : 'tiny muted';
    };
    textArea.addEventListener('input', paintCounter);
    body.appendChild(el('div', { className: 'field__label', text: 'Text' }));
    body.appendChild(textArea);
    body.appendChild(counter);
    body.appendChild(el('p', {
      className: 'tiny muted',
      text: 'A status shows ' + TEXT_MAX_LINES + ' lines at a time. A longer text is opened with "Show more".',
    }));
    paintCounter();

    /* The background of a text status */
    const colourRow = el('div', { className: 'row row--wrap' });
    const paintColours = () => {
      clear(colourRow);
      BACKGROUNDS.forEach((colour) => {
        colourRow.appendChild(el('button', {
          className: 'swatch' + (draft.background === colour ? ' swatch--on' : ''),
          attrs: { type: 'button', 'aria-label': 'Background ' + colour, title: colour },
          style: { background: colour },
          onClick: () => { draft.background = colour; paintColours(); },
        }));
      });
    };
    paintColours();
    body.appendChild(el('div', { className: 'field__label', text: 'Background' }));
    body.appendChild(colourRow);

    /* The privacy */
    const privacySelect = el('select', { className: 'input' });
    privacyModes.forEach((mode) => {
      privacySelect.appendChild(el('option', { attrs: { value: mode.value }, text: mode.label }));
    });
    privacySelect.addEventListener('change', () => { draft.privacy = privacySelect.value; });
    body.appendChild(el('div', { className: 'field__label', text: 'Who can see it?' }));
    body.appendChild(privacySelect);

    let posting = false;
    await openSheet({
      title: 'Add a status',
      body,
      actions: [
        {
          label: 'Post status',
          icon: 'send',
          onClick: async () => {
            if (posting) return false;
            const text = textArea.value.trim();
            if (draft.type === 'text' && !text) {
              toast('Write something first.', { type: 'error' });
              return false;
            }
            if (draft.type !== 'text' && !draft.mediaId) {
              toast('Choose a file first.', { type: 'error' });
              return false;
            }
            posting = true;
            try {
              const payload = {
                type: draft.type,
                body: text || undefined,
                background: draft.background || undefined,
                privacy_mode: draft.privacy || 'contacts',
              };
              const mediaIds = [];
              if (draft.mediaId) mediaIds.push(draft.mediaId);
              if (draft.soundId) mediaIds.push(draft.soundId);
              if (mediaIds.length) payload.media_ids = mediaIds;
              await api.post('/statuses', payload);
              toast('Status posted.', { type: 'success' });
              load();
              return true;
            } catch (error) {
              if (error instanceof ApiError && error.notAvailable) {
                toast('Posting a status is not available yet.', { type: 'error' });
              } else {
                toast((error && error.message) || 'The status could not be posted.', { type: 'error' });
              }
              posting = false;
              return false;
            }
          },
        },
        { label: 'Cancel', value: null },
      ],
    });
  }

  ctx.setHeader({ title: 'Status', hidden: true });
  load();
  return root;
}
