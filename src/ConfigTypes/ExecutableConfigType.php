<?php
/*
 * Created on   : Wed Feb 19 2025
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : ExecutableConfigType.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace ConfigToolkit\ConfigTypes;

use ConfigToolkit\Contracts\Abstracts\ConfigTypeAbstract;
use DirectoryIterator;
use ERRORToolkit\Helper\ProcessHelper;
use UnexpectedValueException;

/**
 * ConfigType für ausführbare Programme mit Pfaden und Argumenten.
 * Unterstützt Pfadvalidierung und automatische Suche im System-PATH.
 */
class ExecutableConfigType extends ConfigTypeAbstract {
    /**
     * Liste unterstützter Paket-Installer/Package-Manager.
     * Diese werden verwendet um Programme korrekt zu installieren.
     */
    protected const SUPPORTED_INSTALLERS = [
        'apt' => true, // Debian/Ubuntu apt-get
        'apt-get' => true, // Debian/Ubuntu apt-get (alias)
        'dnf' => true, // Fedora/RHEL dnf
        'yum' => true, // CentOS/RHEL yum
        'pacman' => true, // Arch Linux pacman
        'zypper' => true, // openSUSE zypper
        'brew' => true, // macOS/Linux Homebrew
        'pip' => true, // Python pip
        'pip3' => true, // Python pip3
        'pipx' => true, // Python pipx (isolierte Umgebungen)
        'npm' => true, // Node.js npm
        'yarn' => true, // Node.js yarn
        'composer' => true, // PHP Composer
        'gem' => true, // Ruby gem
        'cargo' => true, // Rust cargo
        'go' => true, // Go modules
        'snap' => true, // Snap packages
        'flatpak' => true, // Flatpak packages
        'winget' => true, // Windows winget
        'choco' => true, // Windows Chocolatey
        'scoop' => true, // Windows Scoop
        'manual' => true, // Manuelle Installation (keine automatische Installation)
    ];

    /**
     * Liste bekannter sicherer System-Executables (lowercase für schnellen Vergleich).
     * Enthält sowohl Windows (.exe) als auch Linux/Unix Varianten.
     */
    protected const KNOWN_SAFE_EXECUTABLES = [
        // Windows
        'ping.exe' => true,
        'cmd.exe' => true,
        'powershell.exe' => true,
        'java.exe' => true,
        'node.exe' => true,
        'python.exe' => true,
        'git.exe' => true,
        'where.exe' => true,
        // Linux/Unix
        'ping' => true,
        'bash' => true,
        'sh' => true,
        'zsh' => true,
        'java' => true,
        'node' => true,
        'python' => true,
        'python3' => true,
        'git' => true,
        'which' => true,
        'file' => true,
        'cat' => true,
        'ls' => true,
        'grep' => true,
        'find' => true,
        'curl' => true,
        'wget' => true,
        'php' => true,
        'composer' => true,
        'npm' => true,
        'yarn' => true,
    ];

    protected bool $isWindows;

    /** Felder mit Listen; je Feld gibt es die Varianten windows... und linux... */
    private const LIST_FIELDS = ['arguments', 'debugArguments', 'files2Check', 'folders2Check'];

    /** Zeitgrenze in Sekunden für which/where. */
    protected const LOOKUP_TIMEOUT = 5.0;

    /** @var bool|null Gecachter Wert für exec-Verfügbarkeit */
    protected static ?bool $canUseExecCache = null;

    /** @var bool|null Gecachter Wert für shell_exec-Verfügbarkeit */
    protected static ?bool $canUseShellExecCache = null;

    /** @var list<string>|null Gecachte open_basedir Pfade (null = nicht gecacht, [] = keine Einschränkung) */
    protected static ?array $openBasedirPathsCache = null;

    public function __construct() {
        $this->isWindows = strtolower(PHP_OS_FAMILY) === 'windows';
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function parse(array $data): array {
        $parsed = [];

        foreach ($data as $category => $executables) {
            if (!is_array($executables)) {
                continue;
            }

            foreach ($executables as $name => $executable) {
                if (!is_array($executable)) {
                    continue;
                }

                foreach ($this->fieldErrors($category, $name, $executable) as $error) {
                    $this->logWarning($error);
                }

                // WICHTIG: required robust normalisieren (bool/int/string)
                $required = $this->normalizeBool($executable['required'] ?? false);

                $executablePath = $this->getExecutablePath($executable);
                $arguments = $this->getArguments($executable);
                $debugArguments = $this->getDebugArguments($executable);
                $files2Check = $this->getFiles2Check($executable);
                $folders2Check = $this->getFolders2Check($executable);
                $fileErrors = $this->checkRequiredFilesWithErrors($files2Check);
                $folderErrors = $this->checkRequiredFoldersWithErrors($folders2Check);

                $unavailable = false;

                if ($required && empty($executablePath)) {
                    $configuredPath = is_string($executable['path'] ?? null) ? $executable['path'] : '(nicht gesetzt)';
                    $this->logError("Fehlender ausführbarer Pfad für '{$name}' in '{$category}' (Konfigurationswert: '{$configuredPath}'). Eintrag wird als nicht verfügbar geladen, abhängige Funktionen sind deaktiviert.");
                    $unavailable = true;
                }

                if ($required && !empty($fileErrors)) {
                    $errorDetails = array_map(fn ($path, $error) => "{$path} ({$error})", array_keys($fileErrors), $fileErrors);
                    $this->logError("Erforderliche Zusatzdateien nicht verfügbar für '{$name}' in '{$category}': " . implode(", ", $errorDetails) . ". Eintrag wird als nicht verfügbar geladen, abhängige Funktionen sind deaktiviert.");
                    $unavailable = true;
                }

                if ($required && !empty($folderErrors)) {
                    $errorDetails = array_map(fn ($path, $error) => "{$path} ({$error})", array_keys($folderErrors), $folderErrors);
                    $this->logError("Erforderliche Zusatzordner nicht verfügbar für '{$name}' in '{$category}': " . implode(", ", $errorDetails) . ". Eintrag wird als nicht verfügbar geladen, abhängige Funktionen sind deaktiviert.");
                    $unavailable = true;
                }

                $parsed[$category][$name] = [
                    'path' => $unavailable ? null : $executablePath, // aufgelöster Pfad oder null
                    'required' => $required,
                    'description' => $executable['description'] ?? '',
                    'arguments' => $arguments,
                    'debugArguments' => $debugArguments,
                    'files2Check' => $files2Check,
                    'folders2Check' => $folders2Check,
                    'package' => $executable['package'] ?? null,
                    'installer' => $executable['installer'] ?? 'apt', // apt, pip, pipx, npm, brew, etc.
                ];
            }
        }

        return $parsed;
    }

    /**
     * Prüft, ob die Konfiguration dem ExecutableConfigType-Format entspricht.
     * Erfordert 'path' und verbietet plattformspezifische Pfade.
     *
     * @param array<string, mixed> $data
     */
    public static function matches(array $data): bool {
        if (empty($data)) {
            return false;
        }

        $hasValidExecutable = false;

        foreach ($data as $section) {
            if (!is_array($section)) {
                continue;
            }

            foreach ($section as $value) {
                if (!is_array($value)) {
                    return false;
                }

                if (!isset($value['path'])) {
                    return false; // `path` MUSS existieren
                }

                if (isset($value['windowsPath']) || isset($value['linuxPath'])) {
                    return false; // Kein `windowsPath` oder `linuxPath` erlaubt
                }

                $hasValidExecutable = true;
            }
        }

        return $hasValidExecutable;
    }

    /**
     * Validiert die Executable-Konfiguration.
     *
     * @param array<string, mixed> $data
     * @return list<string> Liste der gefundenen Validierungsfehler.
     */
    public function validate(array $data): array {
        $errors = [];

        foreach ($data as $category => $executables) {
            if (!is_array($executables)) {
                $errors[] = "Kategorie '{$category}' muss ein Array sein.";
                continue;
            }

            foreach ($executables as $name => $executable) {
                if (!is_array($executable)) {
                    $errors[] = "Executable '{$name}' in '{$category}' muss ein Array sein.";
                    continue;
                }

                $required = $this->normalizeBool($executable['required'] ?? false);
                $path = $this->getExecutablePath($executable);

                if ($path === null && $required) {
                    $errors[] = "Kein ausführbarer Pfad für '{$name}' in '{$category}'.";
                }

                // Prüfe open_basedir Beschränkung für gefundene Pfade
                if ($path !== null) {
                    $openBasedirError = $this->getOpenBasedirError($path);
                    if ($openBasedirError !== null) {
                        $errors[] = "Executable '{$name}' in '{$category}': {$openBasedirError}";
                    }
                }

                array_push($errors, ...$this->fieldErrors($category, $name, $executable));

                $files2Check = array_filter($this->getFiles2Check($executable), 'is_string');
                foreach ($files2Check as $file) {
                    $error = $this->getFileUsabilityError($file);
                    if ($error !== null) {
                        $errors[] = "Datei '{$file}' für '{$name}' in '{$category}': {$error}";
                    }
                }

                $folders2Check = array_filter($this->getFolders2Check($executable), 'is_string');
                foreach ($folders2Check as $folder) {
                    $error = $this->getFolderUsabilityError($folder);
                    if ($error !== null) {
                        $errors[] = "Ordner '{$folder}' für '{$name}' in '{$category}': {$error}";
                    }
                }

                // Validiere installer-Feld falls vorhanden
                if (isset($executable['installer'])) {
                    $installer = $executable['installer'];
                    if (!is_string($installer)) {
                        $errors[] = "Ungültiger 'installer' für '{$name}' in '{$category}' - muss ein String sein.";
                    } elseif (!isset(self::SUPPORTED_INSTALLERS[strtolower($installer)])) {
                        $supportedList = implode(', ', array_keys(self::SUPPORTED_INSTALLERS));
                        $errors[] = "Unbekannter 'installer' '{$installer}' für '{$name}' in '{$category}'. Unterstützt: {$supportedList}";
                    }
                }
            }
        }

        return $errors;
    }

    /**
     * Prüft die Form von Pfaden und Listen, auch der Felder für das jeweils andere System:
     * Eine Konfiguration wird oft nicht dort geschrieben, wo sie läuft.
     *
     * @param array<array-key, mixed> $executable
     * @return list<string>
     */
    private function fieldErrors(int|string $category, int|string $name, array $executable): array {
        $errors = [];

        foreach (['path', 'windowsPath', 'linuxPath'] as $field) {
            if (isset($executable[$field]) && !is_string($executable[$field])) {
                $errors[] = "Ungültiger '{$field}' für '{$name}' in '{$category}' - muss ein String sein.";
            }
        }

        foreach (self::LIST_FIELDS as $listField) {
            $isArgument = str_ends_with(strtolower($listField), 'arguments');
            foreach ([$listField, 'windows' . ucfirst($listField), 'linux' . ucfirst($listField)] as $field) {
                $list = $executable[$field] ?? [];
                if (!is_array($list)) {
                    $errors[] = "Ungültige '{$field}' für '{$name}' in '{$category}' - muss ein Array sein.";
                    continue;
                }

                foreach ($list as $index => $entry) {
                    if (!is_string($entry) && !($isArgument && (is_int($entry) || is_float($entry)))) {
                        $errors[] = "Ungültiger Eintrag an Index {$index} in '{$field}' für '{$name}' in '{$category}' - muss ein String sein.";
                    }
                }
            }
        }

        return $errors;
    }

    /**
     * Normalisiert boolsche Konfigwerte robust.
     * Fix für Fälle wie required="false" (String) => darf nicht truthy werden.
     */
    protected function normalizeBool(mixed $value, bool $default = false): bool {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value)) {
            return $value !== 0;
        }

        if (is_string($value)) {
            $b = filter_var(trim($value), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            return $b ?? $default;
        }

        return $default;
    }

    /**
     * Zusatzdatei ist ok, wenn:
     * - Symlink vorhanden ODER
     * - Datei existiert (und idealerweise lesbar)
     */
    protected function isUsableFile(string $path): bool {
        return $this->getFileUsabilityError($path) === null;
    }

    /**
     * Prüft eine Datei und gibt den Fehlergrund zurück, oder null wenn alles ok ist.
     */
    protected function getFileUsabilityError(string $path): ?string {
        if ($path === '') {
            return 'Pfad ist leer';
        }

        // Prüfe open_basedir Beschränkung
        $openBasedirError = $this->getOpenBasedirError($path);
        if ($openBasedirError !== null) {
            return $openBasedirError;
        }

        if (is_link($path)) {
            return null; // Symlink ist ok
        }

        if (!@file_exists($path)) {
            return 'existiert nicht';
        }

        if (!@is_readable($path)) {
            return 'existiert, aber kein Lesezugriff';
        }

        return null;
    }

    /**
     * Zusatzordner ist ok, wenn:
     * - Symlink vorhanden ODER
     * - Ordner existiert (und idealerweise lesbar)
     */
    protected function isUsableFolder(string $path): bool {
        return $this->getFolderUsabilityError($path) === null;
    }

    /**
     * Prüft einen Ordner und gibt den Fehlergrund zurück, oder null wenn alles ok ist.
     */
    protected function getFolderUsabilityError(string $path): ?string {
        if ($path === '') {
            return 'Pfad ist leer';
        }

        // Prüfe open_basedir Beschränkung
        $openBasedirError = $this->getOpenBasedirError($path);
        if ($openBasedirError !== null) {
            return $openBasedirError;
        }

        if (is_link($path)) {
            return null; // Symlink ist ok
        }

        if (!@file_exists($path)) {
            return 'existiert nicht';
        }

        if (!@is_dir($path)) {
            return 'ist keine Verzeichnis';
        }

        if (!@is_readable($path)) {
            return 'existiert, aber kein Lesezugriff';
        }

        return null;
    }

    /**
     * Prüft, ob alle erforderlichen Dateien existieren und zugänglich sind.
     * Gibt ein Array mit Fehlermeldungen zurück (leer wenn alles ok).
     *
     * @param array<mixed> $paths
     * @return array<array-key, string> Pfad => Fehlermeldung
     */
    protected function checkRequiredFilesWithErrors(array $paths): array {
        $errors = [];
        foreach (array_filter($paths, 'is_string') as $path) {
            $error = $this->getFileUsabilityError($path);
            if ($error !== null) {
                $errors[$path] = $error;
            }
        }
        return $errors;
    }

    /**
     * Prüft, ob alle erforderlichen Ordner existieren und zugänglich sind.
     * Gibt ein Array mit Fehlermeldungen zurück (leer wenn alles ok).
     *
     * @param array<mixed> $paths
     * @return array<array-key, string> Pfad => Fehlermeldung
     */
    protected function checkRequiredFoldersWithErrors(array $paths): array {
        $errors = [];
        foreach (array_filter($paths, 'is_string') as $path) {
            $error = $this->getFolderUsabilityError($path);
            if ($error !== null) {
                $errors[$path] = $error;
            }
        }
        return $errors;
    }

    /**
     * Prüft, ob alle erforderlichen Dateien existieren und zugänglich sind.
     *
     * @param array<mixed> $paths
     */
    protected function checkRequiredFiles(array $paths): bool {
        return empty($this->checkRequiredFilesWithErrors($paths));
    }

    /**
     * Prüft, ob alle erforderlichen Ordner existieren und zugänglich sind.
     *
     * @param array<mixed> $paths
     */
    protected function checkRequiredFolders(array $paths): bool {
        return empty($this->checkRequiredFoldersWithErrors($paths));
    }

    /**
     * Prüft, ob eine Datei existiert und ausführbar ist.
     */
    protected function isExecutable(?string $path): bool {
        if (empty($path)) {
            return false;
        } elseif ($path === basename($path)) {
            return $this->isCommandExecutableCrossPlatform($path);
        }

        // Prüfe open_basedir Beschränkung
        if (!$this->isPathWithinOpenBasedir($path)) {
            return false;
        }

        // Windows: `is_executable()` ist unzuverlässig, daher nur `file_exists()` prüfen
        return $this->isWindows ? @file_exists($path) : (@file_exists($path) && @is_executable($path));
    }

    /**
     * Plattformunabhängige Prüfung, ob ein Befehl ausführbar ist.
     *
     * Erst ohne Prozess über PATH; findet PHP ihn dort nicht (etwa weil
     * open_basedir die PATH-Verzeichnisse verbirgt), fragt which bzw. where -
     * ohne Shell und mit Zeitgrenze, deren Suche unterliegt open_basedir nicht.
     */
    protected function isCommandExecutableCrossPlatform(string $command): bool {
        if ($this->resolveFromPath($command) !== null) {
            return true;
        }

        return $this->lookupCommand($command) !== [];
    }

    /**
     * Fragt which (Unix) bzw. where (Windows) nach einem Befehl: Programm und
     * Name als Argumentliste ohne Shell, Abbruch nach LOOKUP_TIMEOUT.
     *
     * @return list<string> Gefundene Pfade (leer, wenn nichts gefunden wurde oder
     *                      keine Prozesse gestartet werden dürfen).
     */
    protected function lookupCommand(string $command): array {
        if (!$this->canUseProcOpen()) {
            return [];
        }

        $result = ProcessHelper::run([$this->isWindows ? 'where' : 'which', $command], self::LOOKUP_TIMEOUT);
        if ($result === null || $result['exitCode'] !== 0) {
            return [];
        }

        $lines = preg_split('/\R/', $result['output']) ?: [];

        return array_values(array_filter(array_map('trim', $lines), static fn (string $line): bool => $line !== ''));
    }

    /**
     * Ermittelt den vollständigen Pfad einer ausführbaren Datei.
     *
     * @param array<string, mixed> $executable
     */
    protected function getExecutablePath(array $executable): ?string {
        $path = $executable['path'] ?? null;
        if (!is_string($path)) {
            return null;
        }

        $path = trim($path);
        if ($path === '') {
            return null;
        }

        if ($this->isExecutable($path)) {
            return $path;
        }

        return $this->findExecutablePath($path);
    }

    /**
     * Gibt ein Array-Feld aus dem Executable zurück, oder ein leeres Array.
     *
     * @param array<string, mixed> $executable
     * @return array<mixed>
     */
    protected function getArrayField(array $executable, string $field): array {
        return isset($executable[$field]) && is_array($executable[$field]) ? $executable[$field] : [];
    }

    /**
     * Gibt die Liste der zu prüfenden Zusatzdateien zurück.
     *
     * @param array<string, mixed> $executable
     * @return array<mixed>
     */
    protected function getFiles2Check(array $executable): array {
        return $this->getArrayField($executable, 'files2Check');
    }

    /**
     * Gibt die Liste der zu prüfenden Zusatzordner zurück.
     *
     * @param array<string, mixed> $executable
     * @return array<mixed>
     */
    protected function getFolders2Check(array $executable): array {
        return $this->getArrayField($executable, 'folders2Check');
    }

    /**
     * Gibt die Argumente für das ausführbare Programm zurück.
     *
     * @param array<string, mixed> $executable
     * @return array<mixed>
     */
    protected function getArguments(array $executable): array {
        return $this->getArrayField($executable, 'arguments');
    }

    /**
     * Gibt die Debug-Argumente für das ausführbare Programm zurück.
     *
     * @param array<string, mixed> $executable
     * @return array<mixed>
     */
    protected function getDebugArguments(array $executable): array {
        return $this->getArrayField($executable, 'debugArguments');
    }

    /**
     * Prüft ob proc_open nutzbar ist (shared hosting / hardened php.ini) - darüber
     * laufen which/where ohne Shell.
     */
    protected function canUseProcOpen(): bool {
        return ProcessHelper::canStartProcesses();
    }

    /**
     * Prüft ob exec nutzbar ist (shared hosting / hardened php.ini).
     * Ergebnis wird gecacht für bessere Performance.
     *
     * @deprecated Seit 0.5.11 ungenutzt: which/where laufen über proc_open ohne Shell ({@see canUseProcOpen()}).
     */
    protected function canUseExec(): bool {
        if (self::$canUseExecCache !== null) {
            return self::$canUseExecCache;
        }

        if (!function_exists('exec')) {
            return self::$canUseExecCache = false;
        }

        $disabled = (string) ini_get('disable_functions');
        if ($disabled === '') {
            return self::$canUseExecCache = true;
        }

        $disabledList = array_map('trim', explode(',', strtolower($disabled)));
        return self::$canUseExecCache = !in_array('exec', $disabledList, true);
    }

    /**
     * Prüft ob shell_exec nutzbar ist (shared hosting / hardened php.ini).
     * Ergebnis wird gecacht für bessere Performance.
     *
     * @deprecated Seit 0.5.11 ungenutzt: das Toolkit startet keine Shell mehr ({@see canUseProcOpen()}).
     */
    protected function canUseShellExec(): bool {
        if (self::$canUseShellExecCache !== null) {
            return self::$canUseShellExecCache;
        }

        if (!function_exists('shell_exec')) {
            return self::$canUseShellExecCache = false;
        }

        $disabled = (string) ini_get('disable_functions');
        if ($disabled === '') {
            return self::$canUseShellExecCache = true;
        }

        $disabledList = array_map('trim', explode(',', strtolower($disabled)));
        return self::$canUseShellExecCache = !in_array('shell_exec', $disabledList, true);
    }

    /**
     * Prüft, ob open_basedir aktiv ist.
     * Ergebnis wird gecacht für bessere Performance.
     */
    protected function isOpenBasedirActive(): bool {
        return !empty($this->getOpenBasedirPaths());
    }

    /**
     * Gibt die konfigurierten open_basedir Pfade zurück.
     * Ergebnis wird gecacht für bessere Performance.
     *
     * @return list<string> Leeres Array wenn open_basedir nicht aktiv ist.
     */
    protected function getOpenBasedirPaths(): array {
        if (self::$openBasedirPathsCache !== null) {
            return self::$openBasedirPathsCache;
        }

        $openBasedir = (string) ini_get('open_basedir');
        if ($openBasedir === '') {
            return self::$openBasedirPathsCache = [];
        }

        $separator = $this->isWindows ? ';' : ':';
        $paths = array_filter(array_map('trim', explode($separator, $openBasedir)));

        // Normalisiere Pfade für konsistenten Vergleich
        $normalizedPaths = [];
        foreach ($paths as $path) {
            $realPath = @realpath($path);
            if ($realPath !== false) {
                $normalizedPaths[] = $realPath;
            } else {
                // Behalte den Original-Pfad falls realpath fehlschlägt
                $normalizedPaths[] = rtrim($path, DIRECTORY_SEPARATOR);
            }
        }

        return self::$openBasedirPathsCache = $normalizedPaths;
    }

    /**
     * Prüft, ob ein Pfad innerhalb der open_basedir Beschränkungen liegt.
     *
     * @param string $path Der zu prüfende Pfad.
     * @return bool True wenn der Pfad erlaubt ist oder open_basedir nicht aktiv ist.
     */
    protected function isPathWithinOpenBasedir(string $path): bool {
        $allowedPaths = $this->getOpenBasedirPaths();

        // Keine Einschränkung aktiv
        if (empty($allowedPaths)) {
            return true;
        }

        // Normalisiere den zu prüfenden Pfad
        $realPath = @realpath($path);
        if ($realPath === false) {
            // Datei existiert nicht, prüfe ob Parent-Verzeichnis erlaubt ist
            $parentDir = dirname($path);
            $realPath = @realpath($parentDir);
            if ($realPath === false) {
                return false;
            }
        }

        // Prüfe ob der Pfad innerhalb eines erlaubten Verzeichnisses liegt
        foreach ($allowedPaths as $allowedPath) {
            if ($this->isWindows) {
                // Windows: Case-insensitiver Vergleich
                if (stripos($realPath, $allowedPath) === 0) {
                    // Stelle sicher, dass es ein echtes Unterverzeichnis ist
                    $nextChar = substr($realPath, strlen($allowedPath), 1);
                    if ($nextChar === '' || $nextChar === DIRECTORY_SEPARATOR || $nextChar === '/') {
                        return true;
                    }
                }
            } else {
                // Linux/Unix: Case-sensitiver Vergleich
                if (strpos($realPath, $allowedPath) === 0) {
                    $nextChar = substr($realPath, strlen($allowedPath), 1);
                    if ($nextChar === '' || $nextChar === '/') {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Gibt einen Fehler zurück, wenn ein Pfad durch open_basedir eingeschränkt ist.
     *
     * @param string $path Der zu prüfende Pfad.
     * @return string|null Fehlermeldung oder null wenn der Pfad erlaubt ist.
     */
    protected function getOpenBasedirError(string $path): ?string {
        if (!$this->isPathWithinOpenBasedir($path)) {
            return 'liegt außerhalb der open_basedir Beschränkung';
        }
        return null;
    }

    /**
     * Sucht eine ausführbare Datei im `PATH`.
     * - Erst ohne Prozess (PATH manuell), damit es auch ohne proc_open funktioniert
     * - Danach optional which/where (ohne Shell, mit Zeitgrenze)
     * - Windows: optional Common-Path Search
     */
    protected function findExecutablePath(?string $command): ?string {
        if (empty($command)) {
            return null;
        }

        // Prüfen auf absolute UNIX- oder Windows-Pfade
        $isAbsoluteUnixPath = (bool) preg_match('/^\//', $command);
        $isAbsoluteWindowsPath = (bool) preg_match('/^(?:[A-Za-z]:[\\\\\/]|[\\\\]{2,}[^\\\\]+[\\\\][^\\\\]+)/', $command);

        if ($isAbsoluteUnixPath || $isAbsoluteWindowsPath) {
            // Außerhalb von open_basedir ist keine Datei-Probe möglich; die
            // Ausführung läuft aber über die Shell, die open_basedir nicht
            // unterliegt — konfigurierten Pfaden daher vertrauen statt verwerfen.
            if (!$this->isPathWithinOpenBasedir($command)) {
                return $command;
            }
            return @file_exists($command) ? $command : null;
        }

        // 1) PATH-Suche ohne exec (entscheidend für deinen Fall "file" auf Linux)
        $resolved = $this->resolveFromPath($command);
        if ($resolved !== null) {
            return $resolved;
        }

        // 2) Fallback über which/where (ohne Shell, mit Zeitgrenze; wenn proc_open erlaubt)
        if ($this->canUseProcOpen()) {
            // Falls mehrere Treffer, teste nur die ersten 3
            $pathsToTest = array_slice($this->lookupCommand($command), 0, 3);
            foreach ($pathsToTest as $line) {
                // which/where hat Existenz + Ausführbarkeit bereits geprüft.
                // Liegt der Treffer außerhalb von open_basedir, ist keine
                // PHP-seitige Datei-Probe möglich — der Shell-Ausführung steht
                // open_basedir aber nicht im Weg: dem Treffer vertrauen.
                if (!$this->isPathWithinOpenBasedir($line)) {
                    return $line;
                }

                if (@file_exists($line)) {
                    if ($this->isKnownSafeExecutable($line)) {
                        return $line;
                    }
                    if ($this->quickTestExecutability($line)) {
                        return $line;
                    }
                }
            }
        }

        // 3) Plattform-spezifische Fallback-Suche in Standard-Verzeichnissen
        if ($this->isWindows) {
            $foundPath = $this->searchInCommonDirectories($command);
            if ($foundPath !== null) {
                return $foundPath;
            }
        } else {
            // Linux/Unix: Suche in typischen Standardpfaden
            $foundPath = $this->searchInLinuxDirectories($command);
            if ($foundPath !== null) {
                return $foundPath;
            }
        }

        return null;
    }

    /**
     * Sucht eine ausführbare Datei in klassischen Linux/Unix-Verzeichnissen.
     */
    protected function searchInLinuxDirectories(string $command): ?string {
        if ($this->isWindows) {
            return null;
        }

        $standardPaths = [
            '/usr/bin',
            '/usr/local/bin',
            '/bin',
            '/usr/sbin',
            '/sbin',
            '/opt/bin',
            '/snap/bin',
        ];

        // HOME-basierte Pfade nur ergänzen, wenn HOME tatsächlich gesetzt ist,
        // sonst würden ungültige Pfade wie "/.local/bin" entstehen.
        $home = getenv('HOME');
        if (is_string($home) && $home !== '') {
            $standardPaths[] = $home . '/.local/bin';
            $standardPaths[] = $home . '/bin';
        }

        foreach ($standardPaths as $dir) {
            // open_basedir VOR dem Dateisystemzugriff prüfen: is_dir() auf einem
            // verbotenen Pfad löst selbst die open_basedir-Warnung aus.
            if (!$this->isPathWithinOpenBasedir($dir)) {
                continue;
            }

            if (!@is_dir($dir)) {
                continue;
            }

            $candidate = rtrim($dir, '/') . '/' . $command;
            if (@file_exists($candidate) && @is_executable($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Plattformneutrale PATH-Auflösung ohne exec().
     */
    protected function resolveFromPath(string $command): ?string {
        $pathEnv = getenv('PATH') ?: '';
        if ($pathEnv === '') {
            return null;
        }

        $dirs = array_values(array_filter(array_map('trim', explode(PATH_SEPARATOR, $pathEnv))));
        if ($dirs === []) {
            return null;
        }

        // Windows: PATHEXT berücksichtigen
        $extensions = [''];
        if ($this->isWindows) {
            $pathext = getenv('PATHEXT') ?: '.EXE;.BAT;.CMD;.COM';
            // array_filter entfernt leere Einträge; den "ohne Endung"-Fall ergänzen wir explizit.
            $extensions = array_values(array_filter(array_map('trim', explode(';', $pathext))));
            $extensions[] = '';
        }

        foreach ($dirs as $dir) {
            // Prüfe open_basedir Beschränkung
            if (!$this->isPathWithinOpenBasedir($dir)) {
                continue;
            }

            foreach ($extensions as $ext) {
                $candidate = rtrim($dir, "\\/") . DIRECTORY_SEPARATOR . $command . $ext;
                if (@file_exists($candidate)) {
                    if ($this->isWindows || @is_executable($candidate)) {
                        return $candidate;
                    }
                }
            }
        }

        return null;
    }

    /**
     * Prüft ob es sich um ein bekanntes, sicheres Executable handelt.
     * Verwendet Hash-Lookup für O(1) Performance.
     */
    protected function isKnownSafeExecutable(string $path): bool {
        $filename = strtolower(basename($path));
        return isset(self::KNOWN_SAFE_EXECUTABLES[$filename]);
    }

    /**
     * Schnelle Ausführbarkeits-Prüfung ohne tatsächliche Ausführung.
     */
    protected function quickTestExecutability(string $path): bool {
        if (!$this->isPathWithinOpenBasedir($path) || !@file_exists($path)) {
            return false;
        }

        if ($this->isWindows) {
            $guiPrograms = ['notepad.exe', 'calc.exe', 'mspaint.exe', 'wordpad.exe'];
            $fileName = strtolower(basename($path));

            if (in_array($fileName, $guiPrograms, true)) {
                return pathinfo($path, PATHINFO_EXTENSION) === 'exe';
            }

            return pathinfo($path, PATHINFO_EXTENSION) === 'exe' && @filesize($path) > 0;
        }

        return @is_executable($path);
    }

    /**
     * Sucht eine ausführbare Datei in klassischen Windows-Ordnern.
     * Erweiterte gezielte Suche nach typischen Installationsmustern.
     */
    protected function searchInCommonDirectories(string $command): ?string {
        if (!$this->isWindows) {
            return null;
        }

        $baseCommand = preg_replace('/\.exe$/i', '', $command) ?? $command;

        $directPaths = [
            'C:\Windows\System32\\' . $baseCommand . '.exe',
            'C:\Windows\\' . $baseCommand . '.exe',
            'C:\Program Files\\' . $baseCommand . '\\' . $baseCommand . '.exe',
            'C:\Program Files (x86)\\' . $baseCommand . '\\' . $baseCommand . '.exe',
        ];

        foreach ($directPaths as $possiblePath) {
            // Prüfe open_basedir Beschränkung
            if (!$this->isPathWithinOpenBasedir($possiblePath)) {
                continue;
            }

            if (@file_exists($possiblePath)) {
                return $possiblePath;
            }
        }

        return $this->searchInProgramFiles($baseCommand);
    }

    /**
     * Sucht gezielt in Program Files nach Ordnern, die den Programmnamen enthalten.
     */
    protected function searchInProgramFiles(string $baseCommand): ?string {
        $programDirs = [
            'C:\Program Files',
            'C:\Program Files (x86)',
        ];

        foreach ($programDirs as $programDir) {
            // open_basedir VOR dem Dateisystemzugriff prüfen (siehe searchInLinuxDirectories)
            if (!$this->isPathWithinOpenBasedir($programDir)) {
                continue;
            }

            if (!@is_dir($programDir)) {
                continue;
            }

            try {
                $iterator = new DirectoryIterator($programDir);
                foreach ($iterator as $dirInfo) {
                    if ($dirInfo->isDot() || !$dirInfo->isDir()) {
                        continue;
                    }

                    $folderName = $dirInfo->getFilename();
                    $folderPath = $dirInfo->getPathname();

                    if (stripos($folderName, $baseCommand) !== false) {
                        $result = $this->searchInProgramFolder($folderPath, $baseCommand);
                        if ($result !== null) {
                            return $result;
                        }
                    }
                }
            } catch (UnexpectedValueException) {
                continue;
            }
        }

        return null;
    }

    /**
     * Sucht in einem spezifischen Programm-Ordner nach der ausführbaren Datei.
     */
    protected function searchInProgramFolder(string $programPath, string $baseCommand): ?string {
        $subDirs = [
            '',
            'bin',
            'tools',
            'exe',
            'app',
        ];

        foreach ($subDirs as $subDir) {
            $searchPath = $subDir === '' ? $programPath : $programPath . DIRECTORY_SEPARATOR . $subDir;

            if (!@is_dir($searchPath)) {
                continue;
            }

            $possibleFiles = [
                $searchPath . DIRECTORY_SEPARATOR . $baseCommand . '.exe',
                $searchPath . DIRECTORY_SEPARATOR . $baseCommand . '.cmd',
                $searchPath . DIRECTORY_SEPARATOR . $baseCommand . '.bat',
            ];

            foreach ($possibleFiles as $possiblePath) {
                if (@file_exists($possiblePath)) {
                    return $possiblePath;
                }
            }
        }

        return null;
    }
}
