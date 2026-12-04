<?php

namespace Tests\Feature;

use App\Models\Bugs;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Base de los tests del modulo de Psalm.
 *
 * Arma el esquema minimo que necesitan y expone los helpers para generar
 * informes y autenticar al usuario.
 */
abstract class PsalmTestCase extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->rememberToken();
            $table->boolean('is_admin')->default(false);
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('bugs', function (Blueprint $table) {
            $table->id();
            $table->string('title', 150);
            $table->text('description');
            $table->string('severity', 20);
            $table->string('status', 20)->default('open');
            $table->unsignedBigInteger('component_id')->nullable();
            $table->unsignedBigInteger('test_case_id')->nullable();
            $table->unsignedBigInteger('test_step_id')->nullable();
            $table->unsignedBigInteger('reported_by_id')->nullable();
            $table->boolean('is_psalm')->default(false);
            $table->string('psalm_id', 32)->nullable();
            $table->string('psalm_type', 150)->nullable();
            $table->string('psalm_severity', 20)->nullable();
            $table->string('psalm_category', 50)->nullable();
            $table->string('psalm_file', 500)->nullable();
            $table->unsignedInteger('psalm_line_from')->nullable();
            $table->unsignedInteger('psalm_line_to')->nullable();
            $table->unsignedInteger('psalm_column_from')->nullable();
            $table->unsignedInteger('psalm_column_to')->nullable();
            $table->text('psalm_snippet')->nullable();
            $table->text('psalm_selected_text')->nullable();
            $table->json('psalm_cwe_ids')->nullable();
            $table->json('psalm_taint_trace')->nullable();
            $table->string('psalm_link', 500)->nullable();
            $table->boolean('psalm_is_security')->default(false);
            $table->string('psalm_report_key', 32)->nullable();
            $table->timestamp('psalm_first_seen_at')->nullable();
            $table->timestamp('psalm_last_seen_at')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('psalm_imports', function (Blueprint $table) {
            $table->id();
            $table->string('filename', 255);
            $table->unsignedBigInteger('file_size')->default(0);
            $table->string('report_key', 32);
            $table->unsignedInteger('total_issues')->default(0);
            $table->unsignedInteger('inserted')->default(0);
            $table->unsignedInteger('updated')->default(0);
            $table->unsignedInteger('unchanged')->default(0);
            $table->unsignedInteger('resolved')->default(0);
            $table->unsignedInteger('skipped')->default(0);
            $table->unsignedBigInteger('uploaded_by_id')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Crea el usuario y lo autentica.
     */
    protected function actingAsUser(): User
    {
        $user = new User();
        $user->id = 1;
        $user->name = 'QA';
        $user->email = 'qa@example.com';
        $user->password = bcrypt('password');
        $user->save();

        Sanctum::actingAs($user);

        return $user;
    }

    /**
     * Un informe con dos hallazgos: uno de tipo faltante y otro de seguridad.
     *
     * @return array<int, array>
     */
    protected function issues(): array
    {
        return [
            [
                'type' => 'MissingPropertyType',
                'severity' => 'info',
                'message' => 'Property $url does not have a declared type',
                'file_name' => 'app/Bancard/Bancard.php',
                'line_from' => 10,
                'column_from' => 5,
                'snippet' => '  public $url;',
                'selected_text' => '$url',
                'is_security' => false,
                'cwe_ids' => [],
            ],
            [
                'type' => 'TaintedInput',
                'severity' => 'error',
                'message' => 'Tainted text detected in echo',
                'file_name' => 'app/Bancard/Bancard.php',
                'line_from' => 20,
                'snippet' => 'echo $_GET["x"];',
                'selected_text' => '$_GET["x"]',
                'is_security' => true,
                'cwe_ids' => [79],
            ],
        ];
    }

    protected function reportJson(array $issues): string
    {
        return json_encode($issues);
    }

    protected function upload(string $content, string $name = 'report.json')
    {
        return \Illuminate\Http\UploadedFile::fake()->createWithContent($name, $content);
    }

    /**
     * Genera un informe con muchos hallazgos, sin guardarlo en disco.
     */
    protected function largeReport(int $count): string
    {
        $issues = [];
        for ($i = 0; $i < $count; $i++) {
            $issues[] = [
                'type' => 'MissingPropertyType',
                'severity' => ['info', 'warning', 'error'][$i % 3],
                'message' => 'Property $prop' . $i . ' does not have a declared type',
                'file_name' => 'app/Module' . ($i % 50) . '/Class' . $i . '.php',
                'line_from' => ($i % 400) + 1,
                'column_from' => 5,
                'snippet' => '  public $prop' . $i . ';',
                'selected_text' => '$prop' . $i,
                'is_security' => false,
                'cwe_ids' => [],
            ];
        }

        return json_encode($issues);
    }
}
