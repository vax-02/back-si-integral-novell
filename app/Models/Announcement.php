<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Announcement extends Model
{
    protected $fillable = [
        'user_id',
        'title',
        'category',
        'content',
        'image_path',
        'event_date',
        'location',
        'is_featured',
        'published_at',
        'expires_at',
    ];

    protected $casts = [
        'is_featured' => 'boolean',
        'event_date' => 'date',
        'published_at' => 'datetime',
        'expires_at' => 'date',
    ];

    public function author()
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
