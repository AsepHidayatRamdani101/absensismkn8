<?php

namespace App\Http\Controllers;

use App\Exports\GuruMapelRecapExport;
use App\Exports\GuruWaliKelasRecapExport;
use App\Exports\StudentLeaveReportExport;
use App\Exports\StudentAttendanceReportExport;
use App\Exports\TeacherAgendaReportExport;
use App\Exports\TeacherAttendanceReportExport;
use App\Exports\TeacherAttendanceRecognitionMissingSessionsExport;
use App\Exports\TeacherLeaveReportExport;
use App\Models\AttendanceDetail;
use App\Models\Classroom;
use App\Models\Holiday;
use App\Models\Major;
use App\Models\Student;
use App\Models\StudentLeaveRequest;
use App\Models\Schedule;
use App\Models\Teacher;
use App\Models\TeacherAttendance;
use App\Models\TeacherLeaveRequest;
use App\Models\TeacherSubject;
use App\Support\PklMode;
use App\Support\SchoolCalendar;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\Facades\Excel;

class ReportController extends Controller
{
    private const PDF_EXPORT_MAX_ROWS = 3000;
    private const EXCEL_EXPORT_MAX_ROWS = 20000;

    /** Cache daftar tanggal PJJ (date string => index) per request. */
    private ?array $pjjDates = null;

    /** Cache kunci sesi tugas PJJ "teacher|subject|classroom|date" per request. */
    private ?array $pjjAssignmentSessionKeys = null;

    /** Cache kunci tugas PJJ "teacher_subject_id|date" per request. */
    private ?array $pjjAssignmentTeacherSubjectKeys = null;

    public function teacherAttendanceRecognition(Request $request)
    {
        $baseRows = $this->buildTeacherAttendanceRecognitionQuery($request)->get();

        $rows = $baseRows->map(function (TeacherAttendance $item) {
            return [
                'item' => $item,
                ...$this->buildTeacherAttendanceRecognitionRow($item),
            ];
        });

        $summary = [
            'total_sesi' => (int) $rows->count(),
            'total_diakui' => (int) $rows->sum('recognized_point'),
        ];
        $summary['persentase_diakui'] = $summary['total_sesi'] > 0
            ? round(($summary['total_diakui'] / $summary['total_sesi']) * 100, 2)
            : 0;

        $countUniqueTeachers = static function (Collection $collection): int {
            return $collection
                ->map(fn($row) => (int) ($row['item']->teacher_id ?? 0))
                ->filter(fn($teacherId) => $teacherId > 0)
                ->unique()
                ->count();
        };

        $missingTeacherCards = [
            'absen_siswa_belum' => $countUniqueTeachers($rows->filter(fn($row) => !$row['has_absensi_siswa_oleh_guru'])),
            'agenda_belum' => $countUniqueTeachers($rows->filter(fn($row) => !$row['has_agenda_guru'])),
            'foto_belum' => $countUniqueTeachers($rows->filter(fn($row) => !$row['has_absensi_guru_siswa_kamera'])),
        ];
        $scheduledTeacherData = $this->buildScheduledTeacherDayData($request);
        $scheduledTeacherSummary = [
            'date' => $scheduledTeacherData['date'],
            'total_teachers' => $scheduledTeacherData['rows']->count(),
            'teachers_without_activity' => $scheduledTeacherData['rows']
                ->filter(fn($teacher) => !$teacher['has_any_activity'])
                ->count(),
            'is_holiday' => $scheduledTeacherData['is_holiday'],
            'is_pjj' => SchoolCalendar::isPjj($scheduledTeacherData['date']),
            'holiday_message' => $scheduledTeacherData['is_holiday']
                ? SchoolCalendar::holidayMessage($scheduledTeacherData['date'])
                : null,
        ];

        $teachers = $this->getReportTeachers();
        $majors = $this->getReportMajors();
        $classrooms = $this->getReportClassrooms();

        return view('admin.reports.teacher-attendance-recognition', [
            'rows' => $rows,
            'summary' => $summary,
            'missingTeacherCards' => $missingTeacherCards,
            'scheduledTeacherSummary' => $scheduledTeacherSummary,
            'scheduledTeacherRows' => $scheduledTeacherData['rows'],
            'teachers' => $teachers,
            'majors' => $majors,
            'classrooms' => $classrooms,
            'filters' => $request->all(),
            'periodLabel' => $this->buildPeriodLabel($request),
            'automaticReminderMode' => (bool) config('services.fonnte.reminder_enabled', false),
            'fonnteEnabled' => (bool) config('services.fonnte.enabled', false),
            'fonnteReady' => (bool) config('services.fonnte.enabled', false)
                && trim((string) config('services.fonnte.token', '')) !== '',
            'automaticReminderStatus' => Cache::get('fonnte:reminder:last-run'),
            'manualReminderStatus' => Cache::get('fonnte:reminder:last-manual'),
        ]);
    }

    public function sendTeacherAttendanceRecognitionReminder(Request $request, Schedule $schedule)
    {
        if ((bool) config('services.fonnte.reminder_enabled', false)) {
            return back()->with('wa_notification', [
                'status' => 'warning',
                'message' => 'Mode otomatis sedang aktif; pengiriman manual dinonaktifkan.',
            ]);
        }

        if (!(bool) config('services.fonnte.enabled', false)) {
            return back()->with('wa_notification', [
                'status' => 'error',
                'message' => 'Integrasi WhatsApp Fonnte belum diaktifkan.',
            ]);
        }

        $token = trim((string) config('services.fonnte.token', ''));
        if ($token === '') {
            return back()->with('wa_notification', [
                'status' => 'error',
                'message' => 'Token Fonnte belum diisi.',
            ]);
        }

        if (today()->isWeekend() || SchoolCalendar::isHolidayAt(today(), $schedule->jam_mulai) || $schedule->hari !== [
            1 => 'Senin',
            2 => 'Selasa',
            3 => 'Rabu',
            4 => 'Kamis',
            5 => 'Jumat',
            6 => 'Sabtu',
            7 => 'Minggu',
        ][today()->dayOfWeekIso]) {
            return back()->with('wa_notification', [
                'status' => 'error',
                'message' => 'Pengingat hanya dapat dikirim untuk jadwal hari ini yang bukan hari libur.',
            ]);
        }

        $validated = $request->validate([
            'recipient' => 'required|in:teacher,students',
        ]);

        $schedule->load([
            'teacherSubject.teacher:id,nama_lengkap,no_hp',
            'teacherSubject.subject:id,nama_mapel',
            'teacherSubject.classroom:id,nama_kelas,tingkat',
            'teacherSubject.classroom.students:id,nama_lengkap,classroom_id,jabatan_kelas,no_hp,no_hp_orang_tua',
            'teacherSubject.academicYear:id,is_active',
        ]);
        abort_unless($schedule->teacherSubject?->academicYear?->is_active, 404);
        abort_if(PklMode::excludesClassroomLevel($schedule->teacherSubject?->classroom?->tingkat), 404);

        $attendance = TeacherAttendance::query()
            ->where('schedule_id', $schedule->id)
            ->where('teacher_id', $schedule->teacherSubject->teacher_id)
            ->whereDate('tanggal', today())
            ->withCount('attendanceDetails')
            ->first();
        $teacher = $schedule->teacherSubject->teacher;
        $classroom = $schedule->teacherSubject->classroom;
        $dayLabel = today()->locale('id')->translatedFormat('l, d F Y');
        $schoolName = (string) config('services.fonnte.school_name', 'SMKN 8 GARUT');
        $subjectName = $schedule->teacherSubject->subject->nama_mapel ?? '-';
        $classroomName = $classroom->nama_kelas ?? '-';
        $teacherName = $teacher->nama_lengkap ?? 'Guru';
        $sent = 0;
        $failed = 0;
        $skipped = 0;
        $recipientResults = [];
        $isTeacherPresent = !$attendance || $attendance->kehadiran_guru === 'Hadir';
        $hasStudentAttendance = $attendance
            && $attendance->kehadiran_guru === 'Hadir'
            && (int) $attendance->attendance_details_count > 0;

        if ($validated['recipient'] === 'teacher') {
            if (!$isTeacherPresent) {
                return back()->with('wa_notification', [
                    'status' => 'warning',
                    'message' => 'Pengingat tidak dikirim karena guru tercatat tidak hadir.',
                ]);
            }

            $missing = [];
            if (!$hasStudentAttendance) {
                $missing[] = 'absensi siswa';
            }
            if (!$attendance || $attendance->status !== 'Selesai') {
                $missing[] = 'agenda';
            }

            if ($missing === []) {
                return back()->with('wa_notification', [
                    'status' => 'warning',
                    'message' => 'Tidak ada aktivitas guru yang tertunda pada sesi ini.',
                ]);
            }

            $message = "Assalamu'alaikum Bapak/Ibu {$teacherName},\n"
                . "Pengingat dari {$schoolName} untuk jadwal {$subjectName} ({$classroomName}) pada {$dayLabel}:\n"
                . 'Mohon melengkapi ' . implode(' dan ', $missing)
                . " melalui aplikasi absensi. Terima kasih.\n\nAdmin SiAbsensi";
            $target = $this->normalizeReminderPhone($teacher?->no_hp);

            if ($target === null) {
                $failed++;
                $recipientResults[] = [
                    'name' => 'Bapak/Ibu ' . $teacherName,
                    'status' => 'failed',
                    'message' => 'Nomor WhatsApp guru tidak tersedia atau tidak valid.',
                ];
            } else {
                $result = $this->sendRecognitionWhatsApp($target, $message);
                if ($result['accepted']) {
                    $sent++;
                    $recipientResults[] = [
                        'name' => 'Bapak/Ibu ' . $teacherName,
                        'status' => 'accepted',
                        'message' => 'Permintaan pesan diterima Fonnte.',
                    ];
                } else {
                    $failed++;
                    $recipientResults[] = [
                        'name' => 'Bapak/Ibu ' . $teacherName,
                        'status' => 'failed',
                        'message' => $result['message'],
                    ];
                }
            }
        } else {
            if (SchoolCalendar::isPjj(today())) {
                return back()->with('wa_notification', [
                    'status' => 'warning',
                    'message' => 'Pengingat foto fisik tidak dikirim karena hari ini menggunakan mode belajar PJJ.',
                ]);
            }

            if (!empty($attendance?->foto_guru_path)) {
                return back()->with('wa_notification', [
                    'status' => 'warning',
                    'message' => 'Foto guru sudah dikirim untuk sesi ini; tidak ada pengingat untuk siswa.',
                ]);
            }

            if (!$isTeacherPresent) {
                return back()->with('wa_notification', [
                    'status' => 'warning',
                    'message' => 'Pengingat foto tidak dikirim karena guru tercatat tidak hadir.',
                ]);
            }

            $officers = $classroom->students
                ->filter(fn(Student $student) => $student->canSubmitTeacherAttendance());
            $sentTargets = [];

            foreach ($officers as $student) {
                $target = $this->normalizeReminderPhone($student->no_hp ?: $student->no_hp_orang_tua);
                if ($target === null) {
                    $failed++;
                    $recipientResults[] = [
                        'name' => $student->nama_lengkap,
                        'status' => 'failed',
                        'message' => 'Nomor WhatsApp siswa dan orang tua/wali tidak tersedia atau tidak valid.',
                    ];
                    continue;
                }

                if (isset($sentTargets[$target])) {
                    $skipped++;
                    $recipientResults[] = [
                        'name' => $student->nama_lengkap,
                        'status' => 'skipped',
                        'message' => 'Nomor sama dengan pengurus lain; hanya satu pesan dikirim ke nomor tersebut.',
                    ];
                    continue;
                }
                $sentTargets[$target] = true;

                $message = "Assalamu'alaikum {$student->nama_lengkap},\n"
                    . "Mohon bantu mengirim foto absensi guru {$teacherName} untuk jadwal "
                    . "{$subjectName} ({$classroomName}) pada {$dayLabel} melalui aplikasi. Terima kasih.\n\n"
                    . 'Admin SiAbsensi';

                $result = $this->sendRecognitionWhatsApp($target, $message);
                if ($result['accepted']) {
                    $sent++;
                    $recipientResults[] = [
                        'name' => $student->nama_lengkap,
                        'status' => 'accepted',
                        'message' => 'Permintaan pesan diterima Fonnte.',
                    ];
                } else {
                    $failed++;
                    $recipientResults[] = [
                        'name' => $student->nama_lengkap,
                        'status' => 'failed',
                        'message' => $result['message'],
                    ];
                }
            }

            if ($officers->isEmpty()) {
                $skipped++;
                $recipientResults[] = [
                    'name' => 'Pengurus kelas',
                    'status' => 'skipped',
                    'message' => 'Tidak ditemukan siswa dengan hak mengirim foto absensi guru di kelas ini.',
                ];
            }
        }

        $status = $sent > 0 && $failed === 0 ? 'success' : ($sent > 0 ? 'warning' : 'error');
        $message = "Fonnte menerima/antrekan: {$sent}; gagal: {$failed}; dilewati: {$skipped}.";
        $deliveryNote = 'Status diterima berarti Fonnte menerima permintaan (masuk antrean), bukan konfirmasi pesan sudah diterima atau dibaca di ponsel.';

        Cache::put('fonnte:reminder:last-manual', [
            'at' => now()->toDateTimeString(),
            'sent' => $sent,
            'failed' => $failed,
            'skipped' => $skipped,
            'message' => $message,
            'status' => $status,
            'results' => $recipientResults,
            'delivery_note' => $deliveryNote,
        ], now()->addDays(7));

        return back()->with('wa_notification', [
            'status' => $status,
            'message' => $message,
            'results' => $recipientResults,
            'delivery_note' => $deliveryNote,
        ]);
    }

    public function teacherAttendanceRecognitionScheduledTeachers(Request $request, string $type)
    {
        if (!in_array($type, ['without-activity', 'expected'], true)) {
            abort(404);
        }

        $data = $this->buildScheduledTeacherDayData($request);
        $rows = $type === 'without-activity'
            ? $data['rows']->filter(fn($teacher) => !$teacher['has_any_activity'])->values()
            : $data['rows']->values();

        return view('admin.reports.teacher-attendance-recognition-scheduled-teachers', [
            'title' => $type === 'without-activity'
                ? 'Guru Terjadwal Belum Melakukan Aktivitas Apa Pun'
                : 'Guru Seharusnya Hadir di Kelas',
            'rows' => $rows,
            'date' => $data['date'],
            'isHoliday' => $data['is_holiday'],
            'isPjj' => SchoolCalendar::isPjj($data['date']),
            'type' => $type,
            'automaticReminderMode' => (bool) config('services.fonnte.reminder_enabled', false),
            'fonnteReady' => (bool) config('services.fonnte.enabled', false)
                && trim((string) config('services.fonnte.token', '')) !== '',
        ]);
    }

    public function destroyScheduledTeacherAttendance(Request $request, TeacherAttendance $teacherAttendance)
    {
        $attendanceId = $teacherAttendance->id;
        $photoPath = $teacherAttendance->foto_guru_path;
        $taskPath = $teacherAttendance->tugas_file_path;

        DB::transaction(function () use ($teacherAttendance) {
            $teacherAttendance->delete();
        });

        foreach ([$photoPath, $taskPath] as $path) {
            if ($path && Storage::disk('public')->exists($path)
                && !Storage::disk('public')->delete($path)) {
                Log::warning('File sesi absensi guru gagal dihapus setelah sesi dihapus.', [
                    'teacher_attendance_id' => $attendanceId,
                    'path' => $path,
                ]);
            }
        }

        return redirect()
            ->route('reports.teacher-attendance-recognition.scheduled-teachers', array_merge(
                ['type' => $request->input('type', 'expected')],
                $request->except(['_token', '_method', 'type'])
            ))
            ->with('success', "Sesi absensi guru #{$attendanceId}, detail siswa, dan file terkait berhasil dihapus.");
    }

    public function teacherAttendanceRecognitionMissingTeachers(Request $request, string $type)
    {
        $typeConfig = $this->teacherAttendanceRecognitionTypeConfig();

        if (!isset($typeConfig[$type])) {
            abort(404);
        }

        $baseRows = $this->buildTeacherAttendanceRecognitionQuery($request)->get();

        $rows = $baseRows->map(function (TeacherAttendance $item) {
            return [
                'item' => $item,
                ...$this->buildTeacherAttendanceRecognitionRow($item),
            ];
        });

        $filteredRows = $rows->filter($typeConfig[$type]['predicate'])->values();

        $teacherRows = $filteredRows
            ->groupBy(fn($row) => (int) ($row['item']->teacher_id ?? 0))
            ->map(function (Collection $group) {
                $first = $group->first();
                $teacher = $first['item']->teacher;

                return [
                    'teacher_id' => (int) ($first['item']->teacher_id ?? 0),
                    'teacher_name' => $teacher->nama_lengkap ?? '-',
                    'total_sesi_belum' => (int) $group->count(),
                    'mapel' => $group->map(fn($row) => $row['item']->subject->nama_mapel ?? '-')
                        ->unique()
                        ->values()
                        ->implode(', '),
                    'kelas' => $group->map(fn($row) => $row['item']->classroom->nama_kelas ?? '-')
                        ->unique()
                        ->values()
                        ->implode(', '),
                    'tanggal_terakhir' => $group->map(fn($row) => (string) $row['item']->tanggal)
                        ->filter()
                        ->max(),
                ];
            })
            ->sortByDesc('total_sesi_belum')
            ->values();

        return view('admin.reports.teacher-attendance-recognition-missing-teachers', [
            'title' => $typeConfig[$type]['title'],
            'type' => $type,
            'rows' => $teacherRows,
            'filters' => $request->all(),
            'periodLabel' => $this->buildPeriodLabel($request),
        ]);
    }

    public function teacherAttendanceRecognitionMissingTeacherSessions(Request $request, string $type, Teacher $teacher)
    {
        $payload = $this->buildTeacherAttendanceRecognitionMissingTeacherSessionsPayload($request, $type, $teacher);

        return view('admin.reports.teacher-attendance-recognition-missing-teacher-sessions', [
            ...$payload,
            'filters' => $request->all(),
        ]);
    }

    public function teacherAttendanceRecognitionMissingTeacherSessionsPdf(Request $request, string $type, Teacher $teacher)
    {
        $payload = $this->buildTeacherAttendanceRecognitionMissingTeacherSessionsPayload($request, $type, $teacher);

        if ($response = $this->guardCollectionExportLimit($request, $payload['rows'], 'PDF', self::PDF_EXPORT_MAX_ROWS)) {
            return $response;
        }

        $pdf = Pdf::loadView('admin.reports.pdf.teacher-attendance-recognition-missing-teacher-sessions', $payload)
            ->setPaper('a4', 'landscape');

        return $pdf->download('laporan-sesi-guru-belum-' . $type . '-' . $teacher->id . '.pdf');
    }

    public function teacherAttendanceRecognitionMissingTeacherSessionsExcel(Request $request, string $type, Teacher $teacher)
    {
        $payload = $this->buildTeacherAttendanceRecognitionMissingTeacherSessionsPayload($request, $type, $teacher);

        if ($response = $this->guardCollectionExportLimit($request, $payload['rows'], 'Excel', self::EXCEL_EXPORT_MAX_ROWS)) {
            return $response;
        }

        return Excel::download(
            new TeacherAttendanceRecognitionMissingSessionsExport(
                $payload['rows'],
                $payload['title'],
                $payload['periodLabel'],
                $teacher->nama_lengkap ?? 'Guru'
            ),
            'laporan-sesi-guru-belum-' . $type . '-' . $teacher->id . '.xlsx'
        );
    }

    public function teacherAttendance(Request $request)
    {
        $hasFilter = $this->hasTeacherAttendanceFilter($request);

        $teachers = $this->getReportTeachers();
        $majors = $this->getReportMajors();
        $classrooms = $this->getReportClassrooms();

        return view('admin.reports.teacher-attendance', [
            'hasFilter' => (bool) $hasFilter,
            'teachers' => $teachers,
            'majors' => $majors,
            'classrooms' => $classrooms,
            'filters' => $request->all(),
            'periodLabel' => $this->buildPeriodLabel($request),
        ]);
    }

    public function teacherAttendanceDatatable(Request $request)
    {
        $draw = (int) $request->input('draw', 1);
        $start = max((int) $request->input('start', 0), 0);
        $length = max(min((int) $request->input('length', 10), 100), 10);

        if (!$this->hasTeacherAttendanceFilter($request)) {
            return response()->json([
                'draw' => $draw,
                'recordsTotal' => 0,
                'recordsFiltered' => 0,
                'data' => [],
            ]);
        }

        $query = $this->buildTeacherAttendanceQuery($request);
        $recordsTotal = (clone $query)->count();

        $searchValue = trim((string) data_get($request->input('search', []), 'value', ''));
        if ($searchValue !== '') {
            $query->where(function ($q) use ($searchValue) {
                $q->where('teacher_attendances.status', 'like', "%{$searchValue}%")
                    ->orWhere('teacher_attendances.pertemuan', 'like', "%{$searchValue}%")
                    ->orWhereDate('teacher_attendances.tanggal', $searchValue)
                    ->orWhereHas('teacher', function ($teacherQuery) use ($searchValue) {
                        $teacherQuery->where('nama_lengkap', 'like', "%{$searchValue}%");
                    })
                    ->orWhereHas('subject', function ($subjectQuery) use ($searchValue) {
                        $subjectQuery->where('nama_mapel', 'like', "%{$searchValue}%");
                    })
                    ->orWhereHas('classroom', function ($classroomQuery) use ($searchValue) {
                        $classroomQuery->where('nama_kelas', 'like', "%{$searchValue}%");
                    });
            });
        }

        $recordsFiltered = (clone $query)->count();

        $orderColumnIndex = (int) data_get($request->input('order', []), '0.column', 1);
        $orderDirection = strtolower((string) data_get($request->input('order', []), '0.dir', 'desc')) === 'asc' ? 'asc' : 'desc';
        $columnOrderMap = [
            1 => 'teacher_attendances.tanggal',
            7 => 'teacher_attendances.pertemuan',
            8 => 'teacher_attendances.status',
        ];
        $orderColumn = $columnOrderMap[$orderColumnIndex] ?? 'teacher_attendances.id';

        $rows = $query
            ->reorder()
            ->orderBy($orderColumn, $orderDirection)
            ->orderByDesc('teacher_attendances.id')
            ->skip($start)
            ->take($length)
            ->get();

        $data = $rows->values()->map(function (TeacherAttendance $item, int $index) use ($start) {
            return [
                'no' => $start + $index + 1,
                'tanggal' => (string) ($item->tanggal ?? '-'),
                'guru' => (string) ($item->teacher->nama_lengkap ?? '-'),
                'mapel' => (string) ($item->subject->nama_mapel ?? '-'),
                'jurusan' => (string) ($item->classroom->major->nama_jurusan ?? '-'),
                'kelas' => (string) ($item->classroom->nama_kelas ?? '-'),
                'pertemuan' => (string) ($item->pertemuan ?? '-'),
                'status' => (string) ($item->status ?? '-'),
                'jumlah_siswa_diabsen' => (int) ($item->attendance_details_count ?? 0),
            ];
        })->all();

        return response()->json([
            'draw' => $draw,
            'recordsTotal' => $recordsTotal,
            'recordsFiltered' => $recordsFiltered,
            'data' => $data,
        ]);
    }

    public function studentAttendance(Request $request)
    {
        $hasFilter = $this->hasStudentAttendanceFilter($request);

        $teachers = $this->getReportTeachers();
        $students = $this->getReportStudents();
        $majors = $this->getReportMajors();
        $classrooms = $this->getReportClassrooms();

        return view('admin.reports.student-attendance', [
            'hasFilter' => (bool) $hasFilter,
            'teachers' => $teachers,
            'students' => $students,
            'majors' => $majors,
            'classrooms' => $classrooms,
            'filters' => $request->all(),
            'periodLabel' => $this->buildPeriodLabel($request),
            'routePrefix' => $request->routeIs('kesiswaan.*') ? 'kesiswaan.reports' : 'reports',
        ]);
    }

    public function studentAttendanceDatatable(Request $request)
    {
        $draw = (int) $request->input('draw', 1);
        $start = max((int) $request->input('start', 0), 0);
        $length = max(min((int) $request->input('length', 10), 100), 10);

        if (!$this->hasStudentAttendanceFilter($request)) {
            return response()->json([
                'draw' => $draw,
                'recordsTotal' => 0,
                'recordsFiltered' => 0,
                'data' => [],
            ]);
        }

        $query = $this->buildStudentAttendanceQuery($request);
        $recordsTotal = (clone $query)->count();

        $searchValue = trim((string) data_get($request->input('search', []), 'value', ''));
        if ($searchValue !== '') {
            $query->where(function ($q) use ($searchValue) {
                $q->where('attendance_details.status', 'like', "%{$searchValue}%")
                    ->orWhere('attendance_details.jam_absen', 'like', "%{$searchValue}%")
                    ->orWhere('attendance_details.keterangan', 'like', "%{$searchValue}%")
                    ->orWhereHas('student', function ($studentQuery) use ($searchValue) {
                        $studentQuery->where('nama_lengkap', 'like', "%{$searchValue}%");
                    })
                    ->orWhereHas('teacherAttendance.teacher', function ($teacherQuery) use ($searchValue) {
                        $teacherQuery->where('nama_lengkap', 'like', "%{$searchValue}%");
                    })
                    ->orWhereHas('teacherAttendance.subject', function ($subjectQuery) use ($searchValue) {
                        $subjectQuery->where('nama_mapel', 'like', "%{$searchValue}%");
                    })
                    ->orWhereHas('student.classroom', function ($classroomQuery) use ($searchValue) {
                        $classroomQuery->where('nama_kelas', 'like', "%{$searchValue}%");
                    });
            });
        }

        $recordsFiltered = (clone $query)->count();

        $rows = $query
            ->skip($start)
            ->take($length)
            ->get();

        $data = $rows->values()->map(function (AttendanceDetail $item, int $index) use ($start) {
            return [
                'no' => $start + $index + 1,
                'tanggal' => (string) ($item->teacherAttendance->tanggal ?? '-'),
                'guru' => (string) ($item->teacherAttendance->teacher->nama_lengkap ?? '-'),
                'siswa' => (string) ($item->student->nama_lengkap ?? '-'),
                'mapel' => (string) ($item->teacherAttendance->subject->nama_mapel ?? '-'),
                'jurusan' => (string) ($item->student->classroom->major->nama_jurusan ?? '-'),
                'kelas' => (string) ($item->student->classroom->nama_kelas ?? '-'),
                'status' => (string) ($item->status ?? '-'),
                'jam_absen' => (string) ($item->jam_absen ?? '-'),
                'keterangan' => (string) ($item->keterangan ?? '-'),
            ];
        })->all();

        return response()->json([
            'draw' => $draw,
            'recordsTotal' => $recordsTotal,
            'recordsFiltered' => $recordsFiltered,
            'data' => $data,
        ]);
    }

    public function guruWaliKelasRecap(Request $request)
    {
        $user = auth()->user();

        $teacher = Teacher::with('waliClassroom.major')
            ->where('nip', $user->email)
            ->orWhere('nama_lengkap', $user->name)
            ->first();

        if (!$teacher || !$teacher->is_wali_kelas || !$teacher->wali_classroom_id) {
            abort(403);
        }

        $payload = $this->buildGuruWaliKelasRecapPayload($teacher, $request);

        return view('guru.rekap_siswa_wali_kelas.index', $payload);
    }

    public function guruWaliKelasRecapPdf(Request $request)
    {
        $user = auth()->user();

        $teacher = Teacher::with('waliClassroom.major')
            ->where('nip', $user->email)
            ->orWhere('nama_lengkap', $user->name)
            ->first();

        if (!$teacher || !$teacher->is_wali_kelas || !$teacher->wali_classroom_id) {
            abort(403);
        }

        $payload = $this->buildGuruWaliKelasRecapPayload($teacher, $request);

        if ($response = $this->guardCollectionExportLimit($request, $payload['rows'], 'PDF', self::PDF_EXPORT_MAX_ROWS)) {
            return $response;
        }

        $pdf = Pdf::loadView('guru.reports.pdf.wali-kelas-recap', $payload)
            ->setPaper('a4', 'landscape');

        return $pdf->download('rekap-siswa-wali-kelas.pdf');
    }

    public function guruWaliKelasRecapExcel(Request $request)
    {
        $user = auth()->user();

        $teacher = Teacher::with('waliClassroom.major')
            ->where('nip', $user->email)
            ->orWhere('nama_lengkap', $user->name)
            ->first();

        if (!$teacher || !$teacher->is_wali_kelas || !$teacher->wali_classroom_id) {
            abort(403);
        }

        $payload = $this->buildGuruWaliKelasRecapPayload($teacher, $request);

        if ($response = $this->guardCollectionExportLimit($request, $payload['rows'], 'Excel', self::EXCEL_EXPORT_MAX_ROWS)) {
            return $response;
        }

        return Excel::download(
            new GuruWaliKelasRecapExport($payload['rows'], $payload['totals'], $payload['periodLabel'], $teacher, $teacher->waliClassroom),
            'rekap-siswa-wali-kelas.xlsx'
        );
    }

    public function guruWaliKelasRecapDetail(Request $request, Student $student)
    {
        $user = auth()->user();

        $teacher = Teacher::with('waliClassroom.major')
            ->where('nip', $user->email)
            ->orWhere('nama_lengkap', $user->name)
            ->first();

        if (!$teacher || !$teacher->is_wali_kelas || !$teacher->wali_classroom_id) {
            abort(403);
        }

        // Verify student belongs to teacher's wali class
        if ($student->classroom_id !== $teacher->wali_classroom_id) {
            abort(403);
        }

        [$startDate, $endDate] = $this->resolveDateRange($request);

        // Get all attendance details for this student in the period
        $attendanceQuery = AttendanceDetail::query()
            ->with(['teacherAttendance.subject', 'teacherAttendance.teacher'])
            ->where('student_id', $student->id)
            ->join('teacher_attendances', 'teacher_attendances.id', '=', 'attendance_details.teacher_attendance_id')
            ->orderByDesc('teacher_attendances.tanggal')
            ->orderByDesc('attendance_details.id');

        if ($startDate && $endDate) {
            $attendanceQuery->whereBetween('teacher_attendances.tanggal', [$startDate, $endDate]);
        }

        $attendances = $attendanceQuery
            ->select('attendance_details.*')
            ->get();

        return response()->json([
            'success' => true,
            'student' => [
                'nama' => $student->nama_lengkap,
                'nis' => $student->nis,
                'nisn' => $student->nisn,
            ],
            'attendances' => $attendances->map(function ($attendance) {
                return [
                    'tanggal' => $attendance->teacherAttendance->tanggal->format('Y-m-d'),
                    'hari' => $attendance->teacherAttendance->tanggal->isoFormat('DDDD'),
                    'mapel' => $attendance->teacherAttendance->subject->nama_mapel ?? '-',
                    'guru' => $attendance->teacherAttendance->teacher->nama_lengkap ?? '-',
                    'status' => $attendance->status,
                    'keterangan' => $attendance->keterangan ?? '-',
                ];
            }),
            'period' => $this->buildPeriodLabel($request),
        ]);
    }

    private function buildGuruWaliKelasRecapPayload(Teacher $teacher, Request $request): array
    {
        $teacher->loadMissing('waliClassroom.major');

        [$startDate, $endDate] = $this->resolveDateRange($request);

        $students = Student::query()
            ->where('classroom_id', $teacher->wali_classroom_id)
            ->orderBy('nama_lengkap')
            ->get();

        // Get all attendance details for the period
        $attendanceQuery = AttendanceDetail::query()
            ->join('teacher_attendances', 'teacher_attendances.id', '=', 'attendance_details.teacher_attendance_id')
            ->select('attendance_details.student_id', 'attendance_details.status', 'teacher_attendances.tanggal')
            ->whereIn('attendance_details.student_id', $students->pluck('id'));

        if ($startDate && $endDate) {
            $attendanceQuery->whereBetween('teacher_attendances.tanggal', [$startDate, $endDate]);
        }

        $attendances = $attendanceQuery->get();
        $attendancesByStudent = $attendances->groupBy('student_id');

        // Build rows with daily average calculation
        $rows = $students->map(function (Student $student) use ($attendancesByStudent) {
            $studentAttendances = $attendancesByStudent->get($student->id, collect());

            if ($studentAttendances->isEmpty()) {
                return [
                    'student' => $student,
                    'hadir' => 0,
                    'dispen' => 0,
                    'terlambat' => 0,
                    'bolos' => 0,
                    'sakit' => 0,
                    'izin' => 0,
                    'alpa' => 0,
                    'total' => 0,
                    'persen_hadir' => 0,
                ];
            }

            // Group by date to calculate daily averages
            $attendancesByDate = $studentAttendances->groupBy('tanggal');
            $dailyAverages = [];
            $allStatuses = [];

            foreach ($attendancesByDate as $date => $dateAttendances) {
                $totalSubjects = $dateAttendances->count();
                $score = 0;

                foreach ($dateAttendances as $attendance) {
                    // Hadir, Terlambat, and Dispen count as present.
                    if (in_array($attendance['status'], ['Hadir', 'Terlambat', 'Dispen'], true)) {
                        $score += 1;
                    }

                    // Accumulate all statuses for counting
                    $status = $attendance['status'];
                    if (!isset($allStatuses[$status])) {
                        $allStatuses[$status] = 0;
                    }
                    $allStatuses[$status] += 1;
                }

                // Daily average for this date
                $dailyAverages[] = $score / $totalSubjects;
            }

            // Calculate totals from daily averages
            $totalAveraged = array_sum($dailyAverages);
            $hadir = (int) ($allStatuses['Hadir'] ?? 0) + (int) ($allStatuses['Dispen'] ?? 0);
            $dispen = (int) ($allStatuses['Dispen'] ?? 0);
            $terlambat = isset($allStatuses['Terlambat']) ? (int) $allStatuses['Terlambat'] : 0;
            $bolos = (int) ($allStatuses['Bolos'] ?? 0);
            $sakit = isset($allStatuses['Sakit']) ? (int) $allStatuses['Sakit'] : 0;
            $izin = isset($allStatuses['Izin']) ? (int) $allStatuses['Izin'] : 0;
            $alpa = isset($allStatuses['Alpa']) || isset($allStatuses['Alpha']) ?
                ((int) ($allStatuses['Alpa'] ?? 0) + (int) ($allStatuses['Alpha'] ?? 0)) : 0;

            $totalRecords = (int) $studentAttendances->count();
            $persenHadir = $totalRecords > 0 ? round((($hadir + $terlambat) / $totalRecords) * 100, 2) : 0;

            return [
                'student' => $student,
                'hadir' => round($totalAveraged, 2),
                'dispen' => $dispen,
                'terlambat' => $terlambat,
                'bolos' => $bolos,
                'sakit' => $sakit,
                'izin' => $izin,
                'alpa' => $alpa,
                'total' => round($totalAveraged, 2),
                'persen_hadir' => $persenHadir,
            ];
        });

        $totals = [
            'hadir' => round($rows->sum('hadir'), 2),
            'dispen' => (int) $rows->sum('dispen'),
            'terlambat' => (int) $rows->sum('terlambat'),
            'bolos' => (int) $rows->sum('bolos'),
            'sakit' => (int) $rows->sum('sakit'),
            'izin' => (int) $rows->sum('izin'),
            'alpa' => (int) $rows->sum('alpa'),
            'total' => round($rows->sum('total'), 2),
        ];

        return [
            'teacher' => $teacher,
            'classroom' => $teacher->waliClassroom,
            'rows' => $rows,
            'totals' => $totals,
            'filters' => $request->all(),
            'periodLabel' => $this->buildPeriodLabel($request),
        ];
    }

    public function guruMapelRecap(Request $request)
    {
        $user = auth()->user();

        $teacher = Teacher::query()
            ->where('nip', $user->email)
            ->orWhere('nama_lengkap', $user->name)
            ->first();

        if (!$teacher) {
            return redirect()->route('guru.dashboard')->with('error', 'Data guru tidak ditemukan untuk akun ini.');
        }

        $payload = $this->buildGuruMapelRecapPayload($teacher, $request);

        return view('guru.rekap_guru_mapel.index', $payload);
    }

    public function guruMapelRecapPdf(Request $request)
    {
        $user = auth()->user();

        $teacher = Teacher::query()
            ->where('nip', $user->email)
            ->orWhere('nama_lengkap', $user->name)
            ->first();

        if (!$teacher) {
            abort(403);
        }

        $payload = $this->buildGuruMapelRecapPayload($teacher, $request);

        if ($response = $this->guardCollectionExportLimit($request, $payload['rows'], 'PDF', self::PDF_EXPORT_MAX_ROWS)) {
            return $response;
        }

        $pdf = Pdf::loadView('guru.reports.pdf.mapel-recap', $payload)
            ->setPaper('a4', 'landscape');

        return $pdf->download('rekap-guru-mapel.pdf');
    }

    public function guruMapelRecapExcel(Request $request)
    {
        $user = auth()->user();

        $teacher = Teacher::query()
            ->where('nip', $user->email)
            ->orWhere('nama_lengkap', $user->name)
            ->first();

        if (!$teacher) {
            abort(403);
        }

        $payload = $this->buildGuruMapelRecapPayload($teacher, $request);

        if ($response = $this->guardCollectionExportLimit($request, $payload['rows'], 'Excel', self::EXCEL_EXPORT_MAX_ROWS)) {
            return $response;
        }

        return Excel::download(
            new GuruMapelRecapExport($payload['rows'], $payload['totals'], $payload['periodLabel'], $teacher),
            'rekap-guru-mapel.xlsx'
        );
    }

    private function buildGuruMapelRecapPayload(Teacher $teacher, Request $request): array
    {

        $teacherSubjects = TeacherSubject::query()
            ->with(['subject', 'classroom'])
            ->where('teacher_id', $teacher->id)
            ->get();

        $subjectOptions = $teacherSubjects
            ->map(fn($item) => $item->subject)
            ->filter()
            ->unique('id')
            ->sortBy('nama_mapel')
            ->values();

        $classroomOptions = $teacherSubjects
            ->map(fn($item) => $item->classroom)
            ->filter()
            ->unique('id')
            ->sortBy('nama_kelas')
            ->values();

        $allowedSubjectIds = $subjectOptions->pluck('id')->map(fn($id) => (int) $id)->values()->all();
        $allowedClassroomIds = $classroomOptions->pluck('id')->map(fn($id) => (int) $id)->values()->all();

        $selectedSubjectId = $request->filled('subject_id') ? (int) $request->subject_id : null;
        $selectedClassroomId = $request->filled('classroom_id') ? (int) $request->classroom_id : null;

        if ($selectedSubjectId !== null && !in_array($selectedSubjectId, $allowedSubjectIds, true)) {
            $selectedSubjectId = null;
        }

        if ($selectedClassroomId !== null && !in_array($selectedClassroomId, $allowedClassroomIds, true)) {
            $selectedClassroomId = null;
        }

        [$startDate, $endDate] = $this->resolveDateRange($request);

        // Rekap guru harus tetap menampilkan seluruh siswa pada kelas yang dipilih,
        // termasuk siswa yang belum memiliki detail absensi pada periode tersebut.
        $studentsQuery = Student::query()->with('classroom')->orderBy('nama_lengkap');
        if ($selectedClassroomId !== null) {
            $studentsQuery->where('classroom_id', $selectedClassroomId);
        } else {
            $studentsQuery->whereIn('classroom_id', $allowedClassroomIds);
        }
        $students = $studentsQuery->get();

        $details = AttendanceDetail::query()
            ->join('teacher_attendances', 'teacher_attendances.id', '=', 'attendance_details.teacher_attendance_id')
            ->where('teacher_attendances.teacher_id', $teacher->id)
            ->whereIn('attendance_details.student_id', $students->pluck('id'))
            ->when($startDate && $endDate, fn ($query) => $query->whereBetween('teacher_attendances.tanggal', [$startDate, $endDate]))
            ->when($selectedSubjectId !== null, fn ($query) => $query->where('teacher_attendances.subject_id', $selectedSubjectId))
            ->when($selectedClassroomId !== null, fn ($query) => $query->where('teacher_attendances.classroom_id', $selectedClassroomId))
            ->select('attendance_details.student_id', 'attendance_details.status')
            ->get()
            ->groupBy('student_id');

        $statusCounts = fn ($items, array $statuses) => $items->whereIn('status', $statuses)->count();
        $rows = $students->map(function (Student $student) use ($details, $statusCounts) {
            $items = $details->get($student->id, collect());
            $hadir = $statusCounts($items, ['Hadir']);
            $dispen = $statusCounts($items, ['Dispen']);
            $terlambat = $statusCounts($items, ['Terlambat']);
            $total = $items->count();
            $present = $hadir + $dispen + $terlambat;

            return [
                'student' => $student,
                'classroom' => $student->classroom?->nama_kelas ?? '-',
                'hadir' => $hadir,
                'dispen' => $dispen,
                'terlambat' => $terlambat,
                'bolos' => $statusCounts($items, ['Bolos']),
                'sakit' => $statusCounts($items, ['Sakit']),
                'izin' => $statusCounts($items, ['Izin']),
                'alpa' => $statusCounts($items, ['Alpa', 'Alpha']),
                'total' => $total,
                'persen_hadir' => $total > 0 ? round(($present / $total) * 100, 2) : 0,
            ];
        });

        $totals = [
            'hadir' => (int) $rows->sum('hadir'),
            'dispen' => (int) $rows->sum('dispen'),
            'terlambat' => (int) $rows->sum('terlambat'),
            'bolos' => (int) $rows->sum('bolos'),
            'sakit' => (int) $rows->sum('sakit'),
            'izin' => (int) $rows->sum('izin'),
            'alpa' => (int) $rows->sum('alpa'),
            'total' => (int) $rows->sum('total'),
        ];

        return [
            'teacher' => $teacher,
            'rows' => $rows,
            'totals' => $totals,
            'filters' => [
                ...$request->all(),
                'subject_id' => $selectedSubjectId,
                'classroom_id' => $selectedClassroomId,
            ],
            'periodLabel' => $this->buildPeriodLabel($request),
            'subjectOptions' => $subjectOptions,
            'classroomOptions' => $classroomOptions,
            'showSubjectFilter' => $subjectOptions->count() > 1,
            'showClassroomFilter' => $classroomOptions->count() > 1,
        ];
    }

    public function teacherAttendancePdf(Request $request)
    {
        $query = $this->buildTeacherAttendanceQuery($request);

        if ($response = $this->guardQueryExportLimit($request, $query, 'PDF', self::PDF_EXPORT_MAX_ROWS)) {
            return $response;
        }

        $rows = $query->get();

        $pdf = Pdf::loadView('admin.reports.pdf.teacher-attendance', [
            'rows' => $rows,
            'filters' => $request->all(),
            'periodLabel' => $this->buildPeriodLabel($request),
        ])->setPaper('a4', 'landscape');

        return $pdf->download('laporan-absensi-guru.pdf');
    }

    public function teacherAttendanceExcel(Request $request)
    {
        $query = $this->buildTeacherAttendanceQuery($request);

        if ($response = $this->guardQueryExportLimit($request, $query, 'Excel', self::EXCEL_EXPORT_MAX_ROWS)) {
            return $response;
        }

        $rows = $query->get();

        return Excel::download(
            new TeacherAttendanceReportExport($rows, $request->all(), $this->buildPeriodLabel($request)),
            'laporan-absensi-guru.xlsx'
        );
    }

    public function studentAttendancePdf(Request $request)
    {
        $query = $this->buildStudentAttendanceQuery($request);

        if ($response = $this->guardQueryExportLimit($request, $query, 'PDF', self::PDF_EXPORT_MAX_ROWS)) {
            return $response;
        }

        $rows = $query->get();

        $pdf = Pdf::loadView('admin.reports.pdf.student-attendance', [
            'rows' => $rows,
            'filters' => $request->all(),
            'periodLabel' => $this->buildPeriodLabel($request),
        ])->setPaper('a4', 'landscape');

        return $pdf->download('laporan-absensi-siswa.pdf');
    }

    public function studentAttendanceExcel(Request $request)
    {
        $query = $this->buildStudentAttendanceQuery($request);

        if ($response = $this->guardQueryExportLimit($request, $query, 'Excel', self::EXCEL_EXPORT_MAX_ROWS)) {
            return $response;
        }

        $rows = $query->get();

        return Excel::download(
            new StudentAttendanceReportExport($rows, $request->all(), $this->buildPeriodLabel($request)),
            'laporan-absensi-siswa.xlsx'
        );
    }

    public function teacherAgenda(Request $request)
    {
        $teachers = $this->getReportTeachers();
        $majors = $this->getReportMajors();
        $classrooms = $this->getReportClassrooms();

        return view('admin.reports.teacher-agenda', [
            'teachers' => $teachers,
            'majors' => $majors,
            'classrooms' => $classrooms,
            'filters' => $request->all(),
            'periodLabel' => $this->buildPeriodLabel($request),
        ]);
    }

    public function teacherAgendaDatatable(Request $request)
    {
        $draw = (int) $request->input('draw', 1);
        $start = max((int) $request->input('start', 0), 0);
        $length = max(min((int) $request->input('length', 10), 100), 10);

        $query = $this->buildTeacherAgendaQuery($request);
        $recordsTotal = (clone $query)->count();

        $searchValue = trim((string) data_get($request->input('search', []), 'value', ''));
        if ($searchValue !== '') {
            $query->where(function ($q) use ($searchValue) {
                $q->where('teacher_attendances.status', 'like', "%{$searchValue}%")
                    ->orWhere('teacher_attendances.kehadiran_guru', 'like', "%{$searchValue}%")
                    ->orWhere('teacher_attendances.materi_pembelajaran', 'like', "%{$searchValue}%")
                    ->orWhere('teacher_attendances.tugas_deskripsi', 'like', "%{$searchValue}%")
                    ->orWhereDate('teacher_attendances.tanggal', $searchValue)
                    ->orWhereHas('teacher', function ($teacherQuery) use ($searchValue) {
                        $teacherQuery->where('nama_lengkap', 'like', "%{$searchValue}%");
                    })
                    ->orWhereHas('subject', function ($subjectQuery) use ($searchValue) {
                        $subjectQuery->where('nama_mapel', 'like', "%{$searchValue}%");
                    })
                    ->orWhereHas('classroom', function ($classroomQuery) use ($searchValue) {
                        $classroomQuery->where('nama_kelas', 'like', "%{$searchValue}%");
                    });
            });
        }

        $recordsFiltered = (clone $query)->count();

        $orderColumnIndex = (int) data_get($request->input('order', []), '0.column', 1);
        $orderDirection = strtolower((string) data_get($request->input('order', []), '0.dir', 'desc')) === 'asc' ? 'asc' : 'desc';
        $columnOrderMap = [
            1 => 'teacher_attendances.tanggal',
            7 => 'teacher_attendances.kehadiran_guru',
            9 => 'teacher_attendances.status',
        ];
        $orderColumn = $columnOrderMap[$orderColumnIndex] ?? 'teacher_attendances.id';

        $rows = $query
            ->reorder()
            ->orderBy($orderColumn, $orderDirection)
            ->orderByDesc('teacher_attendances.id')
            ->skip($start)
            ->take($length)
            ->get();

        $data = $rows->values()->map(function (TeacherAttendance $item, int $index) use ($start) {
            $tugas = '-';

            if (!empty($item->tugas_file_path)) {
                $tugas = 'Ada File';
            } elseif (!empty($item->tugas_deskripsi)) {
                $tugas = \Illuminate\Support\Str::limit($item->tugas_deskripsi, 40);
            }

            return [
                'no' => $start + $index + 1,
                'tanggal' => (string) ($item->tanggal ?? '-'),
                'guru' => (string) ($item->teacher->nama_lengkap ?? '-'),
                'mapel' => (string) ($item->subject->nama_mapel ?? '-'),
                'kelas' => (string) ($item->classroom->nama_kelas ?? '-'),
                'materi' => (string) ($item->materi_pembelajaran ?? '-'),
                'kehadiran_guru' => (string) ($item->kehadiran_guru ?? 'Hadir'),
                'tugas' => $tugas,
                'status' => (string) ($item->status ?? '-'),
            ];
        })->all();

        return response()->json([
            'draw' => $draw,
            'recordsTotal' => $recordsTotal,
            'recordsFiltered' => $recordsFiltered,
            'data' => $data,
        ]);
    }

    public function teacherAgendaPdf(Request $request)
    {
        $query = $this->buildTeacherAgendaQuery($request);

        if ($response = $this->guardQueryExportLimit($request, $query, 'PDF', self::PDF_EXPORT_MAX_ROWS)) {
            return $response;
        }

        $rows = $query->get();

        $pdf = Pdf::loadView('admin.reports.pdf.teacher-agenda', [
            'rows' => $rows,
            'filters' => $request->all(),
            'periodLabel' => $this->buildPeriodLabel($request),
        ])->setPaper('a4', 'landscape');

        return $pdf->download('laporan-agenda-guru.pdf');
    }

    public function teacherAgendaExcel(Request $request)
    {
        $query = $this->buildTeacherAgendaQuery($request);

        if ($response = $this->guardQueryExportLimit($request, $query, 'Excel', self::EXCEL_EXPORT_MAX_ROWS)) {
            return $response;
        }

        $rows = $query->get();

        return Excel::download(
            new TeacherAgendaReportExport($rows, $request->all(), $this->buildPeriodLabel($request)),
            'laporan-agenda-guru.xlsx'
        );
    }

    public function teacherLeave(Request $request)
    {
        $rows = $this->buildTeacherLeaveQuery($request)->get();
        $teachers = $this->getReportTeachers();

        return view('admin.reports.teacher-leave', [
            'rows' => $rows,
            'teachers' => $teachers,
            'filters' => $request->all(),
            'periodLabel' => $this->buildPeriodLabel($request),
        ]);
    }

    public function teacherLeavePdf(Request $request)
    {
        $query = $this->buildTeacherLeaveQuery($request);

        if ($response = $this->guardQueryExportLimit($request, $query, 'PDF', self::PDF_EXPORT_MAX_ROWS)) {
            return $response;
        }

        $rows = $query->get();

        $pdf = Pdf::loadView('admin.reports.pdf.teacher-leave', [
            'rows' => $rows,
            'filters' => $request->all(),
            'periodLabel' => $this->buildPeriodLabel($request),
        ])->setPaper('a4', 'landscape');

        return $pdf->download('laporan-izin-guru.pdf');
    }

    public function teacherLeaveExcel(Request $request)
    {
        $query = $this->buildTeacherLeaveQuery($request);

        if ($response = $this->guardQueryExportLimit($request, $query, 'Excel', self::EXCEL_EXPORT_MAX_ROWS)) {
            return $response;
        }

        $rows = $query->get();

        return Excel::download(
            new TeacherLeaveReportExport($rows, $request->all(), $this->buildPeriodLabel($request)),
            'laporan-izin-guru.xlsx'
        );
    }

    public function studentLeave(Request $request)
    {
        $rows = $this->buildStudentLeaveQuery($request)->get();
        $students = $this->getReportStudents();
        $classrooms = $this->getReportClassrooms();

        return view('admin.reports.student-leave', [
            'rows' => $rows,
            'students' => $students,
            'classrooms' => $classrooms,
            'filters' => $request->all(),
            'periodLabel' => $this->buildPeriodLabel($request),
        ]);
    }

    public function studentLeavePdf(Request $request)
    {
        $query = $this->buildStudentLeaveQuery($request);

        if ($response = $this->guardQueryExportLimit($request, $query, 'PDF', self::PDF_EXPORT_MAX_ROWS)) {
            return $response;
        }

        $rows = $query->get();

        $pdf = Pdf::loadView('admin.reports.pdf.student-leave', [
            'rows' => $rows,
            'filters' => $request->all(),
            'periodLabel' => $this->buildPeriodLabel($request),
        ])->setPaper('a4', 'landscape');

        return $pdf->download('laporan-izin-siswa.pdf');
    }

    public function studentLeaveExcel(Request $request)
    {
        $query = $this->buildStudentLeaveQuery($request);

        if ($response = $this->guardQueryExportLimit($request, $query, 'Excel', self::EXCEL_EXPORT_MAX_ROWS)) {
            return $response;
        }

        $rows = $query->get();

        return Excel::download(
            new StudentLeaveReportExport($rows, $request->all(), $this->buildPeriodLabel($request)),
            'laporan-izin-siswa.xlsx'
        );
    }

    private function buildTeacherAttendanceQuery(Request $request)
    {
        $query = TeacherAttendance::query()
            ->select([
                'id',
                'tanggal',
                'teacher_id',
                'subject_id',
                'classroom_id',
                'pertemuan',
                'status',
                'materi_pembelajaran',
                'kehadiran_guru',
                'tugas_file_path',
                'tugas_deskripsi',
            ])
            ->with([
                'teacher:id,nama_lengkap',
                'subject:id,nama_mapel',
                'classroom:id,nama_kelas,major_id',
                'classroom.major:id,nama_jurusan',
            ])
            ->withCount('attendanceDetails')
            ->orderByDesc('tanggal')
            ->orderByDesc('id');

        [$startDate, $endDate] = $this->resolveDateRange($request);

        if ($startDate && $endDate) {
            $query->whereBetween('tanggal', [$startDate, $endDate]);
        }

        if ($request->filled('teacher_id')) {
            $query->where('teacher_id', $request->teacher_id);
        }

        if ($request->filled('major_id')) {
            $query->whereHas('classroom', function ($classroomQuery) use ($request) {
                $classroomQuery->where('major_id', $request->major_id);
            });
        }

        if ($request->filled('classroom_id')) {
            $query->where('classroom_id', $request->classroom_id);
        }

        if (PklMode::isActive()) {
            $query->whereHas('classroom', function ($classroomQuery) {
                $classroomQuery->where('tingkat', '!=', 'XII');
            });
        }

        return $query;
    }

    private function buildTeacherAttendanceRecognitionQuery(Request $request)
    {
        $query = TeacherAttendance::query()
            ->select([
                'id',
                'tanggal',
                'schedule_id',
                'teacher_id',
                'subject_id',
                'classroom_id',
                'status',
                'kehadiran_guru',
                'foto_guru_path',
            ])
            ->with([
                'teacher:id,nama_lengkap',
                'subject:id,nama_mapel',
                'classroom:id,nama_kelas,major_id',
                'classroom.major:id,nama_jurusan',
            ])
            ->withCount('attendanceDetails')
            ->orderByDesc('tanggal')
            ->orderByDesc('id');

        [$startDate, $endDate] = $this->resolveDateRange($request);

        if ($startDate && $endDate) {
            $query->whereBetween('tanggal', [$startDate, $endDate]);
        }

        if ($request->filled('teacher_id')) {
            $query->where('teacher_id', $request->teacher_id);
        }

        if ($request->filled('major_id')) {
            $query->whereHas('classroom', function ($classroomQuery) use ($request) {
                $classroomQuery->where('major_id', $request->major_id);
            });
        }

        if ($request->filled('classroom_id')) {
            $query->where('classroom_id', $request->classroom_id);
        }

        if (PklMode::isActive()) {
            $query->whereHas('classroom', function ($classroomQuery) {
                $classroomQuery->where('tingkat', '!=', 'XII');
            });
        }

        return $query;
    }

    private function buildScheduledTeacherDayData(Request $request): array
    {
        $date = $request->input('period_type') === 'tanggal' && $request->filled('tanggal')
            ? Carbon::parse($request->input('tanggal'))->startOfDay()
            : now()->startOfDay();

        $dayName = [
            1 => 'Senin',
            2 => 'Selasa',
            3 => 'Rabu',
            4 => 'Kamis',
            5 => 'Jumat',
            6 => 'Sabtu',
            7 => 'Minggu',
        ][$date->dayOfWeekIso];

        if (SchoolCalendar::isHoliday($date)) {
            return [
                'date' => $date,
                'rows' => collect(),
                'is_holiday' => true,
            ];
        }

        $schedulesQuery = Schedule::query()
            ->with([
                'teacherSubject.teacher:id,nama_lengkap,no_hp',
                'teacherSubject.subject:id,nama_mapel',
                'teacherSubject.classroom:id,nama_kelas,major_id',
                'teacherSubject.classroom.major:id,nama_jurusan',
                ])
            ->where('hari', $dayName)
            ->whereHas('teacherSubject', function ($query) use ($request) {
                $query->whereHas('academicYear', fn($academicYearQuery) => $academicYearQuery->where('is_active', true));

                if ($request->filled('teacher_id')) {
                    $query->where('teacher_id', $request->input('teacher_id'));
                }

                if ($request->filled('classroom_id')) {
                    $query->where('classroom_id', $request->input('classroom_id'));
                }

                if ($request->filled('major_id')) {
                    $query->whereHas('classroom', fn($classroomQuery) => $classroomQuery->where('major_id', $request->input('major_id')));
                }

                if (PklMode::isActive()) {
                    $query->whereHas('classroom', fn($classroomQuery) => $classroomQuery->where('tingkat', '!=', 'XII'));
                }
            });

        $schedules = $schedulesQuery->get()
            ->reject(fn($schedule) => SchoolCalendar::isHolidayAt($date, $schedule->jam_mulai))
            ->values();
        $teacherBySchedule = $schedules
            ->filter(fn(Schedule $schedule) => (int) ($schedule->teacherSubject->teacher_id ?? 0) > 0)
            ->mapWithKeys(fn(Schedule $schedule) => [
                (int) $schedule->id => (int) $schedule->teacherSubject->teacher_id,
            ]);

        $activityBySchedule = TeacherAttendance::query()
            ->whereDate('tanggal', $date->toDateString())
            ->whereIn('schedule_id', $schedules->pluck('id'))
            ->withCount('attendanceDetails')
            ->get(['id', 'schedule_id', 'teacher_id', 'kehadiran_guru', 'status', 'foto_guru_path', 'tugas_file_path'])
            ->filter(fn(TeacherAttendance $attendance) => $teacherBySchedule->get((int) $attendance->schedule_id) === (int) $attendance->teacher_id)
            ->keyBy('schedule_id');

        $isPjjDay = SchoolCalendar::isPjj($date);

        $teacherRows = $schedules
            ->filter(fn(Schedule $schedule) => (int) ($schedule->teacherSubject->teacher_id ?? 0) > 0)
            ->groupBy(fn(Schedule $schedule) => (int) $schedule->teacherSubject->teacher_id)
            ->map(function (Collection $teacherSchedules) use ($activityBySchedule, $isPjjDay, $date) {
                $teacher = $teacherSchedules->first()->teacherSubject->teacher;
                $scheduleRows = $teacherSchedules->map(function (Schedule $schedule) use ($activityBySchedule, $isPjjDay, $date) {
                    $attendance = $activityBySchedule->get($schedule->id);
                    $hasCameraAttendance = !empty($attendance?->foto_guru_path);
                    // Saat PJJ, upload tugas terjadwal = ketiga aktivitas dianggap terpenuhi.
                    $hasPjjTask = $isPjjDay && $this->hasPjjAssignmentForTeacherSubject(
                        (int) $schedule->teacher_subject_id,
                        $date->toDateString()
                    );

                    return [
                        'schedule' => $schedule,
                        'attendance' => $attendance,
                        'has_pjj_task' => $hasPjjTask,
                        'has_camera_attendance' => $hasCameraAttendance || $hasPjjTask,
                        'is_teacher_present' => !$attendance || $attendance->kehadiran_guru === 'Hadir',
                        'has_agenda' => $attendance?->status === 'Selesai' || $hasPjjTask,
                        'has_student_attendance' => ($attendance?->kehadiran_guru === 'Hadir'
                            && (int) ($attendance?->attendance_details_count ?? 0) > 0)
                            || $hasPjjTask,
                        'photo_url' => $hasCameraAttendance ? asset('storage/' . $attendance->foto_guru_path) : null,
                    ];
                })->values();

                $hasCameraAttendance = $scheduleRows->contains(fn($row) => $row['has_camera_attendance']);
                $hasAgenda = $scheduleRows->contains(fn($row) => $row['has_agenda']);
                $hasStudentAttendance = $scheduleRows->contains(fn($row) => $row['has_student_attendance']);

                return [
                    'teacher_id' => (int) $teacher->id,
                    'teacher_name' => $teacher->nama_lengkap,
                    'schedules' => $scheduleRows,
                    'has_camera_attendance' => $hasCameraAttendance,
                    'has_agenda' => $hasAgenda,
                    'has_student_attendance' => $hasStudentAttendance,
                    'has_any_activity' => $hasCameraAttendance || $hasAgenda || $hasStudentAttendance,
                    'photo_url' => $scheduleRows->first(fn($row) => !empty($row['photo_url']))['photo_url'] ?? null,
                ];
            })
            ->sortBy('teacher_name')
            ->values();

        return [
            'date' => $date,
            'rows' => $teacherRows,
            'is_holiday' => false,
        ];
    }

    private function normalizeReminderPhone(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone);
        $countryCode = (string) config('services.fonnte.default_country_code', '62');

        if ($digits === '' || strlen($digits) < 8 || strlen($digits) > 15) {
            return null;
        }

        if (str_starts_with($digits, '0')) {
            return $countryCode . substr($digits, 1);
        }

        return str_starts_with($digits, $countryCode) || str_starts_with($digits, '62')
            ? $digits
            : $countryCode . $digits;
    }

    private function sendRecognitionWhatsApp(string $target, string $message): array
    {
        try {
            $response = Http::timeout(20)
                ->withHeaders(['Authorization' => (string) config('services.fonnte.token')])
                ->asForm()
                ->post((string) config('services.fonnte.api_url', 'https://api.fonnte.com/send'), [
                    'target' => $target,
                    'message' => $message,
                    'countryCode' => (string) config('services.fonnte.default_country_code', '62'),
                ]);

            $responseStatus = $response->json('status');
            if (
                $response->successful()
                && in_array($responseStatus, [true, 1, 'true'], true)
            ) {
                return ['accepted' => true, 'message' => 'Permintaan pesan diterima Fonnte.'];
            }

            Log::channel('security')->warning('Gagal mengirim pengingat WhatsApp dari laporan absensi guru.', [
                'target' => $target,
                'status' => $response->status(),
                'response' => $response->body(),
            ]);

            $providerReason = $response->json('reason') ?? $response->json('detail');
            $failureMessage = 'Fonnte menolak permintaan pesan (HTTP ' . $response->status() . ').';
            if (is_string($providerReason) && trim($providerReason) !== '') {
                $failureMessage .= ' ' . substr(trim($providerReason), 0, 180);
            }

            return [
                'accepted' => false,
                'message' => $failureMessage,
            ];
        } catch (\Throwable $exception) {
            Log::channel('security')->error('Kesalahan mengirim pengingat WhatsApp dari laporan absensi guru.', [
                'target' => $target,
                'message' => $exception->getMessage(),
            ]);

            return [
                'accepted' => false,
                'message' => 'Koneksi ke Fonnte gagal; periksa jaringan dan konfigurasi token.',
            ];
        }
    }

    private function buildTeacherAttendanceRecognitionRow(TeacherAttendance $item): array
    {
        // Saat PJJ, guru yang sudah mengunggah tugas terjadwal pada hari itu dianggap
        // memenuhi ketiga indikator secara otomatis: absensi guru oleh siswa (kamera),
        // agenda oleh guru, dan absensi siswa oleh guru.
        $isPjjSession = $item->tanggal && $this->isPjjDate($item->tanggal->toDateString());
        $hasPjjTask = $isPjjSession && $this->hasPjjAssignmentForSession($item);

        $hasAbsensiGuruSiswaKamera = !empty($item->foto_guru_path) || $isPjjSession;
        $hasAgendaGuru = $item->status === 'Selesai' || $hasPjjTask;
        $hasAbsensiSiswaOlehGuru = ($item->kehadiran_guru === 'Hadir' && (int) $item->attendance_details_count > 0)
            || $hasPjjTask;
        $recognizedPoint = ($hasAbsensiGuruSiswaKamera && $hasAgendaGuru && $hasAbsensiSiswaOlehGuru) ? 1 : 0;

        return [
            'is_pjj_session' => $isPjjSession,
            'has_pjj_task' => $hasPjjTask,
            'has_absensi_guru_siswa_kamera' => $hasAbsensiGuruSiswaKamera,
            'has_agenda_guru' => $hasAgendaGuru,
            'has_absensi_siswa_oleh_guru' => $hasAbsensiSiswaOlehGuru,
            'recognized_point' => $recognizedPoint,
        ];
    }

    /**
     * Cek apakah guru sudah mengunggah tugas PJJ untuk mapel+kelas sesi ini
     * pada tanggal sesi tersebut. Lookup di-cache per request.
     */
    private function hasPjjAssignmentForSession(TeacherAttendance $item): bool
    {
        if ($this->pjjAssignmentSessionKeys === null) {
            $this->pjjAssignmentSessionKeys = DB::table('pjj_assignments')
                ->join('teacher_subjects', 'teacher_subjects.id', '=', 'pjj_assignments.teacher_subject_id')
                ->selectRaw("CONCAT(teacher_subjects.teacher_id, '|', teacher_subjects.subject_id, '|', teacher_subjects.classroom_id, '|', DATE(pjj_assignments.created_at)) as session_key")
                ->pluck('session_key')
                ->flip()
                ->all();
        }

        $key = $item->teacher_id . '|' . $item->subject_id . '|' . $item->classroom_id . '|' . $item->tanggal->toDateString();

        return isset($this->pjjAssignmentSessionKeys[$key]);
    }

    /**
     * Cek apakah ada tugas PJJ untuk teacher_subject tertentu pada tanggal tertentu.
     * Lookup di-cache per request.
     */
    private function hasPjjAssignmentForTeacherSubject(int $teacherSubjectId, string $date): bool
    {
        if ($this->pjjAssignmentTeacherSubjectKeys === null) {
            $this->pjjAssignmentTeacherSubjectKeys = DB::table('pjj_assignments')
                ->selectRaw("CONCAT(teacher_subject_id, '|', DATE(created_at)) as task_key")
                ->pluck('task_key')
                ->flip()
                ->all();
        }

        return isset($this->pjjAssignmentTeacherSubjectKeys[$teacherSubjectId . '|' . $date]);
    }

    private function isPjjDate(string $date): bool
    {
        if ($this->pjjDates === null) {
            $this->pjjDates = Holiday::query()
                ->where('is_pjj', true)
                ->get(['tanggal', 'tanggal_akhir'])
                ->flatMap(function (Holiday $holiday): array {
                    $start = Carbon::parse($holiday->tanggal)->startOfDay();
                    $end = Carbon::parse($holiday->tanggal_akhir ?? $holiday->tanggal)->startOfDay();

                    return collect(\Carbon\CarbonPeriod::create($start, $end))
                        ->map(fn(Carbon $pjjDate) => $pjjDate->toDateString())
                        ->all();
                })
                ->unique()
                ->flip()
                ->all();
        }

        return isset($this->pjjDates[$date]);
    }

    private function teacherAttendanceRecognitionTypeConfig(): array
    {
        return [
            'absen-siswa' => [
                'title' => 'Guru Belum Melakukan Absen Siswa',
                'predicate' => fn(array $row) => !$row['has_absensi_siswa_oleh_guru'],
            ],
            'agenda' => [
                'title' => 'Guru Belum Mengisi Agenda',
                'predicate' => fn(array $row) => !$row['has_agenda_guru'],
            ],
            'foto' => [
                'title' => 'Guru Belum Diabsen Siswa (Kamera)',
                'predicate' => fn(array $row) => !$row['has_absensi_guru_siswa_kamera'],
            ],
        ];
    }

    private function buildTeacherAttendanceRecognitionMissingTeacherSessionsPayload(Request $request, string $type, Teacher $teacher): array
    {
        $typeConfig = $this->teacherAttendanceRecognitionTypeConfig();

        if (!isset($typeConfig[$type])) {
            abort(404);
        }

        $baseRows = $this->buildTeacherAttendanceRecognitionQuery($request)
            ->where('teacher_id', $teacher->id)
            ->get();

        $rows = $baseRows->map(function (TeacherAttendance $item) {
            return [
                'item' => $item,
                ...$this->buildTeacherAttendanceRecognitionRow($item),
            ];
        });

        $sessionRows = $rows
            ->filter($typeConfig[$type]['predicate'])
            ->values()
            ->map(function ($row) {
                return [
                    'tanggal' => (string) ($row['item']->tanggal ?? '-'),
                    'mapel' => $row['item']->subject->nama_mapel ?? '-',
                    'jurusan' => $row['item']->classroom->major->nama_jurusan ?? '-',
                    'kelas' => $row['item']->classroom->nama_kelas ?? '-',
                    'absensi_guru_siswa_kamera' => $row['has_absensi_guru_siswa_kamera'],
                    'foto_guru_path' => $row['item']->foto_guru_path,
                    'agenda_guru' => $row['has_agenda_guru'],
                    'absensi_siswa_oleh_guru' => $row['has_absensi_siswa_oleh_guru'],
                ];
            });

        return [
            'title' => $typeConfig[$type]['title'] . ' - ' . ($teacher->nama_lengkap ?? 'Guru'),
            'type' => $type,
            'teacher' => $teacher,
            'rows' => $sessionRows,
            'periodLabel' => $this->buildPeriodLabel($request),
        ];
    }

    private function buildTeacherAgendaQuery(Request $request)
    {
        return $this->buildTeacherAttendanceQuery($request);
    }

    private function buildTeacherLeaveQuery(Request $request)
    {
        $query = TeacherLeaveRequest::with('teacher')->orderByDesc('tanggal_mulai')->orderByDesc('id');

        [$startDate, $endDate] = $this->resolveDateRange($request);

        if ($startDate && $endDate) {
            $query->whereDate('tanggal_mulai', '<=', $endDate)
                ->whereDate('tanggal_selesai', '>=', $startDate);
        }

        if ($request->filled('teacher_id')) {
            $query->where('teacher_id', $request->teacher_id);
        }

        if ($request->filled('status_pengajuan')) {
            $query->where('status_pengajuan', $request->status_pengajuan);
        }

        return $query;
    }

    private function buildStudentLeaveQuery(Request $request)
    {
        $query = StudentLeaveRequest::with(['student.classroom.major', 'verifier'])
            ->orderByDesc('tanggal_mulai')
            ->orderByDesc('id');

        [$startDate, $endDate] = $this->resolveDateRange($request);

        if ($startDate && $endDate) {
            $query->whereDate('tanggal_mulai', '<=', $endDate)
                ->whereDate('tanggal_selesai', '>=', $startDate);
        }

        if ($request->filled('student_id')) {
            $query->where('student_id', $request->student_id);
        }

        if ($request->filled('classroom_id')) {
            $query->whereHas('student', function ($studentQuery) use ($request) {
                $studentQuery->where('classroom_id', $request->classroom_id);
            });
        }

        if ($request->filled('status_pengajuan')) {
            $query->where('status_pengajuan', $request->status_pengajuan);
        }

        return $query;
    }

    private function buildStudentAttendanceQuery(Request $request)
    {
        $query = AttendanceDetail::with([
            'student.classroom.major',
            'teacherAttendance.teacher',
            'teacherAttendance.subject',
            'teacherAttendance.classroom.major',
        ])->orderByDesc('id');

        [$startDate, $endDate] = $this->resolveDateRange($request);

        if ($startDate && $endDate) {
            $query->whereHas('teacherAttendance', function ($teacherAttendanceQuery) use ($startDate, $endDate) {
                $teacherAttendanceQuery->whereBetween('tanggal', [$startDate, $endDate]);
            });
        }

        if ($request->filled('teacher_id')) {
            $query->whereHas('teacherAttendance', function ($teacherAttendanceQuery) use ($request) {
                $teacherAttendanceQuery->where('teacher_id', $request->teacher_id);
            });
        }

        if ($request->filled('student_id')) {
            $query->where('student_id', $request->student_id);
        }

        if ($request->filled('major_id')) {
            $query->whereHas('student.classroom', function ($classroomQuery) use ($request) {
                $classroomQuery->where('major_id', $request->major_id);
            });
        }

        if ($request->filled('classroom_id')) {
            $query->whereHas('student', function ($studentQuery) use ($request) {
                $studentQuery->where('classroom_id', $request->classroom_id);
            });
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        return $query;
    }

    private function hasTeacherAttendanceFilter(Request $request): bool
    {
        return $request->hasAny(['period_type', 'tanggal', 'minggu', 'bulan', 'tahun', 'teacher_id', 'major_id', 'classroom_id'])
            && (bool) array_filter($request->only(['period_type', 'tanggal', 'minggu', 'bulan', 'tahun', 'teacher_id', 'major_id', 'classroom_id']));
    }

    private function hasStudentAttendanceFilter(Request $request): bool
    {
        return $request->hasAny(['period_type', 'tanggal', 'minggu', 'bulan', 'tahun', 'teacher_id', 'student_id', 'major_id', 'classroom_id', 'status'])
            && (bool) array_filter($request->only(['period_type', 'tanggal', 'minggu', 'bulan', 'tahun', 'teacher_id', 'student_id', 'major_id', 'classroom_id', 'status']));
    }

    private function resolveDateRange(Request $request): array
    {
        $periodType = $request->input('period_type');

        if ($periodType === 'tanggal' && $request->filled('tanggal')) {
            $date = Carbon::parse($request->tanggal)->toDateString();

            return [$date, $date];
        }

        if ($periodType === 'mingguan' && $request->filled('minggu')) {
            [$year, $week] = explode('-W', $request->minggu);
            $startDate = Carbon::now()->setISODate((int) $year, (int) $week)->startOfWeek();
            $endDate = Carbon::now()->setISODate((int) $year, (int) $week)->endOfWeek();

            return [$startDate->toDateString(), $endDate->toDateString()];
        }

        if ($periodType === 'bulanan' && $request->filled('bulan')) {
            $date = Carbon::createFromFormat('Y-m', $request->bulan);

            return [$date->copy()->startOfMonth()->toDateString(), $date->copy()->endOfMonth()->toDateString()];
        }

        if ($periodType === 'tahunan' && $request->filled('tahun')) {
            $startDate = Carbon::createFromDate((int) $request->tahun, 1, 1)->startOfDay();
            $endDate = Carbon::createFromDate((int) $request->tahun, 12, 31)->endOfDay();

            return [$startDate->toDateString(), $endDate->toDateString()];
        }

        return [null, null];
    }

    private function buildPeriodLabel(Request $request): string
    {
        $periodType = $request->input('period_type');

        if ($periodType === 'tanggal' && $request->filled('tanggal')) {
            return 'Tanggal: ' . $request->tanggal;
        }

        if ($periodType === 'mingguan' && $request->filled('minggu')) {
            return 'Mingguan: ' . $request->minggu;
        }

        if ($periodType === 'bulanan' && $request->filled('bulan')) {
            return 'Bulanan: ' . $request->bulan;
        }

        if ($periodType === 'tahunan' && $request->filled('tahun')) {
            return 'Tahunan: ' . $request->tahun;
        }

        return 'Semua Periode';
    }

    private function getReportTeachers(): Collection
    {
        return Cache::remember('reports:filters:teachers', now()->addMinutes(15), function () {
            return Teacher::query()
                ->select('id', 'nama_lengkap')
                ->orderBy('nama_lengkap')
                ->get();
        });
    }

    private function getReportMajors(): Collection
    {
        return Cache::remember('reports:filters:majors', now()->addMinutes(15), function () {
            return Major::query()
                ->select('id', 'nama_jurusan')
                ->orderBy('nama_jurusan')
                ->get();
        });
    }

    private function getReportClassrooms(): Collection
    {
        return Cache::remember('reports:filters:classrooms', now()->addMinutes(15), function () {
            return Classroom::query()
                ->select('id', 'nama_kelas', 'major_id')
                ->with(['major:id,nama_jurusan'])
                ->orderBy('nama_kelas')
                ->get();
        });
    }

    private function getReportStudents(): Collection
    {
        return Cache::remember('reports:filters:students', now()->addMinutes(15), function () {
            return Student::query()
                ->select('id', 'nama_lengkap', 'classroom_id')
                ->with(['classroom:id,nama_kelas'])
                ->orderBy('nama_lengkap')
                ->get();
        });
    }

    private function guardQueryExportLimit(Request $request, $query, string $format, int $maxRows)
    {
        $totalRows = (clone $query)->count();

        if ($totalRows <= $maxRows) {
            return null;
        }

        return redirect()->back()->withInput($request->query())->with(
            'error',
            sprintf(
                'Export %s dibatasi maksimal %d baris per file. Silakan persempit filter periode/guru/kelas terlebih dahulu.',
                $format,
                $maxRows
            )
        );
    }

    private function guardCollectionExportLimit(Request $request, Collection $rows, string $format, int $maxRows)
    {
        if ($rows->count() <= $maxRows) {
            return null;
        }

        return redirect()->back()->withInput($request->query())->with(
            'error',
            sprintf(
                'Export %s dibatasi maksimal %d baris per file. Silakan persempit filter periode/guru/kelas terlebih dahulu.',
                $format,
                $maxRows
            )
        );
    }
}
