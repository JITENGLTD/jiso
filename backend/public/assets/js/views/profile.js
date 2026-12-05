/**
 * Profile and settings: appearance, privacy, notifications and the account
 * actions.
 */

import { api, ApiError } from '../api.js';
import { navigate } from '../router.js';
import {
  applyTheme,
  clearSession,
  currentUser,
  featureInfo,
  getSetting,
  hasFeature,
  isAdmin,
  setSetting,
  store,
} from '../store.js';
import {
  avatar,
  clear,
  el,
  emptyState,
  formatRelative,
  icon,
  mount,
  openEncryptionSheet,
  openFormSheet,
  openSheet,
  pendingState,
  toast,
  verificationBadge,
} from '../ui.js';

const THEME_OPTIONS = [
  { value: 'system', label: 'System', icon: 'monitor' },
  { value: 'light', label: 'Light', icon: 'sun' },
  { value: 'dark', label: 'Dark', icon: 'moon' },
];

export function render(ctx) {
  // On a big screen the cards of the page stand in two columns.
  const root = el('div', { className: 'view__inner stack stack--cols' });
  const user = currentUser() || {};

  /* --- profile header --------------------------------------------- */
  const header = el('div', { className: 'card card--wide row' });
  header.appendChild(avatar({
    name: (user.profile && user.profile.name) || user.name || user.username || '?',
    avatar_url: (user.profile && user.profile.avatar_url) || user.avatar_url,
  }, { size: 'lg' }));
  const identity = el('div', { className: 'grow' });
  identity.appendChild(el('h1', {
    style: { 'font-size': '1.2rem', margin: '0' },
    text: (user.profile && user.profile.name) || user.name || user.username || 'You',
  }));
  identity.appendChild(el('div', { className: 'small muted', text: user.username ? '@' + user.username : (user.email || '') }));
  const badge = verificationBadge(user.badge_colour);
  if (badge) identity.appendChild(badge);
  if (user.role && user.role !== 'user') {
    identity.appendChild(el('span', { className: 'chip chip--accent', text: user.role.replace('_', ' ') }));
  }
  header.appendChild(identity);
  root.appendChild(header);

  /* --- the numbers of the profile ---------------------------------- */
  const statsCard = el('div', { className: 'card' });
  const statsRow = el('div', { className: 'grid4' });
  const statCell = (label) => el('div', { className: 'stat stat--center' }, [
    el('b', { text: '…' }),
    el('span', { text: label }),
  ]);
  const followerStat = statCell('Followers');
  const followingStat = statCell('Following');
  const groupStat = statCell('Groups');
  const postStat = statCell('Posts');
  statsRow.appendChild(followerStat);
  statsRow.appendChild(followingStat);
  statsRow.appendChild(groupStat);
  statsRow.appendChild(postStat);
  statsCard.appendChild(statsRow);
  root.appendChild(statsCard);

  const setStat = (cell, value) => {
    const value_node = cell.querySelector('b');
    if (value_node) value_node.textContent = String(value);
  };

  // The counts come from three places; each one fills its own number.
  (async () => {
    try {
      const { data } = await api.get('/users/me');
      const stats = (data && data.stats) || {};
      setStat(followerStat, Number(stats.followers || 0));
      setStat(followingStat, Number(stats.following || 0));
    } catch (_) { /* the numbers stay empty */ }
    try {
      // The total of a collection lives in the envelope's meta object.
      const { meta } = await api.get('/groups');
      setStat(groupStat, Number((meta && meta.total) || 0));
    } catch (_) { /* the numbers stay empty */ }
    try {
      const userId = Number((user && user.id) || 0);
      if (!userId) return;
      const { meta } = await api.get('/users/' + userId + '/posts');
      setStat(postStat, Number((meta && meta.total) || 0));
    } catch (_) { /* the numbers stay empty */ }
  })();

  /* --- identity verification -------------------------------------- */
  const verifySlot = el('div');
  root.appendChild(verifySlot);

  (async () => {
    try {
      const { data } = await api.get('/verification/status');
      mount(verifySlot, renderVerifyCard(data || {}));
    } catch (_) { /* feature may be off — silently skip */ }
  })();

  function renderVerifyCard(data) {
    const card = el('div', { className: 'card stack' });
    card.appendChild(el('h2', { className: 'card__title', text: 'Identity Verification' }));

    const status = data.status || 'not_submitted';

    if (status === 'not_submitted' || status === 'rejected') {
      if (status === 'rejected') {
        card.appendChild(el('p', { className: 'small muted', text: 'Your previous submission was not approved.' }));
      }
      card.appendChild(el('p', { className: 'small', text: 'Submit your 11-digit National Identity Number (NIN) to get a verified badge. Your NIN is encrypted and only sent to the government registry — it is never stored in readable form.' }));
      const ninInput = el('input', {
        className: 'input',
        attrs: { type: 'text', placeholder: '11-digit NIN', maxlength: '20', 'aria-label': 'NIN', autocomplete: 'off' },
      });
      const submitBtn = el('button', { className: 'btn btn--primary', attrs: { type: 'submit' }, text: 'Submit NIN' });
      const form = el('form', { className: 'stack' });
      form.appendChild(ninInput);
      form.appendChild(submitBtn);
      form.addEventListener('submit', async (e) => {
        e.preventDefault();
        submitBtn.disabled = true;
        try {
          const { data: res } = await api.post('/verification/submit', { nin: ninInput.value.trim() });
          toast(res.status === 'verified' ? 'Identity verified!' : 'Submitted — check back shortly.', { type: 'success' });
          const { data: fresh } = await api.get('/verification/status');
          mount(verifySlot, renderVerifyCard(fresh || {}));
        } catch (err) {
          toast((err && err.message) || 'Submission failed.', { type: 'error' });
        } finally {
          submitBtn.disabled = false;
        }
      });
      card.appendChild(form);
    } else if (status === 'pending') {
      card.appendChild(el('p', { className: 'small muted', text: 'Your NIN is being verified. This usually takes a few minutes.' }));
    } else if (status === 'verified') {
      const row = el('div', { className: 'row' });
      row.appendChild(el('span', { className: 'small', text: 'You are verified ' }));
      const badge = verificationBadge(data.badge_colour);
      if (badge) row.appendChild(badge);
      card.appendChild(row);
    }

    if (data.admin_flagged || data.badge_colour === 'yellow') {
      card.appendChild(el('hr'));
      card.appendChild(el('p', { className: 'small muted', text: data.admin_flagged ? 'Your account has been flagged by an administrator.' : 'Your badge is under review.' }));
      card.appendChild(el('button', {
        className: 'btn btn--ghost',
        attrs: { type: 'button' },
        text: 'File a petition',
        onClick: openPetitionForm,
      }));
    }

    return card;
  }

  function openPetitionForm() {
    openFormSheet({
      title: 'File a Petition',
      submitText: 'Submit',
      fields: [
        {
          name: 'type',
          label: 'Petition type',
          type: 'select',
          options: [
            { value: 'red_flag', label: 'Contest admin flag' },
            { value: 'yellow_badge', label: 'Appeal yellow badge' },
          ],
        },
        { name: 'body', label: 'Your statement', type: 'textarea', rows: 4, placeholder: 'Explain your case…' },
      ],
      validate: (form) => (form.body ? '' : 'Please describe your case.'),
    }).then(async (values) => {
      if (!values) return;
      try {
        await api.post('/verification/petition', values);
        toast('Petition submitted. An administrator will review it.', { type: 'success' });
      } catch (err) {
        toast((err && err.message) || 'Could not submit petition.', { type: 'error' });
      }
    });
  }

  /* --- appearance ------------------------------------------------- */
  const appearance = el('div', { className: 'card stack' });
  appearance.appendChild(el('h2', { className: 'card__title', text: 'Appearance' }));

  const themeRow = el('div', { className: 'row row--wrap', attrs: { role: 'group', 'aria-label': 'Theme' } });
  THEME_OPTIONS.forEach((option) => {
    const button = el('button', {
      className: 'btn btn--sm' + (getSetting('theme') === option.value ? ' btn--primary' : ' btn--ghost'),
      attrs: { type: 'button', 'aria-pressed': String(getSetting('theme') === option.value) },
      onClick: () => {
        setSetting('theme', option.value);
        applyTheme();
        mount(themeRow, ...THEME_OPTIONS.map((entry) => themeButton(entry)));
      },
    }, [icon(option.icon, { size: 16 }), el('span', { text: option.label })]);
    themeRow.appendChild(button);
  });
  appearance.appendChild(el('div', { className: 'field' }, [
    el('span', { className: 'field__label', text: 'Theme' }),
    themeRow,
    el('span', { className: 'field__hint', text: 'By default the app follows your system setting.' }),
  ]));

  const scale = el('input', {
    className: 'input',
    attrs: { type: 'range', min: '0.9', max: '1.4', step: '0.05', 'aria-label': 'Font size' },
  });
  scale.value = String(getSetting('fontScale'));
  const scaleValue = el('span', { className: 'small muted', text: Math.round(getSetting('fontScale') * 100) + '%' });
  scale.addEventListener('input', () => {
    scaleValue.textContent = Math.round(Number(scale.value) * 100) + '%';
  });
  scale.addEventListener('change', () => {
    setSetting('fontScale', Number(scale.value));
    applyTheme();
  });
  appearance.appendChild(el('div', { className: 'field' }, [
    el('div', { className: 'row row--between' }, [
      el('span', { className: 'field__label', text: 'Text size' }),
      scaleValue,
    ]),
    scale,
  ]));

  appearance.appendChild(switchRow('Reduce motion', getSetting('reduceMotion'), (value) => {
    setSetting('reduceMotion', value);
    applyTheme();
  }, 'Removes animations and transitions.'));

  appearance.appendChild(switchRow('Data saver', getSetting('dataSaver'), (value) => {
    setSetting('dataSaver', value);
  }, 'Loads images only when you tap them.'));

  root.appendChild(appearance);

  /* --- privacy ---------------------------------------------------- */
  const privacy = el('div', { className: 'card stack' });
  privacy.appendChild(el('h2', { className: 'card__title', text: 'Privacy and security' }));

  privacy.appendChild(listRow('shieldLock', 'Encryption', 'Check what is protected and what is not.', () => {
    openEncryptionSheet('direct_chat');
  }));

  privacy.appendChild(listRow('file', 'Terms and Conditions', 'Read the current version of the terms.', async () => {
    try {
      const { data } = await api.get('/pages/terms');
      const content = el('div', { className: 'prewrap small' }, [
        el('h3', { text: (data && data.title) || 'Terms and Conditions' }),
        el('p', { text: (data && (data.body || data.content)) || 'The terms are not available offline.' }),
      ]);
      await openSheet({ title: 'Terms and Conditions', body: content });
    } catch (error) {
      toast(
        error instanceof ApiError && error.notAvailable
          ? 'The legal pages are not available yet.'
          : ((error && error.message) || 'The terms could not be loaded.'),
        { type: 'error' },
      );
    }
  }));

  privacy.appendChild(listRow('lock', 'Change password', 'Set a new password for this account.', async () => {
    const values = await openFormSheet({
      title: 'Change password',
      submitText: 'Change password',
      fields: [
        { name: 'current_password', label: 'Current password', type: 'password' },
        { name: 'password', label: 'New password', type: 'password' },
      ],
      validate: (form) => {
        if (!form.current_password) return 'Enter your current password.';
        if (!form.password || form.password.length < 8) return 'The new password needs at least 8 characters.';
        return '';
      },
    });
    if (!values) return;
    try {
      await api.post('/auth/password/change', values);
      toast('Your password has been changed.', { type: 'success' });
    } catch (error) {
      toast((error && error.message) || 'The password could not be changed.', { type: 'error' });
    }
  }));

  root.appendChild(privacy);

  /* --- notifications ---------------------------------------------- */
  if (hasFeature('notifications.in_app')) {
    const notifications = el('div', { className: 'card stack' });
    notifications.appendChild(el('h2', { className: 'card__title', text: 'Notifications' }));
    const list = el('div', { className: 'list' });
    list.appendChild(el('p', { className: 'small muted', text: 'Loading notifications…' }));
    notifications.appendChild(list);
    root.appendChild(notifications);

    api.get('/notifications')
      .then(({ data }) => {
        const items = (data && data.items) || [];
        clear(list);
        if (!items.length) {
          list.appendChild(el('p', { className: 'small muted', text: 'Nothing new right now.' }));
          return;
        }
        items.slice(0, 10).forEach((item) => {
          const row = el('div', { className: 'list__item' });
          row.appendChild(el('span', { className: 'pending__icon' }, icon('bell', { size: 16 })));
          const text = el('div', { className: 'grow' });
          text.appendChild(el('div', { className: 'small', text: item.title || item.body || 'Notification' }));
          text.appendChild(el('div', { className: 'tiny muted', text: formatRelative(item.created_at) }));
          row.appendChild(text);
          const payload = item.data || {};
          if (payload.event_id) {
            row.appendChild(el('button', {
              className: 'btn btn--sm btn--primary',
              attrs: { type: 'button' },
              text: 'Open',
              onClick: () => navigate('/emergency?event=' + payload.event_id),
            }));
          } else if (payload.request_id) {
            row.appendChild(el('button', {
              className: 'btn btn--sm btn--primary',
              attrs: { type: 'button' },
              text: 'Open',
              onClick: () => navigate('/emergency'),
            }));
          }
          if (item.id) {
            row.appendChild(el('button', {
              className: 'btn btn--sm btn--quiet',
              attrs: { type: 'button' },
              text: 'Mark read',
              onClick: async () => {
                try {
                  await api.post('/notifications/' + item.id + '/read', {});
                  row.classList.add('muted');
                } catch (_) { /* ignore */ }
              },
            }));
          }
          list.appendChild(row);
        });
      })
      .catch((error) => {
        clear(list);
        list.appendChild(error instanceof ApiError && error.notAvailable
          ? pendingState({ title: 'Notifications are not available yet', text: 'The notification centre has not been released.' })
          : el('p', { className: 'small muted', text: 'The notifications could not be loaded.' }));
      });
  }

  /* --- install ---------------------------------------------------- */
  if (hasFeature('pwa.enabled')) {
    const install = el('div', { className: 'card stack' });
    install.appendChild(el('h2', { className: 'card__title', text: 'Install the app' }));
    install.appendChild(el('p', {
      className: 'small muted',
      text: 'Add JiSo to your home screen to read your recent chats even without a connection.',
    }));
    const button = el('button', {
      className: 'btn btn--primary',
      attrs: { type: 'button' },
      text: 'Install JiSo',
      onClick: async () => {
        const prompt = window.__jisoInstallPrompt;
        if (!prompt) {
          toast('Use the browser menu and choose "Add to home screen".', { timeout: 5000 });
          return;
        }
        prompt.prompt();
        const choice = await prompt.userChoice;
        if (choice && choice.outcome === 'accepted') toast('JiSo was installed.', { type: 'success' });
        window.__jisoInstallPrompt = null;
      },
    });
    install.appendChild(button);
    root.appendChild(install);
  }

  /* --- features overview ------------------------------------------ */
  const featureList = el('div', { className: 'card stack' });
  featureList.appendChild(el('h2', { className: 'card__title', text: 'What you can use' }));
  const enabled = Array.from(store.features).filter((key) => {
    const info = featureInfo(key);
    return info ? info.enabled !== false : true;
  });
  if (!enabled.length) {
    featureList.appendChild(el('p', { className: 'small muted', text: 'The feature list has not been loaded yet.' }));
  } else {
    const chips = el('div', { className: 'row row--wrap' });
    enabled.forEach((key) => {
      const info = featureInfo(key);
      chips.appendChild(el('span', {
        className: 'chip',
        text: (info && info.label) ? info.label : key,
        attrs: { title: key },
      }));
    });
    featureList.appendChild(chips);
  }
  root.appendChild(featureList);

  /* --- creator studio ---------------------------------------------- */
  if (hasFeature('premium.content')) {
    const studio = el('div', { className: 'card stack' });
    studio.appendChild(el('h2', { className: 'card__title', text: 'Creator studio' }));

    const earnings = el('div', { className: 'small muted', text: 'Loading your earnings…' });
    studio.appendChild(earnings);

    const link = el('div', { className: 'small muted' });
    link.appendChild(el('span', { text: 'Shareable profile link: ' }));
    link.appendChild(el('span', { className: 'mono', text: window.location.origin + '/u/' + ((user && user.username) || '') }));
    studio.appendChild(link);

    const breakdown = el('button', {
      className: 'btn btn--sm btn--ghost',
      attrs: { type: 'button' },
      text: 'See the price breakdown',
      onClick: async () => {
        try {
          const { data } = await api.get('/premium/breakdown');
          const rows = (data && (data.rows || data.items || data)) || [];
          const body = el('div', { className: 'stack' });
          if (Array.isArray(rows)) {
            rows.forEach((row) => {
              body.appendChild(el('div', { className: 'row row--between small' }, [
                el('span', { text: row.label || row.name || row.reference || '' }),
                el('span', { className: 'mono', text: String(row.units !== undefined ? row.units : (row.amount_units || 0)) }),
              ]));
            });
          } else {
            body.appendChild(el('p', { className: 'small', text: JSON.stringify(data) }));
          }
          await openSheet({ title: 'Price breakdown', body });
        } catch (error) {
          toast((error && error.message) || 'The breakdown is not available.', { type: 'error' });
        }
      },
    });
    studio.appendChild(breakdown);
    root.appendChild(studio);

    (async () => {
      try {
        const { data } = await api.get('/premium/creator/analytics');
        const summary = (data && data.summary) || {};
        const lifetime = (summary.lifetime_earned && (summary.lifetime_earned.coins_text || summary.lifetime_earned.coins))
          || ((summary.lifetime_earned && summary.lifetime_earned.coins) || 0);
        const sales = Number(summary.sales_count || 0);
        earnings.textContent = 'Earned so far: ' + lifetime + ' coins from ' + sales + ' sale'
          + (sales === 1 ? '' : 's') + '. Unlocks per item and the split of every sale are in the breakdown.';
      } catch (_) {
        earnings.textContent = 'The creator studio is not available on this server.';
      }
    })();
  }

  /* --- privacy summary --------------------------------------------- */
  const privacySummary = el('div', { className: 'card stack' });
  privacySummary.appendChild(el('h2', { className: 'card__title', text: 'Privacy' }));
  const privacyRows = el('div', { className: 'stack stack--sm' });
  privacySummary.appendChild(privacyRows);
  root.appendChild(privacySummary);

  (async () => {
    try {
      const { data } = await api.get('/privacy');
      const settings = (data && data.privacy) || {};
      const label = (value) => {
        const text = String(value || 'contacts');
        if (text === 'everyone') return 'Everyone';
        if (text === 'nobody') return 'Nobody';
        return 'Contacts';
      };
      const iconFor = (value) => (value === 'everyone' ? '🌐' : (value === 'nobody' ? '🚫' : '👥'));
      const rows = [
        ['Last seen', settings.last_seen_visibility],
        ['Photo', settings.profile_photo_visibility],
        ['Status', settings.status_visibility],
        ['Add to group', settings.group_add_permission],
      ];
      rows.forEach(([name, value]) => {
        privacyRows.appendChild(el('div', { className: 'row row--between small' }, [
          el('span', { text: name }),
          el('span', { className: 'muted', text: iconFor(value) + ' ' + label(value) }),
        ]));
      });
    } catch (_) {
      privacyRows.appendChild(el('p', { className: 'small muted', text: 'The privacy settings are not available.' }));
    }
  })();

  /* --- links + sign out ------------------------------------------- */
  const links = el('div', { className: 'card stack' });
  links.appendChild(el('h2', { className: 'card__title', text: 'More' }));

  if (hasFeature('help.enabled')) {
    links.appendChild(listRow('help', 'Help centre', 'Search the user guide.', () => {
      window.location.href = '/help';
    }));
  }
  if (isAdmin()) {
    links.appendChild(listRow('gauge', 'Admin console', 'Users, flags, settings and reports.', () => {
      window.location.href = '/admin';
    }));
  }
  links.appendChild(listRow('refresh', 'Replay the welcome tour', 'Show the introduction again.', () => {
    setSetting('onboarded', false);
    window.location.reload();
  }));

  const signOut = el('button', {
    className: 'btn btn--danger btn--block',
    attrs: { type: 'button' },
    text: 'Sign out',
    onClick: async () => {
      try {
        await api.post('/auth/logout', {});
      } catch (_) { /* signing out locally is enough */ }
      clearSession();
      window.location.href = '/login';
    },
  });
  links.appendChild(signOut);
  root.appendChild(links);

  ctx.setHeader({ title: 'Profile', hidden: true });
  return root;
}

function themeButton(option) {
  const button = el('button', {
    className: 'btn btn--sm' + (getSetting('theme') === option.value ? ' btn--primary' : ' btn--ghost'),
    attrs: { type: 'button', 'aria-pressed': String(getSetting('theme') === option.value) },
    onClick: () => {
      setSetting('theme', option.value);
      applyTheme();
      const group = button.parentElement;
      if (group) {
        mount(group, ...THEME_OPTIONS.map((entry) => themeButton(entry)));
      }
    },
  }, [icon(option.icon, { size: 16 }), el('span', { text: option.label })]);
  return button;
}

function switchRow(label, checked, onChange, hint) {
  const row = el('div', { className: 'switch' });
  const text = el('div', {});
  text.appendChild(el('div', { className: 'small strong', text: label }));
  if (hint) text.appendChild(el('div', { className: 'tiny muted', text: hint }));
  row.appendChild(text);

  const control = el('button', {
    className: 'switch__control',
    attrs: { type: 'button', role: 'switch', 'aria-checked': String(!!checked), 'aria-label': label },
  });
  control.addEventListener('click', () => {
    const next = control.getAttribute('aria-checked') !== 'true';
    control.setAttribute('aria-checked', String(next));
    onChange(next);
  });
  row.appendChild(control);
  return row;
}

function listRow(iconName, label, hint, onClick) {
  const row = el('button', {
    className: 'list__item list__item--button',
    attrs: { type: 'button' },
    onClick,
  });
  row.appendChild(el('span', { className: 'sidebar__icon' }, icon(iconName, { size: 18 })));
  const text = el('div', { className: 'grow' });
  text.appendChild(el('div', { className: 'small strong', text: label }));
  if (hint) text.appendChild(el('div', { className: 'tiny muted', text: hint }));
  row.appendChild(text);
  row.appendChild(icon('right', { size: 16 }));
  return row;
}
