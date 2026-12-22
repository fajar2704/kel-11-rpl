import { $, api, clinicBadge, failure, fillClinics, fmtDate, fmtMinutes, fmtNumber, fmtTime, html, poll, render, showStale } from '../core.js';

const filters = $('#filters');
let last = null;

const metric = (label, value, note, tone, badge) => html`<article class="card flex h-full flex-col justify-between gap-space-2 p-space-4"><p class="hint">${label}</p><p class="text-display-lg-mobile tabular-nums ${tone}">${fmtNumber(value)}</p><span class="badge ${badge} self-start tabular-nums">${note}</span></article>`;

const poller = poll(({ background }) => {
  const query = new URLSearchParams([...new FormData(filters)].filter(([, v]) => v));
  return api('GET', `admin/dashboard?${query}`, { background });
}, {
  interval: 10000,
  onData(data) {
    last = data;
    if (!filters.date.value) filters.date.value = data.date;
    showStale($('#stale'), null);
    const t = data.total;
    $('#updated').textContent = `${data.date === data.today ? 'Data hari ini · ' : ''}${fmtDate(data.date)} (diperbarui ${fmtTime(data.updated_at)})`;
    render($('#metrics'), html`${metric('Total tiket terbit', t.issued, `${t.online} online · ${t.issued - t.online} loket`, '', 'badge-neutral')}
      ${metric('Kunjungan selesai', t.completed, t.issued ? `${fmtNumber(t.completed / t.issued * 100, 1)}% dari tiket terbit` : 'Belum ada tiket', 'text-primary', 'badge-success')}
      ${metric('Tiket dilewati', t.skipped, `${t.skipped - t.expired} bisa kembali · ${t.expired} hangus`, 'text-warning', 'badge-warning')}
      ${metric('Tiket dibatalkan', t.cancelled, 'Oleh pemesan', 'text-error', 'badge-error')}`);
    render($('#clinics'), html`<div class="flex flex-col gap-space-1 border-b border-outline-variant p-space-4"><h2 id="clinics-title" class="text-title-lg">Rata-rata waktu tunggu per poli</h2>
        <p class="hint">Dihitung dari check-in hingga layanan dimulai pada tiket Selesai. Semua poli: ${fmtMinutes(t.avg_wait_minutes)} (${t.wait_samples} sampel).${t.day_closed ? ` ${t.day_closed} tiket belum selesai karena layanan berakhir.` : ''}</p></div>
      ${data.clinics.length ? html`<table class="data-table"><thead><tr><th scope="col">Poli</th><th scope="col">Status online</th><th scope="col" class="num">Total tiket</th><th scope="col" class="num">Selesai</th><th scope="col" class="num">Rata-rata tunggu</th><th scope="col" class="num">Sampel</th></tr></thead><tbody>${data.clinics.map((c) => html`<tr>
        <td data-label="Poli" class="text-label-lg">${c.name}</td><td data-label="Status online">${clinicBadge(c.status)}</td><td data-label="Total tiket" class="num">${c.issued}</td><td data-label="Selesai" class="num">${c.completed}</td>
        <td data-label="Rata-rata tunggu" class="num text-label-lg">${fmtMinutes(c.avg_wait_minutes)}</td><td data-label="Sampel" class="num">${c.wait_samples}</td></tr>`)}</tbody></table>`
      : html`<p class="p-space-6">Tidak ada jadwal poli pada tanggal ini. Ubah filter untuk melihat tanggal lain.</p>`}`);
  },
  onError(error) {
    if (last) return showStale($('#stale'), error, last.updated_at, () => poller.refresh());
    render($('#clinics'), failure('Ringkasan belum bisa dimuat.'));
    $('#retry').onclick = () => poller.refresh();
  },
});
filters.addEventListener('change', () => poller.refresh(true));
filters.addEventListener('submit', (e) => e.preventDefault());
fillClinics(filters.clinic_id).catch(() => {});
