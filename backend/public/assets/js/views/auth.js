/**
 * Sign in / sign up screen.
 */

import { api, ApiError, deviceId, deviceName } from '../api.js';
import { setSession } from '../store.js';
import { el, icon, toast } from '../ui.js';

function field(label, input) {
  return el('label', { className: 'field' }, [
    el('span', { className: 'field__label', text: label }),
    input,
  ]);
}

function textInput(name, options = {}) {
  return el('input', {
    className: 'input',
    attrs: {
      id: 'auth-' + name,
      name,
      type: options.type || 'text',
      placeholder: options.placeholder || '',
      autocomplete: options.autocomplete || 'off',
      inputmode: options.inputmode || null,
      required: options.required ? 'required' : null,
      'aria-label': options.label || labelFor(options),
    },
  });
}

function labelFor(options) {
  return options.placeholder || options.type || 'value';
}

/**
 * @param {{params: object, query: object, setHeader: Function}} ctx
 */
export function render(ctx) {
  const root = el('div', { className: 'auth' });
  const card = el('div', { className: 'card auth__card' });
  root.appendChild(card);

  let mode = 'login';

  const brand = el('div', { className: 'auth__brand' });
  brand.appendChild(el('img', {
    className: 'auth__logo',
    attrs: { src: '/assets/img/logo.png', alt: '', width: '44', height: '44' },
  }));
  brand.appendChild(el('div', {}, [
    el('div', { className: 'strong', text: 'JiSo' }),
    el('div', { className: 'tiny muted', text: 'Private messaging, status and groups' }),
  ]));
  card.appendChild(brand);

  const tabs = el('div', { className: 'auth__tabs', attrs: { role: 'tablist', 'aria-label': 'Account' } });
  const loginTab = el('button', {
    className: 'btn btn--ghost', attrs: { type: 'button', role: 'tab' }, text: 'Sign in',
  });
  const registerTab = el('button', {
    className: 'btn btn--ghost', attrs: { type: 'button', role: 'tab' }, text: 'Create account',
  });
  tabs.appendChild(loginTab);
  tabs.appendChild(registerTab);
  card.appendChild(tabs);

  const heading = el('h1', { className: 'auth__title' });
  const sub = el('p', { className: 'muted small' });
  card.appendChild(heading);
  card.appendChild(sub);

  const form = el('form', { className: 'stack', attrs: { novalidate: 'novalidate' } });
  card.appendChild(form);

  const nameInput = textInput('name', { placeholder: 'Your name', autocomplete: 'name' });
  const emailInput = textInput('email', { type: 'email', placeholder: 'you@example.com', autocomplete: 'email', inputmode: 'email' });
  const identifierInput = textInput('identifier', { placeholder: 'Email, phone or username', autocomplete: 'username' });
  const passwordInput = textInput('password', { type: 'password', placeholder: 'At least 8 characters', autocomplete: 'current-password' });

  const nameField = field('Your name', nameInput);
  const emailField = field('Email address', emailInput);
  const identifierField = field('Email, phone or username', identifierInput);
  const passwordField = field('Password', passwordInput);

  const termsRow = el('label', { className: 'row small muted', style: { 'align-items': 'flex-start' } });
  const termsBox = el('input', { attrs: { type: 'checkbox', id: 'auth-terms' } });
  termsRow.appendChild(termsBox);
  termsRow.appendChild(el('span', {
    text: 'I accept the Terms of Service and the Privacy Policy.',
  }));
  const termsField = el('div', { className: 'field' }, termsRow);

  const errorBox = el('p', { className: 'field__error', attrs: { role: 'alert' } });
  const submit = el('button', { className: 'btn btn--primary btn--block', attrs: { type: 'submit' }, text: 'Sign in' });

  form.appendChild(nameField);
  form.appendChild(emailField);
  form.appendChild(identifierField);
  form.appendChild(passwordField);
  form.appendChild(termsField);
  form.appendChild(errorBox);
  form.appendChild(submit);

  const hint = el('p', { className: 'tiny faint center' });
  card.appendChild(hint);

  function setMode(next) {
    mode = next;
    errorBox.textContent = '';
    const isLogin = mode === 'login';
    heading.textContent = isLogin ? 'Welcome back' : 'Create your account';
    sub.textContent = isLogin
      ? 'Sign in to pick up your conversations where you left them.'
      : 'You only need an email address and a password.';
    nameField.classList.toggle('hidden', isLogin);
    emailField.classList.toggle('hidden', isLogin);
    identifierField.classList.toggle('hidden', !isLogin);
    termsField.classList.toggle('hidden', isLogin);
    submit.textContent = isLogin ? 'Sign in' : 'Create account';
    passwordInput.setAttribute('autocomplete', isLogin ? 'current-password' : 'new-password');
    loginTab.setAttribute('aria-selected', String(isLogin));
    registerTab.setAttribute('aria-selected', String(!isLogin));
    loginTab.classList.toggle('btn--primary', isLogin);
    registerTab.classList.toggle('btn--primary', !isLogin);
    hint.textContent = isLogin
      ? 'Your session is protected with a bearer token stored on this device only.'
      : 'By creating an account you agree to how we handle your data.';
    (isLogin ? identifierInput : emailInput).focus();
  }

  loginTab.addEventListener('click', () => setMode('login'));
  registerTab.addEventListener('click', () => setMode('register'));

  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    errorBox.textContent = '';
    submit.disabled = true;
    const previousLabel = submit.textContent;
    submit.textContent = mode === 'login' ? 'Signing in…' : 'Creating account…';

    try {
      const payload = mode === 'login'
        ? { identifier: identifierInput.value.trim(), password: passwordInput.value }
        : {
          name: nameInput.value.trim(),
          email: emailInput.value.trim(),
          password: passwordInput.value,
          terms_accepted: termsBox.checked,
          device_id: deviceId(),
          device_name: deviceName(),
        };

      if (mode === 'register' && !termsBox.checked) {
        errorBox.textContent = 'Please accept the Terms and the Privacy Policy to continue.';
        return;
      }

      const { data } = await api.post(mode === 'login' ? '/auth/login' : '/auth/register', payload);
      setSession(data);
      toast(mode === 'login' ? 'Signed in.' : 'Welcome to JiSo.', { type: 'success' });
      window.dispatchEvent(new CustomEvent('jiso:session'));
    } catch (error) {
      const apiError = error instanceof ApiError ? error : null;
      if (apiError && apiError.termsRequired) {
        errorBox.textContent = 'Please accept the current Terms before continuing.';
        window.dispatchEvent(new CustomEvent('jiso:terms-required'));
      } else if (apiError && apiError.featureDisabled) {
        errorBox.textContent = 'Registration is not available on this account right now.';
        registerTab.classList.add('hidden');
      } else if (apiError && apiError.validation) {
        const fields = apiError.fields();
        const messages = Object.keys(fields).map((key) => fields[key]);
        errorBox.textContent = messages.length ? messages.join(' ') : apiError.message;
      } else {
        errorBox.textContent = (apiError && apiError.message) || 'Something went wrong. Please try again.';
      }
    } finally {
      submit.disabled = false;
      submit.textContent = previousLabel;
    }
  });

  setMode('login');
  ctx.setHeader({ title: 'Sign in', hidden: true });
  return root;
}
