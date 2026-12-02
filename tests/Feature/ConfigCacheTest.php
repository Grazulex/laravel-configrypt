<?php

declare(strict_types=1);

use LaravelConfigrypt\Support\ConfigValue;

test('config value works with config cache', function (): void {
    $plaintext = 'database-password-secret';
    $service = createConfigryptService();
    $encrypted = $service->encrypt($plaintext);

    // Create a ConfigValue
    $configValue = new ConfigValue($encrypted, 'fallback');

    // Simulate what happens during config:cache
    $serialized = serialize($configValue);

    // The serialized data should contain the encrypted value, not the decrypted one
    expect($serialized)->toContain($encrypted);
    expect($serialized)->not->toContain($plaintext);

    // Unserialize (simulating loading from cache)
    $unserialized = unserialize($serialized);

    // Should still decrypt correctly
    expect((string) $unserialized)->toBe($plaintext);
    expect($unserialized->getValue())->toBe($plaintext);
});

test('config value handles var_export for config cache', function (): void {
    $plaintext = 'api-key-secret';
    $service = createConfigryptService();
    $encrypted = $service->encrypt($plaintext);

    // Create a ConfigValue
    $configValue = new ConfigValue($encrypted, 'fallback');

    // Test var_export compatibility (used by config:cache)
    $exported = var_export($configValue, true);

    // The exported code should contain the encrypted value, not the decrypted one
    expect($exported)->toContain($encrypted);
    expect($exported)->not->toContain($plaintext);

    // The exported code should be valid PHP that recreates the object
    $recreated = eval("return $exported;");
    expect($recreated)->toBeInstanceOf(ConfigValue::class);
    expect((string) $recreated)->toBe($plaintext);
});

test('config value with helper function in config file', function (): void {
    $plaintext = 'mail-password';
    $service = createConfigryptService();
    $encrypted = $service->encrypt($plaintext);

    // This simulates how it would be used in a config file
    $configArray = [
        'mail' => [
            'driver' => 'smtp',
            'host' => 'smtp.example.com',
            'password' => configrypt_value($encrypted, 'default'),
        ],
    ];

    // Test that the config value is created correctly
    expect($configArray['mail']['password'])->toBeInstanceOf(ConfigValue::class);

    // Test that it decrypts when accessed
    expect((string) $configArray['mail']['password'])->toBe($plaintext);

    // Test that config:cache scenario works
    $serialized = serialize($configArray);
    expect($serialized)->toContain($encrypted);
    expect($serialized)->not->toContain($plaintext);

    $unserialized = unserialize($serialized);
    expect((string) $unserialized['mail']['password'])->toBe($plaintext);
});

test('config value never exports its decrypted value once it has been read', function (): void {
    $plaintext = 'database-password-read-before-caching';
    $encrypted = createConfigryptService()->encrypt($plaintext);
    $configValue = configrypt_value($encrypted, 'fallback');

    // A service provider may read the value while config:cache boots the application.
    expect((string) $configValue)->toBe($plaintext);

    $exported = var_export(['database' => ['password' => $configValue]], true);

    expect($exported)->toContain($encrypted);
    expect($exported)->not->toContain($plaintext);
    expect(print_r($configValue, true))->not->toContain($plaintext);

    ob_start();
    var_dump($configValue);
    expect((string) ob_get_clean())->not->toContain($plaintext);

    $recreated = eval("return {$exported};");
    expect((string) $recreated['database']['password'])->toBe($plaintext);
});

test('config value cached by a previous release still loads', function (): void {
    $plaintext = 'value-from-an-old-cache';
    $encrypted = createConfigryptService()->encrypt($plaintext);

    // Shape written to bootstrap/cache/config.php by earlier releases.
    $recreated = ConfigValue::__set_state([
        'decryptedValue' => $plaintext,
        'isDecrypted' => true,
        'encryptedValue' => $encrypted,
        'default' => 'fallback',
    ]);

    expect($recreated->getValue())->toBe($plaintext);
    expect(var_export($recreated, true))->not->toContain("'{$plaintext}'");
});

test('config value returns its default when decryption fails, on every read', function (): void {
    $configValue = configrypt_value('ENC:not-a-valid-payload', 'fallback');

    expect($configValue->getValue())->toBe('fallback');
    expect($configValue->getValue())->toBe('fallback');
});
