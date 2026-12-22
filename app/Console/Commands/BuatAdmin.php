<?php

namespace App\Console\Commands;

use App\Domain\Access\AccountService;
use App\Domain\Access\Audit;
use App\Domain\Support\Format;
use App\Models\User;
use Illuminate\Console\Command;

class BuatAdmin extends Command
{
    protected $signature = 'admin:buat {nama} {telepon}';

    protected $description = 'Membuat akun admin dengan kata sandi sementara';

    public function handle(AccountService $accounts): int
    {
        $phone = Format::phone($this->argument('telepon'));
        if (! preg_match('/^0\d{8,13}$/', (string) $phone) || User::where('login_phone', $phone)->exists()) {
            $this->error('Nomor HP tidak valid atau sudah digunakan.');

            return self::FAILURE;
        }
        $user = User::create(['name' => Format::name($this->argument('nama')), 'login_phone' => $phone, 'password_hash' => '!', 'role' => 'admin']);
        $this->info('Kata sandi sementara: '.$accounts->issueTemporaryPassword($user));
        Audit::record(null, 'user.created', 'user', $user->id, ['role' => 'admin', 'via' => 'console']);

        return self::SUCCESS;
    }
}
