import { $, api, clinicBadge, failure, fmtDate, fmtTime, html, poll, render, showStale } from '../core.js';

const canBook = !['staff', 'admin'].includes(document.body.dataset.role);
const params = new URLSearchParams(location.search);
let date = params.get('tanggal'), last = null;

const card = (c) => html`<article class="flex flex-col gap-space-3 p-space-4">
  <div class="flex items-start justify-between gap-space-3">
    <div class="flex flex-col gap-space-1"><h2 class="text-title-lg">${c.name}</h2>
      ${c.description && html`<p class="hint">${c.description}</p>`}
      ${c.hours && html`<p class="hint tabular-nums">Jam pelayanan: ${c.hours}</p>`}</div>
    ${clinicBadge(c.status)}
  </div>
  ${c.status === 'open' || c.status === 'full' ? html`<div class="flex flex-wrap items-center justify-between gap-space-3">
      <p class="tabular-nums">Sisa kuota: <strong class="font-semibold">${c.remaining} antrian</strong></p>
      ${c.status === 'open' && canBook && html`<a id="book-${c.id}" href="/ambil?poli=${c.id}&tanggal=${last.date}" class="btn btn-primary" aria-label="Ambil antrian ${c.name}">Ambil antrian</a>`}
    </div>` : html`<p class="text-on-surface-variant">${c.reason}</p>`}
</article>`;

function draw() {
  render($('#dates'), [['today', 'Hari ini'], ['tomorrow', 'Besok']].map(([key, label]) => {
    const on = last[key] === last.date;
    return html`<button type="button" id="date-${key}" data-date="${last[key]}" aria-pressed="${on}" class="flex min-h-[44px] flex-col items-start rounded-control p-space-3 text-left transition-colors duration-150 ${on ? 'border-2 border-primary bg-success-container text-success' : 'border border-outline bg-surface hover:bg-surface-container'}"><span class="text-label-lg">${label}</span><span class="text-body-sm tabular-nums">${fmtDate(last[key], true)}</span></button>`;
  }).join(''));
  render($('#list'), last.clinics.length ? html`<div class="card divide-y divide-outline-variant">${last.clinics.map(card)}</div>`
    : html`<div class="card flex flex-col gap-space-2 p-space-6"><h2 class="text-title-lg">Tidak ada jadwal poli pada tanggal ini.</h2><p>Pilih tanggal lain di atas.</p></div>`);
  $('#updated').textContent = `Diperbarui ${fmtTime(last.updated_at)}`;
}

const poller = poll(({ background }) => api('GET', `clinics${date ? `?date=${date}` : ''}`, { background }), {
  onData(data) { last = data; date &&= data.date; draw(); showStale($('#stale'), null); },
  onError(error) {
    if (error.code === 'INVALID_DATE') { date = null; poller.refresh(true); return; } // tanggal berganti
    if (last) return showStale($('#stale'), error, last.updated_at, () => poller.refresh());
    render($('#list'), failure('Jadwal belum bisa dimuat.'));
    $('#retry').onclick = () => poller.refresh();
  },
});
$('#dates').addEventListener('click', (event) => {
  const button = event.target.closest('[data-date]');
  if (!button) return;
  date = button.dataset.date;
  history.replaceState(null, '', `?tanggal=${date}`);
  render($('#list'), html`<p class="card p-space-4">Memuat jadwal poli…</p>`);
  last = { ...last, date, clinics: last.clinics };
  poller.refresh(true);
});
