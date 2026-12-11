# Rechtstexte für Grav

Bindet Impressum und Datenschutzerklärung aus der **eRecht24-Rechtstexte-API (v2)** in eine Grav-Seite ein
und hält sie aktuell: per Push von eRecht24, per täglichem Job im Grav-Scheduler und bei Bedarf nach dem
Rendern, wenn die lokale Kopie zu alt ist.

> **Kompatibel mit eRecht24, nicht von eRecht24.** Dieses Plugin stammt von der DIGIWERFT GmbH. eRecht24
> (eRecht24 GmbH & Co. KG) ist weder Autor noch Herausgeber und leistet dafür keinen Support. „eRecht24“ wird
> hier nur als Hinweis auf die unterstützte Schnittstelle genannt.

Stand: Version 0.1.0 — Abruf, Kommandozeile, Ausgabe, Push-Empfang und Zeitplan stehen.

## Voraussetzungen

- Grav 2.1 oder 2.2, PHP 8.3
- Ein eRecht24-Premium-Konto mit einem Projekt für die Website
- Zwei Schlüssel:
  - **API-Schlüssel (Projekt):** im eRecht24-Projekt unter *Projekteinstellungen → API-Schlüssel*.
    Gilt für genau ein Projekt, also eine Website.
  - **Plugin-Schlüssel (Entwickler):** vergibt eRecht24 an den Entwickler des Plugins, nicht an den
    Websitebetreiber. Er ist im Plugin eingebaut (`Settings::BUILTIN_PLUGIN_KEY`), der Websitebetreiber
    muss nichts eintragen. **Vorerst ist das der öffentliche Demo-Schlüssel aus der API-Dokumentation**,
    bis eRecht24 der DIGIWERFT einen eigenen Entwickler-Schlüssel vergibt. `ERECHT24_PLUGIN_KEY` oder
    `plugin_key` in der Config überschreiben ihn.

## Einbindung in ein Grav-Projekt

1. Ordner `rechtstexte/` nach `user/plugins/` kopieren.
2. Schlüssel setzen — bevorzugt als Umgebungsvariablen des PHP-Prozesses:

   ```
   ERECHT24_API_KEY=…
   ```

   Alternativ in `user/config/plugins/rechtstexte.yaml` (Admin: *Plugins → Rechtstexte*). Diese Datei
   **nicht** ins Repo: Schlüssel gehören der Umgebung. Die Umgebungsvariablen haben Vorrang.
3. Seiten für Impressum und Datenschutz anlegen und den Text dort ausgeben (Template, Twig-Funktion oder
   Shortcode, siehe *Ausgabe*). Navigation, Footer-Links und Optik sind Sache des Themes.
4. Jede Umgebung meldet sich selbst bei eRecht24 an. **Höchstens 3 Clients je eRecht24-Projekt:**
   Live braucht einen, Testumgebungen nur bei Bedarf und danach wieder abmelden.

## Konfiguration

| Schlüssel | Standard | Bedeutung |
|---|---|---|
| `enabled` | `true` | Plugin an/aus |
| `api_key` | `''` | Projekt-Schlüssel, `ERECHT24_API_KEY` hat Vorrang |
| `plugin_key` | `''` | Entwickler-Schlüssel, nur zum Überschreiben des eingebauten; `ERECHT24_PLUGIN_KEY` hat Vorrang |
| `base_url` | `https://api.e-recht24.de/v2` | API-Basis, nur für Tests ändern |
| `push_route` | `/rechtstexte/push` | sprachunabhängige Route für Push-Meldungen |
| `max_age` | `86400` | Höchstalter der Kopie in Sekunden |
| `scheduler` | `0 4 * * *` | Zeitplan des Scheduler-Jobs |
| `fallback_lang` | `de` | Sprache, wenn der Text in der aktiven Sprache fehlt |

## Ausgabe

**Seiten-Template** `rechtstext` (Datei `rechtstext.<lang>.md` oder `template: rechtstext`):

```yaml
---
title: Impressum
rechtstexte:
  type: imprint        # imprint | privacyPolicy | privacyPolicySocialMedia
  level: 2             # optional: Ebene der obersten Überschrift im Text
  drop_title: true     # Standard: Dokumenttitel des Textes weglassen, die H1 ist der Seitentitel
---
Von Hand gepflegter Rückfall-Text, erscheint nur ohne Kopie.
```

Die einzige `<h1>` ist der Seitentitel. Das Template erweitert `partials/base.html.twig` (Block `content`); ein Theme
überschreibt es mit einer eigenen `templates/rechtstext.html.twig`.

**Shortcode** (braucht `shortcode-core`):

```
[rechtstext type="imprint"]
[rechtstext type="privacyPolicy" lang="de" level="3"]Rückfall-Text[/rechtstext]
[rechtstext type="imprint" drop_title="true"]
```

**Twig:**

```twig
{{ rechtstext('imprint') }}                         {# HTML oder null, aktive Sprache #}
{{ rechtstext('privacyPolicy', 'en', 3) }}          {# Sprache, oberste Überschrift h3 #}
{{ rechtstext_render('imprint', page.content) }}    {# Text, sonst Rückfall, sonst Hinweis #}
{# volle Signatur: rechtstext_render(typ, rückfall, sprache, ebene, ort_fürs_log, ohne_titel) #}

{# Inhaltsverzeichnis: IDs an die Überschriften einer Ebene, dazu die Liste — das Layout macht das Theme #}
{% set toc = rechtstext_toc(rechtstext_render('privacyPolicy', page.content), 2) %}
<ol>{% for item in toc.items %}<li><a href="#{{ item.id }}">{{ item.label }}</a></li>{% endfor %}</ol>
{{ toc.html|raw }}
{# rechtstext_toc(html, ebene = 2, präfix = '') -> {html, items: [{id, label}]}; IDs aus dem Text ohne
   Nummerierung („3. Allgemeine Hinweise“ -> allgemeine-hinweise), vorhandene IDs bleiben, doppelte bekommen -2 … #}
```

Ausgabe-Regeln:
- Sprache ist die aktive Sprache. Fehlt der Text dort, kommt `fallback_lang`, der Container trägt dann
  `lang="<sprache>"`.
- Überschriften werden relativ verschoben, bis die oberste Ebene `level` ist (Standard `h2`). eRecht24 beginnt
  nicht immer bei `<h1>`.
- `drop_title` entfernt den Dokumenttitel des Textes („Impressum“, „Datenschutzerklärung“): die erste Überschrift,
  wenn sie am Anfang steht und als einzige die oberste Ebene hat. Das Seiten-Template tut das standardmäßig.
- **Art. 21 DSGVO:** eRecht24 verlangt in `warnings`, den Abschnitt zum Widerspruchsrecht besonders hervorzuheben
  (z. B. fett), liefert ihn aber nur in Versalien. Die Absätze unter einer Überschrift mit „Art. 21“ bekommen deshalb
  `class="rechtstext-hervorgehoben"` und ein `<strong>` — fett in jedem Theme, per Klasse umstylbar.
- Ohne Kopie erscheint der Rückfall-Inhalt, ohne beides ein neutraler Hinweis. Beide Fälle schreiben eine
  Warnung ins Grav-Log.
- Der Container hat die Klassen `rechtstext rechtstext--<typ>`, im Rückfall zusätzlich
  `rechtstext--seiteninhalt` oder `rechtstext--hinweis`.

## Eigene Abschnitte

Was der eRecht24-Generator nicht kennt, kommt als Ergänzung ins Frontmatter der Seite, je Sprachdatei. Die
Kopie von eRecht24 bleibt unverändert, eingefügt wird erst bei der Ausgabe. Pushes und Aktualisierungen wirken
deshalb weiter.

```yaml
rechtstexte:
  type: privacyPolicy
  additions:
    - section: 'Allgemeine Hinweise und Pflichtinformationen / Empfänger von personenbezogenen Daten'
      position: after          # after (Standard): hinter dem Abschnitt samt Unterabschnitten · before: davor
      title: Gutschein-Shop    # optional; bekommt die Ebene des Abschnitts
      content: |               # Markdown; Überschriften darin rücken unter den Titel
        Text …
```

`section` ist der Pfad der Überschriften unter dem Dokumenttitel, getrennt mit `/`. Nummern („2.“) und
Groß-/Kleinschreibung zählen nicht. Die Slug-Form geht ebenso:
`allgemeine-hinweise-und-pflichtinformationen/empfänger-von-personenbezogenen-daten`.

| Änderung durch eRecht24 | Verhalten |
|---|---|
| Kapitel umnummeriert („3.“ → „4.“) | gefunden, Nummern zählen nicht |
| Kapitel umbenannt, Abschnitt gleich | über den Namen gefunden, sofern eindeutig; `status` zeigt „per Name gefunden“ |
| Abschnitt umbenannt oder entfernt | Ergänzung **nicht** verworfen, sondern am Ende; Warnung im Grav-Log, `status` zeigt „nicht gefunden“ und endet mit Exit 1 |

Eigene Ergänzungen sind nicht Teil des eRecht24-Texts. Für Inhalt und Aktualität ist der Betreiber verantwortlich.

## Kommandozeile

```
bin/plugin rechtstexte status                 # Stand je Text, letzter Fehler, Hinweise von eRecht24, maskierte Schlüssel, eigene Abschnitte
bin/plugin rechtstexte refresh [typ]          # alle Texte oder einen holen; Exit 1 bei Fehler
bin/plugin rechtstexte register --url=https://www.example.org   # für Push anmelden (erneut: neues Secret)
bin/plugin rechtstexte test-push [typ]        # eRecht24 schickt einen Test-Push (Standard: ping)
bin/plugin rechtstexte unregister             # Client bei eRecht24 löschen, client.json entfernen
```

Typen: `imprint`, `privacyPolicy`, `privacyPolicySocialMedia` (für `test-push` zusätzlich `ping`, `message`).
Mit `--env=<name>` gilt die Config aus `user/env/<name>/`.

## Aktualisierung ohne Push

Zwei Wege ergänzen den Push, beide teilen sich die Sperrdatei `user/data/rechtstexte/.lock` (älter als 120 s gilt
als verwaist):

- **Scheduler-Job `rechtstexte-refresh`** (Ausdruck aus `scheduler`, Standard `0 4 * * *`) holt alle drei Texte.
  Er läuft nur, wenn ein Cron `bin/grav scheduler` aufruft. Manuell: `bin/grav scheduler -r rechtstexte-refresh`.
  Scheitert ein Text, gilt der Job als fehlgeschlagen (`bin/grav scheduler -d`).
- **Nachladen bei Bedarf:** Wird ein Text gerendert, dessen Kopie älter als `max_age` ist (oder der fehlt), holt
  das Plugin ihn in `onShutdown`, nachdem die Antwort ausgeliefert ist. Der Besucher sieht noch die alte Kopie, der
  nächste die neue. Nach einem Fehler gibt es höchstens einen Versuch je `max_age/4` (bei 24 h alle 6 h).
  Das genügt auch ohne Cron. Ein Shortcode im Seiteninhalt landet im Grav-Seitencache und meldet sich dann nicht
  bei jedem Aufruf; Template und Twig-Funktion schon.

Ohne API- und Plugin-Key ruft keiner der beiden Wege etwas ab.

## Push von eRecht24

`register` meldet die Umgebung mit `push_uri` = Basis-URL + `push_route` und `push_method: POST` an. Gibt es schon
eine `client_id`, erneuert `PUT` das Secret, es entsteht kein zweiter Client. **Höchstens 3 Clients je
eRecht24-Projekt**: Testclients mit `unregister` wieder abmelden.

Die Push-Route wird vor dem Seiten-Routing beantwortet und ist sprachunabhängig: kein Sprachpräfix nötig, keine
Weiterleitung auf `/de/…`. Angenommen werden `POST` (JSON oder Formular) und `GET` (Query) mit `erecht24_secret` und
`erecht24_type`.

| Fall | Antwort |
|---|---|
| zu viele Fehlversuche (10 je IP oder 200 insgesamt in 5 Minuten) | 429, für alle Aufrufe, bis das Fenster abläuft |
| Secret falsch, fehlt oder Umgebung nicht angemeldet | 401 (zählt als Fehlversuch) |
| unbekannter Typ | 400 |
| `ping` | 200 `{"message":"pong"}` |
| `message` | 200, die Nachricht (`GET /message`) steht im Grav-Log |
| `imprint`, `privacyPolicy`, `privacyPolicySocialMedia` | Text sofort abrufen: 200, bei Fehler 400 (Kopie bleibt) |
| andere Methode | 405 |

Das Secret wird mit `hash_equals` verglichen. Die Drosselung speichert nur einen HMAC der IP für 5 Minuten
(`throttle.json`). Hinter einem Proxy sieht Grav nur dessen IP, solange `system.http_x_forwarded.ip` aus ist; dann
wirkt die Grenze je IP praktisch wie die Gesamtgrenze.

**Basic Auth vor der Website:** eRecht24 kennt kein Passwort. Die Push-Route braucht eine Ausnahme:

```nginx
location = /rechtstexte/push {
    auth_basic off;
    fastcgi_pass 127.0.0.1:9000;
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME $document_root/index.php;
    fastcgi_param SCRIPT_NAME     /index.php;
}
```

```apache
# THE_REQUEST statt REQUEST_URI, weil Grav intern auf index.php umschreibt
<If "%{THE_REQUEST} =~ m#^[A-Z]+\s+/rechtstexte/push(\?|\s)#">
    Require all granted
</If>
<Else>
    Require valid-user
</Else>
```

## Daten

Kopien je Umgebung unter `user/data/rechtstexte/`:

- `<typ>.json` mit `html_de`, `html_en`, `created`, `modified`, `warnings`, `fetched_at`, `last_error`
- `client.json` mit `client_id`, `secret`, `push_uri`, `registered_at`
- `throttle.json`: Fehlversuche am Push der letzten 5 Minuten (HMAC der IP, keine Klartext-IP)

`user/data/` nie zwischen Umgebungen kopieren: Das Push-Secret gilt nur für die Umgebung, die sich angemeldet hat.
Das Plugin speichert keine personenbezogenen Daten und trackt nicht.

## Ausfallsicherheit

Fehler beim Abruf (401, 404, 5xx, Timeout nach 10 s, Netz, leeres HTML) überschreiben nie die letzte gute Kopie;
sie stehen in `last_error` und im Grav-Log. Als leer gilt eine Antwort ohne Text in beiden Sprachen oder eine
Sprache, die vorher Text hatte. Ohne Kopie zeigt die Seite ihren eigenen Inhalt, ohne beides einen neutralen Hinweis.

Vor dem Speichern wird das HTML gesäubert: `script`, `style`, `iframe` und ähnliche Elemente, `on*`-Attribute und
`javascript:`-URLs fliegen raus. Text und Auszeichnung von eRecht24 bleiben sonst unverändert.

Die Überschriften beginnen nicht immer bei `<h1>`: Die Datenschutzerklärung für Social Media startet bei `<h3>`.
`privacyPolicy` liefert zusätzlich das undokumentierte Feld `dsgalt`, das Plugin ignoriert es.

## Testen ohne eRecht24

`tests/erecht24_mock.py` (Python 3, ohne Abhängigkeiten) bildet die Endpunkte der API-Spezifikation nach,
Aufruf und Steuerung stehen im Kopf der Datei. `base_url` dann per Umgebungs-Config auf den Mock setzen, z. B.
`user/env/<host>/config/plugins/rechtstexte.yaml`. Der Ordner `tests/` wird für den Betrieb nicht gebraucht.

Der öffentliche **Demo-API-Schlüssel** aus der Spezifikation liefert ein Musterprojekt mit fremden Angaben — nie
auf einer öffentlich erreichbaren Umgebung stehen lassen. Der eingebaute Demo-*Plugin*-Schlüssel ist davon nicht
betroffen: Zusammen mit dem echten API-Schlüssel eines Projekts liefert er dessen Texte.

## Lizenz und API-Bedingungen

MIT, © 2026 DIGIWERFT GmbH, siehe `LICENSE`. Die Lizenz gilt für den Code dieses Plugins, nicht für die
eRecht24-API und nicht für die abgerufenen Rechtstexte.

Für die Nutzung der API gelten die Nutzungsbedingungen von eRecht24 für Plug-in-Entwickler (liegen dem offiziellen
SDK `erecht24/rechtstexte-sdk` als `LICENSE` bei): Plugin-Schlüssel sicher speichern und mitsenden, keine
personenbezogenen Daten speichern, kein Tracking. Wer das Plugin unter eigenem Namen weiterverteilt, braucht einen
eigenen Plugin-Schlüssel von eRecht24 und trägt ihn in `Settings::BUILTIN_PLUGIN_KEY` ein.
