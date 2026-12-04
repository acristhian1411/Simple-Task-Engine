<?php

namespace App\Services\Psalm;

use Generator;

/**
 * Lee el informe JSON de Psalm sin cargarlo entero en memoria.
 *
 * El informe puede tener decenas de megabytes y decodificarlo con json_decode
 * multiplica el consumo por cinco o más. En vez de eso se recorre el archivo
 * en bloques y se extrae un hallazgo a la vez, así el consumo es constante
 * respecto del tamaño del informe.
 *
 * Acepta el formato habitual (array de hallazgos) o un objeto { "issues": [...] }.
 */
class PsalmReportReader
{
    /** Tamaño del bloque que se lee del archivo. */
    private const CHUNK_SIZE = 65536;

    /**
     * Generador que devuelve los hallazgos de a uno.
     *
     * @return Generator<int, mixed>  Los hallazgos crudos, en el orden del archivo.
     */
    public function stream(string $path): Generator
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new \InvalidArgumentException('No se pudo abrir el informe.');
        }

        try {
            yield from $this->streamFromHandle($handle);
        } finally {
            fclose($handle);
        }
    }

    /**
     * Recorre el contenido de un handle.
     *
     * @param  resource  $handle
     * @return Generator<int, mixed>
     */
    private function streamFromHandle($handle): Generator
    {
        $buffer = '';
        $started = false;
        $inIssues = false;

        while (!feof($handle)) {
            $chunk = fread($handle, self::CHUNK_SIZE);
            if ($chunk === false || $chunk === '') {
                break;
            }
            $buffer .= $chunk;

            // Antes de entrar al array "issues" hay que descartar el prefijo.
            if (!$started) {
                $started = $this->stripPrefix($buffer, $handle, $inIssues);
                if (!$started) {
                    continue;
                }
            }

            while (true) {
                $object = $this->extractObject($buffer, $handle);
                if ($object === null) {
                    break;
                }

                [$buffer, $decoded] = $object;
                yield $decoded;
            }
        }

        // El archivo terminó sin que apareciera el array de hallazgos.
        if (!$started) {
            throw new \InvalidArgumentException(
                'Se esperaba un array de hallazgos (o un objeto con la propiedad "issues") en el JSON.'
            );
        }

        // Al final del archivo puede quedar un objeto sin coma ni cierre.
        $rest = trim($buffer);
        if ($rest !== '' && $rest !== ']' && $rest !== '}') {
            $decoded = json_decode($rest, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                yield $decoded;
            }
        }
    }

    /**
     * Descarta lo que precede al array de hallazgos.
     *
     * Busca el "[" del array plano, o la clave "issues" del objeto.
     * Modifica $buffer y $inIssues por referencia.
     */
    private function stripPrefix(string &$buffer, $handle, bool &$inIssues): bool
    {
        // Se quita el BOM si está al principio.
        if (str_starts_with($buffer, "\xEF\xBB\xBF")) {
            $buffer = substr($buffer, 3);
        }

        if ($inIssues) {
            return true;
        }

        // ¿Es el formato { "issues": [...] }?
        if (preg_match('/"issues"\s*:\s*\[/', $buffer, $m, PREG_OFFSET_CAPTURE) === 1) {
            $pos = $m[0][1] + strlen($m[0][0]);
            $buffer = substr($buffer, $pos);
            $inIssues = true;

            return true;
        }

        // ¿Es el formato array plano? El primer "[" abre el array.
        $bracket = strpos($buffer, '[');
        if ($bracket !== false) {
            $buffer = substr($buffer, $bracket + 1);
            $inIssues = true;

            return true;
        }

        // Si el archivo no tiene ni "[" ni "issues", no es un informe válido.
        // Se espera a tener más datos por si el prefijo está partido.
        if (strlen($buffer) > 4096) {
            throw new \InvalidArgumentException(
                'Se esperaba un array de hallazgos (o un objeto con la propiedad "issues") en el JSON.'
            );
        }

        return false;
    }

    /**
     * Extrae el siguiente objeto completo del buffer.
     *
     * Si el objeto está partido entre bloques, lee más del archivo y devuelve null
     * para que el llamador siga leyendo.
     *
     * @param  resource  $handle
     * @return array{0: string, 1: mixed}|null  [buffer restante, objeto decodificado]
     */
    private function extractObject(string &$buffer, $handle): ?array
    {
        while (true) {
            $start = strpos($buffer, '{');
            if ($start === false) {
                // No hay objetos en el buffer: se descarta lo que no pueda
                // ser el comienzo de uno (por ejemplo el cierre del array).
                $keep = $this->tailThatCanStartObject($buffer);
                $buffer = substr($buffer, $keep);

                return null;
            }

            $end = $this->findObjectEnd($buffer, $start);
            if ($end === null) {
                // El objeto está incompleto: se lee más del archivo.
                $buffer = substr($buffer, $start);
                $chunk = fread($handle, self::CHUNK_SIZE);
                if ($chunk === false || $chunk === '') {
                    // Fin del archivo sin cerrar el objeto.
                    return null;
                }
                $buffer .= $chunk;

                continue;
            }

            $raw = substr($buffer, $start, $end - $start + 1);
            $buffer = substr($buffer, $end + 1);

            $decoded = json_decode($raw, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                // Un elemento mal formado no corta la importación: se omite.
                continue;
            }

            return [$buffer, $decoded];
        }
    }

    /**
     * Devuelve el índice del '}' que cierra el objeto que empieza en $start,
     * o null si todavía está incompleto.
     */
    private function findObjectEnd(string $buffer, int $start): ?int
    {
        $depth = 0;
        $inString = false;
        $escaped = false;
        $length = strlen($buffer);

        for ($i = $start; $i < $length; $i++) {
            $char = $buffer[$i];

            if ($inString) {
                if ($escaped) {
                    $escaped = false;
                } elseif ($char === '\\') {
                    $escaped = true;
                } elseif ($char === '"') {
                    $inString = false;
                }

                continue;
            }

            if ($char === '"') {
                $inString = true;
            } elseif ($char === '{') {
                $depth++;
            } elseif ($char === '}') {
                $depth--;
                if ($depth === 0) {
                    return $i;
                }
            }
        }

        return null;
    }

    /**
     * Devuelve cuántos caracteres del final del buffer hay que conservar:
     * el comienzo de un objeto puede estar partido entre dos bloques.
     */
    private function tailThatCanStartObject(string $buffer): int
    {
        $keep = 0;
        for ($i = strlen($buffer) - 1; $i >= 0 && $i >= strlen($buffer) - 32; $i--) {
            if ($buffer[$i] === '{') {
                $keep = strlen($buffer) - $i;
                break;
            }
        }

        return $keep;
    }
}
