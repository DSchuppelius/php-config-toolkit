<?php
/*
 * Created on   : Thu Dec 03 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : CommandBuilderStrictModeTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests;

use ConfigToolkit\{CommandBuilder, ConfigLoader};
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * Argumentlisten als Platzhalterwert und strenger Modus des CommandBuilder.
 *
 * Ein Wert, der wie eine gequotete Tokenfolge aussieht, darf die Zahl der Argumente
 * nicht veraendern, wenn der Aufrufer ihn als Liste uebergibt oder der strenge Modus
 * gilt. Das Altverhalten (Uebernahme) bleibt ohne Schalter erhalten.
 */
class CommandBuilderStrictModeTest extends TestCase {
    /** Sieht aus wie drei fertig gequotete Argumente, ist aber EIN Dateiname. */
    private const LOOKALIKE = "'a' '-o' '/tmp/elsewhere'";

    private string $tempConfig;

    protected function setUp(): void {
        ConfigLoader::resetInstance();
        CommandBuilder::setStrictMode(false);

        $this->tempConfig = sys_get_temp_dir() . '/cb_strict_config_' . getmypid() . '.json';
        $config = [
            'shellExecutables' => [
                'plain' => [
                    'path' => 'echo',
                    'required' => false,
                    'arguments' => ['-x', '[INPUT]', '[OUTPUT]'],
                ],
                'embedded' => [
                    'path' => 'echo',
                    'required' => false,
                    'arguments' => ['--file=[INPUT]'],
                ],
                'quoted' => [
                    'path' => 'echo',
                    'required' => false,
                    'arguments' => ["'[INPUT]'"],
                ],
                'geometry' => [
                    'path' => 'echo',
                    'required' => false,
                    'arguments' => ['-resize', '3508x3508>', '[INPUT]', '2>&1'],
                ],
                'operators' => [
                    'path' => 'echo',
                    'required' => false,
                    'arguments' => ['[INPUT]', '2>/dev/null', '| cat', 'a|b', 'x<y'],
                ],
                'argc' => [
                    'path' => PHP_BINARY,
                    'required' => false,
                    'arguments' => ['-r', 'echo $argc - 1;', '--', '[INPUT]'],
                ],
            ],
        ];
        file_put_contents($this->tempConfig, json_encode($config));
    }

    protected function tearDown(): void {
        CommandBuilder::setStrictMode(false);
        ConfigLoader::resetInstance();
        if (file_exists($this->tempConfig)) {
            unlink($this->tempConfig);
        }
    }

    private function builder(): CommandBuilder {
        $loader = ConfigLoader::getInstance();
        $loader->loadConfigFile($this->tempConfig);

        return new CommandBuilder($loader);
    }

    public function test_list_value_becomes_one_token_per_element(): void {
        $files = ['/tmp/a.tif', '/tmp/b c.tif', "/tmp/o'brien.tif"];

        $command = $this->builder()->build('plain', ['[INPUT]' => $files, '[OUTPUT]' => '/tmp/out.tif']);

        $expected = escapeshellarg('echo') . ' ' . escapeshellarg('-x') . ' '
            . implode(' ', array_map('escapeshellarg', $files)) . ' ' . escapeshellarg('/tmp/out.tif');
        $this->assertSame($expected, $command);
    }

    public function test_list_element_that_looks_quoted_stays_one_argument(): void {
        $command = $this->builder()->build('plain', ['[INPUT]' => [self::LOOKALIKE], '[OUTPUT]' => 'o']);

        $this->assertNotNull($command);
        $this->assertStringContainsString(' ' . escapeshellarg(self::LOOKALIKE) . ' ', $command);
        $this->assertStringNotContainsString(' ' . self::LOOKALIKE . ' ', $command);
    }

    public function test_list_keeps_empty_element_and_drops_empty_list(): void {
        $withEmpty = $this->builder()->build('plain', ['[INPUT]' => ['', 'b'], '[OUTPUT]' => 'o']);
        $this->assertSame("'echo' '-x' '' 'b' 'o'", $withEmpty);

        $dropped = $this->builder()->build('plain', ['[INPUT]' => [], '[OUTPUT]' => 'o']);
        $this->assertSame("'echo' '-x' 'o'", $dropped);
    }

    public function test_list_in_embedded_placeholder_is_rejected(): void {
        $this->expectException(InvalidArgumentException::class);
        $this->builder()->build('embedded', ['[INPUT]' => ['a', 'b']]);
    }

    public function test_list_in_author_quoted_placeholder_is_rejected(): void {
        $this->expectException(InvalidArgumentException::class);
        $this->builder()->build('quoted', ['[INPUT]' => ['a', 'b']]);
    }

    public function test_legacy_mode_keeps_passing_quoted_sequence_through(): void {
        $this->assertFalse(CommandBuilder::isStrictMode());

        $command = $this->builder()->build('plain', ['[INPUT]' => self::LOOKALIKE, '[OUTPUT]' => 'o']);

        $this->assertNotNull($command);
        $this->assertStringContainsString(' ' . self::LOOKALIKE . ' ', $command);
    }

    public function test_strict_mode_escapes_quoted_looking_string_as_one_argument(): void {
        CommandBuilder::setStrictMode(true);

        $command = $this->builder()->build('plain', ['[INPUT]' => self::LOOKALIKE, '[OUTPUT]' => 'o']);

        $this->assertNotNull($command);
        $this->assertStringContainsString(' ' . escapeshellarg(self::LOOKALIKE) . ' ', $command);
    }

    public function test_strict_mode_argument_count_in_a_real_shell(): void {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('POSIX-Shell noetig');
        }

        $legacy = $this->builder()->build('argc', ['[INPUT]' => self::LOOKALIKE]);
        $this->assertNotNull($legacy);
        $this->assertSame('3', exec($legacy));

        CommandBuilder::setStrictMode(true);
        $strict = $this->builder()->build('argc', ['[INPUT]' => self::LOOKALIKE]);
        $this->assertNotNull($strict);
        $this->assertSame('1', exec($strict));

        $list = $this->builder()->build('argc', ['[INPUT]' => [self::LOOKALIKE, 'second']]);
        $this->assertNotNull($list);
        $this->assertSame('2', exec($list));
    }

    public function test_legacy_mode_leaves_template_token_with_operator_character_unescaped(): void {
        $command = $this->builder()->build('geometry', ['[INPUT]' => 'in.png']);

        $this->assertNotNull($command);
        $this->assertStringContainsString(' 3508x3508> ', $command);
    }

    public function test_strict_mode_escapes_template_token_that_only_contains_an_operator_character(): void {
        CommandBuilder::setStrictMode(true);

        $command = $this->builder()->build('geometry', ['[INPUT]' => 'in.png']);

        $this->assertSame("'echo' '-resize' '3508x3508>' 'in.png' 2>&1", $command);
    }

    public function test_strict_mode_keeps_template_tokens_that_start_with_an_operator(): void {
        CommandBuilder::setStrictMode(true);

        $command = $this->builder()->build('operators', ['[INPUT]' => 'in.png']);

        $this->assertSame("'echo' 'in.png' 2>/dev/null | cat 'a|b' 'x<y'", $command);
    }
}
