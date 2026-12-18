@extends('adminlte::page')
@section('title', 'Rekap Nilai Guru')
@section('plugins.Datatables', true)
@section('content_header')
<div class="d-flex justify-content-between align-items-center flex-wrap">
    <h1>Rekap Nilai Guru</h1>
    @if ($assignment)
        <div><a class="btn btn-danger btn-sm" href="{{ route('guru.assessments.recap.download', ['format' => 'pdf'] + request()->query()) }}"><i class="fas fa-file-pdf"></i> PDF</a>
        <a class="btn btn-success btn-sm" href="{{ route('guru.assessments.recap.download', ['format' => 'excel'] + request()->query()) }}"><i class="fas fa-file-excel"></i> Excel</a></div>
    @endif
</div>
@stop
@section('content')
<div class="card"><div class="card-body">
    <form method="GET" class="form-row align-items-end">
        <div class="form-group col-md-6"><label>Kelas dan Mata Pelajaran</label>
            <select name="teacher_subject_id" class="form-control form-control-sm" required>
                <option value="">Pilih penugasan</option>
                @foreach ($assignments as $item)
                    <option value="{{ $item->id }}" @selected($assignment?->id === $item->id)>{{ $item->classroom?->nama_kelas }} - {{ $item->subject?->nama_mapel }}</option>
                @endforeach
            </select>
        </div><div class="form-group col-md-2"><button class="btn btn-primary btn-sm">Tampilkan</button></div>
    </form>
    @if ($assignment)<p class="text-muted mb-2">{{ $assignment->classroom?->nama_kelas }} · {{ $assignment->subject?->nama_mapel }}</p>@endif
    <div class="table-responsive"><table id="teacherGradeRecap" class="table table-bordered table-striped table-sm">
        <thead><tr><th>No</th><th>NIS</th><th>Nama Siswa</th><th>Nilai Rata-rata Tugas/Harian</th><th>Kehadiran Mapel (%)</th><th>Nilai Akhir</th><th>Metode</th></tr></thead>
        <tbody>@foreach ($rows as $row)<tr><td>{{ $loop->iteration }}</td><td>{{ $row['nis'] }}</td><td>{{ $row['student'] }}</td><td>{{ $row['daily_average'] ?? '-' }}</td><td>{{ $row['attendance_percentage'] ?? '-' }}</td><td>{{ $row['final_score'] ?? '-' }}</td><td>{{ $row['grading_method'] === 'automatic' ? 'Otomatis' : 'Manual' }}</td></tr>@endforeach</tbody>
    </table></div>
</div></div>
@stop
@section('js')<script>$(function(){ $('#teacherGradeRecap').DataTable({responsive:true,language:{url:'//cdn.datatables.net/plug-ins/1.13.8/i18n/id.json'}}); });</script>@stop
