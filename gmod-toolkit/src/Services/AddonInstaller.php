<?php

namespace Catualus\GmodToolkit\Services;

use App\Models\Server;
use Catualus\GmodToolkit\Support\GarrysMod;

/**
 * Installs a catalogue addon by fetching it and having the daemon extract it.
 *
 * The panel cannot run shell commands, but it can fetch a URL and the daemon can
 * write bytes and extract an archive in place. The daemon's own remote-download
 * endpoint would be the obvious way to do the first part, but it rejects any response
 * without a Content-Length and GitHub never sends one for a generated archive - see
 * GarrysMod::fetchToServer().
 *
 * The work runs as a sequence of named steps rather than one long method, for two
 * reasons. It lets the page say what it is doing instead of freezing on a click, and
 * it means every step's result is checked before the next one starts.
 *
 * That second part is not decoration. An earlier version ran the whole thing in one
 * go and trusted each daemon call's response, and when an addon silently failed to
 * appear it still reported success and wrote a manifest entry saying so. Nothing here
 * is believed now: after the folder is moved into place the directory is read back,
 * and if the addon is not actually there the install fails and says so.
 */
class AddonInstaller
{
    /** Ordered, with the label shown while each is running. */
    public const STAGES = [
        'download' => 'Downloading the archive',
        'extract' => 'Extracting it',
        'locate' => 'Finding what was extracted',
        'park' => 'Moving the old copy aside',
        'place' => 'Putting it in place',
        'verify' => 'Checking it actually landed',
        'cleanup' => 'Tidying up',
        'record' => 'Recording what was installed',
    ];

    public function __construct(
        private readonly GarrysMod $gmod,
        private readonly AddonCatalogue $catalogue,
    ) {}

    /**
     * Prepares the state for installing one addon, without doing any work.
     *
     * @return array<string, mixed>  a plan, or one already marked failed
     */
    public function plan(Server $server, string $id, bool $update = false): array
    {
        $entry = $this->catalogue->find($server, $id);

        if ($entry === null) {
            return $this->failed($id, $id, 'That addon is not in the catalogue.');
        }

        if (!$entry['installable']) {
            return $this->failed($id, $entry['name'], "{$entry['name']} has no GitHub source, so it cannot be installed from here.");
        }

        if ($update && !$entry['installed']) {
            return $this->failed($id, $entry['name'], "{$entry['name']} is not installed.");
        }

        if (!$update && $entry['installed']) {
            return $this->failed($id, $entry['name'], "{$entry['name']} is already installed as {$entry['installed_folder']}.");
        }

        $root = 'garrysmod/' . $entry['target'];

        if ($update) {
            // The update works in garrysmod/<target>. A copy anywhere else - most often
            // addons/__disabled - would be left where it is while a second, enabled
            // copy is placed beside it, and Wings reports success when asked to move a
            // folder that is not there, so the "move aside" step cannot catch it.
            if ($entry['installed_root'] !== $root) {
                return $this->failed($id, $entry['name'], "{$entry['name']} is at {$entry['installed_path']}, not in {$root}. Enable it on the Addons page first, then update.");
            }

            // These hold the server owner's own configuration (DarkRP jobs, shipments
            // and so on). Replacing the folder replaces that work.
            if ($entry['holds_config']) {
                return $this->failed($id, $entry['name'], "{$entry['name']} holds your own configuration, which an update would overwrite. Back it up and update it by hand.");
            }
        }

        // Put right whatever an earlier, interrupted run left behind before looking at
        // anything else: the leftovers would otherwise make this run fail too.
        $recovered = $this->recover($server, $root, $id, $entry);

        if ($recovered !== null) {
            return $this->failed($id, $entry['name'], $recovered);
        }

        // Fresh, because the whole install is a diff against this list - a listing a
        // minute out of date would make the extracted folder impossible to identify.
        $before = $this->gmod->tryDirectoryNames($server, $root, fresh: true);

        if ($before === null) {
            return $this->failed($id, $entry['name'], "Could not list {$root}. Is the server's node reachable?");
        }

        $replacing = $update ? (string) $entry['installed_folder'] : null;

        if ($replacing !== null && !in_array($replacing, $before, true)) {
            return $this->failed($id, $entry['name'], "{$root}/{$replacing} is not there any more. Reload the page and try again.");
        }

        // A stray folder under the target name that is not the addon itself would be
        // silently overwritten by the rename, so refuse rather than guess.
        if ($replacing === null && in_array(mb_strtolower($entry['folder']), array_map('mb_strtolower', $before), true)) {
            return $this->failed($id, $entry['name'], "{$root}/{$entry['folder']} already exists. Remove or rename it first.");
        }

        // Resolved now and downloaded by sha, so what gets recorded is what was fetched.
        // If GitHub will not say, fall back to the branch and record nothing.
        $sha = $this->catalogue->headSha($entry['repo'], $entry['ref'], fresh: true);

        return [
            'id' => $id,
            'name' => $entry['name'],
            'repo' => $entry['repo'],
            'ref' => $entry['ref'],
            'sha' => $sha,
            'target' => $entry['target'],
            'zip_url' => $sha !== null ? AddonCatalogue::archiveUrl($entry['repo'], $sha) : $entry['zip_url'],
            'root' => $root,
            'folder' => $entry['folder'],
            'archive' => $id . '.gmod-toolkit.zip',
            'before' => $before,
            'replacing' => $replacing,
            'parked' => null,
            'extracted' => null,
            'stage' => 'download',
            'attempts' => 0,
            'verify_attempts' => 0,
            'log' => [],
            'done' => false,
            'ok' => false,
            'message' => '',
        ];
    }

    /**
     * Runs the plan's current stage and returns the plan advanced by one step.
     *
     * @param  array<string, mixed>  $plan
     * @return array<string, mixed>
     */
    public function step(Server $server, array $plan): array
    {
        if ($plan['done']) {
            return $plan;
        }

        return match ($plan['stage']) {
            'download' => $this->stepDownload($server, $plan),
            'extract' => $this->stepExtract($server, $plan),
            'locate' => $this->stepLocate($server, $plan),
            'park' => $this->stepPark($server, $plan),
            'place' => $this->stepPlace($server, $plan),
            'verify' => $this->stepVerify($server, $plan),
            'cleanup' => $this->stepCleanup($server, $plan),
            'record' => $this->stepRecord($server, $plan),
            default => $this->fail($server, $plan, 'Unknown installation stage.'),
        };
    }

    /**
     * @param  array<string, mixed>  $plan
     * @return array<string, mixed>
     */
    private function stepDownload(Server $server, array $plan): array
    {
        $result = $this->gmod->fetchToServer($server, $plan['zip_url'], $plan['root'], $plan['archive']);

        if (!$result['ok']) {
            return $this->fail($server, $plan, "Could not download {$plan['name']}: {$result['message']}", cleanArchive: false);
        }

        return $this->advance($plan, 'extract', $result['message']);
    }

    /**
     * @param  array<string, mixed>  $plan
     * @return array<string, mixed>
     */
    private function stepExtract(Server $server, array $plan): array
    {
        $result = $this->gmod->decompress($server, $plan['root'], $plan['archive']);

        if (!$result['ok']) {
            return $this->fail($server, $plan, "Could not extract {$plan['name']}: {$result['message']}");
        }

        return $this->advance($plan, 'locate', 'Extracted.');
    }

    /**
     * Works out which folder the archive created by diffing the directory listing,
     * rather than predicting GitHub's "<repo>-<ref>" naming - so a change in how
     * GitHub names its archives cannot leave a half-installed addon behind.
     *
     * @param  array<string, mixed>  $plan
     * @return array<string, mixed>
     */
    private function stepLocate(Server $server, array $plan): array
    {
        $after = $this->gmod->tryDirectoryNames($server, $plan['root'], fresh: true);

        if ($after === null) {
            if ($plan['attempts'] < 2) {
                $plan['attempts']++;

                return $this->advance($plan, 'locate', 'Could not list the folder, looking again.');
            }

            return $this->fail($server, $plan, "Could not list {$plan['root']} to find what the archive created.");
        }

        $created = array_values(array_diff($after, $plan['before']));

        if (count($created) === 1) {
            $plan['extracted'] = $created[0];

            return $this->advance(
                $plan,
                $plan['replacing'] === null ? 'place' : 'park',
                "Extracted {$created[0]}.",
            );
        }

        // One retry, in case the listing was read a moment too early.
        if ($created === [] && $plan['attempts'] < 2) {
            $plan['attempts']++;

            return $this->advance($plan, 'locate', 'Nothing new yet, looking again.');
        }

        return $this->fail($server, $plan, $created === []
            ? "The archive for {$plan['name']} extracted no new folder into {$plan['root']}."
            : "The archive for {$plan['name']} created " . count($created) . ' folders (' . implode(', ', $created) . '), so which one to keep is ambiguous.');
    }

    /**
     * On an update the existing copy is moved aside rather than deleted, and only
     * removed once the new one is verifiably in place - so a failure leaves the
     * server with a working addon rather than none.
     *
     * @param  array<string, mixed>  $plan
     * @return array<string, mixed>
     */
    private function stepPark(Server $server, array $plan): array
    {
        $parked = $plan['folder'] . '.gmod-toolkit-old';

        if (!$this->gmod->rename($server, $plan['root'], $plan['replacing'], $parked)) {
            return $this->fail($server, $plan, "Could not move the existing {$plan['replacing']} aside. Nothing was changed.");
        }

        $plan['parked'] = $parked;

        return $this->advance($plan, 'place', "Moved {$plan['replacing']} aside.");
    }

    /**
     * @param  array<string, mixed>  $plan
     * @return array<string, mixed>
     */
    private function stepPlace(Server $server, array $plan): array
    {
        if (!$this->gmod->rename($server, $plan['root'], $plan['extracted'], $plan['folder'])) {
            return $this->fail($server, $plan, "Extracted, but could not rename {$plan['extracted']} to {$plan['folder']}.");
        }

        return $this->advance($plan, 'verify', "Renamed {$plan['extracted']} to {$plan['folder']}.");
    }

    /**
     * Reads the directory back and confirms the addon is really there.
     *
     * Every step before this trusted a daemon response. This one trusts the
     * filesystem, because a chain of calls that each reported success is not the same
     * thing as an addon being installed - and reporting success when it is not there
     * is worse than reporting a failure.
     *
     * @param  array<string, mixed>  $plan
     * @return array<string, mixed>
     */
    private function stepVerify(Server $server, array $plan): array
    {
        // Straight to the daemon. Anything cached is by definition not evidence of
        // what the rename a moment ago actually did.
        $listing = $this->gmod->tryDirectoryNames($server, $plan['root'], fresh: true);

        if ($listing === null) {
            if ($plan['verify_attempts'] < 2) {
                $plan['verify_attempts']++;

                return $this->advance($plan, 'verify', 'Could not list the folder, looking again.');
            }

            // Not a failure to roll back: the rename may well have worked, and putting
            // the old copy back over a new one in place would leave neither working.
            // The next run's recovery step finishes the job either way.
            $plan['log'][] = $message = "Could not confirm {$plan['root']}/{$plan['folder']} is in place, because the folder could not be listed. Open the Library again once the server is reachable and it will tidy up.";
            $plan['stage'] = 'done';
            $plan['done'] = true;
            $plan['ok'] = false;
            $plan['message'] = $message;
            $this->gmod->forget($server);

            return $plan;
        }

        $present = array_map('mb_strtolower', $listing);

        if (!in_array(mb_strtolower($plan['folder']), $present, true)) {
            return $this->fail($server, $plan, sprintf(
                'Every step reported success, but %s/%s is not there afterwards, so nothing has been recorded as installed.',
                $plan['root'],
                $plan['folder'],
            ));
        }

        return $this->advance($plan, 'cleanup', "Confirmed {$plan['root']}/{$plan['folder']} exists.");
    }

    /**
     * @param  array<string, mixed>  $plan
     * @return array<string, mixed>
     */
    private function stepCleanup(Server $server, array $plan): array
    {
        $rubbish = [$plan['archive']];

        if ($plan['parked'] !== null) {
            $rubbish[] = $plan['parked'];
        }

        $this->gmod->delete($server, $plan['root'], $rubbish);

        return $this->advance($plan, 'record', 'Removed the archive.');
    }

    /**
     * @param  array<string, mixed>  $plan
     * @return array<string, mixed>
     */
    private function stepRecord(Server $server, array $plan): array
    {
        $recorded = $this->catalogue->recordInstall($server, $plan['id'], [
            'repo' => $plan['repo'],
            'ref' => $plan['ref'],
            'sha' => $plan['sha'] ?? null,
            'folder' => $plan['folder'],
            'target' => $plan['target'],
            'installed_at' => now()->toIso8601String(),
        ]);

        $this->gmod->forget($server);
        $this->catalogue->forgetManifest($server);

        // The addon is in place either way; a missing record only means the Library
        // cannot tell whether it is up to date, so this is a note, not a failure.
        $plan['log'][] = $recorded
            ? 'Recorded the commit it came from.'
            : 'Installed, but the install record could not be updated safely, so update status will show as unknown.';
        $plan['stage'] = 'done';
        $plan['done'] = true;
        $plan['ok'] = true;
        $plan['message'] = $plan['replacing'] === null
            ? "Installed {$plan['name']} to {$plan['root']}/{$plan['folder']}."
            : "Updated {$plan['name']} in {$plan['root']}/{$plan['folder']}.";

        return $plan;
    }

    /**
     * @param  array<string, mixed>  $plan
     * @return array<string, mixed>
     */
    private function advance(array $plan, string $stage, string $note): array
    {
        $plan['log'][] = $note;
        $plan['stage'] = $stage;

        return $plan;
    }

    /**
     * Gives up, leaving the server as close to how it was found as possible.
     *
     * @param  array<string, mixed>  $plan
     * @return array<string, mixed>
     */
    private function fail(Server $server, array $plan, string $message, bool $cleanArchive = true): array
    {
        $rubbish = $cleanArchive && $plan['archive'] !== '' ? [$plan['archive']] : [];

        // Only tidy away the extracted folder if it never got renamed into place.
        // Once `place` has succeeded that folder IS the addon, and deleting it because
        // a later step was unhappy would throw away a working install to tidy up after
        // ourselves - which is the opposite of what a failed install should do.
        if ($plan['extracted'] !== null && in_array($plan['stage'], ['park', 'place'], true)) {
            $rubbish[] = $plan['extracted'];
        }

        // One at a time: the daemon refuses the whole batch if a single entry is
        // already gone, which would otherwise leave the archive sitting there.
        foreach ($rubbish as $file) {
            $this->gmod->delete($server, $plan['root'], [$file]);
        }

        // An update that got as far as moving the old copy aside must put it back.
        if ($plan['parked'] !== null) {
            $this->gmod->rename($server, $plan['root'], $plan['parked'], $plan['replacing']);
        }

        $this->gmod->forget($server);

        $plan['log'][] = $message;
        $plan['stage'] = 'done';
        $plan['done'] = true;
        $plan['ok'] = false;
        $plan['message'] = $message;

        return $plan;
    }

    /**
     * @return array<string, mixed>
     */
    private function failed(string $id, string $name, string $message): array
    {
        return [
            'id' => $id,
            'name' => $name,
            'stage' => 'done',
            'done' => true,
            'ok' => false,
            'message' => $message,
            'log' => [$message],
            'root' => '',
            'folder' => '',
            'archive' => '',
            'before' => [],
            'replacing' => null,
            'parked' => null,
            'extracted' => null,
            'attempts' => 0,
            'verify_attempts' => 0,
        ];
    }

    /**
     * Cleans up after an install that was interrupted - the page closed mid-run, the
     * node dropped, the request timed out. Runs are driven by the browser, so this
     * happens, and what it leaves behind is not harmless: Garry's Mod loads every
     * folder in addons/, including a parked old copy or a half-renamed extract.
     *
     * Only names this installer itself creates are touched, matched exactly:
     *   <folder>.gmod-toolkit-old   the old copy moved aside during an update
     *   <repo>-<ref>, <repo>-<sha>  what a GitHub archive extracts to
     *   <id>.gmod-toolkit.zip       the downloaded archive
     *
     * @param  array<string, mixed>  $entry
     * @return string|null  a message when the plan should stop and be retried, else null
     */
    private function recover(Server $server, string $root, string $id, array $entry): ?string
    {
        $listing = $this->gmod->directory($server, $root, fresh: true);

        if ($listing === null) {
            return null; // plan() reports the failed listing itself.
        }

        $names = [];
        $files = [];

        foreach ($listing as $item) {
            if (!is_string($item['name'] ?? null)) {
                continue;
            }

            if (($item['directory'] ?? false) === true) {
                $names[] = $item['name'];
            } else {
                $files[] = $item['name'];
            }
        }

        $lower = array_map('mb_strtolower', $names);
        $folder = (string) $entry['folder'];
        $parked = $folder . '.gmod-toolkit-old';
        $touched = false;

        if (in_array(mb_strtolower($parked), $lower, true)) {
            if (!in_array(mb_strtolower($folder), $lower, true)) {
                // An update stopped after moving the old copy aside and before the new
                // one landed. Put the old copy back: it is the only one there is.
                $this->gmod->rename($server, $root, $parked, $folder);
                $this->gmod->forget($server);

                return "An earlier update of {$entry['name']} was interrupted, so the previous copy has been put back in {$root}/{$folder}. Reload the page and try again.";
            }

            // The new copy landed but the old one was never removed, so both load.
            $this->gmod->delete($server, $root, [$parked]);
            $touched = true;
        }

        $repoName = mb_strtolower(basename((string) $entry['repo']));
        $refSlug = mb_strtolower(str_replace('/', '-', (string) $entry['ref']));

        foreach ($names as $name) {
            $candidate = mb_strtolower($name);

            if ($candidate === mb_strtolower($folder)) {
                continue;
            }

            if ($candidate === $repoName . '-' . $refSlug || preg_match('/^' . preg_quote($repoName, '/') . '-[0-9a-f]{40}$/', $candidate)) {
                $this->gmod->delete($server, $root, [$name]);
                $touched = true;
            }
        }

        $archive = $id . '.gmod-toolkit.zip';

        if (in_array($archive, $files, true)) {
            $this->gmod->delete($server, $root, [$archive]);
            $touched = true;
        }

        if ($touched) {
            $this->gmod->forget($server);
        }

        return null;
    }

    /**
     * Removes an installed addon from disk and from the manifest.
     *
     * Only ever touches the folder the catalogue actually found - which may be under
     * one of the entry's detect aliases, or sitting in addons/__disabled - rather
     * than the name it would have used had it installed the addon itself.
     *
     * Like the install, this does not take the daemon's word for it: the directory is
     * read back and the folder must be gone before anything is recorded.
     *
     * @return array{ok: bool, message: string}
     */
    public function uninstall(Server $server, string $id): array
    {
        $entry = $this->catalogue->find($server, $id);

        if ($entry === null) {
            return ['ok' => false, 'message' => 'That addon is not in the catalogue.'];
        }

        if (!$entry['installed'] || $entry['installed_root'] === null) {
            return ['ok' => false, 'message' => "{$entry['name']} is not on this server."];
        }

        $root = (string) $entry['installed_root'];
        $folder = (string) $entry['installed_folder'];

        if (!$this->gmod->delete($server, $root, [$folder])) {
            return ['ok' => false, 'message' => "Could not delete {$root}/{$folder}."];
        }

        $present = array_map('mb_strtolower', $this->gmod->directoryNames($server, $root, fresh: true));

        if (in_array(mb_strtolower($folder), $present, true)) {
            return [
                'ok' => false,
                'message' => "The daemon reported the delete as done, but {$root}/{$folder} is still there. Nothing has been changed in the record.",
            ];
        }

        $forgotten = $this->catalogue->forgetInstall($server, $id);

        $this->gmod->forget($server);
        $this->catalogue->forgetManifest($server);

        return [
            'ok' => true,
            'message' => $forgotten
                ? "Removed {$root}/{$folder}. Restart the server to unload it."
                : "Removed {$root}/{$folder}, but the install record could not be rewritten.",
        ];
    }

    /**
     * The ids to install for an entry, dependencies first.
     *
     * Shallow on purpose - the catalogue's dependency graph is one level deep and a
     * general solver would be more machinery than the problem deserves.
     *
     * @return list<string>
     */
    public function order(Server $server, string $id): array
    {
        return array_map(
            static fn (array $entry): string => $entry['id'],
            $this->catalogue->withDependencies($server, $id),
        );
    }
}
