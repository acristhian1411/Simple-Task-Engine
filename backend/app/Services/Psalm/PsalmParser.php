<?php

namespace App\Services\Psalm;

/**
 * Normaliza los hallazgos crudos de Psalm y les da una identidad estable.
 *
 * El algoritmo es idéntico al de psalm-revere (src/parser/normalize.js):
 *   fingerprint = substr(sha1(tipo \0 archivo \0 mensaje_normalizado \0 fragmento), 0, 16)
 *   id = "<fingerprint>#<ordinal>"
 *
 * La línea y la columna NO entran en el hash: así el hallazgo conserva su
 * identidad cuando el código se desplaza dentro del archivo.
 */
class PsalmParser
{
    public const ID_VERSION = 1;

    /**
     * Normaliza un hallazgo crudo. Devuelve null si la entrada no es un objeto.
     */
    public function normalizeIssue(array $raw): ?array
    {
        if ($raw === null || !is_array($raw) || array_is_list($raw)) {
            return null;
        }

        // file_name es relativo al proyecto; file_path es absoluto (p. ej. dentro de Docker) y se descarta.
        $file = $this->normalizePath($raw['file_name'] ?? $raw['file_path'] ?? '');
        $type = $this->str($raw['type'] ?? '') ?: 'Unknown';
        $selectedText = $this->str($raw['selected_text'] ?? '');

        $f = [
            'id' => null,
            'fingerprint' => null,
            'ordinal' => 0,
            'idVersion' => self::ID_VERSION,
            'type' => $type,
            'severity' => $this->str($raw['severity'] ?? '') ?: 'unknown',
            'message' => $this->str($raw['message'] ?? ''),
            'file' => $file,
            'lineFrom' => $this->int($raw['line_from'] ?? null),
            'lineTo' => $this->int($raw['line_to'] ?? null),
            'columnFrom' => $this->int($raw['column_from'] ?? null),
            'columnTo' => $this->int($raw['column_to'] ?? null),
            'snippet' => $this->str($raw['snippet'] ?? ''),
            'selectedText' => $selectedText,
            'shortcode' => $this->int($raw['shortcode'] ?? null),
            'errorLevel' => $this->int($raw['error_level'] ?? null),
            'link' => $this->str($raw['link'] ?? ''),
            'isSecurity' => ($raw['is_security'] ?? false) === true,
            'cweIds' => is_array($raw['cwe_ids'] ?? null) ? array_values($raw['cwe_ids']) : [],
            'taintTrace' => $raw['taint_trace'] ?? null,
            'otherReferences' => $raw['other_references'] ?? null,
            'category' => null,
        ];

        $f['fingerprint'] = $this->fingerprint($f);

        return $f;
    }

    /**
     * Normaliza todo el informe y asigna IDs estables.
     * Los hallazgos con el mismo fingerprint se ordenan por (línea, columna)
     * y se numeran, de modo que el ID no depende del orden del JSON.
     *
     * @param  array<int, mixed>  $issues
     * @return array{findings: array<int, array>, skipped: int}
     */
    public function parse(array $issues): array
    {
        $findings = [];
        $skipped = 0;

        foreach ($issues as $raw) {
            if (!is_array($raw)) {
                $skipped++;
                continue;
            }
            $f = $this->normalizeIssue($raw);
            if ($f !== null) {
                $findings[] = $f;
            } else {
                $skipped++;
            }
        }

        // Se agrupan por fingerprint conservando el índice original, para poder
        // reescribir cada hallazgo en su lugar sin depender de array_search.
        $groups = [];
        foreach ($findings as $index => $f) {
            $groups[$f['fingerprint']][] = $index;
        }

        foreach ($groups as $indexes) {
            usort($indexes, function (int $a, int $b) use ($findings): int {
                return ($findings[$a]['lineFrom'] ?? 0) <=> ($findings[$b]['lineFrom'] ?? 0)
                    ?: ($findings[$a]['columnFrom'] ?? 0) <=> ($findings[$b]['columnFrom'] ?? 0);
            });
            foreach ($indexes as $ordinal => $index) {
                $findings[$index]['ordinal'] = $ordinal + 1;
                $findings[$index]['id'] = $findings[$index]['fingerprint'] . '#' . ($ordinal + 1);
            }
        }

        return ['findings' => array_values($findings), 'skipped' => $skipped];
    }

    /**
     * Hash de identidad: NO incluye línea ni columna.
     */
    public function fingerprint(array $f): string
    {
        $key = implode("\x00", [
            $f['type'],
            $f['file'],
            $this->normalizeMessage($f['message']),
            trim($this->str($f['selectedText'])),
        ]);

        return substr(hash('sha1', $key), 0, 16);
    }

    /**
     * Hash del contenido del informe: depende solo del conjunto de IDs.
     */
    public function buildReportKey(array $findings): string
    {
        $ids = array_map(fn (array $f) => $f['id'], $findings);
        sort($ids);

        return substr(hash('sha1', implode("\n", $ids)), 0, 16);
    }

    /** Rutas: se normalizan las barras y se quitan los prefijos "./" y "/". */
    public function normalizePath(string $p): string
    {
        $p = str_replace('\\', '/', $p);
        $p = preg_replace('#^\./#', '', $p) ?? $p;

        return ltrim($p, '/');
    }

    /** Colapsa los espacios en blanco y quita los extremos. */
    public function normalizeMessage(string $m): string
    {
        return trim(preg_replace('/\s+/', ' ', $m) ?? $m);
    }

    private function str(mixed $v): string
    {
        return is_string($v) ? $v : ($v === null ? '' : (string) $v);
    }

    private function int(mixed $v): ?int
    {
        if ($v === null || $v === '' || !is_numeric($v)) {
            return null;
        }

        return (int) $v;
    }
}
