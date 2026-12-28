<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Institution extends Model
{
    protected $fillable = [
        'name',
        'address',
        'cellphone',
        'email',
        'rm',
        'facebook',
        'tiktok',
        'whatsapp',
        'instagram',
    ];
}
