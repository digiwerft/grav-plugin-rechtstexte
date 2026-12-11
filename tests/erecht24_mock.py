#!/usr/bin/env python3
"""Mock der eRecht24-Rechtstexte-API v2 fuer das Grav-Plugin `rechtstexte`.

Bildet die sieben Pfade der eRecht24-API-Spezifikation v2 (OpenAPI) nach, die ein Client aufruft
(`/push/{type}` ist eRecht24-intern und fehlt bewusst):

    GET    /v2/clients                      Clients des Projekts
    POST   /v2/clients                      Client anlegen  -> client_id, secret (403 ab dem 4., 409 bei gleicher URL, 422)
    PUT    /v2/clients/{id}                 Client aendern  -> neues secret
    DELETE /v2/clients/{id}                 Client loeschen -> []
    POST   /v2/clients/{id}/testPush?type=  Test-Push an push_uri des Clients (497/498 bei falscher Antwort)
    GET    /v2/imprint | /v2/privacyPolicy | /v2/privacyPolicySocialMedia
    GET    /v2/message                      200 mit Nachricht oder 204

Jede API-Anfrage braucht die Header `eRecht24-api-key` und `eRecht24-plugin-key` (ersatzweise gleichnamige
Query-Parameter, Header haben Vorrang). Erwartet werden die oeffentlichen Demo-Schluessel der Spezifikation,
ueberschreibbar per --api-key/--plugin-key. Sonst 401 mit Fehler-JSON.

Steuerung ohne Neustart (ohne Schluessel, nur fuer Tests):

    GET  /_mock/state                       Modus, Revision, Clients
    GET  /_mock/log                         Anfrageprotokoll (Schluessel maskiert)
    POST /_mock/control  {"mode": "ok|500|404|401|timeout|empty_de", "types": [...], "once": true,
                          "delay": 2.5, "bump": true, "message": true|false, "reset": true}
    POST /_mock/push     {"url": "...", "type": "imprint", "secret": "...", "method": "POST|GET"}

`mode` wirkt auf die drei Text-Endpunkte (optional nur auf `types`), `once` setzt nach dem ersten Treffer
auf `ok` zurueck. `timeout` antwortet erst nach --timeout-sleep Sekunden (Standard 15, ueber dem 10-s-Timeout
des Plugins). `delay` verzoegert jede Text-Antwort. `bump` erhoeht die Revision: alle Texte aendern sich
sichtbar, `modified` springt auf jetzt.

Start, z. B. im projects-Container neben PHP:

    python3 build/erecht24_mock.py --port 8924 --state-dir /tmp/erecht24-mock

Protokoll: <state-dir>/requests.jsonl, eine Zeile je Anfrage.
"""

import argparse
import json
import re
import secrets
import ssl
import sys
import threading
import time
import urllib.error
import urllib.parse
import urllib.request
from datetime import datetime, timezone
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path

DEMO_API_KEY = 'e81cbf18a5239377aa4972773d34cc2b81ebc672879581bce29a0a4c414bf117'
DEMO_PLUGIN_KEY = '3jh4uhn8u69i97kj9timk466748996ikhkjhlk67plli08lhkijgh8z4363gr53v'

TEXT_TYPES = ('imprint', 'privacyPolicy', 'privacyPolicySocialMedia')
PUSH_TYPES = ('ping', 'message') + TEXT_TYPES
MODES = ('ok', '500', '404', '401', 'timeout', 'empty_de')
MAX_CLIENTS = 3
FAQ = 'https://www.e-recht24.de/mitglieder/tools/erecht24-rechtstexte-plugin/'

# ------------------------------------------------------------------ Fehlertexte laut Spezifikation

ERRORS = {
    '400-json': (1649940958, 'The request sent to the eRecht24 legal texts API is not valid JSON.',
                 'Bei der an die eRecht24 Rechtstexte API übermittelte Anfrage handelt es sich nicht um valides JSON.'),
    '401': (1649852368, 'Invalid API key and/or Plugin key for the eRecht24 API.',
            'API-Schlüssel und/oder Plugin-Schlüssel für die eRecht24 API fehlerhaft.'),
    '403': (1649940161, 'A maximum of 3 clients may be created per project.',
            'Es dürfen maximal 3 Clients pro Projekt angelegt werden.'),
    '404': (1649942177, 'Client could not be loaded / updated / deleted. There may not be a client with client_id %s '
                        'or you do not have permission to change it.',
            'Client konnte nicht geladen / aktualisiert / gelöscht werden. Möglicherweise gibt es keinen Client mit '
            'der client_id %s oder Sie haben nicht die Berechtigung diesen zu ändern.'),
    '404-imprint': (1649943249, 'Imprint not found. Maybe there is no imprint for the project yet.',
                    'Impressum nicht gefunden. Vielleicht gibt es noch kein Impressum für das Projekt.'),
    '404-privacyPolicy': (1649943250, 'Privacy policy not found. Maybe there is no privacy policy for the project yet.',
                          'Datenschutzerklärung nicht gefunden. Vielleicht gibt es noch keine Datenschutzerklärung '
                          'für das Projekt.'),
    '404-privacyPolicySocialMedia': (
        1649943251, 'Privacy policy for social media profiles not found. Maybe there is no privacy policy for social '
                    'media profiles for the project yet.',
        'Datenschutzerklärung für Social-Media-Profile nicht gefunden. Vielleicht gibt es noch keine '
        'Datenschutzerklärung für Social-Media-Profile für das Projekt.'),
    '404-route': (1, 'Route not found.', 'Route nicht gefunden.'),
    '409': (1649939675, 'A client with the URL %s already exists.', 'Es existiert bereits ein Client mit der URL %s.'),
    '422': (1649941408, 'Invalid params specified. Please check the attached data for details.',
            'Ungültige Parameter angegeben. Bitte überprüfen Sie die angehängten Daten für Details.'),
    '497': (1649946524, 'Test push was not successful, client did non respond with code 200.',
            'Test Push war nicht erfolgreich, der Client hat nicht mit dem Status 200 geantwortet.'),
    '498': (1649945834, 'Ping was not successful. Client has to respond with pong: { "message" : "pong" }',
            'Ping war nicht erfolgreich. Client muss mit pong antworten: {"message": "pong"}'),
    '500': (1, 'Internal server error (mock).', 'Interner Serverfehler (Mock).'),
}


def error_body(key, arg=None, debug=None):
    code, en, de = ERRORS[key]
    if arg is not None:
        en, de = en % arg, de % arg
    body = {'message': en, 'message_de': de, 'faq_link': f'{FAQ}#{code}', 'error_code': code}
    if debug is not None:
        body['debug'] = debug
    return body


# ------------------------------------------------------------------ Fixtures
#
# Aufbau wie die echten eRecht24-Texte: <h1> mit &shy;, nummerierte <h2>, <h3>/<h4>, Entities, <br />.
# Je Text ein <script> und ein onclick als Saeuberungstest, in der Datenschutzerklaerung zusaetzlich
# ein javascript:-Link und ein <iframe>.

FIXTURES = {
    'imprint': {
        'de': (
            '<h1>Impressum</h1>\n'
            '<p>Muster GmbH<br />\nMusterstra&szlig;e 1<br />\n01067 Dresden</p>\n'
            '<h2>Kontakt</h2>\n'
            '<p>Telefon: +49 (0) 351 000000<br />\nE-Mail: <a href="mailto:info@example.org">info@example.org</a></p>\n'
            '<h2>Redaktionell verantwortlich</h2>\n'
            '<p>Max Mustermann</p>\n'
            '<h3>Verbraucher&shy;streit&shy;beilegung</h3>\n'
            '<p onclick="alert(1)">Wir sind nicht bereit oder verpflichtet, an Streitbeilegungsverfahren vor einer '
            'Verbraucherschlichtungsstelle teilzunehmen.</p>\n'
            '<script>document.title = "XSS";</script>\n'
            '<p>Quelle: <a href="https://www.e-recht24.de">eRecht24</a></p>'
        ),
        'en': (
            '<h1>Legal notice</h1>\n'
            '<p>Muster GmbH<br />\nMusterstra&szlig;e 1<br />\n01067 Dresden, Germany</p>\n'
            '<h2>Contact</h2>\n'
            '<p>Phone: +49 (0) 351 000000<br />\nE-mail: <a href="mailto:info@example.org">info@example.org</a></p>\n'
            '<h2>Person responsible for editorial</h2>\n'
            '<p>Max Mustermann</p>\n'
            '<h3>Dispute resolution proceedings in front of a consumer arbitration board</h3>\n'
            '<p onclick="alert(1)">We are not willing or obliged to participate in dispute resolution proceedings '
            'in front of a consumer arbitration board.</p>\n'
            '<script>document.title = "XSS";</script>\n'
            '<p>Source: <a href="https://www.e-recht24.de">eRecht24</a></p>'
        ),
    },
    'privacyPolicy': {
        'de': (
            '<h1>Datenschutz&shy;erkl&auml;rung</h1>\n'
            '<h2>1. Datenschutz auf einen Blick</h2>\n'
            '<h3>Allgemeine Hinweise</h3> <p>Die folgenden Hinweise geben einen einfachen &Uuml;berblick.</p>\n'
            '<h2>2. Hosting</h2>\n'
            '<h3>Mittwald</h3> <p>Anbieter ist die Mittwald CM Service GmbH &amp; Co. KG.</p> '
            '<h4>Auftragsverarbeitung</h4> <p>Wir haben einen Vertrag &uuml;ber Auftragsverarbeitung geschlossen.</p>\n'
            '<h2>3. Allgemeine Hinweise und Pflicht&shy;informationen</h2>\n'
            '<h3>Datenschutz</h3> <p onclick="alert(1)">Die Betreiber dieser Seiten nehmen den Schutz Ihrer '
            'pers&ouml;nlichen Daten sehr ernst.</p>\n'
            '<h3>Widerruf Ihrer Einwilligung zur Daten&shy;verarbeitung</h3> <p>Viele Datenverarbeitungsvorg&auml;nge '
            'sind nur mit Ihrer Einwilligung m&ouml;glich. <a href="javascript:alert(1)">Widerrufen</a></p>\n'
            '<h2>4. Datenerfassung auf dieser Website</h2>\n'
            '<h3>Cookies</h3> <p>Unsere Internetseiten verwenden so genannte &bdquo;Cookies&ldquo;.</p>\n'
            '<ul>\n<li>technisch notwendige Cookies</li>\n<li>Analyse-Cookies</li>\n</ul>\n'
            '<script>fetch("/steal")</script>\n'
            '<iframe src="https://example.org/embed"></iframe>\n'
            '<p>Quelle: <a href="https://www.e-recht24.de">https://www.e-recht24.de</a></p>'
        ),
        'en': (
            '<h1>Privacy policy</h1>\n'
            '<h2>1. An overview of data protection</h2>\n'
            '<h3>General information</h3> <p>The following information will provide you with an easy overview.</p>\n'
            '<h2>2. Hosting</h2>\n'
            '<h3>Mittwald</h3> <p>The provider is Mittwald CM Service GmbH &amp; Co. KG.</p> '
            '<h4>Data processing</h4> <p>We have concluded a data processing agreement.</p>\n'
            '<h2>3. General information and mandatory information</h2>\n'
            '<h3>Data protection</h3> <p onclick="alert(1)">The operators of this website and its pages take the '
            'protection of your personal data very seriously.</p>\n'
            '<h3>Revocation of your consent to the processing of data</h3> <p>A wide range of data processing '
            'transactions are possible only subject to your express consent. '
            '<a href="javascript:alert(1)">Revoke</a></p>\n'
            '<h2>4. Recording of data on this website</h2>\n'
            '<h3>Cookies</h3> <p>Our websites and pages use what the industry refers to as &ldquo;cookies.&rdquo;</p>\n'
            '<ul>\n<li>technically necessary cookies</li>\n<li>analysis cookies</li>\n</ul>\n'
            '<script>fetch("/steal")</script>\n'
            '<iframe src="https://example.org/embed"></iframe>\n'
            '<p>Source: <a href="https://www.e-recht24.de">https://www.e-recht24.de</a></p>'
        ),
    },
    'privacyPolicySocialMedia': {
        'de': (
            '<h1>Datenschutz&shy;erkl&auml;rung f&uuml;r Social Media</h1>\n'
            '<h2>1. Datenschutz auf einen Blick</h2>\n'
            '<h3>Instagram</h3> <p onclick="alert(1)">Wir unterhalten ein &ouml;ffentlich zug&auml;ngliches Profil.</p>\n'
            '<script>alert(1)</script>\n'
            '<p>Quelle: <a href="https://www.e-recht24.de">eRecht24</a></p>'
        ),
        'en': (
            '<h1>Privacy policy for social media</h1>\n'
            '<h2>1. An overview of data protection</h2>\n'
            '<h3>Instagram</h3> <p onclick="alert(1)">We maintain a publicly accessible profile.</p>\n'
            '<script>alert(1)</script>\n'
            '<p>Source: <a href="https://www.e-recht24.de">eRecht24</a></p>'
        ),
    },
}

CREATED = '2026-11-20 09:15:00'
BASE_MODIFIED = '2026-11-28 14:02:00'


def now_local():
    return datetime.now().strftime('%Y-%m-%d %H:%M:%S')


def now_iso():
    return datetime.now(timezone.utc).strftime('%Y-%m-%dT%H:%M:%S.000000Z')


def mask(value):
    """Schluessel und Secrets nie voll ins Protokoll: nur Laenge und die letzten 4 Zeichen."""
    if not value:
        return value
    value = str(value)
    return f'…{value[-4:]} ({len(value)})' if len(value) > 4 else '…'


# ------------------------------------------------------------------ Zustand

class State:
    def __init__(self, args):
        self.args = args
        self.lock = threading.Lock()
        self.reset()

    def reset(self):
        self.mode = 'ok'
        self.mode_types = list(TEXT_TYPES)
        self.once = False
        self.delay = 0.0
        self.revision = 0
        self.modified = BASE_MODIFIED
        self.message = True
        self.clients = {}
        self.next_id = 4592
        self.log = []

    def snapshot(self):
        return {
            'mode': self.mode, 'types': self.mode_types, 'once': self.once, 'delay': self.delay,
            'revision': self.revision, 'modified': self.modified, 'message': self.message,
            'clients': [dict(c, secret=mask(c['secret'])) for c in self.clients.values()],
            'requests': len(self.log),
        }


# ------------------------------------------------------------------ Push an einen Client

def send_push(url, secret, push_type, method='POST', timeout=10.0, insecure=False):
    """Schickt einen Push wie eRecht24: erecht24_secret + erecht24_type, POST als JSON, GET als Query."""
    payload = {'erecht24_secret': secret, 'erecht24_type': push_type}
    if method.upper() == 'GET':
        sep = '&' if '?' in url else '?'
        req = urllib.request.Request(url + sep + urllib.parse.urlencode(payload), method='GET')
    else:
        req = urllib.request.Request(url, data=json.dumps(payload).encode(), method='POST',
                                     headers={'Content-Type': 'application/json'})
    req.add_header('User-Agent', 'eRecht24-mock/1.0')
    ctx = ssl._create_unverified_context() if insecure else None
    try:
        with urllib.request.urlopen(req, timeout=timeout, context=ctx) as resp:
            return resp.status, resp.read().decode('utf-8', 'replace')
    except urllib.error.HTTPError as e:
        return e.code, e.read().decode('utf-8', 'replace')
    except Exception as e:  # Netz, Timeout, TLS
        return 0, f'{type(e).__name__}: {e}'


# ------------------------------------------------------------------ HTTP

class Handler(BaseHTTPRequestHandler):
    server_version = 'eRecht24Mock/1.0'
    protocol_version = 'HTTP/1.1'

    # Standardprotokoll von http.server auf stderr unterdruecken, wir schreiben ein eigenes
    def log_message(self, fmt, *args):
        if self.server.args.verbose:
            sys.stderr.write('%s %s\n' % (self.address_string(), fmt % args))

    @property
    def state(self):
        return self.server.state

    # --------------------------------------------------------- Hilfen

    def _read_body(self):
        length = int(self.headers.get('Content-Length') or 0)
        return self.rfile.read(length) if length else b''

    def _send(self, status, body=None, record=None):
        raw = b'' if body is None else json.dumps(body, ensure_ascii=False).encode('utf-8')
        try:
            self.send_response(status)
            self.send_header('Content-Type', 'application/json; charset=utf-8')
            self.send_header('Content-Length', str(len(raw)))
            self.end_headers()
            if raw:
                self.wfile.write(raw)
        except (BrokenPipeError, ConnectionResetError):
            status = f'{status} (Client getrennt)'
        if record is not None:
            record['status'] = status
            self._record(record)

    def _record(self, record):
        record['ts'] = datetime.now().isoformat(timespec='milliseconds')
        with self.state.lock:
            self.state.log.append(record)
        with open(self.server.log_path, 'a', encoding='utf-8') as fh:
            fh.write(json.dumps(record, ensure_ascii=False) + '\n')

    def _auth(self, query):
        api = self.headers.get('eRecht24-api-key') or (query.get('eRecht24-api-key') or [''])[0]
        plugin = self.headers.get('eRecht24-plugin-key') or (query.get('eRecht24-plugin-key') or [''])[0]
        ok = api == self.server.args.api_key and plugin == self.server.args.plugin_key
        return ok, api, plugin

    # --------------------------------------------------------- Verteiler

    def do_GET(self):
        self._dispatch('GET')

    def do_POST(self):
        self._dispatch('POST')

    def do_PUT(self):
        self._dispatch('PUT')

    def do_DELETE(self):
        self._dispatch('DELETE')

    def _dispatch(self, method):
        parsed = urllib.parse.urlsplit(self.path)
        path = parsed.path.rstrip('/') or '/'
        query = urllib.parse.parse_qs(parsed.query, keep_blank_values=True)
        raw = self._read_body()

        if path.startswith('/_mock'):
            return self._control(method, path, raw)

        safe_query = {k: ([mask(x) for x in v] if k.lower().startswith('erecht24-') else v) for k, v in query.items()}
        record = {'method': method, 'path': path, 'query': safe_query}

        if not path.startswith('/v2/'):
            return self._send(404, error_body('404-route'), record)
        route = path[len('/v2'):]

        ok, api, plugin = self._auth(query)
        record['api_key'] = mask(api)
        record['plugin_key'] = mask(plugin)
        if raw:
            try:
                body = json.loads(raw)
                if isinstance(body, dict):
                    body = {k: (mask(v) if k in ('secret', 'erecht24_secret') else v) for k, v in body.items()}
                record['body'] = body
            except ValueError:
                record['body'] = raw.decode('utf-8', 'replace')[:500]
        if not ok:
            return self._send(401, error_body('401', debug={'token': ''}), record)

        if route in tuple('/' + t for t in TEXT_TYPES) and method == 'GET':
            return self._text(route[1:], record)
        if route == '/message' and method == 'GET':
            return self._message(record)
        if route == '/clients':
            if method == 'GET':
                return self._send(200, [self._public(c) for c in self.state.clients.values()], record)
            if method == 'POST':
                return self._create_client(raw, record)
        m = re.fullmatch(r'/clients/(\d+)', route)
        if m and method in ('PUT', 'DELETE'):
            return self._update_client(int(m.group(1)), raw, record) if method == 'PUT' \
                else self._delete_client(int(m.group(1)), record)
        m = re.fullmatch(r'/clients/(\d+)/testPush', route)
        if m and method == 'POST':
            return self._test_push(int(m.group(1)), query, record)
        return self._send(404, error_body('404-route'), record)

    # --------------------------------------------------------- Texte

    def _text(self, text_type, record):
        st = self.state
        with st.lock:
            mode = st.mode if text_type in st.mode_types else 'ok'
            if mode != 'ok' and st.once:
                st.mode, st.once = 'ok', False
            delay, revision, modified = st.delay, st.revision, st.modified
        record['mode'] = mode
        if delay:
            time.sleep(delay)
        if mode == 'timeout':
            time.sleep(self.server.args.timeout_sleep)
        if mode == '500':
            return self._send(500, error_body('500'), record)
        if mode == '404':
            return self._send(404, error_body('404-' + text_type), record)
        if mode == '401':
            return self._send(401, error_body('401', debug={'token': ''}), record)

        fx = FIXTURES[text_type]
        de, en = fx['de'], fx['en']
        if revision:
            de += f'\n<p>Stand: Revision {revision}</p>'
            en += f'\n<p>Version: revision {revision}</p>'
        if mode == 'empty_de':
            de = ''
        body = {
            'html_de': de,
            'html_en': en,
            'created': CREATED,
            'modified': modified,
            'pushed': now_iso() if revision else None,
            'warnings': '<p>Bitte pr&uuml;fen Sie die Angaben zur Aufsichtsbeh&ouml;rde.</p>'
            if text_type == 'privacyPolicy' else '',
        }
        return self._send(200, body, record)

    def _message(self, record):
        if self.state.message:
            return self._send(200, {
                'message': 'Your privacy policy needs to be updated.',
                'message_de': 'Ihre Datenschutzerklärung muss aktualisiert werden.',
                'call2action': 'Update privacy policy',
                'call2action_de': 'Datenschutzerklärung aktualisieren',
                'link': 'https://e-recht24.de/',
            }, record)
        # 204 ohne Body (HTTP verbietet einen Body bei 204)
        return self._send(204, None, record)

    # --------------------------------------------------------- Clients

    @staticmethod
    def _public(client):
        return {k: v for k, v in client.items() if k != 'secret'}

    def _validate(self, raw, record, partial=False):
        try:
            data = json.loads(raw or b'{}')
            if not isinstance(data, dict):
                raise ValueError
        except ValueError:
            self._send(400, error_body('400-json'), record)
            return None
        errors = {}
        uri = data.get('push_uri')
        if not partial or 'push_uri' in data:
            parts = urllib.parse.urlsplit(uri or '')
            if parts.scheme not in ('http', 'https') or not parts.netloc:
                errors['push_uri'] = ['push_uri muss eine gültige url sein.']
        method = data.get('push_method')
        if not partial or 'push_method' in data:
            if str(method or '').upper() not in ('GET', 'POST'):
                errors['push_method'] = ['push_method muss GET oder POST sein.']
        if errors:
            self._send(422, error_body('422', debug=errors), record)
            return None
        return data

    def _create_client(self, raw, record):
        data = self._validate(raw, record)
        if data is None:
            return
        st = self.state
        with st.lock:
            if any(c['push_uri'] == data['push_uri'] for c in st.clients.values()):
                conflict = True
            else:
                conflict = False
                full = len(st.clients) >= MAX_CLIENTS
        if conflict:
            return self._send(409, error_body('409', data['push_uri']), record)
        if full:
            return self._send(403, error_body('403'), record)
        with st.lock:
            cid = st.next_id
            st.next_id += 1
            client = self._client_from(data, cid)
            st.clients[cid] = client
        record['client_id'] = cid
        return self._send(200, {'secret': client['secret'], 'client_id': cid}, record)

    def _client_from(self, data, cid, old=None):
        stamp = now_local()
        client = dict(old or {})
        client.update({
            'client_id': cid,
            'project_id': 1001,
            'push_method': str(data.get('push_method', client.get('push_method', 'POST'))).upper(),
            'push_uri': data.get('push_uri', client.get('push_uri')),
            'cms': data.get('cms', client.get('cms', '')),
            'cms_version': data.get('cms_version', client.get('cms_version', '')),
            'plugin_name': data.get('plugin_name', client.get('plugin_name', '')),
            'author_mail': data.get('author_mail', client.get('author_mail', '')),
            'created_at': client.get('created_at', stamp),
            'updated_at': stamp,
            'secret': secrets.token_hex(64),
        })
        return client

    def _update_client(self, cid, raw, record):
        st = self.state
        if cid not in st.clients:
            return self._send(404, error_body('404', cid), record)
        data = self._validate(raw, record, partial=True)
        if data is None:
            return
        with st.lock:
            if 'push_uri' in data and any(c['push_uri'] == data['push_uri'] and k != cid
                                          for k, c in st.clients.items()):
                conflict = True
            else:
                conflict = False
                st.clients[cid] = self._client_from(data, cid, st.clients[cid])
        if conflict:
            return self._send(409, error_body('409', data['push_uri']), record)
        return self._send(200, {'secret': st.clients[cid]['secret']}, record)

    def _delete_client(self, cid, record):
        with self.state.lock:
            existed = self.state.clients.pop(cid, None)
        if existed is None:
            return self._send(404, error_body('404', cid), record)
        return self._send(200, [], record)

    def _test_push(self, cid, query, record):
        client = self.state.clients.get(cid)
        if client is None:
            return self._send(404, error_body('404', cid), record)
        types = query.get('type') or query.get('type[]') or ['imprint']
        types = [t for v in types for t in v.split(',') if t]
        bad = [t for t in types if t not in PUSH_TYPES]
        if bad:
            return self._send(422, error_body('422', debug={'type': [f'Unbekannter Typ: {", ".join(bad)}']}), record)
        results = []
        for push_type in types:
            status, text = send_push(client['push_uri'], client['secret'], push_type, client['push_method'],
                                     insecure=self.server.args.insecure)
            results.append({'type': push_type, 'response_code': status})
            debug = {'pushed_json': {'erecht24_type': push_type, 'erecht24_secret': mask(client['secret'])},
                     'url': client['push_uri'], 'response_code': status, 'response_body': text[:500]}
            if status != 200:
                record['pushes'] = results
                return self._send(497, error_body('497', debug=debug), record)
            if push_type == 'ping':
                try:
                    pong = json.loads(text).get('message') == 'pong'
                except (ValueError, AttributeError):
                    pong = False
                if not pong:
                    record['pushes'] = results
                    return self._send(498, error_body('498', debug=debug), record)
        record['pushes'] = results
        return self._send(200, [], record)

    # --------------------------------------------------------- Steuerung

    def _control(self, method, path, raw):
        st = self.state
        try:
            data = json.loads(raw or b'{}')
        except ValueError:
            return self._send(400, {'error': 'kein JSON'})
        if path == '/_mock/state' and method == 'GET':
            return self._send(200, st.snapshot())
        if path == '/_mock/log' and method == 'GET':
            return self._send(200, st.log)
        if path == '/_mock/control' and method == 'POST':
            with st.lock:
                if data.get('reset'):
                    log = st.log
                    st.reset()
                    st.log = log
                if 'mode' in data:
                    if data['mode'] not in MODES:
                        return self._send(400, {'error': f'mode muss einer von {MODES} sein'})
                    st.mode = data['mode']
                    st.mode_types = [t for t in data.get('types') or TEXT_TYPES if t in TEXT_TYPES]
                    st.once = bool(data.get('once'))
                if 'delay' in data:
                    st.delay = float(data['delay'])
                if 'message' in data:
                    st.message = bool(data['message'])
                if data.get('bump'):
                    st.revision += 1
                    st.modified = now_local()
                if data.get('clear_log'):
                    st.log = []
            return self._send(200, st.snapshot())
        if path == '/_mock/push' and method == 'POST':
            if not data.get('url') or data.get('type') is None:
                return self._send(400, {'error': 'url und type noetig'})
            status, text = send_push(data['url'], data.get('secret', ''), data['type'], data.get('method', 'POST'),
                                     insecure=self.server.args.insecure)
            record = {'method': 'PUSH', 'path': data['url'], 'type': data['type'], 'response_code': status}
            self._record(record)
            return self._send(200, {'status': status, 'body': text[:2000]})
        return self._send(404, {'error': 'unbekannte Steuerroute'})


def main():
    ap = argparse.ArgumentParser(description=__doc__.split('\n\n')[0])
    ap.add_argument('--host', default='127.0.0.1')
    ap.add_argument('--port', type=int, default=8924)
    ap.add_argument('--state-dir', default=str(Path(__file__).resolve().parent / 'content' / 'erecht24-mock'))
    ap.add_argument('--api-key', default=DEMO_API_KEY)
    ap.add_argument('--plugin-key', default=DEMO_PLUGIN_KEY)
    ap.add_argument('--mode', choices=MODES, default='ok', help='Startmodus der Text-Endpunkte')
    ap.add_argument('--delay', type=float, default=0.0, help='Verzoegerung jeder Text-Antwort in Sekunden')
    ap.add_argument('--timeout-sleep', type=float, default=15.0, help='Wartezeit im Modus timeout')
    ap.add_argument('--insecure', action='store_true', help='TLS-Zertifikat beim Push nicht pruefen')
    ap.add_argument('--verbose', action='store_true')
    args = ap.parse_args()

    state_dir = Path(args.state_dir)
    state_dir.mkdir(parents=True, exist_ok=True)

    server = ThreadingHTTPServer((args.host, args.port), Handler)
    server.daemon_threads = True
    server.args = args
    server.state = State(args)
    server.state.mode = args.mode
    server.state.delay = args.delay
    server.log_path = state_dir / 'requests.jsonl'
    print(f'eRecht24-Mock auf http://{args.host}:{args.port}/v2, Protokoll {server.log_path}', flush=True)
    try:
        server.serve_forever()
    except KeyboardInterrupt:
        pass


if __name__ == '__main__':
    main()
