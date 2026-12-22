import { $, api, failure, fmtDate, fmtTime, html, localDate, poll, render, setUnread, showStale } from '../core.js';
import { loadHistory } from '../riwayat.js';

const LABEL = { called: ['Nomor Anda dipanggil', 'badge-active'], near: ['Giliran hampir tiba', 'badge-warning'], schedule_changed: ['Jadwal berubah', 'badge-error'] };
const box = $('#notifications');
let pages = 1, last = null, at = null;

const item = (n) => html`<li><a href="/tiket/${n.ticket_id}" data-read="${n.read ? '' : n.id}" class="block p-space-4 transition-colors duration-150 hover:bg-surface-container">
  <span class="flex flex-wrap items-start justify-between gap-space-2"><span class="badge ${LABEL[n.type][1]}">${LABEL[n.type][0]}</span><span class="hint tabular-nums">${fmtDate(localDate(n.created_at), true)} · ${fmtTime(n.created_at)}</span></span>
  <span class="mt-space-2 block text-label-lg tabular-nums">Tiket ${n.number} · ${n.clinic}${!n.read && html` <span class="text-primary">· Belum dibaca</span>`}</span>
  <span class="mt-space-1 block text-on-surface-variant">${n.message}</span></a></li>`;

const poller = poll(async ({ background }) => {
  const results = await Promise.all(Array.from({ length: pages }, (_, i) => api('GET', `notifications?page=${i + 1}`, { background })));
  return { data: results.flatMap((r) => r.data), unread: results[0].unread, more: results.at(-1).has_more };
}, {
  onData(result) {
    last = result; at = new Date().toISOString();
    setUnread(result.unread);
    showStale($('#stale'), null);
    render(box, result.data.length ? html`<ul class="card divide-y divide-outline-variant">${result.data.map(item)}</ul>${result.more && html`<button type="button" id="more" class="btn btn-secondary mt-space-3">Tampilkan lebih banyak</button>`}`
      : html`<div class="card p-space-4"><p>Belum ada notifikasi.</p><p class="hint">Pemberitahuan muncul saat giliran hampir tiba dan saat nomor Anda dipanggil.</p></div>`);
  },
  onError(error) {
    if (last) return showStale($('#stale'), error, at, () => poller.refresh());
    render(box, failure('Notifikasi belum bisa dimuat.'));
    $('#retry').onclick = () => poller.refresh();
  },
});
box.addEventListener('click', (event) => {
  if (event.target.closest('#more')) { pages++; poller.refresh(true); return; }
  const id = event.target.closest('[data-read]')?.dataset.read;
  if (id) fetch(`/api/v1/notifications/${id}`, { method: 'PATCH', keepalive: true, headers: { Accept: 'application/json', 'X-CSRF-TOKEN': $('meta[name=csrf-token]').content } });
});
loadHistory();
