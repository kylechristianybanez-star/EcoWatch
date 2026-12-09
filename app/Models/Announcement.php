<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Public CGSO notices displayed on the home and announcements pages. */
class Announcement extends Model
{
    public const CATEGORIES = [
        'Schedule Change',
        'Truck Maintenance',
        'Cleanup Drive',
        'General Notice',
    ];

    protected $fillable = ['category', 'title', 'body', 'published_on'];

    protected $casts = ['published_on' => 'date'];
}
