/**
 * Admin console: users, feature flags, settings, reports, analytics, audit
 * and call logs. Only reachable for super admins and moderators.
 */

import { api, ApiError, getTokens } from '../api.js';
import { can, currentUser, hasFeature } from '../store.js';
import { clear, el, emptyState, formatRelative, icon, money, mount, openSheet, openModal, openFormSheet, confirmDialog, pendingState, toast } from '../ui.js';

const TABS = [
  { key: 'overview', label: 'Overview', endpoint: '/admin/stats', perm: 'dashboard.read' },
  { key: 'users', label: 'Users', endpoint: '/admin/users', perm: 'users.read' },
  { key: 'rooms', label: 'Rooms', endpoint: '/admin/rooms', perm: 'rooms.read' },
  { key: 'flags', label: 'Feature flags', endpoint: '/admin/flags', perm: 'flags.read' },
  { key: 'flagOverrides', label: 'Flag overrides', endpoint: '/admin/flags/overrides', perm: 'flags.read' },
  { key: 'settings', label: 'Settings', endpoint: '/admin/settings', perm: 'settings.read' },
  { key: 'reports', label: 'Reports', endpoint: '/admin/reports', perm: 'reports.read' },
  { key: 'appeals', label: 'Appeals', endpoint: '/admin/appeals', perm: 'appeals.read' },
  { key: 'disputes', label: 'Disputes', endpoint: '/admin/disputes', perm: 'disputes.read' },
  { key: 'content', label: 'Content', endpoint: '/admin/posts', perm: 'content.read' },
  { key: 'withdrawals', label: 'Withdrawals', endpoint: '/admin/withdrawals', perm: 'withdrawals.read' },
  { key: 'payments', label: 'Bank payments', endpoint: '/admin/payment-requests', perm: 'payments.review' },
  { key: 'wallets', label: 'Wallets', endpoint: '/admin/wallets', perm: 'wallet.read' },
  { key: 'accounting', label: 'Accounting', endpoint: '/admin/accounting', perm: 'wallet.read' },
  { key: 'announcements', label: 'Announcements', endpoint: '/admin/announcements', perm: 'announcements.read' },
  { key: 'analytics', label: 'Analytics', endpoint: '/admin/analytics', perm: 'analytics.read' },
  { key: 'audit', label: 'Audit log', endpoint: '/admin/audit-log', perm: 'audit.read' },
  { key: 'calls', label: 'Call log', endpoint: '/admin/calls', perm: 'calls.read' },
  { key: 'cron', label: 'Cron', endpoint: '/admin/cron', perm: 'cron.read' },
  { key: 'business', label: 'Business', endpoint: '/business/admin/profiles', perm: 'business.profiles.read' },
  { key: 'ads', label: 'Advertising', endpoint: '/ads/admin/campaigns', perm: 'ads.campaigns.read' },
  { key: 'governance', label: 'Governance', endpoint: '/governance/admin/elections', perm: 'governance.elections.read' },
];

const MODERATOR_TABS = new Set([
  'overview', 'users', 'rooms', 'reports', 'appeals', 'content', 'audit', 'calls',
]);

/**
 * The tabs this account may open.
 *
 * A super administrator sees everything. Every other role sees a tab when
 * it holds the permission behind it, so a business development
 * administrator, a monetization administrator and a social administrator
 * each reach their own section and nothing else.
 */
function visibleTabs() {
  const role = (currentUser() && currentUser().role) || '';
  if (role === 'super_admin') return TABS;
  return TABS.filter((tab) => MODERATOR_TABS.has(tab.key) || can(tab.perm));
}

export function render(ctx) {
  const root = el('div', { className: 'view__inner stack' });
  const userDirectory = new Map();

  function rememberUsers(items) {
    (Array.isArray(items) ? items : []).forEach((user) => {
      if (user && user.id) userDirectory.set(String(user.id), user);
    });
  }

  function userLabel(user, id) {
    const record = user || userDirectory.get(String(id || '')) || {};
    const name = (record.profile && (record.profile.name || record.profile.display_name))
      || record.name || record.display_name || record.username || record.email;
    return name || (id ? 'User #' + id : '-');
  }

  void api.get('/admin/users', { query: { limit: 500 } }).then(({ data }) => {
    rememberUsers(data && (data.items || data));
  }).catch(() => { /* the active admin endpoint remains authoritative */ });

  const header = el('div', { className: 'row row--between' });
  header.appendChild(el('h1', { className: 'grow', text: 'Admin console' }));
  root.appendChild(header);

  const tabs = el('div', { className: 'admin__tabs', attrs: { role: 'tablist', 'aria-label': 'Admin sections' } });
  const panel = el('div', { className: 'card' });
  root.appendChild(tabs);
  root.appendChild(panel);

  let active = 'overview';

  function paintTabs() {
    clear(tabs);
    visibleTabs().forEach((tab) => {
      // Super admins see all tabs; moderators see permitted subset.
      const button = el('button', {
        className: 'btn btn--sm ' + (tab.key === active ? 'btn--primary' : 'btn--ghost'),
        attrs: { type: 'button', role: 'tab', 'aria-selected': String(tab.key === active) },
        text: tab.label,
        onClick: () => {
          active = tab.key;
          paintTabs();
          loadPanel(tab);
        },
      });
      tabs.appendChild(button);
    });
  }

  function notReady(error, what) {
    if (error instanceof ApiError && error.notAvailable) {
      return pendingState({
        title: what + ' is not available yet',
        text: 'The admin endpoint for this section has not been released on this server.',
      });
    }
    return emptyState({
      icon: 'warning',
      title: 'Could not load ' + what,
      text: (error && error.message) || 'Please try again.',
      actionLabel: 'Try again',
      onAction: () => loadPanel(TABS.find((tab) => tab.key === active)),
    });
  }

  async function loadPanel(tab) {
    clear(panel);
    panel.appendChild(el('p', { className: 'muted small', text: 'Loading ' + tab.label.toLowerCase() + '…' }));
    try {
      const { data } = await api.get(tab.endpoint, { query: { limit: 50 } });
      clear(panel);
      const render = RENDERERS[tab.key];
      if (render) render(panel, data);
      else panel.appendChild(emptyState({ icon: 'info', title: 'Nothing to show', text: 'This section has no content yet.' }));
    } catch (error) {
      clear(panel);
      panel.appendChild(notReady(error, tab.label));
    }
  }

  const RENDERERS = {
    overview(panel, data) {
      const stats = (data && (data.stats || data.items || data)) || [];
      const source = Array.isArray(stats) ? {} : (stats || {});
      const list = Object.keys(source)
        .filter((key) => source[key] === null || typeof source[key] !== 'object')
        .map((key) => ({ label: key, value: source[key] }));

      // The headline carries the numbers of the last thirty days. It is an
      // object, so it is expanded into its own cards.
      const headline = source.headline && typeof source.headline === 'object' ? source.headline : null;
      if (headline) {
        Object.keys(headline)
          .filter((key) => headline[key] === null || typeof headline[key] !== 'object')
          .forEach((key) => list.push({ label: key, value: headline[key] }));
      }

      if (!list.length) {
        panel.appendChild(emptyState({ icon: 'info', title: 'No statistics yet', text: 'The server has not produced any numbers.' }));
        return;
      }
      const grid = el('div', { className: 'admin__grid' });
      list.forEach((stat) => {
        grid.appendChild(el('div', { className: 'stat' }, [
          el('div', { className: 'stat__value', text: formatValue(stat.value !== undefined ? stat.value : stat.count) }),
          el('div', { className: 'stat__label', text: stat.label || stat.key || 'Value' }),
        ]));
      });
      panel.appendChild(grid);
    },

    users(panel, data) {
      const users = (data && (data.items || data)) || [];
      rememberUsers(users);
      if (!users.length) {
        panel.appendChild(emptyState({ icon: 'people', title: 'No users found', text: 'Nobody matches the current filter.' }));
        return;
      }
      const table = el('table', { className: 'table' });
      const head = el('thead');
      head.appendChild(el('tr', {}, [
        el('th', { text: 'Id' }), el('th', { text: 'Name' }), el('th', { text: 'Contact' }),
        el('th', { text: 'Role' }), el('th', { text: 'Status' }), el('th', { text: 'Joined' }),
      ]));
      table.appendChild(head);
      const tbody = el('tbody');
      users.forEach((user) => {
        tbody.appendChild(el('tr', {}, [
          el('td', { text: String(user.id) }),
          el('td', { className: 'wrap', text: (user.profile && user.profile.name) || user.name || user.username || '-' }),
          el('td', { className: 'wrap', text: user.email || user.phone || '-' }),
          el('td', { text: user.role || 'user' }),
          el('td', { text: user.status || 'active' }),
          el('td', { text: formatRelative(user.created_at) }),
        ]));
      });
      table.appendChild(tbody);
      panel.appendChild(table);
    },

    flags(panel, data) {
      const flags = (data && (data.items || data)) || [];
      if (!flags.length) {
        panel.appendChild(emptyState({ icon: 'gauge', title: 'No flags returned', text: 'The server did not list any feature flags.' }));
        return;
      }
      const list = el('div', { className: 'stack stack--sm' });
      flags.forEach((flag) => {
        const row = el('div', { className: 'list__item' });
        const text = el('div', { className: 'grow' });
        text.appendChild(el('div', { className: 'small strong', text: flag.label || flag.flag_key || flag.key }));
        text.appendChild(el('div', { className: 'tiny muted', text: flag.flag_key || flag.key || '' }));
        row.appendChild(text);

        const mode = el('select', { className: 'select', attrs: { 'aria-label': 'Mode for ' + (flag.label || flag.key) } });
        ['on', 'off', 'allowlist'].forEach((value) => {
          mode.appendChild(el('option', { attrs: { value }, text: value }));
        });
        mode.value = flag.mode || 'on';
        mode.addEventListener('change', async () => {
          try {
            await api.post('/admin/flags/' + encodeURIComponent(flag.flag_key || flag.key), { mode: mode.value });
            toast('The flag has been updated.', { type: 'success' });
          } catch (error) {
            toast(notReadyMessage(error, 'The flag could not be changed.'), { type: 'error' });
          }
        });
        row.appendChild(mode);
        list.appendChild(row);
      });
      panel.appendChild(list);
    },

    settings(panel, data) {
      const settings = (data && (data.settings || data.items || data)) || [];
      if (!settings.length) {
        panel.appendChild(emptyState({ icon: 'settings', title: 'No settings returned', text: 'The server did not list any settings.' }));
        return;
      }
      const list = el('div', { className: 'stack stack--sm' });
      settings.forEach((setting) => {
        const key = setting.setting_key || setting.key;
        const row = el('div', { className: 'list__item' });
        const text = el('div', { className: 'grow' });
        text.appendChild(el('div', { className: 'small strong', text: setting.label || key }));
        text.appendChild(el('div', { className: 'tiny muted', text: key }));
        row.appendChild(text);
        row.appendChild(el('span', { className: 'chip', text: String(setting.value !== undefined ? setting.value : '') }));
        row.appendChild(el('button', {
          className: 'btn btn--sm btn--primary',
          attrs: { type: 'button' },
          text: 'Edit',
          onClick: () => editSetting(setting),
        }));
        row.appendChild(el('button', {
          className: 'btn btn--sm btn--ghost',
          attrs: { type: 'button' },
          text: 'History',
          onClick: () => showHistory(key),
        }));
        list.appendChild(row);
      });
      panel.appendChild(list);
    },

    reports(panel, data) {
      const reports = (data && (data.items || data)) || [];
      if (!reports.length) {
        panel.appendChild(emptyState({ icon: 'flag', title: 'The queue is empty', text: 'Nobody has reported anything yet.' }));
        return;
      }
      const list = el('div', { className: 'list' });
      reports.forEach((report) => {
        const row = el('div', { className: 'list__item', style: { cursor: 'pointer' } });
        const text = el('div', { className: 'grow' });
        text.appendChild(el('div', { className: 'small strong', text: (report.category || 'report') + ' · ' + (report.target_type || 'content') }));
        text.appendChild(el('div', { className: 'tiny muted', text: report.details || report.reason || '' }));
        text.appendChild(el('div', { className: 'tiny faint', text: formatRelative(report.created_at) }));
        row.appendChild(text);
        row.appendChild(el('span', { className: 'chip chip--warning', text: report.status || 'open' }));
        // Click to open detail modal
        row.addEventListener('click', () => openReportDetail(report));
        list.appendChild(row);
      });
      panel.appendChild(list);
    },

    analytics(panel, data) {
      const payload = data || {};
      const insights = Array.isArray(payload.insights) ? payload.insights : [];
      const metrics = payload.metrics || payload.items || [];

      // Header with export button
      const header = el('div', { className: 'row row--between', style: { marginBottom: '12px', alignItems: 'center' } });
      header.appendChild(el('h2', { className: 'grow', text: 'Analytics' }));
      header.appendChild(el('button', {
        className: 'btn btn--ghost btn--sm',
        attrs: { type: 'button' },
        text: 'Export CSV',
        onClick: async () => {
          try {
            const token = getTokens();
            const response = await fetch('/api/v1/admin/analytics/export', {
              headers: token && token.access_token ? { Authorization: 'Bearer ' + token.access_token } : {},
              credentials: 'same-origin',
            });
            if (!response.ok) throw new Error('The export could not be generated.');
            const blob = await response.blob();
            const url = URL.createObjectURL(blob);
            const link = document.createElement('a');
            link.href = url;
            link.download = 'jiso-analytics.csv';
            link.click();
            URL.revokeObjectURL(url);
          } catch (error) {
            toast((error && error.message) || 'The export could not be generated.', { type: 'error' });
          }
        },
      }));
      panel.appendChild(header);

      if (metrics.length) {
        const grid = el('div', { className: 'admin__grid' });
        metrics.forEach((metric) => {
          grid.appendChild(el('div', { className: 'stat' }, [
            el('div', { className: 'stat__value', text: formatValue(metric.value !== undefined ? metric.value : metric.count) }),
            el('div', { className: 'stat__label', text: metric.label || metric.key || 'Value' }),
          ]));
        });
        panel.appendChild(grid);
      }

      panel.appendChild(el('div', { className: 'section-title' }, [el('span', { text: 'What this means' })]));
      const lines = insights.length ? insights : buildInsights(payload);
      if (!lines.length) {
        panel.appendChild(emptyState({ icon: 'info', title: 'No insights yet', text: 'There is not enough data to explain anything.' }));
        return;
      }
      const list = el('div', {});
      lines.forEach((line) => {
        const text = typeof line === 'string' ? line : (line.text || line.message || JSON.stringify(line));
        list.appendChild(el('div', { className: 'insight' }, [
          el('span', { className: 'insight__icon' }, icon('sparkles', { size: 16 })),
          el('span', { text }),
        ]));
      });
      panel.appendChild(list);
    },

    audit(panel, data) {
      const entries = (data && (data.items || data)) || [];
      if (!entries.length) {
        panel.appendChild(emptyState({ icon: 'clock', title: 'The audit log is empty', text: 'Nothing has been recorded yet.' }));
        return;
      }
      const table = el('table', { className: 'table' });
      const head = el('thead');
      head.appendChild(el('tr', {}, [
        el('th', { text: 'When' }), el('th', { text: 'Action' }), el('th', { text: 'Target' }), el('th', { text: 'Details' }),
      ]));
      table.appendChild(head);
      const tbody = el('tbody');
      entries.forEach((entry) => {
        tbody.appendChild(el('tr', {}, [
          el('td', { text: formatRelative(entry.created_at) }),
          el('td', { className: 'wrap', text: entry.action || entry.event || '-' }),
          el('td', { className: 'wrap', text: entry.target_type ? entry.target_type + ' #' + entry.target_id : '-' }),
          el('td', { className: 'wrap', text: entry.details ? JSON.stringify(entry.details) : '' }),
        ]));
      });
      table.appendChild(tbody);
      panel.appendChild(table);
    },

    calls(panel, data) {
      const calls = (data && (data.items || data)) || [];
      if (!calls.length) {
        panel.appendChild(emptyState({ icon: 'phone', title: 'No calls recorded', text: 'Nobody has made a call yet.' }));
        return;
      }
      const table = el('table', { className: 'table' });
      const head = el('thead');
      head.appendChild(el('tr', {}, [
        el('th', { text: 'When' }), el('th', { text: 'Kind' }), el('th', { text: 'Participants' }), el('th', { text: 'Duration' }),
      ]));
      table.appendChild(head);
      const tbody = el('tbody');
      calls.forEach((call) => {
        const seconds = Number(call.duration_seconds || 0);
        tbody.appendChild(el('tr', {}, [
          el('td', { text: formatRelative(call.started_at || call.created_at) }),
          el('td', { text: call.kind || 'audio' }),
          el('td', { className: 'wrap', text: [call.caller_name, call.callee_name].filter(Boolean).join(' → ') || '-' }),
          el('td', { text: seconds ? Math.round(seconds / 60) + ' min' : '-' }),
        ]));
      });
      table.appendChild(tbody);
      panel.appendChild(table);
    },

    rooms(panel, data) {
      const rooms = (data && (data.items || data)) || [];
      if (!rooms.length) {
        panel.appendChild(emptyState({ icon: 'phone', title: 'No active rooms', text: 'No call rooms are currently open.' }));
        return;
      }
      const table = el('table', { className: 'table' });
      const head = el('thead');
      head.appendChild(el('tr', {}, [
        el('th', { text: 'Code' }), el('th', { text: 'Kind' }), el('th', { text: 'Participants' }), el('th', { text: 'Status' }), el('th', { text: 'Started' }), el('th', { text: '' }),
      ]));
      table.appendChild(head);
      const tbody = el('tbody');
      rooms.forEach((room) => {
        tbody.appendChild(el('tr', {}, [
          el('td', { className: 'mono', text: room.code || room.room_code || '-' }),
          el('td', { text: room.kind || 'audio' }),
          el('td', { className: 'wrap', text: [room.caller_name, room.callee_name].filter(Boolean).join(' → ') || '-' }),
          el('td', { text: room.status || 'active' }),
          el('td', { text: formatRelative(room.started_at || room.created_at) }),
          el('td', {}, [
            el('button', {
              className: 'btn btn--sm btn--danger',
              attrs: { type: 'button' },
              text: 'End',
              onClick: async () => {
                try {
                  await api.post('/admin/rooms/' + encodeURIComponent(room.id || room.code) + '/end');
                  toast('Room ended.', { type: 'success' });
                  loadPanel(TABS.find((tab) => tab.key === 'rooms'));
                } catch (error) {
                  toast(notReadyMessage(error, 'Could not end room.'), { type: 'error' });
                }
              },
            }),
          ]),
        ]));
      });
      table.appendChild(tbody);
      panel.appendChild(table);
    },

    flagOverrides(panel, data) {
      const overrides = (data && (data.items || data)) || [];
      const list = el('div', { className: 'stack stack--sm' });
      if (!overrides.length) {
        list.appendChild(el('p', { className: 'small muted', text: 'No overrides configured.' }));
      } else {
        overrides.forEach((o) => {
          const row = el('div', { className: 'list__item' });
          const text = el('div', { className: 'grow' });
          text.appendChild(el('div', { className: 'small strong', text: o.flag_key || o.key }));
        text.appendChild(el('div', { className: 'tiny muted', text: userLabel(o.user, o.user_id || o.userId) + ' · ' + (o.mode || '') }));
          row.appendChild(text);
          row.appendChild(el('button', {
            className: 'btn btn--sm btn--danger',
            attrs: { type: 'button' },
            text: 'Remove',
            onClick: async () => {
              try {
                await api.del('/admin/flags/' + encodeURIComponent(o.flag_key || o.key) + '/overrides/' + (o.user_id || o.userId));
                toast('Override removed.', { type: 'success' });
                loadPanel(TABS.find((tab) => tab.key === 'flagOverrides'));
              } catch (error) {
                toast(notReadyMessage(error, 'Could not remove override.'), { type: 'error' });
              }
            },
          }));
          list.appendChild(row);
        });
      }
      // Add form to create new override
      const form = el('div', { className: 'stack stack--sm', style: { marginTop: '16px', paddingTop: '16px', borderTop: '1px solid var(--border)' } });
      form.appendChild(el('div', { className: 'small strong', text: 'Add override' }));
      const flagInput = el('input', { className: 'input', attrs: { type: 'text', placeholder: 'Flag key (e.g. chat.media)' } });
      const userInput = el('input', { className: 'input', attrs: { type: 'number', placeholder: 'User ID', min: '1' } });
      const modeSelect = el('select', { className: 'select' });
      ['grant', 'revoke', 'value'].forEach((v) => modeSelect.appendChild(el('option', { attrs: { value: v }, text: v })));
      const valueInput = el('input', { className: 'input', attrs: { type: 'text', placeholder: 'Value (for value mode)' } });
      const addBtn = el('button', {
        className: 'btn btn--primary btn--sm',
        attrs: { type: 'button' },
        text: 'Add',
        onClick: async () => {
          const flagKey = flagInput.value.trim();
          const userId = parseInt(userInput.value, 10);
          const mode = modeSelect.value;
          const value = valueInput.value.trim();
          if (!flagKey || !userId) {
            toast('Flag key and user ID are required.', { type: 'error' });
            return;
          }
          try {
            await api.post('/admin/flags/' + encodeURIComponent(flagKey) + '/overrides', { user_id: userId, mode, value: value || null });
            toast('Override added.', { type: 'success' });
            flagInput.value = '';
            userInput.value = '';
            valueInput.value = '';
            loadPanel(TABS.find((tab) => tab.key === 'flagOverrides'));
          } catch (error) {
            toast(notReadyMessage(error, 'Could not add override.'), { type: 'error' });
          }
        },
      });
      form.appendChild(flagInput);
      form.appendChild(userInput);
      form.appendChild(modeSelect);
      form.appendChild(valueInput);
      form.appendChild(addBtn);
      list.appendChild(form);
      panel.appendChild(list);
    },

    appeals(panel, data) {
      const appeals = (data && (data.items || data)) || [];
      if (!appeals.length) {
        panel.appendChild(emptyState({ icon: 'flag', title: 'No appeals', text: 'No appeals pending review.' }));
        return;
      }
      const list = el('div', { className: 'list' });
      appeals.forEach((appeal) => {
        const row = el('div', { className: 'list__item' });
        const text = el('div', { className: 'grow' });
        text.appendChild(el('div', { className: 'small strong', text: 'Appeal #' + (appeal.id || '-') }));
        text.appendChild(el('div', { className: 'tiny muted', text: appeal.reason || 'No reason given' }));
        text.appendChild(el('div', { className: 'tiny faint', text: formatRelative(appeal.created_at) }));
        row.appendChild(text);
        const actions = el('div', { className: 'row' });
        ['approved', 'rejected'].forEach((status) => {
          actions.appendChild(el('button', {
            className: 'btn btn--sm ' + (status === 'approved' ? 'btn--primary' : 'btn--danger'),
            attrs: { type: 'button' },
            text: status,
            onClick: async () => {
              try {
                await api.post('/admin/appeals/' + appeal.id + '/review', { status, resolution: '' });
                toast('Appeal ' + status + '.', { type: 'success' });
                loadPanel(TABS.find((tab) => tab.key === 'appeals'));
              } catch (error) {
                toast(notReadyMessage(error, 'Could not review appeal.'), { type: 'error' });
              }
            },
          }));
        });
        row.appendChild(actions);
        list.appendChild(row);
      });
      panel.appendChild(list);
    },

    disputes(panel, data) {
      const disputes = (data && (data.items || data)) || [];
      if (!disputes.length) {
        panel.appendChild(emptyState({ icon: 'gauge', title: 'No disputes', text: 'No ownership disputes pending.' }));
        return;
      }
      const list = el('div', { className: 'list' });
      disputes.forEach((d) => {
        const row = el('div', { className: 'list__item' });
        const text = el('div', { className: 'grow' });
        text.appendChild(el('div', { className: 'small strong', text: 'Dispute #' + (d.id || '-') + ' · ' + (d.target_type || 'content') + ' #' + (d.target_id || '-') }));
        text.appendChild(el('div', { className: 'tiny muted', text: d.reason || 'No reason given' }));
        text.appendChild(el('div', { className: 'tiny faint', text: formatRelative(d.created_at) }));
        row.appendChild(text);
        const actions = el('div', { className: 'row' });
        ['transfer', 'reject'].forEach((action) => {
          actions.appendChild(el('button', {
            className: 'btn btn--sm ' + (action === 'transfer' ? 'btn--primary' : 'btn--danger'),
            attrs: { type: 'button' },
            text: action,
            onClick: async () => {
              const newOwnerId = action === 'transfer' ? parseInt(prompt('New owner user ID:'), 10) : null;
              if (action === 'transfer' && (!newOwnerId || isNaN(newOwnerId))) return;
              try {
                await api.post('/admin/disputes/' + d.id + '/resolve', { action, new_owner_id: newOwnerId, note: '' });
                toast('Dispute resolved.', { type: 'success' });
                loadPanel(TABS.find((tab) => tab.key === 'disputes'));
              } catch (error) {
                toast(notReadyMessage(error, 'Could not resolve dispute.'), { type: 'error' });
              }
            },
          }));
        });
        row.appendChild(actions);
        list.appendChild(row);
      });
      panel.appendChild(list);
    },

    content(panel, data) {
      // This is a multi-tab section for posts, comments, groups
      const tabs = el('div', { className: 'row row--wrap', style: { marginBottom: '12px' } });
      const contentPanel = el('div', { className: 'card' });
      panel.appendChild(tabs);
      panel.appendChild(contentPanel);

      const contentTabs = [
        { key: 'posts', label: 'Posts', endpoint: '/admin/posts' },
        { key: 'comments', label: 'Comments', endpoint: '/admin/comments' },
        { key: 'groups', label: 'Groups', endpoint: '/admin/groups' },
      ];
      let activeContentTab = 'posts';

      function paintContentTabs() {
        clear(tabs);
        contentTabs.forEach((tab) => {
          const btn = el('button', {
            className: 'btn btn--sm ' + (tab.key === activeContentTab ? 'btn--primary' : 'btn--ghost'),
            attrs: { type: 'button' },
            text: tab.label,
            onClick: () => {
              activeContentTab = tab.key;
              paintContentTabs();
              loadContentTab(tab);
            },
          });
          tabs.appendChild(btn);
        });
      }

      async function loadContentTab(tab) {
        clear(contentPanel);
        contentPanel.appendChild(el('p', { className: 'muted small', text: 'Loading…' }));
        try {
          const { data } = await api.get(tab.endpoint, { query: { limit: 50 } });
          clear(contentPanel);
          const items = (data && (data.items || data)) || [];
          if (!items.length) {
            contentPanel.appendChild(emptyState({ icon: 'info', title: 'No ' + tab.label.toLowerCase(), text: 'Nothing to show.' }));
            return;
          }
          const table = el('table', { className: 'table' });
          const head = el('thead');
          if (tab.key === 'posts') {
            head.appendChild(el('tr', {}, [
              el('th', { text: 'ID' }), el('th', { text: 'Author' }), el('th', { text: 'Visibility' }), el('th', { text: 'Created' }), el('th', { text: '' }),
            ]));
          } else if (tab.key === 'comments') {
            head.appendChild(el('tr', {}, [
              el('th', { text: 'ID' }), el('th', { text: 'Author' }), el('th', { text: 'Post' }), el('th', { text: 'Created' }), el('th', { text: '' }),
            ]));
          } else {
            head.appendChild(el('tr', {}, [
              el('th', { text: 'ID' }), el('th', { text: 'Name' }), el('th', { text: 'Owner' }), el('th', { text: 'Members' }), el('th', { text: '' }),
            ]));
          }
          table.appendChild(head);
          const tbody = el('tbody');
          items.forEach((item) => {
            const tr = el('tr', {});
            if (tab.key === 'posts') {
              tr.appendChild(el('td', { text: String(item.id) }));
              tr.appendChild(el('td', { className: 'wrap', text: userLabel(item.author, item.author_id) }));
              tr.appendChild(el('td', { text: item.visibility || '-' }));
              tr.appendChild(el('td', { text: formatRelative(item.created_at) }));
              tr.appendChild(el('td', {}, [
                el('button', {
                  className: 'btn btn--sm btn--danger',
                  attrs: { type: 'button' },
                  text: 'Delete',
                  onClick: async () => {
                    if (!confirm('Delete this post?')) return;
                    try {
                      await api.del('/admin/posts/' + item.id);
                      toast('Post deleted.', { type: 'success' });
                      loadContentTab(tab);
                    } catch (error) {
                      toast(notReadyMessage(error, 'Could not delete post.'), { type: 'error' });
                    }
                  },
                }),
              ]));
            } else if (tab.key === 'comments') {
              tr.appendChild(el('td', { text: String(item.id) }));
              tr.appendChild(el('td', { className: 'wrap', text: userLabel(item.author, item.author_id) }));
              tr.appendChild(el('td', { className: 'wrap', text: 'Post #' + (item.post_id || '-') }));
              tr.appendChild(el('td', { text: formatRelative(item.created_at) }));
              tr.appendChild(el('td', {}, [
                el('button', {
                  className: 'btn btn--sm btn--danger',
                  attrs: { type: 'button' },
                  text: 'Delete',
                  onClick: async () => {
                    if (!confirm('Delete this comment?')) return;
                    try {
                      await api.del('/admin/comments/' + item.id);
                      toast('Comment deleted.', { type: 'success' });
                      loadContentTab(tab);
                    } catch (error) {
                      toast(notReadyMessage(error, 'Could not delete comment.'), { type: 'error' });
                    }
                  },
                }),
              ]));
            } else {
              tr.appendChild(el('td', { text: String(item.id) }));
              tr.appendChild(el('td', { className: 'wrap', text: item.name || '-' }));
              tr.appendChild(el('td', { className: 'wrap', text: userLabel(item.owner, item.owner_id) }));
              tr.appendChild(el('td', { text: String(item.member_count || 0) }));
              tr.appendChild(el('td', {}, [
                el('button', {
                  className: 'btn btn--sm btn--danger',
                  attrs: { type: 'button' },
                  text: 'Delete',
                  onClick: async () => {
                    if (!confirm('Delete this group?')) return;
                    try {
                      await api.del('/admin/groups/' + item.id);
                      toast('Group deleted.', { type: 'success' });
                      loadContentTab(tab);
                    } catch (error) {
                      toast(notReadyMessage(error, 'Could not delete group.'), { type: 'error' });
                    }
                  },
                }),
              ]));
            }
            tbody.appendChild(tr);
          });
          table.appendChild(tbody);
          contentPanel.appendChild(table);
        } catch (error) {
          clear(contentPanel);
          contentPanel.appendChild(notReady(error, tab.label));
        }
      }

      paintContentTabs();
      loadContentTab(contentTabs[0]);
    },

    withdrawals(panel, data) {
      const withdrawals = (data && (data.items || data)) || [];
      if (!withdrawals.length) {
        panel.appendChild(emptyState({ icon: 'wallet', title: 'No withdrawals', text: 'No pending withdrawals.' }));
        return;
      }
      const table = el('table', { className: 'table' });
      const head = el('thead');
      head.appendChild(el('tr', {}, [
        el('th', { text: 'ID' }), el('th', { text: 'User' }), el('th', { text: 'Amount' }), el('th', { text: 'Status' }), el('th', { text: 'Created' }), el('th', { text: '' }),
      ]));
      table.appendChild(head);
      const tbody = el('tbody');
      withdrawals.forEach((w) => {
        tbody.appendChild(el('tr', {}, [
          el('td', { text: String(w.id) }),
          el('td', { className: 'wrap', text: userLabel(w.user, w.user_id) }),
          el('td', { text: String(w.amount_units || 0) + ' coins' }),
          el('td', { text: w.status || 'pending' }),
          el('td', { text: formatRelative(w.created_at) }),
          el('td', {}, [
            el('button', {
              className: 'btn btn--sm btn--primary',
              attrs: { type: 'button' },
              text: 'Approve',
              onClick: async () => {
                try {
                  await api.post('/admin/withdrawals/' + w.id + '/review', { action: 'approve', note: '' });
                  toast('Withdrawal approved.', { type: 'success' });
                  loadPanel(TABS.find((tab) => tab.key === 'withdrawals'));
                } catch (error) {
                  toast(notReadyMessage(error, 'Could not approve.'), { type: 'error' });
                }
              },
            }),
            el('button', {
              className: 'btn btn--sm btn--danger',
              attrs: { type: 'button' },
              text: 'Reject',
              onClick: async () => {
                try {
                  await api.post('/admin/withdrawals/' + w.id + '/review', { action: 'reject', note: '' });
                  toast('Withdrawal rejected.', { type: 'success' });
                  loadPanel(TABS.find((tab) => tab.key === 'withdrawals'));
                } catch (error) {
                  toast(notReadyMessage(error, 'Could not reject.'), { type: 'error' });
                }
              },
            }),
          ]),
        ]));
      });
      table.appendChild(tbody);
      panel.appendChild(table);
    },

    payments(panel, data) {
      const requests = (data && (data.items || data)) || [];
      if (!requests.length) {
        panel.appendChild(emptyState({
          icon: 'wallet',
          title: 'No bank transfers',
          text: 'The members who pay by bank transfer and send their receipt are listed here.',
        }));
        return;
      }

      const table = el('table', { className: 'table' });
      const head = el('thead');
      head.appendChild(el('tr', {}, [
        el('th', { text: 'ID' }),
        el('th', { text: 'Member' }),
        el('th', { text: 'Amount' }),
        el('th', { text: 'Reference' }),
        el('th', { text: 'Receipt' }),
        el('th', { text: 'Status' }),
        el('th', { text: '' }),
      ]));
      table.appendChild(head);

      const tbody = el('tbody');
      requests.forEach((request) => {
        tbody.appendChild(el('tr', {}, [
          el('td', { text: String(request.id) }),
          el('td', { className: 'wrap', text: request.member_name || request.member_username || ('User #' + request.user_id) }),
          el('td', { text: money(request.amount_minor, request.currency) }),
          el('td', { className: 'wrap', text: request.reference || '-' }),
          el('td', {}, [
            request.evidence_url
              ? el('button', {
                className: 'btn btn--sm',
                attrs: { type: 'button' },
                text: 'Receipt',
                onClick: () => openSheet({
                  title: 'The receipt of ' + (request.member_name || request.member_username || 'the member'),
                  body: el('img', {
                    attrs: { src: request.evidence_url, alt: 'The receipt of the bank transfer', style: { width: '100%', 'border-radius': '12px' } },
                  }),
                }),
              })
              : el('span', { className: 'tiny muted', text: 'none' }),
          ]),
          el('td', { text: request.status || 'pending' }),
          el('td', {}, [
            el('button', {
              className: 'btn btn--sm btn--primary',
              attrs: { type: 'button' },
              text: 'Confirm',
              onClick: async () => {
                try {
                  await api.post('/admin/payment-requests/' + request.id + '/review', { action: 'approve', note: 'Confirmed by an administrator' });
                  toast('The payment is confirmed and the coins are on the account.', { type: 'success' });
                  loadPanel(TABS.find((tab) => tab.key === 'payments'));
                } catch (error) {
                  toast(notReadyMessage(error, 'Could not confirm the payment.'), { type: 'error' });
                }
              },
            }),
            el('button', {
              className: 'btn btn--sm btn--danger',
              attrs: { type: 'button' },
              text: 'Refuse',
              onClick: async () => {
                // The member has to know why, so the reason is asked for.
                const values = await openFormSheet({
                  title: 'Refuse the payment',
                  intro: 'The member sees this reason and sends the proof again.',
                  submitText: 'Refuse the payment',
                  fields: [
                    { name: 'note', label: 'Why the payment is refused', type: 'textarea', placeholder: 'e.g. The reference does not match the amount.' },
                  ],
                  validate: (form) => (form.note ? '' : 'Say why the payment is refused.'),
                });
                if (!values) return;
                try {
                  await api.post('/admin/payment-requests/' + request.id + '/review', { action: 'reject', note: values.note });
                  toast('The payment is refused. The member can send the proof again.', { type: 'success' });
                  loadPanel(TABS.find((tab) => tab.key === 'payments'));
                } catch (error) {
                  toast(notReadyMessage(error, 'Could not refuse the payment.'), { type: 'error' });
                }
              },
            }),
          ]),
        ]));
      });
      table.appendChild(tbody);
      panel.appendChild(table);
    },

    accounting(panel, data) {
      const books = (data && (data.data || data)) || {};
      const grid = el('div', { className: 'admin__grid' });
      const cards = [
        { label: 'Cash received (' + (books.currency || 'NGN') + ')', value: money(books.cash_minor, books.currency) },
        { label: 'Coins sold', value: String(books.coins_sold || 0) },
        { label: 'Sold for (' + (books.currency || 'NGN') + ')', value: money(books.sold_minor, books.currency) },
        { label: 'Kept of the sales (' + (books.currency || 'NGN') + ')', value: money(books.revenue_minor, books.currency) },
        { label: 'Commission on the sales', value: String(books.commission_units || 0) + ' units' },
        { label: 'Coins in circulation', value: String(books.coins_in_wallet || 0) + ' units' },
        { label: 'Bank transfers waiting', value: String(books.pending_payment_requests || 0) },
        { label: 'Payouts waiting', value: String(books.pending_withdrawals || 0) },
      ];
      cards.forEach((card) => {
        grid.appendChild(el('div', { className: 'stat' }, [
          el('div', { className: 'stat__value', text: String(card.value) }),
          el('div', { className: 'stat__label', text: card.label }),
        ]));
      });
      panel.appendChild(grid);

      const causes = Array.isArray(books.by_cause) ? books.by_cause : [];
      if (causes.length) {
        panel.appendChild(el('h2', { className: 'card__title', text: 'What the members did with their coins' }));
        const table = el('table', { className: 'table' });
        const head = el('thead');
        head.appendChild(el('tr', {}, [
          el('th', { text: 'Cause' }), el('th', { text: 'In' }), el('th', { text: 'Out' }),
        ]));
        table.appendChild(head);
        const tbody = el('tbody');
        causes.forEach((cause) => {
          tbody.appendChild(el('tr', {}, [
            el('td', { text: cause.label || cause.cause || '' }),
            el('td', { text: String(cause.credit || 0) }),
            el('td', { text: String(cause.debit || 0) }),
          ]));
        });
        table.appendChild(tbody);
        panel.appendChild(table);
      }
    },

    wallets(panel, data) {
      const wallets = (data && (data.items || data)) || [];
      if (!wallets.length) {
        panel.appendChild(emptyState({ icon: 'wallet', title: 'No wallets', text: 'No wallets found.' }));
        return;
      }
      const table = el('table', { className: 'table' });
      const head = el('thead');
      head.appendChild(el('tr', {}, [
        el('th', { text: 'User' }), el('th', { text: 'Balance' }), el('th', { text: 'Frozen' }), el('th', { text: '' }),
      ]));
      table.appendChild(head);
      const tbody = el('tbody');
      wallets.forEach((w) => {
        tbody.appendChild(el('tr', {}, [
          el('td', { className: 'wrap', text: userLabel(w.user, w.user_id) }),
          el('td', { text: String(w.balance_units || 0) + ' coins' }),
          el('td', { text: w.frozen ? 'Yes' : 'No' }),
          el('td', {}, [
            el('button', {
              className: 'btn btn--sm ' + (w.frozen ? 'btn--ghost' : 'btn--danger'),
              attrs: { type: 'button' },
              text: w.frozen ? 'Unfreeze' : 'Freeze',
              onClick: async () => {
                const reason = prompt('Reason:') || '';
                try {
                  await api.post('/admin/wallets/' + w.user_id + '/freeze', { frozen: !w.frozen, reason });
                  toast(w.frozen ? 'Wallet unfrozen.' : 'Wallet frozen.', { type: 'success' });
                  loadPanel(TABS.find((tab) => tab.key === 'wallets'));
                } catch (error) {
                  toast(notReadyMessage(error, 'Could not update wallet.'), { type: 'error' });
                }
              },
            }),
          ]),
        ]));
      });
      table.appendChild(tbody);
      panel.appendChild(table);
    },

    announcements(panel, data) {
      const announcements = (data && (data.items || data)) || [];
      const list = el('div', { className: 'stack stack--sm' });
      announcements.forEach((a) => {
        const row = el('div', { className: 'list__item' });
        const text = el('div', { className: 'grow' });
        text.appendChild(el('div', { className: 'small strong', text: a.title || 'Announcement' }));
        text.appendChild(el('div', { className: 'tiny muted', text: a.body || '' }));
        text.appendChild(el('div', { className: 'tiny faint', text: formatRelative(a.created_at) + ' · ' + (a.level || 'info') }));
        row.appendChild(text);
        row.appendChild(el('button', {
          className: 'btn btn--sm btn--danger',
          attrs: { type: 'button' },
          text: 'Delete',
          onClick: async () => {
            if (!confirm('Delete this announcement?')) return;
            try {
              await api.del('/admin/announcements/' + a.id);
              toast('Announcement deleted.', { type: 'success' });
              loadPanel(TABS.find((tab) => tab.key === 'announcements'));
            } catch (error) {
              toast(notReadyMessage(error, 'Could not delete.'), { type: 'error' });
            }
          },
        }));
        list.appendChild(row);
      });
      if (!announcements.length) {
        list.appendChild(el('p', { className: 'small muted', text: 'No announcements yet.' }));
      }
      // Add form
      const form = el('div', { className: 'stack stack--sm', style: { marginTop: '16px', paddingTop: '16px', borderTop: '1px solid var(--border)' } });
      form.appendChild(el('div', { className: 'small strong', text: 'Create announcement' }));
      const titleInput = el('input', { className: 'input', attrs: { type: 'text', placeholder: 'Title', maxlength: '200' } });
      const bodyInput = el('textarea', { className: 'input', attrs: { rows: '3', placeholder: 'Body (optional)', maxlength: '4000' } });
      const levelSelect = el('select', { className: 'select' });
      ['info', 'warning', 'critical'].forEach((v) => levelSelect.appendChild(el('option', { attrs: { value: v }, text: v })));
      const addBtn = el('button', {
        className: 'btn btn--primary btn--sm',
        attrs: { type: 'button' },
        text: 'Create',
        onClick: async () => {
          const title = titleInput.value.trim();
          const body = bodyInput.value.trim();
          const level = levelSelect.value;
          if (!title) {
            toast('Title is required.', { type: 'error' });
            return;
          }
          try {
            await api.post('/admin/announcements', { title, body: body || null, level });
            toast('Announcement created.', { type: 'success' });
            titleInput.value = '';
            bodyInput.value = '';
            loadPanel(TABS.find((tab) => tab.key === 'announcements'));
          } catch (error) {
            toast(notReadyMessage(error, 'Could not create announcement.'), { type: 'error' });
          }
        },
      });
      form.appendChild(titleInput);
      form.appendChild(bodyInput);
      form.appendChild(levelSelect);
      form.appendChild(addBtn);
      list.appendChild(form);
      panel.appendChild(list);
    },

    /* -------------------------------------------------------------- */
    /* Business profiles                                                */
    /* -------------------------------------------------------------- */

    business(panel, data) {
      const profiles = (data && (data.items || data)) || [];
      const list = el('div', { className: 'list' });

      if (!profiles.length) {
        panel.appendChild(emptyState({
          icon: 'briefcase',
          title: 'No business profile yet',
          text: 'When a verified member opens a shop-front it appears here for the review.',
        }));
      }

      profiles.forEach((profile) => {
        const row = el('div', { className: 'list__item' });
        const text = el('div', { className: 'grow' });
        text.appendChild(el('div', { className: 'small strong', text: profile.name || ('Profile #' + profile.id) }));
        text.appendChild(el('div', { className: 'tiny muted', text: (profile.category || 'general') + ' · ' + (profile.city || 'no city') }));
        text.appendChild(el('div', { className: 'tiny faint', text: 'Owner #' + (profile.owner_user_id || '-') + ' · ' + (profile.slug || '') }));
        row.appendChild(text);

        row.appendChild(el('span', {
          className: 'badge ' + (profile.status === 'active' ? 'badge--success' : (profile.status === 'pending_review' ? 'badge--warning' : 'badge--neutral')),
          text: profile.status || 'draft',
        }));

        if (profile.status === 'pending_review') {
          const actions = el('div', { className: 'row' });
          [['approve', 'btn--primary'], ['suspend', 'btn--ghost'], ['reject', 'btn--danger']].forEach(([action, style]) => {
            actions.appendChild(el('button', {
              className: 'btn btn--sm ' + style,
              attrs: { type: 'button' },
              text: action,
              onClick: async () => {
                try {
                  await api.post('/business/admin/profiles/' + profile.id + '/review', { action });
                  toast('The profile was ' + action + 'd.', { type: 'success' });
                  loadPanel(TABS.find((tab) => tab.key === 'business'));
                } catch (error) {
                  toast(notReadyMessage(error, 'Could not review the profile.'), { type: 'error' });
                }
              },
            }));
          });
          row.appendChild(actions);
        }
        list.appendChild(row);
      });

      if (profiles.length) panel.appendChild(list);

      // The slot grants.
      const slotBlock = el('div', { className: 'stack stack--sm' });
      slotBlock.appendChild(el('div', { className: 'strong small', text: 'Extra profile slots' }));
      slotBlock.appendChild(el('p', {
        className: 'tiny muted',
        text: 'A grant lets an account open another shop-front. The account still has to pay for it, and the payment is the money side of the same decision.',
      }));

      const grantButton = el('button', {
        className: 'btn btn--sm btn--ghost',
        attrs: { type: 'button' },
        onClick: async () => {
          const values = await openFormSheet({
            title: 'Grant an extra business profile',
            intro: 'The account must have enough coins to pay for the slot afterwards.',
            submitText: 'Grant',
            fields: [
              { name: 'user_id', label: 'User id', type: 'number', required: true },
              { name: 'price_units', label: 'Price in coins', type: 'number', value: 5000 },
              { name: 'note', label: 'Note', type: 'text' },
            ],
          });
          if (!values) return;
          try {
            await api.post('/business/admin/slots/grant', {
              user_id: parseInt(values.user_id, 10),
              price_units: parseInt(values.price_units, 10) || 0,
              note: values.note || '',
            });
            toast('The slot has been granted.', { type: 'success' });
          } catch (error) {
            toast(notReadyMessage(error, 'Could not grant the slot.'), { type: 'error' });
          }
        },
      }, [icon('plus', { size: 14 }), el('span', { text: 'Grant a slot' })]);
      slotBlock.appendChild(grantButton);

      api.get('/business/admin/slots').then(({ data: slotData }) => {
        const slots = (slotData && (slotData.items || slotData)) || [];
        if (!slots.length) return;
        const slotList = el('div', { className: 'list' });
        slots.forEach((slot) => {
          const row = el('div', { className: 'list__item' });
          row.appendChild(el('div', { className: 'grow' }, [
            el('div', { className: 'small', text: 'User #' + slot.user_id + ' · slot ' + slot.slot_index }),
            el('div', { className: 'tiny muted', text: slot.source + ' · ' + slot.status + (slot.price_units ? ' · ' + slot.price_units + ' coins' : '') }),
          ]));
          if (slot.status === 'available') {
            row.appendChild(el('button', {
              className: 'btn btn--sm btn--danger',
              attrs: { type: 'button' },
              text: 'revoke',
              onClick: async () => {
                try {
                  await api.post('/business/admin/slots/' + slot.id + '/revoke', {});
                  toast('The slot has been revoked.', { type: 'success' });
                } catch (error) {
                  toast(notReadyMessage(error, 'Could not revoke the slot.'), { type: 'error' });
                }
              },
            }));
          }
          slotList.appendChild(row);
        });
        slotBlock.appendChild(slotList);
      }).catch(() => {
        slotBlock.appendChild(el('p', { className: 'tiny muted', text: 'The slot list is not available to this account.' }));
      });

      panel.appendChild(slotBlock);
    },

    /* -------------------------------------------------------------- */
    /* Advertising                                                     */
    /* -------------------------------------------------------------- */

    ads(panel, data) {
      const campaigns = (data && (data.items || data)) || [];

      panel.appendChild(el('div', { className: 'row row--between' }, [
        el('div', { className: 'grow' }, [
          el('div', { className: 'strong small', text: 'Campaigns' }),
          el('div', { className: 'tiny muted', text: 'The budget leaves the wallet once at the approval and the used part is settled to the revenue.' }),
        ]),
        el('button', {
          className: 'btn btn--sm btn--ghost',
          attrs: { type: 'button' },
          text: 'Settle the escrow',
          onClick: async () => {
            try {
              const result = await api.post('/ads/admin/settle', {});
              const moved = (result.data && result.data.units_moved) || 0;
              toast('Settled ' + formatValue(moved) + ' units.', { type: 'success' });
              loadPanel(TABS.find((tab) => tab.key === 'ads'));
            } catch (error) {
              toast(notReadyMessage(error, 'Could not settle the escrow.'), { type: 'error' });
            }
          },
        }),
      ]));

      const list = el('div', { className: 'list' });
      if (!campaigns.length) {
        list.appendChild(el('div', { className: 'list__item' }, [el('span', { className: 'muted small', text: 'No campaign yet.' })]));
      }
      campaigns.forEach((campaign) => {
        const row = el('div', { className: 'list__item' });
        row.appendChild(el('div', { className: 'grow' }, [
          el('div', { className: 'small strong', text: campaign.title || ('Campaign #' + campaign.id) }),
          el('div', { className: 'tiny muted', text: (campaign.pricing_model || 'cpm') + ' · ' + formatValue(campaign.spent_units) + ' of ' + formatValue(campaign.budget_units) + ' units spent' }),
          el('div', { className: 'tiny faint', text: formatValue(campaign.impressions) + ' impressions · ' + formatValue(campaign.reach) + ' reached · ' + formatValue(campaign.clicks) + ' clicks' }),
        ]));
        row.appendChild(el('span', {
          className: 'badge ' + (campaign.status === 'live' ? 'badge--success' : (campaign.status === 'pending_review' ? 'badge--warning' : 'badge--neutral')),
          text: campaign.status || '-',
        }));

        const actions = el('div', { className: 'row' });
        const available = {
          pending_review: ['approve', 'reject'],
          live: ['pause', 'end'],
          paused: ['resume', 'end'],
        }[campaign.status] || [];
        available.forEach((action) => {
          actions.appendChild(el('button', {
            className: 'btn btn--sm ' + (action === 'approve' || action === 'resume' ? 'btn--primary' : (action === 'reject' || action === 'end' ? 'btn--danger' : 'btn--ghost')),
            attrs: { type: 'button' },
            text: action,
            onClick: async () => {
              try {
                await api.post('/ads/admin/campaigns/' + campaign.id + '/review', { action });
                toast('The campaign was ' + action + 'd.', { type: 'success' });
                loadPanel(TABS.find((tab) => tab.key === 'ads'));
              } catch (error) {
                toast(notReadyMessage(error, 'Could not change the campaign.'), { type: 'error' });
              }
            },
          }));
        });
        row.appendChild(actions);
        list.appendChild(row);
      });
      panel.appendChild(list);

      // The placements and the money.
      const blocks = el('div', { className: 'stack stack--sm' });

      api.get('/ads/admin/placements').then(({ data: placementData }) => {
        const placements = (placementData && (placementData.items || placementData)) || [];
        if (!placements.length) return;
        const block = el('div', { className: 'stack stack--sm' });
        block.appendChild(el('div', { className: 'strong small', text: 'Placements' }));
        const placementList = el('div', { className: 'list' });
        placements.forEach((placement) => {
          placementList.appendChild(el('div', { className: 'list__item' }, [
            el('div', { className: 'grow' }, [
              el('div', { className: 'small', text: placement.name || placement.key }),
              el('div', { className: 'tiny muted', text: (placement.surface || 'feed') + ' · CPM ' + formatValue(placement.cpm_units) + ' · reach ' + formatValue(placement.cpp_units) }),
            ]),
            el('span', { className: 'badge ' + (placement.is_active ? 'badge--success' : 'badge--neutral'), text: placement.is_active ? 'on sale' : 'off' }),
          ]));
        });
        block.appendChild(placementList);
        blocks.appendChild(block);
      }).catch(() => { /* the placements are optional for this account */ });

      api.get('/ads/admin/revenue').then(({ data: revenueData }) => {
        const revenue = revenueData || {};
        const block = el('div', { className: 'admin__grid' });
        Object.entries(revenue).forEach(([key, value]) => {
          if (value === null || typeof value === 'object') return;
          block.appendChild(el('div', { className: 'stat' }, [
            el('div', { className: 'stat__value', text: formatValue(value) }),
            el('div', { className: 'stat__label', text: key.replace(/_/g, ' ') }),
          ]));
        });
        blocks.appendChild(block);
      }).catch(() => { /* the revenue report is optional for this account */ });

      panel.appendChild(blocks);
    },

    /* -------------------------------------------------------------- */
    /* Community governance                                           */
    /* -------------------------------------------------------------- */

    governance(panel, data) {
      const elections = (data && (data.items || data)) || [];

      panel.appendChild(el('div', { className: 'row row--between' }, [
        el('div', { className: 'grow' }, [
          el('div', { className: 'strong small', text: 'Elections' }),
          el('div', { className: 'tiny muted', text: 'These are community elections run inside JiSo. They are not government elections and they have no legal status.' }),
        ]),
        el('button', {
          className: 'btn btn--sm btn--ghost',
          attrs: { type: 'button' },
          text: 'New election',
          onClick: async () => {
            const values = await openFormSheet({
              title: 'Call an election',
              intro: 'The result stays sealed until the ballot closes.',
              submitText: 'Create',
              fields: [
                { name: 'title', label: 'Title', type: 'text', required: true },
                { name: 'description', label: 'What is being decided', type: 'textarea', rows: 3 },
                { name: 'scope_type', label: 'Scope', type: 'select', value: 'ward', options: [
                  { value: 'state', label: 'State' },
                  { value: 'lga', label: 'Local government area' },
                  { value: 'ward', label: 'Ward' },
                ] },
                { name: 'scope_name', label: 'Name of the area', type: 'text' },
                { name: 'ballot_secrecy', label: 'Ballot', type: 'select', value: 'secret', options: [
                  { value: 'secret', label: 'Secret - only the totals are published' },
                  { value: 'transparent', label: 'Transparent - the voter is recorded against the choice' },
                ] },
                { name: 'positions', label: 'Positions (one per line)', type: 'textarea', rows: 3, value: 'Chair' },
              ],
            });
            if (!values) return;
            try {
              await api.post('/governance/admin/elections', {
                title: values.title,
                description: values.description,
                scope_type: values.scope_type,
                scope_name: values.scope_name,
                ballot_secrecy: values.ballot_secrecy,
                positions: String(values.positions || '').split('\n').map((line) => line.trim()).filter(Boolean).map((line) => ({ title: line })),
              });
              toast('The election has been created.', { type: 'success' });
              loadPanel(TABS.find((tab) => tab.key === 'governance'));
            } catch (error) {
              toast(notReadyMessage(error, 'Could not create the election.'), { type: 'error' });
            }
          },
        }),
      ]));

      const list = el('div', { className: 'list' });
      if (!elections.length) {
        list.appendChild(el('div', { className: 'list__item' }, [el('span', { className: 'muted small', text: 'No election yet.' })]));
      }
      elections.forEach((election) => {
        const row = el('div', { className: 'list__item' });
        row.appendChild(el('div', { className: 'grow' }, [
          el('div', { className: 'small strong', text: election.title || ('Election #' + election.id) }),
          el('div', { className: 'tiny muted', text: (election.scope_name || election.scope_type) + ' · ' + formatValue(election.candidate_count) + ' candidates · ' + formatValue(election.vote_count) + ' votes' }),
          el('div', { className: 'tiny faint', text: 'The ballot is ' + election.ballot_secrecy }),
        ]));
        row.appendChild(el('span', {
          className: 'badge ' + (election.status === 'published' ? 'badge--success' : (election.status === 'voting_open' ? 'badge--accent' : 'badge--neutral')),
          text: election.status,
        }));

        const actions = el('div', { className: 'row' });
        const stages = {
          draft: ['open-nominations'],
          nomination_open: ['open-voting'],
          voting_open: ['close'],
          closed: ['publish'],
        }[election.status] || [];
        stages.forEach((action) => {
          actions.appendChild(el('button', {
            className: 'btn btn--sm btn--primary',
            attrs: { type: 'button' },
            text: action.replace('open-', 'open '),
            onClick: async () => {
              try {
                await api.post('/governance/admin/elections/' + election.id + '/transition', { action });
                toast('The election moved to ' + action + '.', { type: 'success' });
                loadPanel(TABS.find((tab) => tab.key === 'governance'));
              } catch (error) {
                toast(notReadyMessage(error, 'Could not change the stage of the election.'), { type: 'error' });
              }
            },
          }));
        });
        row.appendChild(actions);
        list.appendChild(row);
      });
      panel.appendChild(list);
    },

    cron(panel, data) {
      const cron = data || {};
      if (!cron || Object.keys(cron).length === 0) {
        panel.appendChild(emptyState({ icon: 'clock', title: 'No cron data', text: 'Cron status not available.' }));
        return;
      }
      const grid = el('div', { className: 'admin__grid' });
      Object.entries(cron).forEach(([key, value]) => {
        const card = el('div', { className: 'stat' });
        card.appendChild(el('div', { className: 'stat__label', text: key }));
        card.appendChild(el('div', { className: 'stat__value', text: typeof value === 'object' ? JSON.stringify(value) : String(value) }));
        grid.appendChild(card);
      });
      panel.appendChild(grid);
    },
};
  
  async function editSetting(setting) {
    const type = String(setting.value_type || 'string');
    const current = setting.value === null || setting.value === undefined ? '' : String(setting.value);
    const field = type === 'bool'
      ? { name: 'value', label: 'Value', type: 'select', value: current ? '1' : '0', options: [{ value: '1', label: 'On' }, { value: '0', label: 'Off' }] }
      : { name: 'value', label: 'Value', type: type === 'int' || type === 'float' ? 'number' : 'text', value: current, min: setting.min_value, max: setting.max_value };
    const values = await openFormSheet({
      title: 'Edit ' + (setting.label || setting.key),
      intro: setting.description || '',
      submitText: 'Save',
      fields: [field, { name: 'reason', label: 'Reason (optional)', type: 'textarea', rows: 2, placeholder: 'Why is this changing?' }],
      validate: (form) => form.value === '' ? 'A value is required.' : '',
    });
    if (!values) return;
    try {
      await api.put('/admin/settings/' + encodeURIComponent(setting.key || setting.setting_key), {
        value: type === 'int' ? parseInt(values.value, 10) : (type === 'float' ? parseFloat(values.value) : (type === 'bool' ? values.value === '1' : values.value)),
        reason: values.reason || '',
      });
      toast('Setting updated.', { type: 'success' });
      loadPanel(TABS.find((tab) => tab.key === 'settings'));
    } catch (error) {
      toast(notReadyMessage(error, 'Could not update setting.'), { type: 'error' });
    }
  }

  async function openReportDetail(report) {
    const body = el('div', { className: 'stack' });
    body.appendChild(el('div', { className: 'small strong', text: 'Report #' + (report.id || '-') }));
    body.appendChild(el('div', { className: 'tiny muted', text: 'Category: ' + (report.category || '-') + ' · Target: ' + (report.target_type || '-') + ' #' + (report.target_id || '-') }));
    body.appendChild(el('div', { className: 'tiny faint', text: 'Status: ' + (report.status || 'open') + ' · ' + formatRelative(report.created_at) }));
    if (report.details) body.appendChild(el('div', { className: 'small', style: { marginTop: '8px' }, text: report.details }));
    
    const actionsList = [
      { action: 'warn', label: 'Warn user' },
      { action: 'mute', label: 'Mute user' },
      { action: 'restrict', label: 'Restrict user' },
      { action: 'remove_content', label: 'Remove content' },
    ];
    // Super admin only actions
    if (hasFeature('users.role')) { // super_admin can change roles
      actionsList.push(
        { action: 'suspend', label: 'Suspend user', danger: true },
        { action: 'ban', label: 'Ban user', danger: true },
        { action: 'freeze_wallet', label: 'Freeze wallet', danger: true }
      );
    }
    actionsList.push(
      { action: 'resolve', label: 'Resolve (no action)', variant: 'primary' }
    );

    actionsList.forEach((a) => {
      const btn = el('button', {
        className: 'btn btn--sm btn--block ' + (a.danger ? 'btn--danger' : (a.variant === 'primary' ? 'btn--primary' : 'btn--ghost')),
        attrs: { type: 'button' },
        text: a.label,
        onClick: async () => {
          try {
            if (a.action === 'resolve') {
              await api.post('/admin/reports/' + report.id + '/resolve', { resolution: 'Resolved by admin.' });
            } else {
              await api.post('/admin/reports/' + report.id + '/actions', { action: a.action, detail: '' });
            }
            toast('Action applied.', { type: 'success' });
            loadPanel(TABS.find((tab) => tab.key === 'reports'));
          } catch (error) {
            toast(notReadyMessage(error, 'Could not apply action.'), { type: 'error' });
          }
        },
      });
      body.appendChild(btn);
    });

    await openModal({ title: 'Report Detail', body, dismissible: true });
  }

  async function showHistory(key) {
    const body = el('div', {}, el('p', { className: 'small muted', text: 'Loading the history…' }));
    const done = openSheet({ title: 'History of ' + key, body });
    try {
      const { data } = await api.get('/admin/settings/' + encodeURIComponent(key) + '/history');
      const entries = (data && (data.items || data)) || [];
      mount(body, el('div', { className: 'list' }));
      const list = body.firstChild;
      if (!entries.length) {
        list.appendChild(el('p', { className: 'small muted', text: 'No changes have been recorded.' }));
      }
      entries.forEach((entry) => {
        const row = el('div', { className: 'list__item' });
        const text = el('div', { className: 'grow' });
        text.appendChild(el('div', { className: 'small', text: String(entry.old_value) + ' → ' + String(entry.new_value) }));
        text.appendChild(el('div', { className: 'tiny muted', text: (entry.reason || 'no reason given') + ' · ' + formatRelative(entry.changed_at) }));
        row.appendChild(text);
        row.appendChild(el('button', {
          className: 'btn btn--sm btn--ghost',
          attrs: { type: 'button' },
          text: 'Roll back',
          onClick: async () => {
            try {
              await api.post('/admin/settings/' + encodeURIComponent(key) + '/rollback', { history_id: entry.id });
              toast('The setting was rolled back.', { type: 'success' });
              loadPanel(TABS.find((tab) => tab.key === 'settings'));
            } catch (error) {
              toast(notReadyMessage(error, 'The rollback is not available yet.'), { type: 'error' });
            }
          },
        }));
        list.appendChild(row);
      });
    } catch (error) {
      mount(body, notReady(error, 'The settings history'));
    }
    await done;
  }

  function notReadyMessage(error, fallback) {
    if (error instanceof ApiError && error.notAvailable) return fallback;
    return (error && error.message) || fallback;
  }

  function formatValue(value) {
    if (value === null || value === undefined) return '-';
    if (typeof value === 'number') return value.toLocaleString();
    return String(value);
  }

  /** Turn raw numbers into plain-language sentences. */
  function buildInsights(payload) {
    const lines = [];
    const users = payload.new_users ?? payload.users ?? null;
    const posts = payload.posts ?? null;
    const messages = payload.messages ?? null;
    const revenue = payload.revenue_units ?? payload.revenue ?? null;

    if (users !== null) {
      lines.push('There are ' + formatValue(users) + ' registered accounts on the service right now.');
    }
    if (messages !== null) {
      lines.push('Members sent ' + formatValue(messages) + ' messages in the period you are looking at. A steady number means the app is being used every day.');
    }
    if (posts !== null) {
      lines.push('The feed received ' + formatValue(posts) + ' posts. If this number is much lower than the number of messages, most activity happens in private chats.');
    }
    if (revenue !== null) {
      lines.push('Coins sold in the period add up to ' + formatValue(revenue) + ' units. This is an internal balance, not cash.');
    }
    if (!lines.length && payload.summary) lines.push(String(payload.summary));
    return lines;
  }

  const firstTab = visibleTabs()[0] || TABS[0];
  paintTabs();
  loadPanel(firstTab);
  ctx.setHeader({ title: 'Admin', hidden: true });
  return root;
}
