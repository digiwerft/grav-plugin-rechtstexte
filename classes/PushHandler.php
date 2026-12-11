<?php
namespace Grav\Plugin\Rechtstexte;

use Psr\Log\LoggerInterface;

/**
 * Beantwortet einen Push von eRecht24 an die push_route.
 *
 * eRecht24 schickt `erecht24_secret` und `erecht24_type`, bei POST als JSON, bei GET als Query (Formulardaten werden
 * ebenfalls angenommen). Der Push enthaelt keinen Text: Bei einem Texttyp ruft das Plugin ihn sofort selbst ab.
 *
 * Antworten (laut API-Spezifikation):
 *   gedrosselt                  429  (Throttle: 10 Fehlversuche je IP, 200 gesamt in 5 Minuten)
 *   Secret falsch/fehlt         401  (zaehlt als Fehlversuch; ohne client.json ist jedes Secret falsch)
 *   Typ unbekannt               400
 *   ping                        200  {"message":"pong"}
 *   message                     200  (Nachricht per GET /message abrufen und ins Log schreiben)
 *   Texttyp, Abruf erfolgreich  200, sonst 400
 * Andere HTTP-Methoden als GET/POST: 405.
 *
 * Secret-Vergleich per hash_equals. Weder Secret noch IP landen im Log.
 */
final class PushHandler
{
    /**
     * @param \Closure(string):array{ok:bool, changed:bool, error:?string} $refresh
     * @param \Closure():?array $message
     */
    public function __construct(
        private Store $store,
        private Throttle $throttle,
        private \Closure $refresh,
        private \Closure $message,
        private ?LoggerInterface $log = null
    ) {
    }

    public static function fromGrav(): self
    {
        $store = Store::fromGrav();
        $refresher = Refresher::fromGrav();
        $settings = Settings::fromGrav();
        $grav = \Grav\Common\Grav::instance();

        return new self($store, Throttle::forStore($store),
            static fn (string $type) => $refresher->refresh($type),
            static fn () => $settings->client()->message(),
            $grav['log'] ?? null);
    }

    /**
     * Liest die Push-Parameter: JSON-Body, sonst Formulardaten, sonst Query.
     *
     * @return array<string,mixed>
     */
    public static function params(string $method, string $body, ?array $parsedBody, array $query): array
    {
        if (strtoupper($method) === 'POST') {
            $json = $body !== '' ? json_decode($body, true) : null;
            if (is_array($json)) {
                return $json;
            }
            if (is_array($parsedBody) && $parsedBody !== []) {
                return $parsedBody;
            }
        }

        return $query;
    }

    /**
     * @param array<string,mixed> $params
     * @return array{0:int, 1:array<string,mixed>}  HTTP-Status und JSON-Antwort
     */
    public function handle(string $method, array $params, string $ip): array
    {
        $method = strtoupper($method);
        if ($method !== 'POST' && $method !== 'GET') {
            return [405, ['message' => 'Method not allowed']];
        }
        if ($this->throttle->blocked($ip)) {
            $this->log?->warning('rechtstexte: Push gedrosselt (zu viele Fehlversuche)');

            return [429, ['message' => 'Too many failed attempts, try again later']];
        }

        $given = $params['erecht24_secret'] ?? '';
        $expected = (string) ($this->store->read('client')['secret'] ?? '');
        if (!is_string($given) || $given === '' || $expected === '' || !hash_equals($expected, $given)) {
            $this->throttle->fail($ip);
            $this->log?->warning('rechtstexte: Push mit falschem oder fehlendem Secret abgewiesen'
                . ($expected === '' ? ' (diese Umgebung ist nicht angemeldet)' : ''));

            return [401, ['message' => 'Invalid secret']];
        }

        $type = $params['erecht24_type'] ?? '';
        if (!is_string($type) || !in_array($type, Client::PUSH_TYPES, true)) {
            $this->log?->warning('rechtstexte: Push mit unbekanntem Typ abgewiesen');

            return [400, ['message' => 'Invalid type']];
        }

        if ($type === 'ping') {
            return [200, ['message' => 'pong']];
        }

        if ($type === 'message') {
            try {
                $msg = ($this->message)();
                $text = $msg === null ? 'keine Nachricht'
                    : trim(strip_tags((string) ($msg['message_de'] ?? $msg['message'] ?? json_encode($msg))));
                $this->log?->notice('rechtstexte: Nachricht von eRecht24: ' . $text);
            } catch (\Throwable $e) {
                $this->log?->warning('rechtstexte: Nachricht von eRecht24 nicht abrufbar: ' . $e->getMessage());
            }

            return [200, ['message' => 'ok']];
        }

        $result = ($this->refresh)($type);
        if (!empty($result['ok'])) {
            $this->log?->info('rechtstexte: Push ' . $type . ' verarbeitet (' . (!empty($result['changed']) ? 'geändert' : 'unverändert') . ')');

            return [200, ['message' => 'ok', 'changed' => !empty($result['changed'])]];
        }

        return [400, ['message' => 'Fetching ' . $type . ' failed']];
    }
}
