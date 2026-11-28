/* Kriyo's local administration. No browser persistence or external requests. */
(() => {
  'use strict';
  const root = document.getElementById('kriyo-admin');
  if (!root) return;
  let revision = Number(kriyoAdmin.revision);
  const notice = root.querySelector('#kriyo-notice');
  const notify = (message, error = false) => {
    notice.textContent = message;
    notice.hidden = false;
    notice.classList.toggle('is-error', error);
    notice.setAttribute('role', error ? 'alert' : 'status');
  };
  const request = async (action, data = {}) => {
    const response = await fetch(kriyoAdmin.ajax, {
      method: 'POST', credentials: 'same-origin', cache: 'no-store',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: new URLSearchParams({ action: `kriyo_ai_${action}`, nonce: kriyoAdmin.nonce, ...data }),
      signal: AbortSignal.timeout(15000),
    });
    const result = await response.json();
    if (!response.ok || !result.success) throw new Error(result.data?.message || 'Your session may have expired. Reload this page and try again.');
    return result.data;
  };
  const busy = (button, value) => {
    button.disabled = value;
    button.setAttribute('aria-busy', String(value));
  };
  root.querySelectorAll('.kriyo-form').forEach(form => {
    const status = form.querySelector('.kriyo-save-state');
    form.addEventListener('change', () => { status.textContent = 'Unsaved changes'; });
    form.addEventListener('submit', async event => {
      event.preventDefault();
      const button = form.querySelector('button[type="submit"]');
      const settings = { revision };
      form.querySelectorAll('input[role="switch"]').forEach(input => { settings[input.name] = input.checked; });
      form.querySelectorAll('[data-array]').forEach(group => { settings[group.dataset.array] = [...group.querySelectorAll('input:checked')].map(input => input.value); });
      const publisher = form.querySelector('[name="publisher"]');
      if (publisher) settings.publisher = Number(publisher.value);
      busy(button, true); status.textContent = 'Saving…';
      try {
        const result = await request('settings', { settings: JSON.stringify(settings) });
        revision = result.revision; status.textContent = 'Saved'; notify(result.message);
        // Reload to reflect the server's saved state, integration availability and key revocation.
        window.setTimeout(() => window.location.reload(), 650);
      } catch (error) { status.textContent = 'Not saved'; notify(error.message, true); }
      finally { busy(button, false); }
    });
  });
  const woo = root.querySelector('#kriyo-woo');
  woo?.addEventListener('change', () => { root.querySelector('#kriyo-woo-options').hidden = !woo.checked; });
  const typeSearch = root.querySelector('#kriyo-type-search');
  typeSearch?.addEventListener('input', () => {
    let visible = 0;
    root.querySelectorAll('.kriyo-type-row').forEach(row => {
      row.hidden = !row.textContent.toLowerCase().includes(typeSearch.value.toLowerCase());
      if (!row.hidden) visible++;
    });
    root.querySelector('#kriyo-no-types').hidden = visible > 0;
  });
  let searchTimer, searchVersion = 0;
  root.querySelector('#kriyo-user-search')?.addEventListener('input', event => {
    window.clearTimeout(searchTimer);
    const term = event.target.value, version = ++searchVersion;
    searchTimer = window.setTimeout(async () => {
      const status = root.querySelector('#kriyo-user-state');
      status.textContent = 'Finding accounts…';
      try {
        const users = await request('users', { search: term });
        if (version !== searchVersion) return;
        const select = root.querySelector('#kriyo-publisher');
        const selected = select.selectedOptions[0]?.cloneNode(true);
        select.replaceChildren(new Option('Choose an account', ''));
        if (selected?.value) select.append(selected);
        users.forEach(user => { if (String(user.id) !== selected?.value) select.add(new Option(user.name, user.id)); });
        if (selected) select.value = selected.value;
        status.textContent = users.length ? `${users.length} matching accounts. Choose from the list below.` : 'No matching accounts with editing permissions.';
      } catch (error) { status.textContent = error.message; }
    }, 250);
  });
  const dialog = root.querySelector('#kriyo-key-dialog');
  const keyField = root.querySelector('#kriyo-key-value');
  dialog.addEventListener('keydown', event => {
    if (event.key !== 'Tab') return;
    const controls = [...dialog.querySelectorAll('textarea,button:not([disabled])')];
    const first = controls[0], last = controls[controls.length - 1];
    if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus(); }
    else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); }
  });
  root.querySelector('#kriyo-generate')?.addEventListener('click', async event => {
    const button = event.currentTarget;
    busy(button, true);
    try {
      const result = await request('key', { mode: 'generate' });
      keyField.value = result.key;
      dialog.showModal(); keyField.focus();
      notify('New key generated. Any previous key is now revoked.');
    } catch (error) { notify(error.message, true); }
    finally { busy(button, false); }
  });
  dialog.addEventListener('close', () => { keyField.value = ''; window.location.reload(); });
  root.querySelector('#kriyo-key-done').addEventListener('click', () => dialog.close());
  root.querySelector('#kriyo-revoke')?.addEventListener('click', async event => {
    if (!window.confirm('Revoke the current connection key? The client will lose access immediately.')) return;
    const button = event.currentTarget;
    busy(button, true);
    try { const result = await request('key', { mode: 'revoke' }); notify(result.message); window.setTimeout(() => window.location.reload(), 650); }
    catch (error) { notify(error.message, true); busy(button, false); }
  });
  root.querySelectorAll('[data-copy]').forEach(button => button.addEventListener('click', async () => {
    const field = root.querySelector(`#${button.dataset.copy}`);
    try {
      await navigator.clipboard.writeText(field.value);
      if (dialog.open) root.querySelector('#kriyo-key-copy-state').textContent = 'Key copied. Keep it in trusted secret storage.';
      else notify('Site URL copied.');
    } catch {
      field.focus(); field.select();
      const message = 'Clipboard access is unavailable. The value is selected; use your keyboard to copy it.';
      if (dialog.open) root.querySelector('#kriyo-key-copy-state').textContent = message;
      else notify(message);
    }
  }));
})();
