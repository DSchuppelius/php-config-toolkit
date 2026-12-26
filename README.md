# PHP Config Toolkit

[![PHP Version](https://img.shields.io/badge/PHP-8.2%20--%208.6-blue.svg)](https://php.net)
[![License](https://img.shields.io/badge/License-MIT-green.svg)](LICENSE)

Ein JSON-basiertes Konfigurationsverwaltungs-Toolkit mit Plugin-basierter Architektur für verschiedene Konfigurationsdateiformate.

## Features

- **Benannte Instanzen**: Zentraler `ConfigLoader` mit prozessweitem Standard-Singleton
  und optional isolierten, benannten Instanzen (z.B. pro Projekt/Toolkit)
- **Plugin-System**: Automatische Erkennung und Laden von ConfigType-Klassen über eine
  zentrale, deterministisch priorisierte `ConfigTypeRegistry`
- **CommandBuilder**: Baut Shell-Befehle aus Executable-Konfigurationen mit
  Platzhalter-Ersetzung – eingesetzte Werte werden dabei sicher shell-escaped
  (kein Command-Injection über durch Nutzer bestimmte Werte)
- **Typ-Casting**: Unterstützt `float`, `int`, `timestamp`, `date`, `datetime`, `bool`, `array`, `json` und `string`
- **Validierung**: Automatische Validierung gegen den passenden ConfigType (auch eigenständig ohne vorher geladenen `ConfigLoader`)
- **Mehrere Konfigurationsformate**: Strukturierte Configs, Executable-Definitionen, Postman-Collections u.v.m.

## Installation

```bash
composer require dschuppelius/php-config-toolkit
```

## Anforderungen

- PHP 8.2 - 8.6
- [dschuppelius/php-error-toolkit](https://github.com/DSchuppelius/php-error-toolkit) ^2.8.1
- psr/log ^3.0

## Verwendung

### Konfiguration laden

```php
use ConfigToolkit\ConfigLoader;

$loader = ConfigLoader::getInstance();
$loader->loadConfigFile('config.json');

// Wert abrufen
$value = $loader->get('Section', 'key');

// Ganze Sektion abrufen
$section = $loader->get('Database');
```

#### Mehrere Dateien und erneutes Laden

Spätere Dateien überschreiben frühere: Benannte Schlüssel (Sektionen, Keys, Executables und deren Felder) gelten
einzeln, Listen als Ganzes. Eine zweite Datei mit `"arguments": ["-x", "[INPUT]"]` ersetzt also die ganze Liste der
ersten; fehlt `arguments` dort, bleibt die bisherige. Ersetzte Werte meldet der Loader als Warnung mit Sektion, Key und
Dateien, ohne die Werte - auch bei Executables, flachen Listen und einfachen Werten.

```php
$loader->loadConfigFiles(['basis.json', 'lokal.json']);

// Eine geänderte Datei neu einlesen: ihre bisherigen Einträge fallen weg, die der anderen Dateien bleiben
$loader->loadConfigFile('lokal.json', forceReload: true);

// Alle Dateien neu einlesen: gelingt das nicht, bleibt die bisherige Konfiguration bestehen (Exception)
$loader->reload();
```

Eine Datei, die kein JSON-Objekt enthält oder deren `key`/`type` kein Text ist, wird als Ganzes abgelehnt:
`loadConfigFile()` liefert `false` bzw. wirft mit `throwException: true` eine `Exception`.

#### Isolierte Instanzen

`getInstance()` liefert standardmäßig einen prozessweiten Singleton. Wer eine
eigene, von anderen Nutzern getrennte Konfiguration braucht (z.B. verschiedene
Toolkits im selben Prozess), verwendet einen eigenen Instanz-Key oder eine
komplett eigenständige Instanz:

```php
// Isolierte, benannte Instanz (wiederverwendbar unter demselben Key)
$loader = ConfigLoader::getInstance(logger: null, instanceKey: 'mein-toolkit');

// Vollständig eigenständige, nicht registrierte Instanz
$isolated = ConfigLoader::create();
```

### CommandBuilder für Shell-Befehle

Der `CommandBuilder` baut Shell-Befehle aus der Executable-Konfiguration und ersetzt Platzhalter automatisch:

```php
use ConfigToolkit\ConfigLoader;
use ConfigToolkit\CommandBuilder;

// Config laden
$loader = ConfigLoader::getInstance();
$loader->loadConfigFile('executables.json');

// CommandBuilder initialisieren
$builder = new CommandBuilder($loader);

// Shell-Befehl bauen
$command = $builder->build('pdftotext', [
    '[PDF-FILE]' => '/path/to/document.pdf',
    '[TEXT-FILE]' => '/path/to/output.txt'
]);
// Ergebnis: "'pdftotext' '-layout' '-enc' 'UTF-8' '/path/to/document.pdf' '/path/to/output.txt'"
// (Programm und jedes Argument werden zur Sicherheit shell-escaped)

// Java-Befehl bauen
$command = $builder->buildJava('pdfbox', [
    '[INPUT]' => '/path/to/input.pdf',
    '[OUTPUT]' => '/path/to/output.txt'
]);
// Ergebnis: "'java' -jar '/usr/local/lib/pdfbox-app.jar' 'export:text' '-i' '/path/to/input.pdf' '-o' '/path/to/output.txt'"
// (Jar-Pfad aus javaExecutables.pdfbox.path; null, wenn das Jar nicht existiert)

// Mehrere Argumente an einem Platzhalter: als Liste übergeben (jedes Element wird einzeln escaped)
$command = $builder->build('tiffcp', [
    '[INPUT]' => ['/path/a.tif', '/path/b.tif'],
    '[OUTPUT]' => '/path/merged.tif'
]);

// Optionales Argument weglassen: leere Zeichenkette oder leere Liste; ein leeres Argument: ['']
$command = $builder->build('pdfcrop', ['[FIRST-PAGE]' => '', '[INPUT]' => '/path/a.pdf']);

// Verfügbarkeit prüfen
if ($builder->isAvailable('pdftotext')) {
    // Tool ist konfiguriert und verfügbar
}

// Pfad abrufen
$path = $builder->getPath('tesseract');

// Convenience: Direkt aus Config-Dateien
$builder = CommandBuilder::fromConfigFiles(['config/executables.json']);
```

#### Strenger Modus

Der strenge Modus ist die Vorgabe: Jeder Zeichenkettenwert wird als genau ein Argument escaped, und als
Shell-Operator gilt nur ein festes Argument der Konfiguration, das mit einem Operator beginnt (`2>&1`,
`>/dev/null`, `| grep x`, `&&`). Mehrere Argumente an einem Platzhalter übergibt der Aufrufer als Liste.

```php
// Nur als Übergang für Aufrufer, die eine selbst gequotete Tokenfolge als Zeichenkette übergeben:
CommandBuilder::setStrictMode(false);
```

Abgeschaltet deutet der Builder den Inhalt: Ein Zeichenkettenwert, der wie eine fertig gequotete Tokenfolge
aussieht (`'a' 'b'`), wird unverändert übernommen, und ein festes Argument bleibt unescaped, sobald es `|`, `<`
oder `>` enthält. Ein Dateiname der Form `'a' '-o' '/pfad'` wird so zu mehreren Argumenten, eine
ImageMagick-Geometrie `3508x3508>` zur Umleitung. Außerdem stehen `''` und `""` als Wert dann für ein leeres
Argument, und ein Wert nur aus Leerraum entfällt; im strengen Modus sind beide gewöhnliche Werte. Listen als
Platzhalterwert gelten in beiden Modi.

#### Leere, fehlende und besondere Werte

- **Leere Zeichenkette:** Das Argument entfällt. So schalten Aufrufer optionale Argumente einer Vorlage ab. Steht
  davor eine Option wie `-o` oder `--outdir`, schreibt der Builder eine Warnung: Dem Programm fehlt dann ihr Wert.
  Ein leeres Argument übergibt man als Liste `['']`.
- **Fehlender Platzhalter:** Nennt die Vorlage `[FORMAT]` und der Aufrufer übergibt keinen Wert, erreicht der Text
  `[FORMAT]` das Programm wörtlich; der Builder schreibt eine Warnung. Erkannt werden Namen aus Großbuchstaben,
  Ziffern, `_` und `-`.
- **Umleitung auf einen Platzhalter:** `>[OUTPUT]`, `2>>[LOG]` und `<[INPUT]` leiten um, das Ziel wird escaped. Andere
  Operatoren stehen in der Vorlage als eigenes Argument (`"|"`, `"grep"`, `"[WORD]"`); zusammen mit einem Platzhalter
  in einem Argument (`"| grep [WORD]"`) gehen sie als Text an das Programm, mit Warnung.
- **Führendes `-`:** Escapen schützt die Shell, nicht das Zielprogramm. Ein Wert wie `--help` an einem alleinstehenden
  Platzhalter ist für das Programm eine Option. Dateinamen aus fremder Hand deshalb absolut oder mit `./` übergeben
  oder in der Vorlage `--` vor den Platzhalter setzen, wenn das Programm es kennt.
- **Protokoll:** Der Builder schreibt die Vorlage des gebauten Befehls ins Debug-Log, nie die eingesetzten Werte.

### Konfiguration validieren

```php
use ConfigToolkit\ConfigValidator;

$errors = ConfigValidator::validate('config.json');

if (empty($errors)) {
    echo "Konfiguration ist gültig!";
} else {
    foreach ($errors as $error) {
        echo "Fehler: $error\n";
    }
}
```

### ConfigAbstract - Projekt-Konfigurationsklassen

Die abstrakte `ConfigAbstract`-Klasse ermöglicht es, eigene Projekt-Konfigurationsklassen mit minimalem Aufwand zu erstellen. Sie stellt Singleton-Pattern, ConfigLoader/CommandBuilder-Integration und Standard-Funktionalität bereit.

**Eigene Config-Klasse erstellen:**

```php
use ConfigToolkit\Contracts\Abstracts\ConfigAbstract;

class Config extends ConfigAbstract {
    protected static function getDefaultConfigDir(): string {
        return __DIR__ . '/../config';
    }

    protected static function getProjectName(): string {
        return 'my-project';
    }
}

// Verwendung
$config = Config::getInstance();

// Konfigurationswerte abrufen
$value = $config->getConfig('Database', 'host', 'localhost');
$section = $config->getSection('Logging');

// Shell-Befehle bauen
$command = $config->buildCommand('pdftotext', [
    '[PDF-FILE]' => '/path/to/file.pdf',
    '[TEXT-FILE]' => '/tmp/output.txt'
]);

// Java-Befehle bauen
$javaCmd = $config->buildJavaCommand('pdfbox', [
    '[INPUT]' => '/path/to/input.pdf'
]);

// Verfügbarkeit prüfen
if ($config->isExecutableAvailable('tesseract')) {
    // OCR ist verfügbar
}

// Debug-Modus
$config->setDebug(true);
$isDebug = $config->isDebugEnabled();

// Logging
$level = $config->getLogLevel(); // 'debug', 'info', etc.
$path = $config->getLogPath();

// Version abrufen (aus composer.json oder VERSION-Datei)
$version = $config->getVersion();
```

**Verfügbare Methoden:**

| Methode | Beschreibung |
| ------- | ------------ |
| `getInstance()` | Gibt die Singleton-Instanz zurück |
| `resetInstance()` | Setzt die Singleton-Instanz samt geladener Konfiguration zurück (für Tests) |
| `getConfigLoader()` | Gibt den internen ConfigLoader zurück |
| `getCommandBuilder()` | Gibt den internen CommandBuilder zurück |
| `getConfig($section, $key, $default)` | Holt einen Konfigurationswert |
| `getSection($section)` | Gibt eine komplette Sektion zurück |
| `buildCommand($name, $replacements, $extra)` | Baut einen Shell-Befehl |
| `buildJavaCommand($name, $replacements, $extra)` | Baut einen Java-Befehl |
| `isExecutableAvailable($name)` | Prüft ob ein Executable verfügbar ist |
| `getExecutablePath($name)` | Gibt den Pfad eines Executables zurück |
| `getLogLevel()` | Gibt den konfigurierten Log-Level zurück, ohne Einstellung `debug` |
| `getLogPath()` | Gibt den Log-Pfad zurück |
| `getLogType()` | Gibt den Log-Typ zurück |
| `isDebugEnabled()` | Prüft ob Debug-Modus aktiv ist |
| `setDebug($bool)` | Aktiviert/Deaktiviert Debug-Modus |
| `getVersion()` | Gibt die Projekt-Version zurück |

---

## Beispiel-Konfigurationsdateien

### Strukturierte Konfiguration (StructuredConfigType)

Für allgemeine Anwendungseinstellungen mit key/value-Paaren:

```json
{
  "Database": [
    {"key": "host", "value": "localhost", "type": "text", "enabled": true},
    {"key": "port", "value": "3306", "type": "int", "enabled": true},
    {"key": "username", "value": "app_user", "type": "text", "enabled": true},
    {"key": "debug", "value": "true", "type": "bool", "enabled": true}
  ],
  "Cache": [
    {"key": "driver", "value": "redis", "type": "text", "enabled": true},
    {"key": "ttl", "value": "3600", "type": "int", "enabled": true},
    {"key": "prefix", "value": "myapp_", "type": "text", "enabled": false}
  ],
  "Logging": [
    {"key": "level", "value": "debug", "type": "text", "enabled": true},
    {"key": "path", "value": "/var/log/app.log", "type": "text", "enabled": true}
  ]
}
```

`type` ist optional: Ohne ihn behält der Wert seinen JSON-Typ (`true`, `42`, `1.5`, Objekt, Liste). Bekannt sind
`text`/`string`, `int`/`integer`/`number`, `float`/`double`, `bool`/`boolean`, `date`, `datetime`, `timestamp`,
`array`/`json`/`list` und `null`, dazu `secret`, `default` und `any` aus Postman-Exporten (Text). Ein anderer Typname
gilt als Text, ein nicht umwandelbarer Wert als Vorgabe des Typs (`0`, `0.0`, `false`, `[]`, leerer Text); beides meldet
der Loader als Warnung und `ConfigValidator::validate()` als Fehler.

### Executable-Konfiguration (ExecutableConfigType)

Für Shell-Tools und externe Programme:

```json
{
  "shellExecutables": {
    "pdftotext": {
      "path": "pdftotext",
      "required": true,
      "description": "PDF to Text Converter",
      "package": "poppler-utils",
      "installer": "apt",
      "arguments": ["-layout", "-enc", "UTF-8", "[PDF-FILE]", "[TEXT-FILE]"]
    },
    "pdfinfo": {
      "path": "pdfinfo",
      "required": true,
      "description": "PDF Metadata Extractor",
      "package": "poppler-utils",
      "arguments": ["[PDF-FILE]"]
    },
    "tesseract": {
      "path": "tesseract",
      "required": false,
      "description": "OCR Engine",
      "package": "tesseract-ocr",
      "arguments": ["[INPUT]", "[OUTPUT]", "-l", "[LANG]", "--psm", "[PSM]"]
    },
    "convert": {
      "path": "convert",
      "required": false,
      "description": "ImageMagick Converter",
      "package": "imagemagick",
      "arguments": ["[INPUT]", "[OUTPUT]"]
    }
  },
  "pythonExecutables": {
    "pdf2docx": {
      "path": "pdf2docx",
      "required": false,
      "description": "PDF zu DOCX Konverter",
      "package": "pdf2docx",
      "installer": "pipx",
      "arguments": ["convert", "[INPUT]", "[OUTPUT]"]
    },
    "yt-dlp": {
      "path": "yt-dlp",
      "required": false,
      "description": "YouTube Video Downloader",
      "package": "yt-dlp",
      "installer": "pipx",
      "arguments": ["[URL]", "-o", "[OUTPUT]"]
    }
  },
  "nodeExecutables": {
    "prettier": {
      "path": "prettier",
      "required": false,
      "description": "Code Formatter",
      "package": "prettier",
      "installer": "npm",
      "arguments": ["--write", "[FILE]"]
    }
  },
  "javaExecutables": {
    "pdfbox": {
      "path": "/usr/local/lib/pdfbox-app.jar",
      "required": false,
      "description": "Apache PDFBox Tool",
      "arguments": ["export:text", "-i", "[INPUT]", "-o", "[OUTPUT]"]
    }
  }
}
```

**Programmsuche:** Ein `path` ohne Verzeichnis wird zuerst ohne Prozess über `PATH` aufgelöst, dann über
typische Installationsordner. Verbirgt `open_basedir` die `PATH`-Verzeichnisse, fragt das Toolkit `which`
(Unix) bzw. `where` (Windows) — ohne Shell (Programm und Name als Argumentliste über `ProcessHelper` aus dem
error-toolkit, ab 2.8.1) und mit
einer Zeitgrenze von 5 s. Seit 0.5.11 startet das Toolkit keine Shell mehr (`shell_exec()`/`exec()` entfallen);
ist `proc_open()` gesperrt, bleibt es bei der Suche ohne Prozess.

#### Unterstützte Installer

Das `installer`-Feld gibt an, mit welchem Paketmanager das Tool installiert werden soll. **Wenn nicht angegeben, wird `apt` als Standard verwendet.**

| Installer | Beschreibung |
| --------- | ------------ |
| `apt`, `apt-get` | Debian/Ubuntu Paketmanager (Standard) |
| `dnf`, `yum` | Fedora/RHEL/CentOS Paketmanager |
| `pacman` | Arch Linux Paketmanager |
| `zypper` | openSUSE Paketmanager |
| `brew` | macOS/Linux Homebrew |
| `pip`, `pip3` | Python Pip |
| `pipx` | Python Pipx (isolierte Umgebungen) |
| `npm`, `yarn` | Node.js Paketmanager |
| `composer` | PHP Composer |
| `gem` | Ruby Gems |
| `cargo` | Rust Cargo |
| `go` | Go Modules |
| `snap` | Snap Packages |
| `flatpak` | Flatpak Packages |
| `winget` | Windows Package Manager |
| `choco` | Windows Chocolatey |
| `scoop` | Windows Scoop |
| `manual` | Manuelle Installation (keine automatische Installation) |

### Cross-Platform Executable-Konfiguration (CrossPlatformExecutableConfigType)

Für plattformspezifische Pfade (Windows/Linux):

```json
{
  "shellExecutables": {
    "pdf-decrypt": {
      "linuxPath": "qpdf",
      "windowsPath": "C:\\Program Files\\qpdf\\bin\\qpdf.exe",
      "required": false,
      "description": "PDF Decryption Tool",
      "package": "qpdf",
      "linuxArguments": ["--password=[PASS]", "--decrypt", "[INPUT]", "[OUTPUT]"],
      "windowsArguments": ["--password=[PASS]", "--decrypt", "[INPUT]", "[OUTPUT]"]
    },
    "tiff2pdf": {
      "linuxPath": "tiff2pdf",
      "windowsPath": "tiff2pdf.exe",
      "required": false,
      "description": "TIFF to PDF Converter",
      "linuxArguments": ["-o", "[OUTPUT]", "[INPUT]"],
      "windowsArguments": ["-o", "[OUTPUT]", "[INPUT]"]
    }
  }
}
```

### Erweiterte Strukturierte Konfiguration (AdvancedStructuredConfigType)

Für komplexere Strukturen mit verschachtelten Werten:

Erkannt wird sie, wenn neben key/value-Sektionen mindestens eine flache Werteliste steht (hier
`AllowedExtensions`); nur key/value-Sektionen sind eine `StructuredConfigType`.

```json
{
  "AllowedExtensions": ["pdf", "tif", "jpg"],
  "PDFSettings": [
    {"key": "tesseract_lang", "value": "deu+eng", "type": "text", "enabled": true},
    {"key": "tesseract_psm", "value": "3", "type": "int", "enabled": true},
    {"key": "pdftoppm_dpi", "value": "300", "type": "int", "enabled": true}
  ],
  "Debugging": [
    {"key": "debug", "value": "false", "type": "bool", "enabled": true},
    {"key": "verbose", "value": "false", "type": "bool", "enabled": true}
  ],
  "Paths": [
    {"key": "temp_dir", "value": "/tmp/app", "type": "text", "enabled": true},
    {"key": "output_dir", "value": "/var/output", "type": "text", "enabled": true}
  ]
}
```

---

## Unterstützte ConfigTypes

| ConfigType | Beschreibung | Erkennungsmerkmal |
| ---------- | ------------ | ----------------- |
| `StructuredConfigType` | Standard key/value/enabled-Struktur | Arrays mit `key` und `value` (`enabled` optional) |
| `AdvancedStructuredConfigType` | Erweiterte Struktur mit flachen Arrays | mind. eine flache Werteliste plus key/value-Sektionen |
| `ExecutableConfigType` | Executable-Pfade mit Argumenten | `path` vorhanden, kein `windowsPath`/`linuxPath` |
| `CrossPlatformExecutableConfigType` | Plattformspezifische Executables | `windowsPath` UND `linuxPath` vorhanden |
| `PostmanConfigType` | Postman-Umgebungs-Exporte | `id`, `name` und `values`-Array |

## Platzhalter in Executable-Konfigurationen

Platzhalter werden in eckigen Klammern definiert und beim Aufruf ersetzt:

| Platzhalter | Beschreibung |
| ----------- | ------------ |
| `[INPUT]` | Eingabedatei |
| `[OUTPUT]` | Ausgabedatei |
| `[PDF-FILE]` | PDF-Dateipfad |
| `[TEXT-FILE]` | Textdatei-Ausgabe |
| `[LANG]` | Sprache (z.B. für OCR) |
| `[PSM]` | Page Segmentation Mode |
| `[PASS]` | Passwort |
| `[DPI]` | Auflösung in DPI |

Sie können beliebige eigene Platzhalter definieren - der CommandBuilder ersetzt alle übergebenen Key-Value-Paare.

## Eigene ConfigTypes erstellen

1. Erstelle im Toolkit selbst eine neue Klasse in `src/ConfigTypes/` (Namespace `ConfigToolkit\ConfigTypes`),
   die `ConfigTypeAbstract` erweitert — die `ConfigTypeRegistry` durchsucht nur diesen Ordner, eine
   Registrierung von außen gibt es nicht
2. Implementiere die Methoden `matches()`, `parse()` und `validate()`
3. Die Registry erkennt die Klasse automatisch und prüft sie mit Priorität 50 (zwischen den
   Executable-Typen und dem Fallback `StructuredConfigType`)

```php
namespace ConfigToolkit\ConfigTypes;

use ConfigToolkit\Contracts\Abstracts\ConfigTypeAbstract;

class MyConfigType extends ConfigTypeAbstract {
    public static function matches(array $data): bool {
        // Prüfe ob diese Klasse die Datenstruktur verarbeiten kann
        return isset($data['mySpecialKey']);
    }

    public function parse(array $data): array {
        // Daten in nutzbares Array umwandeln
        return $data;
    }

    public function validate(array $data): array {
        // Fehler-Array zurückgeben (leer wenn valide)
        return [];
    }
}
```

## Tests ausführen

```bash
composer test
# oder
vendor/bin/phpunit
```

## Lizenz

MIT License - siehe [LICENSE](LICENSE) für Details.

## Autor

Daniel Jörg Schuppelius - [schuppelius.org](https://schuppelius.org)
