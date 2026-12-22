<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;

/** NFR-7. Kata sandi basis data dikirim lewat environment, bukan argumen proses. */
class BackupDatabase extends Command
{
    protected $signature = 'backup:database';

    protected $description = 'Membuat cadangan basis data terkompresi dan membuang cadangan yang melewati masa simpan';

    public function handle(): int
    {
        $db = config('database.connections.mysql');
        $dir = config('puskesmas.backup.directory');
        if (! is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        $target = $dir.DIRECTORY_SEPARATOR.'antrian-'.now()->format('Ymd-His').'.sql.gz';
        $partial = $target.'.partial';

        $process = new Process([
            config('puskesmas.backup.mysqldump'), '--no-defaults', '--single-transaction', '--set-gtid-purged=OFF', '--hex-blob',
            '--host='.$db['host'], '--port='.$db['port'], '--user='.$db['username'], $db['database'],
        ], null, ['MYSQL_PWD' => (string) $db['password']], null, 600);
        $gz = gzopen($partial, 'wb6');
        $tail = '';
        $process->run(function ($type, $data) use ($gz, &$tail) {
            if ($type === Process::OUT) {
                gzwrite($gz, $data);
                $tail = substr($tail.$data, -200);
            }
        });
        gzclose($gz);

        if (! $process->isSuccessful() || ! str_contains($tail, 'Dump completed')) {
            Log::critical('backup.failed', ['exit_code' => $process->getExitCode()]);
            $this->error('Cadangan gagal: '.trim($process->getErrorOutput()));

            return self::FAILURE;
        }
        rename($partial, $target);
        foreach (glob($dir.DIRECTORY_SEPARATOR.'antrian-*.sql.gz') as $file) {
            if ($file !== $target && filemtime($file) < now()->subDays(config('puskesmas.backup.keep_days'))->timestamp) {
                unlink($file);
            }
        }
        Log::info('backup.completed', ['bytes' => filesize($target)]);
        $this->info("Cadangan tersimpan: $target");

        return self::SUCCESS;
    }
}
