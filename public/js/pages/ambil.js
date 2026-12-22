import { $, $$, api, clinicBadge, fmtDate, html, mutate, onSubmit, render } from '../core.js';

const summary = $('#summary'), form = $('#booking'), blocked = $('#blocked');
const { clinic: clinicId, date } = summary.dataset;

function block(title, message, alternative, extra) {
  render(blocked, html`<h2 class="text-title-lg">${title}</h2><p>${message}</p>
    <div class="flex flex-wrap gap-space-3">${alternative && html`<a class="btn btn-secondary" href="/ambil?poli=${clinicId}&tanggal=${alternative}">Pilih tanggal lain: ${fmtDate(alternative)}</a>`}
    ${extra}<a class="btn btn-secondary" href="/">Kembali ke jadwal</a></div>`);
  blocked.hidden = false;
  form.hidden = true;
  blocked.focus();
}

async function load() {
  try {
    const data = await api('GET', `clinics?date=${encodeURIComponent(date)}`);
    const c = data.clinics.find((x) => x.id === Number(clinicId));
    if (!c) { summary.hidden = true; return block('Poli tidak ditemukan', 'Pilih poli dari halaman jadwal.'); }
    render(summary, html`<div class="flex items-start justify-between gap-space-2"><div><p class="hint">Poli tujuan</p><h2 class="text-title-lg">${c.name}</h2></div>${clinicBadge(c.status)}</div>
      <div class="flex flex-col gap-space-1 border-t border-outline-variant pt-space-3 tabular-nums"><p>${data.date === data.today ? 'Hari ini' : 'Besok'} · ${fmtDate(data.date)}</p>
      <p class="hint">${c.hours ? `Jam pelayanan: ${c.hours} · ` : ''}Sisa kuota: ${c.remaining}</p></div>`);
    if (c.status !== 'open') return block(c.status === 'full' ? 'Kuota antrian habis' : 'Pemesanan ditutup', c.reason);
    form.hidden = false;
  } catch (error) {
    render(summary, html`<p role="alert">Jadwal belum bisa dimuat. ${error.message}</p><button type="button" id="retry" class="btn btn-primary self-start">Coba lagi</button>`);
    $('#retry').onclick = load;
  }
}

for (const radio of $$('[name=visitor]', form)) radio.addEventListener('change', () => { $('#family').hidden = form.visitor.value !== 'family'; });

onSubmit(form, async (data) => {
  const body = { clinic_id: Number(clinicId), visit_date: date, visitor: data.get('visitor') };
  if (body.visitor === 'family') {
    body.family = Object.fromEntries(['full_name', 'nik', 'birth_date'].map((k) => [k, data.get(`family.${k}`).trim()]));
    body.consent = data.get('consent') === '1';
  }
  location.assign(`/tiket/${(await mutate('tickets', body)).id}`);
  return 'leaving';
}, (error) => {
  if (['QUOTA_FULL', 'BOOKING_CLOSED'].includes(error.code)) {
    block(error.code === 'QUOTA_FULL' ? 'Kuota antrian habis' : 'Pemesanan ditutup', error.message, error.body.alternative_date);
    return true;
  }
  if (error.code === 'ACTIVE_TICKET_EXISTS' && error.body.ticket_id) {
    block('Tiket sudah ada', error.message, null, html`<a class="btn btn-primary" href="/tiket/${error.body.ticket_id}">Lihat tiket saya</a>`);
    return true;
  }
  return false;
});
load();
