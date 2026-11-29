<?php

namespace App\Services\Automation;

use Illuminate\Support\Facades\Cache;

class UpdateAttemptState
{
    private function key(): string
    {
        return 'dimensimatic-update-attempt:'.sha1(base_path().'|'.config('automation.update_repository'));
    }

    public function read(): ?array
    {
        return Cache::store(app()->runningUnitTests() ? 'array' : 'file')->get($this->key());
    }

    public function record(string $version, string $stage, string $message): void
    {
        Cache::store(app()->runningUnitTests() ? 'array' : 'file')->put($this->key(), [
            'version' => $version, 'stage' => $stage, 'message' => $message, 'updated_at' => time(),
        ], now()->addDays(7));
        logger()->info('application_update_stage', ['version' => $version, 'stage' => $stage, 'message' => $message]);
    }
}
