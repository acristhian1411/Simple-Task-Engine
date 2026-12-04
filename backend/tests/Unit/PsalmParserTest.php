<?php

namespace Tests\Unit;

use App\Services\Psalm\PsalmParser;
use Tests\TestCase;

class PsalmParserTest extends TestCase
{
    private function parser(): PsalmParser
    {
        return new PsalmParser();
    }

    private function fixture(): array
    {
        return json_decode(file_get_contents(base_path('tests/fixtures/psalm-sample.json')), true);
    }

    /**
     * Los IDs esperados están calculados con el algoritmo de psalm-revere
     * (src/parser/normalize.js). Si ese proyecto cambia su algoritmo, hay que
     * regenerar estos valores.
     */
    public function test_fingerprint_matches_psalm_revere_algorithm(): void
    {
        $parsed = $this->parser()->parse($this->fixture());

        $this->assertSame([
            '4c3a9c0a298248ac#1',   // ClassMustBeFinal, app/Bancard/Bancard.php:7
            '1c13b52cbc5cbc79#1',   // MissingClassConstType, app/Bancard/Bancard.php:9
            'd4c56473f542fd90#1',   // MissingPropertyType, app/Bancard/Bancard.php:10
            '377a8016cd3f7e2b#1',   // MissingPropertyType, app/Bancard/Bancard.php:11
        ], array_column($parsed['findings'], 'id'));
    }

    public function test_id_does_not_change_when_code_moves(): void
    {
        $a = $this->parser()->parse([[
            'type' => 'MissingPropertyType',
            'file_name' => 'app/A.php',
            'message' => 'Property $x does not have a declared type',
            'selected_text' => '$x',
            'line_from' => 10,
            'column_from' => 5,
        ]])['findings'][0]['id'];

        $b = $this->parser()->parse([[
            'type' => 'MissingPropertyType',
            'file_name' => 'app/A.php',
            'message' => 'Property $x does not have a declared type',
            'selected_text' => '$x',
            'line_from' => 250,
            'column_from' => 9,
        ]])['findings'][0]['id'];

        $this->assertSame($a, $b);
    }

    public function test_id_changes_with_type_file_message_or_snippet(): void
    {
        $base = [
            'type' => 'MissingPropertyType',
            'file_name' => 'app/A.php',
            'message' => 'Property $x does not have a declared type',
            'selected_text' => '$x',
            'line_from' => 10,
        ];

        $id = fn (array $overrides) => $this->parser()->parse([array_merge($base, $overrides)])['findings'][0]['id'];

        $original = $id([]);

        $this->assertNotSame($original, $id(['type' => 'OtherType']));
        $this->assertNotSame($original, $id(['file_name' => 'app/B.php']));
        $this->assertNotSame($original, $id(['message' => 'Otro mensaje']));
        $this->assertNotSame($original, $id(['selected_text' => '$y']));
    }

    public function test_ordinal_is_assigned_by_line_and_column_order(): void
    {
        // Tres hallazgos idénticos salvo por su posición: el ordinal ordena por (línea, columna).
        $parsed = $this->parser()->parse([
            ['type' => 'T', 'file_name' => 'a.php', 'message' => 'm', 'selected_text' => 's', 'line_from' => 30, 'column_from' => 1],
            ['type' => 'T', 'file_name' => 'a.php', 'message' => 'm', 'selected_text' => 's', 'line_from' => 10, 'column_from' => 5],
            ['type' => 'T', 'file_name' => 'a.php', 'message' => 'm', 'selected_text' => 's', 'line_from' => 10, 'column_from' => 2],
        ]);

        $byLine = array_column($parsed['findings'], 'lineFrom', 'id');
        $fingerprint = $parsed['findings'][0]['fingerprint'];

        $this->assertSame(3, count($parsed['findings']));
        $this->assertSame(10, $byLine["{$fingerprint}#1"]);
        $this->assertSame(10, $byLine["{$fingerprint}#2"]);
        $this->assertSame(30, $byLine["{$fingerprint}#3"]);

        // #1 va antes que #2: a igual línea, la columna menor va primero.
        $this->assertSame(5, $parsed['findings'][1]['columnFrom']);
        $this->assertSame(2, $parsed['findings'][2]['columnFrom']);
    }

    public function test_ordinal_is_independent_of_json_order(): void
    {
        $issues = [
            ['type' => 'T', 'file_name' => 'a.php', 'message' => 'm', 'selected_text' => 's', 'line_from' => 30],
            ['type' => 'T', 'file_name' => 'a.php', 'message' => 'm', 'selected_text' => 's', 'line_from' => 10],
        ];

        $forward = array_column($this->parser()->parse($issues)['findings'], 'id');
        $reverse = array_column($this->parser()->parse(array_reverse($issues))['findings'], 'id');

        // El ordinal se asigna por posición en el archivo, no por orden del JSON:
        // el conjunto de IDs es el mismo (como en psalm-revere).
        $this->assertEqualsCanonicalizing($forward, $reverse);

        // Y el hallazgo de la línea 10 es siempre el #1.
        $this->assertContains('abfb66751a234bd3#1', $forward);
        $this->assertContains('abfb66751a234bd3#1', $reverse);
    }

    public function test_message_is_whitespace_insensitive(): void
    {
        $a = $this->parser()->parse([[
            'type' => 'T', 'file_name' => 'a.php', 'message' => "Hola  mundo\ndesde Psalm", 'selected_text' => 's',
        ]])['findings'][0]['id'];

        $b = $this->parser()->parse([[
            'type' => 'T', 'file_name' => 'a.php', 'message' => 'Hola mundo desde Psalm', 'selected_text' => 's',
        ]])['findings'][0]['id'];

        $this->assertSame($a, $b);
    }

    public function test_paths_are_normalized(): void
    {
        $parsed = $this->parser()->parse([[
            'type' => 'T', 'file_name' => './app\\Bancard\\Bancard.php', 'message' => 'm', 'selected_text' => 's',
        ]]);

        $this->assertSame('app/Bancard/Bancard.php', $parsed['findings'][0]['file']);
    }

    public function test_absolute_file_path_is_used_as_fallback(): void
    {
        $parsed = $this->parser()->parse([[
            'type' => 'T', 'file_path' => '/var/www/html/app/A.php', 'message' => 'm', 'selected_text' => 's',
        ]]);

        $this->assertSame('var/www/html/app/A.php', $parsed['findings'][0]['file']);
    }

    public function test_invalid_entries_are_skipped(): void
    {
        $parsed = $this->parser()->parse([
            ['type' => 'T', 'file_name' => 'a.php', 'message' => 'm', 'selected_text' => 's'],
            'no soy un objeto',
            null,
            42,
        ]);

        $this->assertCount(1, $parsed['findings']);
        $this->assertSame(3, $parsed['skipped']);
    }

    public function test_report_key_depends_only_on_the_set_of_ids(): void
    {
        $parser = $this->parser();
        $a = $parser->parse($this->fixture());
        $b = $parser->parse(array_reverse($this->fixture()));

        $this->assertSame(
            $parser->buildReportKey($a['findings']),
            $parser->buildReportKey($b['findings'])
        );
    }
}
