<?php

namespace Catualus\QuickNav\Filament\Server\Toolbar;

use App\Enums\SubuserPermission;
use App\Filament\Server\Resources\Files\Pages\ListFiles;
use App\Models\Server;
use Catualus\QuickNav\Services\QuickNavResolver;
use Filament\Facades\Filament;
use Illuminate\Contracts\View\View;
use Livewire\Livewire;
use Throwable;

class QuickNavToolbar
{
    /**
     * Rendered into the file manager's own toolbar via a Filament table render hook.
     *
     * ListFiles defines table() itself rather than using CanModifyTable, so its
     * toolbar actions cannot be extended through Pelican's traits - the render hook
     * is the only way into that row.
     */
    public static function render(): View|string
    {
        $server = Filament::getTenant();

        if (!$server instanceof Server || !user()?->can(SubuserPermission::FileRead, $server)) {
            return '';
        }

        $historyLimit = max(0, (int) config('quick-nav.history_limit', 6));

        // From rc.5 the file list loads deferred, so its first render never contacts
        // the node. Resolving shortcuts probes directories, which would undo that, so
        // they are left out until the table has loaded; the component re-renders
        // then and this hook runs again with them. Pins and recents need no node and
        // are shown straight away.
        $shortcuts = self::tableLoaded()
            ? app(QuickNavResolver::class)->shortcuts($server)
            : [];

        // With no preset shortcuts, pins and history are still worth the button - they
        // work on any server. With those switched off too there is genuinely nothing to
        // offer, and the button hides rather than opening an empty menu.
        if ($shortcuts === [] && $historyLimit === 0) {
            return '';
        }

        return view('quick-nav::toolbar', [
            'shortcuts' => array_map(fn (array $shortcut): array => [
                'label' => $shortcut['label'],
                'icon' => $shortcut['icon'] ?? 'tabler-folder',
                'path' => trim($shortcut['path'], '/'),
                'url' => ListFiles::getUrl(['path' => trim($shortcut['path'], '/')]),
            ], $shortcuts),

            // The file list's path is a route segment rather than a query parameter,
            // so building a URL for an arbitrary folder means appending to this.
            'base' => rtrim(ListFiles::getUrl(), '/'),

            // Pins and history live in the browser - see the view. Keyed per user as
            // well as per server, so two people sharing a browser do not share pins.
            'storageKey' => 'quick-nav:' . user()?->id . ':' . $server->uuid,

            // The key older versions used, read when the new one is empty so existing pins carry over.
            'legacyKey' => 'quick-nav:' . $server->uuid,

            'historyLimit' => $historyLimit,
        ]);
    }

    /**
     * Whether the file manager's deferred table has loaded. True on panels without
     * deferred loading, where there is nothing to wait for.
     */
    private static function tableLoaded(): bool
    {
        try {
            $component = Livewire::current();
        } catch (Throwable) {
            return true;
        }

        if (!is_object($component) || !method_exists($component, 'isTableLoaded')) {
            return true;
        }

        return (bool) $component->isTableLoaded();
    }
}
