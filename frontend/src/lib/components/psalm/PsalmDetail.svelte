<script>
  /**
   * Detalle de un hallazgo de Psalm: mensaje, ubicación, código con el
   * fragmento resaltado, CWE, traza de contaminación y acceso a la doc de Psalm.
   */
  import { createEventDispatcher } from 'svelte';
  import { X, ExternalLink, ListPlus } from 'lucide-svelte';
  import CreateTaskModal from './CreateTaskModal.svelte';

  let { bug = null, open = false, onclose = () => {} } = $props();

  const dispatch = createEventDispatcher();

  let showTaskModal = $state(false);

  const SEVERITY_LABEL = { error: 'Error', warning: 'Aviso', info: 'Info', unknown: 'Desconocida' };
  const sevLabel = (s) => SEVERITY_LABEL[s] ?? s;

  const SEV_CLASS = {
    error: 'bg-red-500/10 text-red-300',
    warning: 'bg-amber-500/10 text-amber-300',
    info: 'bg-blue-500/10 text-blue-300',
    unknown: 'bg-slate-500/10 text-slate-300',
  };

  /**
   * El fragmento resaltado se busca dentro del snippet: Psalm lo devuelve
   * como "selected_text" y no siempre como offsets.
   */
  function snippetParts() {
    const snippet = bug?.psalm_snippet;
    const selected = bug?.psalm_selected_text;
    if (!snippet) return null;
    if (!selected) return { before: snippet, mark: null, after: '' };

    const at = snippet.indexOf(selected);
    if (at < 0) return { before: snippet, mark: null, after: '' };

    return {
      before: snippet.slice(0, at),
      mark: selected,
      after: snippet.slice(at + selected.length),
    };
  }

  /**
   * La traza de contaminación cambia de formato según la versión de Psalm:
   * se muestra de forma tolerante.
   */
  function traceNodes() {
    const trace = bug?.psalm_taint_trace;
    if (!trace) return [];
    return Array.isArray(trace) ? trace : [trace];
  }

  function traceLabel(node) {
    if (typeof node === 'string') return node;
    if (node && typeof node === 'object') {
      return String(node.label ?? node.type ?? 'Paso');
    }
    return 'Paso';
  }

  function traceLocation(node) {
    if (!node || typeof node !== 'object') return '';
    const loc = node.location ?? node;
    if (!loc?.file_name) return '';
    return loc.line_from ? `${loc.file_name}:${loc.line_from}` : loc.file_name;
  }

  function traceSnippet(node) {
    if (!node || typeof node !== 'object') return '';
    const loc = node.location ?? node;
    return String(loc.snippet ?? node.snippet ?? '');
  }

  // El link de Psalm solo se acepta si apunta a su documentación.
  const psalmLink = $derived(
    bug?.psalm_link?.startsWith('https://psalm.dev/') ? bug.psalm_link : null,
  );
</script>

{#if open && bug}
  <div
    class="fixed inset-0 bg-black/40 z-40"
    role="presentation"
    onclick={onclose}
    onkeydown={(e) => {
      if (e.key === 'Escape') onclose();
    }}
  ></div>

  <aside
    class="fixed right-0 top-0 h-full w-full max-w-xl bg-surface-light dark:bg-surface-dark border-l border-border-light dark:border-border-dark z-50 overflow-y-auto"
    role="dialog"
    aria-label="Detalle del hallazgo"
  >
    <div class="sticky top-0 bg-surface-light dark:bg-surface-dark border-b border-border-light dark:border-border-dark px-6 py-4 flex items-start justify-between gap-4">
      <div class="min-w-0">
        <h3 class="font-mono text-sm text-text-main-light dark:text-text-main-dark break-all">
          {bug.psalm_type}
        </h3>
        <div class="mt-2 flex flex-wrap gap-2">
          <span class="status-badge {SEV_CLASS[bug.psalm_severity] ?? SEV_CLASS.unknown}">
            {sevLabel(bug.psalm_severity)}
          </span>
          {#if bug.psalm_category}
            <span class="status-badge bg-indigo-500/10 text-indigo-300">{bug.psalm_category}</span>
          {/if}
          {#if bug.status === 'resolved'}
            <span class="status-badge bg-slate-500/10 text-slate-300">Resuelto</span>
          {/if}
        </div>
      </div>
      <button
        type="button"
        class="rounded p-1 text-text-sec-light hover:bg-slate-100 dark:text-text-sec-dark dark:hover:bg-slate-800"
        onclick={onclose}
        aria-label="Cerrar"><X size={18} /></button
      >
    </div>

    <div class="p-6 space-y-6">
      <section class="space-y-2">
        <h4 class="text-xs uppercase tracking-wide text-text-sec-light dark:text-text-sec-dark">
          Mensaje
        </h4>
        <div class="rounded-lg bg-slate-100 dark:bg-slate-800 p-3 text-sm text-text-main-light dark:text-text-main-dark">
          {bug.description}
        </div>
      </section>

      <section class="space-y-2">
        <h4 class="text-xs uppercase tracking-wide text-text-sec-light dark:text-text-sec-dark">
          Ubicación
        </h4>
        <p class="font-mono text-sm text-text-main-light dark:text-text-main-dark break-all">
          {bug.psalm_file ?? '—'}{bug.psalm_line_from ? `:${bug.psalm_line_from}` : ''}{bug.psalm_column_from
            ? `:${bug.psalm_column_from}`
            : ''}
        </p>
        {#if bug.psalm_cwe_ids?.length}
          <div class="flex flex-wrap gap-2">
            {#each bug.psalm_cwe_ids as cwe}
              <span class="status-badge bg-slate-500/10 text-slate-300">CWE-{cwe}</span>
            {/each}
          </div>
        {/if}
      </section>

      {#if snippetParts()}
        {@const parts = snippetParts()}
        <section class="space-y-2">
          <h4 class="text-xs uppercase tracking-wide text-text-sec-light dark:text-text-sec-dark">
            Código
          </h4>
          <pre class="overflow-x-auto rounded-lg bg-slate-900 p-3 text-xs text-slate-100"><code
            >{parts.before}{#if parts.mark}<mark class="rounded bg-amber-400/30 text-amber-100">{parts.mark}</mark
            >{/if}{parts.after}</code
          ></pre>
        </section>
      {/if}

      {#if traceNodes().length}
        <section class="space-y-2">
          <h4 class="text-xs uppercase tracking-wide text-text-sec-light dark:text-text-sec-dark">
            Traza de contaminación (taint)
          </h4>
          <ol class="space-y-2">
            {#each traceNodes() as node, i}
              <li class="rounded-lg bg-slate-100 dark:bg-slate-800 p-3 text-sm">
                <p class="font-medium text-text-main-light dark:text-text-main-dark">
                  {i + 1}. {traceLabel(node)}
                </p>
                {#if traceLocation(node)}
                  <p class="mt-1 font-mono text-xs text-text-sec-light dark:text-text-sec-dark break-all">
                    {traceLocation(node)}
                  </p>
                {/if}
                {#if traceSnippet(node)}
                  <pre class="mt-2 overflow-x-auto rounded bg-slate-900 p-2 text-xs text-slate-100"><code
                      >{traceSnippet(node)}</code
                    ></pre>
                {/if}
              </li>
            {/each}
          </ol>
        </section>
      {/if}

      <section class="space-y-3 border-t border-border-light dark:border-border-dark pt-4">
        <button
          type="button"
          class="flex items-center gap-2 px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white rounded-lg font-medium"
          onclick={() => (showTaskModal = true)}
        >
          <ListPlus size={16} />
          <span>Crear tarea</span>
        </button>

        {#if psalmLink}
          <a
            href={psalmLink}
            target="_blank"
            rel="noopener noreferrer"
            class="inline-flex items-center gap-1 text-sm text-indigo-400 hover:text-indigo-300"
          >
            Documentación de Psalm
            <ExternalLink size={14} />
          </a>
        {/if}
      </section>
    </div>
  </aside>

  <CreateTaskModal
    open={showTaskModal}
    {bug}
    onclose={() => (showTaskModal = false)}
    on:created={(e) => {
      showTaskModal = false;
      dispatch('taskcreated', e.detail);
    }}
  />
{/if}
