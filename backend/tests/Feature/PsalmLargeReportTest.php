<?php

namespace Tests\Feature;

use App\Models\Bugs;

/**
 * El import tiene que aguantar informes grandes sin agotar la memoria.
 *
 * Antes de que el informe se leyera por streaming, un informe de 40.000
 * hallazgos mataba el proceso con "Allowed memory size exhausted".
 */
class PsalmLargeReportTest extends PsalmTestCase
{
    public function test_import_handles_a_large_report(): void
    {
        $this->actingAsUser();

        $response = $this->postJson('/api/psalm/import', [
            'file' => $this->upload($this->largeReport(2000), 'big-report.json'),
        ]);

        $response->assertCreated();
        $this->assertSame(2000, $response->json('data.total'));
        $this->assertSame(2000, $response->json('data.inserted'));
        $this->assertSame(0, $response->json('data.skipped'));
        $this->assertSame(2000, Bugs::where('is_psalm', true)->count());
    }

    /**
     * Un informe grande reimportado no crea duplicados.
     */
    public function test_large_report_reimport_is_idempotent(): void
    {
        $this->actingAsUser();

        $report = $this->largeReport(2000);

        $this->postJson('/api/psalm/import', [
            'file' => $this->upload($report, 'big-report.json'),
        ])->assertCreated();

        $second = $this->postJson('/api/psalm/import', [
            'file' => $this->upload($report, 'big-report.json'),
        ])->assertCreated();

        $this->assertSame(0, $second->json('data.inserted'));
        $this->assertSame(0, $second->json('data.updated'));
        $this->assertSame(2000, $second->json('data.unchanged'));
        $this->assertSame(2000, Bugs::where('is_psalm', true)->count());
    }
}
