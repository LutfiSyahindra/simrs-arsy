<?php

namespace App\Http\Controllers\simrs\Pelayanan\anjungan;

use App\Http\Controllers\Controller;
use App\Services\pelayanan\rajal\AnjunganEpasienQr;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AnjunganEpasienQrController extends Controller
{
    public function store(Request $request, AnjunganEpasienQr $qr): JsonResponse
    {
        $data = $request->validate(['request_id' => ['required', 'uuid']]);

        return $this->json($qr->create($request->session()->getId(), $data['request_id']));
    }

    public function show(Request $request, string $id, AnjunganEpasienQr $qr): JsonResponse
    {
        return $this->json($qr->status($request->session()->getId(), $id));
    }

    public function destroy(Request $request, string $id, AnjunganEpasienQr $qr): JsonResponse
    {
        $qr->cancel($request->session()->getId(), $id);

        return $this->json(['status' => 'cancelled']);
    }

    public function complete(Request $request, AnjunganEpasienQr $qr): JsonResponse
    {
        $this->authenticate($request);
        $data = $request->validate($this->identityRules() + [
            'number' => ['required', 'string', 'max:64'],
            'instruction' => ['required', 'string', 'max:500'],
            'patient' => ['required', 'array:name,clinic,doctor,date'],
            'patient.name' => ['required', 'string', 'max:120'],
            'patient.clinic' => ['required', 'string', 'max:120'],
            'patient.doctor' => ['nullable', 'string', 'max:120'],
            'patient.date' => ['required', 'date_format:Y-m-d'],
        ]);
        $qr->complete($data);

        return $this->json(['status' => 'accepted']);
    }

    public function claim(Request $request, AnjunganEpasienQr $qr): JsonResponse
    {
        $this->authenticate($request);

        return $this->json($qr->claim($request->validate($this->identityRules())));
    }

    private function identityRules(): array
    {
        return [
            'session_id' => ['required', 'uuid'],
            'token' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/'],
            'request_id' => ['required', 'uuid'],
        ];
    }

    private function authenticate(Request $request): void
    {
        // This credential belongs only on the ePasien server, never in the phone app.
        $secret = config('anjungan.epasien_callback_token');
        if (! is_string($secret) || $secret === '') {
            throw new HttpResponseException(response()->json(['message' => 'Integrasi check-in E-Pasien belum dikonfigurasi.'], 503)
                ->header('Cache-Control', 'no-store, private'));
        }
        if (! hash_equals($secret, $request->bearerToken() ?? '')) {
            throw new HttpResponseException(response()->json(['message' => 'Akses tidak diizinkan.'], 401)
                ->header('Cache-Control', 'no-store, private'));
        }
    }

    private function json(array $data): JsonResponse
    {
        return response()->json(['data' => $data])->header('Cache-Control', 'no-store, private');
    }
}
