<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BugRecordingsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->rememberToken();
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('bugs', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('recordings', function (Blueprint $table) {
            $table->id();
            $table->string('title', 150)->nullable();
            $table->string('status', 20)->default('completed');
            $table->nullableMorphs('recordable');
            $table->foreignId('recorded_by_id');
            $table->timestamps();
        });
    }

    public function test_recordings_can_be_filtered_by_bug_using_a_short_type(): void
    {
        $userId = DB::table('users')->insertGetId([
            'name' => 'QA',
            'email' => 'qa@example.test',
            'password' => bcrypt('password'),
        ]);
        $bugId = DB::table('bugs')->insertGetId(['title' => 'Bug con video']);
        $otherBugId = DB::table('bugs')->insertGetId(['title' => 'Otro bug']);

        DB::table('recordings')->insert([
            ['title' => 'Del bug', 'recordable_type' => 'App\\Models\\Bugs', 'recordable_id' => $bugId, 'recorded_by_id' => $userId],
            ['title' => 'De otro bug', 'recordable_type' => 'App\\Models\\Bugs', 'recordable_id' => $otherBugId, 'recorded_by_id' => $userId],
            ['title' => 'Sin bug', 'recordable_type' => null, 'recordable_id' => null, 'recorded_by_id' => $userId],
        ]);

        Sanctum::actingAs(User::findOrFail($userId));

        $titles = collect($this->getJson("/api/recordings?recordable_type=bug&recordable_id={$bugId}")
            ->assertOk()
            ->json("data"))
            ->pluck('title')
            ->all();

        $this->assertSame(['Del bug'], $titles);
    }
}
