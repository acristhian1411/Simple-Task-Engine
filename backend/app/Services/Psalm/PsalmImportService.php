<?php

namespace App\Services\Psalm;

use App\Models\Bugs;
use App\Models\PsalmImport;
use Illuminate\Support\Facades\DB;

/**
 * Importa un informe de Psalm a la tabla de bugs y sincroniza los cambios.
 *
 * El sincronismo es idempotente: cada hallazgo se identifica por su
 * fingerprint (hash de tipo|archivo|mensaje|fragmento + ordinal), de modo que
 * subir el mismo informe dos veces no crea duplicados.
 *
 * Nunca se borra nada: los hallazgos que dejan de aparecer en el informe se
 * marcan como "resolved".
 *
 * El informe se recorre por streaming (ver PsalmReportReader) y se escribe en
 * chunks con su propia transacción, para que la memoria no crezca con el
 * tamaño del archivo y una importación fallida a mitad se pueda reintentar.
 */
class PsalmImportService
{
    /** Severidad de Psalm → severidad de la tabla bugs (para el dashboard y el orden). */
    private const SEVERITY_MAP = [
        'error' => 'critical',
        'warning' => 'medium',
        'info' => 'low',
    ];

    /** Cuántos hallazgos se escriben en cada transacción. */
    private const CHUNK_SIZE = 500;

    public function __construct(
        private PsalmParser $parser,
        private PsalmClassifier $classifier,
    ) {}

    /**
     * Importa el informe de una ruta y devuelve los contadores.
     *
     * @return array{report_key: string, total: int, inserted: int, updated: int, unchanged: int, resolved: int, skipped: int, import_id: int}
     */
    public function importFile(string $path, string $filename, int $fileSize, ?int $userId): array
    {
        $reader = new PsalmReportReader();

        // Primera pasada: normalizar y clasificar, y quedarse con lo mínimo
        // que hace falta para armar los ids (los hallazgos idénticos se
        // ordenan por posición para asignarles el ordinal).
        $findings = [];
        $groups = [];
        $skipped = 0;

        foreach ($reader->stream($path) as $raw) {
            if (!is_array($raw)) {
                $skipped++;
                continue;
            }

            $finding = $this->parser->normalizeIssue($raw);
            if ($finding === null) {
                $skipped++;
                continue;
            }

            $finding['category'] = $this->classifier->classify($finding);
            $groups[$finding['fingerprint']][] = [$finding['lineFrom'] ?? 0, $finding['columnFrom'] ?? 0, count($findings)];
            $findings[] = $finding;
        }

        if ($findings === []) {
            throw new \InvalidArgumentException('El informe no contiene hallazgos.');
        }

        // El ordinal de cada fingerprint depende del orden por (línea, columna).
        $ordinals = [];
        foreach ($groups as $fingerprint => $positions) {
            usort($positions, fn (array $a, array $b) => $a[0] <=> $b[0] ?: $a[1] <=> $b[1]);
            foreach ($positions as $i => [, , $index]) {
                $ordinals[$index] = $fingerprint . '#' . ($i + 1);
            }
        }

        foreach ($findings as $i => $finding) {
            $findings[$i]['id'] = $ordinals[$i];
        }

        $reportKey = $this->buildReportKey(array_column($findings, 'id'));
        $now = now();

        // Los ids de los bugs de Psalm ya existentes: solo hace falta saber
        // cuáles existen (pluck en vez de get para no cargar los modelos).
        // Se incluyen los borrados lógicamente: al reimportar se restauran
        // en vez de crear bugs nuevos, para no perder los vínculos con tareas.
        $existingIds = Bugs::withTrashed()
            ->where('is_psalm', true)
            ->whereNotNull('psalm_id')
            ->pluck('psalm_id')
            ->flip();

        $inserted = 0;
        $updated = 0;
        $unchanged = 0;
        $seenIds = [];

        // Escritura por chunks, cada uno con su propia transacción.
        foreach (array_chunk($findings, self::CHUNK_SIZE) as $chunk) {
            $result = DB::transaction(function () use ($chunk, $existingIds, $reportKey, $now, $userId, &$seenIds) {
                $ins = 0;
                $upd = 0;
                $unch = 0;

                foreach ($chunk as $finding) {
                    $seenIds[$finding['id']] = true;

                    if (!isset($existingIds[$finding['id']])) {
                        $this->createBug($finding, $reportKey, $now, $userId);
                        $ins++;
                        continue;
                    }

                    // El modelo se carga solo cuando hay que actualizarlo.
                    $bug = Bugs::where('psalm_id', $finding['id'])->first();

                    if ($bug === null) {
                        // El bug fue borrado a mano: se restaura en vez de crear
                        // uno nuevo, para no perder los vínculos con las tareas.
                        $deleted = Bugs::withTrashed()
                            ->where('psalm_id', $finding['id'])
                            ->first();

                        if ($deleted !== null) {
                            $deleted->restore();
                            $this->applyFinding($deleted, $finding, $reportKey, $now);
                            $upd++;
                            continue;
                        }

                        $this->createBug($finding, $reportKey, $now, $userId);
                        $ins++;
                        continue;
                    }

                    if ($this->applyFinding($bug, $finding, $reportKey, $now)) {
                        $upd++;
                    } else {
                        $unch++;
                    }
                }

                return ['inserted' => $ins, 'updated' => $upd, 'unchanged' => $unch];
            });

            $inserted += $result['inserted'];
            $updated += $result['updated'];
            $unchanged += $result['unchanged'];

            // Los hallazgos insertados ya existen: se anotan para no volver
            // a buscarlos.
            foreach ($chunk as $finding) {
                $existingIds[$finding['id']] = true;
            }
        }

        // Los hallazgos que ya no aparecen en el informe se resuelven, pero no se borran.
        $resolved = $this->resolveMissing($seenIds, $now);

        $import = PsalmImport::create([
            'filename' => $filename,
            'file_size' => $fileSize,
            'report_key' => $reportKey,
            'total_issues' => count($findings),
            'inserted' => $inserted,
            'updated' => $updated,
            'unchanged' => $unchanged,
            'resolved' => $resolved,
            'skipped' => $skipped,
            'uploaded_by_id' => $userId,
        ]);

        // La API cachea las respuestas 30 s: sin esto el frontend no vería los bugs nuevos.
        cache()->flush();

        return [
            'report_key' => $reportKey,
            'total' => count($findings),
            'inserted' => $inserted,
            'updated' => $updated,
            'unchanged' => $unchanged,
            'resolved' => $resolved,
            'skipped' => $skipped,
            'import_id' => $import->id,
        ];
    }

    /**
     * Marca como resueltos los bugs de Psalm que no aparecen en el informe.
     *
     * @param  array<string, true>  $seenIds
     */
    private function resolveMissing(array $seenIds, $now): int
    {
        $resolved = 0;

        // Se recorren de a mil para no cargar todos los modelos de una vez.
        Bugs::where('is_psalm', true)
            ->whereNotNull('psalm_id')
            ->whereIn('status', ['open', 'in_progress'])
            ->orderBy('id')
            ->chunkById(1000, function ($bugs) use (&$resolved, &$seenIds, $now) {
                foreach ($bugs as $bug) {
                    if (isset($seenIds[$bug->psalm_id])) {
                        continue;
                    }
                    $bug->status = 'resolved';
                    $bug->updated_at = $now;
                    $bug->save();
                    $resolved++;
                }
            });

        return $resolved;
    }

    /**
     * Hash del conjunto de hallazgos: depende solo de los ids.
     *
     * @param  array<int, string>  $ids
     */
    private function buildReportKey(array $ids): string
    {
        sort($ids);

        return substr(hash('sha1', implode("\n", $ids)), 0, 16);
    }

    /**
     * Crea el bug a partir de un hallazgo nuevo.
     */
    private function createBug(array $f, string $reportKey, $now, ?int $userId): void
    {
        Bugs::create([
            'title' => $this->titleOf($f),
            'description' => $this->descriptionOf($f),
            'severity' => self::SEVERITY_MAP[$f['severity']] ?? 'medium',
            'status' => 'open',
            'reported_by_id' => $userId,
            'is_psalm' => true,
            'psalm_id' => $f['id'],
            'psalm_type' => $f['type'],
            'psalm_severity' => $f['severity'],
            'psalm_category' => $f['category']['id'] ?? null,
            'psalm_file' => $f['file'],
            'psalm_line_from' => $f['lineFrom'],
            'psalm_line_to' => $f['lineTo'],
            'psalm_column_from' => $f['columnFrom'],
            'psalm_column_to' => $f['columnTo'],
            'psalm_snippet' => $f['snippet'] !== '' ? $f['snippet'] : null,
            'psalm_selected_text' => $f['selectedText'] !== '' ? $f['selectedText'] : null,
            'psalm_cwe_ids' => $f['cweIds'],
            'psalm_taint_trace' => $f['taintTrace'],
            'psalm_link' => $f['link'] !== '' ? $f['link'] : null,
            'psalm_is_security' => $f['isSecurity'],
            'psalm_report_key' => $reportKey,
            'psalm_first_seen_at' => $now,
            'psalm_last_seen_at' => $now,
        ]);
    }

    /**
     * Actualiza un bug existente con los datos del hallazgo.
     * Devuelve true si algo cambió.
     *
     * El título y el estado son del usuario: no se pisan cuando ya existen.
     */
    private function applyFinding(Bugs $bug, array $f, string $reportKey, $now): bool
    {
        // Los datos que vienen del informe: si cambian, el bug se actualizó.
        $attrs = [
            'psalm_type' => $f['type'],
            'psalm_severity' => $f['severity'],
            'psalm_category' => $f['category']['id'] ?? null,
            'psalm_file' => $f['file'],
            'psalm_line_from' => $f['lineFrom'],
            'psalm_line_to' => $f['lineTo'],
            'psalm_column_from' => $f['columnFrom'],
            'psalm_column_to' => $f['columnTo'],
            'psalm_snippet' => $f['snippet'] !== '' ? $f['snippet'] : null,
            'psalm_selected_text' => $f['selectedText'] !== '' ? $f['selectedText'] : null,
            'psalm_cwe_ids' => $f['cweIds'],
            'psalm_taint_trace' => $f['taintTrace'],
            'psalm_link' => $f['link'] !== '' ? $f['link'] : null,
            'psalm_is_security' => $f['isSecurity'],
        ];

        $changed = false;
        foreach ($attrs as $key => $value) {
            if (!$this->sameValue($bug->getAttribute($key), $value)) {
                $bug->setAttribute($key, $value);
                $changed = true;
            }
        }

        // La severidad de bugs sigue al informe, para que el dashboard no se degrade.
        $mapped = self::SEVERITY_MAP[$f['severity']] ?? 'medium';
        if ($bug->severity !== $mapped) {
            $bug->severity = $mapped;
            $changed = true;
        }

        // Si el hallazgo vuelve a aparecer después de estar resuelto, se reabre.
        if ($bug->status === 'resolved') {
            $bug->status = 'open';
            $changed = true;
        }

        // El seguimiento de informes se actualiza siempre: aunque el hallazgo no
        // haya cambiado, hay que registrar que sigue apareciendo.
        $bug->psalm_report_key = $reportKey;
        $bug->psalm_last_seen_at = $now;

        if ($changed) {
            $bug->updated_at = $now;
        }

        $bug->save();

        return $changed;
    }

    /**
     * Compara dos valores de forma tolerante.
     *
     * Las columnas json vienen del modelo ya casteadas a array, mientras que el
     * informe las trae como array o como null: se comparan las dos formas.
     */
    private function sameValue(mixed $a, mixed $b): bool
    {
        if (is_array($a) || is_array($b)) {
            return $this->normalizeJson($a) === $this->normalizeJson($b);
        }

        return $a === $b;
    }

    private function normalizeJson(mixed $v): ?string
    {
        if ($v === null) {
            return null;
        }

        if (is_string($v)) {
            $decoded = json_decode($v, true);
            $v = json_last_error() === JSON_ERROR_NONE ? $decoded : $v;
        }

        return json_encode($v);
    }

    /** Título del bug: "[Tipo] mensaje", recortado al límite de la columna. */
    private function titleOf(array $f): string
    {
        $title = '[' . $f['type'] . '] ' . $f['message'];

        return mb_strimwidth($title, 0, 150, '…');
    }

    /** Descripción: el mensaje completo y el fragmento de código. */
    private function descriptionOf(array $f): string
    {
        $parts = [$f['message']];

        $location = $f['file'];
        if ($f['lineFrom'] !== null) {
            $location .= ':' . $f['lineFrom'];
        }
        if ($location !== '') {
            $parts[] = 'Archivo: ' . $location;
        }

        if ($f['snippet'] !== '') {
            $parts[] = $f['snippet'];
        }

        return implode("\n\n", $parts);
    }
}
