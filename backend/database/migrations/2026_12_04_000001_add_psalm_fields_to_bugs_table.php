<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bugs', function (Blueprint $table) {
            // Marca los bugs importados de un informe de Psalm, para no mezclarlos con los manuales.
            $table->boolean('is_psalm')->default(false)->index();

            // Identidad estable del hallazgo: hash(tipo|archivo|mensaje|fragmento)#ordinal.
            $table->string('psalm_id', 32)->nullable()->unique();

            $table->string('psalm_type', 150)->nullable()->index();
            $table->string('psalm_severity', 20)->nullable()->index();
            $table->string('psalm_category', 50)->nullable()->index();
            $table->string('psalm_file', 500)->nullable()->index();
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

            // Hash del conjunto de hallazgos del informe: identifica a qué subida pertenece el bug.
            $table->string('psalm_report_key', 32)->nullable()->index();
            $table->timestamp('psalm_first_seen_at')->nullable();
            $table->timestamp('psalm_last_seen_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('bugs', function (Blueprint $table) {
            $table->dropColumn([
                'is_psalm', 'psalm_id', 'psalm_type', 'psalm_severity', 'psalm_category',
                'psalm_file', 'psalm_line_from', 'psalm_line_to', 'psalm_column_from',
                'psalm_column_to', 'psalm_snippet', 'psalm_selected_text', 'psalm_cwe_ids',
                'psalm_taint_trace', 'psalm_link', 'psalm_is_security', 'psalm_report_key',
                'psalm_first_seen_at', 'psalm_last_seen_at',
            ]);
        });
    }
};
