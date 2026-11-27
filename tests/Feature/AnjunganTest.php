<?php

namespace Tests\Feature;

use App\Events\Pelayanan\AdmisiAnjunganEvent;
use App\Models\dbSimrs\admisiModel;
use App\Services\pelayanan\rajal\admisiService;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class AnjunganTest extends TestCase
{
    public function test_patient_can_open_kiosk_without_staff_login(): void
    {
        $this->get('/anjungan')->assertOk()
            ->assertSee('Ambil Antrean')->assertSee('E-Pasien')->assertSee('MJKN')
            ->assertSee('Penerbitan')->assertSee('rs-arsy.jpeg')
            ->assertSee('qrcodegen-v1.8.0.js')->assertSee('data-epasien-qr-url', false)
            ->assertSee('Tampilkan QR check-in')
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->get(route('pelayanan.display.anjungan'))->assertRedirect('/login');
    }

    public function test_admisi_retry_returns_same_ticket_and_only_generates_once(): void
    {
        $this->withCredentials();
        Event::fake([AdmisiAnjunganEvent::class]);
        $ticket = new admisiModel;
        $ticket->forceFill(['id' => 1, 'no_antrian' => 7, 'tanggal' => '2026-10-27', 'status_panggil' => 'Belum']);
        $this->mock(admisiService::class)->shouldReceive('generateNomorAntrian')->once()->andReturn($ticket);
        $data = ['request_id' => (string) Str::uuid()];
        $this->postJson('/anjungan/admisi', $data)->assertOk()->assertJsonPath('data.number', '007');
        Event::assertDispatchedTimes(AdmisiAnjunganEvent::class, 1);
        $this->withCookie(config('session.cookie'), session()->getId());
        $this->postJson('/anjungan/admisi', $data)->assertOk()->assertJsonPath('data.number', '007');
        Event::assertDispatchedTimes(AdmisiAnjunganEvent::class, 1);
    }

    public function test_admisi_requires_a_valid_request_id(): void
    {
        $this->postJson('/anjungan/admisi', [])->assertUnprocessable()->assertJsonValidationErrors('request_id');
    }

    public function test_unconfigured_services_do_not_claim_success(): void
    {
        Http::preventStrayRequests();
        foreach (['epasien', 'mjkn', 'sep'] as $service) {
            config(['anjungan.services.'.$service => ['url' => null, 'token' => null]]);
            $data = $service === 'sep'
                ? ['card_number' => '0001234567890', 'reference_number' => 'RUJ-1234']
                : ['booking_code' => 'BOOK-1234'];
            $this->postJson('/anjungan/layanan/'.$service.'/cari', $data)->assertStatus(503)->assertJsonMissingPath('data');
        }
        Http::assertNothingSent();
    }

    public function test_invalid_card_and_unknown_services_are_rejected(): void
    {
        Http::preventStrayRequests();
        $this->postJson('/anjungan/layanan/sep/cari', ['card_number' => '123', 'reference_number' => 'REF-123'])
            ->assertUnprocessable()->assertJsonValidationErrors('card_number');
        $this->postJson('/anjungan/layanan/admin/cari', [])->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_confirmation_requires_a_verified_unexpired_visit(): void
    {
        Http::preventStrayRequests();
        $this->postJson('/anjungan/layanan/epasien/konfirmasi', ['confirmed' => true])->assertUnprocessable();
        $this->withSession(['anjungan.epasien' => ['reference' => 'ref', 'request_id' => 'id', 'expires_at' => now()->subMinute()->timestamp]])
            ->postJson('/anjungan/layanan/epasien/konfirmasi', ['confirmed' => true])->assertUnprocessable();
        Http::assertNothingSent();
    }

    public function test_each_service_verifies_data_and_uses_stable_idempotency_key(): void
    {
        $this->withCredentials();
        Http::preventStrayRequests();
        foreach (['epasien', 'mjkn', 'sep'] as $service) {
            $base = 'https://hospital.test/'.$service;
            config(['anjungan.services.'.$service => ['url' => $base, 'token' => 'test-only-token']]);
            Http::fake([
                $base.'/lookup' => Http::response(['data' => [
                    'reference' => 'opaque-visit-'.$service,
                    'patient' => ['name' => 'Pasien Uji', 'clinic' => 'Poli Uji', 'doctor' => 'Dokter Uji', 'date' => '2026-10-27'],
                ]]),
                $base.'/confirm' => Http::response(['data' => ['success' => true, 'number' => 'TEST-001', 'instruction' => 'Silakan menuju poliklinik.']]),
            ]);
            $payload = $service === 'sep'
                ? ['card_number' => '0001234567890', 'reference_number' => 'RUJ-1234']
                : ['booking_code' => 'BOOK-1234'];
            $this->postJson('/anjungan/layanan/'.$service.'/cari', $payload)->assertOk()
                ->assertJsonPath('data.name', 'Pasien Uji')->assertJsonMissingPath('data.reference');
            $key = session('anjungan.'.$service.'.request_id');
            $this->withCookie(config('session.cookie'), session()->getId());
            $this->postJson('/anjungan/layanan/'.$service.'/konfirmasi', ['confirmed' => false])->assertUnprocessable();
            $this->postJson('/anjungan/layanan/'.$service.'/konfirmasi', ['confirmed' => true])->assertOk()->assertJsonPath('data.number', 'TEST-001');
            $this->postJson('/anjungan/layanan/'.$service.'/konfirmasi', ['confirmed' => true])->assertOk();
            Http::assertSent(fn ($request) => $request->url() === $base.'/confirm'
                && $request->hasHeader('Idempotency-Key', $key)
                && $request['reference'] === 'opaque-visit-'.$service);
        }
    }

    public function test_malformed_gateway_response_never_creates_verified_visit(): void
    {
        config(['anjungan.services.epasien' => ['url' => 'https://hospital.test/epasien', 'token' => 'test-token']]);
        Http::fake(['*' => Http::response(['data' => ['reference' => 'bad-reference', 'patient' => ['name' => 'Incomplete']]])]);
        $this->postJson('/anjungan/layanan/epasien/cari', ['booking_code' => 'BOOK-1234'])->assertStatus(503);
        $this->postJson('/anjungan/layanan/epasien/konfirmasi', ['confirmed' => true])->assertUnprocessable();
    }
}
