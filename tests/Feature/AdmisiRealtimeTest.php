<?php

namespace Tests\Feature;

use App\Events\Pelayanan\AdmisiAnjunganEvent;
use App\Events\Pelayanan\PanggilAdmisiEvent;
use App\Models\dbSimrs\admisiModel;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class AdmisiRealtimeTest extends TestCase
{
    public function test_staff_script_handles_the_actual_broadcast_contract_and_connection_recovery(): void
    {
        config([
            'broadcasting.connections.pusher.key' => 'test-public-key',
            'broadcasting.connections.pusher.options.cluster' => 'ap1',
        ]);
        $ticket = new admisiModel;
        $ticket->forceFill([
            'id' => 1, 'no_antrian' => 7, 'tanggal' => '2026-10-27',
            'status_panggil' => 'Belum', 'loket' => null,
        ]);
        $created = new AdmisiAnjunganEvent($ticket);
        $called = new PanggilAdmisiEvent(7, 'Loket 1', 'Belum');
        $contract = fn ($event) => [
            'channel' => $event->broadcastOn()->name,
            'event' => $event->broadcastAs(),
            'payload' => $event->broadcastWith(),
        ];

        // Execute the rendered production script with the real PHP event names.
        $process = new Process(['node', base_path('tests/JavaScript/admisi-panggil.cjs')], base_path());
        $process->setInput(json_encode([
            'html' => view('simrs.pelayanan.petugasPanggil.admisi.jsMain')->render(),
            'created' => $contract($created),
            'called' => $contract($called),
        ], JSON_THROW_ON_ERROR));
        $process->setTimeout(20);

        $this->assertSame(0, $process->run(), $process->getOutput().$process->getErrorOutput());
    }

    public function test_staff_queue_uses_the_same_jakarta_date_as_the_kiosk(): void
    {
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
        Schema::create('anjungan_admisi', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('no_antrian');
            $table->date('tanggal');
            $table->string('status_panggil');
            $table->string('loket')->nullable();
        });
        // 01:00 WIB on 27 October is still 26 October in the app's UTC timezone.
        $this->travelTo(Carbon::parse('2026-10-26 18:00:00', 'UTC'));

        try {
            foreach (['2026-10-26', '2026-10-27', '2026-10-28'] as $date) {
                admisiModel::create([
                    'no_antrian' => 7, 'tanggal' => $date, 'status_panggil' => 'Belum',
                ]);
            }
            $user = new User;
            $user->forceFill(['id' => 1, 'name' => 'Petugas Uji']);

            $this->actingAs($user)
                ->getJson(route('petugasPanggil.admisi.admisiPanggil.dataPasien'))
                ->assertOk()->assertJsonCount(1)
                ->assertJsonPath('0.id', 2)->assertJsonPath('0.no_antrian', 7);
        } finally {
            $this->travelBack();
            Schema::dropIfExists('anjungan_admisi');
        }
    }
}
