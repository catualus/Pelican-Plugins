<?php

namespace Catualus\MinecraftToolkit\Filament\Server\Pages;

use BackedEnum;
use Catualus\MinecraftToolkit\Filament\Server\Pages\Concerns\PaginatesArrays;
use Catualus\MinecraftToolkit\Services\PlayerListService;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Collection;
use Livewire\Attributes\Locked;

class Players extends MinecraftPage implements HasTable
{
    use InteractsWithTable;
    use PaginatesArrays;

    public const LISTS = [
        'ops' => ['label' => 'Operators', 'file' => 'ops.json', 'key' => 'uuid'],
        'whitelist' => ['label' => 'Whitelist', 'file' => 'whitelist.json', 'key' => 'uuid'],
        'banned-players' => ['label' => 'Banned players', 'file' => 'banned-players.json', 'key' => 'uuid'],
        'banned-ips' => ['label' => 'Banned IPs', 'file' => 'banned-ips.json', 'key' => 'ip'],
    ];

    protected static string|BackedEnum|null $navigationIcon = 'tabler-users';

    protected static ?int $navigationSort = 31;

    protected string $view = 'minecraft-toolkit::players';

    /** @var array<string, list<array<string, mixed>>> */
    #[Locked]
    public array $lists = [];

    #[Locked]
    public string $activeList = 'ops';

    #[Locked]
    public bool $writable = false;

    public function mount(): void
    {
        $this->writable = $this->canWriteFiles();
        $this->load();
    }

    public function load(): void
    {
        $service = app(PlayerListService::class);

        foreach (array_keys(self::LISTS) as $list) {
            $this->lists[$list] = $service->read($this->server(), $list);
        }

        // Filament resolves the clicked row before a table action runs, which caches
        // the records; without this the table re-renders the rows from before the change.
        $this->flushCachedTableRecords();
    }

    public function setList(string $list): void
    {
        if (!array_key_exists($list, self::LISTS)) {
            return;
        }

        $this->activeList = $list;

        // Filters and paging from the previous list mean nothing in the next one.
        $this->resetTable();
    }

    /**
     * @return array<string, mixed>
     */
    public function meta(): array
    {
        return self::LISTS[$this->activeList];
    }

    public function count(string $list): int
    {
        return count($this->lists[$list] ?? []);
    }

    /**
     * Player heads are loaded by the browser from a third-party service, so whether
     * they appear at all is a deliberate choice rather than a default nobody sees.
     */
    public function avatarsEnabled(): bool
    {
        return (bool) config('minecraft-toolkit.player_avatars', true)
            && filled(config('minecraft-toolkit.player_avatar_url'));
    }

    public function table(Table $table): Table
    {
        $isIps = $this->activeList === 'banned-ips';
        $isBans = str_starts_with($this->activeList, 'banned');

        return $table
            ->records(fn (?string $search, ?string $sortColumn, ?string $sortDirection, int|string $page, int|string $recordsPerPage) => $this->arrayRecords(
                rows: $this->rows(),
                search: $search,
                sortColumn: $sortColumn,
                sortDirection: $sortDirection,
                page: $page,
                recordsPerPage: $recordsPerPage,
                searchable: ['label', 'identifier', 'reason'],
            ))
            ->resolveSelectedRecordsUsing(fn (array $keys, array $deselectedKeys, bool $isTrackingDeselectedKeys) => $this->selectedArrayRecords(
                rows: $this->rows(),
                keys: $keys,
                deselectedKeys: $deselectedKeys,
                isTrackingDeselectedKeys: $isTrackingDeselectedKeys,
                search: $this->getTableSearch(),
                searchable: ['label', 'identifier', 'reason'],
            ))
            ->searchable()
            ->searchPlaceholder($isIps ? 'Filter by IP' : 'Filter by name or UUID')
            ->paginated([25, 50, 100, 'all'])
            ->defaultPaginationPageOption(25)
            ->emptyStateHeading('Empty')
            ->emptyStateDescription(fn (): string => $this->meta()['file'] . ' has no entries.')
            ->emptyStateIcon('tabler-user-off')
            ->columns(array_values(array_filter([
                ($isIps || !$this->avatarsEnabled()) ? null : ImageColumn::make('avatar')
                    ->label('')
                    ->circular()
                    ->visibleFrom('sm')
                    ->extraImgAttributes(['loading' => 'lazy']),

                TextColumn::make('label')
                    ->label($isIps ? 'IP address' : 'Player')
                    ->sortable()
                    ->weight('medium')
                    ->description(fn (array $record): ?string => $isIps ? null : $record['identifier']),

                $this->activeList === 'ops' ? TextColumn::make('level')
                    ->label('Level')
                    ->badge()
                    ->sortable()
                    ->color(fn ($state): string => (int) $state >= 4 ? 'danger' : 'gray')
                    ->tooltip('4 grants every command, including stop and op.') : null,

                $isBans ? TextColumn::make('reason')
                    ->label('Reason')
                    ->wrap()
                    ->lineClamp(2)
                    ->placeholder(' - ') : null,

                $isBans ? TextColumn::make('created')
                    ->label('Banned')
                    ->visibleFrom('lg')
                    ->placeholder(' - ') : null,
            ])))
            ->recordActions([
                Action::make('remove')
                    ->label('Remove')
                    ->icon('tabler-trash')
                    ->color('danger')
                    ->authorize(fn (): bool => $this->canChange())
                    ->requiresConfirmation()
                    ->modalHeading(fn (array $record): string => 'Remove ' . $record['label'] . '?')
                    ->modalDescription(fn (): string => $this->howItApplies())
                    ->action(fn (array $record) => $this->remove($record['identifier'])),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    BulkAction::make('remove')
                        ->label('Remove selected')
                        ->icon('tabler-trash')
                        ->color('danger')
                        ->authorize(fn (): bool => $this->canChange())
                        ->requiresConfirmation()
                        ->modalDescription(fn (): string => 'Removes every selected entry. ' . $this->howItApplies())
                        ->action(fn (Collection $records) => $this->removeMany($records))
                        ->deselectRecordsAfterCompletion(),
                ]),
            ]);
    }

    /**
     * The active list flattened into table rows, so the four differently-shaped JSON
     * files can share one table definition.
     *
     * @return list<array<string, mixed>>
     */
    private function rows(): array
    {
        $meta = $this->meta();
        $rows = [];

        foreach ($this->lists[$this->activeList] ?? [] as $entry) {
            $identifier = (string) ($entry[$meta['key']] ?? '');

            if ($identifier === '') {
                continue;
            }

            $uuid = $entry['uuid'] ?? null;

            $rows[] = [
                '__key' => $identifier,
                'label' => (string) ($entry['name'] ?? $entry['ip'] ?? $identifier),
                'identifier' => $identifier,
                // Heads are fetched by the browser from a third party, so this is
                // config-gated - see player_avatars in config/minecraft-toolkit.php.
                'avatar' => $this->avatarsEnabled() && is_string($uuid) && $uuid !== ''
                    ? str_replace('{uuid}', $uuid, (string) config('minecraft-toolkit.player_avatar_url'))
                    : null,
                'level' => $entry['level'] ?? null,
                'reason' => $entry['reason'] ?? null,
                'created' => $entry['created'] ?? null,
            ];
        }

        return $rows;
    }

    /**
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('add')
                ->label(fn (): string => $this->activeList === 'banned-ips' ? 'Ban an IP' : 'Add a player')
                ->icon('tabler-plus')
                ->authorize(fn (): bool => $this->canChange())
                ->modalHeading(fn (): string => 'Add to ' . $this->meta()['label'])
                ->modalDescription(fn (): string => match (true) {
                    $this->live() => 'The server is running, so this is sent as a console command and the server updates its own list.',
                    $this->activeList === 'banned-ips' => 'Written to banned-ips.json. The server reads it the next time it starts.',
                    default => 'The UUID is looked up from Mojang first (or derived from the name on an offline-mode server). Minecraft matches these files on UUID, so an entry with only a name is silently ignored.',
                })
                ->schema(fn (): array => array_values(array_filter([
                    TextInput::make('name')
                        ->label($this->activeList === 'banned-ips' ? 'IP address' : 'Minecraft username')
                        ->required()
                        ->autocomplete(false),

                    $this->activeList === 'ops' ? Select::make('level')
                        ->label('Operator level')
                        ->default(4)
                        ->selectablePlaceholder(false)
                        ->options([
                            1 => '1 - bypass spawn protection',
                            2 => '2 - singleplayer cheat commands',
                            3 => '3 - kick, ban, op other players',
                            4 => '4 - everything, including stop',
                        ]) : null,
                ])))
                ->modalSubmitActionLabel('Add')
                ->action(fn (array $data) => $this->add((string) $data['name'], (int) ($data['level'] ?? 4))),
        ];
    }

    /** Per request, so the status is asked for once rather than per action closure. */
    private ?bool $running = null;

    /**
     * Whether the server is up, in which case changes go through the console: a
     * running server overwrites these files with its in-memory lists.
     */
    private function live(): bool
    {
        return $this->running ??= app(PlayerListService::class)->isRunning($this->server());
    }

    private function canChange(): bool
    {
        return $this->live() ? $this->canUseConsole() : $this->canWriteFiles();
    }

    private function howItApplies(): string
    {
        return $this->live()
            ? 'The server is running, so this is sent as a console command.'
            : 'Rewrites ' . $this->meta()['file'] . '. The server reads it the next time it starts.';
    }

    private function refuse(): void
    {
        if (!$this->live()) {
            $this->denied();

            return;
        }

        Notification::make()
            ->title('The server is running, so changes go through the console, and you do not have console permission. Stop the server to edit the file instead.')
            ->danger()
            ->send();
    }

    public function add(string $name, int $level): void
    {
        if (!$this->canChange()) {
            $this->refuse();

            return;
        }

        $live = $this->live();
        $result = app(PlayerListService::class)->add($this->server(), $this->activeList, $name, $level, $live);

        Notification::make()
            ->title($result['message'])
            ->status($result['ok'] ? 'success' : 'danger')
            ->send();

        if (!$live || !$result['ok']) {
            $this->load();

            return;
        }

        $field = $this->activeList === 'banned-ips' ? 'ip' : 'name';
        $wanted = mb_strtolower(trim($name));

        $this->loadAfterCommand(static fn (array $entries): bool => collect($entries)
            ->contains(fn ($entry): bool => mb_strtolower((string) ($entry[$field] ?? '')) === $wanted));
    }

    public function remove(string $identifier): void
    {
        if (!$this->canChange()) {
            $this->refuse();

            return;
        }

        $live = $this->live();
        $result = app(PlayerListService::class)->remove($this->server(), $this->activeList, $identifier, $live);

        Notification::make()
            ->title($result['message'])
            ->status($result['ok'] ? 'success' : 'danger')
            ->send();

        $this->afterRemove($live && $result['ok'], [$identifier]);
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $records
     */
    private function removeMany(Collection $records): void
    {
        if (!$this->canChange()) {
            $this->refuse();

            return;
        }

        $live = $this->live();
        $identifiers = $records->pluck('identifier')->map(fn ($id): string => (string) $id)->values()->all();

        $result = app(PlayerListService::class)->removeMany($this->server(), $this->activeList, $identifiers, $live);

        Notification::make()
            ->title($result['message'])
            ->status($result['ok'] ? 'success' : 'danger')
            ->send();

        $this->afterRemove($live && $result['ok'], $identifiers);
    }

    /**
     * @param  list<string>  $identifiers
     */
    private function afterRemove(bool $viaConsole, array $identifiers): void
    {
        if (!$viaConsole) {
            $this->load();

            return;
        }

        $key = $this->meta()['key'];

        $this->loadAfterCommand(static fn (array $entries): bool => !collect($entries)
            ->contains(fn ($entry): bool => in_array((string) ($entry[$key] ?? ''), $identifiers, true)));
    }

    /**
     * Re-reads the lists after a console command, waiting for the change to show.
     *
     * The server rewrites the file itself, a moment after the command - longer in
     * online mode, where it looks the player up first. Reading straight away showed
     * the list as it was, so a removed player stayed on screen. The wait is bounded:
     * a busy server, or one that rejected the command, must not hang the page, and
     * in that case the file is shown as it stands with a note to refresh.
     *
     * @param  callable(list<array<string, mixed>>): bool  $landed
     */
    private function loadAfterCommand(callable $landed): void
    {
        for ($attempt = 0; $attempt < 4; $attempt++) {
            usleep(400_000);

            $this->load();

            if ($landed($this->lists[$this->activeList] ?? [])) {
                return;
            }
        }

        Notification::make()
            ->title('The server has not written ' . $this->meta()['file'] . ' yet, so the list below may be behind. Refresh in a moment.')
            ->warning()
            ->send();
    }

    public static function getNavigationLabel(): string
    {
        return 'Players';
    }

    public function getTitle(): string
    {
        return 'Players';
    }

    public function getSubheading(): ?string
    {
        return implode(' - ', array_map(
            fn (string $list): string => self::LISTS[$list]['label'] . ' ' . $this->count($list),
            array_keys(self::LISTS),
        ));
    }
}
