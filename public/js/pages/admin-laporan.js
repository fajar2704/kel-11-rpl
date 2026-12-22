import { $, $$, api, busy, failure, fillClinics, flash, fmtMinutes, fmtNumber, html, localDate, render } from '../core.js';

const filters = $('#filters'), box = $('#report'), message = $('#message');
const saved = new URLSearchParams(location.search);
let group = ['day', 'month', 'year'].includes(saved.get('group')) ? saved.get('group') : 'day', request = 0;

function defaults(g) {
  const today = localDate(new Date().toISOString()), [year] = today.split('-').map(Number);
  const from = new Date(`${today}T00:00:00Z`);
  from.setUTCDate(from.getUTCDate() - 6);
  filters.from.value = g === 'day' ? from.toISOString().slice(0, 10) : `${g === 'month' ? year : year - 4}-01-01`;
  filters.to.value = today;
}
const query = () => new URLSearchParams({ from: filters.from.value, to: filters.to.value, group, ...(filters.clinic_id.value && { clinic_id: filters.clinic_id.value }) });

/** Bagian terhadap keseluruhan: lintasan adalah tiket terbit, isi adalah kunjungan selesai. */
function chart(rows) {
  const clinics = new Map();
  for (const r of rows) {
    const c = clinics.get(r.clinic) ?? { issued: 0, completed: 0 };
    c.issued += r.issued; c.completed += r.completed;
    clinics.set(r.clinic, c);
  }
  const max = Math.max(...[...clinics.values()].map((c) => c.issued));
  return html`<section class="card flex flex-col gap-space-4 p-space-4" aria-labelledby="chart-title"><div class="flex flex-wrap items-baseline justify-between gap-space-2"><h2 id="chart-title" class="text-title-lg">Kunjungan selesai dari tiket terbit</h2>
    <p class="hint flex items-center gap-space-4"><span class="inline-flex items-center gap-space-2"><span class="h-3 w-3 rounded-sm bg-primary"></span>Selesai</span><span class="inline-flex items-center gap-space-2"><span class="h-3 w-3 rounded-sm bg-outline-variant"></span>Terbit</span></p></div>
    <ul class="flex flex-col gap-space-3">${[...clinics].map(([name, c]) => html`<li class="grid grid-cols-[1fr_auto] items-center gap-x-space-4 gap-y-space-1 md:grid-cols-[160px_1fr_190px]" title="${name}: ${c.completed} selesai dari ${c.issued} tiket terbit"><span class="text-label-md">${name}</span>
      <svg class="order-last col-span-2 h-4 w-full md:order-none md:col-span-1" aria-hidden="true"><rect width="${c.issued / max * 100}%" height="16" rx="4" class="fill-outline-variant"/><rect width="${c.completed / max * 100}%" height="16" rx="4" class="fill-primary"/></svg>
      <span class="text-right text-body-sm tabular-nums">${fmtNumber(c.completed)} dari ${fmtNumber(c.issued)} (${fmtNumber(c.issued ? c.completed / c.issued * 100 : 0)}%)</span></li>`)}</ul></section>`;
}

const COLUMNS = [['issued', 'Tiket terbit'], ['completed', 'Selesai'], ['skipped', 'Dilewati'], ['cancelled', 'Dibatalkan'], ['day_closed', 'Layanan berakhir'], ['open', 'Belum selesai']];
const cells = (r) => html`${COLUMNS.map(([key, label]) => html`<td data-label="${label}" class="num ${key === 'completed' ? 'text-label-lg text-primary' : ''}">${fmtNumber(r[key])}${key === 'skipped' && r.expired > 0 && html` <span class="whitespace-nowrap text-body-sm text-on-surface-variant">(${r.expired} hangus)</span>`}</td>`)}
  <td data-label="Rata-rata tunggu" class="num"><span class="whitespace-nowrap">${fmtMinutes(r.avg_wait_minutes)}</span>${r.wait_samples > 0 && html` <span class="whitespace-nowrap text-body-sm text-on-surface-variant">(n=${fmtNumber(r.wait_samples)})</span>`}</td>`;

async function load() {
  const current = ++request;
  for (const b of $$('[data-group]')) { const on = b.dataset.group === group; b.setAttribute('aria-pressed', on); b.classList.toggle('btn-primary', on); b.classList.toggle('btn-secondary', !on); }
  history.replaceState(null, '', `?${query()}`);
  message.hidden = true;
  render(box, html`<p class="card p-space-6">Memuat laporan…</p>`);
  try {
    const data = await api('GET', `admin/reports?${query()}`);
    if (current !== request) return;
    render(box, data.rows.length ? html`${chart(data.rows)}<section class="card overflow-x-auto" aria-label="Tabel laporan"><table class="data-table"><thead><tr><th scope="col">Periode</th><th scope="col">Poli</th>${COLUMNS.map(([, label]) => html`<th scope="col" class="num">${label}</th>`)}<th scope="col" class="num">Rata-rata tunggu</th></tr></thead>
      <tbody>${data.rows.map((r) => html`<tr><td data-label="Periode" class="whitespace-nowrap tabular-nums">${r.period_label.replace(/^(\d+ \p{L}{3})\p{L}*/u, "$1")}</td><td data-label="Poli" class="whitespace-nowrap text-label-lg">${r.clinic}</td>${cells(r)}</tr>`)}<tr class="bg-surface-container font-semibold"><td data-label="Periode">Total</td><td></td>${cells(data.total)}</tr></tbody></table></section>
      <p class="hint">Kunjungan dihitung dari tiket Selesai menurut tanggal kunjungan. Hangus adalah bagian dari Dilewati. ${fmtNumber(data.total.ever_skipped)} tiket pernah dilewati. ${fmtNumber(data.total.online)} tiket terbit online.</p>`
      : html`<div class="card flex flex-col gap-space-2 p-space-6"><h2 class="text-title-lg">Tidak ada kunjungan pada periode ini.</h2><p class="text-on-surface-variant">Ubah filter poli atau tanggal untuk melihat periode lain.</p></div>`);
  } catch (error) {
    if (current !== request) return;
    render(box, failure('Laporan belum bisa dimuat.'));
    $('#retry').onclick = load;
    flash(message, Object.values(error.errors ?? {})[0]?.[0] ?? error.message, 'error');
  }
}

for (const button of $$('[data-export]')) {
  button.addEventListener('click', async () => {
    if (button.getAttribute('aria-disabled')) return;
    busy(button, true);
    message.hidden = true;
    try {
      const response = await fetch(`/api/v1/admin/reports/export?${query()}&format=${button.dataset.export}`, { headers: { Accept: 'application/json' } });
      if (!response.ok) throw new Error((await response.json()).message);
      const link = Object.assign(document.createElement('a'), { href: URL.createObjectURL(await response.blob()), download: `laporan-antrian-${filters.from.value}-sd-${filters.to.value}.${button.dataset.export}` });
      link.click();
      setTimeout(() => URL.revokeObjectURL(link.href), 10000);
    } catch (error) { flash(message, `Berkas belum bisa dibuat. ${error.message}`, 'error'); }
    busy(button, false);
  });
}
$('#group').addEventListener('click', (e) => { const g = e.target.dataset.group; if (g && g !== group) { group = g; defaults(g); load(); } });
filters.addEventListener('change', load);
filters.addEventListener('submit', (e) => e.preventDefault());
defaults(group);
if (saved.get('from')) filters.from.value = saved.get('from');
if (saved.get('to')) filters.to.value = saved.get('to');
fillClinics(filters.clinic_id).catch(() => {}).then(() => { filters.clinic_id.value = saved.get('clinic_id') ?? ''; if (!filters.clinic_id.value) filters.clinic_id.value = ''; load(); });
