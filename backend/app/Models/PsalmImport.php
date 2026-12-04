<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PsalmImport extends Model
{
    protected $fillable = [
        'filename',
        'file_size',
        'report_key',
        'total_issues',
        'inserted',
        'updated',
        'unchanged',
        'resolved',
        'skipped',
        'uploaded_by_id',
    ];

    public function uploadedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by_id');
    }
}
