<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Classroom extends Model
{
    protected $fillable = ['major_id', 'kode_kelas', 'nama_kelas', 'tingkat', 'rombel'];

    protected static function booted(): void
    {
        static::saved(function (self $classroom): void {
            if ($classroom->wasChanged(['tingkat', 'nama_kelas'])) {
                Student::query()->where('classroom_id', $classroom->id)->update([
                    'tingkat' => Student::resolveTingkat(
                        (string) $classroom->tingkat,
                        (string) $classroom->nama_kelas
                    ),
                ]);
            }
        });
    }

    public function major()
    {
        return $this->belongsTo(Major::class);
    }

    public function students()
    {
        return $this->hasMany(Student::class);
    }

    public function waliKelas()
    {
        return $this->hasOne(Teacher::class, 'wali_classroom_id');
    }

}
