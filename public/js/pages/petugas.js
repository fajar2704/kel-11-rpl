import { $, $$, announce, api, busy, clinicBadge, confirmDialog, failure, flash, fmtDate, fmtTime, html, mutate, onSubmit, poll, render, showErrors, ticketBadge, wireDialog } from '../core.js';

const PRIORITY = { elderly: 'Lansia', pregnant: 'Ibu hamil', disabled: 'Penyandang disabilitas', emergency: 'Gawat darurat' };
const clinicSelect = $('#clinic'), dateSelect = $('#date'), message = $('#message');
let data = null, date = '', skew = 0, working = false, stale = false, lastError = null;

if (clinicSelect) start();

function start() {
  const wanted = new URLSearchParams(location.search).get('poli');
  if (wanted && $(`option[value="${CSS.escape(wanted)}"]`, clinicSelect)) clinicSelect.value = wanted;

  const poller = poll(({ background }) => api('GET', `staff/clinics/${clinicSelect.value}/queue${date ? `?date=${date}` : ''}`, { background }), {
    onData(result) {
      if (data && date && date === data.today && result.today !== data.today) date = ''; // tanggal berganti
      data = result; stale = false; lastError = null;
      skew = new Date(result.updated_at) - Date.now();
      draw();
    },
    onError(error) {
      lastError = error;
      if (data) { stale = true; draw(); return; }
      render($('#current'), failure('Antrian belum bisa dimuat.'));
      render($('#queue'), html`<p class="p-space-6">${error.message}</p>`);
      $('#retry').onclick = () => poller.refresh();
    },
  });
  const now = () => Date.now() + skew;
  const clinicName = () => clinicSelect.selectedOptions[0].textContent.replace(/ \(Kode.*/, '');

  // ---------------------------------------------------------------- Tampilan
  function draw() {
    const { day, current } = data;
    render(dateSelect, [[data.today, 'Hari ini'], [data.tomorrow, 'Besok'], ...new Set(data.follow_ups.map((t) => t.visit_date))].map((d) => Array.isArray(d) ? d : [d, 'Tindak lanjut'])
      .map(([d, label]) => html`<option value="${d}">${label} · ${fmtDate(d, true)}</option>`).join(''));
    dateSelect.value = date || data.today;
    const today = (date || data.today) === data.today;
    drawControls(day, today);
    drawBanners(day);
    drawCurrent(day, current, today);
    drawQueue(day, today);
    $('#updated').textContent = `Diperbarui ${fmtTime(data.updated_at)}`;
    for (const el of $$('[data-context]')) el.textContent = `${clinicName()} · ${fmtDate(data.today)}`;
    // Tindakan yang memerlukan status terkini ditahan sampai data termuat kembali.
    for (const el of $$('#current [data-act], #queue [data-act], #day-controls button, #open-verify, #open-walkin')) if (stale || working) el.disabled = true;
    $('#open-verify').disabled = stale || !day || day.ended;
    $('#open-walkin').disabled = stale || !day?.operating && today;
  }

  function drawControls(day, today) {
    render($('#day-controls'), !day ? html`<span class="badge badge-neutral">Jadwal belum tersedia</span>` : html`
      <span class="hint tabular-nums">${day.hours ?? 'Tidak ada jadwal'} · Kuota ${day.used_slots}/${day.quota}</span>
      <span class="flex items-center gap-space-2"><span class="hint">Online</span>${clinicBadge(day.booking_status)}</span>
      ${today && !day.ended && html`<button type="button" id="day-toggle" data-day="${day.paused ? 'resume' : 'pause'}" class="btn btn-secondary btn-sm">${day.paused ? 'Buka kembali poli' : 'Jeda poli'}</button>
        <button type="button" id="day-close" data-day="close-day" class="btn btn-danger-soft btn-sm">Tutup layanan hari ini</button>`}`);
  }

  function drawBanners(day) {
    render($('#banners'), html`
      ${stale && html`<div role="status" class="notice notice-warning"><p>${lastError?.status === 401 ? 'Sesi berakhir. Masuk kembali untuk melanjutkan.' : html`<strong>Pembaruan tertunda.</strong> Data terakhir pukul ${fmtTime(data.updated_at)}. Tindakan ditahan sampai daftar diperbarui.`}</p>
        ${lastError?.status === 401 ? html`<a class="btn btn-secondary btn-sm" href="/masuk?lanjut=/petugas">Masuk</a>` : html`<button type="button" id="reload" class="btn btn-secondary btn-sm">Perbarui daftar</button>`}</div>`}
      ${day?.paused && html`<div class="notice notice-warning"><p><strong>Poli sedang dijeda: ${day.pause_reason}.</strong> Penerbitan tiket dan panggilan baru dihentikan sementara. Layanan yang sedang berjalan tetap dapat diselesaikan.</p></div>`}
      ${day?.ended && html`<div class="notice border-outline-variant bg-neutral-container"><p><strong>Layanan sudah ditutup.</strong> ${day.end_reason}.</p></div>`}
      ${day && !day.ended && ['closed', 'holiday'].includes(day.booking_status) && !day.paused && html`<div class="notice border-outline-variant bg-neutral-container"><p>${day.booking_reason}</p></div>`}
      ${data.follow_ups.map((t) => html`<div class="notice notice-warning"><p><strong>Tindak lanjut ${fmtDate(t.visit_date)}:</strong> layanan ${t.number} (${t.patient_name}) belum diselesaikan.</p><button type="button" id="follow-${t.id}" data-act="complete" data-id="${t.id}" class="btn btn-secondary btn-sm">Selesaikan layanan</button></div>`)}`);
    const reload = $('#reload');
    if (reload) reload.onclick = () => poller.refresh();
  }

  const row = (label, value, tone = '') => html`<div class="flex items-baseline justify-between gap-space-2"><dt class="hint">${label}</dt><dd class="text-right text-label-md tabular-nums ${tone}">${value}</dd></div>`;

  function drawCurrent(day, t, today) {
    const next = html`<button type="button" id="call-next" data-act="call-next" class="btn btn-outline w-full" ${!day?.operating || t || !data.next_number ? 'disabled' : ''}>Panggil Berikutnya${data.next_number ? ` (${data.next_number})` : ''}</button>`;
    const why = !today ? null : !day?.operating ? 'Panggilan tersedia saat poli buka dan tidak dijeda.' : t ? null : !data.next_number ? 'Belum ada tiket yang menunggu.' : null;
    if (!t) {
      render($('#current'), html`<h2 id="current-title" class="text-title-lg">Panggilan aktif</h2><div class="rounded-card bg-neutral-container p-space-6"><p class="text-title-lg">Belum ada panggilan</p><p class="hint">${today ? 'Panggil nomor berikutnya untuk memulai.' : 'Panggilan hanya tersedia untuk hari ini.'}</p></div>${today && next}${why && html`<p class="hint">${why}</p>`}`);
      return;
    }
    const started = Boolean(t.service_started_at), skippable = now() >= new Date(t.skippable_at);
    const minutes = Math.max(0, Math.floor((now() - new Date(t.cycle_started_at)) / 60000));
    render($('#current'), html`<div class="flex items-center justify-between gap-space-2"><h2 id="current-title" class="text-title-lg">Panggilan aktif</h2><span class="badge badge-active">${started ? 'Sedang dilayani' : 'Dipanggil'}</span></div>
      <div class="flex flex-col gap-space-2 rounded-card bg-primary p-space-6 text-on-primary"><p class="text-body-sm">Nomor antrian saat ini</p><p class="text-ticket-lg-mobile tabular-nums md:text-ticket-lg">${t.number}</p><p class="text-label-lg">${t.patient_name}</p><p class="text-body-sm tabular-nums">Lahir ${fmtDate(t.birth_date).replace(/^\S+ /, '')} · NIK berakhir ${t.nik_hint}</p></div>
      <dl class="flex flex-col gap-space-2 border-b border-outline-variant pb-space-4">
        ${t.priority && row('Prioritas', t.priority_label)}
        ${row('Waktu check-in', fmtTime(t.checked_in_at) || 'Belum check-in', t.checked_in_at ? '' : 'text-warning')}
        ${row('Mulai layanan', fmtTime(t.service_started_at) || 'Belum dimulai')}
        ${!started && row('Sejak dipanggil', `${minutes} menit${skippable ? ' (dapat dilewati)' : ''}`, skippable ? 'text-warning' : '')}
        ${row('Jumlah panggil ulang', `${t.recall_count} kali`)}
        ${t.skip_count > 0 && row('Pernah dilewati', `${t.skip_count} kali`, 'text-warning')}
      </dl>
      <div class="flex flex-col gap-space-3">
        <div class="grid grid-cols-1 gap-space-3 sm:grid-cols-2">
          ${!started && !t.checked_in_at ? html`<button type="button" id="act-start" data-act="check-in" data-id="${t.id}" class="btn btn-primary">Verifikasi kedatangan</button>` : html`<button type="button" id="act-start" data-act="start" data-id="${t.id}" class="btn btn-primary" ${started ? 'disabled' : ''}>Mulai Layanan</button>`}
          <button type="button" id="act-complete" data-act="complete" data-id="${t.id}" class="btn btn-soft" ${started ? '' : 'disabled'}>Selesaikan Layanan</button>
          <button type="button" id="act-recall" data-act="recall" data-id="${t.id}" class="btn btn-secondary" ${started ? 'disabled' : ''}>Panggil Ulang</button>
          <button type="button" id="act-skip" data-act="skip" data-id="${t.id}" class="btn btn-warning" ${started || !skippable ? 'disabled' : ''}>Lewati</button>
        </div>
        ${!started && html`<p class="hint">${!t.checked_in_at ? 'Verifikasi kedatangan sebelum memulai layanan. ' : ''}${skippable ? '' : `Tiket dapat dilewati mulai ${fmtTime(t.skippable_at)}.`}</p>`}
        ${next}
      </div>`);
  }

  function actions(t, today, current) {
    const button = (act, label, title) => html`<button type="button" id="${act}-${t.id}" data-act="${act}" data-id="${t.id}" aria-label="${title ?? label} ${t.number}" class="btn btn-secondary btn-sm">${label}</button>`;
    if (t.id === current?.id) return html`<span class="hint">Aktif di panel panggilan</span>`;
    if (!today || data.day.ended) return t.completed_at ? html`<span class="hint">Selesai ${fmtTime(t.completed_at)}</span>` : html`<span class="hint">Tidak ada tindakan</span>`;
    if (t.can_return) return button('requeue', 'Kembalikan');
    if (t.status === 'waiting' && !t.status_detail) return html`<span class="flex flex-wrap gap-space-2">${!t.checked_in_at && button('check-in', 'Check-in')}${button('priority', t.priority ? 'Ubah prioritas' : 'Prioritaskan')}</span>`;
    if (t.status_detail === 'expired') return html`<span class="hint">Tidak dapat kembali</span>`;
    return html`<span class="hint">${t.completed_at ? `Selesai ${fmtTime(t.completed_at)}` : 'Tidak ada tindakan'}</span>`;
  }

  function drawQueue(day, today) {
    const list = data.tickets;
    render($('#queue'), html`<div class="flex flex-wrap items-center justify-between gap-space-2 border-b border-outline-variant p-space-4"><h2 id="queue-title" class="text-title-lg">Daftar antrian ${clinicName()}</h2><span class="hint tabular-nums">${list.filter((t) => t.status === 'waiting' && !t.status_detail).length} menunggu · ${list.length} tiket</span></div>
      ${list.length ? html`<table class="data-table"><thead><tr><th scope="col">Nomor</th><th scope="col">Status</th><th scope="col">Waktu check-in</th><th scope="col">Tindakan</th></tr></thead><tbody>${list.map((t) => html`<tr class="${t.id === data.current?.id ? 'bg-success-container' : ''}">
        <td data-label="Nomor"><span><span class="block text-label-lg tabular-nums">${t.number}</span><span class="block text-body-sm text-on-surface-variant">${t.patient_name}</span></span></td>
        <td data-label="Status"><span class="inline-flex flex-wrap justify-end gap-space-1 md:justify-start">${ticketBadge(t)}${t.priority && html`<span class="badge badge-success">${t.priority_label}</span>`}</span></td>
        <td data-label="Waktu check-in" class="tabular-nums">${fmtTime(t.checked_in_at) || html`<span class="whitespace-nowrap text-body-sm text-on-surface-variant">Belum check-in</span>`}</td>
        <td data-label="Tindakan">${actions(t, today, data.current)}</td></tr>`)}</tbody></table>`
      : html`<div class="flex flex-col gap-space-2 p-space-6"><h3 class="text-title-lg">Belum ada antrian untuk poli ini.</h3><p class="text-on-surface-variant">Pasien yang mendaftar online atau melalui loket akan muncul di sini.</p></div>`}`);
  }

  // ---------------------------------------------------------------- Tindakan
  function report(error) {
    flash(message, html`<p>${error.message}</p>${error.code === 'STALE_STATE' && html`<p class="hint">Daftar sudah dimuat ulang. Periksa lalu ulangi tindakan.</p>`}`, 'error', true);
  }

  async function run(button, task) {
    if (working) return;
    working = true;
    message.hidden = true;
    busy(button, true);
    for (const el of $$('[data-act], [data-day]')) if (el !== button) el.disabled = true;
    try { await task(); } catch (error) { if (!error.code) console.error(error); report(error); }
    working = false;
    for (const id of ['#current', '#queue', '#banners', '#day-controls']) $(id)._html = null; // pulihkan keadaan tombol
    draw();
    poller.refresh(true);
  }

  async function ticketAction(button) {
    const { act, id } = button.dataset;
    if (act === 'call-next') {
      return run(button, async () => {
        const { ticket } = await mutate(`staff/clinics/${clinicSelect.value}/call-next`, { expected_day_revision: data.day.revision });
        announce(ticket ? `Nomor ${ticket.number} dipanggil.` : 'Tidak ada tiket yang menunggu.');
      });
    }
    const t = [...data.tickets, ...data.follow_ups].find((x) => x.id === id);
    if (act === 'check-in') return openVerify(t.number);
    const body = { expected_ticket_version: t.version };
    if (act === 'skip') {
      const last = t.skip_count === 1;
      const answer = await confirmDialog({
        title: `Lewati ${t.number}?`, action: last ? 'Lewati dan hanguskan' : 'Lewati', tone: last ? 'danger' : 'primary',
        body: `${last ? 'Tiket ini sudah pernah dilewati. Jika dilewati lagi, tiket hangus dan tidak dapat dikembalikan.' : 'Pasien dapat kembali satu kali melalui petugas.'} Nomor berikutnya langsung dipanggil jika tersedia.`,
        reason: t.checked_in_at ? { label: 'Alasan (pasien sudah check-in)', required: true, options: ['Tidak ada di ruang tunggu', 'Meminta ditunda'] } : null,
      });
      if (!answer) return;
      body.reason = answer.reason;
    }
    if (act === 'requeue') {
      const answer = await confirmDialog({ title: `Kembalikan ${t.number} ke antrian?`, action: 'Pasien sudah hadir', tone: 'primary', body: `Pastikan ${t.patient_name} sudah berada di lokasi. Tiket masuk ke akhir kelompoknya dengan nomor yang sama.` });
      if (!answer) return;
    }
    if (act === 'priority') {
      const choice = await choosePriority(t);
      if (choice === undefined) return;
      body.category = choice;
    }
    return run(button, async () => {
      const result = await mutate(`staff/tickets/${t.id}/${act}`, body);
      announce(result.called ? `Nomor ${result.called.number} dipanggil.` : `Tiket ${t.number} diperbarui.`);
    });
  }

  function choosePriority(t) {
    const dialog = document.createElement('dialog');
    dialog.setAttribute('aria-labelledby', 'priority-title');
    dialog.innerHTML = html`<form method="dialog" class="flex flex-col gap-space-4 p-space-6"><h2 id="priority-title" class="text-title-lg">Prioritas untuk ${t.number}</h2><p class="hint">Tiket prioritas dipanggil lebih dulu sesuai SOP. Kategori dan petugas tercatat dalam audit, dan tidak tampil di layar publik.</p>
      <fieldset class="flex flex-col gap-space-2"><legend class="sr-only">Kategori</legend>${Object.entries(PRIORITY).map(([value, label]) => html`<label class="choice"><input type="radio" name="category" value="${value}" ${t.priority === value ? 'checked' : ''} required> ${label}</label>`)}</fieldset>
      <div class="flex flex-wrap justify-end gap-space-3"><button type="button" data-close class="btn btn-secondary">Kembali</button>${t.priority && html`<button value="remove" formnovalidate class="btn btn-secondary">Hapus prioritas</button>`}<button value="save" class="btn btn-primary">Simpan prioritas</button></div></form>`.toString();
    document.body.append(dialog);
    wireDialog(dialog);
    return new Promise((resolve) => {
      let result;
      $('form', dialog).addEventListener('submit', (event) => { result = event.submitter.value === 'remove' ? null : new FormData(event.target).get('category'); });
      dialog.addEventListener('close', () => { dialog.remove(); resolve(result); });
      dialog.showModal();
    });
  }

  document.addEventListener('click', async (event) => {
    const act = event.target.closest('[data-act]');
    if (act) return ticketAction(act);
    const control = event.target.closest('[data-day]');
    if (!control) return;
    const action = control.dataset.day;
    let reason = null;
    if (action !== 'resume') {
      const waiting = data.tickets.filter((t) => t.can_return || (['waiting', 'called'].includes(t.status) && !t.status_detail)).length;
      const answer = await confirmDialog(action === 'pause'
        ? { title: `Jeda ${clinicName()}?`, action: 'Jeda poli', tone: 'primary', body: 'Penerbitan tiket dan panggilan baru berhenti sementara. Tiket yang sudah terbit tetap berlaku.', reason: { label: 'Alasan', required: true, options: ['Istirahat petugas', 'Gangguan peralatan', 'Dokter belum tersedia'] } }
        : { title: `Tutup layanan ${clinicName()} hari ini?`, action: 'Tutup layanan hari ini', body: `${waiting} tiket yang belum dilayani akan berakhir dengan keterangan Layanan berakhir. Tindakan ini tidak dapat dibatalkan.`, reason: { label: 'Alasan', required: true, options: ['Jam layanan berakhir', 'Dokter berhalangan'] } });
      if (!answer) return;
      reason = answer.reason;
    }
    run(control, () => mutate(`staff/clinics/${clinicSelect.value}/${action}`, { expected_day_revision: data.day.revision, reason }));
  });

  clinicSelect.addEventListener('change', () => { history.replaceState(null, '', `?poli=${clinicSelect.value}`); switchView(); });
  dateSelect.addEventListener('change', () => { date = dateSelect.value === data.today ? '' : dateSelect.value; switchView(); });
  function switchView() {
    message.hidden = true;
    data = null;
    render($('#current'), html`<p>Memuat antrian…</p>`);
    render($('#queue'), html`<p class="p-space-6">Memuat antrian…</p>`);
    render($('#day-controls'), '');
    render($('#banners'), '');
    poller.refresh(true);
  }
  setInterval(() => { if (data?.current && !working) draw(); }, 15000); // durasi panggilan

  // ---------------------------------------------------------------- Verifikasi kedatangan
  const verify = wireDialog($('#verify')), verifyForm = $('#verify-form'), result = $('#verify-result');
  let stream = null;

  function openVerify(code = '') {
    render(result, '');
    showErrors(verifyForm, {});
    verifyForm.code.value = code;
    verify.showModal();
    verifyForm.code.focus();
  }
  async function checkIn(code) {
    const { ticket, already_checked_in: already } = await mutate(`staff/clinics/${clinicSelect.value}/check-ins`, { code });
    render(result, html`<div class="notice notice-success"><p><strong class="tabular-nums">${ticket.number} · ${ticket.patient_name}</strong><br>${already ? 'Sudah tercatat hadir' : 'Kedatangan tercatat'} pukul ${fmtTime(ticket.checked_in_at)}. Cocokkan tanggal lahir ${fmtDate(ticket.birth_date).replace(/^\S+ /, '')} dan NIK berakhir ${ticket.nik_hint}.</p></div>`);
    verifyForm.code.value = '';
    poller.refresh(true);
  }
  $('#open-verify').addEventListener('click', () => openVerify());
  onSubmit(verifyForm, (form) => { render(result, ''); return checkIn(form.get('code').trim()); });

  $('#scan').addEventListener('click', async () => {
    if (stream) return stopScan();
    render(result, '');
    try {
      if (!navigator.mediaDevices) throw new Error('unavailable');
      stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' } });
      if (!window.jsQR) await new Promise((ok, fail) => document.head.append(Object.assign(document.createElement('script'), { src: '/js/vendor/jsQR.js', onload: ok, onerror: fail })));
      if (!verify.open) return stopScan();
      const video = $('#video');
      video.srcObject = stream;
      $('#scanner').hidden = false;
      $('#scan span').textContent = 'Hentikan pemindaian';
      await video.play();
      scanFrame(video, document.createElement('canvas'));
    } catch {
      stopScan();
      render(result, html`<p class="notice notice-warning">Kamera tidak dapat digunakan. Izinkan akses kamera atau masukkan nomor tiket.</p>`);
    }
  });
  function scanFrame(video, canvas) {
    if (!stream) return;
    if (video.videoWidth) {
      const scale = Math.min(1, 640 / video.videoWidth);
      canvas.width = video.videoWidth * scale; canvas.height = video.videoHeight * scale;
      const context = canvas.getContext('2d', { willReadFrequently: true });
      context.drawImage(video, 0, 0, canvas.width, canvas.height);
      const found = window.jsQR(context.getImageData(0, 0, canvas.width, canvas.height).data, canvas.width, canvas.height);
      if (found?.data) {
        stopScan();
        checkIn(found.data.slice(0, 80)).catch((error) => render(result, html`<p class="notice notice-error">${error.message}</p>`));
        return;
      }
    }
    setTimeout(() => scanFrame(video, canvas), 180);
  }
  function stopScan() {
    stream?.getTracks().forEach((track) => track.stop());
    stream = null;
    $('#scanner').hidden = true;
    $('#scan span').textContent = 'Pindai QR';
  }
  verify.addEventListener('close', stopScan);

  // ---------------------------------------------------------------- Tiket loket
  const walkin = wireDialog($('#walkin')), walkinForm = $('#walkin-form'), issued = $('#walkin-result');
  $('#open-walkin').addEventListener('click', () => { walkinForm.hidden = false; issued.hidden = true; walkin.showModal(); walkinForm.full_name.focus(); });
  walkin.addEventListener('close', () => walkinForm.reset()); // jangan tinggalkan data pasien di layar loket
  onSubmit(walkinForm, async (form) => {
    const { ticket } = await mutate(`staff/clinics/${clinicSelect.value}/walk-ins`, Object.fromEntries(form));
    render(issued, html`<div class="rounded-card bg-primary p-space-6 text-on-primary"><p class="text-body-sm">Nomor antrian</p><p class="text-ticket-lg-mobile tabular-nums">${ticket.number}</p><p class="text-label-lg">${ticket.patient_name}</p><p>${clinicName()}</p></div>
      <div class="flex flex-wrap justify-end gap-space-3"><button type="button" id="print" class="btn btn-secondary">Cetak tiket</button><button type="button" id="another" class="btn btn-primary">Buat tiket lain</button></div>`);
    walkinForm.hidden = true;
    walkinForm.reset();
    issued.hidden = false;
    $('#another').onclick = () => { issued.hidden = true; walkinForm.hidden = false; walkinForm.full_name.focus(); };
    $('#print').onclick = () => {
      render($('#print-area'), html`<div class="p-space-4 text-center"><p>Antrian Puskesmas</p><p class="text-ticket-lg tabular-nums">${ticket.number}</p><p class="text-title-lg">${clinicName()}</p><p>${fmtDate(data?.today ?? '')}</p></div>`);
      print();
    };
    $('#another').focus();
    poller.refresh(true);
  });
}
