import { $, api, fmtDate, fmtTime, html, localDate, poll, render } from '../core.js';

const board = $('#konten'), stale = $('#stale');
let last = null, skew = 0;

const poller = poll(() => api('GET', 'display', { background: true }), {
  onData(data) {
    last = data;
    skew = new Date(data.updated_at) - Date.now();
    stale.hidden = true;
    board.style.setProperty('--rows', Math.max(data.clinics.length, 4));
    render(board, data.clinics.length ? html`<ul class="card flex flex-1 flex-col divide-y divide-outline-variant">${data.clinics.map((c) => html`<li class="flex min-h-0 flex-1 items-center justify-between gap-space-4 px-space-4 py-space-2 md:px-space-8">
      <h2 class="page-title">${c.name}</h2>
      ${c.number ? html`<p class="tv-number whitespace-nowrap rounded-card bg-primary px-space-4 py-space-1 tabular-nums text-on-primary md:px-space-6">${c.number}</p>` : html`<p class="rounded-card bg-neutral-container px-space-6 py-space-3 text-title-lg">Belum ada panggilan</p>`}</li>`)}</ul>`
      : html`<p class="card p-space-8 text-title-lg">Belum ada poli aktif.</p>`);
    $('#updated').textContent = `Diperbarui ${fmtTime(data.updated_at)}`;
    tick();
  },
  onError() {
    if (!last) return render(board, html`<p role="alert" class="card p-space-8 text-title-lg">Nomor panggilan belum tersedia. Mencoba menghubungkan kembali…</p>`);
    render(stale, html`<p class="tabular-nums">Pembaruan tertunda · Menampilkan panggilan terakhir pukul ${fmtTime(last.updated_at)}</p>`);
    stale.hidden = false;
  },
});

function tick() {
  if (!last) return;
  const now = new Date(Date.now() + skew).toISOString();
  $('#tv-date').textContent = fmtDate(localDate(now));
  $('#tv-clock').textContent = fmtTime(now);
}
setInterval(tick, 1000);
$('#fullscreen').addEventListener('click', () => document.fullscreenElement ? document.exitFullscreen() : document.documentElement.requestFullscreen());
document.addEventListener('fullscreenchange', () => { $('#fullscreen').hidden = Boolean(document.fullscreenElement); });
