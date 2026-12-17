<?php

declare(strict_types=1);

namespace CodeMode\Process;

use CodeMode\Contracts\ToolBridge;
use CodeMode\ErrorType;
use CodeMode\Exceptions\RunnerUnavailable;
use CodeMode\Json;
use CodeMode\Limits;
use CodeMode\RunInputs;
use CodeMode\RunnerFault;
use CodeMode\RunResult;
use InvalidArgumentException;
use LogicException;
use Throwable;

/**
 * @internal One run of the engine over the stdin and stdout of a process:
 * the process runner (the engine binary) and the stdin bridge of the
 * sandbox runner (`docker run -i`). Engine protocol 2 (PROTOCOL.md).
 *
 * Time: the start of the process, until `ready`, is runner start and has
 * its own bound (start_timeout_ms). The program start is `ready`; timeoutMs
 * counts from it (rule 8.2). The engine ends a busy program itself at the
 * deadline; the host kills it at the deadline + KILL_AFTER_MS (rule 8.3).
 */
final class Exchange
{
    /** The host kills the engine this long after the deadline (rule 8.3 allows 1000 ms). */
    public const KILL_AFTER_MS = 800;

    private const CHUNK = 65_536;

    private const STDERR_BYTES = 8_192;

    /** @var resource|null */
    private $proc = null;

    /** @var array<int, resource> */
    private array $pipes = [];

    private string $stderr = '';

    /** Why the host ended the process: null, 'start' (no ready in time) or 'time' (the deadline passed). */
    private ?string $killed = null;

    /** @var array{exitcode: int|null, signal: int|null} */
    private array $exit = ['exitcode' => null, 'signal' => null];

    private int|float $spawnedAt = 0;

    private int|float|null $endedAt = null;

    /**
     * @param  list<string>  $command  the engine command; no shell
     * @param  array<string, string>  $env
     */
    public function __construct(
        private readonly string $driver,
        private readonly array $command,
        private readonly Session $session,
        private readonly ToolBridge $bridge,
        private readonly Limits $limits,
        private readonly RunInputs $inputs,
        private readonly int $startTimeoutMs,
        private readonly int $maxLineBytes,
        private readonly ?string $cwd = null,
        private readonly array $env = [],
        private readonly string $inputJson = 'null',
    ) {}

    /**
     * The run message of protocol 2 (one line with \n).
     *
     * @param  list<string>  $tools
     */
    public static function runMessage(string $nonce, string $source, array $tools, Limits $limits, RunInputs $inputs, int $maxLineBytes, string $inputJson = 'null'): string
    {
        try {
            return Json::encode([
                't' => 'run',
                'v' => Session::PROTOCOL,
                'nonce' => $nonce,
                'source' => $source,
                'tools' => $tools,
                'limits' => [
                    'timeoutMs' => $limits->timeoutMs,
                    'maxToolCalls' => $limits->maxToolCalls,
                    'maxOutputBytes' => $limits->maxOutputBytes,
                    'maxMemoryBytes' => $limits->maxMemoryBytes,
                    'maxStackBytes' => ProcessRunner::MAX_STACK_BYTES,
                    'maxLineBytes' => $maxLineBytes,
                ],
                'nowMs' => $inputs->nowMs,
                'seed' => $inputs->seed,
                'input' => $inputJson,
            ])."\n";
        } catch (InvalidArgumentException $e) {
            throw new RunnerUnavailable('process', RunnerFault::Misconfigured, 'cannot encode the run message: '.$e->getMessage(), 0, $e);
        }
    }

    /**
     * Start the process, run the program, and return its result.
     *
     * @param  array<string, int|float>  $stats  numbers of the runner, for RunResult::$stats
     *
     * @throws RunnerUnavailable for a fault of the engine (section 11)
     */
    public function run(string $source, array $stats = []): RunResult
    {
        $tools = array_map(fn ($d) => $d->name, $this->bridge->definitions());
        $message = self::runMessage($this->session->nonce, $source, $tools, $this->limits, $this->inputs, $this->maxLineBytes, $this->inputJson);
        $this->start();
        try {
            $this->session->write($message);
            $this->loop();
            $this->endedAt = hrtime(true);
        } catch (Throwable $e) {
            // RunAborted or another Throwable of the bridge (rule 4.8): stop the engine (rule 12.6).
            $this->stop(false);
            throw $e;
        }
        $this->stop($this->session->ended());

        return $this->result($stats);
    }

    /** hrtime(true) at the spawn of the process. */
    public function spawnedAt(): int|float
    {
        return $this->spawnedAt;
    }

    private function start(): void
    {
        $this->spawnedAt = hrtime(true);
        $pipes = [];
        // The command is an array: no shell. The environment is empty.
        $proc = @proc_open($this->command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->cwd, $this->env);
        if (! is_resource($proc)) {
            $error = error_get_last()['message'] ?? 'proc_open failed';
            throw new RunnerUnavailable($this->driver, RunnerFault::Unreachable, "the engine did not start: {$error}");
        }
        foreach ($pipes as $pipe) {
            stream_set_blocking($pipe, false);
        }
        $this->proc = $proc;
        $this->pipes = $pipes;
    }

    private function loop(): void
    {
        $session = $this->session;
        $buffer = '';
        // Lines of the engine that the host has not handled yet. Capped: the host reads
        // on while it waits for the engine to read results, or both would block.
        $maxBuffered = max(4 * $this->maxLineBytes, 1_048_576);
        $stdoutOpen = true;
        $stderrOpen = true;
        $startDeadline = $this->spawnedAt + $this->startTimeoutMs * 1_000_000;

        while (! $session->ended()) {
            $session->flush($this->pipes[0]);
            $buffer = $this->handleLines($buffer);
            if ($session->ended() || ! $stdoutOpen) {
                break;
            }
            if (strlen($buffer) > $maxBuffered) {
                $session->fail(ErrorType::Limit, Session::lineMessage($this->maxLineBytes));

                break;
            }

            $deadline = $session->deadline();
            $until = $deadline === null ? $startDeadline : $deadline + self::KILL_AFTER_MS * 1_000_000;
            $now = hrtime(true);
            if ($now >= $until) {
                $this->killed = $deadline === null ? 'start' : 'time';

                break;
            }
            $wait = intdiv((int) ($until - $now), 1000);
            $read = [$this->pipes[1]];
            if ($stderrOpen) {
                $read[] = $this->pipes[2];
            }
            $write = $session->pending() ? [$this->pipes[0]] : [];
            $except = null;
            if (@stream_select($read, $write, $except, intdiv($wait, 1_000_000), $wait % 1_000_000) === false) {
                break;
            }
            foreach ($read as $stream) {
                $chunk = fread($stream, self::CHUNK);
                $closed = ($chunk === '' || $chunk === false) && feof($stream);
                if ($stream === $this->pipes[2]) {
                    if ($closed) {
                        $stderrOpen = false;
                    } elseif (strlen($this->stderr) < self::STDERR_BYTES) {
                        $this->stderr .= substr((string) $chunk, 0, self::STDERR_BYTES - strlen($this->stderr));
                    }

                    continue;
                }
                if ($closed) {
                    $stdoutOpen = false;

                    continue;
                }
                $buffer .= $chunk;
            }
        }
        if (! $session->ended() && ! $stdoutOpen) {
            // The engine closed stdout. Handle what it wrote before that.
            $this->handleLines($buffer);
        }
    }

    /**
     * Handle the complete lines in the buffer and return the rest. Stop while
     * the engine has a full line of results to read (backpressure), so that
     * results the program does not read cannot pile up in the host.
     */
    private function handleLines(string $buffer): string
    {
        $session = $this->session;
        $offset = 0;
        while (! $session->ended()
            && $session->pendingBytes() < $this->maxLineBytes
            && ($pos = strpos($buffer, "\n", $offset)) !== false) {
            $line = substr($buffer, $offset, $pos - $offset);
            $offset = $pos + 1;
            $session->receive($line, $this->bridge);
            $session->flush($this->pipes[0]);
        }
        if ($offset > 0) {
            $buffer = (string) substr($buffer, $offset);
        }
        if (! $session->ended() && strpos($buffer, "\n") === false && strlen($buffer) > $this->maxLineBytes) {
            $session->fail(ErrorType::Limit, Session::lineMessage($this->maxLineBytes));
        }

        return $buffer;
    }

    /**
     * Close the pipes and end the child. Kill it unless it ends by itself in
     * a short time after the done message.
     */
    private function stop(bool $graceful): void
    {
        $proc = $this->proc;
        if (! is_resource($proc)) {
            return;
        }
        if (is_resource($this->pipes[0] ?? null)) {
            @fclose($this->pipes[0]);
        }
        $status = proc_get_status($proc);
        if ($status['running'] && $graceful) {
            $until = hrtime(true) + 200_000_000;
            while ($status['running'] && hrtime(true) < $until) {
                usleep(200);
                $status = proc_get_status($proc);
            }
        }
        if ($status['running']) {
            proc_terminate($proc, 9);
            $until = hrtime(true) + 2_000_000_000;
            while ($status['running'] && hrtime(true) < $until) {
                usleep(500);
                $status = proc_get_status($proc);
            }
        }
        // What the engine wrote to stderr before it ended.
        if (is_resource($this->pipes[2] ?? null) && strlen($this->stderr) < self::STDERR_BYTES) {
            $rest = @stream_get_contents($this->pipes[2], self::STDERR_BYTES - strlen($this->stderr));
            $this->stderr .= is_string($rest) ? $rest : '';
        }
        foreach ([1, 2] as $i) {
            if (is_resource($this->pipes[$i] ?? null)) {
                @fclose($this->pipes[$i]);
            }
        }
        proc_close($proc);
        $this->proc = null;
        $this->exit = [
            'exitcode' => $status['running'] || $status['signaled'] ? null : $status['exitcode'],
            'signal' => $status['signaled'] ? $status['termsig'] : null,
        ];
    }

    /**
     * Section 11 and rule 11.3: a death after `ready` is `limit` only when it
     * ties to a limit of this run; else the engine is lost.
     *
     * @param  array<string, int|float>  $stats
     */
    private function result(array $stats): RunResult
    {
        $session = $this->session;
        if (! $session->ended()) {
            $this->classifyDeath();
        }
        if ($session->fault !== null) {
            throw new RunnerUnavailable($this->driver, $session->fault, $session->faultDetail, $session->ready ? $session->toolCalls : 0);
        }
        $outcome = $session->outcome;
        assert($outcome !== null);
        $readyAt = $session->readyAt ?? hrtime(true);
        $stats['startMs'] = round(($readyAt - $this->spawnedAt) / 1e6, 3);
        $durationMs = max(0.0, (($this->endedAt ?? hrtime(true)) - $readyAt) / 1e6);
        $stats = [...$stats, ...$session->engineStats];

        return $outcome->ok
            ? RunResult::success((string) $outcome->json, $this->inputs, $outcome->noValue, $session->logs, $session->toolCalls, $durationMs, $stats)
            : RunResult::failure($outcome->error ?? throw new LogicException('A failed outcome has an error.'), $this->inputs, $session->logs, $session->toolCalls, $durationMs, $stats);
    }

    private function classifyDeath(): void
    {
        $session = $this->session;
        $how = sprintf('exit code %s, signal %s', var_export($this->exit['exitcode'], true), var_export($this->exit['signal'], true));
        $stderr = trim($this->stderr);
        if (! $session->ready) {
            if ($this->killed === 'start') {
                $session->faulted(RunnerFault::Unreachable, "the engine did not start the program within {$this->startTimeoutMs} ms (start_timeout_ms)");
            } elseif (str_contains($stderr, 'protocol')) {
                $session->faulted(RunnerFault::Misconfigured, "{$stderr} Run {$session->command} to install the engine of this package version.");
            } else {
                $session->faulted(RunnerFault::Unreachable, "the engine stopped before it started the program ({$how}). {$stderr}");
            }

            return;
        }
        if ($this->killed === 'time' || $this->exit['signal'] === 24 || $this->exit['exitcode'] === 152) {
            // The host deadline, or the CPU rlimit that the engine sets from timeoutMs: the engine
            // exits with 152 (128 + SIGXCPU) when the kernel sends SIGXCPU, and with 70 when
            // another process does (engine-rust/src/sandbox.rs on_sigxcpu; that is lost below).
            // Signal 24 itself: an engine without that handler.
            $session->fail(ErrorType::Limit, $session->timeMessage());

            return;
        }
        if (preg_match('/out of memory|memory allocation of \d+ bytes failed/i', $stderr) === 1) {
            $session->fail(ErrorType::Limit, $session->memoryMessage());

            return;
        }
        $session->faulted(RunnerFault::Lost, "the engine stopped while the program ran ({$how}). {$stderr}");
    }
}
