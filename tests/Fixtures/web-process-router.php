<?php

// Router for `php -S`: runs a Windows tool from a real web request, like the installed app does.
require __DIR__.'/../../vendor/autoload.php';
// In the app, loading .env puts some variables in $_SERVER, which turns on Symfony's filter.
$_SERVER['PATH'] = getenv('PATH');
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Http\Kernel::class)->bootstrap();
$process = new Symfony\Component\Process\Process(['tasklist.exe', '/FI', 'PID eq '.getmypid(), '/FO', 'CSV', '/NH']);
$process->run();
echo json_encode(['exit' => $process->getExitCode(), 'found' => str_contains($process->getOutput(), '"'.getmypid().'"')]);
