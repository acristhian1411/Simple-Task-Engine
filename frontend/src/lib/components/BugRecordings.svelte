<script>
  import { onMount } from "svelte";
  import { Video, Loader2, Play, Unlink, Plus } from "lucide-svelte";
  import SearchSelect from "$lib/components/SearchSelect.svelte";
  import {
    attachRecording,
    detachRecording,
    getAllRecordings,
    getBugRecordings,
  } from "$lib/api/recordings.js";

  let { bugId } = $props();

  let loading = $state(true);
  let error = $state("");
  let recordings = $state([]);
  // Grabaciones sin bug, para poder asociar una que se subió sin elegir bug
  let unassigned = $state([]);
  let selectedId = $state("");
  let attaching = $state(false);

  async function load() {
    loading = true;
    error = "";
    try {
      const [own, all] = await Promise.all([getBugRecordings(bugId), getAllRecordings()]);
      recordings = own;
      unassigned = all.filter((recording) => !recording.recordable_id);
    } catch (e) {
      error = e?.response?.data?.error ?? e?.message ?? "No se pudieron cargar las grabaciones";
    } finally {
      loading = false;
    }
  }

  async function attach() {
    if (!selectedId) return;
    attaching = true;
    error = "";
    try {
      await attachRecording(Number(selectedId), Number(bugId));
      selectedId = "";
      await load();
    } catch (e) {
      error = e?.response?.data?.error ?? e?.message ?? "No se pudo asociar la grabación";
    } finally {
      attaching = false;
    }
  }

  async function detach(recording) {
    if (!confirm(`¿Quitar "${recording.title || `Grabación #${recording.id}`}" de este bug? La grabación no se elimina.`)) return;
    error = "";
    try {
      await detachRecording(recording.id);
      await load();
    } catch (e) {
      error = e?.response?.data?.error ?? e?.message ?? "No se pudo quitar la grabación";
    }
  }

  function formatDuration(value) {
    if (value == null) return "—";
    const seconds = Math.floor(value / 1000);
    return `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, "0")}`;
  }

  function recordingLabel(recording) {
    return recording.title || `Grabación #${recording.id}`;
  }

  onMount(load);
</script>

<div class="bg-surface-light dark:bg-surface-dark border border-border-light dark:border-border-dark rounded-xl p-6 space-y-5">
  <div class="flex items-center gap-2 border-b border-border-light dark:border-border-dark pb-3">
    <Video size={18} class="text-indigo-500" />
    <h2 class="text-lg font-semibold text-text-main-light dark:text-text-main-dark">Grabaciones</h2>
    {#if recordings.length}
      <span class="text-xs text-text-sec-light dark:text-text-sec-dark bg-slate-100 dark:bg-slate-800 px-2 py-0.5 rounded-full">
        {recordings.length}
      </span>
    {/if}
  </div>

  {#if loading}
    <div class="flex items-center gap-2 text-sm text-text-sec-light dark:text-text-sec-dark py-4">
      <Loader2 size={16} class="animate-spin" />
      Cargando grabaciones...
    </div>
  {:else}
    {#if recordings.length}
      <ul class="space-y-3">
        {#each recordings as recording (recording.id)}
          <li class="flex items-center gap-3 p-3 bg-slate-50 dark:bg-slate-900/50 rounded-lg border border-border-light dark:border-border-dark group">
            <a
              href={`/recordings?id=${recording.id}`}
              class="flex flex-1 min-w-0 items-center gap-3"
              title="Ver video, consola y network"
            >
              <span class="w-10 h-10 rounded-lg bg-indigo-500/10 text-indigo-500 flex items-center justify-center shrink-0 group-hover:bg-indigo-500 group-hover:text-white transition-colors">
                <Play size={18} />
              </span>
              <span class="min-w-0">
                <span class="block truncate text-sm font-medium text-text-main-light dark:text-text-main-dark group-hover:text-indigo-500">
                  {recordingLabel(recording)}
                </span>
                <span class="block text-xs text-text-sec-light dark:text-text-sec-dark">
                  {formatDuration(recording.duration_ms)}
                  {#if recording.recorded_by?.name} · {recording.recorded_by.name}{/if}
                  {#if recording.created_at} · {new Date(recording.created_at).toLocaleString()}{/if}
                </span>
              </span>
            </a>
            <button
              type="button"
              class="p-1.5 text-text-sec-light dark:text-text-sec-dark hover:text-red-500 hover:bg-red-500/10 rounded-lg transition-colors opacity-0 group-hover:opacity-100 focus:opacity-100"
              title="Quitar de este bug"
              aria-label={`Quitar ${recordingLabel(recording)} de este bug`}
              onclick={() => detach(recording)}
            >
              <Unlink size={16} />
            </button>
          </li>
        {/each}
      </ul>
    {:else}
      <p class="text-sm text-text-sec-light dark:text-text-sec-dark py-2">
        Todavía no hay grabaciones. Grabá el problema con la extensión de Maius y elegí este bug al guardar.
      </p>
    {/if}

    {#if unassigned.length}
      <div class="flex gap-3 items-end">
        <div class="flex-1 space-y-2">
          <label for="bug-recording-select" class="block text-sm font-medium">Asociar una grabación existente</label>
          <SearchSelect
            inputId="bug-recording-select"
            items={unassigned}
            getLabel={recordingLabel}
            placeholder="Buscar grabación sin bug..."
            clearLabel="Quitar selección"
            emptyText="No hay grabaciones sin bug."
            bind:value={selectedId}
          />
        </div>
        <button
          type="button"
          class="flex items-center gap-2 px-4 py-2 bg-indigo-600 hover:bg-indigo-700 disabled:opacity-40 disabled:cursor-not-allowed text-white rounded-lg font-medium transition-colors text-sm shrink-0"
          disabled={!selectedId || attaching}
          onclick={attach}
        >
          {#if attaching}
            <Loader2 size={16} class="animate-spin" />
          {:else}
            <Plus size={16} />
          {/if}
          Asociar
        </button>
      </div>
    {/if}
  {/if}

  {#if error}
    <p class="text-xs text-red-500">{error}</p>
  {/if}
</div>
