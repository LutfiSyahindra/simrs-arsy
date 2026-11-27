<?php

namespace Tests\Feature;

use App\Repositories\pelayanan\rajal\AntrianApotekRepository;
use App\Services\pelayanan\rajal\AntrianApotek3Service;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class ApotekDisplayTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Isolate the Khanza connection: never read or write the hospital database.
        config(['database.connections.mysql_khanza' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '',
        ]]);
        DB::purge('mysql_khanza');
        $schema = Schema::connection('mysql_khanza');
        $schema->create('pasien', function (Blueprint $table) {
            $table->string('no_rkm_medis')->primary();
            $table->string('nm_pasien');
        });
        $schema->create('reg_periksa', function (Blueprint $table) {
            $table->string('no_rawat')->primary();
            $table->string('no_rkm_medis');
        });
        $schema->create('resep_obat', function (Blueprint $table) {
            $table->string('no_resep')->primary();
            $table->string('no_rawat');
            $table->string('status');
            foreach (['tgl_peresepan', 'jam_peresepan', 'tgl_perawatan', 'jam', 'tgl_penyerahan', 'jam_penyerahan'] as $column) {
                $table->string($column)->nullable();
            }
        });
        $schema->create('resep_dokter_racikan', function (Blueprint $table) {
            $table->string('no_resep');
            $table->unsignedInteger('no_racik');
        });
        DB::connection('mysql_khanza')->table('pasien')->insert([
            'no_rkm_medis' => 'TEST-001', 'nm_pasien' => 'Pasien Contoh',
        ]);
        DB::connection('mysql_khanza')->table('reg_periksa')->insert([
            'no_rawat' => 'TEST-RAWAT', 'no_rkm_medis' => 'TEST-001',
        ]);
        // Jakarta has entered 27 November while the app's UTC date is still the 26th.
        $this->travelTo(Carbon::parse('2026-11-26 18:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        DB::purge('mysql_khanza');
        parent::tearDown();
    }

    public function test_display_call_endpoints_work_without_staff_login(): void
    {
        $this->assertGuest();
        $calls = [['nm_pasien' => 'Pasien Contoh', 'no_resep' => '001', 'panggil' => 'Dipanggil']];
        $service = $this->mock(AntrianApotek3Service::class);
        $service->shouldReceive('getAntriapotek3')->once()->andReturn($calls);
        $service->shouldReceive('updateAntriapotek3')->once()->with('Dipanggil')->andReturn(1);

        $this->getJson(route('pelayanan.display.panggilapotek'))->assertOk()->assertExactJson($calls);
        $this->putJson(route('pelayanan.display.updateapotek'), ['panggil' => 'Dipanggil'])->assertOk();
    }

    public function test_public_call_acknowledgments_still_require_a_valid_csrf_token(): void
    {
        // Enable the normal CSRF checks that Laravel skips in the testing environment.
        $this->app['env'] = 'local';
        $service = $this->mock(AntrianApotek3Service::class);
        $service->shouldReceive('updateAntriapotek3')->once()->with('Dipanggil')->andReturn(1);

        $this->putJson(route('pelayanan.display.updateapotek'))->assertStatus(419);
        $this->withSession(['_token' => 'display-test-token'])
            ->putJson(route('pelayanan.display.updateapotek'), [], ['X-CSRF-TOKEN' => 'display-test-token'])
            ->assertOk();
        $this->assertGuest();
    }

    public function test_staff_pages_and_call_controls_still_require_login(): void
    {
        foreach (['dashboard', 'profile.edit', 'users.index', 'pelayanan.display.poliws',
            'pelayanan.display.pipp', 'pelayanan.display.kasir', 'pelayanan.display.igd',
            'pelayanan.display.admisi', 'pelayanan.display.anjungan',
            'pelayanan.petugasPanggil.poliws'] as $route) {
            $this->get(route($route))->assertRedirect(route('login'));
        }
        $this->postJson(route('pelayanan.petugasPanggil.panggilPasien'))->assertUnauthorized();
        $this->putJson(route('users.updateStatus'))->assertUnauthorized();
    }

    public function test_groups_prescriptions_once_even_with_multiple_compounds(): void
    {
        $this->prescription('001');
        $this->prescription('002', [], true);
        $this->prescription('003', ['tgl_peresepan' => '2026-11-26']);
        $this->prescription('004', ['status' => 'ranap'], true);

        $this->getJson(route('pelayanan.display.nonracikan'))
            ->assertOk()->assertJsonCount(1)
            ->assertJsonPath('0.no_resep', '001')
            ->assertJsonPath('0.jenis_resep', 'Non Racikan');
        $this->getJson(route('pelayanan.display.racikan'))
            ->assertOk()->assertJsonCount(1)
            ->assertJsonPath('0.no_resep', '002')
            ->assertJsonPath('0.jenis_resep', 'Racikan');
    }

    public function test_actual_process_times_and_completed_prescriptions_remain_visible(): void
    {
        $this->prescription('001', [
            'jam_peresepan' => '08:00:00', 'tgl_perawatan' => '2026-11-27', 'jam' => '08:03:00',
            'tgl_penyerahan' => '2026-11-27', 'jam_penyerahan' => '08:20:00',
        ]);
        $this->prescription('002', [
            'tgl_perawatan' => '2026-11-27', 'jam' => '09:05:00',
        ]);
        $this->prescription('003', [
            'tgl_perawatan' => '2026-11-27', 'jam' => '09:07:00',
            'tgl_penyerahan' => '2026-11-27', 'jam_penyerahan' => '09:40:00',
        ], true);

        $this->getJson(route('pelayanan.display.nonracikan'))->assertOk()->assertJsonCount(2)
            ->assertJsonPath('0.no_resep', '002')->assertJsonPath('0.status_proses', 'diproses')
            ->assertJsonPath('0.estimasi_dilayani', '09:15:00')
            ->assertJsonPath('1.no_resep', '001')->assertJsonPath('1.status_proses', 'selesai')
            ->assertJsonPath('1.waktu_penyerahan_resep', '08:00:00')
            ->assertJsonPath('1.waktu_validasi_obat', '08:03:00')
            ->assertJsonPath('1.waktu_penyerahan_obat', '08:20:00');
        $this->getJson(route('pelayanan.display.racikan'))->assertOk()->assertJsonCount(1)
            ->assertJsonPath('0.estimasi_dilayani', '09:37:00')
            ->assertJsonPath('0.waktu_penyerahan_obat', '09:40:00')
            ->assertJsonPath('0.status_proses', 'selesai');
    }

    public function test_unrecorded_stages_do_not_produce_fabricated_times_or_estimates(): void
    {
        $this->prescription('001');
        $this->prescription('002', [
            'tgl_perawatan' => null, 'jam' => null, 'tgl_penyerahan' => null, 'jam_penyerahan' => null,
        ], true);
        foreach (['pelayanan.display.nonracikan', 'pelayanan.display.racikan'] as $route) {
            $this->getJson(route($route))->assertOk()
                ->assertJsonPath('0.waktu_penyerahan_resep', '09:00:00')
                ->assertJsonPath('0.waktu_validasi_obat', null)
                ->assertJsonPath('0.waktu_penyerahan_obat', null)
                ->assertJsonPath('0.estimasi_dilayani', null)
                ->assertJsonPath('0.status_proses', 'menunggu');
        }
    }

    public function test_midnight_is_a_real_time_when_its_date_is_recorded(): void
    {
        $this->prescription('001', [
            'jam_peresepan' => '00:00:00', 'tgl_perawatan' => '2026-11-27', 'jam' => '00:00:00',
            'tgl_penyerahan' => '2026-11-27', 'jam_penyerahan' => '00:00:00',
        ]);
        $this->getJson(route('pelayanan.display.nonracikan'))->assertOk()
            ->assertJsonPath('0.waktu_penyerahan_resep', '00:00:00')
            ->assertJsonPath('0.waktu_validasi_obat', '00:00:00')
            ->assertJsonPath('0.waktu_penyerahan_obat', '00:00:00')
            ->assertJsonPath('0.status_proses', 'selesai');
    }

    public function test_display_renders_and_runs_pagination_and_refresh_with_the_actual_api_contract(): void
    {
        for ($i = 1; $i <= 7; $i++) {
            $this->prescription(sprintf('%03d', $i), $i > 4 ? [
                'tgl_perawatan' => '2026-11-27', 'jam' => '09:02:00',
                'tgl_penyerahan' => '2026-11-27', 'jam_penyerahan' => '09:15:00',
            ] : []);
        }
        $this->prescription('008', ['tgl_perawatan' => '2026-11-27', 'jam' => '09:02:00'], true);
        $html = $this->get(route('pelayanan.display.apotek'))->assertOk()
            ->assertSee('Penyerahan resep')->assertSee('Validasi obat')->assertSee('Penyerahan obat')
            ->assertSee('NON RACIKAN')->assertSee('RACIKAN')->getContent();

        $process = new Process(['node', base_path('tests/JavaScript/apotek-display.cjs')], base_path());
        $process->setInput(json_encode([
            'html' => $html,
            'nonracikan' => AntrianApotekRepository::nonRacikan(),
            'racikan' => AntrianApotekRepository::racikan(),
        ], JSON_THROW_ON_ERROR));
        $process->setTimeout(20);
        $this->assertSame(0, $process->run(), $process->getOutput().$process->getErrorOutput());
    }

    private function prescription(string $suffix, array $overrides = [], bool $racikan = false): void
    {
        $number = '20261127'.$suffix;
        DB::connection('mysql_khanza')->table('resep_obat')->insert(array_merge([
            'no_resep' => $number, 'no_rawat' => 'TEST-RAWAT', 'status' => 'ralan',
            'tgl_peresepan' => '2026-11-27', 'jam_peresepan' => '09:00:00',
            'tgl_perawatan' => '0000-00-00', 'jam' => '00:00:00',
            'tgl_penyerahan' => '0000-00-00', 'jam_penyerahan' => '00:00:00',
        ], $overrides));
        if ($racikan) {
            DB::connection('mysql_khanza')->table('resep_dokter_racikan')->insert([
                ['no_resep' => $number, 'no_racik' => 1],
                ['no_resep' => $number, 'no_racik' => 2],
            ]);
        }
    }
}
