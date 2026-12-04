<?php

namespace App\Services;

use App\Models\Bugs;
use App\Models\Task;
use App\Models\TestCases;
use App\Models\Recordings;
use Illuminate\Support\Facades\Auth;
use Illuminate\Database\Eloquent\Collection;

class BugService
{
    public function __construct(private BoardAccessService $access) {}

    public function list(array $filters = []): Collection
    {
        $query = $this->applyFilters(Bugs::query(), $filters);
        return $query->latest()->get();
    }

    public function listWithRelations(array $filters = []): Collection
    {
        $query = $this->applyFilters(Bugs::with('component', 'testCase', 'testStep', 'reportedBy'), $filters);
        return $query->latest()->get();
    }

    /**
     * Aplica los filtros comunes a los listados de bugs.
     *
     * "source" distingue los bugs manuales (por defecto) de los importados de Psalm:
     *   manual → solo los que no vinieron de un informe de Psalm
     *   psalm  → solo los importados
     *   all    → todos
     */
    private function applyFilters($query, array $filters = [])
    {
        if (isset($filters['test_case_id'])) {
            $query->where('test_case_id', $filters['test_case_id']);
        }
        if (isset($filters['test_step_id'])) {
            $query->where('test_step_id', $filters['test_step_id']);
        }
        if (isset($filters['component_id'])) {
            $query->where('component_id', $filters['component_id']);
        }
        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (isset($filters['severity'])) {
            $query->where('severity', $filters['severity']);
        }

        // Filtros propios de los hallazgos de Psalm.
        $source = $filters['source'] ?? 'manual';
        if ($source === 'manual') {
            $query->where('is_psalm', false);
        } elseif ($source === 'psalm') {
            $query->where('is_psalm', true);
        }

        if (!empty($filters['psalm_severity'])) {
            $query->whereIn('psalm_severity', (array) $filters['psalm_severity']);
        }
        if (!empty($filters['psalm_category'])) {
            $query->whereIn('psalm_category', (array) $filters['psalm_category']);
        }
        if (!empty($filters['psalm_type'])) {
            $query->whereIn('psalm_type', (array) $filters['psalm_type']);
        }
        if (!empty($filters['psalm_file'])) {
            $files = (array) $filters['psalm_file'];
            $query->where(function ($q) use ($files) {
                foreach ($files as $file) {
                    // Una ruta que termina en "/" es un prefijo de directorio.
                    if (str_ends_with($file, '/')) {
                        $q->orWhere('psalm_file', 'like', $file . '%');
                    } else {
                        $q->orWhere('psalm_file', $file);
                    }
                }
            });
        }

        if (isset($filters['search'])) {
            $s = $filters['search'];
            $query->where(function ($q) use ($s) {
                $q->where('title', 'ILIKE', "%$s%")
                    ->orWhere('description', 'ILIKE', "%$s%")
                    ->orWhere('psalm_type', 'ILIKE', "%$s%")
                    ->orWhere('psalm_file', 'ILIKE', "%$s%");
            });
        }
        return $query;
    }

    public function create(array $data): Bugs
    {
        $data['reported_by_id'] = $data['reported_by_id'] ?? Auth::id();
        return Bugs::create($this->withTestCaseComponent($data));
    }

    public function findOrFail(int $id): Bugs
    {
        return Bugs::findOrFail($id);
    }

    public function update(Bugs $bug, array $data): Bugs
    {
        $bug->update($this->withTestCaseComponent($data));
        return $bug;
    }

    public function delete(Bugs $bug): void
    {
        $bug->delete();
    }

    public function listByStatus(string $status): Collection
    {
        return Bugs::where('status', $status)->latest()->get();
    }

    public function listBySeverity(string $severity): Collection
    {
        return Bugs::where('severity', $severity)->latest()->get();
    }

    public function changeStatus(Bugs $bug, string $status): Bugs
    {
        $transitions = [
            'open' => ['in_progress', 'resolved', 'closed'],
            'in_progress' => ['resolved', 'closed'],
            'resolved' => ['closed'],
            'closed' => ['open'],
        ];

        $from = $bug->status;
        if ($from === $status) {
            return $bug;
        }
        if (!isset($transitions[$from]) || !in_array($status, $transitions[$from], true)) {
            throw new \InvalidArgumentException("Transición de estado no permitida: {$from} → {$status}");
        }
        $bug->update(['status' => $status]);
        return $bug;
    }

    public function linkTask(Bugs $bug, Task $task, string $relationType = 'related'): void
    {
        if (!in_array($relationType, ['fixes', 'blocked_by', 'related'], true)) {
            throw new \InvalidArgumentException('Tipo de relación inválido.');
        }
        $bug->tasks()->syncWithoutDetaching([
            $task->id => ['relation_type' => $relationType],
        ]);
    }

    public function unlinkTask(Bugs $bug, Task $task): void
    {
        $bug->tasks()->detach($task->id);
    }

    public function tasks(Bugs $bug, ?int $userId = null): Collection
    {
        $query = $bug->tasks();
        if ($userId !== null) {
            $query->whereHas(
                'list.board',
                fn ($q) => $this->access->scopeAccessible($q, $userId)
            );
        }
        return $query->get();
    }

    public function attachRecording(Bugs $bug, Recordings $recording): Recordings
    {
        $recording->recordable()->associate($bug);
        $recording->save();
        return $recording;
    }

    // Si no se eligió componente, el bug hereda el de su test case
    private function withTestCaseComponent(array $data): array
    {
        if (empty($data['component_id']) && !empty($data['test_case_id'])) {
            $data['component_id'] = TestCases::whereKey($data['test_case_id'])->value('component_id');
        }
        return $data;
    }
}