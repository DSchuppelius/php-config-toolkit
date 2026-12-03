<?php
/*
 * Created on   : Thu Dec 03 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : NoDirectProcessCallTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Waechter: src/ startet keinen Prozess direkt.
 *
 * Die uebrigen Toolkits binden dafuer die PHPStan-Regel commonToolkit.processCall des
 * common-toolkit ein. Das config-toolkit kann das nicht (das common-toolkit haengt von
 * ihm ab, nicht umgekehrt), deshalb prueft dieser Test dasselbe an den Tokens: exec(),
 * shell_exec(), system(), passthru(), popen(), proc_open(), pcntl_exec() und der
 * Backtick-Operator. Prozesse laufen ueber ERRORToolkit\Helper\ProcessHelper
 * (Zeitgrenze, kein Shell-Weg).
 */
class NoDirectProcessCallTest extends TestCase {
    private const FUNCTIONS = ['exec', 'shell_exec', 'system', 'passthru', 'popen', 'proc_open', 'pcntl_exec'];

    public function test_src_starts_no_process_directly(): void {
        $findings = [];
        $root = dirname(__DIR__) . '/src';
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));

        $count = 0;
        /** @var SplFileInfo $file */
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $count++;
            foreach (self::findProcessCalls((string) file_get_contents($file->getPathname())) as $finding) {
                $findings[] = substr($file->getPathname(), strlen($root) + 1) . ':' . $finding;
            }
        }

        $this->assertGreaterThan(0, $count, 'Keine Quelldatei gefunden');
        $this->assertSame([], $findings, 'Direkter Prozessaufruf in src/');
    }

    public function test_detector_finds_the_forbidden_forms(): void {
        $code = <<<'PHP'
            <?php
            namespace X;
            $a = exec('id');
            $b = \shell_exec('id');
            $c = `id` . `id`;
            $d = $object->exec('kein Befund');
            $e = Foo::system('kein Befund');
            function passthru_like() {}
            // exec('nur Kommentar')
            $f = 'proc_open(nur Text)';
            proc_open('id', [], $pipes);
            PHP;

        $this->assertSame(['3:exec', '4:shell_exec', '5:backtick', '5:backtick', '11:proc_open'], self::findProcessCalls($code));
    }

    /**
     * @return list<string> Funde als "Zeile:Aufruf"
     */
    private static function findProcessCalls(string $code): array {
        $tokens = array_values(array_filter(
            token_get_all($code),
            static fn ($token): bool => !is_array($token) || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
        ));

        $findings = [];
        $line = 1;
        $insideBackticks = false;
        foreach ($tokens as $index => $token) {
            if (!is_array($token)) {
                if ($token === '`') {
                    // Ein Backtick-Paar zaehlt einmal (oeffnendes Zeichen).
                    $insideBackticks = !$insideBackticks;
                    if ($insideBackticks) {
                        $findings[] = $line . ':backtick';
                    }
                }
                continue;
            }
            $line = $token[2];
            if (!in_array($token[0], [T_STRING, T_NAME_FULLY_QUALIFIED], true)) {
                continue;
            }
            $name = strtolower(ltrim($token[1], '\\'));
            if (!in_array($name, self::FUNCTIONS, true) || ($tokens[$index + 1] ?? null) !== '(') {
                continue;
            }
            $previous = $tokens[$index - 1] ?? null;
            $previousId = is_array($previous) ? $previous[0] : null;
            if (in_array($previousId, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW], true)) {
                continue;
            }
            $findings[] = $line . ':' . $name;
        }

        return $findings;
    }
}
