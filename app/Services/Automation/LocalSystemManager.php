<?php

declare(strict_types=1);

namespace App\Services\Automation;

use RuntimeException;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

final class LocalSystemManager
{
    public function startUpdateCheck(): void
    {
        if (app()->runningUnitTests() || PHP_OS_FAMILY !== 'Windows') return;
        $this->startWindowsArtisanProcess(['dimensimatic:check-update'], storage_path('app/update-check.pid'), storage_path('logs/update-check.log'), storage_path('logs/update-check-error.log'));
    }

    public function startAutomaticScheduler(): void
    {
        if (app()->environment('testing') || PHP_OS_FAMILY !== 'Windows') return;
        $path = storage_path('app/desktop-scheduler.pid');
        $pid = is_file($path) ? (int) trim((string) file_get_contents($path)) : 0;
        if ($pid > 0 && $this->windowsPidIsOurs($pid, 'php.exe', true, 'schedule:work')) return;
        $this->startWindowsArtisanProcess(['schedule:work', '--no-interaction'], $path,
            storage_path('logs/automatic-scheduler.log'), storage_path('logs/automatic-scheduler-error.log'));
    }

    /** A short-lived display snapshot; operational Start/Stop checks always use status(). */
    public function displayStatus(): array
    {
        if (app()->environment('testing')) {
            return $this->status();
        }

        return Cache::store('file')->remember($this->displayStatusKey(), 5, fn (): array => $this->status());
    }

    private function displayStatusKey(): string
    {
        return 'local-system-display:'.sha1(base_path().'|'.config('automation.local_server_url').'|'.config('automation.worker_url'));
    }

    /** @return array{server: bool, worker: bool, release_workers: int, status_workers: int, cms_workers: int, queues_online: bool, worker_slots: int, browser_slots: int} */
    public function status(): array
    {
        // PID files plus tasklist.exe: WMIC no longer exists on Windows 11 and PowerShell
        // can fail to start, so neither may decide whether a queue worker is online.
        $releaseWorkers = $this->queueWorkerCount('release-automation');
        $statusWorkers = $this->queueWorkerCount('status-checks');
        $cmsWorkers = $this->queueWorkerCount('cms-verification');

        return [
            'server' => $this->serverIsOnline(),
            'worker' => $this->workerIsOnline(),
            'release_workers' => $releaseWorkers,
            'status_workers' => $statusWorkers,
            'cms_workers' => $cmsWorkers,
            'queues_online' => $releaseWorkers > 0 && $statusWorkers > 0 && $cmsWorkers > 0,
            'worker_slots' => (int) config('automation.release_queue_workers', 2),
            'browser_slots' => (int) config('automation.browser_concurrency', 2),
        ];
    }

    /** @return array{server: bool, worker: bool, message: string} */
    public function start(): array
    {
        Cache::store('file')->forget($this->displayStatusKey());
        if (app()->environment('testing')) {
            return [...$this->status(), 'message' => 'Worker tidak dinyalakan pada lingkungan pengujian.'];
        }

        if (! $this->serverIsOnline()) {
            $this->startServer();
        }
        if (! $this->workerIsOnline()) {
            $this->startWorker();
        }
        $this->startQueueWorkers();

        // A slow PC can need much longer than 10s to boot PHP, Node and the queue workers.
        $deadline = microtime(true) + 60;
        $retried = false;
        do {
            usleep(500_000);
            $status = $this->status();
            if ($status['server'] && $status['worker'] && $status['queues_online']) {
                return [...$status, 'message' => 'Server, browser worker, dan queue worker berhasil dinyalakan.'];
            }
            if (! $retried && microtime(true) > $deadline - 35) {
                // One more launch attempt for whatever is still down (starters skip live processes).
                $retried = true;
                try {
                    if (! $status['server']) $this->startServer();
                    if (! $status['worker']) $this->startWorker();
                    if (! $status['queues_online']) $this->startQueueWorkers();
                } catch (\Throwable) {
                }
            }
        } while (microtime(true) < $deadline);

        $down = array_keys(array_filter(['server' => $status['server'], 'browser worker' => $status['worker'], 'queue worker' => $status['queues_online']], fn ($up) => ! $up));
        $logs = storage_path('logs/');
        throw new RuntimeException('Belum merespons setelah 60 detik: '.implode(', ', $down).'. app-service-error: '.$this->logTail($logs.'app-service-error.log', 5)
            .' || automation-worker-error: '.$this->logTail($logs.'automation-worker-error.log', 5)
            .' || launcher-worker-error: '.$this->logTail($logs.'launcher-worker-error.log', 5)
            .' || antrean: '.$this->queueDiagnostics());
    }

    /** Stop only the local browser worker process; the web server stays online. */
    public function stop(): array
    {
        Cache::store('file')->forget($this->displayStatusKey());
        if (app()->environment('testing')) {
            return [...$this->status(), 'message' => 'Worker tidak dihentikan pada lingkungan pengujian.'];
        }

        $stopped = false;
        $pidFile = storage_path('app/automation-worker.pid');
        if (is_file($pidFile)) {
            $pid = (int) trim((string) file_get_contents($pidFile));
            if ($pid > 0 && PHP_OS_FAMILY === 'Windows') {
                if ($this->windowsPidIsOurs($pid, 'php.exe', true)) {
                    $this->killTree($pid);
                    $stopped = true;
                }
            }
            @unlink($pidFile);
        }
        // The desktop host starts the browser worker itself and records its node.exe PID separately.
        $desktopPidFile = storage_path('app/automation-worker-desktop.pid');
        if (PHP_OS_FAMILY === 'Windows' && is_file($desktopPidFile)) {
            $desktopPid = (int) trim((string) file_get_contents($desktopPidFile));
            if ($this->windowsPidIsOurs($desktopPid, 'node.exe')) {
                $this->killTree($desktopPid);
                $stopped = true;
            }
            @unlink($desktopPidFile);
        }

        // A worker can outlive its PID file after a desktop restart. Stop any
        // remaining local SoundOn worker as well, without loading PowerShell
        // or touching unrelated Node services on the computer.
        if (PHP_OS_FAMILY === 'Windows') {
            foreach ($this->windowsBrowserWorkerProcessIds() as $processId) {
                $this->killTree($processId);
                $stopped = true;
            }
        }

        return [...$this->status(), 'message' => $stopped ? 'Worker berhasil dihentikan.' : 'Worker sudah berhenti.'];
    }

    /** Start the durable Laravel queue workers used by collection, upload, verification, and checks. */
    public function startQueueWorkers(): void
    {
        Cache::store('file')->forget($this->displayStatusKey());
        if (app()->environment('testing') || PHP_OS_FAMILY !== 'Windows') {
            return;
        }

        if ($this->queueWorkerCount('release-automation') === 0) {
            $this->startQueueWorker('release-automation,default', 'release-worker.log', 'release-worker-error.log');
        }
        if ($this->queueWorkerCount('cms-verification') === 0) {
            $this->startQueueWorker('cms-verification', 'cms-worker.log', 'cms-worker-error.log');
        }
        // Own worker so UPC/ISRC updates never wait behind a long SoundOn Submit; not required for "online".
        if ($this->queueWorkerCount('identifier-updates') === 0) {
            $this->startQueueWorker('identifier-updates', 'identifier-worker.log', 'identifier-worker-error.log');
        }
        if ($this->queueWorkerCount('status-checks') === 0) {
            $this->startQueueWorker('status-checks', 'status-worker.log', 'status-worker-error.log');
        }
    }

    /** Stop every local queue process for the requested queues, including an older process without a PID file. */
    public function stopQueueWorkers(?array $queues = null): void
    {
        Cache::store('file')->forget($this->displayStatusKey());
        if (app()->environment('testing') || PHP_OS_FAMILY !== 'Windows') {
            return;
        }

        foreach ($queues ?? ['release-automation', 'status-checks', 'cms-verification', 'identifier-updates'] as $queue) {
            $pidFile = $this->queueWorkerPidFile((string) $queue);
            if (is_file($pidFile)) {
                $pid = (int) trim((string) file_get_contents($pidFile));
                if ($pid > 0 && $this->windowsPidIsOurs($pid, 'php.exe', true)) {
                    // The recorded PID supervises a child Artisan process.
                    // Stop its tree so the old child cannot retain the queue.
                    $this->killTree($pid);
                }
                @unlink($pidFile);
            }
            // A detached Artisan child can become orphaned from its recorded
            // supervisor PID. Terminate every exact queue process discovered
            // through WMIC so Stop followed by Ambil starts a clean consumer.
            foreach ($this->windowsQueueProcessIds((string) $queue) as $processId) {
                $this->killTree($processId);
            }

        }
    }

    /** Stop the browser worker and both Laravel queue workers without stopping the web server. */
    public function stopAllWorkers(): array
    {
        $this->stopQueueWorkers();
        $browser = $this->stop();

        return [...$this->status(), 'message' => 'Browser worker dan seluruh queue worker berhasil dihentikan. '.$browser['message']];
    }

    /** A slow taskkill must not abort the stop; callers check status() for what is still running. */
    private function killTree(int $pid): void
    {
        try {
            (new Process(['taskkill.exe', '/PID', (string) $pid, '/T', '/F']))->setTimeout(15)->run();
        } catch (ProcessTimedOutException) {
            logger()->warning('taskkill_timed_out', ['pid' => $pid]);
        }
    }

    private function workerIsOnline(): bool
    {
        $url = parse_url((string) config('automation.worker_url'));
        $host = (string) ($url['host'] ?? '127.0.0.1');
        $port = (int) ($url['port'] ?? 3112);
        $socket = @fsockopen($host, $port, $errorCode, $errorMessage, 0.35);
        if (! is_resource($socket)) {
            return false;
        }
        fclose($socket);

        return true;
    }

    private function serverIsOnline(): bool
    {
        $url = parse_url((string) config('automation.local_server_url'));
        $host = (string) ($url['host'] ?? '127.0.0.1');
        $port = (int) ($url['port'] ?? (($url['scheme'] ?? 'http') === 'https' ? 443 : 80));
        $socket = @fsockopen($host, $port, $errorCode, $errorMessage, 0.35);
        if (! is_resource($socket)) {
            return false;
        }
        fclose($socket);

        return true;
    }

    private function queueWorkerCount(string $queue): int
    {
        if (app()->environment('testing') || PHP_OS_FAMILY !== 'Windows') {
            return 0;
        }

        $pidFile = $this->queueWorkerPidFile($queue);
        // A runner that finds the ownership lock taken exits silently without a PID file, so a held
        // lock means a live owner even when the PID file is missing or stale.
        if (! is_file($pidFile)) {
            return $this->queueLockHeld($pidFile) || $this->windowsQueueProcessExists($queue) ? 1 : 0;
        }
        $pid = (int) trim((string) file_get_contents($pidFile));
        $alive = $pid > 0 && $this->windowsPidIsOurs($pid, 'php.exe');
        if (! $alive && ! $this->queueLockHeld($pidFile)) {
            @unlink($pidFile);

            return 0;
        }

        return 1;
    }

    private function queueLockHeld(string $pidFile): bool
    {
        $handle = @fopen($pidFile.'.lock', 'c');
        if ($handle === false) {
            return false;
        }
        $free = flock($handle, LOCK_EX | LOCK_NB);
        if ($free) {
            flock($handle, LOCK_UN);
        }
        fclose($handle);

        return ! $free;
    }

    /** One line per queue for the failure message: PID file, lock and the newest worker log tails. */
    private function queueDiagnostics(): string
    {
        $parts = [];
        foreach (['release-automation', 'status-checks', 'cms-verification', 'identifier-updates'] as $queue) {
            $pidFile = $this->queueWorkerPidFile($queue);
            $logs = is_file($pidFile.'.logs.json') ? (array) json_decode((string) file_get_contents($pidFile.'.logs.json'), true) : [];
            $tails = [];
            foreach (['stderr', 'stdout'] as $key) {
                $path = (string) ($logs[$key] ?? '');
                $tails[] = $key.': '.($path === '' ? '(tidak ada)' : $this->logTail(str_contains($path, DIRECTORY_SEPARATOR) || str_contains($path, '/') ? $path : storage_path('logs/'.$path), 4));
            }
            $parts[] = $queue.' [pid='.(is_file($pidFile) ? trim((string) file_get_contents($pidFile)) : 'tidak ada')
                .', lock='.($this->queueLockHeld($pidFile) ? 'dipegang' : 'bebas').', '.implode('; ', $tails).']';
        }

        return implode(' || ', $parts);
    }

    /** @return list<int> PIDs of running processes with this image name. Needs only tasklist.exe, present on every Windows. */
    private function windowsLivePids(string $image): array
    {
        $process = new Process(['tasklist.exe', '/FI', 'IMAGENAME eq '.$image, '/FO', 'CSV', '/NH']);
        $process->setTimeout(10)->run();
        preg_match_all('/^"[^"]+","(\d+)"/m', $process->getOutput(), $matches);

        return array_map('intval', $matches[1]);
    }

    /**
     * Whether a PID file's process is alive. Liveness comes from tasklist; the command line
     * (WMIC/PowerShell, optional) only guards against a recycled PID when killing or restarting.
     */
    private function windowsPidIsOurs(int $pid, string $image, bool $verifyCommandLine = false, string $mustContain = ''): bool
    {
        if ($pid < 1 || ! in_array($pid, $this->windowsLivePids($image), true)) {
            return false;
        }
        if (! $verifyCommandLine) {
            return true;
        }
        $record = $this->windowsProcessCommandLine($pid);
        if (! str_contains($record, 'ProcessId=')) {
            return true; // The command line is unreadable on this PC; trust the PID file.
        }

        return $this->ownsWindowsProcess($record) && ($mustContain === '' || str_contains($record, $mustContain));
    }

    private function windowsQueueProcessExists(string $queue): bool
    {
        // The detached supervisor and Artisan child can stay healthy even if
        // an older supervisor removes a freshly replaced PID file. WMIC is
        // available on the supported Windows host and does not load the
        // managed PowerShell runtime that is broken on this machine.
        return $this->windowsQueueProcessIds($queue) !== [];
    }

    /** WMIC is optional on current Windows 11 builds, so read the same fields through CIM. */
    private function windowsProcessRecords(string $filter): string
    {
        $cache = Cache::store('file');
        // PowerShell fails to start on some PCs (error 8009001d); do not retry it on every poll.
        if ($cache->get('windows-process-inventory-unavailable')) {
            return '';
        }
        $script = 'Get-CimInstance Win32_Process -Filter "'.$filter.'" | ForEach-Object { "CommandLine=$($_.CommandLine)"; "ExecutablePath=$($_.ExecutablePath)"; "ProcessId=$($_.ProcessId)"; "" }';
        $process = new Process(['powershell.exe', '-NoProfile', '-NonInteractive', '-Command', $script]);
        try {
            $process->setTimeout(15)->run();
        } catch (ProcessTimedOutException) {
            // Same as a PowerShell that cannot start: fall back to the PID files.
        }
        if (! $process->isSuccessful()) {
            $cache->put('windows-process-inventory-unavailable', true, 600);

            return '';
        }

        return $process->getOutput();
    }

    private function windowsProcessCommandLine(int $processId): string
    {
        return $this->windowsProcessRecords('ProcessId='.$processId);
    }

    private function ownsWindowsProcess(string $record): bool
    {
        $record = strtolower(str_replace('\\', '/', $record));
        foreach (['runtime/php/php.exe', 'runtime/node/node.exe', 'bootstrap/app.php', 'artisan', 'automation-worker/dist/server.js'] as $relativePath) {
            $path = strtolower(str_replace('\\', '/', base_path($relativePath)));
            if (preg_match('/(?:^|[\s"=])'.preg_quote($path, '/').'(?:$|[\s"])/', $record) === 1) {
                return true;
            }
        }

        return false;
    }

    /** @return list<array{pid: int, record: string}> */
    private function windowsOwnedProcesses(string $name): array
    {
        $output = $this->windowsProcessRecords("Name='".$name."'");
        $processes = [];
        foreach (preg_split('/\n{2,}/', trim(str_replace("\r", '', $output))) ?: [] as $record) {
            if ($this->ownsWindowsProcess($record) && preg_match('/ProcessId=(\d+)/', $record, $match)) {
                $processes[] = ['pid' => (int) $match[1], 'record' => $record];
            }
        }

        return $processes;
    }

    /** @return list<int> */
    private function windowsBrowserWorkerProcessIds(): array
    {
        return array_column(array_filter($this->windowsOwnedProcesses('node.exe'),
            fn (array $process): bool => str_contains($process['record'], 'server.js')), 'pid');
    }

    /** @return list<int> */
    private function windowsQueueProcessIds(string $queue): array
    {
        return array_column(array_filter($this->windowsOwnedProcesses('php.exe'),
            fn (array $process): bool => str_contains($process['record'], 'queue:work')
                && preg_match('/--queue='.preg_quote($queue, '/').'(?:,|[\s"]|$)/', $process['record']) === 1), 'pid');
    }

    private function startQueueWorker(string $queue, string $outputLog, string $errorLog): void
    {
        $pidFile = $this->queueWorkerPidFile(explode(',', $queue)[0]);
        $this->startWindowsArtisanProcess(
            ['queue:work', 'database', '--queue='.$queue, '--sleep=2', '--tries=3', '--timeout=2700'],
            $pidFile,
            storage_path('logs/'.$outputLog),
            storage_path('logs/'.$errorLog),
        );
    }

    private function queueWorkerPidFile(string $queue): string
    {
        return storage_path('app/'.match ($queue) { 'release-automation' => 'release-queue-worker.pid', 'cms-verification' => 'cms-queue-worker.pid', 'identifier-updates' => 'identifier-queue-worker.pid', default => 'status-queue-worker.pid' });
    }

    private function startWorker(): void
    {
        $directory = base_path('automation-worker');
        $entrypoint = $directory.DIRECTORY_SEPARATOR.'dist'.DIRECTORY_SEPARATOR.'server.js';
        if (! is_file($entrypoint)) {
            throw new RuntimeException('Build worker tidak ditemukan. Jalankan npm run build terlebih dahulu.');
        }

        if (PHP_OS_FAMILY === 'Windows') {
            $node = (string) config('automation.node_binary', 'C:\\Program Files\\nodejs\\node.exe');
            $log = storage_path('logs/automation-worker.log');
            $pidFile = storage_path('app/automation-worker.pid');
            $this->startWindowsNodeProcess(
                $node,
                $directory,
                $pidFile,
                $log,
                storage_path('logs/automation-worker-error.log'),
            );

            return;
        }

        $process = new Process(['node', '--env-file=.env', 'dist/server.js'], $directory);
        $process->disableOutput();
        $process->setTimeout(null);
        $process->start();
    }

    private function startServer(): void
    {
        $url = parse_url((string) config('automation.local_server_url'));
        $host = (string) ($url['host'] ?? '127.0.0.1');
        $port = (int) ($url['port'] ?? 8012);
        $php = PHP_BINARY;
        $pidFile = storage_path('app/laravel-server.pid');
        $log = storage_path('logs/app-service.log');
        $errorLog = storage_path('logs/app-service-error.log');

        if (PHP_OS_FAMILY === 'Windows') {
            $this->startWindowsArtisanProcess(
                ['serve', '--host='.$host, '--port='.$port],
                $pidFile,
                $log,
                $errorLog,
            );

            return;
        }

        $process = new Process([$php, 'artisan', 'serve', '--host='.$host, '--port='.$port], base_path());
        $process->disableOutput();
        $process->setTimeout(null);
        $process->start();
    }

    /** @param array<int, string> $arguments */
    private function startWindowsArtisanProcess(array $arguments, string $pidFile, string $outputLog, string $errorLog): void
    {
        [$outputLog, $errorLog] = $this->uniqueWorkerLogs($pidFile, $outputLog, $errorLog);
        $this->startDetachedWindowsProcess(array_merge([base_path('bootstrap/app.php'), '--queue-runner', $pidFile], $arguments), $pidFile, $outputLog, $errorLog);
    }

    /** @param array<int, string> $wrapperArguments */
    private function startDetachedWindowsProcess(array $wrapperArguments, string $pidFile, string $outputLog, string $errorLog): void
    {
        if ($this->startDirectWindowsProcess($wrapperArguments, $pidFile, $outputLog, $errorLog)) {
            return;
        }

        // The cmd launcher exited 1 on some Windows PCs before it created the worker's
        // error log, so the worker never started and nothing explained why. PowerShell's
        // Start-Process starts the detached worker directly, creates both logs itself,
        // and reports a real failure. The script is passed encoded to avoid quoting issues.
        $list = implode(',', array_map(fn (string $value): string => $this->psString('"'.$value.'"'), $wrapperArguments));
        $script = '$ErrorActionPreference = "Stop"; $p = Start-Process -FilePath '.$this->psString(PHP_BINARY)
            .' -ArgumentList @('.$list.') -WorkingDirectory '.$this->psString(base_path())
            .' -WindowStyle Hidden -RedirectStandardOutput '.$this->psString($outputLog)
            .' -RedirectStandardError '.$this->psString($errorLog).' -PassThru; if ($null -eq $p) { exit 2 }; exit 0';
        $encoded = base64_encode((string) iconv('UTF-8', 'UTF-16LE', $script));
        $command = ['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-EncodedCommand', $encoded];

        // A launch can fail transiently while a previous worker is still releasing its files.
        $process = new Process($command, base_path());
        $process->setTimeout(20);
        $process->run();
        if (! $process->isSuccessful()) {
            usleep(2_000_000);
            $process = new Process($command, base_path());
            $process->setTimeout(20);
            $process->run();
        }
        if (! $process->isSuccessful()) {
            // The worker may still have claimed its PID file before the launcher reported failure.
            if ($this->waitForPidFile($pidFile)) {
                return;
            }
            throw new \RuntimeException('Worker queue gagal dinyalakan (exit '.$process->getExitCode().'). Log: '.$outputLog.' dan '.$errorLog.'. Output: '.trim($process->getOutput().$process->getErrorOutput()).'. Isi error log: '.$this->logTail($errorLog));
        }
    }

    /**
     * Starts php.exe directly, with no cmd or PowerShell: on some Windows 11 PCs cmd exits 1 and
     * PowerShell fails with 8009001d (reports 62e2c3b0, 01ec31a8, 4810b003). The child outlives this request.
     * Returns false only when the process could not be created at all, so a shell launcher can be tried.
     *
     * @param array<int, string> $wrapperArguments
     */
    private function startDirectWindowsProcess(array $wrapperArguments, string $pidFile, string $outputLog, string $errorLog): bool
    {
        $handle = @proc_open(
            array_merge([PHP_BINARY], $wrapperArguments),
            [0 => ['file', 'NUL', 'r'], 1 => ['file', $outputLog, 'a'], 2 => ['file', $errorLog, 'a']],
            $pipes,
            base_path(),
            null,
            ['bypass_shell' => true, 'create_process_group' => true],
        );
        if (! is_resource($handle)) {
            return false;
        }
        // Never proc_close() here: it would wait for the worker to exit.
        for ($i = 0; $i < 10; $i++) {
            if (is_file($pidFile) && trim((string) file_get_contents($pidFile)) !== '') {
                return true;
            }
            $state = proc_get_status($handle);
            if (! $state['running']) {
                if ($state['exitcode'] === 0) {
                    return true; // The runner found the queue already owned by a live worker.
                }
                throw new \RuntimeException('Worker gagal dinyalakan (exit '.$state['exitcode'].'). Log: '.$outputLog.' dan '.$errorLog.'. Isi error log: '.$this->logTail($errorLog));
            }
            usleep(500_000);
        }

        return true;
    }

    private function psString(string $value): string
    {
        return "'".str_replace("'", "''", $value)."'";
    }

    private function waitForPidFile(string $pidFile): bool
    {
        for ($i = 0; $i < 10; $i++) {
            if (is_file($pidFile) && trim((string) file_get_contents($pidFile)) !== '') {
                return true;
            }
            usleep(500_000);
        }

        return false;
    }

    private function logTail(string $path, int $lines = 15): string
    {
        if (! is_file($path)) {
            return '(tidak ada)';
        }

        return implode(' | ', array_slice(file($path, FILE_IGNORE_NEW_LINES) ?: [], -$lines)) ?: '(kosong)';
    }

    private function startWindowsNodeProcess(string $node, string $directory, string $pidFile, string $outputLog, string $errorLog): void
    {
        [$outputLog, $errorLog] = $this->uniqueWorkerLogs($pidFile, $outputLog, $errorLog);
        // Same launch path as the queue worker: a cmd launcher could fail before its logs exist.
        $this->startDetachedWindowsProcess([base_path('bootstrap/app.php'), '--node-runner', $pidFile, $directory, $node], $pidFile, $outputLog, $errorLog);
    }

    private function writeWindowsLauncher(string $name, string $command): string
    {
        $directory = storage_path('app');
        if (! is_dir($directory)) {
            mkdir($directory, 0700, true);
        }
        // cmd can retain the batch file while its detached child is alive.
        // Never overwrite a previous launcher's file during a restart.
        $launcher = $directory.DIRECTORY_SEPARATOR.pathinfo($name, PATHINFO_FILENAME).'-'.bin2hex(random_bytes(8)).'.cmd';
        file_put_contents($launcher, "@echo off\r\n".$command."\r\n", LOCK_EX);

        return $launcher;
    }

    private function uniqueWorkerLogs(string $pidFile, string $outputLog, string $errorLog): array
    {
        // Windows redirection opens files before START executes. A surviving
        // child holding the old log therefore prevents the new command from
        // starting at all. Use separate files for every attempt, including
        // attempts made by the desktop host.
        $suffix = '-'.date('Ymd-His').'-'.bin2hex(random_bytes(8)).'.log';
        $logs = [preg_replace('/\\.log$/', '', $outputLog).$suffix, preg_replace('/\\.log$/', '', $errorLog).$suffix];
        file_put_contents($pidFile.'.logs.json', json_encode(['stdout' => $logs[0], 'stderr' => $logs[1]], JSON_THROW_ON_ERROR), LOCK_EX);
        return $logs;
    }

    private function quoteWindowsArgument(string $value): string
    {
        return '"'.str_replace('"', '""', $value).'"';
    }
}
