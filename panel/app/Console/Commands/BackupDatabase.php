<?php

namespace App\Console\Commands;

use Google\Cloud\Storage\StorageClient;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

class BackupDatabase extends Command
{
    protected $signature = 'backup:database {upload?}';
    protected $description = '备份数据库，可选上传到 Google Cloud Storage';

    public function handle(): int
    {
        $database = DB::connection()->getConfig();
        $driver = $database['driver'];
        if (!in_array($driver, ['mysql', 'sqlite'], true)) {
            $this->error('数据库备份仅支持 MySQL 和 SQLite。');
            return self::FAILURE;
        }

        $upload = (bool) $this->argument('upload');
        $keyFile = config('cloud_storage.google_cloud.key_file');
        $bucketName = config('cloud_storage.google_cloud.storage_bucket');
        if ($upload && (blank($keyFile) || blank($bucketName))) {
            $this->error('缺少云端备份配置。');
            return self::FAILURE;
        }

        $name = now()->format('Y-m-d_H-i-s') . '_' . $driver . '_' . Str::random(12) . '_database_backup.sql';
        $directory = storage_path('backup');
        $dump = $directory . DIRECTORY_SEPARATOR . $name;
        $archive = $dump . '.gz';
        $oldUmask = umask(0077);
        $dumpComplete = false;

        try {
            File::ensureDirectoryExists($directory, 0700);
            if ($driver === 'mysql') {
                $this->dumpMySql($database, $dump);
            } else {
                $this->dumpSqlite($database['database'], $dump);
            }
            if (!is_file($dump) || filesize($dump) === 0) {
                throw new \RuntimeException('Database backup is empty.');
            }
            $dumpComplete = true;

            // Let gzip stream to disk and remove the original only after successful compression.
            (new Process(['gzip', '--', $dump]))->disableOutput()->mustRun();
            if (!$upload) {
                $this->info("数据库备份已保存到 {$archive}");
                return self::SUCCESS;
            }

            $storage = new StorageClient(['keyFilePath' => $keyFile]);
            $stream = fopen($archive, 'rb');
            if ($stream === false) {
                throw new \RuntimeException('Cannot read completed database backup.');
            }
            try {
                $storage->bucket($bucketName)->upload($stream, ['name' => 'backup/' . basename($archive)]);
            } finally {
                fclose($stream);
            }

            $this->info('数据库备份已上传。');
            if (!unlink($archive)) {
                $this->warn("请手动清理本地副本 {$archive}");
            }
            return self::SUCCESS;
        } catch (\Exception $e) {
            Log::channel('backup')->error('Database backup failed', ['exception' => $e::class]);
            $this->error('数据库备份未完成。');
            if (is_file($dump)) {
                $this->warn($dumpComplete ? "原始备份已保留于 {$dump}" : "请清理未完成的备份文件 {$dump}");
            } elseif (is_file($archive)) {
                $this->warn("本地备份已保留于 {$archive}");
            }
            return self::FAILURE;
        } finally {
            umask($oldUmask);
        }
    }

    private function dumpMySql(array $database, string $dump): void
    {
        $credentials = tmpfile();
        if ($credentials === false) {
            throw new \RuntimeException('Cannot create private database client configuration.');
        }

        try {
            $options = [
                'user' => $database['username'],
                'password' => $database['password'] ?? '',
            ];
            if (!empty($database['unix_socket'])) {
                $options['socket'] = $database['unix_socket'];
            } else {
                $options['host'] = $database['host'];
                $options['port'] = $database['port'];
            }
            $ssl = extension_loaded('pdo_mysql') ? ($database['options'][\PDO::MYSQL_ATTR_SSL_CA] ?? null) : null;
            if ($ssl !== null) {
                $options['ssl-ca'] = $ssl;
            }
            $settings = "[client]\n";
            foreach ($options as $key => $value) {
                $settings .= $key . '="' . addcslashes((string) $value, "\\\"\n\r\t") . "\"\n";
            }
            if (fwrite($credentials, $settings) !== strlen($settings) || !fflush($credentials)) {
                throw new \RuntimeException('Cannot write private database client configuration.');
            }

            $credentialsPath = stream_get_meta_data($credentials)['uri'];
            (new Process([
                'mysqldump', "--defaults-file={$credentialsPath}", '--single-transaction', '--quick',
                "--result-file={$dump}", '--', $database['database'],
            ]))->disableOutput()->mustRun();
        } finally {
            fclose($credentials);
        }
    }

    private function dumpSqlite(string $database, string $dump): void
    {
        $source = realpath($database);
        if ($source === false || !is_file($source)) {
            throw new \RuntimeException('SQLite file-based database is required for this command.');
        }
        $output = fopen($dump, 'xb');
        if ($output === false) {
            throw new \RuntimeException('Cannot create SQLite backup.');
        }
        $process = new Process(['sqlite3', '-batch', '-bail', '-readonly', $source, 'BEGIN;', '.dump']);
        try {
            $process->mustRun(function (string $type, string $bytes) use ($output, $process): void {
                if ($type === Process::OUT) {
                    if (fwrite($output, $bytes) !== strlen($bytes)) {
                        throw new \RuntimeException('Cannot write SQLite backup.');
                    }
                    $process->clearOutput();
                } else {
                    $process->clearErrorOutput();
                }
            });
            if (!fflush($output)) {
                throw new \RuntimeException('Cannot flush SQLite backup.');
            }
        } finally {
            if ($process->isRunning()) {
                $process->stop();
            }
            fclose($output);
        }
    }
}
