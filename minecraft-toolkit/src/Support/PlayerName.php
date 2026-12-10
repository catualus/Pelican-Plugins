<?php

namespace Catualus\MinecraftToolkit\Support;

/**
 * Java Edition player names, and the UUIDs offline-mode servers derive from them.
 */
final class PlayerName
{
    /**
     * A Java Edition username. Also what makes it safe to put a name into a console
     * command: no spaces, no line breaks, nothing a command parser would split on.
     */
    public const PATTERN = '/^[A-Za-z0-9_]{1,16}\z/';

    public static function valid(string $name): bool
    {
        return (bool) preg_match(self::PATTERN, $name);
    }

    /**
     * The UUID an offline-mode server gives a player: a version 3 (MD5) UUID of
     * "OfflinePlayer:<name>", the same as Java's UUID.nameUUIDFromBytes.
     */
    public static function offlineUuid(string $name): string
    {
        $hash = md5('OfflinePlayer:' . $name);

        $hash[12] = '3';
        $hash[16] = dechex((hexdec($hash[16]) & 0x3) | 0x8);

        return implode('-', [
            substr($hash, 0, 8), substr($hash, 8, 4), substr($hash, 12, 4), substr($hash, 16, 4), substr($hash, 20),
        ]);
    }
}
