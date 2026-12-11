<?php
namespace Grav\Plugin;

use Grav\Common\Plugin;
use Grav\Common\Uri;
use Grav\Framework\Psr7\Response;
use Grav\Plugin\Rechtstexte\Client;
use Grav\Plugin\Rechtstexte\PushHandler;
use Grav\Plugin\Rechtstexte\Renderer;
use Grav\Plugin\Rechtstexte\Settings;
use Grav\Plugin\Rechtstexte\Updater;
use RocketTheme\Toolbox\Event\Event;
use Twig\TwigFunction;

/**
 * Rechtstexte: Impressum und Datenschutzerklaerung aus der eRecht24-Rechtstexte-API v2.
 *
 * Kompatibel mit eRecht24, nicht von eRecht24. Das Plugin kennt kein bestimmtes Projekt: Seiten, Navigation und Optik
 * gehoeren ins Theme und in die Seiten. Hier liegt nur der Abruf, die lokale Kopie und die Ausgabe.
 *
 * Aufbau:
 *   classes/Settings.php   Schluessel (Umgebung vor Config), Maskierung
 *   classes/Client.php     eigener API-Client (konfigurierbare base_url, 10 s Timeout), kein SDK
 *   classes/Store.php      Kopien unter user/data/rechtstexte/<typ>.json, atomar geschrieben
 *   classes/Sanitizer.php  entfernt script/style/iframe, on*-Attribute und javascript:-URLs vor dem Speichern
 *   classes/Refresher.php  Abruf + Ablage, Fehler ueberschreiben nie die letzte gute Kopie
 *   cli/                   bin/plugin rechtstexte status|refresh|register|unregister|test-push
 *   classes/PushHandler.php  Push von eRecht24: Secret (hash_equals), Typen, sofortiger Abruf
 *   classes/Throttle.php   Drosselung fehlgeschlagener Pushes (10 je IP, 200 gesamt in 5 Minuten -> 429)
 *   classes/Updater.php    Scheduler-Job und Nachladen nach der Antwort (Faelligkeit, Sperrdatei .lock)
 *   classes/Additions.php  eigene Abschnitte aus dem Frontmatter (LegalTextDocument/Heading: Port aus Contao)
 *   classes/Renderer.php   Ausgabe: Sprache + Rueckfall, Ueberschriften relativ verschoben, Hinweis + Log
 *   Ausgabe                Twig-Funktionen rechtstext()/rechtstext_render(), Shortcode [rechtstext],
 *                          Seiten-Template templates/rechtstext.html.twig (Themes duerfen es ueberschreiben)
 *   Aktualisierung         Push-Route, Scheduler-Job, Nachladen nach dem Rendern bei veralteter Kopie
 *
 * Schluessel: ERECHT24_API_KEY und ERECHT24_PLUGIN_KEY (Umgebung) haben Vorrang vor der Plugin-Config.
 * Schluessel erscheinen nie vollstaendig in Ausgaben oder Logs.
 */
class RechtstextePlugin extends Plugin
{
    /** Die drei Texttypen der API, zugleich Endpunkt- und Dateiname. */
    public const TYPES = ['imprint', 'privacyPolicy', 'privacyPolicySocialMedia'];

    public static function getSubscribedEvents(): array
    {
        return [
            'onPluginsInitialized' => [
                ['autoload', 100000],
                ['onPluginsInitialized', 0],
            ],
            'onSchedulerInitialized' => ['onSchedulerInitialized', 0],
        ];
    }

    public function autoload(): void
    {
        require_once __DIR__ . '/classes/autoload.php';
    }

    public function onPluginsInitialized(): void
    {
        if (\PHP_SAPI !== 'cli' && $this->isPushRequest()) {
            $this->handlePush();
        }
        if ($this->isAdmin()) {
            return;
        }
        $this->enable([
            'onTwigTemplatePaths' => ['onTwigTemplatePaths', 0],
            'onTwigInitialized' => ['onTwigInitialized', 0],
            'onShortcodeHandlers' => ['onShortcodeHandlers', 0],
            'onShutdown' => ['onShutdown', 0],
        ]);
    }

    /**
     * Job `rechtstexte-refresh` im Grav-Scheduler (Ausdruck aus `scheduler`, Standard taeglich 4 Uhr): holt alle drei
     * Texte. Laeuft nur, wenn ein Cron `bin/grav scheduler` aufruft. Teilt die Sperre mit dem Nachladen.
     * Ein fehlgeschlagener Text markiert den Job als fehlgeschlagen (Ausgabe im Scheduler-Status).
     */
    public function onSchedulerInitialized(Event $event): void
    {
        require_once __DIR__ . '/classes/autoload.php';
        $job = $event['scheduler']->addFunction(static function (): string {
            $updater = Updater::fromGrav();
            if (!$updater->configured()) {
                return 'rechtstexte: API- oder Plugin-Key fehlt, nichts abgerufen';
            }
            $results = $updater->run(Client::TEXT_TYPES, false, 'Scheduler');
            if ($results === null) {
                return 'rechtstexte: Abruf läuft schon (Sperre), übersprungen';
            }
            $lines = array_map(static fn ($r) => $r['type'] . ': '
                . ($r['ok'] ? ($r['changed'] ? 'geändert' : 'unverändert') : 'Fehler — ' . $r['error']), $results);
            if (array_filter($results, static fn ($r) => !$r['ok'])) {
                throw new \RuntimeException('rechtstexte: ' . implode('; ', $lines));
            }

            return 'rechtstexte: ' . implode('; ', $lines);
        }, [], 'rechtstexte-refresh');
        $job->at(Settings::fromGrav()->scheduler());
        $job->backlink('/plugins/rechtstexte');
    }

    /**
     * Nachladen bei Bedarf: nach der ausgelieferten Antwort, nur fuer Texte, die in dieser Anfrage gerendert wurden
     * und faellig sind (Updater::due). Das Rendern selbst wartet nie auf eRecht24.
     */
    public function onShutdown(): void
    {
        $types = Updater::noted();
        if ($types === []) {
            return;
        }
        Updater::reset();
        try {
            Updater::fromGrav()->run($types, true, 'Nachladen nach Seitenaufruf');
        } catch (\Throwable $e) {
            $this->grav['log']->error('rechtstexte: Nachladen fehlgeschlagen: ' . Settings::fromGrav()->redact($e->getMessage()));
        }
    }

    /**
     * Push-Route, sprachunabhaengig: Der Pfad wird verglichen, bevor Grav eine Seite sucht. Die Weiterleitung auf das
     * Sprachpraefix (`include_default_lang`, `redirect_default_route`) haengt am Seiten-Dienst und kommt damit nie zum
     * Zug. Ein Praefix (/de/rechtstexte/push) hat Grav hier schon abgeschnitten, auch das trifft.
     */
    private function isPushRequest(): bool
    {
        $path = '/' . trim((string) $this->grav['uri']->path(), '/');

        return $path === Settings::fromGrav()->pushRoute();
    }

    /** Beantwortet den Push und beendet die Anfrage (Grav::close fuehrt onShutdown trotzdem aus). */
    private function handlePush(): void
    {
        /** @var \Psr\Http\Message\ServerRequestInterface $request */
        $request = $this->grav['request'];
        $method = $request->getMethod();
        $parsed = $request->getParsedBody();
        $params = PushHandler::params($method, (string) $request->getBody(), is_array($parsed) ? $parsed : null,
            $request->getQueryParams());

        try {
            [$status, $body] = PushHandler::fromGrav()->handle($method, $params, (string) Uri::ip());
        } catch (\Throwable $e) {
            $this->grav['log']->error('rechtstexte: Push fehlgeschlagen: ' . Settings::fromGrav()->redact($e->getMessage()));
            [$status, $body] = [500, ['message' => 'Internal error']];
        }

        $headers = ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store, max-age=0'];
        if ($status === 405) {
            $headers['Allow'] = 'GET, POST';
        }
        $this->grav->close(new Response($status, $headers, json_encode($body, JSON_UNESCAPED_SLASHES)));
    }

    /** Plugin-Templates hinten anhaengen: Ein Theme mit gleichnamigem Template gewinnt. */
    public function onTwigTemplatePaths(): void
    {
        $this->grav['twig']->twig_paths[] = __DIR__ . '/templates';
    }

    /**
     * rechtstext(typ, sprache = aktiv, ebene = 2)  -> HTML im Container oder null (keine Kopie)
     * rechtstext_render(typ, rueckfall_html, sprache, ebene, ort, ohne_titel, ergaenzungen)
     *                                                   -> Text, sonst Rueckfall, sonst Hinweis (mit Log)
     * rechtstext_toc(html, ebene = 2, praefix = '')     -> {html: mit IDs an den Ueberschriften, items: [{id, label}]}
     */
    public function onTwigInitialized(): void
    {
        $twig = $this->grav['twig']->twig();
        $twig->addFunction(new TwigFunction('rechtstext',
            static fn (string $type, ?string $lang = null, int $level = 2) => Renderer::fromGrav()->html($type, $lang, $level),
            ['is_safe' => ['html']]));
        $twig->addFunction(new TwigFunction('rechtstext_render',
            static fn (string $type, ?string $fallback = null, ?string $lang = null, int $level = 2, string $where = '',
                bool $dropTitle = false, mixed $additions = []) => Renderer::fromGrav()->render($type, $fallback, $lang, $level,
                $where, $dropTitle, $additions),
            ['is_safe' => ['html']]));
        $twig->addFunction(new TwigFunction('rechtstext_toc',
            static fn (?string $html, int $level = 2, string $prefix = '') => Renderer::toc((string) $html, $level, $prefix)));
    }

    public function onShortcodeHandlers(): void
    {
        $this->grav['shortcode']->registerAllShortcodes(__DIR__ . '/shortcodes');
    }
}
