<script>
  /**
   * Subir un informe JSON de Psalm y sincronizarlo con la tabla de bugs.
   */
  import { createEventDispatcher } from 'svelte';
  import { Upload, FileJson, Loader2 } from 'lucide-svelte';
  import { importPsalmReport } from '$lib/api/psalm.js';

  let { open = false, onclose = () => {} } = $props();

  const dispatch = createEventDispatcher();

  let file = $state(null);
  let busy = $state(false);
  let error = $state('');
  let result = $state(null);
  let dragging = $state(false);
  let wasOpen = $state(false);

  function close() {
    onclose();
  }

  // El modal se prepara de nuevo cada vez que se abre.
  $effect(() => {
    if (!open && wasOpen) {
      wasOpen = false;
      file = null;
      busy = false;
      error = '';
      result = null;
      dragging = false;
    } else if (open && !wasOpen) {
      wasOpen = true;
    }
  });

  function pickFile(f) {
    if (!f) return;
    if (!/\.json$/i.test(f.name) && f.type !== 'application/json') {
      error = 'El archivo tiene que ser un JSON (.json).';
      return;
    }
    error = '';
    result = null;
    file = f;
  }

  function onDrop(event) {
    event.preventDefault();
    dragging = false;
    pickFile(event.dataTransfer?.files?.[0]);
  }

  async function submit() {
    if (!file || busy) return;
    busy = true;
    error = '';
    result = null;
    try {
      result = await importPsalmReport(file);
      dispatch('imported', result);
    } catch (e) {
      error =
        e?.response?.data?.errors?.file?.[0] ??
        e?.response?.data?.error ??
        e?.message ??
        'No se pudo procesar el informe.';
    } finally {
      busy = false;
    }
  }
</script>

{#if open}
  <div
    class="modal-backdrop"
    role="dialog"
    aria-modal="true"
    aria-label="Subir informe de Psalm"
    onclick={(e) => {
      if (e.target === e.currentTarget) close();
    }}
    onkeydown={(e) => {
      if (e.key === 'Escape') close();
    }}
  >
    <div class="bg-surface-light dark:bg-surface-dark max-w-lg w-full rounded-lg shadow-2xl">
      <div class="modal-header">
        <h2 class="text-lg font-semibold text-text-main-light dark:text-text-main-dark">
          Subir informe de Psalm
        </h2>
        <button
          type="button"
          class="rounded p-1 text-text-sec-light hover:bg-slate-100 dark:text-text-sec-dark dark:hover:bg-slate-800"
          onclick={close}
          aria-label="Cerrar">×</button
        >
      </div>

      <div class="p-6 space-y-4">
        {#if !result}
          <div
            class="rounded-xl border-2 border-dashed p-8 text-center transition-colors {dragging
              ? 'border-indigo-500 bg-indigo-50 dark:bg-indigo-950/30'
              : 'border-border-light dark:border-border-dark'}"
            role="button"
            tabindex="0"
            ondragover={(e) => {
              e.preventDefault();
              dragging = true;
            }}
            ondragleave={() => (dragging = false)}
            ondrop={onDrop}
            onclick={() => document.getElementById('psalm_file_input')?.click()}
            onkeydown={(e) => {
              if (e.key === 'Enter' || e.key === ' ') {
                e.preventDefault();
                document.getElementById('psalm_file_input')?.click();
              }
            }}
          >
            {#if file}
              <FileJson size={32} class="mx-auto mb-3 text-indigo-500" />
              <p class="font-medium text-text-main-light dark:text-text-main-dark">{file.name}</p>
              <p class="mt-1 text-sm text-text-sec-light dark:text-text-sec-dark">
                {(file.size / 1024).toFixed(1)} KB
              </p>
            {:else}
              <Upload size={32} class="mx-auto mb-3 text-text-sec-light dark:text-text-sec-dark" />
              <p class="font-medium text-text-main-light dark:text-text-main-dark">
                Arrastrá el informe o hacé click para elegirlo
              </p>
              <p class="mt-1 text-sm text-text-sec-light dark:text-text-sec-dark">
                Archivo JSON generado por <code>psalm --report=report.json</code>
              </p>
            {/if}
          </div>

          <input
            id="psalm_file_input"
            type="file"
            accept=".json,application/json"
            class="hidden"
            onchange={(e) => pickFile(e.currentTarget.files?.[0])}
          />

          {#if error}
            <div
              class="rounded-lg border border-red-500/30 bg-red-500/10 px-3 py-2 text-sm text-red-200"
            >
              {error}
            </div>
          {/if}

          <p class="text-xs text-text-sec-light dark:text-text-sec-dark">
            Los hallazgos que ya se importaron no se duplican: se actualizan. Los que ya no
            aparecen en el informe quedan marcados como resueltos.
          </p>

          <div class="flex justify-end gap-2">
            <button
              type="button"
              class="px-4 py-2 rounded-lg bg-slate-100 dark:bg-slate-800 text-text-main-light dark:text-text-main-dark hover:bg-slate-200 dark:hover:bg-slate-700"
              onclick={close}>Cancelar</button
            >
            <button
              type="button"
              class="flex items-center gap-2 px-4 py-2 bg-indigo-600 hover:bg-indigo-700 disabled:opacity-40 text-white rounded-lg font-medium"
              disabled={!file || busy}
              onclick={submit}
            >
              {#if busy}
                <Loader2 size={16} class="animate-spin" />
                <span>Procesando...</span>
              {:else}
                <Upload size={16} />
                <span>Importar</span>
              {/if}
            </button>
          </div>
        {:else}
          <div class="space-y-4">
            <div
              class="rounded-lg border border-emerald-500/30 bg-emerald-500/10 px-3 py-2 text-sm text-emerald-200"
            >
              Informe procesado correctamente.
            </div>

            <dl class="grid grid-cols-2 gap-3 text-sm">
              <div class="rounded-lg bg-slate-100 dark:bg-slate-800 p-3">
                <dt class="text-text-sec-light dark:text-text-sec-dark">Hallazgos totales</dt>
                <dd class="text-xl font-semibold text-text-main-light dark:text-text-main-dark">
                  {result.total}
                </dd>
              </div>
              <div class="rounded-lg bg-slate-100 dark:bg-slate-800 p-3">
                <dt class="text-text-sec-light dark:text-text-sec-dark">Nuevos</dt>
                <dd class="text-xl font-semibold text-emerald-300">{result.inserted}</dd>
              </div>
              <div class="rounded-lg bg-slate-100 dark:bg-slate-800 p-3">
                <dt class="text-text-sec-light dark:text-text-sec-dark">Actualizados</dt>
                <dd class="text-xl font-semibold text-amber-300">{result.updated}</dd>
              </div>
              <div class="rounded-lg bg-slate-100 dark:bg-slate-800 p-3">
                <dt class="text-text-sec-light dark:text-text-sec-dark">Sin cambios</dt>
                <dd class="text-xl font-semibold text-text-main-light dark:text-text-main-dark">
                  {result.unchanged}
                </dd>
              </div>
              <div class="rounded-lg bg-slate-100 dark:bg-slate-800 p-3">
                <dt class="text-text-sec-light dark:text-text-sec-dark">Resueltos</dt>
                <dd class="text-xl font-semibold text-slate-300">{result.resolved}</dd>
              </div>
              {#if result.skipped > 0}
                <div class="rounded-lg bg-slate-100 dark:bg-slate-800 p-3">
                  <dt class="text-text-sec-light dark:text-text-sec-dark">Ignorados</dt>
                  <dd class="text-xl font-semibold text-slate-400">{result.skipped}</dd>
                </div>
              {/if}
            </dl>

            <div class="flex justify-end">
              <button
                type="button"
                class="px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white rounded-lg font-medium"
                onclick={close}>Listo</button
              >
            </div>
          </div>
        {/if}
      </div>
    </div>
  </div>
{/if}
