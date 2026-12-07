<?php

declare(strict_types=1);

/**
 * Static checks for the Blade views.
 *
 * `php -l` cannot see Blade: a view with a broken directive or a slot that does not
 * exist is valid PHP as far as the linter knows, and only shows up in the panel as a
 * white page or a piece of UI that silently never renders. Compiling the views for
 * real needs the whole panel, so this checks for the specific mistakes that have
 * actually happened here instead:
 *
 *  - unbalanced {{ }} / {!! !!} echoes and block directives
 *  - a Blade directive inside a component attribute, which Blade does not compile
 *  - slot names that do not exist on the Filament 5 components they are used with
 *  - body text directly inside <x-filament::callout>, which has no default slot
 *
 *   php tools/check-blade.php
 */

$root = dirname(__DIR__);
$errors = [];

$views = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));

/** Slot names Filament 4 and earlier used, which v5 silently drops. */
$deadSlots = ['headerEnd', 'footerActions', 'headerActions'];

/** Block directives that must open and close in pairs. */
$blocks = ['if' => 'endif', 'unless' => 'endunless', 'foreach' => 'endforeach', 'for' => 'endfor', 'forelse' => 'endforelse', 'switch' => 'endswitch', 'while' => 'endwhile', 'isset' => 'endisset', 'php' => 'endphp'];

foreach ($views as $file) {
    $path = $file->getPathname();

    if (!str_ends_with($path, '.blade.php') || str_contains($path, DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR) || str_contains($path, DIRECTORY_SEPARATOR . '.git' . DIRECTORY_SEPARATOR)) {
        continue;
    }

    $relative = ltrim(str_replace([$root, '\\'], ['', '/'], $path), '/');
    $source = (string) file_get_contents($path);

    // Comments can hold anything, including the very mistakes this looks for.
    $code = preg_replace('/\{\{--.*?--\}\}/s', '', $source) ?? $source;

    $report = static function (string $message, int $offset = -1) use (&$errors, $relative, $code): void {
        $line = $offset < 0 ? 1 : substr_count(substr($code, 0, $offset), "\n") + 1;
        $errors[] = "{$relative}:{$line}: {$message}";
    };

    if (substr_count($code, '{{') !== substr_count($code, '}}')) {
        $report('unbalanced {{ }}');
    }

    if (substr_count($code, '{!!') !== substr_count($code, '!!}')) {
        $report('unbalanced {!! !!}');
    }

    foreach ($blocks as $open => $close) {
        // @if( and @if ( both open; @endif, @elseif and the like do not match \b@if\b.
        $opened = preg_match_all('/(?<![\w@])@' . $open . '\b/', $code);
        $closed = preg_match_all('/(?<![\w@])@' . $close . '\b/', $code);

        // @forelse closes with @endforelse; @empty inside it is not a block of its own.
        if ($opened !== $closed) {
            $report("@{$open} opened {$opened} time(s) but @{$close} closed {$closed} time(s)");
        }
    }

    // A directive inside a component tag's attribute is passed through as text.
    if (preg_match_all('/<x-[\w.:-]+\b[^>]*?\s[\w:.-]+="[^"]*@(if|unless|foreach|isset|class|js)\b[^"]*"/s', $code, $matches, PREG_OFFSET_CAPTURE)) {
        foreach ($matches[0] as [$match, $offset]) {
            $report('Blade directive inside a component attribute is not compiled; use a :bound attribute instead', $offset);
        }
    }

    foreach ($deadSlots as $slot) {
        if (preg_match_all('/<x-slot\s+name="' . $slot . '"/', $code, $matches, PREG_OFFSET_CAPTURE)) {
            foreach ($matches[0] as [, $offset]) {
                $report("slot \"{$slot}\" does not exist in Filament 5 and never renders", $offset);
            }
        }
    }

    // Callouts render heading, description, footer and controls only. Anything else
    // in the body is dropped.
    if (preg_match_all('/<x-filament::callout\b[^>]*>(.*?)<\/x-filament::callout>/s', $code, $matches, PREG_OFFSET_CAPTURE)) {
        foreach ($matches[1] as [$body, $offset]) {
            $loose = trim(preg_replace('/<x-slot\b.*?<\/x-slot>/s', '', $body) ?? $body);

            if ($loose !== '') {
                $report('text directly inside <x-filament::callout> never renders; put it in a description slot', $offset);
            }
        }
    }
}

if ($errors !== []) {
    fwrite(STDERR, implode(PHP_EOL, $errors) . PHP_EOL);

    exit(1);
}

echo 'Blade views look consistent.' . PHP_EOL;
