<?php

declare(strict_types=1);

namespace CodeMode\Process;

use CodeMode\Contracts\ToolBridge;
use CodeMode\ErrorType;
use CodeMode\Exceptions\ToolCallFailed;
use CodeMode\HostValue;
use CodeMode\Json;
use CodeMode\Limits;
use CodeMode\Profile;
use CodeMode\RunError;
use CodeMode\RunnerFault;
use InvalidArgumentException;
use JsonException;

/**
 * @internal The host side of engine protocol 2 for one run (PROTOCOL.md).
 *
 * The engine is untrusted. Each line must be one JSON object with the run
 * token `n`. The host counts tool calls and output bytes itself, checks the
 * deadline before each tool call, and bounds its own memory: the cost of a
 * decode and the bytes of results that the engine has not read yet.
 *
 * The sandbox runner uses this class for the same engine in a container.
 */
final class Session
{
    /** The engine protocol of contract 1 (rule 12.4). */
    public const PROTOCOL = 3;

    /** Bytes of one write to the engine's stdin. Small chunks keep a partial write cheap. */
    private const WRITE_CHUNK = 65_536;

    /** A call line as the engine writes it. The arguments text goes to Json::decodeArguments() as it is. */
    private const CALL = '/\A\{"n":"([0-9a-f]{32})","t":"call","id":(\d{1,9}),"name":("(?:[^"\\\\]|\\\\.)*"),"arguments":(.*)\}\z/s';

    public ?Outcome $outcome = null;

    /** A fault of the engine itself: the runner throws RunnerUnavailable. */
    public ?RunnerFault $fault = null;

    public string $faultDetail = '';

    /** The engine sent `ready`: its sandbox is in place and the program starts now (rule 8.2). */
    public bool $ready = false;

    /** hrtime(true) of the `ready` message. */
    public int|float|null $readyAt = null;

    public int $toolCalls = 0;

    /** The engine sent `done`: it ends by itself. */
    public bool $done = false;

    /** The engine ended because its input ended while the program waited for a result (replay rounds). */
    public bool $stdinClosed = false;

    /** @var list<string> */
    public array $logs = [];

    /** @var array<string, int|float> numbers that the engine measured */
    public array $engineStats = [];

    private int $outputBytes = 0;

    /** @var array<int, string> chunks of lines for the engine's stdin */
    private array $queue = [];

    private int $queueHead = 0;

    private int $pendingBytes = 0;

    /** @var array<int, true> */
    private array $answered = [];

    /** @var array<string, true> */
    private array $toolNames = [];

    private int|float|null $fixedDeadline = null;

    /**
     * @param  string|null  $requiredSandbox  a layer that the `ready` message must name, for example "seccomp"
     * @param  int  $maxDecodeBytes  estimated PHP memory that one decoded message may take
     * @param  string  $command  the command that updates the engine, for a protocol mismatch (rule 12.4)
     */
    public function __construct(
        private readonly Limits $limits,
        ToolBridge $bridge,
        public readonly string $nonce,
        private readonly int $maxLineBytes = 4_194_304,
        private readonly ?string $requiredSandbox = null,
        private readonly int $maxDecodeBytes = 33_554_432,
        public readonly string $command = ProcessRunner::INSTALL_COMMAND,
    ) {
        foreach ($bridge->definitions() as $definition) {
            $this->toolNames[$definition->name] = true;
        }
    }

    /**
     * hrtime(true) after which no tool call starts: timeoutMs after `ready`.
     * Null before `ready`.
     */
    public function deadline(): int|float|null
    {
        if ($this->fixedDeadline !== null) {
            return $this->fixedDeadline;
        }

        return $this->readyAt === null ? null : $this->readyAt + $this->limits->timeoutMs * 1_000_000;
    }

    /**
     * Fix the deadline to an earlier program start: a later round of the
     * replay bridge runs within the time of the run (rule 8.2).
     */
    public function fixDeadline(int|float $deadlineNs): void
    {
        $this->fixedDeadline = $deadlineNs;
    }

    public function ended(): bool
    {
        return $this->outcome !== null || $this->fault !== null;
    }

    public function write(string $line): void
    {
        $length = strlen($line);
        for ($i = 0; $i < $length; $i += self::WRITE_CHUNK) {
            $this->queue[] = substr($line, $i, self::WRITE_CHUNK);
        }
        $this->pendingBytes += $length;
    }

    public function pending(): bool
    {
        return $this->pendingBytes > 0;
    }

    /** Bytes written for the engine that it has not read yet. */
    public function pendingBytes(): int
    {
        return $this->pendingBytes;
    }

    /** @param  resource  $stdin */
    public function flush($stdin): void
    {
        $end = $this->queueHead + count($this->queue);
        while ($this->queueHead < $end) {
            $chunk = $this->queue[$this->queueHead];
            // A closed pipe (the engine ended) is normal here. Some test runners
            // report notices even under @, so swallow this one notice explicitly.
            set_error_handler(static fn (): bool => true);
            try {
                $written = fwrite($stdin, $chunk);
            } finally {
                restore_error_handler();
            }
            if ($written === false) {
                // The engine closed stdin. Its stdout tells the rest.
                $this->queue = [];
                $this->queueHead = 0;
                $this->pendingBytes = 0;

                return;
            }
            $this->pendingBytes -= $written;
            if ($written < strlen($chunk)) {
                $this->queue[$this->queueHead] = substr($chunk, $written);

                return;
            }
            unset($this->queue[$this->queueHead]);
            $this->queueHead++;
        }
        $this->queue = [];
        $this->queueHead = 0;
    }

    /** The run fails with a program error (a limit that the host enforces). */
    public function fail(ErrorType $type, string $message): void
    {
        if (! $this->ended()) {
            $this->outcome = Outcome::failure(new RunError($type, $message));
        }
    }

    /** The engine is not fit to run the program: the runner throws RunnerUnavailable. */
    public function faulted(RunnerFault $reason, string $detail): void
    {
        if (! $this->ended()) {
            $this->fault = $reason;
            $this->faultDetail = $detail;
        }
    }

    public function timeMessage(): string
    {
        return Profile::message('limitTime', ['n' => $this->limits->timeoutMs]);
    }

    public function memoryMessage(): string
    {
        return Profile::message('limitMemory', ['n' => $this->limits->maxMemoryBytes]);
    }

    /** Handle one line from the engine. */
    public function receive(string $line, ToolBridge $bridge): void
    {
        if (strlen($line) > $this->maxLineBytes) {
            $this->fail(ErrorType::Limit, self::lineMessage($this->maxLineBytes));

            return;
        }
        if (preg_match(self::CALL, $line, $m) === 1) {
            $this->call($m, $bridge);

            return;
        }
        try {
            // Every message other than a call is flat: its data travels as text.
            $msg = json_decode($line, true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $msg = null;
        }
        if (! is_array($msg) || ! is_string($msg['n'] ?? null) || ! hash_equals($this->nonce, $msg['n']) || ! is_string($msg['t'] ?? null)) {
            $this->lost('the engine sent a line that is not a message of this run: '.self::sample($line));

            return;
        }

        match ($msg['t']) {
            'ready' => $this->ready($msg),
            'log' => $this->log($msg),
            'done' => $this->done($msg),
            default => $this->lost("the engine sent an unknown message type \"{$msg['t']}\""),
        };
    }

    /** Upper estimate of the PHP memory that a decode of the text takes. */
    public static function decodeCost(string $text): int
    {
        $containers = substr_count($text, '[') + substr_count($text, '{');
        $elements = substr_count($text, ',') + substr_count($text, ':');
        $strings = intdiv(substr_count($text, '"'), 2);

        return strlen($text) + 400 * $containers + 24 * $elements + 40 * $strings;
    }

    /** Rule 8.8: the line cap names itself. */
    public static function lineMessage(int $maxLineBytes): string
    {
        return "Message limit exceeded: one message between the engine and the host can be at most {$maxLineBytes} bytes.";
    }

    /**
     * A decode of a 4 MB line can take more than 200 MB of PHP arrays.
     * Estimate the cost first and refuse what the host cannot hold.
     */
    private function affordable(string $text): bool
    {
        $cost = self::decodeCost($text);
        $limit = self::memoryLimit();
        $headroom = $limit === null ? PHP_INT_MAX : $limit - memory_get_usage() - 8_388_608;
        if ($cost <= $this->maxDecodeBytes && $cost <= $headroom) {
            return true;
        }
        $this->fail(ErrorType::Limit, 'Message limit exceeded: a tool call or the result holds too many arrays and objects for the host to read (about '.max(1, intdiv($cost, 1_048_576)).' MB of PHP memory).');

        return false;
    }

    private static function memoryLimit(): ?int
    {
        $value = trim((string) ini_get('memory_limit'));
        if ($value === '' || $value === '-1') {
            return null;
        }
        $number = (int) $value;
        $bytes = match (strtolower(substr($value, -1))) {
            'g' => $number * 1_073_741_824,
            'm' => $number * 1_048_576,
            'k' => $number * 1_024,
            default => $number,
        };

        return $bytes > 0 ? $bytes : null;
    }

    /** After `ready` a broken message is a lost engine (rule 11.3); before it, a misconfigured one. */
    private function lost(string $detail): void
    {
        $this->faulted($this->ready ? RunnerFault::Lost : RunnerFault::Misconfigured, $detail);
    }

    /** @param  array<string, mixed>  $msg */
    private function ready(array $msg): void
    {
        if ($this->ready) {
            $this->lost('the engine sent ready twice');

            return;
        }
        $protocol = $msg['protocol'] ?? null;
        if ($protocol !== self::PROTOCOL) {
            $this->faulted(RunnerFault::Misconfigured, sprintf(
                'the engine speaks protocol %s; contract 1 needs protocol %d. Run %s to install the engine of this package version.',
                is_int($protocol) ? (string) $protocol : 'unknown',
                self::PROTOCOL,
                $this->command,
            ));

            return;
        }
        $sandbox = is_string($msg['sandbox'] ?? null) ? $msg['sandbox'] : '';
        if ($this->requiredSandbox !== null && ! in_array($this->requiredSandbox, explode('+', $sandbox), true)) {
            $this->faulted(RunnerFault::Misconfigured, "the engine started without its {$this->requiredSandbox} layer (it reported \"{$sandbox}\"). The host does not run programs in it.");

            return;
        }
        $this->ready = true;
        $this->readyAt = hrtime(true);
    }

    /** @param  array<string, mixed>  $msg */
    private function log(array $msg): void
    {
        $line = $msg['line'] ?? null;
        if (! $this->ready || ! is_string($line)) {
            $this->lost('the engine sent a log message that is not valid');

            return;
        }
        $this->outputBytes += strlen($line) + 1;
        if ($this->outputBytes > $this->limits->maxOutputBytes) {
            $this->fail(ErrorType::Limit, $this->outputMessage());

            return;
        }
        $this->logs[] = $line;
    }

    /** @param  array<int, string>  $m  the matches of self::CALL */
    private function call(array $m, ToolBridge $bridge): void
    {
        $id = (int) $m[2];
        $name = json_decode($m[3]);
        if (! hash_equals($this->nonce, $m[1]) || ! $this->ready || ! is_string($name) || isset($this->answered[$id])) {
            $this->lost('the engine sent a call message that is not valid');

            return;
        }
        $this->answered[$id] = true;

        // Rule 8.3: no call starts after the deadline.
        $deadline = $this->deadline();
        if ($deadline !== null && hrtime(true) >= $deadline) {
            $this->fail(ErrorType::Limit, $this->timeMessage());

            return;
        }
        // Rule 8.4: the engine never sends call maxToolCalls + 1. A host that gets it ends the run.
        if ($this->toolCalls >= $this->limits->maxToolCalls) {
            $this->fail(ErrorType::Limit, Profile::message('limitToolCalls', ['n' => $this->limits->maxToolCalls]));

            return;
        }
        if (! isset($this->toolNames[$name])) {
            // The program has only the tools of definitions(): a call of another name is a forged engine.
            $this->lost("the engine called the tool \"{$name}\", which is not in the definitions of this run");

            return;
        }
        if (! $this->affordable($m[4])) {
            return;
        }
        try {
            $arguments = Json::decodeArguments($m[4]);
        } catch (JsonException $e) {
            if ($e->getCode() === JSON_ERROR_DEPTH) {
                $this->fail(ErrorType::Limit, Profile::message('limitDepth'));
            } else {
                $this->lost('the engine sent tool arguments that are not JSON: '.$e->getMessage());
            }

            return;
        } catch (InvalidArgumentException) {
            $this->lost('the engine sent tool arguments that are not an object');

            return;
        }

        $this->toolCalls++;
        try {
            $value = $bridge->call($name, $arguments);
        } catch (ToolCallFailed $e) {
            $this->answer($id, false, $e->getMessage());

            return;
        }
        try {
            $this->answer($id, true, $value);
        } finally {
            // PHP would free a deeply nested result recursively and overflow the C stack.
            HostValue::release($value);
        }
    }

    private function answer(int $id, bool $ok, mixed $value): void
    {
        if ($ok) {
            // A value that is not JSON data (NAN, INF, a resource, another object, a cycle) makes
            // Json::encode() throw InvalidArgumentException. It is a fault of the host, not of the
            // program: it leaves run(), and Exchange::run() stops the engine first (rule 5.3).
            $line = '{"t":"result","id":'.$id.',"ok":true,"value":'.Json::encode($value).'}';
        } else {
            $line = '{"t":"result","id":'.$id.',"ok":false,"error":'.Json::encode((string) $value).'}';
        }
        if (strlen($line) > $this->maxLineBytes) {
            $this->fail(ErrorType::Limit, self::lineMessage($this->maxLineBytes));

            return;
        }

        $this->write($line."\n");
    }

    /** @param  array<string, mixed>  $msg */
    private function done(array $msg): void
    {
        $this->done = true;
        $this->stdinClosed = ($msg['stdinClosed'] ?? false) === true;
        if (! $this->ready) {
            // The engine ended before the program started: a fault of the engine, not of the program.
            $error = is_array($msg['error'] ?? null) && is_string($msg['error']['message'] ?? null) ? $msg['error']['message'] : 'no detail';
            $this->faulted(RunnerFault::Misconfigured, "the engine ended before the program started: {$error}");

            return;
        }
        $stats = $msg['stats'] ?? null;
        if (is_array($stats)) {
            foreach (['engineMs', 'memoryPeakBytes', 'watchdog'] as $key) {
                if (is_int($stats[$key] ?? null) || is_float($stats[$key] ?? null)) {
                    $this->engineStats[$key] = $stats[$key];
                }
            }
        }

        if (($msg['ok'] ?? null) === true) {
            $json = $msg['json'] ?? null;
            if (! is_string($json)) {
                $this->lost('the engine sent a done message without a result');

                return;
            }
            if ($this->outputBytes + strlen($json) > $this->limits->maxOutputBytes) {
                $this->fail(ErrorType::Limit, $this->outputMessage());

                return;
            }
            if (! $this->affordable($json)) {
                return;
            }
            try {
                Json::decodeValue($json);
            } catch (JsonException $e) {
                if ($e->getCode() === JSON_ERROR_DEPTH) {
                    $this->fail(ErrorType::Limit, Profile::message('limitDepth'));
                } else {
                    $this->lost('the engine sent a result that is not JSON: '.$e->getMessage());
                }

                return;
            }
            $this->outcome = Outcome::success($json, ($msg['noValue'] ?? false) === true && $json === 'null');

            return;
        }

        $error = is_array($msg['error'] ?? null) ? $msg['error'] : [];
        $type = ErrorType::tryFrom((string) ($error['type'] ?? '')) ?? ErrorType::Runtime;
        $message = is_string($error['message'] ?? null) ? $error['message'] : 'The program failed.';
        $line = is_int($error['line'] ?? null) && $error['line'] >= 1 ? $error['line'] : null;
        $column = is_int($error['column'] ?? null) && $error['column'] >= 1 ? $error['column'] : null;
        $this->outcome = Outcome::failure(new RunError($type, $message, $line, $line === null ? null : $column));
    }

    private function outputMessage(): string
    {
        return Profile::message('limitOutput', ['n' => $this->limits->maxOutputBytes]);
    }

    private static function sample(string $line): string
    {
        $text = substr($line, 0, 120);

        return preg_match('//u', $text) === 1 ? $text : bin2hex(substr($line, 0, 40));
    }
}
