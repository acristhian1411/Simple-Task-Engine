<script>
  /**
   * Vista de los hallazgos de Psalm: tabla con filtros, indicadores y detalle.
   *
   * Los datos salen de la tabla de bugs (source=psalm) y el resumen de
   * /psalm/summary aporta los indicadores y las facetas de los filtros.
   */
  import { onMount } from 'svelte';
  import { goto } from '$app/navigation';
  import { Upload, Search, ShieldAlert, ListPlus, X, Loader2 } from 'lucide-svelte';
  import { refreshMe } from '$lib/stores/auth.js';
  import { getBugs } from '$lib/api/bugs.js';
  import { getPsalmSummary, getPsalmFiles } from '$lib/api/psalm.js';
  import Pagination from '$lib/components/ui/Pagination.svelte';
  import PsalmImportModal from '$lib/components/psalm/PsalmImportModal.svelte';
  import PsalmDetail from '$lib/components/psalm/PsalmDetail.svelte';
  import CreateTaskModal from '$lib/components/psalm/CreateTaskModal.svelte';

  let bugs = $state([]);
  let summary = $state(null);
  let loading = $state(true);
  let error = $state('');
  let pagination = $state({ current_page: 1, last_page: 1, per_page: 25, total: 0 });

  let searchTerm = $state('');
  let selectedSeverities = $state([]);
  let selectedCategories = $state([]);
  let selectedType = $state('');
  let selectedFile = $state('');
  let selectedStatus = $state('');
  let searchTimer;

  let showImport = $state(false);
  let selectedBug = $state(null);
  let taskBug = $state(null);
  let fileSuggestions = $state([]);
  let fileInput = $state('');

  const SEVERITY_LABEL = { error: 'Error', warning: 'Aviso', info: 'Info', unknown: 'Desconocida' };
  const sevLabel = (s) => SEVERITY_LABEL[s] ?? s;

  const SEV_CLASS = {
    error: 'bg-red-500/10 text-red-300',
    warning: 'bg-amber-500/10 text-amber-300',
    info: 'bg-blue-500/10 text-blue-300',
    unknown: 'bg-slate-500/10 text-slate-300',
  };

  const STATUS_LABEL = {
    open: 'Abierto',
    in_progress: 'En progreso',
    resolved: 'Resuelto',
    closed: 'Cerrado',
  };

  const STATUS_CLASS = {
    open: 'status-todo',
    in_progress: 'status-progress',
    resolved: 'status-done',
    closed: 'status-blocked',
  };

  // Los filtros se reflejan en la URL para poder compartir la vista.
  $effect(() => {
    const p = new URLSearchParams();
    if (searchTerm.trim()) p.set('q', searchTerm.trim());
    if (selectedSeverities.length) p.set('severity', selectedSeverities.join(','));
    if (selectedCategories.length) p.set('category', selectedCategories.join(','));
    if (selectedType) p.set('type', selectedType);
    if (selectedFile) p.set('file', selectedFile);
    if (selectedStatus) p.set('status', selectedStatus);
    const qs = p.toString();
    history.replaceState(null, '', qs ? `?${qs}` : location.pathname);
  });

  function loadUrlState() {
    const p = new URLSearchParams(location.search);
    searchTerm = p.get('q') ?? '';
    selectedSeverities = p.get('severity') ? p.get('severity').split(',').filter(Boolean) : [];
    selectedCategories = p.get('category') ? p.get('category').split(',').filter(Boolean) : [];
    selectedType = p.get('type') ?? '';
    selectedFile = p.get('file') ?? '';
    selectedStatus = p.get('status') ?? '';
  }

  function filterParams() {
    const params = { source: 'psalm' };
    if (searchTerm.trim()) params.search = searchTerm.trim();
    if (selectedSeverities.length) params.psalm_severity = selectedSeverities.join(',');
    if (selectedCategories.length) params.psalm_category = selectedCategories.join(',');
    if (selectedType) params.psalm_type = selectedType;
    if (selectedFile) params.psalm_file = selectedFile;
    if (selectedStatus) params.status = selectedStatus;
    return params;
  }

  async function load(page = 1) {
    loading = true;
    error = '';
    try {
      const response = await getBugs({
        ...filterParams(),
        page,
        per_page: pagination.per_page,
      });
      const rows = response?.data ?? response ?? [];
      bugs = rows;
      pagination = {
        current_page: Number(response?.current_page ?? page),
        last_page: Number(response?.last_page ?? 1),
        per_page: Number(response?.per_page ?? pagination.per_page),
        total: Number(response?.total ?? rows.length),
      };
    } catch (e) {
      error = e?.response?.data?.error ?? e?.message ?? 'Error cargando los hallazgos';
    } finally {
      loading = false;
    }
  }

  async function loadSummary() {
    try {
      const params = filterParams();
      delete params.source;
      summary = await getPsalmSummary(params);
    } catch {
      // El resumen es informativo: si falla, la tabla sigue funcionando.
    }
  }

  async function refresh(page = 1) {
    await Promise.all([load(page), loadSummary()]);
  }

  function scheduleSearch() {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(() => refresh(1), 300);
  }

  function toggleSeverity(key) {
    selectedSeverities = selectedSeverities.includes(key)
      ? selectedSeverities.filter((s) => s !== key)
      : [...selectedSeverities, key];
    refresh(1);
  }

  function toggleCategory(key) {
    selectedCategories = selectedCategories.includes(key)
      ? selectedCategories.filter((c) => c !== key)
      : [...selectedCategories, key];
    refresh(1);
  }

  function clearFilters() {
    searchTerm = '';
    selectedSeverities = [];
    selectedCategories = [];
    selectedType = '';
    selectedFile = '';
    selectedStatus = '';
    refresh(1);
  }

  function hasFilters() {
    return (
      searchTerm.trim() ||
      selectedSeverities.length ||
      selectedCategories.length ||
      selectedType ||
      selectedFile ||
      selectedStatus
    );
  }

  // Autocompletado de archivos: respeta los otros filtros.
  let fileTimer;
  function onFileInput() {
    clearTimeout(fileTimer);
    fileTimer = setTimeout(async () => {
      const term = fileInput.trim();
      if (!term) {
        fileSuggestions = [];
        return;
      }
      try {
        const params = filterParams();
        delete params.source;
        delete params.psalm_file;
        const res = await getPsalmFiles({ ...params, term, limit: 30 });
        fileSuggestions = res?.items ?? [];
      } catch {
        fileSuggestions = [];
      }
    }, 200);
  }

  function pickFile(file) {
    selectedFile = file;
    fileInput = file;
    fileSuggestions = [];
    refresh(1);
  }

  function clearFile() {
    selectedFile = '';
    fileInput = '';
    fileSuggestions = [];
    refresh(1);
  }

  onMount(async () => {
    const me = await refreshMe();
    if (!me) return goto('/login');
    loadUrlState();
    await refresh(1);
  });
</script>

<div class="p-6 space-y-6">
  <div class="flex flex-wrap items-center justify-between gap-4">
    <div>
      <h1 class="text-2xl font-bold text-text-main-light dark:text-text-main-dark">
        Análisis estático (Psalm)
      </h1>
      <p class="text-text-sec-light dark:text-text-sec-dark text-sm mt-1">
        Hallazgos del análisis estático de Psalm, importados como bugs
      </p>
    </div>
    <button
      type="button"
      class="flex items-center gap-2 px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white rounded-lg font-medium transition-colors"
      onclick={() => (showImport = true)}
    >
      <Upload size={18} />
      <span>Subir informe</span>
    </button>
  </div>

  {#if summary}
    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
      <div class="rounded-xl bg-surface-light dark:bg-surface-dark border border-border-light dark:border-border-dark p-4">
        <p class="text-xs uppercase tracking-wide text-text-sec-light dark:text-text-sec-dark">
          Total
        </p>
        <p class="text-2xl font-bold text-text-main-light dark:text-text-main-dark mt-1">
          {summary.kpis.total}
        </p>
      </div>
      <div class="rounded-xl bg-surface-light dark:bg-surface-dark border border-border-light dark:border-border-dark p-4">
        <p class="text-xs uppercase tracking-wide text-text-sec-light dark:text-text-sec-dark">
          Errores
        </p>
        <p class="text-2xl font-bold text-red-300 mt-1">{summary.kpis.error}</p>
      </div>
      <div class="rounded-xl bg-surface-light dark:bg-surface-dark border border-border-light dark:border-border-dark p-4">
        <p class="text-xs uppercase tracking-wide text-text-sec-light dark:text-text-sec-dark">
          Avisos
        </p>
        <p class="text-2xl font-bold text-amber-300 mt-1">{summary.kpis.warning}</p>
      </div>
      <div class="rounded-xl bg-surface-light dark:bg-surface-dark border border-border-light dark:border-border-dark p-4">
        <p class="text-xs uppercase tracking-wide text-text-sec-light dark:text-text-sec-dark">
          Info
        </p>
        <p class="text-2xl font-bold text-blue-300 mt-1">{summary.kpis.info}</p>
      </div>
      <div class="rounded-xl bg-surface-light dark:bg-surface-dark border border-border-light dark:border-border-dark p-4">
        <p class="text-xs uppercase tracking-wide text-text-sec-light dark:text-text-sec-dark">
          Resueltos
        </p>
        <p class="text-2xl font-bold text-slate-300 mt-1">{summary.kpis.resolved}</p>
      </div>
    </div>
  {/if}

  <div class="rounded-xl bg-surface-light dark:bg-surface-dark border border-border-light dark:border-border-dark p-4 space-y-4">
    <div class="grid gap-3 md:grid-cols-4">
      <div class="relative md:col-span-2">
        <Search
          size={18}
          class="absolute left-3 top-1/2 -translate-y-1/2 text-text-sec-light dark:text-text-sec-dark"
        />
        <input
          type="text"
          class="search-input"
          style="padding-left: 2.5rem"
          placeholder="Buscar por mensaje, tipo o archivo..."
          bind:value={searchTerm}
          oninput={scheduleSearch}
        />
      </div>

      <select class="form-input" bind:value={selectedStatus} onchange={() => refresh(1)}>
        <option value="">Todos los estados</option>
        {#each Object.entries(STATUS_LABEL) as [value, label]}
          <option {value}>{label}</option>
        {/each}
      </select>

      <select class="form-input" bind:value={selectedType} onchange={() => refresh(1)}>
        <option value="">Todos los tipos</option>
        {#each summary?.facets?.type ?? [] as t}
          <option value={t.key}>{t.key} ({t.count})</option>
        {/each}
      </select>
    </div>

    <div class="grid gap-3 md:grid-cols-2">
      <div class="space-y-2">
        <span class="text-xs uppercase tracking-wide text-text-sec-light dark:text-text-sec-dark">
          Severidad
        </span>
        <div class="flex flex-wrap gap-2">
          {#each summary?.facets?.severity ?? [] as s}
            <button
              type="button"
              class="rounded-full px-3 py-1 text-sm border transition-colors {selectedSeverities.includes(
                s.key,
              )
                ? 'bg-indigo-600 text-white border-indigo-600'
                : 'bg-slate-100 dark:bg-slate-800 border-border-light dark:border-border-dark text-text-main-light dark:text-text-main-dark'}"
              aria-pressed={selectedSeverities.includes(s.key)}
              onclick={() => toggleSeverity(s.key)}
            >
              {sevLabel(s.key)} ({s.count})
            </button>
          {/each}
        </div>
      </div>

      <div class="space-y-2">
        <span class="text-xs uppercase tracking-wide text-text-sec-light dark:text-text-sec-dark">
          Categoría
        </span>
        <div class="flex flex-wrap gap-2">
          {#each summary?.facets?.category ?? [] as c}
            <button
              type="button"
              class="rounded-full px-3 py-1 text-sm border transition-colors {selectedCategories.includes(
                c.key,
              )
                ? 'bg-indigo-600 text-white border-indigo-600'
                : 'bg-slate-100 dark:bg-slate-800 border-border-light dark:border-border-dark text-text-main-light dark:text-text-main-dark'}"
              aria-pressed={selectedCategories.includes(c.key)}
              onclick={() => toggleCategory(c.key)}
            >
              {c.label} ({c.count})
            </button>
          {/each}
        </div>
      </div>
    </div>

    <div class="space-y-2">
      <span class="text-xs uppercase tracking-wide text-text-sec-light dark:text-text-sec-dark">
        Archivo
      </span>
      <div class="relative flex items-center gap-2">
        <input
          type="text"
          class="form-input"
          placeholder="Escribí un archivo para filtrar (terminá en / para una carpeta)"
          bind:value={fileInput}
          oninput={onFileInput}
        />
        {#if selectedFile}
          <button
            type="button"
            class="shrink-0 rounded p-2 text-text-sec-light hover:bg-slate-100 dark:text-text-sec-dark dark:hover:bg-slate-800"
            onclick={clearFile}
            aria-label="Quitar filtro de archivo"
            title="Quitar filtro de archivo"><X size={16} /></button
          >
        {/if}
        {#if fileSuggestions.length}
          <div
            class="absolute z-20 mt-1 max-h-56 w-full overflow-y-auto rounded-lg border border-border-light bg-surface-light p-1 shadow-lg dark:border-border-dark dark:bg-surface-dark"
          >
            {#each fileSuggestions as f}
              <button
                type="button"
                class="flex w-full items-center justify-between gap-3 rounded-md px-3 py-2 text-left text-sm text-text-main-light hover:bg-slate-100 dark:text-text-main-dark dark:hover:bg-slate-800"
                onclick={() => pickFile(f.file)}
              >
                <span class="truncate font-mono text-xs">{f.file}</span>
                <span class="shrink-0 text-xs text-text-sec-light dark:text-text-sec-dark">{f.count}</span>
              </button>
            {/each}
          </div>
        {/if}
      </div>
    </div>

    {#if hasFilters()}
      <button
        type="button"
        class="text-sm text-indigo-400 hover:text-indigo-300"
        onclick={clearFilters}>Limpiar filtros</button
      >
    {/if}
  </div>

  {#if loading}
    <div class="flex items-center gap-2 text-sm text-text-sec-light dark:text-text-sec-dark">
      <Loader2 size={16} class="animate-spin" />
      <span>Cargando hallazgos...</span>
    </div>
  {:else if error}
    <div class="rounded-lg border border-red-500/30 bg-red-500/10 px-3 py-2 text-sm text-red-200">
      {error}
    </div>
  {:else if bugs.length === 0}
    <div
      class="flex flex-col items-center justify-center py-12 text-center border-2 border-dashed border-border-light dark:border-border-dark rounded-xl"
    >
      <ShieldAlert size={24} class="text-text-sec-light dark:text-text-sec-dark mb-3" />
      <p class="font-medium text-text-main-light dark:text-text-main-dark">No hay hallazgos</p>
      <p class="text-sm text-text-sec-light dark:text-text-sec-dark mt-1">
        {hasFilters()
          ? 'Ningún hallazgo coincide con estos filtros.'
          : 'Subí un informe de Psalm para empezar.'}
      </p>
    </div>
  {:else}
    <div
      class="overflow-x-auto rounded-xl bg-surface-light dark:bg-surface-dark border border-border-light dark:border-border-dark"
    >
      <table class="w-full text-sm">
        <thead>
          <tr
            class="border-b border-border-light dark:border-border-dark text-left text-xs uppercase tracking-wide text-text-sec-light dark:text-text-sec-dark"
          >
            <th class="px-4 py-3">Severidad</th>
            <th class="px-4 py-3">Tipo</th>
            <th class="px-4 py-3">Categoría</th>
            <th class="px-4 py-3">Archivo</th>
            <th class="px-4 py-3">Mensaje</th>
            <th class="px-4 py-3">Estado</th>
            <th class="px-4 py-3"></th>
          </tr>
        </thead>
        <tbody>
          {#each bugs as bug}
            <tr
              class="border-b border-border-light dark:border-border-dark last:border-0 hover:bg-slate-50 dark:hover:bg-slate-800/50 cursor-pointer"
              onclick={() => (selectedBug = bug)}
              onkeydown={(e) => {
                if (e.key === 'Enter') selectedBug = bug;
              }}
              tabindex="0"
            >
              <td class="px-4 py-3">
                <span class="status-badge {SEV_CLASS[bug.psalm_severity] ?? SEV_CLASS.unknown}">
                  {sevLabel(bug.psalm_severity)}
                </span>
              </td>
              <td class="px-4 py-3 font-mono text-xs text-text-main-light dark:text-text-main-dark">
                {bug.psalm_type}
              </td>
              <td class="px-4 py-3 text-text-sec-light dark:text-text-sec-dark">
                {bug.psalm_category ?? '—'}
              </td>
              <td class="px-4 py-3 font-mono text-xs text-text-sec-light dark:text-text-sec-dark">
                {bug.psalm_file ?? '—'}{bug.psalm_line_from ? `:${bug.psalm_line_from}` : ''}
              </td>
              <td class="px-4 py-3 max-w-md">
                <span class="line-clamp-2">{bug.title}</span>
              </td>
              <td class="px-4 py-3">
                <span class="status-badge {STATUS_CLASS[bug.status] ?? 'status-todo'}">
                  {STATUS_LABEL[bug.status] ?? bug.status}
                </span>
              </td>
              <td class="px-4 py-3 text-right">
                <button
                  type="button"
                  class="rounded p-1.5 text-text-sec-light hover:bg-slate-100 dark:text-text-sec-dark dark:hover:bg-slate-800"
                  title="Crear tarea"
                  aria-label="Crear tarea"
                  onclick={(e) => {
                    e.stopPropagation();
                    taskBug = bug;
                  }}
                >
                  <ListPlus size={16} />
                </button>
              </td>
            </tr>
          {/each}
        </tbody>
      </table>
    </div>

    <Pagination
      currentPage={pagination.current_page}
      lastPage={pagination.last_page}
      perPage={pagination.per_page}
      total={pagination.total}
      onPageChange={(page) => refresh(page)}
      onPerPageChange={(perPage) => {
        pagination = { ...pagination, per_page: perPage };
        refresh(1);
      }}
    />
  {/if}
</div>

<PsalmImportModal
  open={showImport}
  onclose={() => (showImport = false)}
  on:imported={() => {
    showImport = false;
    refresh(1);
  }}
/>

<PsalmDetail
  open={!!selectedBug}
  bug={selectedBug}
  onclose={() => (selectedBug = null)}
  on:taskcreated={() => refresh(1)}
/>

<CreateTaskModal
  open={!!taskBug}
  bug={taskBug}
  onclose={() => (taskBug = null)}
  on:created={() => {
    taskBug = null;
    refresh(1);
  }}
/>
