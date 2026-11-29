<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AttendanceRecord extends Model
{
    protected $fillable = [
        'user_id',
        'docente_id',
        'biometric_pin',
        'clock_at',
    ];

    protected $casts = [
        'clock_at' => 'datetime',
    ];

    public function docente()
    {
        return $this->belongsTo(Docente::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
