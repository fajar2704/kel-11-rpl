import { $, $$, api, confirmDialog, failure, fillClinics, flash, html, onSubmit, render, wireDialog } from '../core.js';

const ROLE = { staff: 'Petugas', patient: 'Pasien', admin: 'Admin' };
const list = $('#list'), message = $('#message'), search = $('#filters'), dialog = wireDialog($('#editor')), form = $('form', dialog);
let role = '', page = 1, users = [], editing = null, request = 0;

async function load() {
  const current = ++request;
  for (const b of $$('#roles [data-role]')) { const on = b.dataset.role === role; b.setAttribute('aria-pressed', on); b.classList.toggle('btn-primary', on); b.classList.toggle('btn-secondary', !on); }
  try {
    const result = await api('GET', `admin/users?${new URLSearchParams({ page, ...(role && { role }), ...(search.q.value.trim() && { q: search.q.value.trim() }) })}`);
    if (current !== request) return;
    users = result.data;
    render(list, users.length ? html`<table class="data-table"><thead><tr><th scope="col">Nama</th><th scope="col">Peran</th><th scope="col">Status akun</th><th scope="col">Tindakan</th></tr></thead><tbody>${users.map((u) => html`<tr>
      <td data-label="Nama"><span><span class="block text-label-lg">${u.name}</span><span class="hint block tabular-nums">${u.nik_masked ? `NIK ${u.nik_masked}` : u.phone}</span></span></td>
      <td data-label="Peran"><span><span class="block">${ROLE[u.role]}</span>${u.role === 'staff' && html`<span class="hint block">${u.clinics.map((c) => c.name).join(', ') || 'Belum ada penugasan'}</span>`}</span></td>
      <td data-label="Status akun"><span class="badge ${u.status === 'active' ? 'badge-success' : 'badge-neutral'}">${u.status === 'active' ? 'Aktif' : 'Nonaktif'}</span></td>
      <td class="actions">${u.is_self ? html`<span class="hint">Akun Anda</span>` : html`<span class="flex flex-wrap gap-space-2"><button type="button" data-do="edit" data-id="${u.id}" class="btn btn-secondary btn-sm">Ubah</button><button type="button" data-do="reset" data-id="${u.id}" class="btn btn-secondary btn-sm">Atur ulang sandi</button>
        ${u.status === 'active' ? html`<button type="button" data-do="disable" data-id="${u.id}" class="btn btn-danger-soft btn-sm">Nonaktifkan</button>` : html`<button type="button" data-do="enable" data-id="${u.id}" class="btn btn-secondary btn-sm">Aktifkan</button>`}</span>`}</td></tr>`)}</tbody></table>` : html`<p class="p-space-6">Tidak ada akun yang sesuai dengan filter.</p>`);
    render($('#pager'), html`${page > 1 && html`<button type="button" data-page="-1" class="btn btn-secondary btn-sm">Sebelumnya</button>`}${result.has_more && html`<button type="button" data-page="1" class="btn btn-secondary btn-sm">Berikutnya</button>`}`);
  } catch { if (current !== request) return; render(list, failure('Akun belum bisa dimuat.')); $('#retry').onclick = load; }
}

function passwordNotice(name, password) {
  flash(message, html`<div class="flex flex-col gap-space-2"><p><strong>Kata sandi sementara untuk ${name}</strong></p><p class="text-title-lg tabular-nums">${password}</p><p>Tampil satu kali dan berlaku 24 jam. Serahkan langsung setelah identitas diperiksa. Pengguna akan diminta menggantinya.</p></div>`, 'warning', true);
}

function open(user) {
  editing = user;
  form.reset();
  $('#editor-title').textContent = user ? `Ubah akun ${user.name}` : 'Tambah akun';
  if (user) { form.role.value = user.role; $('[name=name]', form).value = user.name; form.phone.value = user.phone ?? ''; }
  for (const box of $$('#assign input')) box.checked = Boolean(user?.clinics.some((c) => c.id === Number(box.value)));
  shape();
  dialog.showModal();
  if (user) form.phone.focus();
}
function shape() {
  for (const el of $$('[data-for]', form)) {
    const targets = el.dataset.for.split(' ');
    el.hidden = targets.includes('new') ? Boolean(editing) : !targets.includes(form.role.value) || (editing && form.role.value === 'patient');
  }
}
form.role.addEventListener('change', shape);

onSubmit(form, async (data) => {
  const body = { ...Object.fromEntries(data), role: form.role.value, clinic_ids: $$('#assign input:checked').map((i) => Number(i.value)) };
  if (editing?.role === 'patient') delete body.name;
  const saved = await api(editing ? 'PUT' : 'POST', `admin/users${editing ? `/${editing.id}` : ''}`, { body });
  dialog.close();
  await load();
  if (saved.temporary_password) passwordNotice(saved.name, saved.temporary_password);
  else flash(message, `Akun ${saved.name} tersimpan.`, 'success', true);
});

$('#add').addEventListener('click', () => open(null));
$('#roles').addEventListener('click', (e) => { if (e.target.dataset.role !== undefined) { role = e.target.dataset.role; page = 1; load(); } });
$('#pager').addEventListener('click', (e) => { if (e.target.dataset.page) { page += Number(e.target.dataset.page); load(); } });
let typing;
search.q.addEventListener('input', () => { clearTimeout(typing); typing = setTimeout(() => { page = 1; load(); }, 300); });
search.addEventListener('submit', (e) => { e.preventDefault(); page = 1; load(); });

list.addEventListener('click', async (event) => {
  const { do: action, id } = event.target.dataset;
  const user = users.find((u) => u.id === Number(id));
  if (!user) return;
  if (action === 'edit') return open(user);
  const prompt = {
    disable: { title: `Nonaktifkan akun ${user.name}?`, action: 'Nonaktifkan', body: 'Pengguna langsung keluar dari semua perangkat dan tidak dapat masuk lagi sampai akun diaktifkan.' },
    reset: { title: `Atur ulang kata sandi ${user.name}?`, action: 'Buat kata sandi sementara', tone: 'primary', body: 'Periksa identitas pengguna lebih dulu. Kata sandi lama tidak berlaku dan semua sesi berakhir.' },
  }[action];
  if (prompt && !await confirmDialog(prompt)) return;
  try {
    const result = await api('POST', `admin/users/${id}/${action === 'reset' ? 'reset-password' : action}`);
    if (action === 'reset') passwordNotice(user.name, result.temporary_password);
    else { await load(); flash(message, `Akun ${user.name} ${action === 'disable' ? 'dinonaktifkan' : 'diaktifkan'}.`, 'success', true); }
  } catch (error) { flash(message, error.message, 'error', true); }
});
fillClinics({ insertAdjacentHTML() {} }, { archived: false }).then((clinics) => render($('#assign'), clinics.map((c) => html`<label class="choice"><input type="checkbox" value="${c.id}"> ${c.name}</label>`).join(''))).catch(() => {});
load();
