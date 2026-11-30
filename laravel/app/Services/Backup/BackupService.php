<?php

namespace App\Services\Backup;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Phar;
use PharData;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Database dump and file archive with retention and an optional off-server copy (spec 23 §10, O-7).
 * The DB password travels only through the child process environment, never the command line or logs.
 */
final class BackupService
{
    private function disk(): Filesystem
    {
        return Storage::disk(config('frabrilike.backup.disk'));
    }

    private function dir(): string
    {
        return trim(config('frabrilike.backup.directory'), '/');
    }

    /** @return string path on the backup disk of the new dump */
    public function dumpDatabase(): string
    {
        $db = config('database.connections.'.config('database.default'));
        $binary = config('frabrilike.backup.mysqldump_path') ?: 'mysqldump';

        $command = [$binary, '--single-transaction', '--routines', '--triggers', '--no-tablespaces',
            '--default-character-set=utf8mb4', '--host='.$db['host'], '--port='.$db['port'],
            '--user='.$db['username'], $db['database']];
        if (! empty($db['unix_socket'])) {
            $command[] = '--socket='.$db['unix_socket'];
        }

        $process = new Process($command, null, ['MYSQL_PWD' => (string) ($db['password'] ?? '')], null, (float) config('frabrilike.backup.dump_timeout'));
        $tmp = tempnam(sys_get_temp_dir(), 'frabrilike-dump');
        $gz = gzopen($tmp, 'wb9');
        if ($gz === false) {
            throw new RuntimeException('Cannot open a temporary file for the dump.');
        }

        try {
            $process->run(function (string $type, string $chunk) use ($gz): void {
                if ($type === Process::OUT) {
                    gzwrite($gz, $chunk);
                }
            });
        } finally {
            gzclose($gz);
        }

        if (! $process->isSuccessful()) {
            @unlink($tmp);

            throw new RuntimeException('mysqldump failed: '.trim($process->getErrorOutput()));
        }

        $path = $this->dir().'/frabrilike-'.now(config('frabrilike.backup.timezone'))->format('Ymd').'.sql.gz';

        return $this->store($tmp, $path);
    }

    /** Archives the public and private disks (images and payment proofs), leaving the backups folder out. */
    public function archiveFiles(): string
    {
        $base = tempnam(sys_get_temp_dir(), 'frabrilike-files');
        $tar = $base.'.tar';
        $archive = new PharData($tar);
        $count = 0;

        foreach (['public', 'private'] as $name) {
            $disk = Storage::disk($name);
            foreach ($disk->allFiles() as $file) {
                if ($name === config('frabrilike.backup.disk') && str_starts_with($file, $this->dir().'/')) {
                    continue;
                }
                $archive->addFile($disk->path($file), $name.'/'.$file);
                $count++;
            }
        }
        if ($count === 0) {
            $archive->addFromString('EMPTY', "No files were stored on this date.\n");
        }

        $archive->compress(Phar::GZ);
        unset($archive);
        @unlink($tar);
        @unlink($base);

        $path = $this->dir().'/frabrilike-files-'.now(config('frabrilike.backup.timezone'))->format('Ymd').'.tar.gz';

        return $this->store($tar.'.gz', $path);
    }

    /** Deletes the oldest files of one kind beyond the keep count. @return int number deleted */
    public function prune(string $prefix, int $keep): int
    {
        $files = collect($this->disk()->files($this->dir()))
            ->filter(fn (string $f) => preg_match('#/'.preg_quote($prefix, '#').'\d{8}\.#', '/'.$f) === 1)
            ->sort()->values();
        $stale = $files->slice(0, max(0, $files->count() - max(1, $keep)));
        $stale->each(fn (string $f) => $this->disk()->delete($f));

        return $stale->count();
    }

    /** Copies a stored backup to the off-server disk. Failure is logged and reported, never thrown. */
    public function copyOffsite(string $path): bool
    {
        $name = config('frabrilike.backup.offsite_disk');
        if (! $name) {
            return false;
        }
        try {
            $stream = $this->disk()->readStream($path);
            $target = trim(config('frabrilike.backup.offsite_directory'), '/').'/'.basename($path);

            return (bool) Storage::disk($name)->writeStream($target, $stream);
        } catch (Throwable $e) {
            Log::error('Off-server backup copy failed', ['exception' => $e::class, 'message' => $e->getMessage()]);

            return false;
        }
    }

    private function store(string $localFile, string $path): string
    {
        if (! is_file($localFile) || filesize($localFile) === 0) {
            @unlink($localFile);

            throw new RuntimeException('The backup came out empty.');
        }
        $stream = fopen($localFile, 'rb');
        $ok = $this->disk()->writeStream($path, $stream);
        fclose($stream);
        @unlink($localFile);
        if (! $ok) {
            throw new RuntimeException('The backup disk refused the write.');
        }

        return $path;
    }
}
