import { $, api, failure, fmtDate, html, render, ticketBadge } from './core.js';

let page = 1, items = [];

export async function loadHistory(reset = true) {
  const box = $('#history');
  if (!box) return;
  if (reset) { page = 1; }
  try {
    const result = await api('GET', `tickets?page=${page}`);
    items = page === 1 ? result.data : [...items, ...result.data];
    render(box, items.length ? html`<ul class="card divide-y divide-outline-variant">${items.map((t) => html`<li><a href="/tiket/${t.id}" class="flex items-center justify-between gap-space-3 p-space-4 transition-colors duration-150 hover:bg-surface-container">
        <span class="flex flex-col gap-space-1"><span class="text-label-lg tabular-nums">${t.number} · ${t.clinic.name}</span><span class="hint tabular-nums">${fmtDate(t.visit_date, true)} · ${t.patient_name}</span></span>${ticketBadge(t)}</a></li>`)}</ul>
        ${result.has_more && html`<button type="button" id="history-more" class="btn btn-secondary mt-space-3">Tampilkan lebih banyak</button>`}`
      : html`<div class="card flex flex-col items-start gap-space-3 p-space-4"><p>Belum ada tiket.</p><a class="btn btn-secondary" href="/">Lihat jadwal poli</a></div>`);
    $('#history-more')?.addEventListener('click', () => { page++; loadHistory(false); });
  } catch {
    if (page > 1) page--;
    render(box, failure('Riwayat belum bisa dimuat.', 'history-retry'));
    $('#history-retry').onclick = () => loadHistory();
  }
}
