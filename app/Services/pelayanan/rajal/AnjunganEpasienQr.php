<?php

namespace App\Services\pelayanan\rajal;

use Illuminate\Support\Facades\Cache;

class AnjunganEpasienQr
{
    private const LIFETIME = 120;

    private const RETENTION = 600;

    public function create(string $owner, string $id): array
    {
        $ownerKey = 'anjungan:epasien:owner:'.hash('sha256', $owner);

        return Cache::lock($ownerKey.':lock', 10)->block(3, function () use ($ownerKey, $owner, $id) {
            // Retrying a request must preserve the QR, including a completed check-in.
            if ($existing = Cache::get($this->key($id))) {
                $this->assertOwner($existing, $owner);

                return $this->view($existing, true);
            }

            if ($previous = Cache::get($ownerKey)) {
                $this->cancel($owner, $previous);
            }

            $visit = [
                'id' => $id,
                'owner' => hash('sha256', $owner),
                'token' => bin2hex(random_bytes(32)),
                'expires_at' => now()->timestamp + self::LIFETIME,
                'status' => 'pending',
            ];
            $this->save($visit);
            Cache::put($ownerKey, $id, self::LIFETIME + self::RETENTION);

            return $this->view($visit, true);
        });
    }

    public function status(string $owner, string $id): array
    {
        $visit = Cache::get($this->key($id));
        abort_unless($visit, 410, 'Sesi QR telah berakhir. Silakan buat QR baru.');
        $this->assertOwner($visit, $owner);

        return $this->view($visit);
    }

    public function cancel(string $owner, string $id): void
    {
        Cache::lock($this->key($id).':lock', 10)->block(3, function () use ($owner, $id) {
            $visit = Cache::get($this->key($id));
            if (! $visit) {
                return;
            }
            $this->assertOwner($visit, $owner);
            $visit['status'] = 'cancelled';
            unset($visit['result'], $visit['callback_id']);
            $this->save($visit);
        });
    }

    public function complete(array $data): void
    {
        Cache::lock($this->key($data['session_id']).':lock', 10)->block(3, function () use ($data) {
            $visit = Cache::get($this->key($data['session_id']));
            abort_unless($visit, 410, 'Sesi QR telah berakhir.');
            abort_unless(hash_equals($visit['token'], $data['token']), 404, 'Sesi QR tidak ditemukan.');
            $result = [
                'number' => $data['number'],
                'date' => $data['patient']['date'],
                'instruction' => $data['instruction'],
                'patient' => [
                    'name' => $data['patient']['name'],
                    'clinic' => $data['patient']['clinic'],
                    'doctor' => $data['patient']['doctor'] ?? null,
                    'date' => $data['patient']['date'],
                ],
            ];

            if ($visit['status'] === 'completed') {
                // Only an identical retry may acknowledge an already consumed QR.
                abort_unless($visit['callback_id'] === $data['request_id'] && $visit['result'] === $result,
                    409, 'QR ini sudah digunakan untuk registrasi lain.');

                return;
            }

            abort_unless(in_array($visit['status'], ['pending', 'processing'], true) && $visit['expires_at'] > now()->timestamp,
                410, 'QR sudah kedaluwarsa atau sesi telah ditutup.');
            abort_unless($visit['status'] === 'processing' && $visit['callback_id'] === $data['request_id'],
                409, 'Sesi QR belum dipesan untuk permintaan check-in ini.');
            $visit['status'] = 'completed';
            $visit['callback_id'] = $data['request_id'];
            $visit['result'] = $result;
            $this->save($visit);
        });
    }

    public function claim(array $data): array
    {
        return Cache::lock($this->key($data['session_id']).':lock', 10)->block(3, function () use ($data) {
            $visit = Cache::get($this->key($data['session_id']));
            abort_unless($visit, 410, 'Sesi QR telah berakhir.');
            abort_unless(hash_equals($visit['token'], $data['token']), 404, 'Sesi QR tidak ditemukan.');
            if (in_array($visit['status'], ['processing', 'completed'], true)) {
                abort_unless($visit['callback_id'] === $data['request_id'], 409, 'QR sudah digunakan untuk permintaan lain.');
                abort_unless($visit['status'] === 'completed' || $visit['expires_at'] > now()->timestamp,
                    410, 'Waktu konfirmasi check-in telah berakhir.');

                return $this->view($visit);
            }
            abort_unless($visit['status'] === 'pending' && $visit['expires_at'] > now()->timestamp,
                410, 'QR sudah kedaluwarsa atau sesi telah ditutup.');
            $visit['status'] = 'processing';
            $visit['callback_id'] = $data['request_id'];
            $visit['expires_at'] = now()->timestamp + self::LIFETIME;
            $this->save($visit);

            return $this->view($visit);
        });
    }

    private function view(array $visit, bool $includeQr = false): array
    {
        $status = $visit['status'];
        if (in_array($status, ['pending', 'processing'], true) && $visit['expires_at'] <= now()->timestamp) {
            $status = 'expired';
        }
        $data = [
            'session_id' => $visit['id'], 'status' => $status,
            'expires_at' => $visit['expires_at'],
            'expires_in' => max(0, $visit['expires_at'] - now()->timestamp),
        ];
        if ($includeQr && $status === 'pending') {
            // No patient information or middleware credential is encoded in the QR.
            $data['qr_payload'] = json_encode([
                'type' => 'epasien.checkin',
                'version' => 1,
                'session_id' => $visit['id'],
                'token' => $visit['token'],
            ], JSON_THROW_ON_ERROR);
        }
        if ($status === 'completed') {
            $data['registration'] = $visit['result'];
        }

        return $data;
    }

    private function assertOwner(array $visit, string $owner): void
    {
        abort_unless(hash_equals($visit['owner'], hash('sha256', $owner)), 404, 'Sesi QR tidak ditemukan.');
    }

    private function key(string $id): string
    {
        return 'anjungan:epasien:qr:'.$id;
    }

    private function save(array $visit): void
    {
        Cache::put($this->key($visit['id']), $visit,
            max(1, $visit['expires_at'] + self::RETENTION - now()->timestamp));
    }
}
