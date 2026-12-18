<table>
    <thead>
        <tr><th colspan="13">Rekap Absensi Siswa Guru Mapel</th></tr>
        <tr><th colspan="13">Guru: {{ $teacher->nama_lengkap }}</th></tr>
        <tr><th colspan="13">Periode: {{ $periodLabel }}</th></tr>
        <tr>
            <th>No</th><th>Kelas</th><th>NIS</th><th>Nama Siswa</th><th>Hadir</th><th>Dispen</th>
            <th>Terlambat</th><th>Bolos</th><th>Sakit</th><th>Izin</th><th>Alpa</th><th>Total</th><th>% Hadir</th>
        </tr>
    </thead>
    <tbody>
        @foreach ($rows as $row)
            <tr>
                <td>{{ $loop->iteration }}</td><td>{{ $row['classroom'] }}</td><td>{{ $row['student']->nis }}</td>
                <td>{{ $row['student']->nama_lengkap }}</td><td>{{ $row['hadir'] }}</td><td>{{ $row['dispen'] }}</td>
                <td>{{ $row['terlambat'] }}</td><td>{{ $row['bolos'] }}</td><td>{{ $row['sakit'] }}</td>
                <td>{{ $row['izin'] }}</td><td>{{ $row['alpa'] }}</td><td>{{ $row['total'] }}</td><td>{{ $row['persen_hadir'] }}%</td>
            </tr>
        @endforeach
        <tr>
            <td colspan="4"><strong>Total</strong></td><td>{{ $totals['hadir'] }}</td><td>{{ $totals['dispen'] }}</td>
            <td>{{ $totals['terlambat'] }}</td><td>{{ $totals['bolos'] }}</td><td>{{ $totals['sakit'] }}</td>
            <td>{{ $totals['izin'] }}</td><td>{{ $totals['alpa'] }}</td><td>{{ $totals['total'] }}</td><td>-</td>
        </tr>
    </tbody>
</table>
