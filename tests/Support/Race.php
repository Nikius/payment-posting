<?php

declare(strict_types=1);

namespace PaymentPosting\Tests\Support;

use Closure;
use PDO;
use RuntimeException;

final class Race
{
    /**
     * The caller holds the contested rows in the gate transaction.
     * @param non-empty-list<array{string,string,int}> $inputs
     * @param null|Closure():void $whileBlocked
     * @return list<string> Outcomes in worker order.
     */
    public static function run(
        TestConnection $gate,
        array $inputs,
        string $locale = 'en_US',
        ?Closure $whileBlocked = null,
    ): array {
        $workers = [];
        try {
            foreach ($inputs as [$event, $payment, $minor]) {
                $process = proc_open(
                    [PHP_BINARY, __DIR__ . '/../Integration/worker.php', $event, $payment, (string) $minor, $locale],
                    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                    $pipes,
                );
                if (!is_resource($process)) {
                    throw new RuntimeException('Cannot start worker');
                }
                $workers[] = [$process, $pipes[1], $pipes[2]];
            }

            $deadline = microtime(true) + 10;
            do {
                $locks = [];
                foreach ($gate->select('SHOW FULL PROCESSLIST')->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $sql = $row['Info'] ?? '';
                    if (str_contains($sql, 'FROM payments') && str_contains($sql, 'FOR UPDATE')) {
                        $locks[$row['Id']] = true;
                    }
                }
                if (count($locks) === count($inputs)) {
                    break;
                }
                foreach ($workers as [$process, , $stderr]) {
                    if (!proc_get_status($process)['running']) {
                        throw new RuntimeException('Worker exited before barrier: ' . stream_get_contents($stderr));
                    }
                }
                if (microtime(true) >= $deadline) {
                    throw new RuntimeException('Did not observe all workers waiting for their payment locks');
                }
                usleep(10_000);
            } while (true);
            if ($whileBlocked !== null) {
                $whileBlocked();
            }
            $gate->commit();

            $outcomes = [];
            $deadline = microtime(true) + 10;
            foreach ($workers as [$process, $stdout, $stderr]) {
                while (proc_get_status($process)['running']) {
                    if (microtime(true) >= $deadline) {
                        throw new RuntimeException('Worker completion timeout');
                    }
                    usleep(10_000);
                }
                $output = stream_get_contents($stdout);
                $error = stream_get_contents($stderr);
                if (proc_close($process) !== 0 || $error !== '' || $output === false) {
                    throw new RuntimeException("Worker failed: $error $output");
                }
                $outcomes[] = $output;
            }

            return $outcomes;
        } finally {
            if ($gate->inTransaction()) {
                $gate->rollBack();
            }
            foreach ($workers as [$process, $stdout, $stderr]) {
                if (is_resource($process)) {
                    proc_terminate($process, 9);
                    proc_close($process);
                }
            }
        }
    }
}
