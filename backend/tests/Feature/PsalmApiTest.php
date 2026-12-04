<?php

namespace Tests\Feature;

use App\Models\Bugs;

/**
 * El listado de bugs distingue los manuales de los importados de Psalm,
 * y los endpoints del modulo devuelven los datos para la vista.
 */
class PsalmApiTest extends PsalmTestCase
{
    public function test_bug_listing_defaults_to_manual_bugs_only(): void
    {
        $this->actingAsUser();

        Bugs::create(['title' => 'Manual', 'description' => 'd', 'severity' => 'low', 'status' => 'open']);

        $this->postJson('/api/psalm/import', [
            'file' => $this->upload($this->reportJson($this->issues())),
        ])->assertCreated();

        $default = $this->getJson('/api/bugs')->assertOk();
        $titles = array_column($default->json('data'), 'title');
        $this->assertContains('Manual', $titles);
        $this->assertCount(1, $titles);

        $psalm = $this->getJson('/api/bugs?source=psalm')->assertOk();
        $this->assertCount(2, $psalm->json('data'));

        $all = $this->getJson('/api/bugs?source=all')->assertOk();
        $this->assertCount(3, $all->json('data'));
    }

    public function test_bug_listing_filters_by_psalm_severity_and_category(): void
    {
        $this->actingAsUser();

        $this->postJson('/api/psalm/import', [
            'file' => $this->upload($this->reportJson($this->issues())),
        ])->assertCreated();

        $errors = $this->getJson('/api/bugs?source=psalm&psalm_severity=error')->assertOk();
        $this->assertCount(1, $errors->json('data'));

        $security = $this->getJson('/api/bugs?source=psalm&psalm_category=security')->assertOk();
        $this->assertCount(1, $security->json('data'));

        $missing = $this->getJson('/api/bugs?source=psalm&psalm_category=docs')->assertOk();
        $this->assertCount(0, $missing->json('data'));
    }

    public function test_the_api_cannot_mark_a_bug_as_psalm(): void
    {
        $this->actingAsUser();

        $bug = Bugs::create([
            'title' => 'Bug manual',
            'description' => 'd',
            'severity' => 'low',
            'status' => 'open',
        ]);

        // Un cliente no puede convertirse en un hallazgo de Psalm ni pisar su identidad.
        $this->putJson("/api/bugs/{$bug->id}", [
            'title' => 'Editado',
            'description' => 'd',
            'severity' => 'low',
            'is_psalm' => true,
            'psalm_id' => '4c3a9c0a298248ac#1',
        ])->assertOk();

        $bug->refresh();
        $this->assertFalse($bug->is_psalm);
        $this->assertNull($bug->psalm_id);
        $this->assertSame('Editado', $bug->title);
    }

    public function test_summary_returns_kpis_and_facets(): void
    {
        $this->actingAsUser();

        $this->postJson('/api/psalm/import', [
            'file' => $this->upload($this->reportJson($this->issues())),
        ])->assertCreated();

        $summary = $this->getJson('/api/psalm/summary')->assertOk();

        $this->assertSame(2, $summary->json('data.kpis.total'));
        $this->assertSame(1, $summary->json('data.kpis.error'));
        $this->assertSame(1, $summary->json('data.kpis.info'));

        $categories = array_column($summary->json('data.facets.category'), 'key');
        $this->assertContains('security', $categories);
        $this->assertContains('missing-types', $categories);

        $files = array_column($summary->json('data.topFiles'), 'key');
        $this->assertContains('app/Bancard/Bancard.php', $files);
    }

    public function test_files_endpoint_lists_files_with_counts(): void
    {
        $this->actingAsUser();

        $this->postJson('/api/psalm/import', [
            'file' => $this->upload($this->reportJson($this->issues())),
        ])->assertCreated();

        $files = $this->getJson('/api/psalm/files')->assertOk();
        $this->assertSame('app/Bancard/Bancard.php', $files->json('data.items.0.file'));
        $this->assertSame(2, $files->json('data.items.0.count'));
    }

    public function test_imports_endpoint_lists_the_history(): void
    {
        $this->actingAsUser();

        $this->postJson('/api/psalm/import', [
            'file' => $this->upload($this->reportJson($this->issues())),
        ])->assertCreated();

        $imports = $this->getJson('/api/psalm/imports')->assertOk();
        $this->assertSame(1, $imports->json('total'));
        $this->assertSame(2, $imports->json('data.0.inserted'));
        $this->assertSame('report.json', $imports->json('data.0.filename'));
    }
}
