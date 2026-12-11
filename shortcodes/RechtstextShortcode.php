<?php
namespace Grav\Plugin\Shortcodes;

use Grav\Plugin\Rechtstexte\Renderer;
use Thunder\Shortcode\Shortcode\ShortcodeInterface;

/**
 * [rechtstext type="imprint"]
 * [rechtstext type="privacyPolicy" lang="de" level="3"]Von Hand gepflegter Rueckfall-Text[/rechtstext]
 *
 * type   imprint | privacyPolicy | privacyPolicySocialMedia (auch als [rechtstext=imprint])
 * lang   Sprache, Standard: aktive Sprache
 * level  Ebene der obersten Ueberschrift im Text, Standard 2
 * drop_title="true"  Dokumenttitel des Textes weglassen (wenn die Seite ihn schon als H1 hat)
 * Inhalt zwischen den Tags erscheint, solange es keine Kopie gibt; ohne beides ein neutraler Hinweis.
 */
class RechtstextShortcode extends Shortcode
{
    public function init()
    {
        $this->shortcode->getHandlers()->add('rechtstext', function (ShortcodeInterface $sc) {
            $type = (string) ($sc->getParameter('type') ?: $this->getBbCode($sc, ''));
            $lang = $sc->getParameter('lang') ?: null;
            $level = (int) ($sc->getParameter('level') ?: 2);
            $dropTitle = filter_var($sc->getParameter('drop_title', 'false'), FILTER_VALIDATE_BOOLEAN);
            $page = $this->grav['page'] ?? null;

            return Renderer::fromGrav()->render($type, $sc->getContent(), $lang, $level,
                'Shortcode' . ($page ? ' auf ' . $page->route() : ''), $dropTitle);
        });
    }
}
