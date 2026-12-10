<?php

namespace Catualus\MinecraftToolkit\Services;

use App\Facades\Activity;
use App\Models\Server;
use Catualus\MinecraftToolkit\Support\Minecraft;
use Catualus\MinecraftToolkit\Support\PlayerName;
use Catualus\MinecraftToolkit\Support\PropertiesFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Reads and changes the player lists Minecraft keeps at the server root:
 * ops.json, whitelist.json, banned-players.json and banned-ips.json.
 *
 * How a change is made depends on whether the server is running. A running server
 * holds these lists in memory and writes them back whenever they change in game, so
 * an edit to the file would be overwritten by the next /op or /ban - and /reload does
 * not re-read them. So while it runs, changes go in as console commands and the
 * server updates its own files; while it is stopped, the files are edited directly.
 */
class PlayerListService
{
    public function __construct(private readonly Minecraft $minecraft) {}

    /**
     * Whether changes should go through the console. Anything that is up, or on its
     * way up, counts: a file edited now would be read and then overwritten.
     */
    public function isRunning(Server $server): bool
    {
        try {
            return $server->retrieveStatus()->isStartingOrRunning();
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Offline-mode servers key players on a UUID derived from the name, not on their
     * Mojang account, so a Mojang UUID written into one of these files never matches.
     */
    public function isOfflineMode(Server $server): bool
    {
        $raw = $this->minecraft->contents($server, 'server.properties');

        if ($raw === null) {
            return false;
        }

        return mb_strtolower(trim((string) (PropertiesFile::parse($raw)->all()['online-mode'] ?? 'true'))) === 'false';
    }

    /**
     * For display: an unreadable list shows as empty.
     *
     * @return list<array<string, mixed>>
     */
    public function read(Server $server, string $list): array
    {
        return $this->load($server, $list) ?? [];
    }

    /**
     * Whether the list could be read at all, so the page can say so rather than
     * showing "empty" and inviting someone to add to a file it could not parse.
     */
    public function readable(Server $server, string $list): bool
    {
        return $this->load($server, $list) !== null;
    }

    /**
     * The entries, [] for a file that does not exist yet, or null when the file is
     * there but could not be read or parsed.
     *
     * The null matters: every write here is read-modify-write, so treating "could not
     * read" as "empty" would replace the whole list with the one change being made -
     * one click wiping the op list, or lifting every ban.
     *
     * @return list<array<string, mixed>>|null
     */
    private function load(Server $server, string $list): ?array
    {
        $file = $this->file($list);

        if ($file === null) {
            return null;
        }

        $read = $this->minecraft->read($server, $file);

        if ($read['state'] === 'missing') {
            return [];
        }

        if ($read['state'] === 'error') {
            return null;
        }

        // A UTF-8 BOM, which some editors add, would otherwise fail the decode.
        $contents = trim(preg_replace('/^\xEF\xBB\xBF/', '', $read['contents']) ?? '');

        if ($contents === '') {
            return [];
        }

        $decoded = json_decode($contents, true);

        if (!is_array($decoded) || !array_is_list($decoded)) {
            return null;
        }

        return array_values(array_filter($decoded, 'is_array'));
    }

    /**
     * @return array{ok: bool, message: string}
     */
    private function unreadable(string $list): array
    {
        return [
            'ok' => false,
            'message' => ($this->file($list) ?? 'The list') . ' exists but could not be read or is not valid JSON, so nothing was changed. Fix or check the file in the file manager first.',
        ];
    }

    /**
     * @return array{ok: bool, message: string}
     */
    public function remove(Server $server, string $list, string $identifier, bool $live = false): array
    {
        return $this->removeMany($server, $list, [$identifier], $live);
    }

    /**
     * Removes several entries in one write.
     *
     * Deliberately not a loop over remove(): each call re-reads and rewrites the
     * whole file, so removing twenty players one at a time would be twenty
     * read-modify-write round trips against a file the server may also be holding.
     *
     * @param  list<string>  $identifiers
     * @return array{ok: bool, message: string}
     */
    public function removeMany(Server $server, string $list, array $identifiers, bool $live = false): array
    {
        if ($identifiers === []) {
            return ['ok' => true, 'message' => 'Nothing selected.'];
        }

        $key = $list === 'banned-ips' ? 'ip' : 'uuid';
        $wanted = array_flip($identifiers);

        $before = $this->load($server, $list);

        if ($before === null) {
            return $this->unreadable($list);
        }

        if ($live) {
            return $this->removeLive($server, $list, array_values(array_filter(
                $before,
                static fn (array $entry): bool => isset($wanted[(string) ($entry[$key] ?? '')]),
            )));
        }

        $entries = array_values(array_filter(
            $before,
            static fn (array $entry): bool => !isset($wanted[(string) ($entry[$key] ?? '')]),
        ));

        $removed = count($before) - count($entries);

        if ($removed === 0) {
            return ['ok' => true, 'message' => 'Nothing matched.'];
        }

        return $this->write(
            $server,
            $list,
            $entries,
            "Removed {$removed} " . ($removed === 1 ? 'entry.' : 'entries.'),
        );
    }

    /**
     * Adds a player by name, resolving the UUID through Mojang - Minecraft matches
     * these files on UUID, so an entry without one is silently ignored by the server.
     *
     * @return array{ok: bool, message: string}
     */
    public function add(Server $server, string $list, string $name, int $level = 4, bool $live = false): array
    {
        $name = trim($name);

        if ($name === '') {
            return ['ok' => false, 'message' => 'Enter a username.'];
        }

        if ($list !== 'banned-ips' && !PlayerName::valid($name)) {
            return ['ok' => false, 'message' => 'A Minecraft username is 1 to 16 letters, digits or underscores.'];
        }

        if ($list === 'banned-ips' && filter_var($name, FILTER_VALIDATE_IP) === false) {
            return ['ok' => false, 'message' => "{$name} is not an IP address."];
        }

        if ($live) {
            $command = match ($list) {
                'ops' => "op {$name}",
                'whitelist' => "whitelist add {$name}",
                'banned-players' => "ban {$name} Banned by an operator.",
                'banned-ips' => "ban-ip {$name} Banned by an operator.",
                default => null,
            };

            if ($command === null) {
                return ['ok' => false, 'message' => 'Unknown list.'];
            }

            $result = $this->sendCommands($server, [$command]);

            if ($result['ok'] && $list === 'ops' && $level !== 4) {
                $result['message'] .= ' The op command always uses the server\'s op-permission-level; stop the server to set a different level.';
            }

            return $result;
        }

        if ($list === 'banned-ips') {
            $entries = $this->load($server, $list);

            if ($entries === null) {
                return $this->unreadable($list);
            }

            foreach ($entries as $entry) {
                if ((string) ($entry['ip'] ?? '') === $name) {
                    return ['ok' => false, 'message' => "{$name} is already banned."];
                }
            }

            $entries[] = [
                'ip' => $name,
                'created' => now()->format('Y-m-d H:i:s O'),
                'source' => 'Pelican',
                'expires' => 'forever',
                'reason' => 'Banned by an operator.',
            ];

            return $this->write($server, $list, $entries, "Banned {$name}.");
        }

        // Read before the Mojang lookup, so an unreadable file is reported without
        // spending a request on a change that is not going to be written.
        $entries = $this->load($server, $list);

        if ($entries === null) {
            return $this->unreadable($list);
        }

        if ($this->isOfflineMode($server)) {
            $profile = ['uuid' => PlayerName::offlineUuid($name), 'name' => $name];
        } else {
            $profile = $this->lookup($name);

            if ($profile === 'missing') {
                return ['ok' => false, 'message' => "Mojang has no account called {$name}."];
            }

            if ($profile === 'unavailable') {
                return ['ok' => false, 'message' => 'Could not reach Mojang to look up that name (it may be rate limiting). Nothing was changed; try again in a minute.'];
            }
        }

        foreach ($entries as $entry) {
            if (strcasecmp((string) ($entry['uuid'] ?? ''), $profile['uuid']) === 0
                || strcasecmp((string) ($entry['name'] ?? ''), $profile['name']) === 0) {
                return ['ok' => false, 'message' => "{$profile['name']} is already on that list."];
            }
        }

        $entries[] = match ($list) {
            'ops' => [
                'uuid' => $profile['uuid'],
                'name' => $profile['name'],
                'level' => max(1, min(4, $level)),
                'bypassesPlayerLimit' => false,
            ],
            'banned-players' => [
                'uuid' => $profile['uuid'],
                'name' => $profile['name'],
                'created' => now()->format('Y-m-d H:i:s O'),
                'source' => 'Pelican',
                'expires' => 'forever',
                'reason' => 'Banned by an operator.',
            ],
            default => [
                'uuid' => $profile['uuid'],
                'name' => $profile['name'],
            ],
        };

        return $this->write($server, $list, $entries, "Added {$profile['name']}.");
    }

    /**
     * @param  list<array<string, mixed>>  $entries
     * @return array{ok: bool, message: string}
     */
    private function write(Server $server, string $list, array $entries, string $success): array
    {
        $file = $this->file($list);

        if ($file === null) {
            return ['ok' => false, 'message' => 'Unknown list.'];
        }

        $json = json_encode(array_values($entries), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        if ($json === false || !$this->minecraft->put($server, $file, $json)) {
            return ['ok' => false, 'message' => "Could not write {$file}."];
        }

        return ['ok' => true, 'message' => $success . ' The server reads it the next time it starts.'];
    }

    /**
     * @param  list<array<string, mixed>>  $entries  the entries being removed
     * @return array{ok: bool, message: string}
     */
    private function removeLive(Server $server, string $list, array $entries): array
    {
        $commands = [];
        $skipped = [];

        foreach ($entries as $entry) {
            if ($list === 'banned-ips') {
                $ip = (string) ($entry['ip'] ?? '');

                if (filter_var($ip, FILTER_VALIDATE_IP) !== false) {
                    $commands[] = "pardon-ip {$ip}";
                }

                continue;
            }

            // Commands take a name, not a UUID. An entry with no usable name cannot be
            // removed from the console - say so rather than guess.
            $name = (string) ($entry['name'] ?? '');

            if (!PlayerName::valid($name)) {
                $skipped[] = (string) ($entry['uuid'] ?? '?');

                continue;
            }

            $commands[] = match ($list) {
                'ops' => "deop {$name}",
                'whitelist' => "whitelist remove {$name}",
                default => "pardon {$name}",
            };
        }

        if ($commands === []) {
            return ['ok' => false, 'message' => 'None of the selected entries has a name the console can use. Stop the server to remove them from the file.'];
        }

        $result = $this->sendCommands($server, $commands);

        if ($result['ok'] && $skipped !== []) {
            $result['message'] .= ' Skipped ' . count($skipped) . ' without a usable name; stop the server to remove those.';
        }

        return $result;
    }

    /**
     * @param  list<string>  $commands
     * @return array{ok: bool, message: string}
     */
    private function sendCommands(Server $server, array $commands): array
    {
        try {
            $server->send($commands);
        } catch (Throwable $e) {
            report($e);

            return ['ok' => false, 'message' => 'Could not send the command to the server. Is it still running?'];
        }

        // The same event the panel's console records, one per command.
        foreach ($commands as $command) {
            try {
                Activity::event('server:console.command')->property('command', $command)->log();
            } catch (Throwable) {
                // Never fail the change over an audit entry.
            }
        }

        $this->minecraft->forget($server);

        return [
            'ok' => true,
            'message' => count($commands) === 1
                ? "Sent \"{$commands[0]}\" to the console. The server updates its own list."
                : 'Sent ' . count($commands) . ' commands to the console. The server updates its own list.',
        ];
    }

    /**
     * Mojang publishes the same lookup at two hosts.
     *
     * api.mojang.com is the long-standing one and rate limits aggressively;
     * api.minecraftservices.com is the current one. Both return the same
     * {id, name} shape, so trying each in turn costs nothing and means a rate limit
     * or an outage on one does not stop somebody being added to the whitelist.
     */
    private const LOOKUPS = [
        'https://api.minecraftservices.com/minecraft/profile/lookup/name/',
        'https://api.mojang.com/users/profiles/minecraft/',
    ];

    /**
     * @return array{uuid: string, name: string}|'missing'|'unavailable'
     */
    private function lookup(string $name): array|string
    {
        $id = '';
        $resolved = $name;
        $failures = [];

        foreach (self::LOOKUPS as $endpoint) {
            $host = (string) parse_url($endpoint, PHP_URL_HOST);

            try {
                $response = Http::connectTimeout(3)->timeout(8)->get($endpoint . rawurlencode($name));
            } catch (Throwable $e) {
                $failures[$host] = $e::class . ': ' . $e->getMessage();

                continue;
            }

            // A 404 means Mojang has no such account, which is an answer - retrying
            // it against the other host would only be slower. Anything else (429,
            // 5xx) says nothing about the account, so it falls through to the next
            // host and, failing that, to "unavailable" rather than "no such account".
            if ($response->status() === 404) {
                return 'missing';
            }

            if (!$response->successful()) {
                $failures[$host] = 'HTTP ' . $response->status();

                continue;
            }

            $id = (string) ($response->json('id') ?? '');
            $resolved = (string) ($response->json('name') ?? $name);

            if (strlen($id) === 32) {
                break;
            }

            $failures[$host] = 'no usable id in the response';
        }

        if (!preg_match('/^[0-9a-f]{32}$/i', $id)) {
            // The page can only say "could not reach Mojang". Without this the
            // reason - a timeout, a DNS failure, a 403 or 429 - was not recorded
            // anywhere, which left a panel that never reaches Mojang undiagnosable.
            Log::warning('minecraft-toolkit: Mojang username lookup failed on every endpoint', [
                'failures' => $failures,
            ]);

            return 'unavailable';
        }

        // Mojang returns the UUID undashed; these files need the dashed form.
        return [
            'uuid' => implode('-', [
                substr($id, 0, 8), substr($id, 8, 4), substr($id, 12, 4), substr($id, 16, 4), substr($id, 20),
            ]),
            'name' => $resolved,
        ];
    }

    private function file(string $list): ?string
    {
        return match ($list) {
            'ops' => 'ops.json',
            'whitelist' => 'whitelist.json',
            'banned-players' => 'banned-players.json',
            'banned-ips' => 'banned-ips.json',
            default => null,
        };
    }
}
