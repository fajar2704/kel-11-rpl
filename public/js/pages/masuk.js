import { $, api, onSubmit } from '../core.js';

const wire = (id, path) => {
  const form = $(id);
  if (form) onSubmit(form, async (data) => { location.assign((await api('POST', path, { body: Object.fromEntries(data) })).redirect); return 'leaving'; });
};
wire('#form-login', 'auth/login');
wire('#form-register', 'auth/register');
wire('#form-password', 'auth/password');
