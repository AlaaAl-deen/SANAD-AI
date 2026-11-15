<?php

namespace Tests\Concerns;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

trait InteractsWithOperationsLog
{
    protected string $operationsLogPath;

    protected function useTemporaryOperationsLog(): void
    {
        $this->operationsLogPath = storage_path('framework/testing/operations-'.Str::uuid7().'.log');

        File::ensureDirectoryExists(dirname($this->operationsLogPath));

        config([
            'logging.channels.operations_test' => [
                'driver' => 'single',
                'path' => $this->operationsLogPath,
                'level' => 'debug',
                'replace_placeholders' => false,
            ],
            'audit.operations_channel' => 'operations_test',
        ]);
    }

    protected function operationsLogContents(): string
    {
        return is_file($this->operationsLogPath) ? (string) file_get_contents($this->operationsLogPath) : '';
    }

    protected function deleteOperationsLog(): void
    {
        if (isset($this->operationsLogPath) && is_file($this->operationsLogPath)) {
            @unlink($this->operationsLogPath);
        }
    }
}
