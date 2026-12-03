<?php

declare(strict_types=1);

namespace LaravelConfigrypt\Commands;

use Exception;
use Illuminate\Console\Command;
use LaravelConfigrypt\Services\ConfigryptService;

class SetCommand extends Command
{
    protected $signature = 'configrypt:set
                            {key : The name of the environment variable}
                            {value? : The value to encrypt (asked with hidden input when omitted, which keeps it out of the shell history)}
                            {--file= : Path to the environment file (defaults to the application .env file)}
                            {--dry-run : Show the line that would be written without writing any file}
                            {--force : Overwrite an existing variable without asking for confirmation}';

    protected $description = 'Encrypt a value and write it into an environment file';

    /**
     * Variables holding the keys themselves: they must stay in plain text.
     *
     * @var list<string>
     */
    protected const array RESERVED_NAMES = ['APP_KEY', 'CONFIGRYPT_KEY', 'CONFIGRYPT_PREVIOUS_KEYS'];

    public function handle(ConfigryptService $configrypt): int
    {
        $name = $this->argument('key');

        if (! is_string($name) || preg_match('/^[A-Za-z_][A-Za-z0-9_.]*$/', $name) !== 1) {
            $this->error('Invalid variable name. Use letters, digits, underscores and dots, not starting with a digit.');

            return self::FAILURE;
        }

        if (in_array(strtoupper($name), self::RESERVED_NAMES, true)) {
            $this->error("{$name} holds an encryption key and must be stored in plain text.");

            return self::FAILURE;
        }

        $file = $this->resolveFilePath();

        if (! is_file($file) || ! is_readable($file)) {
            $this->error("Environment file not found or not readable: {$file}");

            return self::FAILURE;
        }

        $value = $this->argument('value');

        if ($value === null && $this->input->isInteractive()) {
            $value = $this->secret('Value to encrypt');
        }

        if (! is_string($value) || $value === '') {
            $this->error('Value cannot be empty.');

            return self::FAILURE;
        }

        try {
            $encrypted = $configrypt->encrypt($value);
        } catch (Exception $e) {
            $this->error('Encryption failed: ' . $e->getMessage());

            return self::FAILURE;
        }

        $content = (string) file_get_contents($file);
        [$newContent, $replaced] = $this->replaceVariable($content, $name, $this->formatEnvValue($encrypted));

        if ($replaced === 0) {
            $eol = str_contains($content, "\r\n") ? "\r\n" : "\n";

            if ($content !== '' && ! str_ends_with($content, "\n")) {
                $newContent .= $eol;
            }

            $newContent .= $name . '=' . $this->formatEnvValue($encrypted) . $eol;
        }

        if ($this->option('dry-run')) {
            $this->info($replaced > 0
                ? "{$name} would be updated in {$file}:"
                : "{$name} would be added to {$file}:");
            $this->line($name . '=' . $this->formatEnvValue($encrypted));
            $this->comment('Dry run: no changes were made.');

            return self::SUCCESS;
        }

        if ($replaced > 0
            && ! $this->option('force')
            && ! $this->confirm("{$name} already exists in {$file}. Overwrite it?", false)) {
            $this->comment('Nothing was written.');

            return self::FAILURE;
        }

        if (! $this->writeAtomically($file, $newContent)) {
            $this->error("Unable to write the environment file: {$file}");

            return self::FAILURE;
        }

        $this->info($replaced > 0 ? "{$name} updated in {$file}." : "{$name} added to {$file}.");
        $this->comment('Clear the configuration cache (php artisan config:clear) if it is cached.');

        return self::SUCCESS;
    }

    /**
     * Replace the value of every assignment of the variable.
     *
     * Supports `export` prefixes, quoted values (including multi-line quoted
     * values, which are replaced as a whole) and inline comments, which are
     * kept. Line endings are preserved.
     *
     * @return array{0: string, 1: int} The new content and the number of replaced assignments.
     */
    protected function replaceVariable(string $content, string $name, string $formatted): array
    {
        $pieces = preg_split('/(?<=\n)/', $content) ?: [$content];
        $count = count($pieces);
        $output = '';
        $replaced = 0;

        for ($index = 0; $index < $count; $index++) {
            $piece = $pieces[$index];
            $body = rtrim($piece, "\r\n");

            if (preg_match('/^([ \t]*(?:export[ \t]+)?)([A-Za-z_][A-Za-z0-9_.]*)([ \t]*=[ \t]*)(.*)$/', $body, $matches) !== 1) {
                $output .= $piece;

                continue;
            }

            $raw = $matches[4];
            $quote = $raw !== '' ? $raw[0] : '';
            $last = $index;
            $trailing = '';

            if ($quote === '"' || $quote === "'") {
                $rest = substr($raw, 1);
                $end = $this->closingQuotePosition($rest, $quote);

                while ($end === null && $last + 1 < $count) {
                    $last++;
                    $rest .= "\n" . rtrim($pieces[$last], "\r\n");
                    $end = $this->closingQuotePosition($rest, $quote);
                }

                if ($end === null) {
                    $last = $index;
                } else {
                    $after = substr($rest, $end + 1);
                    $trailing = preg_match('/^[ \t]*#/', $after) === 1 ? $after : '';
                }
            } elseif (preg_match('/[ \t]+#.*$/', $raw, $comment) === 1) {
                $trailing = $comment[0];
            }

            if ($matches[2] !== $name) {
                for ($position = $index; $position <= $last; $position++) {
                    $output .= $pieces[$position];
                }

                $index = $last;

                continue;
            }

            $lastPiece = $pieces[$last];
            $eol = substr($lastPiece, strlen(rtrim($lastPiece, "\r\n")));

            $output .= $matches[1] . $name . $matches[3] . $formatted . $trailing . $eol;
            $replaced++;
            $index = $last;
        }

        return [$output, $replaced];
    }

    protected function closingQuotePosition(string $value, string $quote): ?int
    {
        $length = strlen($value);

        for ($position = 0; $position < $length; $position++) {
            if ($quote === '"' && $value[$position] === '\\') {
                $position++;

                continue;
            }

            if ($value[$position] === $quote) {
                return $position;
            }
        }

        return null;
    }

    /**
     * Write the file atomically: the content goes to a temporary file in the
     * same directory, which then replaces the target with a single rename.
     * The permissions of the target are kept, and a symbolic link is
     * followed so that the file it points to is updated.
     */
    protected function writeAtomically(string $path, string $content): bool
    {
        $target = realpath($path);

        if ($target === false) {
            return false;
        }

        $directory = dirname($target);
        $temporary = @tempnam($directory, '.configrypt-');

        if ($temporary === false) {
            return false;
        }

        if (dirname($temporary) !== $directory) {
            @unlink($temporary);

            return false;
        }

        $permissions = fileperms($target);

        $written = file_put_contents($temporary, $content) === strlen($content)
            && ($permissions === false || chmod($temporary, $permissions & 0777))
            && rename($temporary, $target);

        if (! $written) {
            @unlink($temporary);
        }

        return $written;
    }

    protected function resolveFilePath(): string
    {
        $file = $this->option('file');

        if (is_string($file) && $file !== '') {
            return $file;
        }

        return app()->environmentFilePath();
    }

    protected function formatEnvValue(string $value): string
    {
        if (preg_match('/^[A-Za-z0-9_\-.:+\/=]*$/', $value) === 1) {
            return $value;
        }

        if (! str_contains($value, "'")) {
            return "'{$value}'";
        }

        return '"' . addcslashes($value, '"\\$') . '"';
    }
}
