<?php

namespace Catualus\MinecraftToolkit\Filament\Server\Pages;

use App\Enums\SubuserPermission;
use App\Models\Server;
use Catualus\MinecraftToolkit\Support\Minecraft;
use Filament\Facades\Filament;
use Filament\Pages\Page;

/**
 * Shared gate: Minecraft servers only, only for users who can read file contents,
 * and never while the server is suspended, installing, restoring a backup or
 * transferring (the same states the panel's own file manager refuses).
 *
 * Every write and restart re-checks permission live through canWriteFiles() and
 * canRestart(). Public methods on these pages can be called from the browser
 * directly, so properties set at mount time are display state only.
 */
abstract class MinecraftPage extends Page
{
    public static function canAccess(): bool
    {
        $server = Filament::getTenant();

        return $server instanceof Server
            && !$server->isInConflictState()
            && user()?->can(SubuserPermission::FileReadContent, $server)
            && app(Minecraft::class)->detect($server);
    }

    public static function getNavigationGroup(): ?string
    {
        return 'Minecraft';
    }

    protected function server(): Server
    {
        /** @var Server $server */
        $server = Filament::getTenant();

        return $server;
    }

    protected function canWriteFiles(): bool
    {
        return $this->allowed(SubuserPermission::FileUpdate);
    }

    protected function canRestart(): bool
    {
        return $this->allowed(SubuserPermission::ControlRestart);
    }

    protected function canUseConsole(): bool
    {
        return $this->allowed(SubuserPermission::ControlConsole);
    }

    private function allowed(SubuserPermission $permission): bool
    {
        $server = $this->server();

        return !$server->isInConflictState()
            && (bool) user()?->can($permission, $server);
    }

    protected function denied(): void
    {
        \Filament\Notifications\Notification::make()
            ->title('You do not have permission to modify this server\'s files.')
            ->danger()
            ->send();
    }
}
