<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Semitexa\Os\Application\Service\ModelAddress;

/** Which addresses a model provider may have, and which of them are sent a key. */
final class ModelAddressTest extends TestCase
{
    #[Test]
    #[TestWith(['https://ai.example.com/v1', 'https://ai.example.com/v1'])]
    #[TestWith([' https://ai.example.com/v1/ ', 'https://ai.example.com/v1'])]
    #[TestWith(['HTTPS://AI.Example.com', 'HTTPS://AI.Example.com'])]
    #[TestWith(['http://ollama:11434', 'http://ollama:11434'])]
    #[TestWith(['http://203.0.113.7:11434/api', 'http://203.0.113.7:11434/api'])]
    #[TestWith(['http://[fd00::7]:11434', 'http://[fd00::7]:11434'])]
    #[TestWith(['https://ai.example.com/openai/v1.1/~team/a%20b', 'https://ai.example.com/openai/v1.1/~team/a%20b'])]
    public function an_address_is_kept_as_it_was_given(string $typed, string $kept): void
    {
        self::assertSame($kept, ModelAddress::normalised($typed));
    }

    /** What hides a secret, or reads as another host than the one that is asked. */
    #[Test]
    #[TestWith([''])]
    #[TestWith(['ai.example.com'])]
    #[TestWith(['ftp://ai.example.com'])]
    #[TestWith(['file:///etc/passwd'])]
    #[TestWith(['gopher://ai.example.com'])]
    #[TestWith(['https://'])]
    #[TestWith(['https:///v1'])]
    #[TestWith(['https://key@ai.example.com'])]
    #[TestWith(['https://ai.example.com@elsewhere.example.net'])]
    #[TestWith(['https://ai.example.com\\@elsewhere.example.net'])]
    #[TestWith(['https://ai.example.com/v1?key=abc'])]
    #[TestWith(['https://ai.example.com/v1#key'])]
    #[TestWith(["https://ai.example.com/v1\nX-Other: 1"])]
    #[TestWith(["https://ai.example.com\n.example.net"])]
    #[TestWith(['https://ai example.com'])]
    #[TestWith(['https://аі.example.com'])]
    #[TestWith(['https://ai..example.com'])]
    #[TestWith(['https://ai.example.com:'])]
    #[TestWith(['https://ai.example.com:65536'])]
    #[TestWith(['https://ai.example.com:443:80'])]
    #[TestWith(['https://ai.example.com//v1'])]
    #[TestWith(['http://2130706433'])]
    #[TestWith(['http://0x7f.0.0.1'])]
    #[TestWith(['http://127.1'])]
    #[TestWith(['http://[::1'])]
    #[TestWith(['http://[1:2]'])]
    #[TestWith(['http://[::ffff:203.0.113.7]'])]
    public function what_is_no_plain_address_is_refused(string $typed): void
    {
        self::assertNull(ModelAddress::normalised($typed));
    }

    #[Test]
    public function an_address_fits_its_column(): void
    {
        $longest = 'https://ai.example.com/' . str_repeat('a', ModelAddress::MAX - 23);

        self::assertSame($longest, ModelAddress::normalised($longest));
        self::assertNull(ModelAddress::normalised($longest . 'a'));
    }

    #[Test]
    #[TestWith(['https://ai.example.com', true])]
    #[TestWith(['HTTPS://ai.example.com', true])]
    #[TestWith(['https://203.0.113.7', true])]
    #[TestWith(['http://ai.example.com', false])]
    #[TestWith(['http://203.0.113.7', false])]
    #[TestWith(['http://localhost.example.com', false])]
    #[TestWith(['http://notlocal', true])]
    #[TestWith(['http://localhost:8080', true])]
    #[TestWith(['http://ollama:11434', true])]
    #[TestWith(['http://ai.internal', true])]
    #[TestWith(['http://box.LAN', true])]
    #[TestWith(['http://127.0.0.1', true])]
    #[TestWith(['http://10.1.2.3', true])]
    #[TestWith(['http://172.15.0.1', false])]
    #[TestWith(['http://172.16.0.1', true])]
    #[TestWith(['http://172.31.255.254', true])]
    #[TestWith(['http://172.32.0.1', false])]
    #[TestWith(['http://192.168.1.1', true])]
    #[TestWith(['http://192.169.1.1', false])]
    #[TestWith(['http://169.254.169.254', false])]
    #[TestWith(['http://[::1]:8080', true])]
    #[TestWith(['http://[fd12::1]', true])]
    #[TestWith(['http://[2001:db8::1]', false])]
    public function a_key_leaves_ones_own_network_over_https_alone(string $address, bool $takes): void
    {
        self::assertSame($address, ModelAddress::normalised($address));
        self::assertSame($takes, ModelAddress::takesAKey($address));
    }
}
