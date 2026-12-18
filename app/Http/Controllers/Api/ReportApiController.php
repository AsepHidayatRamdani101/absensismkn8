<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\StudentResource;

use App\Models\AttendanceDetail;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\TeacherSubject;

use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReportApiController extends Controller
{
    /** Rekap absensi seluruh siswa pada kelas/mapel yang diampu guru. */
    public function teacherAttendanceRecap(Request $request): JsonResponse
    {
        $teacher = $this->apiTeacher($request);
        $assignments = $this->teacherAssignments($teacher, $request);
        abort_unless($assignments->isNotEmpty(), 404, 'Penugasan guru tidak ditemukan.');

        $start = $request->input('start_date');
        $end = $request->input('end_date');
        if (($start && !$end) || (!$start && $end)) {
            return response()->json(['success' => false, 'message' => 'start_date dan end_date harus diisi bersama.', 'data' => null], 422);
        }
        if ($start && $end) {
            try {
                $start = Carbon::parse($start)->toDateString();
                $end = Carbon::parse($end)->toDateString();
            } catch (\Throwable) {
                return response()->json(['success' => false, 'message' => 'Format tanggal harus YYYY-MM-DD.', 'data' => null], 422);
            }
        }

        $students = Student::query()->whereIn('classroom_id', $assignments->pluck('classroom_id')->unique())
            ->with('classroom:id,nama_kelas')->orderBy('nama_lengkap')->get();
        $details = AttendanceDetail::query()
            ->join('teacher_attendances', 'teacher_attendances.id', '=', 'attendance_details.teacher_attendance_id')
            ->where('teacher_attendances.teacher_id', $teacher->id)
            ->whereIn('teacher_attendances.subject_id', $assignments->pluck('subject_id')->unique())
            ->whereIn('teacher_attendances.classroom_id', $assignments->pluck('classroom_id')->unique())
            ->when($start, fn ($q) => $q->whereBetween('teacher_attendances.tanggal', [$start, $end]))
            ->select('attendance_details.student_id', 'attendance_details.status', 'teacher_attendances.classroom_id', 'teacher_attendances.subject_id')
            ->get()
            ->groupBy('student_id');

        $rows = $students->map(function (Student $student) use ($details) {
            $items = $details->get($student->id, collect());
            $count = fn (array $statuses) => $items->whereIn('status', $statuses)->count();
            $hadir = $count(['Hadir']);
            $dispen = $count(['Dispen']);
            $terlambat = $count(['Terlambat']);
            $total = $items->count();
            return [
                'student_id' => $student->id,
                'nis' => $student->nis,
                'nama' => $student->nama_lengkap,
                'kelas' => $student->classroom?->nama_kelas,
                'tingkat' => $student->tingkat,
                'hadir' => $hadir,
                'dispen' => $dispen,
                'terlambat' => $terlambat,
                'bolos' => $count(['Bolos']),
                'sakit' => $count(['Sakit']),
                'izin' => $count(['Izin']),
                'alpa' => $count(['Alpa', 'Alpha']),
                'total' => $total,
                'persentase_hadir' => $total ? round((($hadir + $dispen + $terlambat) / $total) * 100, 2) : 0,
            ];
        })->values();

        return $this->reportResponse('Rekap absensi guru berhasil dimuat', $rows, [
            'guru_id' => $teacher->id,
            'start_date' => $start,
            'end_date' => $end,
            'summary' => [
                'jumlah_siswa' => $rows->count(),
                'hadir' => (int) $rows->sum('hadir'),
                'dispen' => (int) $rows->sum('dispen'),
                'terlambat' => (int) $rows->sum('terlambat'),
                'bolos' => (int) $rows->sum('bolos'),
                'sakit' => (int) $rows->sum('sakit'),
                'izin' => (int) $rows->sum('izin'),
                'alpa' => (int) $rows->sum('alpa'),
                'total' => (int) $rows->sum('total'),
            ],
            'assignments' => $assignments->map(fn ($a) => ['id' => $a->id, 'kelas' => $a->classroom?->nama_kelas, 'mapel' => $a->subject?->nama_mapel])->values(),
        ]);
    }

    private function apiTeacher(Request $request): Teacher
    {
        $user = $request->user();
        $teacher = Teacher::query()->where('nip', $user?->email)->orWhere('nama_lengkap', $user?->name)->first();
        abort_unless($teacher, 403, 'Akun API tidak terhubung dengan data guru.');
        return $teacher;
    }

    private function teacherAssignments(Teacher $teacher, Request $request)
    {
        return TeacherSubject::query()->with(['classroom:id,nama_kelas', 'subject:id,nama_mapel'])
            ->where('teacher_id', $teacher->id)
            ->when($request->filled('teacher_subject_id'), fn ($q) => $q->whereKey($request->integer('teacher_subject_id')))
            ->when($request->filled('classroom_id'), fn ($q) => $q->where('classroom_id', $request->integer('classroom_id')))
            ->when($request->filled('subject_id'), fn ($q) => $q->where('subject_id', $request->integer('subject_id')))
            ->get();
    }

    private function reportResponse(string $message, $data, array $meta = []): JsonResponse
    {
        return response()->json(['success' => true, 'message' => $message, 'data' => $data, 'meta' => $meta]);
    }
    //----------------------------------
    // LAPORAN HARIAN
    //----------------------------------

    public function daily(): JsonResponse
    {
        $today = Carbon::today();

        return response()->json([
            'success' => true,
            'message' => 'Laporan harian berhasil dimuat',
            'data' => [
                'tanggal' => $today->toDateString(),
                'hadir' => AttendanceDetail::whereDate('created_at', $today)->whereIn('status', ['Hadir', 'Dispen'])->count(),
                'izin' => AttendanceDetail::whereDate('created_at', $today)->where('status', 'Izin')->count(),
                'sakit' => AttendanceDetail::whereDate('created_at', $today)->where('status', 'Sakit')->count(),
                'alpha' => AttendanceDetail::whereDate('created_at', $today)->where('status', 'Alpha')->count(),
                'bolos' => AttendanceDetail::whereDate('created_at', $today)->where('status', 'Bolos')->count(),
            ],
            'meta' => [
                'scope' => 'daily',
            ],

        ]);
    }

    //----------------------------------
    // LAPORAN BULANAN
    //----------------------------------

    public function monthly(): JsonResponse
    {
        $now = now();
        $month = $now->month;
        $year = $now->year;

        return response()->json([
            'success' => true,
            'message' => 'Laporan bulanan berhasil dimuat',
            'data' => [
                'hadir' => AttendanceDetail::whereYear('created_at', $year)->whereMonth('created_at', $month)->whereIn('status', ['Hadir', 'Dispen'])->count(),
                'izin' => AttendanceDetail::whereYear('created_at', $year)->whereMonth('created_at', $month)->where('status', 'Izin')->count(),
                'sakit' => AttendanceDetail::whereYear('created_at', $year)->whereMonth('created_at', $month)->where('status', 'Sakit')->count(),
                'alpha' => AttendanceDetail::whereYear('created_at', $year)->whereMonth('created_at', $month)->where('status', 'Alpha')->count(),
                'bolos' => AttendanceDetail::whereYear('created_at', $year)->whereMonth('created_at', $month)->where('status', 'Bolos')->count(),
            ],
            'meta' => [
                'scope' => 'monthly',
                'year' => $year,
                'month' => $month,
            ],

        ]);
    }

    //----------------------------------
    // LAPORAN PER SISWA
    //----------------------------------

    public function student(Request $request, Student $student): JsonResponse
    {
        $user = $request->user();

        if ($user && method_exists($user, 'hasRole') && $user->hasRole('siswa')) {
            $isOwnRecord = $student->nisn === $user->email || $student->nis === $user->email;
            abort_unless($isOwnRecord, 403, 'Anda tidak memiliki akses ke data siswa ini.');
        }

        return response()->json([
            'success' => true,
            'message' => 'Laporan siswa berhasil dimuat',
            'data' => [
                'student' => new StudentResource($student->loadMissing('classroom.major')),
                'hadir' => AttendanceDetail::where('student_id', $student->id)->whereIn('status', ['Hadir', 'Dispen'])->count(),
                'izin' => AttendanceDetail::where('student_id', $student->id)->where('status', 'Izin')->count(),
                'sakit' => AttendanceDetail::where('student_id', $student->id)->where('status', 'Sakit')->count(),
                'alpha' => AttendanceDetail::where('student_id', $student->id)->where('status', 'Alpha')->count(),
                'bolos' => AttendanceDetail::where('student_id', $student->id)->where('status', 'Bolos')->count(),
            ],
            'meta' => [
                'scope' => 'student',
                'student_id' => $student->id,
            ],

        ]);
    }
}
