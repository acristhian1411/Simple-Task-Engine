<?php

namespace Tests\Unit;

use App\Services\Psalm\PsalmReportReader;
use Tests\TestCase;

class PsalmReportReaderTest extends TestCase
{
    private function reader(): PsalmReportReader
    {
        return new PsalmReportReader();
    }

    /**
     * Escribe un contenido en un archivo temporal y devuelve la ruta.
     */
    private function tempFile(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 'psalm') . '.json';
        file_put_contents($path, $contents);

        return $path;
    }

    private function readAll(string $contents): array
    {
        $path = $this->tempFile($contents);
        try {
            return iterator_to_array($this->reader()->stream($path), false);
        } finally {
            @unlink($path);
        }
    }

    public function test_reads_a_plain_array(): void
    {
        $issues = $this->readAll('[{"type":"A","line_from":1},{"type":"B","line_from":2}]');

        $this->assertCount(2, $issues);
        $this->assertSame('A', $issues[0]['type']);
        $this->assertSame('B', $issues[1]['type']);
    }

    public function test_reads_the_issues_object_shape(): void
    {
        $issues = $this->readAll('{"issues":[{"type":"A"},{"type":"B"},{"type":"C"}]}');

        $this->assertCount(3, $issues);
        $this->assertSame('A', $issues[0]['type']);
        $this->assertSame('C', $issues[2]['type']);
    }

    public function test_handles_the_bom(): void
    {
        $issues = $this->readAll("\xEF\xBB\xBF" . '[{"type":"A"}]');

        $this->assertCount(1, $issues);
        $this->assertSame('A', $issues[0]['type']);
    }

    public function test_handles_whitespace_before_the_array(): void
    {
        $issues = $this->readAll("\n  \n[{\"type\":\"A\"}]");

        $this->assertCount(1, $issues);
        $this->assertSame('A', $issues[0]['type']);
    }

    public function test_handles_a_brace_inside_a_string(): void
    {
        $issues = $this->readAll('[{"message":"un } dentro del texto","type":"A"},{"type":"B"}]');

        $this->assertCount(2, $issues);
        $this->assertSame('un } dentro del texto', $issues[0]['message']);
        $this->assertSame('B', $issues[1]['type']);
    }

    public function test_handles_escaped_quotes_and_backslashes(): void
    {
        $issues = $this->readAll('[{"message":"dice \\"hola\\" y una barra \\\\","type":"A"},{"type":"B"}]');

        $this->assertCount(2, $issues);
        $this->assertSame('dice "hola" y una barra \\', $issues[0]['message']);
    }

    public function test_handles_nested_objects(): void
    {
        $issues = $this->readAll('[{"outer":{"inner":{"deep":1}},"type":"A"},{"type":"B"}]');

        $this->assertCount(2, $issues);
        $this->assertSame(1, $issues[0]['outer']['inner']['deep']);
    }

    public function test_handles_arrays_inside_an_issue(): void
    {
        $issues = $this->readAll('[{"cwe_ids":[79,80],"type":"A"},{"type":"B"}]');

        $this->assertCount(2, $issues);
        $this->assertSame([79, 80], $issues[0]['cwe_ids']);
    }

    public function test_reads_objects_split_across_blocks(): void
    {
        // Un objeto más grande que el bloque de lectura (64 KB) obliga a
        // concatenar varios bloques.
        $big = str_repeat('x', 100000);
        $issues = $this->readAll('[{"snippet":"' . $big . '","type":"A"},{"type":"B"}]');

        $this->assertCount(2, $issues);
        $this->assertSame($big, $issues[0]['snippet']);
        $this->assertSame('B', $issues[1]['type']);
    }

    public function test_reads_an_empty_array(): void
    {
        $this->assertSame([], $this->readAll('[]'));
    }

    public function test_reads_an_empty_issues_object(): void
    {
        $this->assertSame([], $this->readAll('{"issues":[]}'));
    }

    public function test_a_malformed_element_does_not_stop_the_stream(): void
    {
        // El primer elemento está mal formado: se omite y se sigue con el resto.
        $issues = $this->readAll('[{"type":"A",,},{"type":"B"}]');

        $this->assertCount(1, $issues);
        $this->assertSame('B', $issues[0]['type']);
    }

    public function test_an_unexpected_shape_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->readAll('{"otra_cosa":123}');
    }

    public function test_a_missing_file_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        iterator_to_array($this->reader()->stream('/tmp/no-existe-este-archivo.json'), false);
    }
}
