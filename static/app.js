(function () {
  'use strict';

  const root = document.querySelector('.cs-op-wrap');
  if (!root) return;

  function getCsrfToken() {
    if (typeof window.csrf_token === 'string' && window.csrf_token) {
      return window.csrf_token;
    }
    const meta = document.querySelector('meta[name="csrf-token"]');
    return meta ? (meta.getAttribute('content') || '') : '';
  }

  async function callAction(url, payload) {
    const resp = await fetch(url, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'X-CSRF-Token': getCsrfToken()
      },
      body: JSON.stringify(payload || {})
    });
    const text = await resp.text();
    let envelope = null;
    try {
      envelope = JSON.parse(text);
    } catch (_e) {
      throw new Error('Unexpected response from OpenPanel action runner.');
    }
    // OpenPanel action responses wrap stdout or return JSON directly
    const rawStdout = typeof envelope.stdout === 'string' ? envelope.stdout.trim() : null;
    if (rawStdout) {
      try {
        return JSON.parse(rawStdout);
      } catch (_e) {
        throw new Error(rawStdout || envelope.stderr || 'Action failed.');
      }
    }
    if (!resp.ok && envelope && envelope.error) {
      throw new Error(String(envelope.error));
    }
    return envelope;
  }

  const statusBox = document.getElementById('cs-op-status');
  function showStatus(message, isError) {
    if (!statusBox) return;
    statusBox.hidden = false;
    statusBox.className = 'cs-op-alert ' + (isError ? 'cs-op-err' : 'cs-op-ok');
    statusBox.textContent = message;
  }

  function formatBytes(n) {
    if (n < 1024) return n + ' B';
    if (n < 1048576) return (n / 1024).toFixed(1) + ' KB';
    return (n / 1048576).toFixed(2) + ' MB';
  }

  // Settings page handler
  if (root.dataset.page === 'settings') {
    const form = document.getElementById('cs-op-settings-form');
    const testBtn = document.getElementById('cs-op-test-btn');
    const details = document.getElementById('cs-op-account-details');
    const maskedEl = document.getElementById('cs-op-masked-key');

    async function refreshStatus() {
      try {
        const res = await callAction(root.dataset.actionAccountStatus, {});
        if (res && res.ok) {
          if (maskedEl && res.settings) maskedEl.textContent = res.settings.api_key_masked || '(configured)';
          if (res.settings) {
            const baseInput = document.getElementById('cs-op-base-url');
            const maxInput = document.getElementById('cs-op-settings-max-credits');
            const dirInput = document.getElementById('cs-op-settings-out-dir');
            if (baseInput && res.settings.base_url) baseInput.value = res.settings.base_url;
            if (maxInput && typeof res.settings.max_credits === 'number') maxInput.value = String(res.settings.max_credits);
            if (dirInput && res.settings.default_output_dir) dirInput.value = res.settings.default_output_dir;
          }
          if (details && res.account) {
            details.textContent =
              'Plan: ' + (res.account.plan || 'unknown') +
              ' | Credits remaining: ' + String(res.account.credits ?? 0);
          }
        } else if (maskedEl) {
          maskedEl.textContent = '(not configured)';
        }
      } catch (err) {
        if (maskedEl) maskedEl.textContent = '(not configured)';
        if (details) details.textContent = err.message;
      }
    }

    if (form) {
      form.addEventListener('submit', async function (ev) {
        ev.preventDefault();
        try {
          const res = await callAction(root.dataset.actionSaveSettings, {
            api_key: document.getElementById('cs-op-api-key').value.trim(),
            base_url: document.getElementById('cs-op-base-url').value.trim(),
            max_credits: document.getElementById('cs-op-settings-max-credits').value.trim(),
            default_output_dir: document.getElementById('cs-op-settings-out-dir').value.trim()
          });
          if (!res || !res.ok) {
            showStatus((res && res.message) || 'Failed to save settings.', true);
            return;
          }
          document.getElementById('cs-op-api-key').value = '';
          if (maskedEl && res.settings) maskedEl.textContent = res.settings.api_key_masked;
          showStatus('Settings saved securely outside /var/www/html (0600).', false);
        } catch (err) {
          showStatus(err.message, true);
        }
      });
    }

    if (testBtn) {
      testBtn.addEventListener('click', async function () {
        try {
          const [acct, fmts] = await Promise.all([
            callAction(root.dataset.actionAccountStatus, {}),
            callAction(root.dataset.actionListFormats, { from: '' })
          ]);
          if (acct && acct.ok) {
            const count = fmts && Array.isArray(fmts.formats) ? fmts.formats.length : 0;
            details.textContent =
              'Connected | Plan: ' + (acct.account.plan || 'unknown') +
              ' | Credits: ' + String(acct.account.credits ?? 0) +
              ' | Supported source formats: ' + String(count);
            showStatus('Converter Studio API connection verified.', false);
          } else {
            showStatus((acct && acct.message) || 'Account check failed.', true);
          }
        } catch (err) {
          showStatus(err.message, true);
        }
      });
    }

    refreshStatus();
    return;
  }

  // Convert Files page handler
  let currentSubdir = '';
  let pendingQuote = null;

  const filesBody = document.getElementById('cs-op-files-body');
  const currentDirEl = document.getElementById('cs-op-current-dir');
  const upBtn = document.getElementById('cs-op-up-btn');
  const refreshBtn = document.getElementById('cs-op-refresh-btn');
  const inputField = document.getElementById('cs-op-input');
  const creditsBadge = document.getElementById('cs-op-credits-badge');
  const quotedBox = document.getElementById('cs-op-quoted-box');
  const quotedText = document.getElementById('cs-op-quoted-text');
  const confirmBtn = document.getElementById('cs-op-confirm-btn');
  const convertForm = document.getElementById('cs-op-convert-form');

  async function loadAccountBadge() {
    if (!creditsBadge) return;
    try {
      const res = await callAction(root.dataset.actionAccountStatus, {});
      if (res && res.ok && res.account) {
        creditsBadge.textContent = (res.account.plan || 'plan') + ' · ' + String(res.account.credits ?? 0) + ' credits';
      } else {
        creditsBadge.textContent = 'API key not set';
      }
    } catch (_e) {
      creditsBadge.textContent = 'API key not set';
    }
  }

  async function loadFiles(subdir) {
    currentSubdir = subdir || '';
    if (currentDirEl) currentDirEl.textContent = currentSubdir;
    if (upBtn) upBtn.hidden = currentSubdir === '';

    try {
      const res = await callAction(root.dataset.actionListFiles, { subdir: currentSubdir });
      if (!res || !res.ok) {
        showStatus((res && res.message) || 'Could not list files.', true);
        return;
      }
      renderFiles(res.entries || []);
    } catch (err) {
      showStatus(err.message, true);
    }
  }

  function renderFiles(entries) {
    if (!filesBody) return;
    while (filesBody.firstChild) filesBody.removeChild(filesBody.firstChild);

    if (entries.length === 0) {
      const tr = document.createElement('tr');
      const td = document.createElement('td');
      td.colSpan = 4;
      td.className = 'cs-op-muted';
      td.textContent = 'No visible files in this folder.';
      tr.appendChild(td);
      filesBody.appendChild(tr);
      return;
    }

    entries.forEach(function (entry) {
      const tr = document.createElement('tr');
      const tdName = document.createElement('td');
      const tdType = document.createElement('td');
      const tdSize = document.createElement('td');
      const tdAct = document.createElement('td');

      if (entry.type === 'dir') {
        const link = document.createElement('button');
        link.type = 'button';
        link.className = 'cs-op-btn cs-op-btn-secondary cs-op-btn-sm';
        link.textContent = entry.name + '/';
        link.addEventListener('click', function () { loadFiles(entry.path); });
        tdName.appendChild(link);
        tdType.textContent = 'Folder';
        tdSize.textContent = '—';
      } else {
        const code = document.createElement('code');
        code.textContent = entry.name;
        tdName.appendChild(code);
        tdType.textContent = 'File';
        tdSize.textContent = formatBytes(entry.size || 0);

        const sel = document.createElement('button');
        sel.type = 'button';
        sel.className = 'cs-op-btn cs-op-btn-sm';
        sel.textContent = 'Select';
        sel.addEventListener('click', function () {
          if (inputField) inputField.value = entry.path;
        });
        tdAct.appendChild(sel);
      }

      tr.appendChild(tdName);
      tr.appendChild(tdType);
      tr.appendChild(tdSize);
      tr.appendChild(tdAct);
      filesBody.appendChild(tr);
    });
  }

  if (upBtn) {
    upBtn.addEventListener('click', function () {
      const idx = currentSubdir.lastIndexOf('/');
      loadFiles(idx > 0 ? currentSubdir.slice(0, idx) : '');
    });
  }
  if (refreshBtn) {
    refreshBtn.addEventListener('click', function () { loadFiles(currentSubdir); });
  }

  if (convertForm) {
    convertForm.addEventListener('submit', async function (ev) {
      ev.preventDefault();
      if (quotedBox) quotedBox.hidden = true;
      pendingQuote = null;

      const btn = document.getElementById('cs-op-convert-btn');
      if (btn) btn.disabled = true;
      showStatus('Uploading file and waiting for conversion...', false);

      try {
        const res = await callAction(root.dataset.actionConvertFile, {
          input: document.getElementById('cs-op-input').value.trim(),
          to: document.getElementById('cs-op-to').value,
          output_dir: document.getElementById('cs-op-output-dir').value.trim(),
          max_credits: document.getElementById('cs-op-max-credits').value.trim() || '20',
          quality: document.getElementById('cs-op-quality').value,
          compression: document.getElementById('cs-op-compression').value,
          ocr: document.getElementById('cs-op-ocr').checked ? 'true' : 'false',
          ocr_language: document.getElementById('cs-op-ocr-lang').value.trim(),
          overwrite: document.getElementById('cs-op-overwrite').checked ? 'true' : 'false'
        });

        if (res && res.ok) {
          showStatus(
            'Converted ' + res.input + ' -> ' + res.output +
            ' (' + formatBytes(res.bytes || 0) + ', ' + String(res.credits ?? 0) + ' credit(s)).',
            false
          );
          loadFiles(currentSubdir);
          loadAccountBadge();
        } else if (res && res.quoted && res.conversionId) {
          pendingQuote = {
            conversion_id: res.conversionId,
            output: res.plannedOutput || '',
            overwrite: document.getElementById('cs-op-overwrite').checked ? 'true' : 'false'
          };
          if (quotedText) {
            quotedText.textContent =
              (res.message || 'Conversion requires credit approval.') +
              ' Quoted cost: ' + String(res.credits ?? '?') +
              ' credits (limit was ' + String(res.maxCredits ?? '?') + ').';
          }
          if (quotedBox) quotedBox.hidden = false;
          if (statusBox) statusBox.hidden = true;
        } else {
          showStatus((res && res.message) || 'Conversion failed.', true);
        }
      } catch (err) {
        showStatus(err.message, true);
      } finally {
        if (btn) btn.disabled = false;
      }
    });
  }

  if (confirmBtn) {
    confirmBtn.addEventListener('click', async function () {
      if (!pendingQuote) return;
      confirmBtn.disabled = true;
      try {
        const res = await callAction(root.dataset.actionConfirmConversion, pendingQuote);
        if (quotedBox) quotedBox.hidden = true;
        pendingQuote = null;
        if (res && res.ok) {
          showStatus(
            'Confirmed conversion saved to ' + res.output +
            ' (' + formatBytes(res.bytes || 0) + ', ' + String(res.credits ?? 0) + ' credit(s)).',
            false
          );
          loadFiles(currentSubdir);
          loadAccountBadge();
        } else {
          showStatus((res && res.message) || 'Confirmation failed.', true);
        }
      } catch (err) {
        showStatus(err.message, true);
      } finally {
        confirmBtn.disabled = false;
      }
    });
  }

  loadAccountBadge();
  loadFiles('');
})();
