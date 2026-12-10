<?php

namespace Catualus\AppToolkit\Filament\Server\Pages;

use App\Facades\Activity;
use App\Enums\SubuserPermission;
use App\Models\Server;
use BackedEnum;
use Catualus\AppToolkit\Services\DependencyService;
use Catualus\AppToolkit\Services\DeployService;
use Catualus\AppToolkit\Services\EnvService;
use Catualus\AppToolkit\Support\AppServer;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Livewire\Attributes\Locked;
use Throwable;

class AppPage extends Page
{
    protected static string|BackedEnum|null $navigationIcon = 'tabler-terminal-2';

    protected static ?int $navigationSort = 40;

    protected string $view = 'app-toolkit::app';

    /** @var array<string, mixed> */
    #[Locked]
    public array $deploy = [];

    /** @var list<array<string, mixed>> */
    #[Locked]
    public array $env = [];

    /** @var array<string, string> */
    public array $envValues = [];

    /**
     * What was in the file when the page loaded, so an edited value can be marked as
     * edited and the save summary can name what it is about to rewrite.
     *
     * @var array<string, string>
     */
    #[Locked]
    public array $envOriginal = [];

    /** @var array<string, mixed> */
    #[Locked]
    public array $dependencies = ['file' => null, 'groups' => []];

    public string $dependencySearch = '';

    #[Locked]
    public bool $writable = false;

    #[Locked]
    public bool $restartable = false;

    #[Locked]
    public bool $hasEnv = false;

    public static function canAccess(): bool
    {
        $server = Filament::getTenant();

        // Showing .env values is reading file contents, which the panel gates on
        // file.read-content (file.read alone only lists directories). Servers that are
        // suspended, installing, restoring or transferring are blocked the same way the
        // panel's own file manager blocks them.
        return $server instanceof Server
            && !$server->isInConflictState()
            && user()?->can(SubuserPermission::FileReadContent, $server)
            && app(AppServer::class)->detect($server);
    }

    public function mount(): void
    {
        $server = $this->server();

        $this->writable = $this->allowed(SubuserPermission::FileUpdate);
        $this->restartable = $this->allowed(SubuserPermission::ControlRestart);

        $this->load();

        // Showing .env is reading file contents, which the panel's own editor logs.
        if ($this->hasEnv) {
            try {
                Activity::event('server:file.read')->property('file', '/.env')->log();
            } catch (Throwable) {
                // Never fail the page over an audit entry.
            }
        }
    }

    public function load(): void
    {
        $server = $this->server();

        $this->deploy = app(DeployService::class)->status($server, $this->allowed(SubuserPermission::StartupRead));
        $this->dependencies = app(DependencyService::class)->read($server);

        $envService = app(EnvService::class);

        $this->hasEnv = $envService->exists($server);
        $this->env = $envService->entries($server);

        $this->envValues = [];

        foreach ($this->env as $entry) {
            $this->envValues[$this->slot($entry['key'])] = $entry['value'];
        }

        $this->envOriginal = $this->envValues;
    }

    public function isDirty(string $key): bool
    {
        $slot = $this->slot($key);

        return ($this->envValues[$slot] ?? null) !== ($this->envOriginal[$slot] ?? null);
    }

    /**
     * @return list<string>
     */
    public function dirtyKeys(): array
    {
        return array_values(array_filter(
            array_column($this->env, 'key'),
            fn (string $key): bool => $this->isDirty($key),
        ));
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function visibleDependencies(): array
    {
        $needle = mb_strtolower(trim($this->dependencySearch));

        if ($needle === '') {
            return $this->dependencies['groups'];
        }

        $groups = [];

        foreach ($this->dependencies['groups'] as $group) {
            $packages = array_values(array_filter(
                $group['packages'],
                static fn (array $package): bool => str_contains(mb_strtolower($package['name']), $needle),
            ));

            if ($packages !== []) {
                $groups[] = [...$group, 'packages' => $packages];
            }
        }

        return $groups;
    }

    /**
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('redeploy')
                ->label(fn (): string => $this->deploy['has_repo'] && $this->deploy['auto_update'] ? 'Pull & restart' : 'Restart')
                ->icon('tabler-refresh')
                ->color('warning')
                ->authorize(fn (): bool => $this->allowed(SubuserPermission::ControlRestart))
                ->requiresConfirmation()
                ->modalHeading('Restart this server?')
                ->modalDescription(fn (): string => match (true) {
                    !$this->deploy['has_repo'] => 'This app is not deployed from a repository, so this restarts the current files.',
                    $this->deploy['auto_update'] => 'The startup command pulls the latest commit before booting, so this does deploy new code.',
                    default => 'Auto Update is off, so the startup command will NOT pull. This restarts exactly the code that is on disk now.',
                })
                ->action(fn () => $this->redeploy()),

            Action::make('saveEnv')
                ->label('Save .env')
                ->icon('tabler-device-floppy')
                ->authorize(fn (): bool => $this->hasEnv && $this->allowed(SubuserPermission::FileUpdate))
                ->disabled(fn (): bool => $this->dirtyKeys() === [])
                ->requiresConfirmation()
                ->modalHeading('Write .env')
                ->modalDescription(fn (): string => $this->saveSummary())
                ->modalSubmitActionLabel('Save')
                ->action(fn () => $this->saveEnv()),

            Action::make('addKey')
                ->label('Add variable')
                ->icon('tabler-plus')
                ->color('gray')
                ->authorize(fn (): bool => $this->hasEnv && $this->allowed(SubuserPermission::FileUpdate))
                ->schema([
                    TextInput::make('key')
                        ->label('Name')
                        ->required()
                        ->rule('regex:/^[A-Za-z_][A-Za-z0-9_.]*$/')
                        ->validationMessages(['regex' => 'A .env name may only contain letters, digits, underscores and dots, and cannot start with a digit.'])
                        ->helperText('Appended to the end of the file. Existing lines are untouched.'),
                    TextInput::make('value')
                        ->label('Value')
                        ->helperText('Quoting is added only if the value would not survive being read back unquoted.'),
                ])
                ->action(fn (array $data) => $this->addKey($data['key'], (string) ($data['value'] ?? ''))),
        ];
    }

    private function saveSummary(): string
    {
        $dirty = $this->dirtyKeys();

        if ($dirty === []) {
            return 'Nothing has changed.';
        }

        return sprintf(
            'Rewrites %s: %s. Every other line - comments, ordering, blank lines, export prefixes and existing quoting - is left exactly as it was. Restart the app for the change to take effect.',
            count($dirty) === 1 ? 'one variable' : count($dirty) . ' variables',
            implode(', ', $dirty),
        );
    }

    public function saveEnv(): void
    {
        if (!$this->allowed(SubuserPermission::FileUpdate)) {
            $this->deniedFiles();

            return;
        }

        // Only what was edited, with what it was when the page loaded: writing every
        // value back would undo changes made elsewhere since, and the expected values
        // let the save refuse when a key being changed was itself changed elsewhere.
        $changes = [];
        $expected = [];

        foreach ($this->dirtyKeys() as $key) {
            $changes[$key] = $this->envValues[$this->slot($key)] ?? null;
            $expected[$key] = $this->envOriginal[$this->slot($key)] ?? null;
        }

        $result = app(EnvService::class)->save($this->server(), $changes, $expected);

        Notification::make()
            ->title($result['message'])
            ->status($result['ok'] ? 'success' : 'danger')
            ->send();

        // A failed save keeps the edits on screen.
        if ($result['ok']) {
            $this->load();
        }
    }

    /**
     * The key a variable's value is stored under in $envValues and $envOriginal.
     *
     * Hex, because wire:model treats dots as nested paths: bound by its real name, a
     * key like spring.datasource.url rendered empty and saving it crashed.
     */
    public function slot(string $key): string
    {
        return 'k' . bin2hex($key);
    }

    public function addKey(string $key, string $value): void
    {
        if (!$this->allowed(SubuserPermission::FileUpdate)) {
            $this->deniedFiles();

            return;
        }

        $result = app(EnvService::class)->add($this->server(), $key, $value);

        Notification::make()
            ->title($result['message'])
            ->status($result['ok'] ? 'success' : 'danger')
            ->send();

        $this->load();
    }

    public function redeploy(): void
    {
        if (!$this->allowed(SubuserPermission::ControlRestart)) {
            Notification::make()
                ->title('You do not have permission to restart this server.')
                ->danger()
                ->send();

            return;
        }

        $result = app(DeployService::class)->redeploy($this->server());

        Notification::make()
            ->title($result['message'])
            ->status($result['ok'] ? 'success' : 'danger')
            ->send();

        $this->load();
    }

    public static function getNavigationLabel(): string
    {
        return 'App';
    }

    public function getTitle(): string
    {
        return 'App';
    }

    public function getSubheading(): ?string
    {
        $runtime = match (app(AppServer::class)->runtime($this->server())) {
            AppServer::RUNTIME_NODE => 'Node.js application',
            AppServer::RUNTIME_PYTHON => 'Python application',
            default => null,
        };

        $dirty = count($this->dirtyKeys());

        return match (true) {
            $dirty > 0 && $runtime !== null => $runtime . ' - ' . $dirty . ' unsaved .env change' . ($dirty === 1 ? '' : 's'),
            $dirty > 0 => $dirty . ' unsaved .env change' . ($dirty === 1 ? '' : 's'),
            default => $runtime,
        };
    }

    protected function server(): Server
    {
        /** @var Server $server */
        $server = Filament::getTenant();

        return $server;
    }

    /**
     * Checked live on every call. Public methods on this page can be invoked from the
     * browser directly, so a flag set at mount time is display state only and never
     * the thing that decides whether a write or restart happens.
     */
    private function allowed(SubuserPermission $permission): bool
    {
        $server = $this->server();

        return !$server->isInConflictState()
            && (bool) user()?->can($permission, $server);
    }

    private function deniedFiles(): void
    {
        Notification::make()
            ->title('You do not have permission to modify this server\'s files.')
            ->danger()
            ->send();
    }
}
