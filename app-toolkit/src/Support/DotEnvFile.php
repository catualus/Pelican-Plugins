<?php

namespace Catualus\AppToolkit\Support;

/**
 * A .env reader/writer that edits in place.
 *
 * Same approach as a properties file: every original line is kept verbatim and only
 * the lines whose values actually changed are rewritten, so comments, ordering, blank
 * lines, `export` prefixes and existing quoting all survive a round trip untouched.
 */
final class DotEnvFile
{
    /** @var list<array{type: string, raw: ?string, key?: string, value?: string, export?: bool, quote?: string, suffix?: string, multiline?: bool}> */
    private array $lines = [];

    /** A UTF-8 byte order mark the file started with, written back as it was. */
    private string $bom = '';

    /** The file's own line ending, so a CRLF file does not come back as LF. */
    private string $eol = "\n";

    /**
     * The exact bytes after the last line of content - which may be several blank
     * lines, or none at all. Reproduced verbatim so "everything you did not change
     * keeps its exact bytes" is true of the end of the file as well as the middle.
     */
    private string $trailer = '';

    public static function parse(string $raw): self
    {
        $file = new self();

        // A BOM would otherwise become part of the first key, hiding it from the
        // editor and making it impossible to change.
        if (str_starts_with($raw, "\xEF\xBB\xBF")) {
            $file->bom = "\xEF\xBB\xBF";
            $raw = substr($raw, 3);
        }

        $file->eol = str_contains($raw, "\r\n") ? "\r\n" : "\n";

        $body = rtrim($raw, "\r\n");
        $file->trailer = substr($raw, strlen($body));

        // Explicit line endings, not \R: without the u flag \R also matches the single
        // bytes 0x85, 0x0B and 0x0C, and 0x85 occurs inside common UTF-8 characters,
        // which would split a line mid-character and corrupt it on save.
        $physical = preg_split('/\r\n|\n|\r/', $body) ?: [];
        $count = count($physical);

        for ($n = 0; $n < $count; $n++) {
            $line = $physical[$n];
            $trimmed = trim($line);

            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                $file->lines[] = ['type' => 'other', 'raw' => $line];

                continue;
            }

            $body = $trimmed;
            $export = false;

            if (str_starts_with($body, 'export ')) {
                $body = ltrim(substr($body, 7));
                $export = true;
            }

            $at = strpos($body, '=');

            if ($at === false) {
                $file->lines[] = ['type' => 'other', 'raw' => $line];

                continue;
            }

            $key = rtrim(substr($body, 0, $at));
            $rest = ltrim(substr($body, $at + 1));

            if (!preg_match('/^[A-Za-z_][A-Za-z0-9_.]*$/', $key)) {
                $file->lines[] = ['type' => 'other', 'raw' => $line];

                continue;
            }

            $raw = $line;
            $multiline = false;

            // A quoted value whose closing quote is on a later line (a PEM key, a
            // JSON blob). dotenv loaders read these as one value with real newlines,
            // so the whole block is one entry and keeps its lines verbatim.
            if (($rest[0] ?? '') === '"' || ($rest[0] ?? '') === "'") {
                $quote = $rest[0];
                $end = $n;

                while (self::closingQuote($rest, $quote) === null && $end + 1 < $count) {
                    $end++;
                    $rest .= "\n" . $physical[$end];
                }

                if ($end > $n && self::closingQuote($rest, $quote) !== null) {
                    $raw = implode($file->eol, array_slice($physical, $n, $end - $n + 1));
                    $multiline = true;
                    $n = $end;
                } elseif ($end > $n) {
                    // Never closed: not a value any loader would read. Keep the line
                    // untouched and carry on from the next one.
                    $rest = substr($rest, 0, strpos($rest, "\n"));
                }
            }

            [$value, $quote, $suffix] = self::readValue($rest);

            $file->lines[] = [
                'type' => 'entry',
                'raw' => $raw,
                'key' => $key,
                'value' => $value,
                'export' => $export,
                'quote' => $quote,
                'suffix' => $suffix,
                'multiline' => $multiline,
            ];
        }

        return $file;
    }

    /**
     * @return array<string, string>
     */
    public function all(): array
    {
        $values = [];

        foreach ($this->lines as $line) {
            if ($line['type'] === 'entry') {
                $values[$line['key']] = $line['value'];
            }
        }

        return $values;
    }

    /**
     * Keys whose value spans several lines. The editor cannot show those faithfully in
     * a single-line input, so callers treat them as read-only.
     *
     * @return list<string>
     */
    public function multilineKeys(): array
    {
        $keys = [];

        foreach ($this->lines as $line) {
            if ($line['type'] === 'entry' && $line['multiline']) {
                $keys[] = $line['key'];
            }
        }

        return $keys;
    }

    /**
     * @param  array<string, string>  $values
     */
    public function merge(array $values): self
    {
        foreach ($this->lines as $index => $line) {
            if ($line['type'] !== 'entry' || !array_key_exists($line['key'], $values)) {
                continue;
            }

            $new = (string) $values[$line['key']];

            if ($new === $line['value']) {
                continue;
            }

            $this->lines[$index]['value'] = $new;
            // Dropping raw marks the line for re-serialisation.
            $this->lines[$index]['raw'] = null;
        }

        return $this;
    }

    public function render(): string
    {
        $out = [];

        foreach ($this->lines as $line) {
            if ($line['raw'] !== null) {
                $out[] = $line['raw'];

                continue;
            }

            $value = $line['multiline']
                ? self::quoteMultiline($line['value'], $line['quote'], $this->eol)
                : self::quote($line['value'], $line['quote']);

            // The suffix is whatever followed the value - an inline comment, usually -
            // and belongs to the line, not to the value being replaced.
            $out[] = ($line['export'] ? 'export ' : '') . $line['key'] . '=' . $value . $line['suffix'];
        }

        return $this->bom . implode($this->eol, $out) . $this->trailer;
    }

    /**
     * The file with one new variable added at the end.
     *
     * An append rather than a re-render, so every existing line keeps its exact
     * bytes, and using the file's own line ending rather than assuming LF.
     */
    public function append(string $key, string $value): string
    {
        $rendered = $this->render();

        // Only add a separator if the file does not already end with a line break;
        // a file that ends in blank lines keeps them, and the new entry goes after.
        $separator = ($rendered === '' || str_ends_with($rendered, "\n")) ? '' : $this->eol;

        return $rendered . $separator . self::line($key, $value) . $this->eol;
    }

    /**
     * A single KEY=value line, quoted the same way render() would quote it. Used when
     * appending a new variable, so an added line is indistinguishable from one this
     * class wrote itself.
     */
    public static function line(string $key, string $value): string
    {
        return $key . '=' . self::quote($value, '');
    }

    /**
     * @return array{string, string, string}  the value, which quote style held it, and
     *                                        what followed it on the line
     */
    private static function readValue(string $rest): array
    {
        if ($rest === '') {
            return ['', '', ''];
        }

        $first = $rest[0];

        if ($first === '"' || $first === "'") {
            $end = self::closingQuote($rest, $first);

            if ($end !== null) {
                $inner = substr($rest, 1, $end - 1);

                // Only double quotes process escapes, same as dotenv itself.
                return [$first === '"' ? self::unescape($inner) : $inner, $first, substr($rest, $end + 1)];
            }
        }

        // Unquoted values end at an inline comment, which is kept with its spacing.
        if (preg_match('/^(.*?)(\s+#.*)$/s', $rest, $match)) {
            return [$match[1], '', $match[2]];
        }

        $value = rtrim($rest);

        return [$value, '', substr($rest, strlen($value))];
    }

    private static function closingQuote(string $rest, string $quote): ?int
    {
        $length = strlen($rest);

        for ($i = 1; $i < $length; $i++) {
            if ($rest[$i] === '\\' && $quote === '"') {
                $i++;

                continue;
            }

            if ($rest[$i] === $quote) {
                return $i;
            }
        }

        return null;
    }

    /**
     * One left-to-right pass, so `\\n` is a backslash followed by `n` rather than a
     * backslash followed by a newline - which is what sequential str_replace calls
     * produced, turning `C:\\new` into `C:` + newline + `ew`.
     */
    private static function unescape(string $value): string
    {
        return preg_replace_callback(
            '/\\\\(.)/s',
            static fn (array $m): string => match ($m[1]) {
                'n' => "\n",
                'r' => "\r",
                't' => "\t",
                '"' => '"',
                '\\' => '\\',
                default => '\\' . $m[1],
            },
            $value,
        ) ?? $value;
    }

    /**
     * Keeps the original quote style where there was one, and adds double quotes
     * when a bare value would no longer parse back to itself.
     */
    private static function quote(string $value, string $existing): string
    {
        $needsQuotes = $value === ''
            ? false
            : (bool) preg_match('/[\s#"\'\\\\$]/', $value);

        $singleSafe = !str_contains($value, "'") && !preg_match('/[\r\n]/', $value);

        if ($existing === "'" && $singleSafe) {
            return "'" . $value . "'";
        }

        if ($existing === '' && !$needsQuotes) {
            return $value;
        }

        // Double quotes let dotenv loaders expand `$NAME`; single quotes are literal
        // in every one of them, so a value with a `$` in it stays the value typed.
        if (str_contains($value, '$') && $singleSafe) {
            return "'" . $value . "'";
        }

        return '"' . str_replace(['\\', '"', "\n", "\r", "\t"], ['\\\\', '\\"', '\\n', '\\r', '\\t'], $value) . '"';
    }

    /**
     * Writes a multi-line value back the way it came: real line breaks inside the
     * quotes, in the file's own line ending.
     */
    private static function quoteMultiline(string $value, string $existing, string $eol): string
    {
        if ($existing === "'" && !str_contains($value, "'")) {
            return "'" . str_replace("\n", $eol, $value) . "'";
        }

        return '"' . str_replace(['\\', '"', "\n"], ['\\\\', '\\"', $eol], $value) . '"';
    }
}
