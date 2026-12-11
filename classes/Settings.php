<?php
namespace Grav\Plugin\Rechtstexte;

use Grav\Common\Grav;

/**
 * Plugin-Einstellungen mit Vorrang der Umgebungsvariablen fuer die Schluessel.
 *
 * Schluessel verlassen diese Klasse nur ueber apiKey()/pluginKey() Richtung API. Fuer Ausgaben und Logs gibt es
 * mask() (letzte 4 Zeichen) und redact() als Sicherheitsnetz fuer Fremdtexte, in denen ein Schluessel stehen koennte.
 */
final class Settings
{
    public const ENV_API_KEY = 'ERECHT24_API_KEY';
    public const ENV_PLUGIN_KEY = 'ERECHT24_PLUGIN_KEY';
    public const DEFAULT_BASE_URL = 'https://api.e-recht24.de/v2';

    /**
     * Eingebauter Plugin-Schluessel, greift nur ohne ERECHT24_PLUGIN_KEY und ohne `plugin_key` in der Config.
     * Vorerst der oeffentliche Demo-Schluessel aus der API-Dokumentation (eRecht24 v2, securitySchemes), bis
     * eRecht24 der DIGIWERFT einen eigenen Entwickler-Schluessel vergibt. Dann hier ersetzen.
     */
    public const BUILTIN_PLUGIN_KEY = '3jh4uhn8u69i97kj9timk466748996ikhkjhlk67plli08lhkijgh8z4363gr53v';
    public const BUILTIN_PLUGIN_KEY_LABEL = 'eingebaut (Demo-Schluessel der API-Doku)';

    /** @param array<string,mixed> $config */
    public function __construct(private array $config)
    {
    }

    public static function fromGrav(): self
    {
        return new self((array) Grav::instance()['config']->get('plugins.rechtstexte', []));
    }

    public function apiKey(): string
    {
        return self::env(self::ENV_API_KEY) ?? trim((string) ($this->config['api_key'] ?? ''));
    }

    public function pluginKey(): string
    {
        $configured = self::env(self::ENV_PLUGIN_KEY) ?? trim((string) ($this->config['plugin_key'] ?? ''));

        return $configured !== '' ? $configured : self::BUILTIN_PLUGIN_KEY;
    }

    /** Woher ein Schluessel stammt: 'Umgebung', 'Config', beim Plugin-Schluessel 'eingebaut', sonst 'fehlt'. */
    public function keySource(string $which): string
    {
        $env = $which === 'api' ? self::ENV_API_KEY : self::ENV_PLUGIN_KEY;
        if (self::env($env) !== null) {
            return 'Umgebung (' . $env . ')';
        }
        $value = trim((string) ($this->config[$which === 'api' ? 'api_key' : 'plugin_key'] ?? ''));

        if ($value !== '') {
            return 'Config';
        }

        return $which === 'plugin' && self::BUILTIN_PLUGIN_KEY !== '' ? self::BUILTIN_PLUGIN_KEY_LABEL : 'fehlt';
    }

    public function baseUrl(): string
    {
        $url = trim((string) ($this->config['base_url'] ?? ''));

        return rtrim($url !== '' ? $url : self::DEFAULT_BASE_URL, '/');
    }

    public function pushRoute(): string
    {
        return '/' . trim((string) ($this->config['push_route'] ?? '/rechtstexte/push'), '/');
    }

    public function maxAge(): int
    {
        return max(60, (int) ($this->config['max_age'] ?? 86400));
    }

    public function scheduler(): string
    {
        return (string) ($this->config['scheduler'] ?? '0 4 * * *');
    }

    public function fallbackLang(): string
    {
        $lang = (string) ($this->config['fallback_lang'] ?? 'de');

        return in_array($lang, ['de', 'en'], true) ? $lang : 'de';
    }

    public function client(): Client
    {
        return new Client($this->baseUrl(), $this->apiKey(), $this->pluginKey());
    }

    /** Nur die letzten 4 Zeichen und die Laenge, nie der ganze Schluessel. */
    public static function mask(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '(leer)';
        }

        return '…' . substr($value, -4) . ' (' . strlen($value) . ' Zeichen)';
    }

    /** Ersetzt jedes Vorkommen eines Schluessels in einem Text durch seine Maske. */
    public function redact(string $text): string
    {
        foreach ([$this->apiKey(), $this->pluginKey()] as $key) {
            if (strlen($key) >= 8) {
                $text = str_replace($key, self::mask($key), $text);
            }
        }

        return $text;
    }

    private static function env(string $name): ?string
    {
        $value = getenv($name);
        if ($value === false || $value === '') {
            $value = $_SERVER[$name] ?? $_ENV[$name] ?? '';
        }
        $value = trim((string) $value);

        return $value !== '' ? $value : null;
    }
}
