/**
 * Wallet: balance, coin packages, payments, the statement and transfers.
 *
 * The whole screen is behind the wallet.enabled flag; buying coins is behind
 * wallet.buy_coins and transfers behind wallet.transfers.
 *
 * The money is Nigerian Naira. A member pays with a card through Paystack or
 * Stripe, or with a bank transfer that an administrator confirms by hand.
 */

import { api, ApiError } from '../api.js';
import { hasFeature, serverSetting } from '../store.js';
import {
  clear,
  coinAmount,
  el,
  emptyState,
  formatRelative,
  icon,
  mount,
  money,
  openFormSheet,
  openSheet,
  pendingState,
  toast,
} from '../ui.js';

export function render(ctx) {
  const root = el('div', { className: 'view__inner stack' });

  if (!hasFeature('wallet.enabled')) {
    root.appendChild(emptyState({
      icon: 'wallet',
      title: 'The wallet is not available on your account',
      text: 'Coins, transfers and payouts are switched off for you. Everything else keeps working.',
    }));
    ctx.setHeader({ title: 'Wallet', hidden: true });
    return root;
  }

  const header = el('div', { className: 'row row--between' });
  header.appendChild(el('h1', { className: 'grow', text: 'Wallet' }));
  root.appendChild(header);

  const balanceCard = el('div', { className: 'wallet__balance' });
  root.appendChild(balanceCard);

  const body = el('div', { className: 'stack' });
  root.appendChild(body);

  const transactions = [];
  const packages = [];
  const requests = [];
  let methods = { methods: [], bank_account: {}, bank_ready: false };

  function paintBalance(units) {
    const coin = coinAmount(units);
    clear(balanceCard);
    balanceCard.appendChild(el('div', { className: 'grow' }, [
      el('div', { className: 'small', text: 'Your balance' }),
      el('div', { className: 'wallet__amount', text: coin.value }),
      el('div', { className: 'small', text: coin.name + ' · ' + (serverSetting('wallet.coin_subunits', 100)) + ' units = 1 ' + coin.name }),
    ]));
    if (hasFeature('wallet.buy_coins')) {
      balanceCard.appendChild(el('button', {
        className: 'btn btn--primary',
        attrs: { type: 'button' },
        text: 'Buy coins',
        onClick: openPackages,
      }));
    }
  }

  function paint() {
    clear(body);

    if (hasFeature('wallet.transfers')) {
      body.appendChild(el('div', { className: 'card' }, [
        el('div', { className: 'row row--between' }, [
          el('h2', { className: 'card__title grow', text: 'Send coins' }),
          el('button', {
            className: 'btn btn--sm btn--ghost',
            attrs: { type: 'button' },
            text: 'Transfer',
            onClick: openTransfer,
          }),
        ]),
        el('p', { className: 'small muted', text: 'Transfers between members are instant. The platform never holds cash.' }),
      ]));
    }

    if (packages.length) {
      const section = el('div', { className: 'card' });
      section.appendChild(el('h2', { className: 'card__title', text: 'Coin packages' }));
      const grid = el('div', { className: 'admin__grid' });
      packages.forEach((item) => grid.appendChild(packageCard(item)));
      section.appendChild(grid);
      body.appendChild(section);
    }

    // The bank transfers that wait for the administrator.
    if (requests.length) {
      const section = el('div', { className: 'card' });
      section.appendChild(el('h2', { className: 'card__title', text: 'Your bank transfers' }));
      const list = el('div', { className: 'list' });
      requests.forEach((request) => {
        const state = request.status === 'approved'
          ? 'Confirmed'
          : (request.status === 'rejected' ? 'Refused' : 'Waiting for confirmation');
        const row = el('div', { className: 'list__item list__item--stack' });
        row.appendChild(el('div', { className: 'row row--between' }, [
          el('span', { className: 'strong', text: money(request.amount_minor, request.currency) }),
          el('span', { className: 'chip chip--sm ' + (request.status === 'approved' ? 'chip--success' : (request.status === 'rejected' ? 'chip--danger' : 'chip--warning')), text: state }),
        ]));
        row.appendChild(el('div', { className: 'tiny muted', text: 'Reference ' + (request.reference || '-') + ' · ' + formatRelative(request.created_at) }));
        if (request.status === 'rejected' && request.review_note) {
          row.appendChild(el('div', { className: 'tiny', text: 'The administrator said: ' + request.review_note }));
        }
        if (request.status === 'rejected') {
          row.appendChild(el('button', {
            className: 'btn btn--sm',
            attrs: { type: 'button' },
            text: 'Send the proof again',
            onClick: () => openBankForm(request),
          }));
        }
        list.appendChild(row);
      });
      section.appendChild(list);
      body.appendChild(section);
    }

    // The statement: every movement, its cause and its fee.
    const section = el('div', { className: 'card' });
    section.appendChild(el('h2', { className: 'card__title', text: 'Your statement' }));
    if (!transactions.length) {
      section.appendChild(el('p', { className: 'small muted', text: 'No movements yet.' }));
    } else {
      const list = el('div', { className: 'list' });
      transactions.forEach((entry) => {
        const amount = Number(entry.amount_units || 0);
        const credit = entry.direction === 'credit';
        const row = el('div', { className: 'list__item list__item--stack' });
        row.appendChild(el('div', { className: 'row row--between' }, [
          el('span', { className: 'row' }, [
            el('span', { className: 'coin' }, [
              el('span', { className: 'coin__icon', text: credit ? '+' : '-' }),
              el('span', { text: coinAmount(amount).value }),
            ]),
            el('span', { className: 'small strong', text: entry.cause_label || entry.reference_type || 'Movement' }),
          ]),
          el('span', { className: 'tiny muted', text: formatRelative(entry.created_at) }),
        ]));
        const details = [];
        if (entry.counterparty && entry.counterparty.name) {
          details.push(entry.counterparty.name);
        } else if (entry.counterparty && entry.counterparty.username) {
          details.push('@' + entry.counterparty.username);
        }
        if (entry.fee_units) {
          details.push('fee ' + coinAmount(entry.fee_units).value);
        }
        if (entry.description) {
          details.push(entry.description);
        }
        if (details.length) {
          row.appendChild(el('div', { className: 'tiny muted', text: details.join(' · ') }));
        }
        list.appendChild(row);
      });
      section.appendChild(list);
    }
    body.appendChild(section);
  }

  /**
   * One package of coins.
   */
  function packageCard(item) {
    const card = el('div', { className: 'package' + (item.is_popular ? ' package--popular' : '') });
    card.appendChild(el('div', { className: 'strong', text: item.name }));
    card.appendChild(el('div', { className: 'package__price', text: money(item.price_minor, item.currency) }));
    card.appendChild(el('div', { className: 'small muted', text: (item.coins || 0) + (item.bonus_coins ? ' + ' + item.bonus_coins + ' bonus' : '') + ' coins' }));
    card.appendChild(el('button', {
      className: 'btn btn--primary btn--sm',
      attrs: { type: 'button' },
      text: 'Buy',
      onClick: () => openPaymentMethods(item),
    }));
    return card;
  }

  /**
   * How the member wants to pay: a card through a gateway, or a bank
   * transfer that an administrator confirms.
   */
  async function openPaymentMethods(item) {
    await loadMethods();
    const choices = (methods.methods || []).filter((method) => method.configured);
    if (!choices.length) {
      toast('No payment method is set up on this server yet.', { type: 'error' });
      return;
    }

    const body = el('div', { className: 'stack' }, [
      el('p', { className: 'small muted', text: item.name + ' · ' + (item.coins || 0) + ' coins for ' + money(item.price_minor, item.currency) + '.' }),
    ]);
    const list = el('div', { className: 'stack' });
    choices.forEach((method) => {
      const hint = method.key === 'bank'
        ? 'Pay into the account of the platform and send the receipt.'
        : 'Pay with your card. The coins are there as soon as the payment is confirmed.';
      list.appendChild(el('button', {
        className: 'menu-item',
        attrs: { type: 'button' },
        onClick: async () => {
          if (method.key === 'bank') {
            await openBankForm(null, item);
            return;
          }
          await startCardPayment(item, method.key);
        },
      }, [
        el('span', { className: 'menu-item__badge' }, icon(method.key === 'bank' ? 'wallet' : 'card', { size: 18 })),
        el('span', { className: 'menu-item__text' }, [
          el('span', { className: 'menu-item__label', text: method.label }),
          el('span', { className: 'menu-item__hint', text: hint }),
        ]),
      ]));
    });
    body.appendChild(list);

    await openSheet({ title: 'How do you want to pay?', body, cancelText: 'Cancel' });
  }

  /**
   * Pay with a card through Paystack or Stripe.
   */
  async function startCardPayment(item, provider) {
    try {
      const { data } = await api.post('/wallet/payments', {
        package_id: Number(item.id),
        provider: provider,
      });
      const checkout = (data && data.checkout) || {};
      if (checkout.url) {
        // The gateway shows its own page. The coins arrive through the
        // webhook of the gateway.
        window.open(checkout.url, '_blank', 'noopener');
        toast('The payment page is open in a new tab.', { type: 'success' });
        return;
      }
      toast('The payment could not be started.', { type: 'error' });
    } catch (error) {
      toast((error && error.message) || 'The payment could not be started.', { type: 'error' });
    }
  }

  /**
   * The bank transfer: the member sends the details and the receipt.
   *
   * @param {object|null} request the request that is sent again, if any
   */
  async function openBankForm(request, item) {
    if (!item && request) {
      item = packages.find((entry) => Number(entry.id) === Number(request.package_id)) || {
        id: request.package_id,
        price_minor: request.amount_minor,
        currency: request.currency,
        coins: request.coins,
        name: 'Coins',
      };
    }
    if (!item) return;

    const account = methods.bank_account || {};
    if (!account.number) {
      toast('The bank account is not set on this server yet.', { type: 'error' });
      return;
    }

    const intro = el('div', { className: 'stack' }, [
      el('div', { className: 'card card--soft' }, [
        el('div', { className: 'tiny muted', text: 'Pay into this account' }),
        el('div', { className: 'strong', text: account.name || 'JiSo' }),
        el('div', { className: 'mono', text: account.number }),
        account.bank ? el('div', { className: 'tiny muted', text: account.bank }) : null,
      ]),
      el('p', { className: 'small muted', text: 'Pay ' + money(item.price_minor, item.currency) + ' and send the details of the transfer with a picture of the receipt. An administrator confirms the payment.' }),
    ]);

    const values = await openFormSheet({
      title: request ? 'Send the proof again' : 'Pay with a bank transfer',
      intro,
      submitText: 'Send the proof',
      fields: [
        { name: 'reference', label: 'The reference of your transfer', value: (request && request.reference) || '', placeholder: 'e.g. 1234567890' },
        { name: 'bank', label: 'The bank you paid from', value: (request && request.bank) || '', placeholder: 'e.g. UBA' },
        { name: 'paid_at', label: 'The date of the transfer', type: 'date', value: '' },
        { name: 'evidence', label: 'A picture of the receipt', type: 'file', accept: 'image/*' },
      ],
      validate: (form) => {
        if (!form.reference) return 'Write the reference of your transfer.';
        const files = form.evidence || [];
        if (!files.length) return 'Send a picture of the receipt.';
        return '';
      },
    });
    if (!values) return;

    const files = values.evidence || [];
    const file = files[0];
    if (!file) {
      toast('Send a picture of the receipt.', { type: 'error' });
      return;
    }

    try {
      // The receipt is kept in our own name, even when the platform has seen
      // the same picture before: the administrator has to open the exact
      // picture that belongs to this request.
      const { data } = await api.upload('/media', file, {
        fields: { upload_anyway: '1', kind: 'image' },
      });
      // A picture the platform already knows is not stored twice: the server
      // points at the copy that is already there, and that copy is ours.
      const mediaId = Number(
        (data && (data.id || data.media_id || data.original_media_id)) || 0
      );
      if (!mediaId) {
        toast('The picture could not be uploaded.', { type: 'error' });
        return;
      }
      const payload = {
        package_id: Number(item.id),
        reference: values.reference,
        bank: values.bank,
        paid_at: values.paid_at,
        evidence_media_id: mediaId,
      };
      if (request) {
        await api.post('/wallet/payment-requests/' + Number(request.id) + '/resubmit', payload);
      } else {
        await api.post('/wallet/payment-requests', payload);
      }
      toast('The proof is with the administrator now.', { type: 'success' });
      load();
    } catch (error) {
      toast((error && error.message) || 'The proof could not be sent.', { type: 'error' });
    }
  }

  async function openTransfer() {
    const subunits = Number(serverSetting('wallet.coin_subunits', 100)) || 100;
    const values = await openFormSheet({
      title: 'Send coins',
      intro: 'Only send coins to people you trust. The platform does not mediate trades.',
      submitText: 'Send',
      fields: [
        { name: 'receiver_id', label: 'Receiver id', placeholder: 'User id' },
        { name: 'amount', label: 'Amount', type: 'number', step: '0.01', min: '0' },
      ],
      validate: (form) => {
        if (!form.receiver_id) return 'Who should receive the coins?';
        if (!form.amount || Number(form.amount) <= 0) return 'Enter an amount greater than zero.';
        return '';
      },
    });
    if (!values) return;
    const units = Math.round(Number(values.amount) * subunits);
    try {
      await api.post('/wallet/transfers', { receiver_id: Number(values.receiver_id), amount_units: units });
      toast('The coins have been sent.', { type: 'success' });
      load();
    } catch (error) {
      toast(
        error instanceof ApiError && error.notAvailable
          ? 'Transfers are not available yet.'
          : ((error && error.message) || 'The transfer failed.'),
        { type: 'error' },
      );
    }
  }

  async function loadPackages() {
    try {
      const { data } = await api.get('/wallet/packages');
      packages.length = 0;
      (data && (data.items || data) || []).forEach((item) => packages.push(item));
    } catch (_) {
      packages.length = 0;
    }
  }

  async function loadMethods() {
    try {
      const { data } = await api.get('/wallet/payment-methods');
      methods = data || methods;
    } catch (_) {
      methods = { methods: [], bank_account: {}, bank_ready: false };
    }
  }

  async function loadRequests() {
    try {
      const { data } = await api.get('/wallet/payment-requests');
      requests.length = 0;
      (data && (data.items || data) || []).forEach((item) => requests.push(item));
    } catch (_) {
      requests.length = 0;
    }
  }

  async function load() {
    try {
      const { data } = await api.get('/wallet');
      const units = (data && (data.balance_units !== undefined ? data.balance_units : data.balance)) || 0;
      paintBalance(units);
    } catch (error) {
      clear(body);
      if (error instanceof ApiError && error.notAvailable) {
        body.appendChild(pendingState({
          title: 'The wallet is not available yet',
          text: 'The wallet module has not been released on this server.',
        }));
        return;
      }
      body.appendChild(el('p', { className: 'small muted', text: (error && error.message) || 'The wallet could not be loaded.' }));
    }

    // The statement says more than the raw list of movements.
    try {
      const { data } = await api.get('/wallet/statement');
      transactions.length = 0;
      (data && (data.items || data) || []).forEach((entry) => transactions.push(entry));
    } catch (_) {
      transactions.length = 0;
    }

    await loadPackages();
    await loadMethods();
    await loadRequests();
    paint();
  }

  ctx.setHeader({ title: 'Wallet', hidden: true });
  load();
  return root;
}
