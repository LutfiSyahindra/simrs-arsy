<?php

namespace App\Services\pelayanan\rajal;

use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Throwable;

/** Adapter for hospital E-Pasien / MJKN / VClaim middleware, not a direct BPJS client. */
class AnjunganGateway
{
    public function send(string $service, string $action, array $payload): array
    {
        $settings = config('anjungan.services.'.$service);
        if (! $settings || empty($settings['url']) || empty($settings['token'])) {
            $this->unavailable();
        }
        try {
            $client = Http::acceptJson()->asJson()->withToken($settings['token'])
                ->connectTimeout(5)->timeout(20)->withoutRedirecting();
            if (isset($payload['request_id'])) {
                $client = $client->withHeaders(['Idempotency-Key' => $payload['request_id']]);
            }
            // Do not automatically retry an operation that can issue a SEP or check in a patient.
            $response = $client->post(rtrim($settings['url'], '/').'/'.$action, $payload);
        } catch (Throwable $exception) {
            Log::warning('Gateway anjungan tidak tersedia.', ['service' => $service, 'action' => $action]);
            $this->unavailable();
        }
        if (in_array($response->status(), [404, 422], true)) {
            throw new HttpResponseException(response()->json([
                'message' => 'Data kunjungan belum dapat diverifikasi. Periksa kembali data Anda atau hubungi petugas admisi.',
            ], 422)->header('Cache-Control', 'no-store, private'));
        }
        if (! $response->successful()) {
            $this->unavailable();
        }
        $data = $response->json('data');
        $rules = $action === 'lookup' ? [
            'reference' => ['required', 'string', 'max:255'],
            'patient' => ['required', 'array:name,clinic,doctor,date'],
            'patient.name' => ['required', 'string', 'max:120'],
            'patient.clinic' => ['required', 'string', 'max:120'],
            'patient.doctor' => ['nullable', 'string', 'max:120'],
            'patient.date' => ['required', 'date_format:Y-m-d'],
        ] : [
            'success' => ['required', 'accepted'],
            'number' => ['required', 'string', 'max:64'],
            'instruction' => ['required', 'string', 'max:500'],
        ];
        $validator = Validator::make(is_array($data) ? $data : [], $rules);
        if ($validator->fails()) {
            $this->unavailable();
        }

        return $validator->validated();
    }

    private function unavailable(): never
    {
        throw new HttpResponseException(response()->json([
            'message' => 'Layanan ini belum dapat digunakan saat ini. Silakan hubungi petugas admisi untuk melanjutkan kunjungan Anda.',
        ], 503)->header('Cache-Control', 'no-store, private'));
    }
}
