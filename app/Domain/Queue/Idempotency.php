<?php

namespace App\Domain\Queue;

use App\Domain\Support\Clock;
use App\Domain\Support\DomainError;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Menjalankan mutasi dalam satu transaksi bersama catatan idempotensinya.
 *
 * Kegagalan membatalkan catatan sekaligus mutasi, jadi kunci yang sama dapat dipakai ulang.
 * Hasil hanya menyimpan ID internal; respons dibangun kembali dari keadaan terkini.
 */
final class Idempotency
{
    /** @param Closure(): array $mutation */
    public function run(User $actor, string $action, string $key, array $payload, Closure $mutation): array
    {
        if (! preg_match('/^[A-Za-z0-9_-]{8,80}$/', $key)) {
            throw new DomainError('IDEMPOTENCY_KEY_REQUIRED', 'Permintaan tidak lengkap. Muat ulang halaman lalu coba lagi.', 422);
        }
        ksort($payload);
        $hash = hash_hmac('sha256', json_encode($payload), config('app.key'));
        $scope = ['actor_user_id' => $actor->id, 'action' => $action, 'idempotency_key' => $key];

        return DB::transaction(function () use ($scope, $hash, $mutation) {
            // INSERT menunggu transaksi lain yang memegang kunci yang sama sampai selesai.
            $fresh = DB::table('request_keys')->insertOrIgnore($scope + ['payload_hash' => $hash, 'created_at' => Clock::now()]);
            if (! $fresh) {
                $row = DB::table('request_keys')->where($scope)->first();
                if (! hash_equals($row->payload_hash, $hash)) {
                    throw new DomainError('IDEMPOTENCY_KEY_REUSED', 'Permintaan ini sudah dipakai untuk data yang berbeda. Muat ulang halaman lalu coba lagi.');
                }

                return json_decode($row->result, true) + ['replayed' => true];
            }
            $result = $mutation();
            DB::table('request_keys')->where($scope)->update(['result' => json_encode($result)]);

            return $result;
        }, 5);
    }
}
