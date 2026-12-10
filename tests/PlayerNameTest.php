<?php

declare(strict_types=1);

namespace Tests;

use Catualus\MinecraftToolkit\Support\PlayerName;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class PlayerNameTest extends TestCase
{
    #[Test]
    public function offline_uuids_match_what_the_server_derives(): void
    {
        // Known values from Java's UUID.nameUUIDFromBytes("OfflinePlayer:<name>").
        $this->assertSame('b50ad385-829d-3141-a216-7e7d7539ba7f', PlayerName::offlineUuid('Notch'));
    }

    #[Test]
    public function offline_uuids_are_version_3_and_ietf_variant(): void
    {
        $uuid = PlayerName::offlineUuid('some_player');

        $this->assertSame('3', $uuid[14]);
        $this->assertTrue(in_array($uuid[19], ['8', '9', 'a', 'b'], true));
    }

    #[Test]
    public function only_real_usernames_are_valid_because_they_go_into_console_commands(): void
    {
        $this->assertTrue(PlayerName::valid('Steve_123'));
        $this->assertFalse(PlayerName::valid(''));
        $this->assertFalse(PlayerName::valid('seventeen_chars_x'));
        $this->assertFalse(PlayerName::valid('two words'));
        $this->assertFalse(PlayerName::valid("name\nstop"));
        // `$` would accept this one: it matches before a final newline.
        $this->assertFalse(PlayerName::valid("name\n"));
        $this->assertFalse(PlayerName::valid('name;stop'));
    }
}
