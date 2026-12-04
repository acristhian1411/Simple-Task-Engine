<script>
  /**
   * Crea una tarea a partir de un hallazgo de Psalm y la vincula al bug.
   *
   * El responsable se elige entre los miembros del tablero: es lo que valida
   * el backend (TaskService::applyAssignee).
   */
  import { createEventDispatcher } from 'svelte';
  import { Loader2, ListPlus } from 'lucide-svelte';
  import { getBoards, getBoardMembers } from '$lib/api/boards.js';
  import { getListsWithTasks } from '$lib/api/lists.js';
  import { createTask, attachTaskBug, deleteTask } from '$lib/api/tasks.js';
  import { assigneePayload, assigneeError } from '$lib/utils/assignee.js';
  import AssigneeSelect from '$lib/components/AssigneeSelect.svelte';

  let { open = false, bug = null, onclose = () => {} } = $props();

  const dispatch = createEventDispatcher();

  let boards = $state([]);
  let lists = $state([]);
  let members = $state([]);
  let boardId = $state('');
  let listId = $state('');
  let assigneeId = $state('');
  let title = $state('');
  let description = $state('');
  let busy = $state(false);
  let error = $state('');
  let createdTask = $state(null);
  let loadedBoardId = $state('');
  let wasOpen = $state(false);

  // Al abrir el modal se cargan los tableros del usuario y se prepara el título.
  $effect(() => {
    if (open && !wasOpen) {
      wasOpen = true;
      createdTask = null;
      loadedBoardId = '';
      boardId = '';
      listId = '';
      assigneeId = '';
      error = '';
      title = defaultTitle();
      description = defaultDescription();
      loadBoards();
    } else if (!open && wasOpen) {
      wasOpen = false;
    }
  });

  // Al cambiar de tablero se cargan sus listas y sus miembros.
  $effect(() => {
    if (open && boardId && loadedBoardId !== boardId) {
      loadBoardData(boardId);
    }
  });

  async function loadBoards() {
    try {
      boards = await getBoards();
    } catch (e) {
      error = e?.response?.data?.error ?? 'No se pudieron cargar los tableros.';
    }
  }

  async function loadBoardData(id) {
    loadedBoardId = id;
    listId = '';
    assigneeId = '';
    try {
      const [boardLists, boardMembers] = await Promise.all([
        getListsWithTasks({ board_id: id, per_page: 100 }),
        getBoardMembers(id),
      ]);
      lists = Array.isArray(boardLists) ? boardLists : [];
      members = Array.isArray(boardMembers) ? boardMembers : [];
    } catch (e) {
      error = e?.response?.data?.error ?? 'No se pudo cargar el tablero.';
    }
  }

  function defaultTitle() {
    if (!bug) return '';
    const where = bug.psalm_file ? ` — ${bug.psalm_file}:${bug.psalm_line_from ?? ''}` : '';
    return `[Psalm] ${bug.psalm_type ?? bug.title}${where}`.slice(0, 255);
  }

  function defaultDescription() {
    if (!bug) return '';
    const parts = [];
    if (bug.description) parts.push(bug.description);
    if (bug.psalm_snippet) parts.push(bug.psalm_snippet);
    return parts.join('\n\n');
  }

  async function submit() {
    if (!listId || busy) return;
    busy = true;
    error = '';
    try {
      const res = await createTask({
        list_id: Number(listId),
        title: title.trim() || defaultTitle(),
        description: description.trim() || null,
        ...assigneePayload(assigneeId),
      });
      const task = res?.data ?? res;

      // Se vincula la tarea con el bug de origen.
      if (bug?.id) {
        try {
          await attachTaskBug(task.id, bug.id, 'fixes');
        } catch (linkError) {
          // La tarea quedó sin vincular: se borra para no dejarla huérfana.
          await deleteTask(task.id).catch(() => {});
          error = bugGoneError(linkError);
          return;
        }
      }

      createdTask = task;
      dispatch('created', task);
    } catch (e) {
      error =
        assigneeError(e) ??
        e?.response?.data?.error ??
        e?.response?.data?.message ??
        e?.message ??
        'No se pudo crear la tarea.';
    } finally {
      busy = false;
    }
  }

  /**
   * El hallazgo puede haber desaparecido (por ejemplo, si se reimportó el
   * informe y se recrearon los bugs): en ese caso hay que recargar la lista.
   */
  function bugGoneError(e) {
    if (e?.response?.status === 422 && e?.response?.data?.errors?.bug_id) {
      return 'El hallazgo ya no existe (probablemente se reimportó el informe). Volvé a cargar la lista.';
    }

    return (
      e?.response?.data?.error ??
      e?.response?.data?.message ??
      e?.message ??
      'No se pudo vincular la tarea con el hallazgo.'
    );
  }
</script>

{#if open}
  <div
    class="modal-backdrop"
    role="dialog"
    aria-modal="true"
    aria-label="Crear tarea desde el hallazgo"
    onclick={(e) => {
      if (e.target === e.currentTarget) onclose();
    }}
    onkeydown={(e) => {
      if (e.key === 'Escape') onclose();
    }}
  >
    <div class="bg-surface-light dark:bg-surface-dark max-w-lg w-full rounded-lg shadow-2xl">
      <div class="modal-header">
        <h2 class="text-lg font-semibold text-text-main-light dark:text-text-main-dark">
          Crear tarea
        </h2>
        <button
          type="button"
          class="rounded p-1 text-text-sec-light hover:bg-slate-100 dark:text-text-sec-dark dark:hover:bg-slate-800"
          onclick={onclose}
          aria-label="Cerrar">×</button
        >
      </div>

      <div class="p-6 space-y-4">
        {#if createdTask}
          <div
            class="rounded-lg border border-emerald-500/30 bg-emerald-500/10 px-3 py-2 text-sm text-emerald-200"
          >
            Tarea #{createdTask.id} creada y vinculada al hallazgo.
          </div>
          <div class="flex justify-end">
            <button
              type="button"
              class="px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white rounded-lg font-medium"
              onclick={onclose}>Listo</button
            >
          </div>
        {:else}
          {#if bug}
            <div class="rounded-lg bg-slate-100 dark:bg-slate-800 p-3 text-sm">
              <p class="font-mono text-xs text-text-sec-light dark:text-text-sec-dark">
                {bug.psalm_type} · {bug.psalm_file}:{bug.psalm_line_from ?? '?'}
              </p>
              <p class="mt-1 text-text-main-light dark:text-text-main-dark">{bug.title}</p>
            </div>
          {/if}

          <div class="space-y-2">
            <label for="psalm_task_board" class="block text-sm font-medium">Tablero</label>
            <select
              id="psalm_task_board"
              class="form-input"
              bind:value={boardId}
              disabled={!boards.length}
            >
              <option value="">Elegí un tablero...</option>
              {#each boards as board}
                <option value={board.id}>{board.title}</option>
              {/each}
            </select>
            {#if !boards.length}
              <p class="text-xs text-text-sec-light dark:text-text-sec-dark">
                No tenés tableros. Creá uno primero.
              </p>
            {/if}
          </div>

          <div class="space-y-2">
            <label for="psalm_task_list" class="block text-sm font-medium">Lista</label>
            <select id="psalm_task_list" class="form-input" bind:value={listId} disabled={!lists.length}>
              <option value="">Elegí una lista...</option>
              {#each lists as list}
                <option value={list.id}>{list.title}</option>
              {/each}
            </select>
          </div>

          <div class="space-y-2">
            <label for="psalm_task_assignee" class="block text-sm font-medium">Responsable</label>
            <AssigneeSelect
              inputId="psalm_task_assignee"
              {members}
              bind:value={assigneeId}
              placeholder="Sin responsable, buscá un miembro..."
            />
            {#if boardId && !members.length}
              <p class="text-xs text-text-sec-light dark:text-text-sec-dark">
                Este tablero no tiene miembros: la tarea queda sin responsable.
              </p>
            {/if}
          </div>

          <div class="space-y-2">
            <label for="psalm_task_title" class="block text-sm font-medium">Título</label>
            <input id="psalm_task_title" type="text" class="form-input" bind:value={title} />
          </div>

          <div class="space-y-2">
            <label for="psalm_task_desc" class="block text-sm font-medium">Descripción</label>
            <textarea
              id="psalm_task_desc"
              rows="4"
              class="form-input resize-none"
              bind:value={description}></textarea>
          </div>

          {#if error}
            <div
              class="rounded-lg border border-red-500/30 bg-red-500/10 px-3 py-2 text-sm text-red-200"
            >
              {error}
            </div>
          {/if}

          <div class="flex justify-end gap-2">
            <button
              type="button"
              class="px-4 py-2 rounded-lg bg-slate-100 dark:bg-slate-800 text-text-main-light dark:text-text-main-dark hover:bg-slate-200 dark:hover:bg-slate-700"
              onclick={onclose}>Cancelar</button
            >
            <button
              type="button"
              class="flex items-center gap-2 px-4 py-2 bg-indigo-600 hover:bg-indigo-700 disabled:opacity-40 text-white rounded-lg font-medium"
              disabled={!listId || busy}
              onclick={submit}
            >
              {#if busy}
                <Loader2 size={16} class="animate-spin" />
              {:else}
                <ListPlus size={16} />
              {/if}
              <span>{busy ? 'Creando...' : 'Crear tarea'}</span>
            </button>
          </div>
        {/if}
      </div>
    </div>
  </div>
{/if}
