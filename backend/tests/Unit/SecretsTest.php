<?php

namespace Tests\Unit;

use App\Support\Secrets;
use PHPUnit\Framework\TestCase;

class SecretsTest extends TestCase
{
    public function test_device_secrets_are_256_bit_base64url(): void
    {
        $secret = Secrets::deviceSecret();

        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $secret);
        $this->assertNotSame($secret, Secrets::deviceSecret());
    }

    public function test_hash_is_sha256_hex(): void
    {
        $this->assertSame(hash('sha256', 'x'), Secrets::hash('x'));
        $this->assertSame(64, strlen(Secrets::hash('x')));
    }

    public function test_proxy_passwords_mix_character_classes_without_look_alikes(): void
    {
        $seen = [];
        for ($i = 0; $i < 200; $i++) {
            $password = Secrets::proxyPassword(24);
            $this->assertSame(24, strlen($password));
            $this->assertMatchesRegularExpression('/[a-z]/', $password);
            $this->assertMatchesRegularExpression('/[A-Z]/', $password);
            $this->assertMatchesRegularExpression('/[2-9]/', $password);
            $this->assertDoesNotMatchRegularExpression('/[0O1lI]/', $password);
            $seen[$password] = true;
        }
        $this->assertCount(200, $seen);

        // Never shorter than the number of required classes.
        $this->assertSame(3, strlen(Secrets::proxyPassword(1)));
    }

    public function test_proxy_usernames_use_the_prefix_and_lowercase_alphabet(): void
    {
        $this->assertMatchesRegularExpression('/^rg_[a-km-z2-9]{10}$/', Secrets::proxyUsername('rg_', 10));
    }
}
