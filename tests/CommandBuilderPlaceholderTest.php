<?php
/*
 * Created on   : Sat Dec 26 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : CommandBuilderPlaceholderTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests;

use ConfigToolkit\{CommandBuilder, ConfigLoader};
use ERRORToolkit\LoggerRegistry;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\{AbstractLogger, LogLevel};
use ReflectionProperty;
use Stringable;

/**
 * Leere, fehlende und besondere Platzhalterwerte: Was der Builder weglaesst, umleitet oder
 * nicht ersetzen kann, muss der Betreiber erkennen können; Werte stehen dabei nie im Log.
 */
class CommandBuilderPlaceholderTest extends TestCase {
    /** @var object{lines: list<array{string, string}>}&AbstractLogger */
    private AbstractLogger $logger;

    protected function setUp(): void {
        CommandBuilder::setStrictMode(true);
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
        CommandBuilder::setStrictMode(true);
        LoggerRegistry::resetLogger();
    }

    /**
     * @param list<string> $arguments
     */
    private function builder(array $arguments, bool $windows = false): CommandBuilder {
        $file = (string) tempnam(sys_get_temp_dir(), 'cb_platzhalter_');
        file_put_contents($file, json_encode([
            'shellExecutables' => ['tool' => ['path' => 'echo', 'required' => false, 'arguments' => $arguments]],
            'javaExecutables' => ['jar' => ['path' => 'echo', 'required' => false, 'arguments' => $arguments]],
        ]));

        try {
            $loader = ConfigLoader::create();
            $loader->loadConfigFile($file, true);
        } finally {
            unlink($file);
        }
        $this->logger->lines = [];

        $builder = new CommandBuilder($loader);
        if ($windows) {
            (new ReflectionProperty(CommandBuilder::class, 'isWindows'))->setValue($builder, true);
        }

        return $builder;
    }

    /**
     * @return list<string>
     */
    private function messages(string $level): array {
        return array_values(array_map(
            static fn (array $line): string => $line[1],
            array_filter($this->logger->lines, static fn (array $line): bool => $line[0] === $level)
        ));
    }

    // === Leere Werte ===

    public function test_whitespace_only_value_stays_one_argument(): void {
        $command = $this->builder(['-o', '[OUTPUT]', '[INPUT]'])->build('tool', ['[OUTPUT]' => ' ', '[INPUT]' => '/in.pdf']);

        $this->assertSame("'echo' '-o' ' ' '/in.pdf'", $command);
    }

    #[DataProvider('quotePairProvider')]
    public function test_value_of_two_quotes_is_passed_literally(string $value): void {
        $command = $this->builder(['[TEXT]', '[INPUT]'])->build('tool', ['[TEXT]' => $value, '[INPUT]' => '/in.pdf']);

        $this->assertSame("'echo' " . escapeshellarg($value) . " '/in.pdf'", $command);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function quotePairProvider(): array {
        return ['einfach' => ["''"], 'doppelt' => ['""']];
    }

    public function test_dropped_empty_value_after_an_option_is_reported(): void {
        $command = $this->builder(['-o', '[OUTPUT]', '[INPUT]'])->build('tool', ['[OUTPUT]' => '', '[INPUT]' => '/in.pdf']);

        $this->assertSame("'echo' '-o' '/in.pdf'", $command);
        $warnings = $this->messages(LogLevel::WARNING);
        $this->assertCount(1, $warnings);
        $this->assertStringContainsString('[OUTPUT]', $warnings[0]);
        $this->assertStringContainsString("'-o'", $warnings[0]);
    }

    public function test_dropped_empty_value_of_an_optional_argument_is_not_reported(): void {
        $command = $this->builder(['[FIRST-PAGE]', '[INPUT]'])->build('tool', ['[FIRST-PAGE]' => '', '[INPUT]' => '/in.pdf']);

        $this->assertSame("'echo' '/in.pdf'", $command);
        $this->assertSame([], $this->messages(LogLevel::WARNING));
    }

    // === Nicht uebergebene Platzhalter ===

    public function test_missing_placeholder_is_reported(): void {
        $command = $this->builder(['--format=[FORMAT]', '[PAGE-RANGE]', '[INPUT]'])->build('tool', ['[INPUT]' => '/in.pdf']);

        $this->assertSame("'echo' '--format=[FORMAT]' '[PAGE-RANGE]' '/in.pdf'", $command);
        $warnings = implode("\n", $this->messages(LogLevel::WARNING));
        $this->assertStringContainsString('[FORMAT]', $warnings);
        $this->assertStringContainsString('[PAGE-RANGE]', $warnings);
        $this->assertStringNotContainsString('[INPUT]', $warnings);
    }

    public function test_value_that_looks_like_a_placeholder_is_not_reported(): void {
        $this->builder(['--title=[TITLE]', '[INPUT]', '[A-Z]*'])->build('tool', ['[TITLE]' => 'a [DRAFT]', '[INPUT]' => '[OUTPUT]']);

        $this->assertSame([], $this->messages(LogLevel::WARNING));
    }

    // === Eingebettete Platzhalter ===

    public function test_embedded_value_with_placeholder_text_is_not_replaced_again(): void {
        $command = $this->builder(['--pw=[PASS]', '--user=[USER]'])->build('tool', ['[PASS]' => '[USER]', '[USER]' => 'admin']);

        $this->assertSame("'echo' '--pw=[USER]' '--user=admin'", $command);
    }

    // === Umleitungen und andere Operatoren ===

    public function test_redirect_to_a_placeholder_keeps_the_operator_and_escapes_the_target(): void {
        $command = $this->builder(['[INPUT]', '>[OUT]', '2>> [LOG]'])
            ->build('tool', ['[INPUT]' => 'x', '[OUT]' => '/tmp/a b; id', '[LOG]' => "/tmp/o'b"]);

        $this->assertSame("'echo' 'x' >'/tmp/a b; id' 2>>'/tmp/o'\\''b'", $command);
    }

    public function test_redirect_to_a_placeholder_writes_the_file(): void {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('POSIX-Shell nötig');
        }
        $target = sys_get_temp_dir() . '/umleitung ziel_' . getmypid() . '.txt';

        try {
            exec((string) $this->builder(['[INPUT]', '>[OUT]'])->build('tool', ['[INPUT]' => 'hallo', '[OUT]' => $target]), $output);

            $this->assertSame([], $output);
            $this->assertStringEqualsFile($target, "hallo\n");
        } finally {
            @unlink($target);
        }
    }

    public function test_list_as_redirect_target_is_rejected(): void {
        $this->expectException(InvalidArgumentException::class);
        $this->builder(['>[OUT]'])->build('tool', ['[OUT]' => ['a', 'b']]);
    }

    public function test_postscript_with_placeholder_stays_one_argument(): void {
        $command = $this->builder(['<</PageSize [[W] [H]]>> setpagedevice'])->build('tool', ['[W]' => '12', '[H]' => '34']);

        $this->assertSame("'echo' '<</PageSize [12 34]>> setpagedevice'", $command);
        $this->assertSame([], $this->messages(LogLevel::WARNING));
    }

    public function test_other_operator_with_placeholder_is_passed_as_text_and_reported(): void {
        $command = $this->builder(['[INPUT]', '| grep [WORD]'])->build('tool', ['[INPUT]' => 'x', '[WORD]' => 'y; id']);

        $this->assertSame("'echo' 'x' '| grep y; id'", $command);
        $warnings = $this->messages(LogLevel::WARNING);
        $this->assertCount(1, $warnings);
        $this->assertStringContainsString('| grep [WORD]', $warnings[0]);
        $this->assertStringNotContainsString('y; id', $warnings[0]);
    }

    // === Windows ===

    /**
     * cmd.exe kennt weder \" noch einfache Anführungszeichen als Quoting: Die Quotes der
     * Vorlage dürfen dort nicht stehen bleiben, der Wert wird als ein Argument escaped.
     */
    #[DataProvider('quotedTemplateProvider')]
    public function test_author_quoted_placeholder_is_escaped_for_the_platform_on_windows(string $template): void {
        $value = 'a" & calc & "b';

        $command = $this->builder([$template], windows: true)->build('tool', ['[X]' => $value]);

        $this->assertSame(escapeshellarg('echo') . ' ' . escapeshellarg($value), $command);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function quotedTemplateProvider(): array {
        return ['einfach' => ["'[X]'"], 'doppelt' => ['"[X]"']];
    }

    // === Protokoll ===

    public function test_built_command_is_logged_without_inserted_values(): void {
        $builder = $this->builder(['--password=[PASS]', '[INPUT]']);

        $builder->build('tool', ['[PASS]' => 'probewert-eins', '[INPUT]' => '/tmp/probewert-zwei'], ['probewert-drei']);
        $builder->buildJava('jar', ['[PASS]' => 'probewert-eins', '[INPUT]' => '/tmp/probewert-zwei'], ['probewert-drei']);

        $debug = $this->messages(LogLevel::DEBUG);
        $this->assertCount(2, $debug);
        foreach ($debug as $line) {
            $this->assertStringContainsString('--password=[PASS] [INPUT]', $line);
            $this->assertStringContainsString('1 weitere', $line);
            $this->assertStringNotContainsString('probewert', $line);
        }
    }
}
