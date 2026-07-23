<?php

declare(strict_types=1);

use Illuminate\Console\Command;

/**
 * A concrete Command stub that silently discards all console output.
 * Used in tests that instantiate Copier subclasses directly.
 */
class NullCommand extends Command
{
    protected $signature = 'null:command';

    public function handle(): int { return 0; }

    public function info($string, $verbosity = null): void {}

    public function line($string, $style = null, $verbosity = null): static { return $this; }

    public function warn($string, $verbosity = null): void {}

    public function error($string, $verbosity = null): void {}

    public function newLine($count = 1): static { return $this; }
}
