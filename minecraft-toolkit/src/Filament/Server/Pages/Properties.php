<?php

namespace Catualus\MinecraftToolkit\Filament\Server\Pages;

use App\Repositories\Daemon\DaemonServerRepository;
use BackedEnum;
use Catualus\MinecraftToolkit\Services\PropertiesService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Livewire\Attributes\Locked;
use Throwable;

class Properties extends MinecraftPage
{
    protected static string|BackedEnum|null $navigationIcon = 'tabler-settings';

    protected static ?int $navigationSort = 30;

    protected string $view = 'minecraft-toolkit::properties';

    /** @var list<array<string, mixed>> */
    #[Locked]
    public array $fields = [];

    /** @var array<string, mixed> */
    public array $values = [];

    /**
     * What was on disk when the page loaded, so a changed field can be marked as
     * changed. Kept separate from $values rather than re-read, because re-reading
     * would make every field look unchanged the moment it was edited.
     *
     * @var array<string, mixed>
     */
    #[Locked]
    public array $original = [];

    /** @var list<string> */
    #[Locked]
    public array $groups = [];

    public string $activeGroup = '';

    #[Locked]
    public bool $writable = false;

    #[Locked]
    public bool $restartable = false;

    public string $search = '';

    public function mount(): void
    {
        $this->writable = $this->canWriteFiles();
        $this->restartable = $this->canRestart();
        $this->load();
    }

    public function load(): void
    {
        $service = app(PropertiesService::class);

        $this->fields = $service->fields($this->server());
        $this->groups = $service->groups($this->fields);
        $this->values = [];

        foreach ($this->fields as $field) {
            // Booleans are kept as real booleans so a checkbox binds to them
            // directly. Everything else stays the string that was in the file, which
            // is what gets written back.
            $this->values[$this->slot($field['key'])] = $field['type'] === 'boolean'
                ? $field['value'] === 'true'
                : $field['value'];
        }

        $this->original = $this->values;

        if ($this->activeGroup === '' || !in_array($this->activeGroup, $this->groups, true)) {
            $this->activeGroup = $this->groups[0] ?? '';
        }
    }

    public function save(): void
    {
        if (!$this->canWriteFiles()) {
            $this->denied();

            return;
        }

        // Only what was edited, along with what it was when the page loaded, so the
        // save cannot write back stale copies of keys changed elsewhere since, and can
        // refuse when one of the keys being changed was itself changed elsewhere.
        $changes = [];
        $expected = [];

        foreach ($this->dirtyKeys() as $key) {
            $changes[$key] = $this->values[$this->slot($key)] ?? null;
            $expected[$key] = $this->original[$this->slot($key)] ?? null;
        }

        $result = app(PropertiesService::class)->save($this->server(), $changes, $expected);

        Notification::make()
            ->title($result['message'])
            ->status($result['ok'] ? 'success' : 'danger')
            ->send();

        // A failed save keeps the edits on screen rather than replacing them with
        // what is on disk.
        if ($result['ok']) {
            $this->load();
        }
    }

    /**
     * The key a property's value is stored under in $values and $original.
     *
     * Hex, because wire:model treats dots as nested paths: bound by its real name,
     * rcon.password rendered empty and saving it crashed on an array where a string
     * was expected.
     */
    public function slot(string $key): string
    {
        return 'k' . bin2hex($key);
    }

    public function restart(): void
    {
        if (!$this->canRestart()) {
            Notification::make()->title('You do not have permission to restart this server.')->danger()->send();

            return;
        }

        try {
            app(DaemonServerRepository::class)->setServer($this->server())->power('restart');
        } catch (Throwable $e) {
            // The raw exception names the node's address; log it, don't show it.
            report($e);

            Notification::make()->title('Could not restart the server. The node may be unreachable.')->danger()->send();

            return;
        }

        // So the panel's status badge asks the daemon again rather than showing the
        // state it cached before the restart.
        $this->server()->forgetStatus();

        Notification::make()->title('Restarting the server.')->success()->send();
    }

    /**
     * Fields in the visible group, or across every group while a search is active -
     * searching within one tab would hide the match you were looking for.
     *
     * @return list<array<string, mixed>>
     */
    public function visibleFields(): array
    {
        $needle = mb_strtolower(trim($this->search));

        return array_values(array_filter($this->fields, function (array $field) use ($needle): bool {
            if ($needle !== '') {
                return str_contains(mb_strtolower($field['key']), $needle)
                    || str_contains(mb_strtolower((string) ($field['help'] ?? '')), $needle);
            }

            return $field['group'] === $this->activeGroup;
        }));
    }

    public function isDirty(string $key): bool
    {
        $slot = $this->slot($key);

        return ($this->values[$slot] ?? null) !== ($this->original[$slot] ?? null);
    }

    /**
     * @return list<string>
     */
    public function dirtyKeys(): array
    {
        return array_values(array_filter(
            array_column($this->fields, 'key'),
            fn (string $key): bool => $this->isDirty($key),
        ));
    }

    public function countInGroup(string $group): int
    {
        return count(array_filter($this->fields, static fn (array $f): bool => $f['group'] === $group));
    }

    public function dirtyInGroup(string $group): int
    {
        return count(array_filter(
            $this->fields,
            fn (array $f): bool => $f['group'] === $group && $this->isDirty($f['key']),
        ));
    }

    public function setGroup(string $group): void
    {
        $this->activeGroup = $group;
    }

    public function revert(): void
    {
        $this->values = $this->original;
    }

    /**
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('save')
                ->label('Save changes')
                ->icon('tabler-device-floppy')
                ->authorize(fn (): bool => $this->canWriteFiles())
                ->disabled(fn (): bool => $this->dirtyKeys() === [])
                ->requiresConfirmation()
                ->modalHeading('Write server.properties')
                ->modalDescription(fn (): string => $this->saveSummary())
                ->modalSubmitActionLabel('Save')
                ->action(fn () => $this->save()),

            Action::make('revert')
                ->label('Discard changes')
                ->icon('tabler-arrow-back-up')
                ->color('gray')
                ->visible(fn (): bool => $this->dirtyKeys() !== [])
                ->action(fn () => $this->revert()),

            Action::make('restart')
                ->label('Restart server')
                ->icon('tabler-refresh')
                ->color('warning')
                ->authorize(fn (): bool => $this->canRestart())
                ->requiresConfirmation()
                ->modalHeading('Restart the server?')
                ->modalDescription('Everyone online is disconnected. server.properties is only read at startup, so changes do not apply until this happens.')
                ->action(fn () => $this->restart()),
        ];
    }

    private function saveSummary(): string
    {
        $dirty = $this->dirtyKeys();

        if ($dirty === []) {
            return 'Nothing has changed.';
        }

        $listed = array_slice($dirty, 0, 8);
        $more = count($dirty) - count($listed);

        return sprintf(
            'Rewrites %s: %s%s. Every other line - comments, ordering and Java\'s escaping - is left exactly as it was. A restart is needed before the server reads it.',
            count($dirty) === 1 ? 'one setting' : count($dirty) . ' settings',
            implode(', ', $listed),
            $more > 0 ? " and {$more} more" : '',
        );
    }

    public static function getNavigationLabel(): string
    {
        return 'Properties';
    }

    public function getTitle(): string
    {
        return 'server.properties';
    }

    public function getSubheading(): ?string
    {
        if ($this->fields === []) {
            return null;
        }

        $dirty = count($this->dirtyKeys());

        return $dirty === 0
            ? count($this->fields) . ' settings'
            : count($this->fields) . ' settings - ' . $dirty . ' unsaved';
    }
}
