import { http } from './http.js';

/**
 * Sube un informe JSON de Psalm.
 * El Content-Type no se fija a mano: el browser pone el boundary del multipart.
 */
export async function importPsalmReport(file) {
  const form = new FormData();
  form.append('file', file);
  const res = await http.post('/psalm/import', form);
  return res.data?.data ?? res.data;
}

/** KPIs y facetas de los hallazgos de Psalm. */
export async function getPsalmSummary(params = {}) {
  const res = await http.get('/psalm/summary', { params });
  return res.data?.data ?? res.data;
}

/** Archivos con su nº de hallazgos, para el autocompletado. */
export async function getPsalmFiles(params = {}) {
  const res = await http.get('/psalm/files', { params });
  return res.data?.data ?? res.data;
}

/** Historial de informes subidos. */
export async function getPsalmImports(params = {}) {
  const res = await http.get('/psalm/imports', { params });
  return res.data;
}
