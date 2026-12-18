<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('students', function (Blueprint $table) {
            $table->string('tingkat', 3)->nullable()->after('classroom_id')->index();
        });

        $classrooms = DB::table('classrooms')->get(['id', 'tingkat', 'nama_kelas'])->keyBy('id');

        DB::table('students')->orderBy('id')->chunkById(500, function ($students) use ($classrooms) {
            foreach ($students as $student) {
                $classroom = $classrooms->get($student->classroom_id);
                $tingkat = strtoupper(trim((string) ($classroom->tingkat ?? '')));

                if (!in_array($tingkat, ['X', 'XI', 'XII'], true)) {
                    preg_match('/^(XII|XI|X)(?:\s|\-|$)/i', trim((string) ($classroom->nama_kelas ?? '')), $matches);
                    $tingkat = strtoupper($matches[1] ?? '');
                }

                DB::table('students')->where('id', $student->id)->update([
                    'tingkat' => in_array($tingkat, ['X', 'XI', 'XII'], true) ? $tingkat : null,
                ]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('students', function (Blueprint $table) {
            $table->dropIndex(['tingkat']);
            $table->dropColumn('tingkat');
        });
    }
};
