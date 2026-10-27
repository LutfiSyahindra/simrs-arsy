<?php

namespace App\Http\Controllers\simrs\Pelayanan\anjungan;

use App\Events\Pelayanan\AdmisiAnjunganEvent;
use App\Http\Controllers\Controller;
use App\Services\pelayanan\rajal\admisiService;
use App\Services\pelayanan\rajal\AnjunganGateway;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class AnjunganController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        return response()->view('simrs.pelayanan.anjungan.anjunganMain')
            ->header('Cache-Control', 'no-store, private');
    }

    public function admisi(Request $request, admisiService $service): JsonResponse
    {
        $data = $request->validate(['request_id' => ['required', 'uuid']]);
        $key = 'anjungan:admisi:'.hash('sha256', $request->session()->getId().$data['request_id']);
        try {
            $ticket = Cache::lock($key.':lock', 15)->block(5, function () use ($key, $service) {
                if ($existing = Cache::get($key)) {
                    return $existing;
                }
                $antrian = $service->generateNomorAntrian();
                $ticket = [
                    'number' => str_pad((string) $antrian->no_antrian, 3, '0', STR_PAD_LEFT),
                    'date' => (string) $antrian->tanggal,
                    'instruction' => 'Silakan menunggu hingga nomor Anda dipanggil di loket admisi.',
                ];
                // Save before broadcasting so a broadcast failure never creates a second ticket.
                Cache::put($key, $ticket, now()->addMinutes(10));
                try {
                    event(new AdmisiAnjunganEvent($antrian));
                } catch (Throwable $exception) {
                    Log::warning('Broadcast anjungan admisi tertunda.', ['exception' => get_class($exception)]);
                }

                return $ticket;
            });

            return $this->json(['data' => $ticket]);
        } catch (Throwable $exception) {
            Log::error('Layanan antrean anjungan gagal.', ['exception' => get_class($exception)]);

            return $this->json(['message' => 'Nomor antrean belum dapat diambil. Silakan coba lagi atau hubungi petugas admisi.'], 503);
        }
    }

    public function lookup(Request $request, string $service, AnjunganGateway $gateway): JsonResponse
    {
        $data = $request->validate($service === 'sep' ? [
            'card_number' => ['required', 'regex:/^\d{13}$/'],
            'reference_number' => ['required', 'string', 'min:4', 'max:40', 'regex:/^[A-Za-z0-9\/\-]+$/'],
        ] : [
            'booking_code' => ['required', 'string', 'min:4', 'max:64', 'regex:/^[A-Za-z0-9\/\-]+$/'],
        ], [
            'card_number.regex' => 'Nomor kartu BPJS harus terdiri dari 13 angka.',
            'booking_code.*' => 'Masukkan kode booking yang valid (4–64 karakter).',
            'reference_number.*' => 'Masukkan nomor rujukan atau surat kontrol yang valid.',
        ]);
        $request->session()->forget('anjungan.'.$service);
        $result = $gateway->send($service, 'lookup', $data);
        $request->session()->put('anjungan.'.$service, [
            'reference' => $result['reference'],
            'request_id' => (string) Str::uuid(),
            'expires_at' => now()->addMinutes(3)->timestamp,
        ]);

        return $this->json(['data' => $result['patient']]);
    }

    public function confirm(Request $request, string $service, AnjunganGateway $gateway): JsonResponse
    {
        $request->validate(['confirmed' => ['required', 'accepted']]);
        $visit = $request->session()->get('anjungan.'.$service);
        if (! $visit || $visit['expires_at'] < now()->timestamp) {
            throw ValidationException::withMessages(['visit' => 'Sesi verifikasi telah berakhir. Silakan masukkan kembali data Anda.']);
        }
        // The gateway must honor this stable key, including after network timeouts.
        $result = $gateway->send($service, 'confirm', [
            'reference' => $visit['reference'],
            'request_id' => $visit['request_id'],
        ]);

        return $this->json(['data' => $result]);
    }

    private function json(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status)->header('Cache-Control', 'no-store, private');
    }
}
