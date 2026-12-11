<?php
namespace Grav\Plugin\Rechtstexte;

use Grav\Common\Grav;
use Psr\Log\LoggerInterface;

/**
 * Zeitgesteuerte Aktualisierung: Scheduler-Job (alle Texte) und Nachladen bei Bedarf (nach der Antwort).
 *
 * Faellig ist ein Text, wenn
 *   - es keine Kopie gibt, oder
 *   - `fetched_at` aelter als `max_age` ist,
 * aber nie, solange der letzte Fehler juenger als `max_age/4` ist: Ein Ausfall bei eRecht24 soll nicht jeden
 * Seitenaufruf treffen (bei 24 h hoechstens ein Versuch je 6 h).
 *
 * Nachladen: Der Renderer meldet beim Lesen einer Kopie per note(), ob sie faellig ist. Das Plugin ruft run() in
 * onShutdown auf, also nachdem Grav die Antwort ausgeliefert hat (fastcgi_finish_request). Das Rendern wartet nie.
 *
 * Sperre: `user/data/rechtstexte/.lock`, exklusiv angelegt. Wer sie nicht bekommt, laesst den Abruf aus. Eine Sperre,
 * die aelter als 120 s ist, gilt als verwaist (abgebrochener Prozess) und wird uebernommen.
 *
 * Ohne beide Schluessel passiert nichts: keine Anfrage, kein Fehlereintrag.
 */
final class Updater
{
    public const LOCK_STALE = 120;
    public const LOCK_FILE = '.lock';

    /** @var array<string,true> Typen, die in dieser Anfrage gerendert wurden und faellig sind */
    private static array $noted = [];

    /** @param \Closure(string):array{type:string, ok:bool, changed:bool, error:?string, status:?int} $refresh */
    public function __construct(
        private Store $store,
        private Settings $settings,
        private \Closure $refresh,
        private ?LoggerInterface $log = null
    ) {
    }

    public static function fromGrav(): self
    {
        $refresher = Refresher::fromGrav();

        return new self(Store::fromGrav(), Settings::fromGrav(),
            static fn (string $type) => $refresher->refresh($type), Grav::instance()['log'] ?? null);
    }

    public static function due(?array $record, int $maxAge, ?int $now = null): bool
    {
        $now ??= time();
        $errorAt = isset($record['last_error']['at']) ? strtotime((string) $record['last_error']['at']) : false;
        if ($errorAt !== false && $errorAt > $now - intdiv($maxAge, 4)) {
            return false;
        }
        if (!Store::hasCopy($record)) {
            return true;
        }
        $fetched = strtotime((string) ($record['fetched_at'] ?? '')) ?: 0;

        return $fetched < $now - $maxAge;
    }

    /** Vom Renderer: Kopie gelesen, bei Faelligkeit fuer das Nachladen vormerken. */
    public static function note(string $type, ?array $record, int $maxAge): void
    {
        if (self::due($record, $maxAge)) {
            self::$noted[$type] = true;
        }
    }

    /** @return list<string> */
    public static function noted(): array
    {
        return array_keys(self::$noted);
    }

    public static function reset(): void
    {
        self::$noted = [];
    }

    public function configured(): bool
    {
        return $this->settings->apiKey() !== '' && $this->settings->pluginKey() !== '';
    }

    /**
     * Holt die Texte unter der Sperre.
     *
     * @param list<string> $types
     * @param bool $onlyDue  true: nur faellige (Nachladen), false: alle (Scheduler)
     * @return list<array{type:string, ok:bool, changed:bool, error:?string, status:?int}>|null  null = Sperre belegt
     */
    public function run(array $types, bool $onlyDue, string $why): ?array
    {
        if (!$this->configured()) {
            return [];
        }
        $maxAge = $this->settings->maxAge();
        if ($onlyDue) {
            $types = array_values(array_filter($types, fn ($t) => self::due($this->store->read($t), $maxAge)));
            if ($types === []) {
                return [];
            }
        }
        if (!$this->acquire()) {
            $this->log?->debug('rechtstexte: ' . $why . ' übersprungen, Abruf läuft schon (Sperre)');

            return null;
        }
        $results = [];
        try {
            foreach ($types as $type) {
                // Unter der Sperre erneut pruefen: Ein anderer Prozess kann den Text eben geholt haben.
                if ($onlyDue && !self::due($this->store->read($type), $maxAge)) {
                    continue;
                }
                $results[] = ($this->refresh)($type);
            }
        } finally {
            $this->release();
        }
        if ($results !== []) {
            $this->log?->info(sprintf('rechtstexte: %s, %s', $why, implode(', ', array_map(
                static fn ($r) => $r['type'] . ' ' . ($r['ok'] ? ($r['changed'] ? 'geändert' : 'unverändert') : 'Fehler'),
                $results))));
        }

        return $results;
    }

    private function lockPath(): string
    {
        return $this->store->dir() . '/' . self::LOCK_FILE;
    }

    private function acquire(): bool
    {
        $dir = $this->store->dir();
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return false;
        }
        $file = $this->lockPath();
        for ($try = 0; $try < 2; $try++) {
            $fh = @fopen($file, 'x');
            if ($fh !== false) {
                fwrite($fh, json_encode(['pid' => getmypid(), 'at' => date('c')]) . "\n");
                fclose($fh);
                @chmod($file, 0664);

                return true;
            }
            clearstatcache(true, $file);
            $mtime = @filemtime($file);
            if ($mtime === false || $mtime >= time() - self::LOCK_STALE) {
                return false;
            }
            $this->log?->warning('rechtstexte: verwaiste Sperre (älter als ' . self::LOCK_STALE . ' s) übernommen');
            @unlink($file);
        }

        return false;
    }

    private function release(): void
    {
        @unlink($this->lockPath());
    }
}
