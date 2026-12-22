import { $, api, confirmDialog, failure, fillClinics, flash, fmtDate, html, onSubmit, render } from '../core.js';

const form = $('#closure'), list = $('#list'), message = $('#message'), impact = $('#impact');
let closures = [], checking = 0;
const scope = () => ({ date: form.date.value, clinic_id: form.clinic_id.value ? Number(form.clinic_id.value) : null });
const scopeName = () => form.clinic_id.value ? form.clinic_id.selectedOptions[0].textContent : 'seluruh Puskesmas';

async function load() {
  try {
    const data = await api('GET', 'admin/closures');
    closures = data.data;
    form.date.min = data.today;
    render(list, closures.length ? html`<ul class="divide-y divide-outline-variant">${closures.map((c) => html`<li class="flex flex-wrap items-center justify-between gap-space-3 p-space-4"><div><p class="text-label-lg">${c.reason}</p><p class="hint tabular-nums">${fmtDate(c.date)} · ${c.clinic ?? 'Seluruh Puskesmas'}${c.affected_tickets ? ` · ${c.affected_tickets} tiket terdampak` : ''}</p></div>
      <div class="flex flex-wrap items-center gap-space-3"><span class="badge ${c.clinic ? 'badge-neutral' : 'badge-warning'}">${c.clinic ? 'Penutupan poli' : 'Libur Puskesmas'}</span><button type="button" data-id="${c.id}" class="btn btn-secondary btn-sm" aria-label="Hapus penutupan ${c.reason}">Hapus</button></div></li>`)}</ul>` : html`<p class="p-space-4">Belum ada libur atau penutupan mulai hari ini.</p>`);
  } catch { render(list, failure('Penutupan belum bisa dimuat.')); $('#retry').onclick = load; }
}

async function preview() {
  const { date, clinic_id: clinic } = scope(), current = ++checking;
  impact.hidden = true;
  if (!date) return;
  try {
    const { affected_tickets: n } = await api('GET', `admin/closures/impact?${new URLSearchParams({ date, ...(clinic && { clinic_id: clinic }) })}`);
    if (current !== checking) return;
    impact.textContent = n ? `${n} tiket sudah terbit untuk ${fmtDate(date)}. Tiket tetap tercatat dan pemesannya menerima pemberitahuan.` : `Tidak ada tiket terdampak pada ${fmtDate(date)}.`;
    impact.hidden = false;
  } catch { /* kesalahan tanggal ditampilkan saat formulir dikirim */ }
}
form.addEventListener('change', (e) => { if (e.target.name !== 'reason') preview(); });

onSubmit(form, async () => {
  const body = { ...scope(), reason: form.reason.value.trim() };
  if (body.date && body.reason) {
    const { affected_tickets: n } = await api('GET', `admin/closures/impact?${new URLSearchParams({ date: body.date, ...(body.clinic_id && { clinic_id: body.clinic_id }) })}`);
    const answer = await confirmDialog({ title: `Tutup ${scopeName()} pada ${fmtDate(body.date)}?`, action: 'Simpan penutupan', body: n ? `Pemesanan baru ditolak. ${n} tiket yang sudah terbit tetap tercatat, dan pemesannya diberi tahu tentang perubahan jadwal.` : 'Pemesanan baru pada tanggal ini akan ditolak.' });
    if (!answer) return;
    body.confirm = true;
  }
  const { affected_tickets: affected } = await api('POST', 'admin/closures', { body });
  form.reset();
  impact.hidden = true;
  await load();
  flash(message, `Penutupan tersimpan.${affected ? ` ${affected} tiket terdampak.` : ''}`, 'success', true);
});

list.addEventListener('click', async (event) => {
  const c = closures.find((x) => x.id === Number(event.target.dataset.id));
  if (!c || !await confirmDialog({ title: 'Hapus penutupan ini?', action: 'Hapus penutupan', body: `Layanan ${c.clinic ?? 'seluruh Puskesmas'} pada ${fmtDate(c.date)} kembali mengikuti jadwal rutin.` })) return;
  try { await api('DELETE', `admin/closures/${c.id}`); await load(); flash(message, 'Penutupan dihapus. Layanan kembali mengikuti jadwal rutin.', 'success', true); } catch (error) { flash(message, error.message, 'error', true); }
});
fillClinics(form.clinic_id, { archived: false }).catch(() => flash(message, 'Daftar poli belum bisa dimuat. Muat ulang halaman.', 'error'));
load();
