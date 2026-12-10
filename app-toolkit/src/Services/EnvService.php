<?php

namespace Catualus\AppToolkit\Services;

use App\Models\Server;
use Catualus\AppToolkit\Support\AppServer;
use Catualus\AppToolkit\Support\DotEnvFile;

class EnvService
{
    public const FILE = '.env';

    public function __construct(private readonly AppServer $app) {}

    public function exists(Server $server): bool
    {
        return $this->app->exists($server, self::FILE);
    }

    /**
     * @return list<array{key: string, value: string, secret: bool, multiline: bool}>
     */
    public function entries(Server $server): array
    {
        $raw = $this->app->contents($server, self::FILE);

        if ($raw === null) {
            return [];
        }

        $entries = [];
        $file = DotEnvFile::parse($raw);
        $multiline = $file->multilineKeys();

        foreach ($file->all() as $key => $value) {
            $entries[] = [
                'key' => $key,
                'value' => $value,
                'secret' => $this->looksSecret($key),
                // A single-line input would drop the line breaks, so these are shown
                // but not editable here.
                'multiline' => in_array($key, $multiline, true),
            ];
        }

        return $entries;
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array{ok: bool, message: string}
     */
    public function save(Server $server, array $values, array $expected = []): array
    {
        $raw = $this->app->contents($server, self::FILE);

        if ($raw === null) {
            return ['ok' => false, 'message' => 'Could not read .env.'];
        }

        $file = DotEnvFile::parse($raw);
        $current = $file->all();
        $normalised = [];
        $conflicts = [];

        $multiline = array_values(array_intersect(array_keys($values), $file->multilineKeys()));

        if ($multiline !== []) {
            return [
                'ok' => false,
                'message' => 'Multi-line values cannot be edited here: ' . implode(', ', $multiline) . '. Use the file editor.',
            ];
        }

        foreach ($values as $key => $value) {
            $normalised[$key] = $value === null ? '' : (string) $value;

            // Changed on disk since the page loaded: writing ours would undo that.
            if (array_key_exists($key, $expected) && ($current[$key] ?? '') !== (string) ($expected[$key] ?? '')) {
                $conflicts[] = $key;
            }
        }

        if ($conflicts !== []) {
            return [
                'ok' => false,
                'message' => 'Changed in .env since this page loaded: ' . implode(', ', $conflicts) . '. Reload the page and make the change again.',
            ];
        }

        $updated = $file->merge($normalised)->render();

        if ($updated === $raw) {
            return ['ok' => true, 'message' => 'No changes to save.'];
        }

        if (!$this->app->put($server, self::FILE, $updated)) {
            return ['ok' => false, 'message' => 'Could not write .env.'];
        }

        return ['ok' => true, 'message' => 'Saved. Restart the app for the changes to take effect.'];
    }

    /**
     * Appends a new variable.
     *
     * Deliberately an append rather than a re-render of the parsed file: everything
     * already in .env keeps its exact bytes, which is the same promise save() makes.
     *
     * @return array{ok: bool, message: string}
     */
    public function add(Server $server, string $key, string $value): array
    {
        $key = trim($key);

        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_.]*$/', $key)) {
            return ['ok' => false, 'message' => 'That is not a valid .env name.'];
        }

        $raw = $this->app->contents($server, self::FILE);

        if ($raw === null) {
            return ['ok' => false, 'message' => 'Could not read .env.'];
        }

        $file = DotEnvFile::parse($raw);

        if (array_key_exists($key, $file->all())) {
            return ['ok' => false, 'message' => "{$key} is already defined. Edit it in the list instead."];
        }

        $updated = $file->append($key, $value);

        if (!$this->app->put($server, self::FILE, $updated)) {
            return ['ok' => false, 'message' => 'Could not write .env.'];
        }

        return ['ok' => true, 'message' => "Added {$key}. Restart the app for it to take effect."];
    }

    /**
     * Decides which values start hidden. This is shoulder-surfing cover, not a
     * security boundary - anyone who can open this page can already read the raw
     * file in the file manager.
     */
    private function looksSecret(string $key): bool
    {
        foreach ((array) config('app-toolkit.secret_patterns', []) as $needle) {
            if (str_contains(mb_strtoupper($key), mb_strtoupper((string) $needle))) {
                return true;
            }
        }

        return false;
    }
}
