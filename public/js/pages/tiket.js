import { $, announce, api, confirmDialog, failure, fmtDate, fmtTime, html, mutate, poll, render, setUnread, showStale, ticketBadge } from '../core.js';
import { loadHistory } from '../riwayat.js';

const box = $('#tickets'), id = box.dataset.id;
let tickets = null, updatedAt = null, paused = false, known = {}, errors = {}, cancelling = null;

function estimate(t) {
  if (t.status === 'called') return t.service_started ? 'Sedang dilayani' : 'Giliran Anda sekarang';
  if (t.ahead === null) return null;
  if (t.estimate_basis === 'opening') return t.estimated_wait_minutes ? `Perkiraan ${t.estimated_wait_minutes} menit sejak dibuka pukul ${t.opens_at}` : `Saat layanan dibuka pukul ${t.opens_at}`;
  return t.ahead === 0 ? 'Giliran berikutnya' : `Perkiraan ${t.estimated_wait_minutes} menit`;
}
const row = (label, value, strong = false) => value !== null && value !== false && html`<div class="flex items-baseline justify-between gap-space-3"><dt class="hint shrink-0">${label}</dt><dd class="text-right tabular-nums ${strong ? 'text-label-lg' : ''}">${value}</dd></div>`;

const card = (t) => html`<article class="card flex flex-col gap-space-4 p-space-6" aria-label="Tiket ${t.number}">
  <div class="flex flex-wrap items-start justify-between gap-space-3"><div class="flex flex-col gap-space-1"><p class="hint">Nomor antrian</p><p class="text-ticket-lg-mobile tabular-nums text-primary md:text-ticket-lg">${t.number}</p></div>${ticketBadge(t)}</div>
  ${t.status === 'called' && !t.service_started && html`<div class="flex flex-col gap-space-1 rounded-control bg-primary p-space-4 text-on-primary"><p class="text-label-lg">Nomor Anda sedang dipanggil</p><p>Silakan menuju ${t.clinic.name} sekarang dan tunjukkan QR ini kepada petugas.</p></div>`}
  ${t.can_return && html`<p class="rounded-control border border-warning bg-warning-container p-space-4 text-warning">Nomor Anda dilewati karena belum hadir. Lapor ke petugas untuk kembali ke antrian. Tiket hangus jika dilewati dua kali.</p>`}
  ${t.notice && html`<p class="rounded-control border border-warning bg-warning-container p-space-4 text-warning">${t.notice}</p>`}
  <hr class="border-outline-variant">
  <dl class="flex flex-col gap-space-3">
    ${row('Poli', t.clinic.name, true)}${row('Tanggal kunjungan', fmtDate(t.visit_date))}${row('Jam pelayanan', t.hours)}${row('Nama pasien', t.patient_name)}
    ${t.is_today && ['waiting', 'called'].includes(t.status) && !t.status_detail && row('Sedang dipanggil', t.current_number ?? 'Belum ada panggilan')}
    ${t.ahead !== null && row('Antrian di depan', `${t.ahead} antrian`, true)}${row('Perkiraan tunggu', estimate(t))}
    ${t.checked_in_at && row('Kedatangan', `Terverifikasi ${fmtTime(t.checked_in_at)}`)}
  </dl>
  ${t.status === 'waiting' && !t.is_today && !t.status_detail && html`<p class="hint rounded-control bg-surface-container p-space-3">Posisi langsung tersedia pada hari pelayanan. Perkiraan berlaku sejak layanan dibuka dan urutan dapat berubah sebelum layanan dimulai.</p>`}
  ${t.qr_payload && html`<hr class="border-outline-variant"><div class="flex flex-col items-center gap-space-2 py-space-2"><div class="rounded-control border border-outline-variant bg-surface p-space-3"><img src="/api/v1/tickets/${t.id}/qr.svg" width="176" height="176" alt="Kode QR tiket ${t.number}"></div><p class="hint text-center">Tunjukkan QR atau sebutkan nomor tiket kepada petugas.</p></div>`}
  ${errors[t.id] && html`<p role="alert" class="notice notice-error">${errors[t.id]}</p>`}
  ${t.can_cancel && html`<button type="button" id="cancel-${t.id}" data-cancel="${t.id}" class="btn btn-danger-soft w-full" ${cancelling === t.id ? 'disabled' : ''}>${cancelling === t.id ? 'Membatalkan…' : 'Batalkan antrian'}</button>`}
</article>`;

function draw() {
  render(box, html`${tickets.length ? tickets.map(card) : html`<section class="card flex flex-col items-start gap-space-4 p-space-6"><h2 class="text-title-lg">Belum ada tiket aktif</h2><p class="text-on-surface-variant">Anda belum memiliki nomor antrian untuk hari ini atau besok.</p><a href="/" class="btn btn-primary">Lihat jadwal poli</a></section>`}
    <p class="hint tabular-nums">${paused ? 'Pembaruan dijeda. ' : ''}Data terakhir: ${fmtTime(updatedAt)}</p>`);
}

const poller = poll(async ({ background }) => {
  const [result, unread] = await Promise.all([
    paused ? null : api('GET', id ? `tickets/${id}/status` : 'tickets?scope=active', { background }),
    api('GET', 'notifications?count_only=1', { background: true }),
  ]);
  return { result, unread: unread.unread };
}, {
  onData({ result, unread }) {
    setUnread(unread);
    showStale($('#stale'), null);
    if (!result || paused) return;
    const next = id ? [result] : result.data;
    for (const t of next) {
      if (known[t.id] && known[t.id] !== t.status && t.status === 'called') announce(`Nomor ${t.number} dipanggil. Silakan menuju ${t.clinic.name}.`);
      known[t.id] = t.status;
    }
    if (tickets && !id && next.length !== tickets.length) loadHistory();
    tickets = next;
    updatedAt = result.updated_at;
    draw();
  },
  onError(error) {
    if (error.status === 404) { poller.stop(); render(box, html`<section class="card flex flex-col items-start gap-space-4 p-space-6"><h2 class="text-title-lg">Tiket tidak ditemukan</h2><a class="btn btn-primary" href="/tiket">Buka Tiket saya</a></section>`); return; }
    if (tickets) return showStale($('#stale'), error, updatedAt, () => poller.refresh());
    render(box, failure('Tiket belum bisa dimuat.'));
    $('#retry').onclick = () => poller.refresh();
  },
});

$('#pause').addEventListener('click', () => {
  paused = !paused;
  $('#pause').textContent = paused ? 'Lanjutkan pembaruan' : 'Jeda pembaruan';
  if (tickets) draw();
  if (!paused) poller.refresh();
});

box.addEventListener('click', async (event) => {
  const t = tickets?.find((x) => x.id === event.target.closest('[data-cancel]')?.dataset.cancel);
  if (!t || cancelling) return;
  const answer = await confirmDialog({ title: `Batalkan antrian ${t.number}?`, action: 'Batalkan antrian', body: `Nomor ${t.number} untuk ${t.clinic.name} pada ${fmtDate(t.visit_date)} akan dibatalkan dan tidak dapat dikembalikan.` });
  if (!answer) return;
  cancelling = t.id; delete errors[t.id]; draw();
  try {
    const done = await mutate(`tickets/${t.id}/cancel`, { expected_ticket_version: t.version });
    announce(`Antrian ${t.number} dibatalkan.`);
    tickets = id ? [done] : tickets.filter((x) => x.id !== t.id);
    loadHistory();
  } catch (error) { errors[t.id] = error.message; }
  cancelling = null;
  draw();
  poller.refresh(true);
});
loadHistory();
