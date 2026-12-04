<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\ApiController;
use App\Models\Bugs;
use App\Models\PsalmImport;
use App\Services\Psalm\PsalmClassifier;
use App\Services\Psalm\PsalmImportService;
use Illuminate\Http\Request;

class PsalmController extends ApiController
{
    public function __construct(
        private PsalmImportService $importer,
        private PsalmClassifier $classifier,
    ) {}

    /**
     * Sube un informe JSON de Psalm y lo sincroniza con la tabla de bugs.
     */
    public function import(Request $request)
    {
        try {
            $data = $request->validate([
                // 64 MB: el informe se procesa por streaming, así que el límite
                // real es la memoria disponible, no el tamaño del archivo.
                'file' => ['required', 'file', 'max:65536'],
            ]);

            $file = $data['file'];

            $result = $this->importer->importFile(
                $file->getRealPath(),
                $file->getClientOriginalName(),
                $file->getSize(),
                $request->user()?->id,
            );

            return response()->json(['data' => $result], 201);
        } catch (\InvalidArgumentException $e) {
            // El archivo no es un informe válido: se responde 422 con el motivo.
            throw \Illuminate\Validation\ValidationException::withMessages([
                'file' => [$e->getMessage()],
            ]);
        } catch (\Throwable $e) {
            return $this->respondException($e);
        }
    }

    /**
     * KPIs y facetas de los hallazgos de Psalm, para los gráficos y los filtros.
     */
    public function summary(Request $request)
    {
        try {
            $query = $this->filtered($request);
            $total = (clone $query)->count();

            $facets = [
                'category' => $this->ranking($query, 'psalm_category', 'label'),
                'severity' => $this->ranking($query, 'psalm_severity'),
                'type' => $this->ranking($query, 'psalm_type', null, 100),
                'status' => $this->ranking($query, 'status'),
            ];

            $topFiles = $this->ranking($query, 'psalm_file', null, 15);

            $bySeverity = [];
            foreach ($facets['severity'] as $row) {
                $bySeverity[$row['key']] = $row['count'];
            }

            $resolved = (clone $query)->where('status', 'resolved')->count();

            return response()->json([
                'data' => [
                    'kpis' => [
                        'total' => $total,
                        'error' => $bySeverity['error'] ?? 0,
                        'warning' => $bySeverity['warning'] ?? 0,
                        'info' => $bySeverity['info'] ?? 0,
                        'resolved' => $resolved,
                    ],
                    'facets' => $facets,
                    'topFiles' => $topFiles,
                    'categories' => array_map(
                        fn (array $c) => ['id' => $c['id'], 'label' => $c['label']],
                        $this->classifier->allCategories()
                    ),
                ],
            ]);
        } catch (\Throwable $e) {
            return $this->respondException($e);
        }
    }

    /**
     * Autocompletado de archivos con su nº de hallazgos.
     * Respeta los demás filtros pero no el de archivo, para ofrecer alternativas.
     */
    public function files(Request $request)
    {
        try {
            $term = trim((string) $request->query('term', ''));
            $limit = max(1, min(100, (int) $request->query('limit', 20)));

            $rows = (clone $this->filtered($request, withoutFile: true))
                ->whereNotNull('psalm_file')
                ->selectRaw('psalm_file as file, COUNT(*) as count')
                ->groupBy('psalm_file')
                ->orderByDesc('count')
                ->orderBy('psalm_file')
                ->get()
                ->filter(fn ($r) => $term === '' || str_contains(strtolower((string) $r->file), strtolower($term)))
                ->take($limit)
                ->values();

            return response()->json(['data' => ['items' => $rows, 'total' => $rows->count()]]);
        } catch (\Throwable $e) {
            return $this->respondException($e);
        }
    }

    /**
     * Historial de informes subidos.
     */
    public function imports(Request $request)
    {
        try {
            $page = max(1, (int) $request->query('page', 1));
            $perPage = max(2, min(100, (int) $request->query('per_page', 20)));

            $query = PsalmImport::with('uploadedBy:id,name,email')->latest();

            $total = (clone $query)->count();
            $rows = $query->forPage($page, $perPage)->get();

            return response()->json([
                'data' => $rows,
                'current_page' => $page,
                'last_page' => max(1, (int) ceil($total / $perPage)),
                'per_page' => $perPage,
                'total' => $total,
            ]);
        } catch (\Throwable $e) {
            return $this->respondException($e);
        }
    }

    /**
     * Consulta de bugs de Psalm con los filtros de la vista.
     */
    private function filtered(Request $request, bool $withoutFile = false)
    {
        $query = Bugs::where('is_psalm', true);

        $severities = $this->csv($request->query('psalm_severity'));
        if ($severities !== []) {
            $query->whereIn('psalm_severity', $severities);
        }

        $categories = $this->csv($request->query('psalm_category'));
        if ($categories !== []) {
            $query->whereIn('psalm_category', $categories);
        }

        $types = $this->csv($request->query('psalm_type'));
        if ($types !== []) {
            $query->whereIn('psalm_type', $types);
        }

        $status = $request->query('status');
        if (is_string($status) && $status !== '' && $status !== 'all') {
            $query->where('status', $status);
        }

        $files = $this->csv($request->query('psalm_file'));
        if ($files !== [] && !$withoutFile) {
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

        $q = trim((string) $request->query('q', ''));
        if ($q !== '') {
            $like = '%' . $q . '%';
            $query->where(function ($w) use ($like) {
                $w->where('title', 'like', $like)
                    ->orWhere('description', 'like', $like)
                    ->orWhere('psalm_type', 'like', $like)
                    ->orWhere('psalm_file', 'like', $like);
            });
        }

        return $query;
    }

    /**
     * Agrupa por una columna y devuelve [{key, label, count}].
     *
     * Se usa un clon de la consulta porque cada faceta necesita su propio
     * groupBy: reutilizarla acumularía los groupBy de las facetas anteriores.
     */
    private function ranking($query, string $column, ?string $labelColumn = null, ?int $limit = null): array
    {
        $rows = (clone $query)
            ->whereNotNull($column)
            ->selectRaw("{$column} as key, COUNT(*) as count")
            ->groupBy($column)
            ->orderByDesc('count')
            ->orderBy($column)
            ->get();

        if ($limit !== null) {
            $rows = $rows->take($limit);
        }

        return $rows->map(function ($r) use ($labelColumn) {
            $key = (string) $r->key;
            $label = $labelColumn !== null ? $this->classifier->labelOf($key) : $key;

            return ['key' => $key, 'label' => $label, 'count' => (int) $r->count];
        })->values()->all();
    }

    /**
     * Un query param que acepta varios valores separados por comas.
     */
    private function csv(mixed $v): array
    {
        if (!is_string($v) || $v === '') {
            return [];
        }

        return array_values(array_filter(array_map('trim', explode(',', $v))));
    }
}
