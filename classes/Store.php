<?php
namespace Grav\Plugin\Rechtstexte;

use Grav\Common\Grav;

/**
 * Lokale Kopien unter user/data/rechtstexte/:
 *   <typ>.json   html_de, html_en, created, modified, warnings, fetched_at, last_error
 *   client.json  client_id, secret, push_uri, registered_at
 *
 * Jede Datei wird atomar geschrieben (Temp-Datei im selben Ordner, dann rename): Ein Leser sieht immer entweder den
 * alten oder den neuen Stand, nie eine halbe Datei. `last_error` ist {at, status, message} oder null.
 */
final class Store
{
    /** Felder, die den Text selbst ausmachen. Ein Fehler laesst sie unangetastet. */
    public const COPY_FIELDS = ['html_de', 'html_en', 'created', 'modified', 'warnings', 'fetched_at'];

    public function __construct(private string $dir)
    {
        $this->dir = rtrim($dir, '/');
    }

    public static function fromGrav(): self
    {
        $base = Grav::instance()['locator']->findResource('user-data://', true, true);

        return new self($base . '/rechtstexte');
    }

    public function dir(): string
    {
        return $this->dir;
    }

    public function path(string $name): string
    {
        if (!preg_match('/^[A-Za-z][A-Za-z0-9_-]*$/', $name)) {
            throw new \InvalidArgumentException('Ungültiger Dateiname: ' . $name);
        }

        return $this->dir . '/' . $name . '.json';
    }

    public function read(string $name): ?array
    {
        $file = $this->path($name);
        if (!is_file($file)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($file), true);

        return is_array($data) ? $data : null;
    }

    public function write(string $name, array $data): void
    {
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0775, true) && !is_dir($this->dir)) {
            throw new \RuntimeException('Ordner nicht anlegbar: ' . $this->dir);
        }
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $tmp = $this->dir . '/.' . $name . '.' . bin2hex(random_bytes(6)) . '.tmp';
        if (file_put_contents($tmp, $json . "\n", LOCK_EX) === false) {
            @unlink($tmp);
            throw new \RuntimeException('Schreiben fehlgeschlagen: ' . $tmp);
        }
        @chmod($tmp, 0664);
        if (!rename($tmp, $this->path($name))) {
            @unlink($tmp);
            throw new \RuntimeException('Umbenennen fehlgeschlagen: ' . $this->path($name));
        }
    }

    public function delete(string $name): bool
    {
        $file = $this->path($name);

        return !is_file($file) || unlink($file);
    }

    /** Gibt es eine brauchbare Kopie (mindestens eine Sprache mit Text)? */
    public static function hasCopy(?array $record): bool
    {
        return $record !== null && (self::hasText($record['html_de'] ?? '') || self::hasText($record['html_en'] ?? ''));
    }

    public static function hasText(?string $html): bool
    {
        if ($html === null || $html === '') {
            return false;
        }
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim(str_replace("\u{00AD}", '', $text)) !== '';
    }
}
