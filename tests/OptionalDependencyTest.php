<?php

declare(strict_types=1);

namespace Kaly\Tpl\Tests;

use PHPUnit\Framework\TestCase;

/**
 * brick/date-time is optional: referencing its types in signatures must not
 * require the package to be installed.
 */
final class OptionalDependencyTest extends TestCase
{
    public function testTheDefaultFormatterLoadsWithoutBrick(): void
    {
        $autoload = var_export(dirname(__DIR__) . '/vendor/autoload.php', true);
        $code =
            'if (!is_file('
            . $autoload
            . ')) { echo "NO_AUTOLOAD"; return; } '
            . '$loader = require '
            . $autoload
            . '; '
            . 'spl_autoload_unregister([$loader, "loadClass"]); '
            . 'spl_autoload_register(static function (string $class) use ($loader): void { '
            . 'if (str_starts_with($class, "Brick\\\\DateTime\\\\")) { return; } '
            . '$loader->loadClass($class); }); '
            . 'if (class_exists("Brick\\\\DateTime\\\\LocalDate")) { echo "HAS_BRICK"; return; } '
            . '$f = new \Kaly\Tpl\DefaultValueFormatter(); '
            . 'echo $f->date("2026-11-28"), "|", $f->time("14:30"), "|", $f->datetime("2026-11-28T14:30");';

        $pipes = [];
        $process = proc_open([PHP_BINARY, '-n', '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

        if (!is_resource($process)) {
            $this->markTestSkipped('Unable to start a PHP subprocess.');
        }

        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);

        $this->assertSame(0, $exit, 'Optional dependency subprocess failed: ' . $stderr);
        $this->assertNotSame('NO_AUTOLOAD', $stdout);
        $this->assertNotSame('HAS_BRICK', $stdout);

        $values = explode('|', $stdout);
        $this->assertCount(3, $values);
        $this->assertStringContainsString('2026', $values[0]);
        $this->assertStringContainsString(':30', $values[1]);
        $this->assertStringContainsString('2026', $values[2]);
        $this->assertStringContainsString(':30', $values[2]);
    }
}
