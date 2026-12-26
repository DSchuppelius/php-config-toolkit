<?php
/*
 * Created on   : Sat Dec 26 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : ConfigLoaderFilesTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests;

use ConfigToolkit\{CommandBuilder, ConfigLoader, ConfigValidator};
use ERRORToolkit\LoggerRegistry;
use Exception;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\{AbstractLogger, LogLevel};
use Stringable;

/**
 * Mehrere Dateien übereinander, erneutes Laden und Dateien mit falscher Form.
 */
class ConfigLoaderFilesTest extends TestCase {
    private string $dir;

    /** @var object{lines: list<array{string, string}>}&AbstractLogger */
    private AbstractLogger $logger;

    protected function setUp(): void {
        // realpath: Der ConfigLoader meldet aufgelöste Pfade, das Temp-Verzeichnis kann ein Verweis sein
        $this->dir = (string) realpath(sys_get_temp_dir()) . '/config_dateien_' . uniqid();
        mkdir($this->dir);
        $this->logger = new class extends AbstractLogger {
            /** @var list<array{string, string}> */
            public array $lines = [];

            public function log($level, string|Stringable $message, array $context = []): void {
                $this->lines[] = [is_string($level) ? $level : '', (string) $message];
            }
        };
        LoggerRegistry::setLogger($this->logger);
    }

    protected function tearDown(): void {
        LoggerRegistry::resetLogger();
        array_map('unlink', glob($this->dir . '/*') ?: []);
        rmdir($this->dir);
    }

    private function write(string $name, mixed $content): string {
        $file = $this->dir . '/' . $name;
        file_put_contents($file, is_string($content) ? $content : json_encode($content));

        return $file;
    }

    /**
     * @return array{shellExecutables: array<string, array<string, mixed>>}
     */
    private function tool(mixed ...$fields): array {
        return ['shellExecutables' => ['tool' => $fields]];
    }

    private function messages(string $level): string {
        return implode("\n", array_map(
            static fn (array $line): string => $line[1],
            array_filter($this->logger->lines, static fn (array $line): bool => $line[0] === $level)
        ));
    }

    // === Ueberschreiben ===

    public function test_shorter_argument_list_replaces_the_longer_one(): void {
        $loader = ConfigLoader::create();
        $loader->loadConfigFiles([
            $this->write('a.json', $this->tool(path: 'echo', arguments: ['-a', '-b', '-c', '[INPUT]', '2>&1'])),
            $this->write('b.json', $this->tool(path: 'echo', arguments: ['-x', '[INPUT]'])),
        ], true);

        $this->assertSame("'echo' '-x' '/in'", (new CommandBuilder($loader))->build('tool', ['[INPUT]' => '/in']));
    }

    public function test_missing_argument_list_keeps_the_former_one_and_an_empty_one_clears_it(): void {
        $loader = ConfigLoader::create();
        $loader->loadConfigFile($this->write('a.json', $this->tool(path: 'echo', arguments: ['-a', '[INPUT]'], files2Check: [])), true);

        $loader->loadConfigFile($this->write('b.json', $this->tool(path: 'cat')), true);
        $this->assertSame(['-a', '[INPUT]'], $loader->get('shellExecutables', 'tool')['arguments']);
        $this->assertSame([], $loader->get('shellExecutables', 'tool')['files2Check']);

        $loader->loadConfigFile($this->write('c.json', $this->tool(path: 'cat', arguments: [])), true);
        $this->assertSame([], $loader->get('shellExecutables', 'tool')['arguments']);
    }

    public function test_entry_added_by_a_later_file_has_all_fields(): void {
        $loader = ConfigLoader::create();
        $loader->loadConfigFiles([
            $this->write('a.json', $this->tool(path: 'echo')),
            $this->write('b.json', ['shellExecutables' => ['other' => ['path' => 'cat']]]),
        ], true);

        $this->assertSame(
            array_keys($loader->get('shellExecutables', 'tool')),
            array_keys($loader->get('shellExecutables', 'other'))
        );
    }

    public function test_lists_are_replaced_and_named_keys_are_merged(): void {
        $loader = ConfigLoader::create();
        $loader->loadConfigFiles([
            $this->write('a.json', [
                'Extensions' => ['pdf', 'tif', 'jpg'],
                'Mapping' => ['a' => '1', 'b' => '2'],
                'Settings' => [
                    ['key' => 'hosts', 'value' => ['x', 'y', 'z'], 'type' => 'array'],
                    ['key' => 'limits', 'value' => ['cpu' => 1, 'mem' => [1, 2, 3]], 'type' => 'json'],
                    ['key' => '0', 'value' => 'null'],
                    ['key' => '1', 'value' => 'eins'],
                ],
            ]),
            $this->write('b.json', [
                'Extensions' => ['xml'],
                'Mapping' => ['b' => '3'],
                'Settings' => [
                    ['key' => 'hosts', 'value' => ['w'], 'type' => 'array'],
                    ['key' => 'limits', 'value' => ['mem' => [4]], 'type' => 'json'],
                    ['key' => '0', 'value' => 'neu'],
                ],
            ]),
        ], true);

        $this->assertSame(['xml'], $loader->get('Extensions'));
        $this->assertSame(['a' => '1', 'b' => '3'], $loader->get('Mapping'));
        $this->assertSame(['w'], $loader->get('Settings', 'hosts'));
        $this->assertSame(['cpu' => 1, 'mem' => [4]], $loader->get('Settings', 'limits'));
        $this->assertSame('neu', $loader->get('Settings', '0'));
        $this->assertSame('eins', $loader->get('Settings', '1'));
    }

    public function test_section_with_only_disabled_entries_keeps_the_former_values(): void {
        $loader = ConfigLoader::create();
        $loader->loadConfigFiles([
            $this->write('a.json', ['Flat' => ['x'], 'S' => [['key' => 'a', 'value' => '1']]]),
            $this->write('b.json', ['Flat' => ['x'], 'S' => [['key' => 'a', 'value' => '2', 'enabled' => false]]]),
        ], true);

        $this->assertSame(['a' => '1'], $loader->get('S'));
    }

    // === Erneut laden ===

    public function test_force_reload_forgets_keys_removed_from_the_file(): void {
        $loader = ConfigLoader::create();
        $other = $this->write('a.json', ['S' => [['key' => 'other', 'value' => 'o'], ['key' => 'b', 'value' => 'aus a']]]);
        $file = $this->write('b.json', ['S' => [['key' => 'a', 'value' => '1'], ['key' => 'b', 'value' => '2']]]);
        $loader->loadConfigFiles([$other, $file], true);

        $this->write('b.json', ['S' => [['key' => 'a', 'value' => '3']]]);
        $loader->loadConfigFile($file, true, true);

        $this->assertSame(['other' => 'o', 'b' => 'aus a', 'a' => '3'], $loader->get('S'));
        $this->assertSame([realpath($other), realpath($file)], $loader->getLoadedFiles());
    }

    public function test_failed_force_reload_keeps_the_loaded_values(): void {
        $loader = ConfigLoader::create();
        $file = $this->write('a.json', ['S' => [['key' => 'a', 'value' => '1']]]);
        $loader->loadConfigFile($file, true);

        $this->write('a.json', '{"S": [');

        $this->assertFalse($loader->loadConfigFile($file, false, true));
        $this->assertSame('1', $loader->get('S', 'a'));
    }

    public function test_failed_reload_keeps_configuration_and_file_list(): void {
        $loader = ConfigLoader::create();
        $files = array_map(
            fn (string $name): string => $this->write("$name.json", [$name => [['key' => 'k', 'value' => $name], ['key' => 'k', 'value' => $name]]]),
            ['r1', 'r2', 'r3']
        );
        $loader->loadConfigFiles($files, true);
        $loaded = $loader->getLoadedFiles();
        $duplicates = $loader->getDuplicateChecker()->getDuplicates();
        rename($files[1], $files[1] . '.weg');

        try {
            $loader->reload();
            $this->fail('Die fehlende Datei muss gemeldet werden');
        } catch (Exception $e) {
            $this->assertStringContainsString('r2.json', $e->getMessage());
        }
        $this->assertSame(['r1', 'r2', 'r3'], [$loader->get('r1', 'k'), $loader->get('r2', 'k'), $loader->get('r3', 'k')]);
        $this->assertSame($loaded, $loader->getLoadedFiles());
        $this->assertSame($duplicates, $loader->getDuplicateChecker()->getDuplicates());

        rename($files[1] . '.weg', $files[1]);
        $this->write('r3.json', ['r3' => [['key' => 'k', 'value' => 'neu']]]);
        $loader->reload();
        $this->assertSame('neu', $loader->get('r3', 'k'));
        $this->assertSame($loaded, $loader->getLoadedFiles());
    }

    // === Falsche Form ===

    #[DataProvider('malformedProvider')]
    public function test_valid_json_of_the_wrong_shape_is_rejected(string $json): void {
        $file = $this->write('form.json', $json);
        $loader = ConfigLoader::create();

        $this->assertFalse($loader->loadConfigFile($file));
        $this->assertSame([], $loader->getLoadedFiles());
        $this->assertStringContainsString($file, $this->messages(LogLevel::ERROR));

        $this->expectException(Exception::class);
        $loader->loadConfigFile($file, true);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function malformedProvider(): array {
        return [
            'Zahl' => ['5'],
            'null' => ['null'],
            'Text' => ['"abc"'],
            'Schlüssel ist Liste' => ['{"S":[{"key":"a","value":"v"}],"T":[{"key":["a"],"value":"v"}]}'],
            'Typ ist Zahl' => ['{"S":[{"key":"a","value":"v","type":5}]}'],
            'Typ ist Zahl neben flacher Liste' => ['{"F":["x"],"S":[{"key":"a","value":"v","type":5}]}'],
            'Typ ist Zahl in Postman-Werten' => ['{"id":"i","name":"n","values":[{"key":"a","value":"v","type":5}]}'],
        ];
    }

    #[DataProvider('scalarDocumentProvider')]
    public function test_validator_rejects_a_document_that_is_no_object(string $json): void {
        $file = $this->write('form.json', $json);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage($file);
        ConfigValidator::validate($file);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function scalarDocumentProvider(): array {
        return ['Zahl' => ['5'], 'null' => ['null'], 'Text' => ['"abc"']];
    }

    // === Werte ohne oder mit unbekanntem Typ ===

    public function test_values_without_type_keep_their_json_type(): void {
        $loader = ConfigLoader::create();
        $loader->loadConfigFile($this->write('a.json', [
            'limit' => 30,
            'S' => [
                ['key' => 'an', 'value' => true],
                ['key' => 'aus', 'value' => false],
                ['key' => 'zahl', 'value' => 42],
                ['key' => 'komma', 'value' => 1.5],
                ['key' => 'objekt', 'value' => ['a' => 1]],
                ['key' => 'text', 'value' => '42'],
                ['key' => 'als_text', 'value' => 42, 'type' => 'text'],
            ],
        ]), true);

        $this->assertSame(
            ['an' => true, 'aus' => false, 'zahl' => 42, 'komma' => 1.5, 'objekt' => ['a' => 1], 'text' => '42', 'als_text' => '42'],
            $loader->get('S')
        );
        $this->assertSame(30, $loader->get('limit'));
        $this->assertSame('', $this->messages(LogLevel::WARNING));
    }

    public function test_unknown_type_and_unconvertible_value_are_reported_without_the_value(): void {
        $file = $this->write('a.json', ['S' => [
            ['key' => 'schalter', 'value' => 'probewert', 'type' => 'boolen', 'enabled' => true],
            ['key' => 'satz', 'value' => 'probewert', 'type' => 'float', 'enabled' => true],
            ['key' => 'liste', 'value' => ['probewert'], 'type' => 'text', 'enabled' => true],
            ['key' => 'tag', 'value' => 'probewert', 'type' => 'date', 'enabled' => true],
            ['key' => 'gut', 'value' => '1.5', 'type' => 'float', 'enabled' => true],
            ['key' => 'geheim', 'value' => 'x', 'type' => 'secret', 'enabled' => true],
        ]]);
        $loader = ConfigLoader::create();
        $loader->loadConfigFile($file, true);

        $this->assertSame(
            ['schalter' => 'probewert', 'satz' => 0.0, 'liste' => '', 'tag' => null, 'gut' => 1.5, 'geheim' => 'x'],
            $loader->get('S')
        );
        $errors = ConfigValidator::validate($file);
        foreach ([$this->messages(LogLevel::WARNING), implode("\n", $errors)] as $report) {
            foreach (["'schalter'", "'boolen'", "'satz'", "'float'", "'liste'", "'tag'"] as $expected) {
                $this->assertStringContainsString($expected, $report);
            }
            $this->assertStringNotContainsString('probewert', $report);
            $this->assertStringNotContainsString("'gut'", $report);
            $this->assertStringNotContainsString("'geheim'", $report);
        }
        $this->assertCount(4, $errors);
    }

    public function test_null_value_does_not_make_the_file_unknown(): void {
        $file = $this->write('a.json', ['S' => [
            ['key' => 'a', 'value' => null, 'type' => 'null', 'enabled' => true],
            ['key' => 'b', 'value' => 'x', 'enabled' => true],
        ]]);
        $loader = ConfigLoader::create();

        $this->assertTrue($loader->loadConfigFile($file));
        $this->assertSame(['a' => null, 'b' => 'x'], $loader->get('S'));
        $this->assertSame([], ConfigValidator::validate($file));
    }
}
