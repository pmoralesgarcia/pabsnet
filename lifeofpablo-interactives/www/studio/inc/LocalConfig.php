<?php
/** Updates settings in studio/config.php (this machine only; git ignores it) without disturbing the rest. */
declare(strict_types=1);

namespace Studio;

final class LocalConfig
{
    public static function file(): string
    {
        return dirname(__DIR__) . '/config.php';
    }

    /** Sets each key => value, replacing its line if it's there, otherwise adding it. */
    public static function set(array $values): void
    {
        $file = self::file();
        $src = is_file($file) ? (string) file_get_contents($file)
            : "<?php\n// Settings for this machine only (git ignores this file). See config.example.php for the rest.\nreturn [\n];\n";
        foreach ($values as $key => $value) {
            $line = '    ' . var_export($key, true) . ' => ' . var_export($value, true) . ',';
            $count = 0;
            // Callbacks, not replacement strings: values like password hashes are full of "$",
            // which preg_replace would read as backreferences.
            $src = preg_replace_callback('~^\s*' . preg_quote(var_export($key, true), '~') . '\s*=>.*,\s*$~m', fn() => $line, $src, 1, $count);
            if (!$count) {
                $src = preg_replace_callback('~return\s*\[~', fn() => "return [\n$line", $src, 1, $count);
            }
            if (!$count) {
                throw new \RuntimeException("Couldn't update $file. Add this line to it yourself:\n$line");
            }
        }
        file_put_contents($file, $src);
        @chmod($file, 0600);
    }

    /** Reads a line from the terminal, without echoing it when $hidden. */
    public static function ask(string $prompt, bool $hidden = false): string
    {
        fwrite(STDOUT, $prompt);
        $tty = $hidden && stream_isatty(STDIN);
        if ($tty) {
            shell_exec('stty -echo');
        }
        $line = fgets(STDIN);
        if ($tty) {
            shell_exec('stty echo');
            fwrite(STDOUT, "\n");
        }
        return trim((string) $line);
    }
}
