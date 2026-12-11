<?php
namespace Grav\Plugin\Rechtstexte;

use Grav\Common\Cache;
use Grav\Common\Grav;
use Psr\Log\LoggerInterface;

/**
 * Holt einen Text, saeubert ihn und legt ihn ab. Gemeinsam genutzt von CLI, Push und Scheduler.
 *
 * Ausfallsicher: Ein Fehler (HTTP-Fehler, Timeout, Netz, kein JSON, leeres HTML) ueberschreibt nie die letzte gute
 * Kopie. Er landet in `last_error` derselben Datei und im Grav-Log; die Felder in Store::COPY_FIELDS bleiben byte-gleich.
 *
 * Leer gilt: beide Sprachen ohne Text, oder eine Sprache, die in der letzten Kopie Text hatte, kommt leer zurueck.
 * Eine Sprache, die es nie gab, darf leer bleiben (die Ausgabe faellt dann auf `fallback_lang` zurueck).
 *
 * Nach einer inhaltlich geaenderten Kopie wird der Grav-Cache geleert (cache-only), damit Seiten neu rendern.
 */
final class Refresher
{
    /** @var callable */
    private $clearCache;

    public function __construct(
        private Client $client,
        private Store $store,
        private Settings $settings,
        private ?LoggerInterface $log = null,
        ?callable $clearCache = null
    ) {
        $this->clearCache = $clearCache ?? static fn () => Cache::clearCache('cache-only');
    }

    public static function fromGrav(): self
    {
        $settings = Settings::fromGrav();
        $grav = Grav::instance();

        return new self($settings->client(), Store::fromGrav(), $settings, $grav['log'] ?? null);
    }

    /**
     * @return array{type:string, ok:bool, changed:bool, error:?string, status:?int}
     */
    public function refresh(string $type): array
    {
        $prev = $this->store->read($type);

        try {
            $data = $this->client->text($type);
            $de = Sanitizer::clean((string) ($data['html_de'] ?? ''));
            $en = Sanitizer::clean((string) ($data['html_en'] ?? ''));

            if (!Store::hasText($de) && !Store::hasText($en)) {
                throw new ApiException('Antwort ohne Text (html_de und html_en leer)', 200);
            }
            foreach (['de' => $de, 'en' => $en] as $lang => $html) {
                if (!Store::hasText($html) && Store::hasText($prev['html_' . $lang] ?? '')) {
                    throw new ApiException('Antwort mit leerem html_' . $lang . ', die letzte Kopie hatte Text', 200);
                }
            }

            $record = [
                'html_de' => $de,
                'html_en' => $en,
                'created' => (string) ($data['created'] ?? ''),
                'modified' => (string) ($data['modified'] ?? ''),
                'warnings' => (string) ($data['warnings'] ?? ''),
                'fetched_at' => date('c'),
                'last_error' => null,
            ];
            $changed = !Store::hasCopy($prev)
                || ($prev['html_de'] ?? null) !== $de
                || ($prev['html_en'] ?? null) !== $en
                || ($prev['modified'] ?? null) !== $record['modified']
                || ($prev['warnings'] ?? null) !== $record['warnings'];

            $this->store->write($type, $record);
            if ($changed) {
                ($this->clearCache)();
            }
            $this->log?->info(sprintf('rechtstexte: %s abgerufen (%s, modified %s)', $type,
                $changed ? 'geändert' : 'unverändert', $record['modified'] ?: '?'));

            return ['type' => $type, 'ok' => true, 'changed' => $changed, 'error' => null, 'status' => 200];
        } catch (ApiException $e) {
            return $this->fail($type, $prev, $e->getMessage(), $e->status);
        } catch (\Throwable $e) {
            return $this->fail($type, $prev, get_class($e) . ': ' . $e->getMessage(), null);
        }
    }

    /** @return list<array{type:string, ok:bool, changed:bool, error:?string, status:?int}> */
    public function refreshAll(): array
    {
        return array_map(fn ($t) => $this->refresh($t), Client::TEXT_TYPES);
    }

    private function fail(string $type, ?array $prev, string $message, ?int $status): array
    {
        $message = $this->settings->redact($message);
        $record = $prev ?? [];
        $record['last_error'] = ['at' => date('c'), 'status' => $status, 'message' => $message];
        try {
            $this->store->write($type, $record);
        } catch (\Throwable $e) {
            $this->log?->error('rechtstexte: Fehlerstand für ' . $type . ' nicht speicherbar: ' . $e->getMessage());
        }
        $this->log?->warning(sprintf('rechtstexte: Abruf %s fehlgeschlagen%s: %s — %s', $type,
            $status !== null ? ' (HTTP ' . $status . ')' : '', $message,
            Store::hasCopy($prev) ? 'letzte Kopie bleibt' : 'keine Kopie vorhanden'));

        return ['type' => $type, 'ok' => false, 'changed' => false, 'error' => $message, 'status' => $status];
    }
}
