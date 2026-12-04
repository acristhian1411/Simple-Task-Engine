<?php

namespace Tests\Feature;

use App\Models\Bugs;

/**
 * El importador sincroniza los hallazgos del informe con la tabla de bugs.
 */
class PsalmImportTest extends PsalmTestCase
{
    public function test_import_creates_bugs_marked_as_psalm(): void
    {
        $this->actingAsUser();

        $response = $this->postJson('/api/psalm/import', [
            'file' => $this->upload($this->reportJson($this->issues())),
        ]);

        $response->assertCreated();
        $this->assertSame(2, $response->json('data.inserted'));
        $this->assertSame(2, $response->json('data.total'));

        $this->assertSame(2, Bugs::where('is_psalm', true)->count());

        $bug = Bugs::where('psalm_type', 'MissingPropertyType')->firstOrFail();
        $this->assertTrue($bug->is_psalm);
        $this->assertSame('info', $bug->psalm_severity);
        $this->assertSame('missing-types', $bug->psalm_category);
        $this->assertSame('app/Bancard/Bancard.php', $bug->psalm_file);
        $this->assertSame(10, $bug->psalm_line_from);
        $this->assertSame('low', $bug->severity);   // info → low
        $this->assertSame('open', $bug->status);
        $this->assertStringContainsString('MissingPropertyType', $bug->title);
        $this->assertNotNull($bug->psalm_id);
    }

    public function test_security_finding_is_classified_as_security(): void
    {
        $this->actingAsUser();

        $this->postJson('/api/psalm/import', [
            'file' => $this->upload($this->reportJson($this->issues())),
        ])->assertCreated();

        $bug = Bugs::where('psalm_type', 'TaintedInput')->firstOrFail();
        $this->assertSame('security', $bug->psalm_category);
        $this->assertTrue($bug->psalm_is_security);
        $this->assertSame('critical', $bug->severity);   // error → critical
        $this->assertSame([79], $bug->psalm_cwe_ids);
    }

    public function test_reimport_does_not_duplicate_findings(): void
    {
        $this->actingAsUser();

        $this->postJson('/api/psalm/import', [
            'file' => $this->upload($this->reportJson($this->issues())),
        ])->assertCreated();

        $second = $this->postJson('/api/psalm/import', [
            'file' => $this->upload($this->reportJson($this->issues())),
        ])->assertCreated();

        $this->assertSame(0, $second->json('data.inserted'));
        $this->assertSame(0, $second->json('data.updated'));
        $this->assertSame(2, $second->json('data.unchanged'));
        $this->assertSame(2, Bugs::where('is_psalm', true)->count());
    }

    public function test_reimport_updates_changed_severity_and_category(): void
    {
        $this->actingAsUser();

        $this->postJson('/api/psalm/import', [
            'file' => $this->upload($this->reportJson($this->issues())),
        ])->assertCreated();

        // El mismo hallazgo (mismo archivo), pero ahora con otra severidad.
        // El archivo es parte del fingerprint, así que cambiarlo sería otro hallazgo.
        $changed = $this->issues();
        $changed[0]['severity'] = 'error';

        $second = $this->postJson('/api/psalm/import', [
            'file' => $this->upload($this->reportJson($changed)),
        ])->assertCreated();

        $this->assertSame(1, $second->json('data.updated'));
        $this->assertSame(0, $second->json('data.inserted'));

        $bug = Bugs::where('psalm_type', 'MissingPropertyType')->firstOrFail();
        $this->assertSame('error', $bug->psalm_severity);
        $this->assertSame('critical', $bug->severity);
    }

    public function test_a_finding_in_a_different_file_is_a_different_bug(): void
    {
        $this->actingAsUser();

        $this->postJson('/api/psalm/import', [
            'file' => $this->upload($this->reportJson($this->issues())),
        ])->assertCreated();

        // El archivo entra en el fingerprint: el hallazgo es otro, no una actualización.
        $moved = $this->issues();
        $moved[0]['file_name'] = 'app/Otro.php';

        $second = $this->postJson('/api/psalm/import', [
            'file' => $this->upload($this->reportJson($moved)),
        ])->assertCreated();

        $this->assertSame(1, $second->json('data.inserted'));
        $this->assertSame(1, $second->json('data.resolved'));
        $this->assertSame(3, Bugs::where('is_psalm', true)->count());
    }

    public function test_findings_missing_from_new_report_are_marked_resolved_and_never_deleted(): void
    {
        $this->actingAsUser();

        $this->postJson('/api/psalm/import', [
            'file' => $this->upload($this->reportJson($this->issues())),
        ])->assertCreated();

        // El nuevo informe solo trae uno de los dos hallazgos.
        $second = $this->postJson('/api/psalm/import', [
            'file' => $this->upload($this->reportJson([$this->issues()[0]])),
        ])->assertCreated();

        $this->assertSame(1, $second->json('data.resolved'));

        $this->assertSame(2, Bugs::where('is_psalm', true)->count());  // no se borró

        $gone = Bugs::where('psalm_type', 'TaintedInput')->firstOrFail();
        $this->assertSame('resolved', $gone->status);
    }

    public function test_a_finding_that_reappears_is_reopened(): void
    {
        $this->actingAsUser();

        $this->postJson('/api/psalm/import', [
            'file' => $this->upload($this->reportJson($this->issues())),
        ])->assertCreated();

        $this->postJson('/api/psalm/import', [
            'file' => $this->upload($this->reportJson([$this->issues()[0]])),
        ])->assertCreated();

        $this->postJson('/api/psalm/import', [
            'file' => $this->upload($this->reportJson($this->issues())),
        ])->assertCreated();

        $back = Bugs::where('psalm_type', 'TaintedInput')->firstOrFail();
        $this->assertSame('open', $back->status);
    }

    /**
     * Un hallazgo borrado a mano se restaura al reimportar, conservando su id
     * para no perder el vínculo con las tareas.
     */
    public function test_a_deleted_finding_is_restored_with_the_same_id(): void
    {
        $this->actingAsUser();

        $this->postJson('/api/psalm/import', [
            'file' => $this->upload($this->reportJson($this->issues())),
        ])->assertCreated();

        $bug = Bugs::where('psalm_type', 'TaintedInput')->firstOrFail();
        $originalId = $bug->id;
        $bug->delete();

        $this->assertSame(1, Bugs::withTrashed()->where('psalm_id', $bug->psalm_id)->count());

        // Al reimportar, el hallazgo vuelve con el mismo id.
        $this->postJson('/api/psalm/import', [
            'file' => $this->upload($this->reportJson($this->issues())),
        ])->assertCreated();

        $restored = Bugs::where('psalm_id', $bug->psalm_id)->firstOrFail();
        $this->assertSame($originalId, $restored->id);
        $this->assertNull($restored->deleted_at);
        $this->assertSame('open', $restored->status);

        // No se creó un bug nuevo.
        $this->assertSame(2, Bugs::where('is_psalm', true)->count());
    }

    public function test_manual_bugs_are_not_touched_by_import(): void
    {
        $this->actingAsUser();

        Bugs::create([
            'title' => 'Bug manual',
            'description' => 'Lo reporté yo',
            'severity' => 'high',
            'status' => 'in_progress',
            'is_psalm' => false,
        ]);

        $this->postJson('/api/psalm/import', [
            'file' => $this->upload($this->reportJson($this->issues())),
        ])->assertCreated();

        $manual = Bugs::where('title', 'Bug manual')->firstOrFail();
        $this->assertFalse($manual->is_psalm);
        $this->assertSame('in_progress', $manual->status);
        $this->assertNull($manual->psalm_id);
    }

    public function test_import_rejects_an_invalid_json(): void
    {
        $this->actingAsUser();

        $this->postJson('/api/psalm/import', [
            'file' => $this->upload('esto no es json'),
        ])->assertStatus(422)->assertJsonValidationErrors('file');

        $this->assertSame(0, Bugs::where('is_psalm', true)->count());
    }
}
