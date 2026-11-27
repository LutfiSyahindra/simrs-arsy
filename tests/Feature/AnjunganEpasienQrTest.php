<?php

namespace Tests\Feature;

use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

class AnjunganEpasienQrTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withCredentials();
        $this->travelTo(Carbon::parse('2026-10-27T10:00:00+07:00'));
        config(['anjungan.epasien_callback_token' => 'test-server-secret']);
    }

    public function test_qr_creation_is_private_idempotent_and_contains_no_patient_data(): void
    {
        $qr = $this->createQr();
        $this->postJson('/anjungan/epasien/qr', ['request_id' => $qr['session_id']])
            ->assertOk()->assertJsonPath('data.qr_payload', $qr['qr_payload']);
        $payload = json_decode($qr['qr_payload'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(['type', 'version', 'session_id', 'token'], array_keys($payload));
        $this->assertSame('epasien.checkin', $payload['type']);
        $this->assertSame(1, $payload['version']);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $payload['token']);
        $this->assertStringNotContainsString('test-server-secret', $qr['qr_payload']);
        $this->getJson('/anjungan/epasien/qr/'.$qr['session_id'])
            ->assertOk()->assertJsonPath('data.status', 'pending')
            ->assertJsonMissingPath('data.registration')->assertJsonMissingPath('data.qr_payload')
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->postJson('/anjungan/epasien/qr', ['request_id' => 'invalid'])
            ->assertUnprocessable()->assertJsonValidationErrors('request_id');
    }

    public function test_server_claim_and_confirmation_publish_the_real_registration_once(): void
    {
        $qr = $this->createQr();
        $callback = $this->registrationPayload($qr);
        $this->serverPost('/claim', $callback)->assertOk()->assertJsonPath('data.status', 'processing');
        $this->serverPost('/claim', $callback)->assertOk()->assertJsonPath('data.status', 'processing');
        $this->getJson('/anjungan/epasien/qr/'.$qr['session_id'])
            ->assertOk()->assertJsonPath('data.status', 'processing')->assertJsonMissingPath('data.registration');
        $this->serverPost('', $callback)->assertOk()->assertJsonPath('data.status', 'accepted');
        $this->serverPost('', $callback)->assertOk();
        $this->getJson('/anjungan/epasien/qr/'.$qr['session_id'])
            ->assertOk()->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.registration.number', 'REG-20261027-001')
            ->assertJsonPath('data.registration.patient.clinic', 'Poli Uji')
            ->assertJsonPath('data.registration.date', '2026-10-27')
            ->assertJsonMissingPath('data.token')->assertJsonMissingPath('data.callback_id');
        $this->serverPost('/claim', $callback)->assertOk()->assertJsonPath('data.status', 'completed');
        $this->serverPost('', array_replace($callback, ['number' => 'REG-OTHER']))->assertConflict();
        $this->serverPost('/claim', array_replace($callback, ['request_id' => (string) Str::uuid()]))->assertConflict();
    }

    public function test_claim_prevents_two_patients_from_consuming_the_same_qr(): void
    {
        $qr = $this->createQr();
        $first = $this->registrationPayload($qr);
        $other = array_replace($first, ['request_id' => (string) Str::uuid(), 'number' => 'REG-OTHER']);
        $this->serverPost('', $first)->assertConflict();
        $this->serverPost('/claim', $first)->assertOk();
        $this->serverPost('/claim', $other)->assertConflict();
        $this->serverPost('', $other)->assertConflict();
        $this->serverPost('', $first)->assertOk();
    }

    public function test_claim_has_a_fixed_deadline_and_completed_callback_can_be_retried_after_it(): void
    {
        $qr = $this->createQr();
        $callback = $this->registrationPayload($qr);
        unset($callback['patient']['doctor']);
        $this->travel(119)->seconds();
        $this->serverPost('/claim', $callback)->assertOk()->assertJsonPath('data.expires_in', 120);
        $this->travel(10)->seconds();
        $this->serverPost('/claim', $callback)->assertOk()->assertJsonPath('data.expires_in', 110);
        $this->serverPost('', $callback)->assertOk();
        $this->travel(121)->seconds();
        $callback['patient']['doctor'] = null;
        $this->serverPost('', $callback)->assertOk();
        $this->getJson('/anjungan/epasien/qr/'.$qr['session_id'])
            ->assertJsonPath('data.status', 'completed')->assertJsonPath('data.registration.patient.doctor', null);
    }

    public function test_phone_or_unauthenticated_caller_cannot_confirm_even_with_the_qr_token(): void
    {
        $qr = $this->createQr();
        $callback = $this->registrationPayload($qr);
        foreach (['', '/claim'] as $action) {
            $this->postJson('/api/anjungan/epasien/check-in'.$action, $callback)->assertUnauthorized();
            $this->postJson('/api/anjungan/epasien/check-in'.$action, $callback, ['Authorization' => 'Bearer wrong'])
                ->assertUnauthorized();
        }
        config(['anjungan.epasien_callback_token' => null]);
        $this->serverPost('', $callback)->assertStatus(503);
        $this->getJson('/anjungan/epasien/qr/'.$qr['session_id'])->assertJsonPath('data.status', 'pending');
    }

    public function test_invalid_or_incomplete_results_never_publish_a_receipt(): void
    {
        $qr = $this->createQr();
        $callback = $this->registrationPayload($qr);
        $this->serverPost('/claim', array_replace($callback, ['token' => str_repeat('0', 64)]))->assertNotFound();
        $this->serverPost('/claim', $callback)->assertOk();
        $this->serverPost('', array_replace($callback, ['number' => '']))
            ->assertUnprocessable()->assertJsonValidationErrors('number');
        $badPatient = array_replace($callback['patient'], ['date' => 'not-a-date']);
        $this->serverPost('', array_replace($callback, ['patient' => $badPatient]))
            ->assertUnprocessable()->assertJsonValidationErrors('patient.date');
        $this->serverPost('', array_replace($callback, ['token' => str_repeat('0', 64)]))->assertNotFound();
        $this->getJson('/anjungan/epasien/qr/'.$qr['session_id'])
            ->assertJsonPath('data.status', 'processing')->assertJsonMissingPath('data.registration');
    }

    public function test_expired_qr_and_expired_processing_cannot_be_confirmed(): void
    {
        $qr = $this->createQr();
        $this->travel(120)->seconds();
        $this->getJson('/anjungan/epasien/qr/'.$qr['session_id'])->assertJsonPath('data.status', 'expired');
        $this->serverPost('/claim', $this->registrationPayload($qr))->assertGone();
        $qr = $this->createQr();
        $callback = $this->registrationPayload($qr);
        $this->serverPost('/claim', $callback)->assertOk();
        $this->travel(120)->seconds();
        $this->serverPost('', $callback)->assertGone();
        $this->getJson('/anjungan/epasien/qr/'.$qr['session_id'])
            ->assertJsonPath('data.status', 'expired')->assertJsonMissingPath('data.registration');
    }

    public function test_new_qr_cancels_the_old_one_and_closing_removes_registration_details(): void
    {
        $old = $this->createQr();
        $new = $this->createQr();
        $this->serverPost('/claim', $this->registrationPayload($old))->assertGone();
        $callback = $this->registrationPayload($new);
        $this->serverPost('/claim', $callback)->assertOk();
        $this->serverPost('', $callback)->assertOk();
        $this->deleteJson('/anjungan/epasien/qr/'.$new['session_id'])->assertOk();
        $this->getJson('/anjungan/epasien/qr/'.$new['session_id'])
            ->assertJsonPath('data.status', 'cancelled')->assertJsonMissingPath('data.registration');
        $this->serverPost('', $callback)->assertGone();
    }

    public function test_another_kiosk_session_cannot_read_recreate_or_cancel_a_qr(): void
    {
        $qr = $this->createQr();
        $this->withCookie(config('session.cookie'), Str::random(40));
        $this->getJson('/anjungan/epasien/qr/'.$qr['session_id'])->assertNotFound();
        $this->deleteJson('/anjungan/epasien/qr/'.$qr['session_id'])->assertNotFound();
        $this->postJson('/anjungan/epasien/qr', ['request_id' => $qr['session_id']])->assertNotFound();
    }

    private function createQr(): array
    {
        $response = $this->postJson('/anjungan/epasien/qr', ['request_id' => (string) Str::uuid()])
            ->assertOk()->assertJsonPath('data.status', 'pending')
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->withCookie(config('session.cookie'), session()->getId());

        return $response->json('data');
    }

    private function registrationPayload(array $qr): array
    {
        $payload = json_decode($qr['qr_payload'], true, 512, JSON_THROW_ON_ERROR);

        return [
            'session_id' => $qr['session_id'], 'token' => $payload['token'],
            'request_id' => (string) Str::uuid(),
            'number' => 'REG-20261027-001', 'instruction' => 'Silakan menuju poliklinik.',
            'patient' => ['name' => 'Pasien Uji', 'clinic' => 'Poli Uji', 'doctor' => 'Dokter Uji', 'date' => '2026-10-27'],
        ];
    }

    private function serverPost(string $action, array $payload): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/anjungan/epasien/check-in'.$action, $payload,
            ['Authorization' => 'Bearer test-server-secret']);
    }
}
