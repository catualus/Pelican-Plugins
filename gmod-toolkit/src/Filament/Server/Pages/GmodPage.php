<?php

namespace Catualus\GmodToolkit\Filament\Server\Pages;

use App\Enums\SubuserPermission;
use App\Models\Server;
use Catualus\GmodToolkit\Support\GarrysMod;
use Filament\Facades\Filament;
use Filament\Pages\Page;

/**
 * Shared gate for every page here: only shown on Garry's Mod servers, only to users
 * who can read the contents of that server's files (file.read alone only lists
 * directories), and never while the server is suspended, installing, restoring a
 * backup or transferring - the same states the panel's own file manager refuses.
 *
 * Every write, install and restart re-checks permission live through allowed().
 * Public methods on these pages can be called from the browser directly, so
 * properties set at mount time are display state only.
 */
abstract class GmodPage extends Page
{
    public static function canAccess(): bool
    {
        $server = Filament::getTenant();

        return $server instanceof Server
            && !$server->isInConflictState()
            && user()?->can(SubuserPermission::FileReadContent, $server)
            && app(GarrysMod::class)->detect($server);
    }

    public static function getNavigationGroup(): ?string
    {
        return "Garry's Mod";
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

    protected function allowed(SubuserPermission ...$permissions): bool
    {
        $server = $this->server();
        $user = user();

        if ($user === null || $server->isInConflictState()) {
            return false;
        }

        foreach ($permissions as $permission) {
            if (!$user->can($permission, $server)) {
                return false;
            }
        }

        return true;
    }
}
