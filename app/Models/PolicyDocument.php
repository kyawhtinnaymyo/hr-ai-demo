<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PolicyDocument extends Model
{
    protected $fillable = [
        'company_id', 'title', 'file_name', 'stored_path', 'visibility', 'effective_date',
        'status', 'extraction', 'extracted_text', 'error', 'uploaded_by', 'indexed_at',
    ];

    protected $casts = [
        'effective_date' => 'date',
        'indexed_at' => 'datetime',
    ];
}
