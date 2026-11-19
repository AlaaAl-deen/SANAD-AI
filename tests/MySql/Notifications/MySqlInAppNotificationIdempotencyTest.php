<?php

namespace Tests\MySql\Notifications;

use App\Models\User;
use App\Modules\Notifications\Domain\InAppNotificationType;
use App\Modules\Notifications\Models\InAppNotification;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Tests\Support\MySqlIntegrationTestCase;

class MySqlInAppNotificationIdempotencyTest extends MySqlIntegrationTestCase
{
    use DatabaseMigrations;

    public function test_two_independent_workers_processing_the_same_event_create_one_notification(): void
    {
        $recipient = User::factory()->create();
        $eventId = 710001;
        $workers = [];

        try {
            foreach (['a', 'b'] as $workerId) {
                $workers[] = $this->startWorker([
                    (string) $recipient->id,
                    (string) $eventId,
                    'unused',
                    $workerId,
                ], $workerId);
            }

            foreach ($workers as &$worker) {
                stream_set_timeout($worker['pipes'][1], 30);
                $ready = fgets($worker['pipes'][1]);
                $this->assertSame("ready\n", $ready, 'Worker '.$worker['id'].' did not complete isolated bootstrap: '.$ready);
            }
            unset($worker);

            foreach ($workers as &$worker) {
                fwrite($worker['pipes'][0], "start\n");
                fclose($worker['pipes'][0]);
            }
            unset($worker);

            foreach ($workers as &$worker) {
                $this->awaitWorker($worker);
                $this->assertSame(0, $worker['exit_code'], 'Worker '.$worker['id'].' failed: '.$worker['stderr']);
                $result = json_decode(trim($worker['stdout']), true);
                $this->assertSame('processed', $result['status'] ?? null);
                $this->assertTrue($result['transaction_closed'] ?? false);
            }
            unset($worker);

            $this->assertSame(1, InAppNotification::query()
                ->where('recipient_account_id', $recipient->id)
                ->where('type', InAppNotificationType::InvitationCreated->value)
                ->where('event_key', 'care.invitation.created:710001:created')
                ->count());
        } finally {
            foreach ($workers as &$worker) {
                if (is_resource($worker['process'])) {
                    $status = proc_get_status($worker['process']);
                    if ($status['running']) {
                        if (is_resource($worker['pipes'][0])) {
                            fwrite($worker['pipes'][0], "abort\n");
                            fclose($worker['pipes'][0]);
                        }
                        @proc_terminate($worker['process']);
                    }
                    foreach ($worker['pipes'] as $pipe) {
                        if (is_resource($pipe)) {
                            fclose($pipe);
                        }
                    }
                    @proc_close($worker['process']);
                }
            }
            unset($worker);
        }
    }

    /** @param list<string> $arguments @return array<string, mixed> */
    private function startWorker(array $arguments, string $id): array
    {
        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, '-d', 'xdebug.mode=off', base_path('tests/Fixtures/in_app_notification_worker.php'), ...$arguments],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            base_path(),
        );
        $this->assertIsResource($process, 'Could not start notification worker '.$id.'.');
        stream_set_blocking($pipes[1], true);
        stream_set_blocking($pipes[2], true);

        return ['id' => $id, 'process' => $process, 'pipes' => $pipes, 'stdout' => '', 'stderr' => '', 'exit_code' => null];
    }

    /** @param array<string, mixed> $worker */
    private function awaitWorker(array &$worker): void
    {
        stream_set_timeout($worker['pipes'][1], 30);
        $line = fgets($worker['pipes'][1]);
        $worker['stdout'] = is_string($line) ? $line : '';
        $worker['stderr'] = stream_get_contents($worker['pipes'][2]);
        foreach ([1, 2] as $pipeId) {
            fclose($worker['pipes'][$pipeId]);
        }
        $status = proc_get_status($worker['process']);
        $worker['exit_code'] = $status['exitcode'];
        if ($status['running']) {
            @proc_terminate($worker['process']);
        }
        $closeCode = proc_close($worker['process']);
        if (! is_int($worker['exit_code']) || $worker['exit_code'] < 0) {
            $worker['exit_code'] = $closeCode;
        }
    }
}
