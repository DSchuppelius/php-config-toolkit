<?php
/*
 * Created on   : Wed Feb 19 2025
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : ConfigLoader.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace ConfigToolkit;

use ConfigToolkit\Contracts\Interfaces\ConfigTypeInterface;
use ERRORToolkit\Traits\ErrorLog;
use Exception;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Klasse zum Laden und Verwalten von JSON-Konfigurationsdateien.
 * Unterstützt automatische Typ-Erkennung durch das Plugin-System.
 *
 * Instanzverwaltung: getInstance() liefert benannte Instanzen. Der Standard-Key
 * ('default') verhält sich wie ein prozessweiter Singleton (rückwärtskompatibel),
 * über einen eigenen Key erhält jeder Nutzer eine isolierte Konfiguration – so
 * kollidieren z.B. verschiedene Toolkits nicht mehr in einem gemeinsamen Namespace.
 * Für eine vollständig eigenständige, nicht registrierte Instanz siehe create().
 */
final class ConfigLoader {
    use ErrorLog;

    public const DEFAULT_INSTANCE = 'default';

    /** @var array<string, self> Registrierte, benannte Instanzen. */
    private static array $instances = [];

    /** @var array<string, mixed> */
    protected array $config = [];
    /** @var list<string> */
    protected array $filePaths = [];
    /** @var list<string> Speichert bereits geladene Konfigurationsdateien */
    protected array $loadedFiles = [];
    protected ConfigDuplicateChecker $duplicateChecker;
    /**
     * Beitrag jeder geladenen Datei in der Reihenfolge des Ladens. Beim erneuten Laden fällt
     * der alte Beitrag weg, sonst blieben entfernte Schlüssel wirksam.
     *
     * @var array<string, array{parsed: array<string, mixed>, data: array<string, mixed>}>
     */
    private array $contributions = [];

    private function __construct(?LoggerInterface $logger = null) {
        $this->initializeLogger($logger);

        $this->duplicateChecker = new ConfigDuplicateChecker($logger);
    }

    /**
     * Gibt eine benannte Instanz zurück (Standard-Key = prozessweiter Singleton).
     *
     * @param LoggerInterface|null $logger      Optionaler Logger (nur beim ersten Erzeugen relevant)
     * @param string               $instanceKey Instanz-Schlüssel für isolierte Konfigurationen
     */
    public static function getInstance(?LoggerInterface $logger = null, string $instanceKey = self::DEFAULT_INSTANCE): static {
        if (!isset(self::$instances[$instanceKey])) {
            self::$instances[$instanceKey] = new static($logger);
        }
        return self::$instances[$instanceKey];
    }

    /**
     * Erzeugt eine vollständig eigenständige, NICHT registrierte Instanz.
     * Nützlich, wenn eine Konfiguration garantiert isoliert bleiben soll.
     */
    public static function create(?LoggerInterface $logger = null): self {
        return new self($logger);
    }

    /**
     * Prüft, ob eine Konfigurationsdatei bereits geladen wurde
     */
    public function hasLoadedConfigFile(string $filePath): bool {
        return in_array(realpath($filePath), $this->loadedFiles, true);
    }

    /**
     * Lädt eine einzelne Konfigurationsdatei, falls sie nicht bereits geladen wurde.
     *
     * @param string $filePath - Pfad zur Konfigurationsdatei
     * @param bool $throwException - Falls `true`, wird eine Exception geworfen, wenn die Datei nicht existiert
     * @param bool $forceReload - Falls `true`, wird die Datei erneut geladen, auch wenn sie bereits geladen wurde
     */
    public function loadConfigFile(string $filePath, bool $throwException = false, bool $forceReload = false): bool {
        $realPath = realpath($filePath);

        if (!$realPath) {
            if ($throwException) {
                $this->logErrorAndThrow(Exception::class, "Konfigurationsdatei nicht gefunden: {$filePath}");
            }
            return $this->logErrorAndReturn(false, "Konfigurationsdatei nicht gefunden: {$filePath}");
        }

        if (!$forceReload && $this->hasLoadedConfigFile($realPath)) {
            return $this->logInfoAndReturn(true, "Konfigurationsdatei bereits geladen, übersprungen: $realPath");
        }

        $jsonContent = @file_get_contents($realPath);
        if ($jsonContent === false) {
            if ($throwException) {
                $this->logErrorAndThrow(Exception::class, "Konfigurationsdatei nicht lesbar: {$realPath}");
            }
            return $this->logErrorAndReturn(false, "Konfigurationsdatei nicht lesbar: {$realPath}");
        }

        $data = json_decode($jsonContent, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            $message = "Fehler beim Parsen der JSON-Konfiguration: " . json_last_error_msg() . " ($realPath)";
            if ($throwException) {
                $this->logErrorAndThrow(Exception::class, $message);
            }
            return $this->logErrorAndReturn(false, $message);
        }

        if (!is_array($data)) {
            $message = "Konfigurationsdatei enthält kein JSON-Objekt: $realPath";
            if ($throwException) {
                $this->logErrorAndThrow(Exception::class, $message);
            }
            return $this->logErrorAndReturn(false, $message);
        }

        try {
            // Erst parsen: Eine Datei mit falscher Form darf auch den Herkunftsindex nicht ändern
            $configType = $this->detectConfigType($data);
            $parsedConfig = $configType->parse($data);

            // Duplikate innerhalb der Datei und Überschreibungen gegenüber bereits
            // geladenen Dateien inkrementell prüfen – ohne erneutes Lesen von der Platte.
            $ingest = $this->duplicateChecker->ingest($realPath, $data);

            foreach ($ingest['duplicates'] as $dup) {
                $this->logWarning(sprintf(
                    "Duplikat gefunden in '%s': Sektion '%s', Key '%s' ist mehrfach definiert (Index %d und %d)",
                    basename($realPath),
                    $dup['section'],
                    $dup['key'],
                    $dup['firstIndex'],
                    $dup['secondIndex']
                ));
            }

            foreach ($ingest['overrides'] as $override) {
                // Ohne die Werte: In Konfigurationsdateien stehen Zugangsdaten, und in der fertigen
                // Meldung erkennt sie kein Logger mehr
                $this->logWarning(sprintf(
                    "Überschreibung: Sektion '%s', Key '%s' erhält einen anderen Wert (Datei: %s -> %s)",
                    $override['section'],
                    $override['key'] ?? '(gesamte Sektion)',
                    basename($override['originalFile']),
                    basename($override['newFile'])
                ));
            }

            // Merge der Konfiguration, spätere Dateien überschreiben frühere
            if (isset($this->contributions[$realPath])) {
                unset($this->contributions[$realPath]);
                $this->config = [];
                foreach ($this->contributions as $other) {
                    $this->config = $this->mergeFile($this->config, $other['parsed'], $other['data']);
                }
            }
            $this->contributions[$realPath] = ['parsed' => $parsedConfig, 'data' => $data];
            $this->config = $this->mergeFile($this->config, $parsedConfig, $data);

            // Datei als geladen und als (für reload relevanter) Ausgangspfad merken
            if (!in_array($realPath, $this->loadedFiles, true)) {
                $this->loadedFiles[] = $realPath;
            }
            if (!in_array($realPath, $this->filePaths, true)) {
                $this->filePaths[] = $realPath;
            }

            return $this->logDebugAndReturn(true, "Konfigurationsdatei: $realPath, mit Typ: " . get_class($configType) . " geladen");
        } catch (Throwable $e) {
            $this->logError("Fehler beim Laden der Konfigurationsdatei $realPath: " . $e->getMessage());
            if ($throwException) {
                throw $e instanceof Exception ? $e : new Exception("Konfigurationsdatei hat eine ungültige Form: $realPath", 0, $e);
            }
            return false;
        }
    }

    /**
     * Legt eine Datei über die bisherige Konfiguration: Benannte Schlüssel überschreiben
     * einzeln, Listen (arguments, flache Listen, Werte vom Typ array) gelten als Ganzes -
     * sonst bliebe von einer längeren Liste das Ende stehen.
     *
     * @param array<string, mixed> $config
     * @param array<string, mixed> $parsed Geparste Datei
     * @param array<string, mixed> $data Dieselbe Datei, wie sie im JSON steht
     * @return array<string, mixed>
     */
    private function mergeFile(array $config, array $parsed, array $data): array {
        foreach ($parsed as $section => $entries) {
            $former = $config[$section] ?? null;
            $raw = $data[$section] ?? null;
            if (!is_array($entries) || !is_array($former) || (array_is_list($entries) && $entries === $raw)) {
                $config[$section] = $entries;
                continue;
            }

            foreach ($entries as $key => $value) {
                // Executables stehen im JSON unter ihrem Namen, key/value-Einträge in einer Liste
                if (isset($former[$key]) && is_array($value) && is_array($raw) && !array_is_list($raw) && is_array($raw[$key] ?? null)) {
                    $value = $this->withoutOmittedLists($value, $raw[$key]);
                }
                $former[$key] = $this->mergeValue($former[$key] ?? null, $value);
            }
            $config[$section] = $former;
        }

        return $config;
    }

    /**
     * Listenfelder, die im JSON fehlen, liefert der ConfigType als leere Liste. Sie dürfen die
     * vorhandene Liste nicht löschen; das tut nur eine ausdrücklich leere.
     *
     * @param array<array-key, mixed> $executable
     * @param array<array-key, mixed> $raw
     * @return array<array-key, mixed>
     */
    private function withoutOmittedLists(array $executable, array $raw): array {
        foreach ($executable as $field => $value) {
            $name = ucfirst((string) $field);
            if ($value === [] && !isset($raw[$field]) && !isset($raw["linux$name"]) && !isset($raw["windows$name"])) {
                unset($executable[$field]);
            }
        }

        return $executable;
    }

    private function mergeValue(mixed $former, mixed $value): mixed {
        if (!is_array($former) || !is_array($value) || array_is_list($former) || array_is_list($value)) {
            return $value;
        }

        foreach ($value as $key => $entry) {
            $former[$key] = $this->mergeValue($former[$key] ?? null, $entry);
        }

        return $former;
    }

    /**
     * Lädt mehrere Konfigurationsdateien auf einmal
     *
     * @param list<string> $filePaths
     */
    public function loadConfigFiles(array $filePaths, bool $throwException = false, bool $forceReload = false): bool {
        $result = true;
        foreach ($filePaths as $filePath) {
            if (!$this->loadConfigFile($filePath, $throwException, $forceReload)) {
                $result = false;
            }
        }
        return $result;
    }

    /**
     * Erkennt den passenden Konfigurationstyp über die zentrale Registry.
     *
     * @param array<string, mixed> $data
     */
    protected function detectConfigType(array $data): ConfigTypeInterface {
        return ConfigTypeRegistry::detect($data, self::getLogger());
    }

    /**
     * Gibt entweder den kompletten Abschnitt oder einen bestimmten Wert aus der Konfiguration zurück.
     *
     * @param string $section Die Sektion in der Konfigurationsdatei (z. B. "DatevDMSMapping").
     * @param string|null $key Der Schlüssel innerhalb der Sektion (z. B. "01 Stammakte Einkommensbesch."). Falls null, wird die gesamte Sektion zurückgegeben.
     * @param mixed $default Standardwert, falls die Sektion oder der Key nicht existiert.
     * @return mixed Der Wert aus der Konfiguration oder der Standardwert.
     */
    public function get(string $section, ?string $key = null, mixed $default = null): mixed {
        if (!isset($this->config[$section])) {
            return $default;
        }

        // Falls kein Key angegeben wird, geben wir den kompletten Abschnitt zurück
        if ($key === null) {
            return $this->config[$section];
        }

        return $this->config[$section][$key] ?? $default;
    }

    /**
     * Holt einen Wert aus der Konfiguration und ersetzt Platzhalter in Strings oder Arrays.
     *
     * Diese Methode ruft einen Konfigurationswert aus der angegebenen Sektion ab
     * und ersetzt Platzhalter ([VAR]) mit den übergebenen Parametern.
     * Falls der Wert nicht existiert, wird der Standardwert zurückgegeben.
     *
     * @param string $section  Die Sektion in der Konfigurationsdatei (z. B. "shellExecutables").
     * @param string $key      Der Schlüssel innerhalb der Sektion (z. B. "convert").
     * @param array<string, string> $params Ein assoziatives Array mit Platzhalter-Werten (z. B. ['[VAR]' => 'Wert']).
     * @param mixed  $default  Standardwert, falls der Schlüssel nicht existiert.
     * @return mixed           Der Wert aus der Konfiguration mit ersetzten Platzhaltern oder der Standardwert.
     */
    public function getWithReplaceParams(string $section, ?string $key = null, array $params = [], mixed $default = null): mixed {
        $configValue = $this->get($section, $key, $default);

        if ($configValue === $default) {
            return $default;
        }

        return $this->applyPlaceholders($configValue, $params);
    }

    /**
     * Ersetzt Platzhalter ([VAR]) in Strings oder Arrays rekursiv.
     *
     * @param array<string, string> $params
     */
    private function applyPlaceholders(mixed $value, array $params): mixed {
        if (is_string($value)) {
            return str_replace(array_keys($params), array_values($params), $value);
        }

        if (is_array($value)) {
            return array_map(fn ($item) => $this->applyPlaceholders($item, $params), $value);
        }

        return $value;
    }

    /**
     * Lädt alle zuvor geladenen Konfigurationsdateien erneut von der Platte.
     *
     * Alles oder nichts: Fehlt eine Datei oder ist sie gerade halb geschrieben, bleiben die
     * bisherige Konfiguration und die Liste der Dateien bestehen, ein späterer Aufruf lädt sie alle.
     *
     * @throws Exception Wenn eine der Dateien fehlt oder ungültig ist
     */
    public function reload(): void {
        $files = $this->filePaths; // Snapshot der Ausgangspfade
        $former = [$this->config, $this->loadedFiles, $this->contributions, clone $this->duplicateChecker];

        $this->config = [];
        $this->loadedFiles = [];   // Setzt die geladenen Dateien zurück
        $this->filePaths = [];     // wird beim erneuten Laden neu befüllt
        $this->contributions = [];
        $this->duplicateChecker->reset(); // Setzt den Duplikat-Checker zurück

        try {
            $this->loadConfigFiles($files, true, true);
        } catch (Throwable $e) {
            [$this->config, $this->loadedFiles, $this->contributions, $this->duplicateChecker] = $former;
            $this->filePaths = $files;
            throw $e;
        }
    }

    /**
     * Gibt die Liste der geladenen Konfigurationsdateien zurück.
     *
     * @return list<string> Liste der absoluten Pfade der geladenen Dateien
     */
    public function getLoadedFiles(): array {
        return $this->loadedFiles;
    }

    /**
     * Prüft die geladenen Konfigurationsdateien auf Duplikate und Überschreibungen.
     *
     * @return array{duplicates: list<array<string, mixed>>, overrides: list<array<string, mixed>>}
     */
    public function checkForDuplicates(): array {
        return $this->duplicateChecker->checkConfigLoader($this);
    }

    /**
     * Gibt den Duplikat-Checker zurück.
     */
    public function getDuplicateChecker(): ConfigDuplicateChecker {
        return $this->duplicateChecker;
    }

    /**
     * Setzt registrierte Instanzen zurück (hauptsächlich für Tests).
     *
     * @param string|null $instanceKey Null = alle Instanzen zurücksetzen, sonst nur der genannte Key
     */
    public static function resetInstance(?string $instanceKey = null): void {
        if ($instanceKey === null) {
            self::$instances = [];
            return;
        }
        unset(self::$instances[$instanceKey]);
    }
}
