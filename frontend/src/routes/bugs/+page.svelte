<script>
  import { onMount } from "svelte";
  import { goto } from "$app/navigation";
  import { Bug, Plus, Search, ListPlus } from "lucide-svelte";
  import { refreshMe } from "$lib/stores/auth.js";
  import { getBugs } from "$lib/api/bugs.js";
  import { getAllComponents } from "$lib/api/components.js";
  import Pagination from "$lib/components/ui/Pagination.svelte";
  import ComponentSelect from "$lib/components/ComponentSelect.svelte";
  import CreateTaskModal from "$lib/components/psalm/CreateTaskModal.svelte";

  let bugs = $state([]);
  let components = $state([]);
  let loading = $state(true);
  let error = $state("");
  let pagination = $state({
    current_page: 1,
    last_page: 1,
    per_page: 10,
    total: 0,
  });

  let searchTerm = $state("");
  let selectedStatus = $state("all");
  let selectedSeverity = $state("all");
  let selectedComponent = $state("");
  // "manual" (por defecto) | "psalm" | "all"
  let selectedSource = $state("manual");
  let taskBug = $state(null);
  let searchTimer;

  const sourceMap = {
    manual: {
      label: "Solo bugs manuales",
      cls: "bg-indigo-600 text-white border-indigo-600",
    },
    psalm: {
      label: "Solo de Psalm",
      cls: "bg-indigo-600 text-white border-indigo-600",
    },
    all: {
      label: "Ver todos",
      cls: "bg-indigo-600 text-white border-indigo-600",
    },
  };

  const statusMap = {
    open: { label: "Abierto", cls: "status-todo" },
    in_progress: { label: "En progreso", cls: "status-progress" },
    resolved: { label: "Resuelto", cls: "status-done" },
    closed: { label: "Cerrado", cls: "status-blocked" },
  };

  const severityMap = {
    low: { label: "Baja", cls: "bg-emerald-500/10 text-emerald-300" },
    medium: { label: "Media", cls: "bg-amber-500/10 text-amber-300" },
    high: { label: "Alta", cls: "bg-orange-500/10 text-orange-300" },
    critical: { label: "Crítica", cls: "bg-red-500/10 text-red-300" },
  };

  async function load(page = 1, recoverEmptyPage = true) {
    loading = true;
    error = "";
    try {
      const response = await getBugs({
        page,
        per_page: pagination.per_page,
        search: searchTerm.trim() || undefined,
        status: selectedStatus === "all" ? undefined : selectedStatus,
        severity: selectedSeverity === "all" ? undefined : selectedSeverity,
        component_id: selectedComponent || undefined,
        source: selectedSource,
      });
      const rows = response?.data ?? response ?? [];

      if (rows.length === 0 && page > 1 && recoverEmptyPage) {
        const previousPage = response?.last_page
          ? Math.min(page - 1, response.last_page)
          : page - 1;
        return await load(Math.max(1, previousPage), false);
      }

      bugs = rows;
      pagination = {
        current_page: Number(response?.current_page ?? page),
        last_page: Number(response?.last_page ?? 1),
        per_page: Number(response?.per_page ?? pagination.per_page),
        total: Number(response?.total ?? rows.length),
      };
    } catch (e) {
      error = e?.response?.data?.error ?? e?.message ?? "Error cargando bugs";
    } finally {
      loading = false;
    }
  }

  function scheduleSearch() {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(() => load(1), 300);
  }

  async function handleDelete(bug) {
    if (!confirm(`¿Eliminar el bug "${bug.title}"?`)) return;
    try {
      const { deleteBug } = await import("$lib/api/bugs.js");
      await deleteBug(bug.id);
      await load(pagination.current_page);
    } catch (e) {
      alert(e?.response?.data?.error ?? e?.message ?? "Error al eliminar");
    }
  }

  onMount(async () => {
    try {
      const me = await refreshMe();
      if (!me) return goto("/login");
      components = await getAllComponents();
      await load(1);
    } catch (e) {
      error =
        e?.response?.data?.error ?? e?.message ?? "Error cargando componentes";
      loading = false;
    }
  });
</script>

<div class="p-6 space-y-6">
  <div class="flex flex-wrap items-center justify-between gap-4">
    <div>
      <h1
        class="text-2xl font-bold text-text-main-light dark:text-text-main-dark"
      >
        Bugs
      </h1>
      <p class="text-text-sec-light dark:text-text-sec-dark text-sm mt-1">
        Gestioná los problemas detectados durante la ejecución de tests
      </p>
    </div>
    <a
      href="/bugs/new"
      class="flex items-center gap-2 px-4 py-2 bg-red-600 hover:bg-red-700 text-white rounded-lg font-medium transition-colors"
    >
      <Plus size={18} />
      <span>Nuevo Bug</span>
    </a>
  </div>

  <div class="grid gap-3 md:grid-cols-4">
    <div class="relative md:col-span-1">
      <Search
        size={18}
        class="absolute left-3 top-1/2 -translate-y-1/2 text-text-sec-light dark:text-text-sec-dark"
      />
      <input
        type="text"
        bind:value={searchTerm}
        oninput={scheduleSearch}
        placeholder="Buscar bugs..."
        class="search-input"
        style="padding-left: 2.5rem"
      />
    </div>
    <select
      bind:value={selectedStatus}
      onchange={() => load(1)}
      class="form-input"
    >
      <option value="all">Todos los estados</option>
      {#each Object.entries(statusMap) as [value, meta]}
        <option {value}>{meta.label}</option>
      {/each}
    </select>
    <select
      bind:value={selectedSeverity}
      onchange={() => load(1)}
      class="form-input"
    >
      <option value="all">Todas las severidades</option>
      {#each Object.entries(severityMap) as [value, meta]}
        <option {value}>{meta.label}</option>
      {/each}
    </select>
    <ComponentSelect
      inputId="component_filter"
      {components}
      placeholder="Todos los componentes"
      clearLabel="Mostrar todos los componentes"
      bind:value={selectedComponent}
      onchange={() => load(1)}
    />
  </div>

  <div class="flex flex-wrap items-center gap-2">
    <span
      class="text-xs uppercase tracking-wide text-text-sec-light dark:text-text-sec-dark"
    >
      Origen
    </span>
    {#each Object.entries(sourceMap) as [value, meta]}
      <button
        type="button"
        class="rounded-full px-3 py-1 text-sm border transition-colors {selectedSource ===
        value
          ? meta.cls
          : 'bg-slate-100 dark:bg-slate-800 border-border-light dark:border-border-dark text-text-main-light dark:text-text-main-dark'}"
        aria-pressed={selectedSource === value}
        onclick={() => {
          selectedSource = value;
          load(1);
        }}
      >
        {meta.label}
      </button>
    {/each}
    {#if selectedSource === "all" || selectedSource === "psalm"}
      <a
        href="/psalm"
        class="ml-1 text-sm text-indigo-400 hover:text-indigo-300"
      >
        Ver la vista completa →
      </a>
    {/if}
  </div>

  {#if loading}
    <div class="text-sm text-text-sec-light dark:text-text-sec-dark">
      Cargando bugs...
    </div>
  {:else if error}
    <div
      class="rounded-lg border border-red-500/30 bg-red-500/10 px-3 py-2 text-sm text-red-200"
    >
      {error}
    </div>
  {:else}
    <div class="grid gap-3">
      {#each bugs as bug}
        {@const sm = statusMap[bug.status] ?? {
          label: bug.status,
          cls: "status-todo",
        }}
        {@const vm = severityMap[bug.severity] ?? {
          label: bug.severity,
          cls: "bg-slate-500/10 text-slate-300",
        }}
        <div
          class="p-4 bg-surface-light dark:bg-surface-dark border border-border-light dark:border-border-dark rounded-xl space-y-3"
        >
          <div class="flex items-start justify-between gap-4">
            <div class="space-y-1">
              <div class="flex items-center gap-2">
                <Bug size={16} class="text-red-400" />
                <h3
                  class="font-semibold text-text-main-light dark:text-text-main-dark"
                >
                  {bug.title}
                </h3>
              </div>
              <p class="text-sm text-text-sec-light dark:text-text-sec-dark">
                {bug.description}
              </p>
            </div>
            <div class="flex flex-wrap gap-2">
              {#if bug.is_psalm}
                <span class="status-badge bg-indigo-500/10 text-indigo-300"
                  >Psalm</span
                >
                {#if bug.psalm_category}
                  <span class="status-badge bg-slate-500/10 text-slate-300">
                    {bug.psalm_category}
                  </span>
                {/if}
              {/if}
              <span class="status-badge {sm.cls}">{sm.label}</span>
              <span class="status-badge {vm.cls}">{vm.label}</span>
            </div>
          </div>
          {#if bug.is_psalm && bug.psalm_file}
            <p
              class="font-mono text-xs text-text-sec-light dark:text-text-sec-dark"
            >
              {bug.psalm_type} · {bug.psalm_file}{bug.psalm_line_from
                ? `:${bug.psalm_line_from}`
                : ""}
            </p>
          {/if}
          <div
            class="flex flex-wrap items-center justify-between gap-3 text-sm text-text-sec-light dark:text-text-sec-dark"
          >
            <div class="flex flex-wrap items-center gap-3">
              {#if bug.test_case?.title}
                <span>Caso: {bug.test_case.title}</span>
              {/if}
              <span>Componente: {bug.component?.name ?? "Sin asignar"}</span>
              {#if bug.created_at}
                <span
                  >Creado: {new Date(bug.created_at).toLocaleDateString()}</span
                >
              {/if}
            </div>
            <div class="flex items-center gap-2">
              <button
                type="button"
                onclick={() => (taskBug = bug)}
                class="flex items-center gap-1 px-3 py-1.5 rounded-lg bg-indigo-500/10 text-indigo-300 hover:bg-indigo-500/20 transition-colors"
                title="Crear tarea"
              >
                <ListPlus size={14} />
                <span>Tarea</span>
              </button>

              <a
                href={`/bugs/${bug.id}`}
                class="px-3 py-1.5 rounded-lg bg-slate-100 dark:bg-slate-800 text-text-main-light dark:text-text-main-dark hover:bg-slate-200 dark:hover:bg-slate-700 transition-colors"
                >Editar</a
              >
              <button
                type="button"
                onclick={() => handleDelete(bug)}
                class="px-3 py-1.5 rounded-lg bg-red-500/10 text-red-400 hover:bg-red-500/20 transition-colors"
                >Eliminar</button
              >
            </div>
          </div>
        </div>
      {:else}
        <div
          class="flex flex-col items-center justify-center py-12 text-center border-2 border-dashed border-border-light dark:border-border-dark rounded-xl"
        >
          <Bug
            size={24}
            class="text-text-sec-light dark:text-text-sec-dark mb-3"
          />
          <p class="text-text-main-light dark:text-text-main-dark font-medium">
            No hay bugs
          </p>
          <p class="text-sm text-text-sec-light dark:text-text-sec-dark mt-1">
            Reportá un nuevo bug para empezar a seguirlo.
          </p>
        </div>
      {/each}
    </div>
    <Pagination
      currentPage={pagination.current_page}
      lastPage={pagination.last_page}
      perPage={pagination.per_page}
      total={pagination.total}
      onPageChange={(page) => load(page)}
      onPerPageChange={(perPage) => {
        pagination = { ...pagination, per_page: perPage };
        load(1);
      }}
    />
  {/if}
</div>

<CreateTaskModal
  open={!!taskBug}
  bug={taskBug}
  onclose={() => (taskBug = null)}
  on:created={() => {
    taskBug = null;
    load(pagination.current_page);
  }}
/>
