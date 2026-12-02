<?php

declare(strict_types=1);

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\Encrypter;
use LaravelConfigrypt\Services\ConfigryptService;

// Encrypted with v1.10.2: the stored format must keep working.
const LEGACY_CIPHERTEXT = 'ENC:eyJpdiI6IlpQM01DV24yRGhJY1p3eVJPbEhHS0E9PSIsInZhbHVlIjoiMkVBS1NVKzk5QVdLM2YxdFBPT0hveStWWGNzaW5nLzJMMW90SVBKTGp4UT0iLCJtYWMiOiIxM2JlNWE2MjQ4ZjZlNjAzZTUxNDljY2FmZGIzNDk2YmI5NjI5ZDA3NmJkZGFhZGJhNmVkNmZiY2VjMDdhYmQ1IiwidGFnIjoiIn0=';

const LEGACY_PREVIOUS_KEY_CIPHERTEXT = 'ENC:eyJpdiI6IjJFM05POGVWTGlNNEJHckhwR2NuNlE9PSIsInZhbHVlIjoid0tiOEpKZzNJaHVDc0NONDIxblhZdVh0UUFOMDBWYkV4R2xVMTNIK1VPVT0iLCJtYWMiOiJjMGQ3YTllZjIyMjA1NjVjMGM4YmJjMGFlNTNmN2NkZGQ4MWIxNzYxZmE0NGY0ZjQyYmM5OGMyOGMwNWExOGNmIiwidGFnIjoiIn0=';

class DecryptedPayloadWakeupProbe
{
    public static bool $woken = false;

    public function __wakeup(): void
    {
        self::$woken = true;
    }
}

function rawEncrypter(): Encrypter
{
    return new Encrypter(hash('sha256', 'test-key-1234567890123456789012', true), 'AES-256-CBC');
}

it('decrypts values encrypted by previous releases', function (): void {
    expect(createConfigryptService()->decrypt(LEGACY_CIPHERTEXT))->toBe('legacy-secret-é');

    $service = new ConfigryptService('test-key-1234567890123456789012', 'ENC:', 'AES-256-CBC', ['old-key-for-rotation-check-0001']);
    expect($service->decrypt(LEGACY_PREVIOUS_KEY_CIPHERTEXT))->toBe('legacy-rotated');
});

it('round-trips strings with quotes, binary bytes and an empty value', function (string $value): void {
    $service = createConfigryptService();

    expect($service->decrypt($service->encrypt($value)))->toBe($value);
})->with([
    'quotes' => ['a"b";c\'d'],
    'binary' => ["\0\x01\xff"],
    'empty' => [''],
    'serialized look-alike' => ['s:3:"abc";'],
]);

it('never instantiates an object found in a decrypted payload', function (): void {
    DecryptedPayloadWakeupProbe::$woken = false;
    $payload = rawEncrypter()->encrypt(new DecryptedPayloadWakeupProbe);

    expect(fn (): string => createConfigryptService()->decrypt('ENC:' . $payload))
        ->toThrow(DecryptException::class);
    expect(DecryptedPayloadWakeupProbe::$woken)->toBeFalse();
});

it('rejects payloads that do not hold a serialized string', function (mixed $value): void {
    $payload = rawEncrypter()->encrypt($value);

    expect(fn (): string => createConfigryptService()->decrypt('ENC:' . $payload))
        ->toThrow(DecryptException::class);
})->with([
    'integer' => [42],
    'array' => [['a' => 'b']],
    'boolean' => [false],
]);

it('rejects a serialized string with a wrong length', function (): void {
    $payload = rawEncrypter()->encryptString('s:10:"short";');

    expect(fn (): string => createConfigryptService()->decrypt('ENC:' . $payload))
        ->toThrow(DecryptException::class);
});
