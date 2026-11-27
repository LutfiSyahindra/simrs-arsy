<?php

namespace App\Repositories\pelayanan\rajal;

use App\Models\dbKhanza\antriapotek3Model;
use App\Models\dbKhanza\resepObatModel;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class AntrianApotekRepository
{
    public static function getAntriapotek3()
    {
        return antriapotek3Model::selectRaw('antriapotek3.no_resep as no_reg')
            ->addSelect([
                'antriapotek3.panggil',  // Gunakan prefix tabel
                'antriapotek3.no_rawat', // Gunakan prefix tabel
                DB::raw('RIGHT(antriapotek3.no_resep, 3) AS no_resep'),
                'pasien.nm_pasien',
                'poliklinik.nm_poli',
                'dokter.nm_dokter',
            ])
            ->join('reg_periksa', 'antriapotek3.no_rawat', '=', 'reg_periksa.no_rawat')
            ->join('pasien', 'reg_periksa.no_rkm_medis', '=', 'pasien.no_rkm_medis')
            ->join('poliklinik', 'reg_periksa.kd_poli', '=', 'poliklinik.kd_poli')
            ->join('dokter', 'reg_periksa.kd_dokter', '=', 'dokter.kd_dokter')
            ->where('antriapotek3.panggil', 'Dipanggil') // Gunakan prefix tabel
            ->limit(1)
            ->get()
            ->toArray();
    }

    public static function updateAntriapotek3($panggil)
    {
        return antriapotek3Model::where('panggil', $panggil)
            ->update([
                'panggil' => 'Selesai',
            ]);
    }

    public static function nonRacikan()
    {
        return self::dataResep(false);
    }

    public static function racikan()
    {
        return self::dataResep(true);
    }

    private static function dataResep(bool $racikan)
    {
        return resepObatModel::query()
            ->select([
                'resep_obat.no_resep as nomor_resep',
                'resep_obat.no_rawat',
                'resep_obat.tgl_peresepan',
                'resep_obat.jam_peresepan',
                'resep_obat.tgl_perawatan',
                'resep_obat.jam',
                'resep_obat.tgl_penyerahan',
                'resep_obat.jam_penyerahan',
                'pasien.nm_pasien',
            ])
            ->join('reg_periksa', 'resep_obat.no_rawat', '=', 'reg_periksa.no_rawat')
            ->join('pasien', 'reg_periksa.no_rkm_medis', '=', 'pasien.no_rkm_medis')
            // EXISTS keeps one row per prescription, including mixed prescriptions.
            ->whereExists(function (Builder $query) {
                $query->selectRaw('1')->from('resep_dokter_racikan')
                    ->whereColumn('resep_dokter_racikan.no_resep', 'resep_obat.no_resep');
            }, 'and', ! $racikan)
            ->where('resep_obat.tgl_peresepan', Carbon::today('Asia/Jakarta')->toDateString())
            ->where('resep_obat.status', 'ralan')
            ->orderBy('resep_obat.jam_peresepan')
            ->orderBy('resep_obat.no_resep')
            ->toBase()
            ->get()
            ->map(function ($resep) use ($racikan) {
                // Khanza: peresepan = resep masuk, perawatan/jam = validasi,
                // penyerahan = obat diserahkan. A zero date means not recorded.
                $masuk = self::waktuProses($resep->tgl_peresepan, $resep->jam_peresepan);
                $validasi = self::waktuProses($resep->tgl_perawatan, $resep->jam);
                $penyerahan = self::waktuProses($resep->tgl_penyerahan, $resep->jam_penyerahan);

                return [
                    'nomor_resep' => $resep->nomor_resep,
                    'no_resep' => substr($resep->nomor_resep, -3),
                    'no_rawat' => $resep->no_rawat,
                    'nm_pasien' => $resep->nm_pasien,
                    'jenis_resep' => $racikan ? 'Racikan' : 'Non Racikan',
                    'tgl_perawatan' => $resep->tgl_perawatan,
                    'waktu_penyerahan_resep' => $masuk?->format('H:i:s'),
                    'waktu_validasi_obat' => $validasi?->format('H:i:s'),
                    'waktu_penyerahan_obat' => $penyerahan?->format('H:i:s'),
                    'status' => $penyerahan ? 'Sudah Selesai' : 'Belum Selesai',
                    'status_proses' => $penyerahan ? 'selesai' : ($validasi ? 'diproses' : 'menunggu'),
                    'estimasi_dilayani' => $validasi?->copy()->addMinutes($racikan ? 30 : 10)->format('H:i:s'),
                ];
            })
            // Pending prescriptions take priority; completed ones remain visible today.
            ->sortBy(fn (array $resep) => $resep['status_proses'] === 'selesai' ? 1 : 0, SORT_REGULAR)
            ->values();
    }

    private static function waktuProses(?string $tanggal, ?string $jam): ?Carbon
    {
        if (! $tanggal || $tanggal === '0000-00-00' || ! $jam) {
            return null;
        }

        return Carbon::createFromFormat('Y-m-d H:i:s', "$tanggal $jam", 'Asia/Jakarta');
    }
}
