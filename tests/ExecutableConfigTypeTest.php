<?php

declare(strict_types=1);

namespace Tests;

use ConfigToolkit\ConfigTypes\{CrossPlatformExecutableConfigType, ExecutableConfigType};
use ERRORToolkit\LoggerRegistry;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\{AbstractLogger, LogLevel};
use Stringable;

/**
 * Erweiterte Tests für ExecutableConfigType mit Fokus auf die neuen Funktionalitäten:
 * - Ausführbarkeits-Tests
 * - Suche in klassischen Windows-Ordnern
 * - Rekursive Unterordner-Suche
 */
class ExecutableConfigTypeTest extends TestCase {
    private ExecutableConfigType $configType;
    private bool $isWindows;

    protected function setUp(): void {
        $this->configType = new ExecutableConfigType;
        $this->isWindows = strtolower(PHP_OS_FAMILY) === 'windows';
    }

    /**
     * Testet die grundlegende Funktionalität der matches() Methode
     */
    public function test_matches(): void {
        $validData = [
            'shellExecutables' => [
                'test' => [
                    'path' => 'test.exe',
                    'required' => true,
                ],
            ],
        ];

        $invalidDataNoPath = [
            'shellExecutables' => [
                'test' => [
                    'required' => true,
                ],
            ],
        ];

        $invalidDataWithPlatformPath = [
            'shellExecutables' => [
                'test' => [
                    'path' => 'test.exe',
                    'windowsPath' => 'test_win.exe',
                ],
            ],
        ];

        $this->assertTrue(ExecutableConfigType::matches($validData));
        $this->assertFalse(ExecutableConfigType::matches($invalidDataNoPath));
        $this->assertFalse(ExecutableConfigType::matches($invalidDataWithPlatformPath));
        $this->assertFalse(ExecutableConfigType::matches([]));
    }

    /**
     * Testet die parse() Methode mit gültigen Daten
     */
    public function test_parse_valid_data(): void {
        $data = [
            'tools' => [
                'ping' => [
                    'path' => 'ping',
                    'required' => true,
                    'description' => 'Network ping tool',
                    'arguments' => ['-c', '1'],
                    'debugArguments' => ['-c', '1', '-v'],
                ],
            ],
        ];

        $result = $this->configType->parse($data);

        $this->assertArrayHasKey('tools', $result);
        $this->assertArrayHasKey('ping', $result['tools']);

        $ping = $result['tools']['ping'];
        $this->assertNotNull($ping['path']); // Sollte einen Pfad finden
        $this->assertTrue($ping['required']);
        $this->assertSame('Network ping tool', $ping['description']);
        $this->assertSame(['-c', '1'], $ping['arguments']);
        $this->assertSame(['-c', '1', '-v'], $ping['debugArguments']);
    }

    /**
     * Ein fehlendes required Executable wird als nicht verfügbar geladen (path => null)
     * statt eine Exception zu werfen.
     */
    public function test_parse_marks_missing_required_executable_as_unavailable(): void {
        $data = [
            'tools' => [
                'nonexistent' => [
                    'path' => 'this-does-not-exist-anywhere-on-this-system-really',
                    'required' => true,
                ],
            ],
        ];

        $result = $this->configType->parse($data);

        $this->assertArrayHasKey('nonexistent', $result['tools']);
        $this->assertNull($result['tools']['nonexistent']['path']);
        $this->assertTrue($result['tools']['nonexistent']['required']);
    }

    /**
     * Ein einzelnes unbrauchbares required Executable darf die übrigen Einträge derselben
     * Konfiguration nicht mitreißen (sonst verwirft der ConfigLoader die komplette Datei).
     */
    public function test_parse_keeps_other_executables_when_required_one_is_missing(): void {
        $data = [
            'tools' => [
                'ping' => [
                    'path' => 'ping',
                    'required' => true,
                ],
                'nonexistent' => [
                    'path' => 'this-does-not-exist-anywhere-on-this-system-really',
                    'required' => true,
                ],
            ],
        ];

        $result = $this->configType->parse($data);

        $this->assertNotNull($result['tools']['ping']['path']);
        $this->assertNull($result['tools']['nonexistent']['path']);
    }

    /**
     * Testet die validate() Methode
     */
    public function test_validate(): void {
        $validData = [
            'tools' => [
                'ping' => [
                    'path' => 'ping',
                    'required' => true,
                    'arguments' => ['-c', '1'],
                ],
            ],
        ];

        $invalidData = [
            'tools' => [
                'test' => [
                    'path' => 'nonexistent-executable-test',
                    'required' => true,
                    'arguments' => 'invalid-not-array',
                ],
            ],
        ];

        $validErrors = $this->configType->validate($validData);
        $invalidErrors = $this->configType->validate($invalidData);

        $this->assertEmpty($validErrors);
        $this->assertNotEmpty($invalidErrors);

        // Prüfe spezifische Fehlermeldungen
        $errorString = implode(' ', $invalidErrors);
        $this->assertStringContainsString("muss ein Array sein", $errorString);
    }

    /**
     * Testet die files2Check Funktionalität
     */
    public function test_files2_check(): void {
        // Erstelle temporäre Testdateien
        $tempFile1 = tempnam(sys_get_temp_dir(), 'test_file_1_');
        $tempFile2 = tempnam(sys_get_temp_dir(), 'test_file_2_');

        $data = [
            'tools' => [
                'testTool' => [
                    'path' => 'ping', // Verwende ein existierendes Tool
                    'required' => false,
                    'files2Check' => [$tempFile1, $tempFile2],
                ],
            ],
        ];

        $result = $this->configType->parse($data);
        $this->assertNotNull($result['tools']['testTool']['path']);

        // Test mit fehlender Datei
        unlink($tempFile1);
        $dataWithMissingFile = [
            'tools' => [
                'testTool' => [
                    'path' => 'ping',
                    'required' => true,
                    'files2Check' => [$tempFile1, $tempFile2],
                ],
            ],
        ];

        // Fehlende Zusatzdatei bei required => Eintrag wird als nicht verfügbar geladen
        $resultWithMissingFile = $this->configType->parse($dataWithMissingFile);
        $this->assertNull($resultWithMissingFile['tools']['testTool']['path']);

        // Aufräumen
        if (file_exists($tempFile2)) {
            unlink($tempFile2);
        }
    }

    /**
     * Testet die Pfadauflösung für absolute Pfade
     */
    public function test_absolute_path_resolution(): void {
        if ($this->isWindows) {
            $absolutePath = 'C:\Windows\System32\ping.exe';
            if (file_exists($absolutePath)) {
                $data = [
                    'tools' => [
                        'ping' => [
                            'path' => $absolutePath,
                            'required' => true,
                        ],
                    ],
                ];

                $result = $this->configType->parse($data);
                $this->assertSame($absolutePath, $result['tools']['ping']['path']);
            }
        } else {
            $absolutePath = '/usr/bin/ping';
            if (file_exists($absolutePath)) {
                $data = [
                    'tools' => [
                        'ping' => [
                            'path' => $absolutePath,
                            'required' => true,
                        ],
                    ],
                ];

                $result = $this->configType->parse($data);
                $this->assertSame($absolutePath, $result['tools']['ping']['path']);
            }
        }
    }

    /**
     * Testet die Ausführbarkeits-Prüfung indirekt über die Haupt-API
     */
    public function test_executability_test(): void {
        // Teste indirekt über findExecutablePath - das ist sicherer als direkte Reflection
        $reflection = new \ReflectionClass($this->configType);
        $findMethod = $reflection->getMethod('findExecutablePath');

        if ($this->isWindows) {
            // Teste mit cmd - sollte gefunden und als ausführbar erkannt werden
            $result = $findMethod->invoke($this->configType, 'cmd');
            if ($result !== null) {
                $this->assertFileExists($result, 'Gefundene cmd.exe sollte existieren');
                $this->assertStringContainsString('cmd', strtolower($result));
            }

            // Teste mit nicht-existierendem Befehl
            $result = $findMethod->invoke($this->configType, 'non-existent-command-xyz-12345');
            $this->assertNull($result, 'Nicht-existierender Befehl sollte null zurückgeben');
        } else {
            // Unix/Linux Test
            $result = $findMethod->invoke($this->configType, 'ping');
            if ($result !== null) {
                $this->assertFileExists($result);
                $this->assertStringContainsString('ping', strtolower($result));
            }
        }
    }

    /**
     * Testet die Suche in Unterordnern
     */
    public function test_optimized_performance(): void {
        $start = microtime(true);

        // Teste über die öffentliche getExecutablePath Methode
        $testConfig = ['path' => 'cmd'];
        $result = null;

        // Verwende Reflection nur für getExecutablePath (weniger problematisch)
        $reflection = new \ReflectionClass($this->configType);
        $getPathMethod = $reflection->getMethod('getExecutablePath');

        if ($getPathMethod->isPublic() || method_exists($this->configType, 'findExecutablePath')) {
            $result = $getPathMethod->invoke($this->configType, $testConfig);
        }

        $duration = microtime(true) - $start;

        // Performance-Check: Sollte unter 2 Sekunden dauern
        $this->assertLessThan(2.0, $duration, 'Executable-Suche sollte unter 2 Sekunden dauern');

        if ($this->isWindows && $result !== null) {
            $this->assertStringContainsString('cmd', strtolower($result));
        }
    }

    /**
     * Testet die gezielte Suche nach Programmen indirekt über die Haupt-API
     */
    #[Group('windows')]
    public function test_targeted_program_files_search(): void {
        if (!$this->isWindows) {
            $this->markTestSkipped('Dieser Test läuft nur unter Windows');
        }

        // Teste über eine vollständige Konfiguration statt direkter Methodenaufrufe
        $testData = [
            'tools' => [
                'testTool' => [
                    'path' => 'qpdf',  // Hypothetisches Tool
                    'required' => false,
                ],
            ],
        ];

        // Parse und validiere die Konfiguration
        $parsedConfig = $this->configType->parse($testData);
        $this->assertIsArray($parsedConfig);

        // Validiere die Konfiguration - sollte keine Fehler für fehlende Tools geben
        // da wir eine intelligente Suche implementiert haben
        $errors = $this->configType->validate($testData);

        // Der Test ist erfolgreich wenn entweder:
        // 1. Keine Fehler (Tool gefunden)
        // 2. Erwartbare Fehler für nicht installiertes Tool
        $this->assertIsArray($errors, 'Validation sollte immer ein Array zurückgeben');

        // Mindestens sollten wir keine kritischen Systemfehler haben
        foreach ($errors as $error) {
            $this->assertIsString($error);
            // Sollte keine PHP-Fehler oder Exceptions enthalten
            $this->assertStringNotContainsString('Fatal error', $error);
            $this->assertStringNotContainsString('Exception', $error);
        }
    }

    /**
     * Testet die Argumentverarbeitung
     */
    public function test_argument_processing(): void {
        $data = [
            'tools' => [
                'test' => [
                    'path' => 'ping',
                    'required' => false,
                    'arguments' => ['-t', '-n', '1'],
                    'debugArguments' => ['-t', '-n', '1', '-v'],
                ],
            ],
        ];

        $result = $this->configType->parse($data);

        $this->assertSame(['-t', '-n', '1'], $result['tools']['test']['arguments']);
        $this->assertSame(['-t', '-n', '1', '-v'], $result['tools']['test']['debugArguments']);
    }

    /**
     * Testet die Behandlung leerer oder null-Werte
     */
    public function test_empty_value_handling(): void {
        $data = [
            'tools' => [
                'test1' => [
                    'path' => '',
                    'required' => false,
                ],
                'test2' => [
                    'path' => null,
                    'required' => false,
                ],
            ],
        ];

        $result = $this->configType->parse($data);

        $this->assertNull($result['tools']['test1']['path']);
        $this->assertNull($result['tools']['test2']['path']);
    }

    /**
     * Testet die Beschreibungsfelder
     */
    public function test_description_fields(): void {
        $data = [
            'tools' => [
                'test_with_description' => [
                    'path' => 'ping',
                    'required' => false,
                    'description' => 'Test tool with description',
                ],
                'test_without_description' => [
                    'path' => 'ping',
                    'required' => false,
                ],
            ],
        ];

        $result = $this->configType->parse($data);

        $this->assertSame('Test tool with description', $result['tools']['test_with_description']['description']);
        $this->assertSame('', $result['tools']['test_without_description']['description']);
    }

    /**
     * Testet das installer-Feld für verschiedene Paketmanager
     */
    public function test_installer_field(): void {
        $data = [
            'pythonTools' => [
                'pdf2docx' => [
                    'path' => 'pdf2docx',
                    'required' => false,
                    'description' => 'PDF zu DOCX Konverter',
                    'package' => 'pdf2docx',
                    'installer' => 'pipx',
                ],
                'black' => [
                    'path' => 'black',
                    'required' => false,
                    'package' => 'black',
                    'installer' => 'pip',
                ],
            ],
            'npmTools' => [
                'prettier' => [
                    'path' => 'prettier',
                    'required' => false,
                    'package' => 'prettier',
                    'installer' => 'npm',
                ],
            ],
            'systemTools' => [
                'ping' => [
                    'path' => 'ping',
                    'required' => false,
                    'package' => 'iputils-ping',
                    'installer' => 'apt',
                ],
            ],
        ];

        $result = $this->configType->parse($data);

        // Prüfe dass installer korrekt geparst wird
        $this->assertSame('pipx', $result['pythonTools']['pdf2docx']['installer']);
        $this->assertSame('pip', $result['pythonTools']['black']['installer']);
        $this->assertSame('npm', $result['npmTools']['prettier']['installer']);
        $this->assertSame('apt', $result['systemTools']['ping']['installer']);
    }

    /**
     * Testet den Standard-Installer (apt) wenn keiner angegeben ist
     */
    public function test_default_installer(): void {
        $data = [
            'tools' => [
                'ping' => [
                    'path' => 'ping',
                    'required' => false,
                    'package' => 'iputils-ping',
                    // kein installer angegeben
                ],
            ],
        ];

        $result = $this->configType->parse($data);

        // Standard sollte 'apt' sein
        $this->assertSame('apt', $result['tools']['ping']['installer']);
    }

    /**
     * Testet die Validierung von ungültigen Installer-Werten
     */
    public function test_invalid_installer_validation(): void {
        $data = [
            'tools' => [
                'test' => [
                    'path' => 'ping',
                    'required' => false,
                    'installer' => 'invalid-installer-xyz',
                ],
            ],
        ];

        $errors = $this->configType->validate($data);

        $this->assertNotEmpty($errors);
        $errorString = implode(' ', $errors);
        $this->assertStringContainsString("Unbekannter 'installer'", $errorString);
    }

    /**
     * Testet die Validierung von nicht-String Installer-Werten
     */
    public function test_non_string_installer_validation(): void {
        $data = [
            'tools' => [
                'test' => [
                    'path' => 'ping',
                    'required' => false,
                    'installer' => ['apt', 'pip'], // Array statt String
                ],
            ],
        ];

        $errors = $this->configType->validate($data);

        $this->assertNotEmpty($errors);
        $errorString = implode(' ', $errors);
        $this->assertStringContainsString("muss ein String sein", $errorString);
    }

    /**
     * Testet alle unterstützten Installer
     */
    public function test_all_supported_installers(): void {
        $supportedInstallers = [
            'apt',
            'apt-get',
            'dnf',
            'yum',
            'pacman',
            'zypper',
            'brew',
            'pip',
            'pip3',
            'pipx',
            'npm',
            'yarn',
            'composer',
            'gem',
            'cargo',
            'go',
            'snap',
            'flatpak',
            'winget',
            'choco',
            'scoop',
            'manual',
        ];

        foreach ($supportedInstallers as $installer) {
            $data = [
                'tools' => [
                    'test' => [
                        'path' => 'ping',
                        'required' => false,
                        'installer' => $installer,
                    ],
                ],
            ];

            $errors = $this->configType->validate($data);

            // Filtere Fehler die nichts mit dem Installer zu tun haben
            $installerErrors = array_filter($errors, fn ($e) => str_contains($e, 'installer'));
            $this->assertEmpty($installerErrors, "Installer '{$installer}' sollte valide sein");

            $result = $this->configType->parse($data);
            $this->assertSame($installer, $result['tools']['test']['installer']);
        }
    }

    /**
     * Regression: isPathWithinOpenBasedir() darf unter aktivem open_basedir keine
     * Warnung auslösen — realpath() auf einem verbotenen Pfad warnt selbst, und
     * Laravel-artige Error-Handler machen daraus eine ErrorException. Da sich
     * open_basedir nicht im laufenden Prozess setzen lässt, läuft die Probe als
     * Subprozess mit -d open_basedir.
     */
    public function test_is_path_within_open_basedir_triggers_no_warning_under_open_basedir(): void {
        if ($this->isWindows) {
            $this->markTestSkipped('open_basedir-Szenario wird nur unter Linux/Unix getestet.');
        }

        $repoRoot = dirname(__DIR__);
        $script = __DIR__ . '/scripts/open_basedir_probe.php';

        $cmd = sprintf(
            '%s -d open_basedir=%s -d error_reporting=%d %s 2>&1',
            escapeshellarg(PHP_BINARY),
            escapeshellarg($repoRoot),
            E_ALL,
            escapeshellarg($script)
        );

        exec($cmd, $output, $exitCode);
        $joined = implode("\n", $output);

        $this->assertSame(0, $exitCode, 'Probe-Skript abgebrochen: ' . $joined);
        $this->assertStringContainsString("'disallowed' => false", $joined);
        $this->assertStringContainsString("'allowed' => true", $joined);
        // which-Treffer und konfigurierte absolute Pfade außerhalb von
        // open_basedir werden durchgereicht (Shell-Ausführung unterliegt
        // open_basedir nicht) statt verworfen.
        $this->assertStringContainsString("'find_relative' => '/", $joined);
        $this->assertStringContainsString("'find_absolute' => '/usr/bin/sh'", $joined);
        $this->assertStringContainsString("'parse_ok' => true", $joined);
    }

    /**
     * Elemente der Argumentlisten und die Felder beider Plattformen: Ein verschachteltes Array
     * erreichte das Programm sonst als Wort "Array".
     */
    public function test_validate_reports_wrong_field_types(): void {
        $errors = $this->withoutPhpWarnings(fn (): array => (new CrossPlatformExecutableConfigType)->validate([
            'tools' => [
                'liste' => ['path' => 'echo', 'arguments' => ['-a', ['b'], null, 5, true], 'files2Check' => [['x']]],
                'plattform' => ['linuxPath' => 5, 'windowsPath' => ['x'], 'linuxArguments' => '-a', 'windowsDebugArguments' => [null], 'linuxFolders2Check' => 'x'],
                'gut' => ['linuxPath' => 'echo', 'windowsPath' => 'echo', 'linuxArguments' => ['-n', 5, 1.5], 'windowsArguments' => []],
            ],
        ]));

        $report = implode("\n", $errors);
        foreach ([1, 2, 4] as $index) {
            $this->assertStringContainsString("an Index {$index} in 'arguments' für 'liste'", $report);
        }
        $this->assertStringContainsString("an Index 0 in 'files2Check' für 'liste'", $report);
        $this->assertStringContainsString("an Index 0 in 'windowsDebugArguments' für 'plattform'", $report);
        foreach (['linuxPath', 'windowsPath', 'linuxArguments', 'linuxFolders2Check'] as $field) {
            $this->assertStringContainsString("'{$field}' für 'plattform'", $report);
        }
        $this->assertStringNotContainsString("'gut'", $report);
        $this->assertCount(9, $errors);
    }

    public function test_cross_platform_parse_ignores_and_reports_fields_of_the_wrong_type(): void {
        $logger = new class extends AbstractLogger {
            public string $warnings = '';

            public function log($level, string|Stringable $message, array $context = []): void {
                $this->warnings .= $level === LogLevel::WARNING ? "$message\n" : '';
            }
        };
        LoggerRegistry::setLogger($logger);

        try {
            $parsed = $this->withoutPhpWarnings(fn (): array => (new CrossPlatformExecutableConfigType)->parse([
                'tools' => ['x' => [
                    'linuxPath' => 5, 'windowsPath' => 5,
                    'linuxArguments' => '-a', 'windowsArguments' => '-a',
                    'linuxDebugArguments' => 7, 'windowsDebugArguments' => 7,
                    'linuxFiles2Check' => [['x']], 'windowsFiles2Check' => [['x']],
                ]],
            ]));
        } finally {
            LoggerRegistry::resetLogger();
        }

        $this->assertNull($parsed['tools']['x']['path']);
        $this->assertSame([], $parsed['tools']['x']['arguments']);
        $this->assertSame([], $parsed['tools']['x']['debugArguments']);
        $this->assertStringContainsString("'linuxArguments' für 'x'", $logger->warnings);
        $this->assertStringContainsString("'linuxPath' für 'x'", $logger->warnings);
    }

    /**
     * @template T
     * @param callable(): T $call
     * @return T
     */
    private function withoutPhpWarnings(callable $call): mixed {
        set_error_handler(fn (int $level, string $message): bool => $this->fail("PHP-Meldung: $message"));
        try {
            return $call();
        } finally {
            restore_error_handler();
        }
    }
}
