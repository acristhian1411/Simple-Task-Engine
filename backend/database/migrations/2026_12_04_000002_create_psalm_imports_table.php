<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('psalm_imports', function (Blueprint $table) {
            $table->id();
            $table->string('filename', 255);
            $table->unsignedBigInteger('file_size')->default(0);
            // Hash del conjunto de hallazgos del informe (mismo criterio que psalm-revere).
            $table->string('report_key', 32)->index();
            $table->unsignedInteger('total_issues')->default(0);
            $table->unsignedInteger('inserted')->default(0);
            $table->unsignedInteger('updated')->default(0);
            $table->unsignedInteger('unchanged')->default(0);
            $table->unsignedInteger('resolved')->default(0);
            $table->unsignedInteger('skipped')->default(0);
            $table->foreignId('uploaded_by_id')->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('psalm_imports');
    }
};
