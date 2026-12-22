import { $, $$, api, confirmDialog, failure, flash, fmtDate, html, onSubmit, render, wireDialog } from '../core.js';

const DAYS = ['', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu', 'Minggu'];
const list = $('#list'), message = $('#message'), dialog = wireDialog($('#editor')), form = $('form', dialog);
let clinics = [], editing = null;
const hour = (t) => t.replace(':', '.');

/** Menggabungkan hari berurutan yang jadwalnya sama, misalnya Senin – Sabtu 07.30 – 14.00. */
function schedule(c) {
  const groups = [];
  for (const s of c.schedules) {
    const g = groups.at(-1), key = `${s.opens_at}|${s.closes_at}|${s.quota}`;
    if (g && g.key === key && g.to === s.weekday - 1) g.to = s.weekday;
    else groups.push({ key, from: s.weekday, to: s.weekday, ...s });
  }
  return groups;
}
const span = (g) => g.from === g.to ? DAYS[g.from] : `${DAYS[g.from]} – ${DAYS[g.to]}`;

async function load() {
  try { clinics = (await api('GET', 'admin/clinics')).data; } catch { render(list, failure('Data poli belum bisa dimuat.')); $('#retry').onclick = load; return; }
  render(list, clinics.length ? html`<table class="data-table"><thead><tr><th scope="col">Poli</th><th scope="col">Jam layanan</th><th scope="col">Kuota harian</th><th scope="col">Durasi rata-rata</th><th scope="col">Tindakan</th></tr></thead><tbody>${clinics.map((c) => {
    const groups = schedule(c);
    return html`<tr><td data-label="Poli"><span class="text-label-lg">${c.name} (${c.prefix})</span>${c.archived && html` <span class="badge badge-neutral">Arsip</span>`}</td>
      <td data-label="Jam layanan" class="tabular-nums"><span>${groups.length ? groups.map((g) => html`<span class="block">${span(g)}: ${hour(g.opens_at)} – ${hour(g.closes_at)}</span>`) : 'Tidak ada jadwal'}</span></td>
      <td data-label="Kuota harian" class="tabular-nums"><span>${groups.map((g) => html`<span class="block">${g.quota} pasien</span>`)}</span></td><td data-label="Durasi rata-rata" class="tabular-nums">${c.avg_minutes} menit</td>
      <td class="actions"><span class="flex flex-wrap gap-space-2">${c.archived ? html`<button type="button" data-do="restore" data-id="${c.id}" class="btn btn-secondary btn-sm">Aktifkan kembali</button>` : html`<button type="button" data-do="edit" data-id="${c.id}" class="btn btn-secondary btn-sm">Ubah jadwal</button><button type="button" data-do="remove" data-id="${c.id}" class="btn btn-danger-soft btn-sm">Hapus</button>`}</span></td></tr>`;
  })}</tbody></table>` : html`<p class="p-space-6">Belum ada poli. Tambahkan poli pertama untuk membuka pemesanan.</p>`);
}

function open(clinic) {
  editing = clinic;
  $('#editor-title').textContent = clinic ? `Ubah ${clinic.name}` : 'Tambah poli';
  form.reset();
  for (const key of ['name', 'prefix', 'description', 'avg_minutes']) form[key].value = clinic?.[key] ?? '';
  $('#schedule-error').hidden = true;
  render($('#days'), DAYS.slice(1).map((name, i) => {
    const s = clinic?.schedules.find((x) => x.weekday === i + 1);
    return html`<div data-weekday="${i + 1}" class="grid grid-cols-3 items-center gap-space-2 border-t border-outline-variant pt-space-2 sm:grid-cols-[130px_1fr_1fr_1fr]"><label class="col-span-3 flex min-h-[44px] items-center gap-space-2 sm:col-span-1"><input type="checkbox" class="h-5 w-5 accent-primary" name="on" ${s ? 'checked' : ''}> ${name}</label>
      <label class="field gap-space-1"><span class="hint">Buka</span><input type="time" name="opens_at" value="${s?.opens_at ?? '08:00'}" class="input px-space-2" ${s ? '' : 'disabled'}></label><label class="field gap-space-1"><span class="hint">Tutup</span><input type="time" name="closes_at" value="${s?.closes_at ?? '12:00'}" class="input px-space-2" ${s ? '' : 'disabled'}></label><label class="field gap-space-1"><span class="hint">Kuota</span><input type="number" min="0" max="999" name="quota" value="${s?.quota ?? 30}" class="input px-space-2" ${s ? '' : 'disabled'}></label></div>`;
  }).join(''));
  dialog.showModal();
  form.name.focus?.();
}
$('#days').addEventListener('change', (e) => { if (e.target.name === 'on') for (const i of $$('input:not([name=on])', e.target.closest('[data-weekday]'))) i.disabled = !e.target.checked; });

const field = (name) => $(`[name="${name}"]`, form).value.trim();
async function save(confirm = false) {
  const body = { name: field('name'), prefix: field('prefix'), description: field('description') || null, avg_minutes: Number(field('avg_minutes')) || null, confirm,
    schedules: $$('[data-weekday]').filter((r) => $('[name=on]', r).checked).map((r) => ({ weekday: Number(r.dataset.weekday), opens_at: $('[name=opens_at]', r).value, closes_at: $('[name=closes_at]', r).value, quota: $('[name=quota]', r).value })) };
  try {
    const saved = await api(editing ? 'PUT' : 'POST', `admin/clinics${editing ? `/${editing.id}` : ''}`, { body });
    dialog.close();
    await load();
    flash(message, `${saved.name} tersimpan.${saved.affected_tickets ? ` Pemesan dari ${saved.affected_tickets} tiket diberi tahu.` : ''}`, 'success', true);
  } catch (error) {
    if (error.code !== 'CONFIRMATION_REQUIRED') throw error;
    const answer = await confirmDialog({ title: 'Simpan perubahan jadwal?', action: 'Simpan dan beri tahu pemesan', body: html`<p>${error.body.affected_tickets} tiket sudah terbit pada jadwal yang berubah:</p><ul class="list-disc pl-space-6">${error.body.affected.map((a) => html`<li>${a.clinic}, ${fmtDate(a.visit_date)}: ${a.tickets} tiket</li>`)}</ul><p>Tiket tetap tercatat dan menampilkan perubahan jadwal.</p>` });
    if (answer) await save(true);
  }
}
onSubmit(form, () => save(), (error) => {
  const entry = Object.entries(error.errors ?? {}).find(([k]) => k.startsWith('schedules'));
  $('#schedule-error').hidden = !entry;
  if (!entry) return false;
  const index = Number(entry[0].split('.')[1]);
  const day = $$('[data-weekday]').filter((r) => $('[name=on]', r).checked)[index];
  $('#schedule-error').textContent = `${day ? `${DAYS[day.dataset.weekday]}: ` : ''}${entry[1][0]}`;
  return Object.keys(error.errors).every((k) => k.startsWith('schedules'));
});

$('#add').addEventListener('click', () => open(null));
list.addEventListener('click', async (event) => {
  const { do: action, id } = event.target.dataset;
  const clinic = clinics.find((c) => c.id === Number(id));
  if (!clinic) return;
  if (action === 'edit') return open(clinic);
  try {
    if (action === 'restore') await api('POST', `admin/clinics/${id}/restore`);
    else {
      if (!await confirmDialog({ title: `Hapus ${clinic.name}?`, action: 'Hapus poli', body: 'Poli tidak lagi menerima pemesanan. Jika sudah memiliki riwayat, poli diarsipkan sehingga tiket dan laporannya tetap tersimpan.' })) return;
      const { archived } = await api('DELETE', `admin/clinics/${id}`);
      flash(message, archived ? `${clinic.name} diarsipkan karena memiliki riwayat antrian.` : `${clinic.name} dihapus.`, 'success', true);
    }
    load();
  } catch (error) { flash(message, error.message, 'error', true); }
});
load();
