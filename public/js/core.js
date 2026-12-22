// Fungsi bersama untuk semua halaman: API, polling, formulir, dialog, dan format.

export const $ = (selector, root = document) => root.querySelector(selector);
export const $$ = (selector, root = document) => [...root.querySelectorAll(selector)];

// ---------------------------------------------------------------- Templat dengan escaping otomatis
class Safe { constructor(s) { this.s = s; } toString() { return this.s; } }
const escape = (v) => String(v).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);
const piece = (v) => v instanceof Safe ? v.s : Array.isArray(v) ? v.map(piece).join('') : v === null || v === undefined || v === false ? '' : escape(v);
export const html = (strings, ...values) => new Safe(strings.reduce((out, s, i) => out + piece(values[i - 1]) + s));

/** Mengganti isi hanya bila berubah, lalu mengembalikan fokus ke elemen dengan id yang sama. */
export function render(el, content) {
  const next = String(content).trim();
  if (el.dataset.rendered !== undefined && el._html === next) return;
  const focused = el.contains(document.activeElement) ? document.activeElement.id : null;
  el.innerHTML = next;
  el._html = next;
  el.dataset.rendered = '';
  el.removeAttribute('aria-busy');
  if (focused) (document.getElementById(focused) ?? el.closest('main'))?.focus({ preventScroll: true });
}

// ---------------------------------------------------------------- Format
const { tz, tzLabel } = document.body.dataset;
const fmt = (options, zone) => new Intl.DateTimeFormat('id-ID', { timeZone: zone, ...options });
const longDate = fmt({ weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' }, 'UTC');
const shortDate = fmt({ weekday: 'long', day: 'numeric', month: 'short', year: 'numeric' }, 'UTC');
const clock = fmt({ hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }, tz);
export const fmtDate = (date, short = false) => (short ? shortDate : longDate).format(new Date(`${date}T00:00:00Z`));
export const fmtTime = (iso) => iso ? `${clock.format(new Date(iso)).replace(':', '.')} ${tzLabel}` : '';
export const localDate = (iso) => new Intl.DateTimeFormat('en-CA', { timeZone: tz }).format(new Date(iso));
export const fmtNumber = (n, digits = 0) => n.toLocaleString('id-ID', { minimumFractionDigits: digits, maximumFractionDigits: digits });
export const fmtMinutes = (n) => n === null ? 'Belum ada data' : `${fmtNumber(n, 1)} menit`;

const TICKET = {
  waiting: ['Menunggu', 'badge-warning'], called: ['Dipanggil', 'badge-active'], completed: ['Selesai', 'badge-success'],
  skipped: ['Dilewati', 'badge-warning'], cancelled: ['Dibatalkan', 'badge-neutral'],
};
export function ticketBadge(t) {
  let [label, tone] = TICKET[t.status];
  if (t.status_detail === 'expired') { label += ' · Hangus'; tone = 'badge-error'; }
  else if (t.status_detail === 'service_day_closed') { label += ' · Layanan berakhir'; tone = 'badge-neutral'; }
  else if (t.status === 'skipped') label += ' · Bisa kembali';
  return html`<span class="badge ${tone}">${label}</span>`;
}
const CLINIC = { open: ['Buka', 'badge-success'], full: ['Penuh', 'badge-error'], closed: ['Tutup', 'badge-neutral'], holiday: ['Libur', 'badge-warning'] };
export const clinicBadge = (status) => html`<span class="badge ${CLINIC[status][1]}">${CLINIC[status][0]}</span>`;

export function announce(text) {
  const live = $('#live');
  live.textContent = '';
  setTimeout(() => { live.textContent = text; }, 50);
}

// ---------------------------------------------------------------- API
export class ApiError extends Error {
  constructor(status, body) {
    super(body.message ?? 'Permintaan tidak dapat diproses.');
    Object.assign(this, { status, code: body.code ?? 'REQUEST_FAILED', errors: body.errors ?? {}, body });
  }
  /** Hasil mutasi tidak diketahui: koneksi putus atau server gagal menjawab. */
  get uncertain() { return this.status === 0 || this.status >= 500; }
}

const loginUrl = () => `/masuk?${new URLSearchParams({ lanjut: location.pathname + location.search, berakhir: 1 })}`;

export async function api(method, path, { body, key, background = false, signal } = {}) {
  const headers = { Accept: 'application/json', 'X-CSRF-TOKEN': $('meta[name=csrf-token]').content };
  if (body !== undefined) headers['Content-Type'] = 'application/json';
  if (key) headers['Idempotency-Key'] = key;
  if (background) headers['X-Background-Poll'] = '1';
  let response;
  try {
    response = await fetch(`/api/v1/${path}`, { method, headers, signal: signal ?? AbortSignal.timeout(15000), body: body === undefined ? undefined : JSON.stringify(body) });
  } catch {
    throw new ApiError(0, { code: 'NETWORK', message: 'Koneksi terputus. Periksa jaringan lalu coba lagi.' });
  }
  const data = await response.json().catch(() => ({}));
  if (response.ok) return data;
  const error = new ApiError(response.status, data);
  if (!background && document.body.dataset.role && (response.status === 401 || response.status === 419)) location.assign(loginUrl());
  if (data.code === 'PASSWORD_CHANGE_REQUIRED') location.assign('/ganti-sandi');
  throw error;
}

const newKey = () => Array.from(crypto.getRandomValues(new Uint8Array(16)), (b) => b.toString(16).padStart(2, '0')).join('');
const pending = new Map();

/** Mutasi antrian. Kunci idempotensi dipertahankan selama hasil permintaan yang sama belum pasti. */
export async function mutate(path, body = {}) {
  const intent = `${path}|${JSON.stringify(body)}`;
  const key = pending.get(intent) ?? newKey();
  pending.set(intent, key);
  try {
    const result = await api('POST', path, { body, key });
    pending.delete(intent);
    return result;
  } catch (error) {
    if (error.uncertain) error.message = 'Hasil belum dapat dipastikan. Periksa kembali, lalu ulangi tindakan yang sama bila perlu.';
    else pending.delete(intent);
    throw error;
  }
}

// ---------------------------------------------------------------- Polling
/** Satu permintaan pada satu waktu, jeda bertambah saat gagal, dan langsung menyegarkan ketika tab aktif lagi. */
export function poll(load, { onData, onError, interval = 5000 }) {
  let timer, running = false, again = false, stopped = false, failures = 0, first = true, generation = 0;
  async function tick(background = true) {
    clearTimeout(timer);
    if (running) { again = true; return; }
    running = true;
    const current = generation;
    try {
      const data = await load({ background: background && !first });
      if (current === generation) { failures = 0; first = false; onData(data); }
    } catch (error) {
      if (current === generation) {
        failures++;
        if (error.status === 401) stopped = true;
        onError?.(error);
        if (!(error instanceof ApiError)) console.error(error);
      }
    }
    running = false;
    if (again) { again = false; tick(); } else if (!stopped) timer = setTimeout(tick, Math.min(interval * 2 ** failures, 60000));
  }
  document.addEventListener('visibilitychange', () => { if (!document.hidden && !stopped) tick(); });
  addEventListener('online', () => { if (!stopped) tick(); });
  tick();
  return {
    /** Dipakai setelah pilihan pengguna berubah; jawaban lama diabaikan. */
    refresh(reset = false) { if (reset) generation++; stopped = false; failures = 0; tick(false); },
    stop() { stopped = true; clearTimeout(timer); },
  };
}

export function showStale(el, error, updatedAt, retry) {
  if (!error) { el.hidden = true; return; }
  const expired = error.status === 401;
  render(el, html`<p>${expired ? 'Sesi berakhir. Masuk kembali untuk melanjutkan.' : html`<strong>Pembaruan tertunda.</strong> Status belum bisa diperbarui. Data terakhir: ${fmtTime(updatedAt)}.`}</p>
    ${expired ? html`<a class="btn btn-secondary btn-sm" href="${loginUrl()}">Masuk</a>` : html`<button type="button" id="stale-retry" class="btn btn-secondary btn-sm">Coba lagi</button>`}`);
  $('#stale-retry', el)?.addEventListener('click', retry);
  el.hidden = false;
}

export const failure = (title, id = 'retry') => html`<div role="alert" class="card flex flex-col items-start gap-space-4 p-space-6"><h2 class="text-title-lg">${title}</h2><button type="button" id="${id}" class="btn btn-primary">Coba lagi</button></div>`;

// ---------------------------------------------------------------- Formulir
export function busy(button, on) {
  if (!button) return;
  const label = $('span:last-of-type', button) ?? button;
  if (on) { button.dataset.label = label.textContent; label.textContent = button.dataset.busy ?? 'Memproses…'; button.setAttribute('aria-disabled', 'true'); }
  else if (button.dataset.label !== undefined) { label.textContent = button.dataset.label; delete button.dataset.label; button.removeAttribute('aria-disabled'); }
}

export function showErrors(form, errors) {
  let firstBad = null;
  for (const field of $$('[data-field]', form)) {
    const message = errors[field.dataset.field]?.[0];
    const slot = $('[data-error]', field);
    slot.textContent = message ?? '';
    slot.hidden = !message;
    for (const input of $$('input, select', field)) {
      message ? input.setAttribute('aria-invalid', 'true') : input.removeAttribute('aria-invalid');
      if (message && !firstBad && input.getClientRects().length) firstBad = input;
    }
  }
  firstBad?.focus();
  return firstBad !== null;
}

/** Mengirim formulir sekali, menampilkan kesalahan per kolom, dan mempertahankan isian. */
export function onSubmit(form, send, onError) {
  let sending = false;
  let box = $('.form-message', form);
  if (!box) {
    box = Object.assign(document.createElement('div'), { className: 'form-message notice notice-error', hidden: true, tabIndex: -1 });
    box.setAttribute('role', 'alert');
    form.prepend(box);
  }
  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    if (sending) return;
    sending = true;
    const button = event.submitter ?? $('button:not([type=button])', form);
    busy(button, true);
    box.hidden = true;
    showErrors(form, {});
    let keepBusy = false;
    try {
      keepBusy = (await send(new FormData(form))) === 'leaving';
    } catch (error) {
      if (!(error instanceof ApiError)) console.error(error);
      if (!onError?.(error) && !showErrors(form, error.errors ?? {})) {
        box.textContent = error instanceof ApiError ? error.message : 'Terjadi gangguan pada halaman. Muat ulang lalu coba lagi.';
        box.hidden = false;
        box.focus();
      }
    } finally {
      sending = false;
      if (!keepBusy) busy(button, false);
    }
  });
}

// ---------------------------------------------------------------- Dialog
export function wireDialog(dialog) {
  for (const button of $$('[data-close]', dialog)) button.addEventListener('click', () => dialog.close());
  return dialog;
}

/** Konfirmasi dengan fokus awal pada Kembali. Mengembalikan null bila dibatalkan, atau { reason }. */
export function confirmDialog({ title, body, action, tone = 'danger', reason = null }) {
  const dialog = document.createElement('dialog');
  dialog.setAttribute('aria-labelledby', 'confirm-title');
  dialog.innerHTML = html`<form method="dialog" novalidate class="flex flex-col gap-space-4 p-space-6">
    <h2 id="confirm-title" class="text-title-lg">${title}</h2>
    <div class="text-on-surface-variant">${body}</div>
    ${reason && html`<div class="field"><label for="confirm-reason" class="field-label">${reason.label}</label>
      <input id="confirm-reason" class="input" maxlength="160" list="confirm-options" aria-describedby="confirm-error" autocomplete="off">
      <datalist id="confirm-options">${(reason.options ?? []).map((o) => html`<option value="${o}"></option>`)}</datalist>
      <p id="confirm-error" class="field-error" role="alert"></p></div>`}
    <div class="flex flex-wrap justify-end gap-space-3 pt-space-2">
      <button type="button" data-close autofocus class="btn btn-secondary">Kembali</button>
      <button value="ok" class="btn btn-${tone}">${action}</button>
    </div></form>`.toString();
  document.body.append(dialog);
  wireDialog(dialog);
  return new Promise((resolve) => {
    let result = null;
    $('form', dialog).addEventListener('submit', (event) => {
      const text = $('#confirm-reason', dialog)?.value.trim();
      if (reason?.required && !text) {
        event.preventDefault();
        $('#confirm-error', dialog).textContent = 'Alasan wajib diisi.';
        $('#confirm-reason', dialog).focus();
        return;
      }
      result = { reason: text || null };
    });
    dialog.addEventListener('close', () => { dialog.remove(); resolve(result); });
    dialog.showModal();
  });
}

export function flash(el, text, tone = 'success', focus = false) {
  el.className = el.className.replace(/\s*notice-(success|error|warning)/g, '') + ` notice-${tone}`;
  render(el, text instanceof Object ? text : html`<p>${text}</p>`);
  el.hidden = false;
  if (focus) el.focus();
}

export async function fillClinics(select, { archived = true } = {}) {
  const { data } = await api('GET', 'admin/clinics');
  const list = data.filter((c) => archived || !c.archived);
  select.insertAdjacentHTML('beforeend', list.map((c) => html`<option value="${c.id}">${c.name}${c.archived ? ' (arsip)' : ''}</option>`).join(''));
  return list;
}

// ---------------------------------------------------------------- Bagian bersama
for (const button of $$('[data-logout]')) {
  button.addEventListener('click', async () => {
    try { location.assign((await api('POST', 'auth/logout')).redirect); } catch (error) { alert(error.message); }
  });
}
const toggle = $('#menu-toggle');
toggle?.addEventListener('click', () => {
  const open = toggle.getAttribute('aria-expanded') !== 'true';
  toggle.setAttribute('aria-expanded', open);
  $('#menu').classList.toggle('hidden', !open);
  $('#menu').classList.toggle('flex', open);
});

export function setUnread(count) {
  const badge = $('#unread-badge');
  if (!badge) return;
  $('[data-count]', badge).textContent = count;
  badge.hidden = count === 0;
}
