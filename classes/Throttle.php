<?php
namespace Grav\Plugin\Rechtstexte;

/**
 * Drosselung fehlgeschlagener Push-Aufrufe (falsches oder fehlendes Secret), wie im WordPress-Plugin von eRecht24:
 * hoechstens `perIp` Fehlversuche je IP und `total` insgesamt in `window` Sekunden, danach 429 fuer alle Aufrufe,
 * bis die aeltesten Fehlversuche aus dem Fenster fallen.
 *
 * Keine personenbezogenen Daten: Gespeichert wird nur ein HMAC der IP (Salz zufaellig, in derselben Datei) samt
 * Zeitstempel, und nur fuer die Dauer des Fensters. Die Datei liegt neben den Kopien (`throttle.json`) und wird unter
 * flock gelesen und geschrieben, damit parallele Aufrufe keinen Zaehler verlieren.
 */
final class Throttle
{
    public function __construct(
        private string $file,
        private int $perIp = 10,
        private int $total = 200,
        private int $window = 300
    ) {
    }

    public static function forStore(Store $store): self
    {
        return new self($store->dir() . '/throttle.json');
    }

    /** Ist diese IP (oder der Push insgesamt) gerade gesperrt? */
    public function blocked(string $ip, ?int $now = null): bool
    {
        $now ??= time();
        $result = false;
        $this->withState(function (array $state) use ($ip, $now, &$result) {
            $fails = $this->prune($state['fails'], $now);
            $mine = $this->hash($ip, $state['salt']);
            $result = count($fails) >= $this->total
                || count(array_filter($fails, static fn ($f) => $f[0] === $mine)) >= $this->perIp;

            return null; // nichts schreiben
        });

        return $result;
    }

    /** Fehlversuch zaehlen. */
    public function fail(string $ip, ?int $now = null): void
    {
        $now ??= time();
        $this->withState(function (array $state) use ($ip, $now) {
            $state['fails'] = $this->prune($state['fails'], $now);
            $state['fails'][] = [$this->hash($ip, $state['salt']), $now];

            return $state;
        });
    }

    /** @param callable(array{salt:string, fails:list<array{0:string,1:int}>}):?array $fn */
    private function withState(callable $fn): void
    {
        $dir = dirname($this->file);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException('Ordner nicht anlegbar: ' . $dir);
        }
        $fh = fopen($this->file, 'c+');
        if ($fh === false) {
            throw new \RuntimeException('Drosseldatei nicht lesbar: ' . $this->file);
        }
        try {
            flock($fh, LOCK_EX);
            $state = json_decode((string) stream_get_contents($fh), true);
            if (!is_array($state) || !is_string($state['salt'] ?? null) || !is_array($state['fails'] ?? null)) {
                $state = ['salt' => bin2hex(random_bytes(16)), 'fails' => []];
            }
            $new = $fn($state);
            if ($new !== null || (fstat($fh)['size'] ?? 0) === 0) {
                $new ??= $state;
                ftruncate($fh, 0);
                rewind($fh);
                fwrite($fh, json_encode($new, JSON_UNESCAPED_SLASHES) . "\n");
                fflush($fh);
                @chmod($this->file, 0664);
            }
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }

    private function prune(array $fails, int $now): array
    {
        return array_values(array_filter($fails,
            fn ($f) => is_array($f) && isset($f[0], $f[1]) && (int) $f[1] > $now - $this->window));
    }

    private function hash(string $ip, string $salt): string
    {
        return substr(hash_hmac('sha256', $ip, $salt), 0, 16);
    }
}
