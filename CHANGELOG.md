# v0.1.0
## 11-12-2026

1. [](#new)
    * Erste Version: Impressum, Datenschutzerklärung und Datenschutzerklärung für Social Media aus der
      eRecht24-Rechtstexte-API v2
    * Ausgabe per Seiten-Template `rechtstext`, Twig-Funktion und Shortcode, DE/EN mit Rückfallsprache
    * Aktualisierung per Push von eRecht24, Scheduler-Job und Nachladen bei veralteter Kopie
    * Kommandozeile: `status`, `refresh`, `register`, `unregister`, `test-push`
    * Eingebauter Plugin-Schlüssel, vorerst der öffentliche Demo-Schlüssel aus der API-Dokumentation
    * Mock-Server für Tests ohne eRecht24 (`tests/erecht24_mock.py`)
