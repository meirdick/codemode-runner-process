<?php

declare(strict_types=1);

namespace CodeMode\Process;

use CodeMode\RunError;

/** @internal The end of one run, before it becomes a RunResult. */
final readonly class Outcome
{
    private function __construct(
        public bool $ok,
        public ?string $json,
        public bool $noValue,
        public ?RunError $error,
    ) {}

    public static function success(string $json, bool $noValue): self
    {
        return new self(true, $json, $noValue, null);
    }

    public static function failure(RunError $error): self
    {
        return new self(false, null, false, $error);
    }
}
