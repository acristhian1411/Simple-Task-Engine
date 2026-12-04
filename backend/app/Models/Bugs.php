<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use OwenIt\Auditing\Contracts\Auditable;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
class Bugs extends Model implements Auditable
{
    use \OwenIt\Auditing\Auditable;
    use SoftDeletes;

    protected $fillable = [
        'title',
        'description',
        'status',
        'severity',
        'component_id',
        'test_case_id',
        'test_step_id',
        'reported_by_id',
        'is_psalm',
        'psalm_id',
        'psalm_type',
        'psalm_severity',
        'psalm_category',
        'psalm_file',
        'psalm_line_from',
        'psalm_line_to',
        'psalm_column_from',
        'psalm_column_to',
        'psalm_snippet',
        'psalm_selected_text',
        'psalm_cwe_ids',
        'psalm_taint_trace',
        'psalm_link',
        'psalm_is_security',
        'psalm_report_key',
        'psalm_first_seen_at',
        'psalm_last_seen_at',
    ];

    protected function casts(): array
    {
        return [
            'is_psalm' => 'boolean',
            'psalm_is_security' => 'boolean',
            'psalm_cwe_ids' => 'array',
            'psalm_taint_trace' => 'array',
            'psalm_first_seen_at' => 'datetime',
            'psalm_last_seen_at' => 'datetime',
        ];
    }

    public function component(): BelongsTo
    {
        return $this->belongsTo(Components::class, 'component_id');
    }

    public function testCase(): BelongsTo
    {
        return $this->belongsTo(TestCases::class, 'test_case_id');
    }

    public function testStep(): BelongsTo
    {
        return $this->belongsTo(TestSteps::class, 'test_step_id');
    }

    public function reportedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reported_by_id');
    }

    public function tasks(): BelongsToMany
    {
        return $this->belongsToMany(Task::class, 'task_bug', 'bug_id', 'task_id')
            ->withPivot('relation_type')
            ->whereNull('tasks.deleted_at');
    }

    public function comments(): MorphMany
    {
        return $this->morphMany(Comments::class, 'commentable');
    }

    public function recordings(): MorphMany
    {
        return $this->morphMany(Recordings::class, 'recordable');
    }

}
