<?php

use LaravelConfigrypt\LaravelConfigryptServiceProvider;
use LaravelConfigrypt\Services\ConfigryptService;
use Orchestra\Testbench\TestCase;

class SetCommandTest extends TestCase
{
    private const string KEY = 'test-key-1234567890123456789012';

    private string $directory;

    private string $envFile;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir() . '/configrypt-set-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
        $this->envFile = $this->directory . '/.env';
    }

    protected function tearDown(): void
    {
        foreach (scandir($this->directory) ?: [] as $entry) {
            $path = $this->directory . '/' . $entry;

            if (is_link($path) || is_file($path)) {
                unlink($path);
            }
        }

        if (is_dir($this->directory)) {
            rmdir($this->directory);
        }

        parent::tearDown();
    }

    protected function getPackageProviders($app): array
    {
        return [LaravelConfigryptServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('configrypt.key', self::KEY);
        $app['config']->set('configrypt.prefix', 'ENC:');
        $app['config']->set('configrypt.cipher', 'AES-256-CBC');
    }

    private function service(): ConfigryptService
    {
        return new ConfigryptService(self::KEY, 'ENC:', 'AES-256-CBC');
    }

    /**
     * @return list<string>
     */
    private function lines(): array
    {
        return explode("\n", (string) file_get_contents($this->envFile));
    }

    /**
     * @return list<string>
     */
    private function directoryEntries(): array
    {
        return array_values(array_diff(scandir($this->directory) ?: [], ['.', '..']));
    }

    public function test_command_is_registered(): void
    {
        $this->artisan('configrypt:set --help')->assertExitCode(0);
    }

    public function test_adds_a_new_variable(): void
    {
        file_put_contents($this->envFile, "APP_NAME=Demo\n");

        $this->artisan('configrypt:set', [
            'key' => 'DB_PASSWORD',
            'value' => 'db-secret',
            '--file' => $this->envFile,
        ])->expectsOutput("DB_PASSWORD added to {$this->envFile}.")->assertExitCode(0)->run();

        $lines = $this->lines();

        $this->assertSame('APP_NAME=Demo', $lines[0]);
        $this->assertStringStartsWith('DB_PASSWORD=ENC:', $lines[1]);
        $this->assertSame('db-secret', $this->service()->decrypt(substr($lines[1], strlen('DB_PASSWORD='))));
        $this->assertSame('', $lines[2]);
        $this->assertCount(3, $lines);
    }

    public function test_adds_a_line_break_before_appending_when_missing(): void
    {
        file_put_contents($this->envFile, 'APP_NAME=Demo');

        $this->artisan('configrypt:set', [
            'key' => 'SECRET',
            'value' => 'value',
            '--file' => $this->envFile,
        ])->assertExitCode(0)->run();

        $lines = $this->lines();

        $this->assertSame('APP_NAME=Demo', $lines[0]);
        $this->assertStringStartsWith('SECRET=ENC:', $lines[1]);
    }

    public function test_updates_an_existing_variable_with_force(): void
    {
        file_put_contents($this->envFile, implode("\n", [
            'APP_NAME=Demo',
            'DB_PASSWORD=plain-password',
            'OTHER=1',
            '',
        ]));

        $this->artisan('configrypt:set', [
            'key' => 'DB_PASSWORD',
            'value' => 'new-secret',
            '--file' => $this->envFile,
            '--force' => true,
        ])->expectsOutput("DB_PASSWORD updated in {$this->envFile}.")->assertExitCode(0)->run();

        $lines = $this->lines();

        $this->assertCount(4, $lines);
        $this->assertSame('APP_NAME=Demo', $lines[0]);
        $this->assertSame('OTHER=1', $lines[2]);
        $this->assertSame('new-secret', $this->service()->decrypt(substr($lines[1], strlen('DB_PASSWORD='))));
    }

    public function test_asks_for_confirmation_before_overwriting(): void
    {
        file_put_contents($this->envFile, "SECRET=old\n");

        $this->artisan('configrypt:set', [
            'key' => 'SECRET',
            'value' => 'new',
            '--file' => $this->envFile,
        ])->expectsConfirmation("SECRET already exists in {$this->envFile}. Overwrite it?", 'yes')
            ->assertExitCode(0)
            ->run();

        $this->assertStringStartsWith('SECRET=ENC:', $this->lines()[0]);
    }

    public function test_cancelled_confirmation_does_not_modify_the_file(): void
    {
        file_put_contents($this->envFile, "SECRET=old\n");

        $this->artisan('configrypt:set', [
            'key' => 'SECRET',
            'value' => 'new',
            '--file' => $this->envFile,
        ])->expectsConfirmation("SECRET already exists in {$this->envFile}. Overwrite it?", 'no')
            ->expectsOutput('Nothing was written.')
            ->assertExitCode(1)
            ->run();

        $this->assertSame("SECRET=old\n", file_get_contents($this->envFile));
    }

    public function test_keeps_export_prefix_quotes_layout_and_inline_comment(): void
    {
        file_put_contents($this->envFile, implode("\n", [
            'export API_KEY="old value" # stripe',
            'MAIL_PASSWORD=old # mail',
            '',
        ]));

        $this->artisan('configrypt:set', [
            'key' => 'API_KEY',
            'value' => 'api-secret',
            '--file' => $this->envFile,
            '--force' => true,
        ])->assertExitCode(0)->run();

        $this->artisan('configrypt:set', [
            'key' => 'MAIL_PASSWORD',
            'value' => 'mail-secret',
            '--file' => $this->envFile,
            '--force' => true,
        ])->assertExitCode(0)->run();

        $lines = $this->lines();

        $this->assertStringStartsWith('export API_KEY=ENC:', $lines[0]);
        $this->assertStringEndsWith(' # stripe', $lines[0]);
        $this->assertSame('api-secret', $this->service()->decrypt(substr($lines[0], strlen('export API_KEY='), -strlen(' # stripe'))));

        $this->assertStringEndsWith(' # mail', $lines[1]);
        $this->assertSame('mail-secret', $this->service()->decrypt(substr($lines[1], strlen('MAIL_PASSWORD='), -strlen(' # mail'))));
    }

    public function test_replaces_a_multi_line_quoted_value_as_a_whole(): void
    {
        file_put_contents($this->envFile, implode("\n", [
            'PRIVATE_KEY="-----BEGIN-----',
            'SECRET=not-a-variable',
            '-----END-----"',
            'SECRET=real',
            '',
        ]));

        $this->artisan('configrypt:set', [
            'key' => 'PRIVATE_KEY',
            'value' => 'key-material',
            '--file' => $this->envFile,
            '--force' => true,
        ])->assertExitCode(0)->run();

        $lines = $this->lines();

        $this->assertCount(3, $lines);
        $this->assertStringStartsWith('PRIVATE_KEY=ENC:', $lines[0]);
        $this->assertSame('SECRET=real', $lines[1]);
    }

    public function test_does_not_update_a_line_inside_a_multi_line_value(): void
    {
        $original = implode("\n", [
            'PRIVATE_KEY="-----BEGIN-----',
            'SECRET=not-a-variable',
            '-----END-----"',
            '',
        ]);
        file_put_contents($this->envFile, $original);

        $this->artisan('configrypt:set', [
            'key' => 'SECRET',
            'value' => 'value',
            '--file' => $this->envFile,
        ])->expectsOutput("SECRET added to {$this->envFile}.")->assertExitCode(0)->run();

        $content = (string) file_get_contents($this->envFile);

        $this->assertStringStartsWith($original . 'SECRET=ENC:', $content);
    }

    public function test_preserves_crlf_line_endings(): void
    {
        file_put_contents($this->envFile, "SECRET=old\r\nOTHER=1\r\n");

        $this->artisan('configrypt:set', [
            'key' => 'SECRET',
            'value' => 'value',
            '--file' => $this->envFile,
            '--force' => true,
        ])->assertExitCode(0)->run();

        $this->artisan('configrypt:set', [
            'key' => 'ADDED',
            'value' => 'value',
            '--file' => $this->envFile,
        ])->assertExitCode(0)->run();

        $content = (string) file_get_contents($this->envFile);
        $lines = explode("\r\n", $content);

        $this->assertCount(4, $lines);
        $this->assertStringStartsWith('SECRET=ENC:', $lines[0]);
        $this->assertSame('OTHER=1', $lines[1]);
        $this->assertStringStartsWith('ADDED=ENC:', $lines[2]);
        $this->assertSame('', $lines[3]);
    }

    public function test_dry_run_does_not_modify_the_file(): void
    {
        file_put_contents($this->envFile, "APP_NAME=Demo\n");

        $this->artisan('configrypt:set', [
            'key' => 'SECRET',
            'value' => 'value',
            '--file' => $this->envFile,
            '--dry-run' => true,
        ])->expectsOutput("SECRET would be added to {$this->envFile}:")
            ->expectsOutput('Dry run: no changes were made.')
            ->assertExitCode(0)
            ->run();

        $this->assertSame("APP_NAME=Demo\n", file_get_contents($this->envFile));
        $this->assertSame(['.env'], $this->directoryEntries());
    }

    public function test_dry_run_reports_an_update_without_confirmation(): void
    {
        file_put_contents($this->envFile, "SECRET=old\n");

        $this->artisan('configrypt:set', [
            'key' => 'SECRET',
            'value' => 'value',
            '--file' => $this->envFile,
            '--dry-run' => true,
        ])->expectsOutput("SECRET would be updated in {$this->envFile}:")->assertExitCode(0)->run();

        $this->assertSame("SECRET=old\n", file_get_contents($this->envFile));
    }

    public function test_keeps_file_permissions_and_leaves_no_temporary_file(): void
    {
        file_put_contents($this->envFile, "APP_NAME=Demo\n");
        chmod($this->envFile, 0640);

        $this->artisan('configrypt:set', [
            'key' => 'SECRET',
            'value' => 'value',
            '--file' => $this->envFile,
        ])->assertExitCode(0)->run();

        clearstatcache();

        $this->assertSame(0640, fileperms($this->envFile) & 0777);
        $this->assertSame(['.env'], $this->directoryEntries());
    }

    public function test_updates_the_target_of_a_symbolic_link(): void
    {
        $target = $this->directory . '/real.env';
        file_put_contents($target, "APP_NAME=Demo\n");
        symlink($target, $this->envFile);

        $this->artisan('configrypt:set', [
            'key' => 'SECRET',
            'value' => 'value',
            '--file' => $this->envFile,
        ])->assertExitCode(0)->run();

        $this->assertTrue(is_link($this->envFile));
        $this->assertStringContainsString("\nSECRET=ENC:", (string) file_get_contents($target));
    }

    public function test_asks_for_the_value_with_hidden_input_when_omitted(): void
    {
        file_put_contents($this->envFile, '');

        $this->artisan('configrypt:set', [
            'key' => 'SECRET',
            '--file' => $this->envFile,
        ])->expectsQuestion('Value to encrypt', 'prompted-secret')->assertExitCode(0)->run();

        $line = $this->lines()[0];

        $this->assertSame('prompted-secret', $this->service()->decrypt(substr($line, strlen('SECRET='))));
    }

    public function test_fails_without_a_value_in_non_interactive_mode(): void
    {
        file_put_contents($this->envFile, '');

        $this->artisan('configrypt:set', [
            'key' => 'SECRET',
            '--file' => $this->envFile,
            '--no-interaction' => true,
        ])->expectsOutput('Value cannot be empty.')->assertExitCode(1)->run();

        $this->assertSame('', file_get_contents($this->envFile));
    }

    public function test_fails_with_an_invalid_variable_name(): void
    {
        file_put_contents($this->envFile, '');

        $this->artisan('configrypt:set', [
            'key' => '1INVALID-NAME',
            'value' => 'value',
            '--file' => $this->envFile,
        ])->assertExitCode(1)->run();

        $this->assertSame('', file_get_contents($this->envFile));
    }

    public function test_refuses_to_encrypt_the_key_variables(): void
    {
        file_put_contents($this->envFile, '');

        foreach (['CONFIGRYPT_KEY', 'APP_KEY', 'CONFIGRYPT_PREVIOUS_KEYS'] as $name) {
            $this->artisan('configrypt:set', [
                'key' => $name,
                'value' => 'value',
                '--file' => $this->envFile,
            ])->expectsOutput("{$name} holds an encryption key and must be stored in plain text.")
                ->assertExitCode(1)
                ->run();
        }

        $this->assertSame('', file_get_contents($this->envFile));
    }

    public function test_fails_when_file_is_missing(): void
    {
        $missing = $this->directory . '/missing.env';

        $this->artisan('configrypt:set', [
            'key' => 'SECRET',
            'value' => 'value',
            '--file' => $missing,
        ])->expectsOutput("Environment file not found or not readable: {$missing}")
            ->assertExitCode(1)
            ->run();

        $this->assertFileDoesNotExist($missing);
    }
}
