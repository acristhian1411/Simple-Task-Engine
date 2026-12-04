<script>
  import { onDestroy, onMount, tick, untrack } from "svelte";
  import { goto } from "$app/navigation";
  import { page } from "$app/state";
  import {
    AlertCircle,
    AlertTriangle,
    ArrowLeft,
    ChevronDown,
    ChevronUp,
    Clock,
    Copy,
    Download,
    Link,
    Search,
    Terminal,
    VideoOff,
    WifiOff,
  } from "lucide-svelte";
  import { refreshMe } from "$lib/stores/auth.js";
  import { getAllBugs } from "$lib/api/bugs.js";
  import {
    deleteRecording,
    getAllRecordings,
    getExtensionTokens,
    getRecordingFile,
    getRecordingLogs,
    attachRecording,
    detachRecording,
    issueExtensionToken,
    revokeExtensionToken,
    updateRecording,
  } from "$lib/api/recordings.js";
  import {
    buildRequests,
    estimateStart,
    formatBytes,
    formatOffset,
    networkCategories,
    normalizeConsole,
    offsetResolver,
    prettyBody,
    toCurl,
  } from "$lib/utils/recordingLogs.js";

  let loading = $state(true);
  let error = $state("");
  let recordings = $state([]);
  let bugs = $state([]);
  let tokens = $state([]);
  let selected = $state(null);
  let logs = $state({ console: [], network: [] });
  let activeTab = $state("info");
  let selectedBugId = $state("");
  let videoUrl = $state("");
  // loading | ready | missing (el archivo no está en el servidor) | error
  let videoState = $state("loading");
  let newToken = $state("");
  let tokenBusy = $state(false);
  let listSearch = $state("");

  // Reproductor y sincronización con los registros
  let video = $state(null);
  let currentMs = $state(0);
  let playing = $state(false);
  let videoDurationMs = $state(0);
  let fixingDuration = false;

  // Filtros
  let consoleSearch = $state("");
  let consoleLevel = $state("all");
  let networkSearch = $state("");
  let networkCategory = $state("all");
  let selectedRequestUid = $state(null);
  let requestTab = $state("headers");

  // Edición de título y feedback de copiado
  let editingTitle = $state(false);
  let titleDraft = $state("");
  let copied = $state("");
  let copiedTimer = null;

  let consolePanel = $state(null);
  let networkPanel = $state(null);

  const requestedId = $derived(page.url.searchParams.get("id"));

  const durationMs = $derived(selected?.duration_ms || videoDurationMs || 0);
  const resolveOffset = $derived(
    offsetResolver(estimateStart(selected, logs.console, logs.network), durationMs || null),
  );
  const consoleEntries = $derived(normalizeConsole(logs.console ?? [], resolveOffset));
  const requests = $derived(buildRequests(logs.network ?? [], resolveOffset));

  const consoleCounts = $derived({
    error: consoleEntries.filter((entry) => entry.level === "error").length,
    warn: consoleEntries.filter((entry) => entry.level === "warn").length,
  });
  const failedRequests = $derived(requests.filter((request) => request.failed).length);

  const filteredConsole = $derived.by(() => {
    const query = consoleSearch.trim().toLowerCase();
    return consoleEntries.filter((entry) => {
      if (consoleLevel === "error" && entry.level !== "error") return false;
      if (consoleLevel === "warn" && entry.level !== "warn") return false;
      if (consoleLevel === "info" && !["info", "log", "debug"].includes(entry.level)) return false;
      return !query || entry.text.toLowerCase().includes(query) || entry.source.toLowerCase().includes(query);
    });
  });

  const filteredRequests = $derived.by(() => {
    const query = networkSearch.trim().toLowerCase();
    return requests.filter((request) => {
      if (networkCategory === "errors" && !request.failed) return false;
      if (!["all", "errors"].includes(networkCategory) && request.category !== networkCategory) return false;
      return !query || request.url.toLowerCase().includes(query) || String(request.status ?? "").includes(query);
    });
  });

  const selectedRequest = $derived(requests.find((request) => request.uid === selectedRequestUid) ?? null);

  // Último registro que ya ocurrió en el video (el "actual").
  const currentConsoleId = $derived(lastBefore(filteredConsole, currentMs)?.id ?? null);
  const currentRequestUid = $derived(lastBefore(filteredRequests, currentMs)?.uid ?? null);

  // Marcadores de errores sobre la línea de tiempo (como en Jam): las requests fallidas
  // muestran su código de estado con el color de su tipo y los errores de consola un "!".
  // Si dos quedan muy cerca, se reparten en filas para que no se tapen.
  const markers = $derived.by(() => {
    if (!durationMs) return [];
    const items = [
      ...consoleEntries
        .filter((entry) => entry.level === "error" && entry.at != null)
        .map((entry) => ({ key: `c${entry.id}`, at: entry.at, kind: "console", text: "!", tone: "console", label: `Error de consola: ${entry.text.slice(0, 120)}`, target: entry })),
      ...requests
        .filter((request) => request.failed && request.at != null)
        .map((request) => ({ key: `n${request.uid}`, at: request.at, kind: "network", text: request.status ? String(request.status) : "ERR", tone: request.tone, label: `${request.method} ${request.status ?? request.error ?? ""} · ${request.name}`, target: request })),
    ].sort((a, b) => a.at - b.at);
    const laneEnds = [];
    for (const item of items) {
      item.pct = Math.min(100, (item.at / durationMs) * 100);
      let lane = laneEnds.findIndex((end) => item.pct - end >= 5);
      if (lane === -1) lane = laneEnds.length < 3 ? laneEnds.length : laneEnds.indexOf(Math.min(...laneEnds));
      laneEnds[lane] = item.pct;
      item.lane = lane;
    }
    return items;
  });
  const markerLanes = $derived(markers.length ? Math.max(...markers.map((marker) => marker.lane)) + 1 : 0);

  const filteredRecordings = $derived.by(() => {
    const query = listSearch.trim().toLowerCase();
    if (!query) return recordings;
    return recordings.filter((recording) =>
      [recording.title, recording.recordable?.title, recording.recorded_by?.name, `#${recording.id}`]
        .some((value) => value && String(value).toLowerCase().includes(query)),
    );
  });

  function lastBefore(items, ms) {
    let found = null;
    for (const item of items) {
      if (item.at != null && item.at <= ms) found = item;
    }
    return found;
  }

  function unwrap(payload) {
    return payload?.data?.data ?? payload?.data ?? payload;
  }

  function errorMessage(e, fallback) {
    return e?.response?.data?.error ?? e?.message ?? fallback;
  }

  async function load() {
    loading = true;
    error = "";
    try {
      if (!(await refreshMe())) return goto("/login");
      const [allRecordings, allBugs, tokenResponse] = await Promise.all([
        getAllRecordings(),
        getAllBugs(),
        getExtensionTokens(),
      ]);
      recordings = allRecordings;
      bugs = allBugs;
      tokens = unwrap(tokenResponse)?.data ?? unwrap(tokenResponse) ?? [];
    } catch (e) {
      error = errorMessage(e, "Error cargando grabaciones");
    } finally {
      loading = false;
    }
  }

  // La grabación abierta vive en la URL (?id=) para poder compartir el enlace
  // y para que el botón "atrás" del navegador funcione.
  $effect(() => {
    if (loading) return;
    const id = requestedId;
    const list = recordings;
    untrack(() => {
      if (!id) {
        if (selected) closeRecording();
        return;
      }
      if (String(selected?.id) === id) return;
      const recording = list.find((item) => String(item.id) === id);
      if (recording) openRecording(recording);
      else {
        closeRecording();
        error = `No se encontró la grabación #${id}.`;
      }
    });
  });

  function showRecording(recording) {
    goto(`/recordings?id=${recording.id}`);
  }

  function backToList() {
    goto("/recordings");
  }

  function resetPlayer() {
    if (videoUrl) URL.revokeObjectURL(videoUrl);
    videoUrl = "";
    currentMs = 0;
    playing = false;
    videoDurationMs = 0;
  }

  async function openRecording(recording) {
    selected = recording;
    activeTab = "info";
    error = "";
    editingTitle = false;
    selectedRequestUid = null;
    consoleSearch = "";
    consoleLevel = "all";
    networkSearch = "";
    networkCategory = "all";
    selectedBugId = recording.recordable_type?.toLowerCase().includes("bugs")
      ? String(recording.recordable_id)
      : "";
    logs = { console: [], network: [] };
    resetPlayer();
    videoState = "loading";
    // Video y registros se cargan por separado: si falta el video,
    // igual se pueden revisar la consola y el network (y al revés).
    const [file, logData] = await Promise.allSettled([
      getRecordingFile(recording.id),
      getRecordingLogs(recording.id),
    ]);
    if (selected?.id !== recording.id) return;
    if (file.status === "fulfilled") {
      videoUrl = URL.createObjectURL(file.value);
      videoState = "ready";
    } else {
      videoState = file.reason?.response?.status === 404 ? "missing" : "error";
    }
    if (logData.status === "fulfilled") {
      logs = logData.value;
    } else {
      error = errorMessage(logData.reason, "No se pudieron cargar la consola y el network de esta grabación");
    }
  }

  function closeRecording() {
    selected = null;
    resetPlayer();
  }

  // Los WebM de MediaRecorder no traen duración: el navegador no deja adelantar
  // hasta conocerla. Se fuerza el cálculo saltando al final y volviendo al inicio.
  function onLoadedMetadata() {
    if (!video) return;
    if (Number.isFinite(video.duration)) {
      videoDurationMs = video.duration * 1000;
      return;
    }
    fixingDuration = true;
    video.currentTime = Number.MAX_SAFE_INTEGER;
  }

  function onDurationChange() {
    if (!video || !Number.isFinite(video.duration)) return;
    videoDurationMs = video.duration * 1000;
    if (fixingDuration) {
      fixingDuration = false;
      video.currentTime = 0;
    }
  }

  function onTimeUpdate() {
    if (!video || fixingDuration) return;
    currentMs = video.currentTime * 1000;
  }

  function seekTo(ms) {
    if (ms == null || !video) return;
    video.currentTime = Math.max(0, ms / 1000);
    currentMs = Math.max(0, ms);
  }

  function seekFromTimeline(event) {
    if (!durationMs) return;
    const rect = event.currentTarget.getBoundingClientRect();
    seekTo(((event.clientX - rect.left) / rect.width) * durationMs);
  }

  function goToMarker(marker) {
    seekTo(marker.at);
    if (marker.kind === "console") {
      activeTab = "console";
      consoleLevel = "error";
    } else {
      activeTab = "network";
      selectedRequestUid = marker.target.uid;
    }
  }

  // Mientras se reproduce, la lista sigue al video (como en Jam).
  $effect(() => {
    if (!playing) return;
    const panel = activeTab === "console" ? consolePanel : activeTab === "network" && !selectedRequest ? networkPanel : null;
    const id = activeTab === "console" ? currentConsoleId : currentRequestUid;
    if (!panel || id == null) return;
    panel.querySelector(`[data-row="${id}"]`)?.scrollIntoView({ block: "nearest" });
  });

  function rowState(at, isCurrent) {
    if (isCurrent && currentMs > 0) return "ring-1 ring-indigo-500/50 bg-indigo-500/10";
    // Lo que todavía no pasó en el video se atenúa (solo una vez que se empezó a reproducir).
    if (currentMs > 0 && at != null && at > currentMs + 250) return "opacity-50";
    return "";
  }

  function levelClass(level) {
    if (level === "error") return "text-rose-400";
    if (level === "warn") return "text-amber-300";
    return "text-sky-400";
  }

  // Colores por tipo de código de estado (como Jam/DevTools):
  // 2xx verde, 3xx celeste, 4xx ámbar (404, 422…), 5xx y errores de red rojo.
  const toneStyles = {
    ok: { text: "text-green-300", badge: "bg-green-900/30 text-green-300", row: "", marker: "bg-green-500 text-slate-950" },
    redirect: { text: "text-sky-300", badge: "bg-sky-900/30 text-sky-300", row: "", marker: "bg-sky-500 text-slate-950" },
    client: { text: "text-amber-300", badge: "bg-amber-900/30 text-amber-300", row: "bg-amber-950/20", marker: "bg-amber-400 text-slate-950" },
    server: { text: "text-red-300", badge: "bg-red-900/30 text-red-300", row: "bg-red-950/30", marker: "bg-red-500 text-white" },
    network: { text: "text-red-300", badge: "bg-red-900/30 text-red-300", row: "bg-red-950/30", marker: "bg-red-500 text-white" },
    pending: { text: "text-slate-400", badge: "bg-slate-800 text-slate-400", row: "", marker: "bg-slate-500 text-white" },
    console: { marker: "bg-red-500 text-white" },
  };

  function statusClass(request) {
    return toneStyles[request.tone]?.text ?? "text-slate-300";
  }

  // Estilos de la app (status-badge, chips índigo, botones secundarios) en versión oscura,
  // porque viven dentro del panel oscuro del inspector.
  function statusBadge(request) {
    return toneStyles[request.tone]?.badge ?? "bg-slate-800 text-slate-300";
  }

  function chipClass(active) {
    return `rounded-lg px-3 py-1.5 text-xs font-medium transition-colors ${active ? "bg-indigo-600 text-white" : "bg-white/5 text-slate-300 hover:bg-white/10"}`;
  }

  const actionButton = "inline-flex items-center gap-1.5 rounded-lg bg-white/5 px-3 py-1.5 text-xs font-medium text-slate-200 transition-colors hover:bg-white/10";
  const darkSearch = "w-full rounded-lg border border-gray-600 bg-gray-800 py-1.5 pl-8 pr-3 text-xs text-white placeholder-gray-400 shadow-sm focus:border-transparent focus:outline-none focus:ring-2 focus:ring-indigo-500";

  function formatDuration(value) {
    if (value == null) return "—";
    const seconds = Math.floor(value / 1000);
    return `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, "0")}`;
  }

  function formatDate(value) {
    return value ? new Date(value).toLocaleString() : "—";
  }

  async function copy(text, label) {
    try {
      await navigator.clipboard.writeText(text);
      copied = label;
      clearTimeout(copiedTimer);
      copiedTimer = setTimeout(() => (copied = ""), 1800);
    } catch {
      error = "No se pudo copiar al portapapeles.";
    }
  }

  function shareLink() {
    return `${location.origin}/recordings?id=${selected.id}`;
  }

  function openRequest(request) {
    selectedRequestUid = request.uid;
    requestTab = "headers";
  }

  function stepRequest(direction) {
    const index = filteredRequests.findIndex((request) => request.uid === selectedRequestUid);
    const next = filteredRequests[index + direction];
    if (next) openRequest(next);
  }

  async function startEditTitle() {
    titleDraft = selected.title || "";
    editingTitle = true;
    await tick();
    document.querySelector("#recording-title-input")?.select();
  }

  async function saveTitle() {
    if (!editingTitle) return;
    editingTitle = false;
    const title = titleDraft.trim();
    if (title === (selected.title || "")) return;
    try {
      await updateRecording(selected.id, { title: title || null });
      selected = { ...selected, title: title || null };
      recordings = recordings.map((item) => item.id === selected.id ? { ...item, title: selected.title } : item);
    } catch (e) {
      error = errorMessage(e, "No se pudo renombrar la grabación");
    }
  }

  function onTitleKeydown(event) {
    if (event.key === "Enter") saveTitle();
    if (event.key === "Escape") editingTitle = false;
  }

  async function saveAssociation() {
    if (!selected) return;
    try {
      const result = selectedBugId
        ? await attachRecording(selected.id, Number(selectedBugId))
        : await detachRecording(selected.id);
      selected = {
        ...selected,
        ...unwrap(result),
        recordable: bugs.find((bug) => String(bug.id) === selectedBugId) ?? null,
      };
      recordings = recordings.map((item) => item.id === selected.id ? selected : item);
      copied = "association";
      clearTimeout(copiedTimer);
      copiedTimer = setTimeout(() => (copied = ""), 1800);
    } catch (e) {
      error = errorMessage(e, "No se pudo actualizar la asociación");
    }
  }

  async function removeRecording(recording) {
    if (!confirm(`¿Eliminar la grabación "${recording.title || `#${recording.id}`}" y sus archivos?`)) return;
    try {
      await deleteRecording(recording.id);
      recordings = recordings.filter((item) => item.id !== recording.id);
      if (selected?.id === recording.id) backToList();
    } catch (e) {
      error = errorMessage(e, "No se pudo eliminar");
    }
  }

  async function createExtensionToken() {
    tokenBusy = true;
    error = "";
    try {
      const result = await issueExtensionToken("Browser extension");
      newToken = unwrap(result)?.token ?? "";
      await loadTokens();
    } catch (e) {
      error = errorMessage(e, "No se pudo crear el token");
    } finally {
      tokenBusy = false;
    }
  }

  async function loadTokens() {
    const response = await getExtensionTokens();
    tokens = unwrap(response)?.data ?? unwrap(response) ?? [];
  }

  async function revokeToken(token) {
    if (!confirm(`¿Revocar el acceso "${token.label || `#${token.id}`}"?`)) return;
    try {
      await revokeExtensionToken(token.id);
      tokens = tokens.map((item) => item.id === token.id ? { ...item, revoked_at: new Date().toISOString() } : item);
    } catch (e) {
      error = errorMessage(e, "No se pudo revocar el token");
    }
  }

  onMount(load);
  onDestroy(() => {
    if (videoUrl) URL.revokeObjectURL(videoUrl);
    clearTimeout(copiedTimer);
  });
</script>

<svelte:head>
  <title>{selected ? `${selected.title || `Grabación #${selected.id}`} | ` : ""}Grabaciones | Maius Kanban</title>
</svelte:head>

<div class="mx-auto max-w-[1600px] space-y-6 p-6">
  {#if error}
    <div role="alert" class="flex items-start justify-between gap-3 rounded-lg border border-red-500/30 bg-red-500/10 px-3 py-2 text-sm text-red-700 dark:text-red-300">
      <span>{error}</span>
      <button class="text-xs underline" onclick={() => (error = "")}>Cerrar</button>
    </div>
  {/if}

  {#if loading}
    <p class="text-sm text-slate-500">Cargando...</p>
  {:else if selected}
    <header class="flex flex-wrap items-center justify-between gap-3">
      <div class="flex min-w-0 items-center gap-3">
        <button class="rounded-lg border border-border-light px-3 py-2 text-sm hover:bg-slate-100 dark:border-border-dark dark:hover:bg-slate-800" onclick={backToList}>← Todas</button>
        <div class="min-w-0">
          {#if editingTitle}
            <label for="recording-title-input" class="sr-only">Título de la grabación</label>
            <input
              id="recording-title-input"
              class="form-input min-w-[260px] text-xl font-bold"
              maxlength="150"
              bind:value={titleDraft}
              onblur={saveTitle}
              onkeydown={onTitleKeydown}
            />
          {:else}
            <button class="block max-w-full truncate text-left text-xl font-bold hover:underline" title="Renombrar" onclick={startEditTitle}>
              {selected.title || `Grabación #${selected.id}`}
            </button>
          {/if}
          <p class="text-xs text-slate-500">
            {formatDate(selected.created_at)}
            {#if selected.recorded_by?.name} · {selected.recorded_by.name}{/if}
            {#if selected.recordable?.title} · Bug #{selected.recordable_id} {selected.recordable.title}{/if}
          </p>
        </div>
      </div>
      <div class="flex flex-wrap items-center gap-2">
        <button class="btn-secondary text-sm" onclick={() => copy(shareLink(), "link")}>
          <Link size={16} />
          {copied === "link" ? "¡Enlace copiado!" : "Copiar enlace"}
        </button>
        {#if videoUrl}
          <a class="btn-secondary text-sm" href={videoUrl} download={`grabacion-${selected.id}.${selected.mime_type?.includes("mp4") ? "mp4" : "webm"}`}><Download size={16} /> Descargar video</a>
        {/if}
        <button class="rounded-lg border border-red-500/30 px-3 py-2 text-sm text-red-600 hover:bg-red-500/10" onclick={() => removeRecording(selected)}>Eliminar grabación</button>
      </div>
    </header>

    <div class="grid min-h-[70vh] overflow-hidden rounded-xl border border-slate-800 bg-slate-950 text-slate-100 xl:grid-cols-[minmax(0,1.35fr)_minmax(380px,0.9fr)]">
      <section class="flex min-h-[50vh] flex-col border-b border-slate-800 xl:border-b-0 xl:border-r">
        <div class="flex flex-1 items-center justify-center bg-black p-3">
          {#if videoUrl}
            <!-- svelte-ignore a11y_media_has_caption -->
            <video
              bind:this={video}
              class="max-h-[78vh] w-full bg-black object-contain"
              src={videoUrl}
              controls
              playsinline
              onloadedmetadata={onLoadedMetadata}
              ondurationchange={onDurationChange}
              ontimeupdate={onTimeUpdate}
              onplay={() => (playing = true)}
              onpause={() => (playing = false)}
              onended={() => (playing = false)}
            ></video>
          {:else}
            <div class="max-w-sm text-center text-sm text-slate-400">
              {#if videoState === "missing"}
                <VideoOff size={28} class="mx-auto mb-2 text-slate-500" />
                <p class="font-medium text-slate-300">El video no está disponible</p>
                <p class="mt-1">No se encontró el archivo en el servidor. La consola y el network se pueden revisar igual.</p>
              {:else if videoState === "error"}
                <VideoOff size={28} class="mx-auto mb-2 text-slate-500" />
                <p class="font-medium text-slate-300">No se pudo cargar el video</p>
                <button class="mt-2 text-indigo-400 hover:underline" onclick={() => openRecording(selected)}>Reintentar</button>
              {:else}
                <p>Cargando video…</p>
              {/if}
            </div>
          {/if}
        </div>

        {#if durationMs}
          <div class="border-t border-slate-800 px-4 pt-3">
            <div class="mb-2 flex items-center justify-between gap-3 text-xs tabular-nums text-slate-400">
              <span>{formatOffset(currentMs)}</span>
              {#if !markers.length}
                <span>Sin errores en la línea de tiempo</span>
              {/if}
              <span>{formatOffset(durationMs)}</span>
            </div>
            {#if markerLanes}
              <div class="relative" style:height={`${markerLanes * 20}px`}>
                {#each markers as marker (marker.key)}
                  <button
                    class="absolute h-4 -translate-x-1/2 leading-4 shadow-sm ring-1 ring-slate-950 transition-transform hover:z-10 hover:scale-110 {marker.kind === 'console' ? 'w-4 rounded-full' : 'rounded px-1'} text-[10px] font-bold tabular-nums {toneStyles[marker.tone].marker}"
                    style:left={`${marker.pct}%`}
                    style:top={`${marker.lane * 20}px`}
                    title={`${formatOffset(marker.at)} · ${marker.label}`}
                    aria-label={`${formatOffset(marker.at)} · ${marker.label}`}
                    onclick={() => goToMarker(marker)}
                  >{marker.text}</button>
                {/each}
              </div>
            {/if}
            <div class="relative h-4">
              <button
                class="absolute inset-x-0 top-[5px] h-1.5 overflow-hidden rounded-full bg-gray-700"
                aria-label="Ir a un momento del video"
                onclick={seekFromTimeline}
              >
                <span class="absolute inset-y-0 left-0 rounded-full bg-indigo-500" style:width={`${Math.min(100, (currentMs / durationMs) * 100)}%`}></span>
              </button>
              {#each markers as marker (marker.key)}
                <!-- marca fina sobre la barra, alineada con la pastilla de arriba -->
                <span class="pointer-events-none absolute top-[3px] h-2.5 w-0.5 -translate-x-1/2 rounded-full {toneStyles[marker.tone].marker}" style:left={`${marker.pct}%`}></span>
              {/each}
            </div>
          </div>
        {/if}

        <div class="flex flex-wrap items-center justify-between gap-2 border-t border-slate-800 px-4 py-3 text-xs text-slate-400">
          <span>{selected.mime_type || "Video"} · {formatDuration(durationMs || selected.duration_ms)}</span>
          <span>{selected.file_size_bytes ? formatBytes(selected.file_size_bytes) : ""}</span>
        </div>
      </section>

      <aside class="flex max-h-[85vh] min-h-[50vh] flex-col bg-[#111315]">
        <div class="flex border-b border-slate-800" role="tablist" aria-label="Datos de la grabación">
          {#each [
            { id: "info", label: "Info" },
            { id: "console", label: "Console" },
            { id: "network", label: "Network" },
          ] as tab}
            <button
              role="tab"
              aria-selected={activeTab === tab.id}
              class="border-b-2 px-4 py-3 text-sm {activeTab === tab.id ? 'border-emerald-400 text-white' : 'border-transparent text-slate-400 hover:text-slate-200'}"
              onclick={() => (activeTab = tab.id)}
            >
              {tab.label}
              {#if tab.id === "console"}
                <span class="ml-1 text-xs text-slate-500">{consoleEntries.length}</span>
                {#if consoleCounts.error}<span class="status-badge ml-1 bg-red-900/30 text-red-300">{consoleCounts.error}</span>{/if}
              {/if}
              {#if tab.id === "network"}
                <span class="ml-1 text-xs text-slate-500">{requests.length}</span>
                {#if failedRequests}<span class="status-badge ml-1 bg-red-900/30 text-red-300">{failedRequests}</span>{/if}
              {/if}
            </button>
          {/each}
        </div>

        {#if activeTab === "info"}
          <div class="space-y-5 overflow-auto p-5 text-sm" role="tabpanel">
            <div>
              <p class="mb-2 text-xs font-semibold uppercase tracking-wide text-slate-500">Asociación</p>
              <label for="recording-bug" class="sr-only">Bug asociado</label>
              <div class="flex gap-2">
                <select id="recording-bug" bind:value={selectedBugId} class="min-w-0 flex-1 rounded-lg border border-slate-700 bg-slate-900 px-3 py-2 text-sm text-white">
                  <option value="">Sin asociación</option>
                  {#each bugs as bug (bug.id)}
                    <option value={String(bug.id)}>#{bug.id} · {bug.title}</option>
                  {/each}
                </select>
                <button class="rounded-lg bg-indigo-600 px-3 py-2 text-sm font-medium text-white hover:bg-indigo-500" onclick={saveAssociation}>
                  {copied === "association" ? "Guardado" : "Guardar"}
                </button>
              </div>
              {#if selected.recordable_id && selected.recordable_type?.toLowerCase().includes("bugs")}
                <a class="mt-2 inline-block text-xs text-indigo-400 hover:underline" href={`/bugs/${selected.recordable_id}`}>Ver bug #{selected.recordable_id}</a>
              {/if}
            </div>

            <div>
              <p class="mb-2 text-xs font-semibold uppercase tracking-wide text-slate-500">Resumen</p>
              <div class="grid grid-cols-3 gap-2">
                {#each [
                  { label: "Errores de consola", value: consoleCounts.error, icon: AlertCircle, color: "text-red-400", go: () => { activeTab = "console"; consoleLevel = "error"; } },
                  { label: "Warnings", value: consoleCounts.warn, icon: AlertTriangle, color: "text-amber-400", go: () => { activeTab = "console"; consoleLevel = "warn"; } },
                  { label: "Requests fallidas", value: failedRequests, icon: WifiOff, color: "text-red-400", go: () => { activeTab = "network"; networkCategory = "errors"; selectedRequestUid = null; } },
                ] as card (card.label)}
                  <button class="rounded-xl border border-slate-800 bg-white/[0.03] p-3 text-left transition-all hover:ring-1 hover:ring-indigo-500/40" onclick={card.go}>
                    <card.icon size={16} class={card.value ? card.color : "text-slate-500"} />
                    <span class="mt-2 block text-lg font-bold {card.value ? card.color : 'text-slate-300'}">{card.value}</span>
                    <span class="text-xs text-slate-400">{card.label}</span>
                  </button>
                {/each}
              </div>
            </div>

            <dl class="divide-y divide-slate-800 rounded-lg border border-slate-800">
              <div class="flex justify-between gap-4 px-3 py-3"><dt class="text-slate-400">Estado</dt><dd>{selected.status || "—"}</dd></div>
              <div class="flex justify-between gap-4 px-3 py-3"><dt class="text-slate-400">Duración</dt><dd>{formatDuration(durationMs || selected.duration_ms)}</dd></div>
              <div class="flex justify-between gap-4 px-3 py-3"><dt class="text-slate-400">Registrado por</dt><dd>{selected.recorded_by?.name || "—"}</dd></div>
              <div class="flex justify-between gap-4 px-3 py-3"><dt class="text-slate-400">Creado</dt><dd>{formatDate(selected.created_at)}</dd></div>
            </dl>
          </div>
        {:else if activeTab === "console"}
          <div class="flex flex-wrap items-center gap-2 border-b border-slate-800 p-3">
            <div class="relative min-w-[160px] flex-1">
              <Search size={14} class="pointer-events-none absolute left-2.5 top-1/2 -translate-y-1/2 text-gray-400" />
              <label for="console-search" class="sr-only">Buscar en consola</label>
              <input id="console-search" type="search" placeholder="Filtrar mensajes…" bind:value={consoleSearch} class={darkSearch} />
            </div>
            {#each [
              { id: "all", label: "Todos" },
              { id: "error", label: `Errores ${consoleCounts.error}` },
              { id: "warn", label: `Warnings ${consoleCounts.warn}` },
              { id: "info", label: "Info" },
            ] as level}
              <button
                class={chipClass(consoleLevel === level.id)}
                aria-pressed={consoleLevel === level.id}
                onclick={() => (consoleLevel = level.id)}
              >{level.label}</button>
            {/each}
          </div>
          <div class="flex-1 space-y-1 overflow-auto p-2" role="tabpanel" bind:this={consolePanel}>
            {#if filteredConsole.length}
              {#each filteredConsole as entry (entry.id)}
                <article
                  data-row={entry.id}
                  class="grid grid-cols-[52px_48px_minmax(0,1fr)] gap-2 rounded px-2 py-2 font-mono text-xs hover:bg-white/5 {entry.level === 'error' ? 'bg-red-950/30' : ''} {rowState(entry.at, entry.id === currentConsoleId)}"
                >
                  <button class="text-left text-slate-500 hover:text-indigo-400 hover:underline" title="Ir a este momento del video" onclick={() => seekTo(entry.at)}>{formatOffset(entry.at)}</button>
                  <span class="uppercase {levelClass(entry.level)}">{entry.level}</span>
                  <div class="min-w-0">
                    <pre class="whitespace-pre-wrap break-words">{entry.text}</pre>
                    {#if entry.source}<p class="mt-1 truncate text-slate-500" title={entry.source}>{entry.source}</p>{/if}
                  </div>
                </article>
              {/each}
            {:else}
              <p class="p-6 text-center text-sm text-slate-500">
                {consoleEntries.length ? "Ningún mensaje coincide con el filtro." : "No se capturaron mensajes de consola."}
              </p>
            {/if}
          </div>
        {:else if selectedRequest}
          <div class="flex items-center gap-1 border-b border-slate-800 p-2 text-xs">
            <button class="inline-flex items-center gap-1 rounded-lg px-2 py-1.5 text-slate-300 transition-colors hover:bg-white/5 hover:text-indigo-400" onclick={() => (selectedRequestUid = null)}><ArrowLeft size={14} /> Lista</button>
            <button class="rounded-lg p-1.5 text-slate-300 transition-colors hover:bg-white/5 disabled:opacity-40" title="Anterior" aria-label="Request anterior" disabled={filteredRequests[0]?.uid === selectedRequest.uid} onclick={() => stepRequest(-1)}><ChevronUp size={14} /></button>
            <button class="rounded-lg p-1.5 text-slate-300 transition-colors hover:bg-white/5 disabled:opacity-40" title="Siguiente" aria-label="Request siguiente" disabled={filteredRequests.at(-1)?.uid === selectedRequest.uid} onclick={() => stepRequest(1)}><ChevronDown size={14} /></button>
            <span class="status-badge ml-1 bg-slate-800 text-slate-300">{selectedRequest.method}</span>
            <span class="status-badge {statusBadge(selectedRequest)}">{selectedRequest.status ?? "ERR"}</span>
            <span class="min-w-0 flex-1 truncate text-slate-200" title={selectedRequest.url}>{selectedRequest.name}</span>
          </div>
          <div class="flex flex-wrap gap-2 border-b border-slate-800 p-3">
            <button class={actionButton} onclick={() => seekTo(selectedRequest.at)}><Clock size={14} /> Ir al momento {formatOffset(selectedRequest.at)}</button>
            <button class={actionButton} onclick={() => copy(toCurl(selectedRequest), "curl")}><Terminal size={14} /> {copied === "curl" ? "¡Copiado!" : "Copiar como cURL"}</button>
            <button class={actionButton} onclick={() => copy(selectedRequest.url, "url")}><Link size={14} /> {copied === "url" ? "¡Copiado!" : "Copiar URL"}</button>
            {#if selectedRequest.responseBody}
              <button class={actionButton} onclick={() => copy(prettyBody(selectedRequest.responseBody), "response")}><Copy size={14} /> {copied === "response" ? "¡Copiado!" : "Copiar respuesta"}</button>
            {/if}
          </div>
          <div class="flex gap-1 border-b border-slate-800 px-3 py-2" role="tablist" aria-label="Detalle de la request">
            {#each [
              { id: "headers", label: "Headers" },
              { id: "payload", label: "Payload" },
              { id: "response", label: "Response" },
            ] as tab}
              <button
                role="tab"
                aria-selected={requestTab === tab.id}
                class={chipClass(requestTab === tab.id)}
                onclick={() => (requestTab = tab.id)}
              >{tab.label}</button>
            {/each}
          </div>
          <div class="flex-1 overflow-auto p-3 font-mono text-[11px] leading-relaxed text-slate-300" role="tabpanel">
            {#if requestTab === "headers"}
              <p class="mb-1 font-sans text-xs font-semibold uppercase tracking-wide text-slate-500">General</p>
              <dl class="mb-4 grid grid-cols-[110px_minmax(0,1fr)] gap-x-3 gap-y-1">
                <dt class="text-slate-500">URL</dt><dd class="break-all">{selectedRequest.url}</dd>
                <dt class="text-slate-500">Método</dt><dd>{selectedRequest.method}</dd>
                <dt class="text-slate-500">Estado</dt><dd class={statusClass(selectedRequest)}>{selectedRequest.status ?? "—"}{selectedRequest.error ? ` · ${selectedRequest.error}` : ""}</dd>
                <dt class="text-slate-500">Tipo</dt><dd>{selectedRequest.type || selectedRequest.category}</dd>
                <dt class="text-slate-500">Duración</dt><dd>{selectedRequest.duration != null ? `${selectedRequest.duration} ms` : "—"}</dd>
                <dt class="text-slate-500">Tamaño</dt><dd>{formatBytes(selectedRequest.size)}</dd>
                <dt class="text-slate-500">Momento</dt><dd>{formatOffset(selectedRequest.at)}</dd>
              </dl>
              {#each [
                { title: "Response headers", headers: selectedRequest.responseHeaders },
                { title: "Request headers", headers: selectedRequest.requestHeaders },
              ] as group}
                <p class="mb-1 font-sans text-xs font-semibold uppercase tracking-wide text-slate-500">{group.title}</p>
                {#if group.headers.length}
                  <dl class="mb-4 grid grid-cols-[minmax(110px,auto)_minmax(0,1fr)] gap-x-3 gap-y-1">
                    {#each group.headers as header}
                      <dt class="text-slate-500">{header.name}</dt><dd class="break-all">{header.value}</dd>
                    {/each}
                  </dl>
                {:else}
                  <p class="mb-4 font-sans text-xs text-slate-500">Sin headers capturados.</p>
                {/if}
              {/each}
              <p class="font-sans text-[11px] text-slate-500">Los headers de autenticación y cookies se omiten al grabar.</p>
            {:else if requestTab === "payload"}
              {#if selectedRequest.requestBody != null && selectedRequest.requestBody !== ""}
                <pre class="whitespace-pre-wrap break-words">{prettyBody(selectedRequest.requestBody)}</pre>
              {:else}
                <p class="font-sans text-xs text-slate-500">Esta request no tiene cuerpo.</p>
              {/if}
            {:else if selectedRequest.responseBody}
              <pre class="whitespace-pre-wrap break-words">{prettyBody(selectedRequest.responseBody)}</pre>
            {:else}
              <p class="font-sans text-xs text-slate-500">No se capturó la respuesta (solo se guardan respuestas de texto de fetch/XHR).</p>
            {/if}
          </div>
        {:else}
          <div class="space-y-2 border-b border-slate-800 p-3">
            <div class="relative">
              <Search size={14} class="pointer-events-none absolute left-2.5 top-1/2 -translate-y-1/2 text-gray-400" />
              <label for="network-search" class="sr-only">Buscar requests</label>
              <input id="network-search" type="search" placeholder="Filtrar por URL o estado…" bind:value={networkSearch} class={darkSearch} />
            </div>
            <div class="flex flex-wrap gap-1.5">
              {#each networkCategories as category}
                <button
                  class={chipClass(networkCategory === category.id)}
                  aria-pressed={networkCategory === category.id}
                  onclick={() => (networkCategory = category.id)}
                >{category.label}{category.id === "errors" && failedRequests ? ` ${failedRequests}` : ""}</button>
              {/each}
            </div>
          </div>
          <div class="flex-1 overflow-auto" role="tabpanel" bind:this={networkPanel}>
            {#if filteredRequests.length}
              <div class="sticky top-0 grid grid-cols-[48px_60px_48px_minmax(0,1fr)_64px] gap-2 border-b border-slate-800 bg-slate-900/90 px-3 py-2 text-xs font-medium text-slate-400 backdrop-blur">
                <span>Tiempo</span><span>Método</span><span>Estado</span><span>Nombre</span><span class="text-right">Duración</span>
              </div>
              {#each filteredRequests as request (request.uid)}
                <button
                  data-row={request.uid}
                  class="grid w-full grid-cols-[48px_60px_48px_minmax(0,1fr)_64px] items-center gap-2 border-b border-slate-800/60 px-3 py-2 text-left text-xs transition-colors hover:bg-slate-800/40 {toneStyles[request.tone]?.row ?? ''} {rowState(request.at, request.uid === currentRequestUid)}"
                  title={request.url}
                  onclick={() => openRequest(request)}
                >
                  <span class="tabular-nums text-slate-500">{formatOffset(request.at)}</span>
                  <span><span class="status-badge bg-slate-800 text-slate-300">{request.method}</span></span>
                  <span><span class="status-badge {statusBadge(request)}">{request.status ?? (request.error ? "ERR" : "—")}</span></span>
                  <span class="truncate font-medium {request.failed ? statusClass(request) : 'text-slate-200'}">{request.name}</span>
                  <span class="text-right tabular-nums text-slate-500">{request.duration != null ? `${request.duration} ms` : "—"}</span>
                </button>
              {/each}
            {:else}
              <p class="p-6 text-center text-sm text-slate-500">
                {requests.length ? "Ninguna request coincide con el filtro." : "No se capturaron requests."}
              </p>
            {/if}
          </div>
        {/if}
      </aside>
    </div>
  {:else}
    <header>
      <h1 class="text-2xl font-bold">Grabaciones</h1>
      <p class="mt-1 text-sm text-slate-500">Videos de reproducción, consola y actividad de red.</p>
    </header>

    <section class="rounded-xl border border-border-light bg-surface-light p-5 dark:border-border-dark dark:bg-surface-dark">
      <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h2 class="font-semibold">Extensión del navegador</h2>
          <p class="mt-1 text-sm text-slate-500">Crea un token y pégalo en la extensión cargada manualmente.</p>
        </div>
        <button class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white disabled:opacity-50" onclick={createExtensionToken} disabled={tokenBusy}>
          {tokenBusy ? "Creando..." : "Conectar extensión"}
        </button>
      </div>
      {#if newToken}
        <div class="mt-4 rounded-lg border border-amber-500/30 bg-amber-500/10 p-3">
          <p class="text-sm font-medium">Copia este token ahora; no se volverá a mostrar.</p>
          <code class="mt-2 block break-all text-xs">{newToken}</code>
          <button class="mt-2 text-sm underline" onclick={() => copy(newToken, "token")}>{copied === "token" ? "¡Token copiado!" : "Copiar token"}</button>
        </div>
      {/if}
      {#if tokens.length}
        <ul class="mt-4 divide-y divide-slate-200 dark:divide-slate-700">
          {#each tokens as token (token.id)}
            <li class="flex items-center justify-between gap-3 py-2 text-sm">
              <span>{token.label || "Extensión"} · {token.revoked_at ? "Revocado" : "Activo"}</span>
              {#if !token.revoked_at}
                <button class="text-red-600 hover:underline" onclick={() => revokeToken(token)}>Revocar</button>
              {/if}
            </li>
          {/each}
        </ul>
      {/if}
    </section>

    <section class="rounded-xl border border-border-light bg-surface-light p-4 dark:border-border-dark dark:bg-surface-dark">
      <div class="mb-3 flex flex-wrap items-center justify-between gap-3">
        <h2 class="font-semibold">Todas las grabaciones</h2>
        {#if recordings.length}
          <div class="relative w-full max-w-xs">
            <Search size={18} class="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-text-sec-light dark:text-text-sec-dark" />
            <label for="recordings-search" class="sr-only">Buscar grabaciones</label>
            <input
              id="recordings-search"
              type="search"
              placeholder="Buscar por título, bug o autor…"
              bind:value={listSearch}
              class="search-input"
              style="padding-left: 2.5rem"
            />
          </div>
        {/if}
      </div>
      {#if filteredRecordings.length}
        <ul class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
          {#each filteredRecordings as recording (recording.id)}
            <li class="rounded-lg border border-border-light p-3 dark:border-border-dark">
              <a class="block w-full text-left" href={`/recordings?id=${recording.id}`} onclick={(event) => { if (event.metaKey || event.ctrlKey || event.shiftKey) return; event.preventDefault(); showRecording(recording); }}>
                <span class="block truncate font-medium">{recording.title || `Grabación #${recording.id}`}</span>
                <span class="mt-1 block text-xs text-slate-500">
                  {recording.recordable?.title || (recording.recordable_id ? `Bug #${recording.recordable_id}` : "Sin bug")}
                  · {formatDuration(recording.duration_ms)}
                  · {recording.created_at ? new Date(recording.created_at).toLocaleString() : ""}
                </span>
                {#if recording.recorded_by?.name}
                  <span class="mt-0.5 block text-xs text-slate-500">{recording.recorded_by.name}</span>
                {/if}
              </a>
              <button class="mt-2 text-xs text-red-600 hover:underline" onclick={() => removeRecording(recording)}>Eliminar</button>
            </li>
          {/each}
        </ul>
      {:else if recordings.length}
        <p class="text-sm text-slate-500">Ninguna grabación coincide con la búsqueda.</p>
      {:else}
        <p class="text-sm text-slate-500">Todavía no hay grabaciones.</p>
      {/if}
    </section>
  {/if}
</div>
