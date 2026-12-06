<?php

declare(strict_types=1);

namespace Nawasara\AsnPortal\Tests;

use Illuminate\Filesystem\Filesystem;
use Illuminate\View\Compilers\BladeCompiler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every Blade view of the package must compile to valid PHP.
 *
 * The other tests cover logic only and never render a view, so a template
 * that compiles to broken PHP reached prod unnoticed: an inline `@php(...)`
 * above a `@php ... @endphp` block made Blade swallow the HTML in between
 * as PHP, and the whole "Aplikasi Kisara" page answered 500.
 */
class BladeViewsCompileLogicTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function views(): iterable
    {
        $root = dirname(__DIR__).'/resources/views';
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (str_ends_with($file->getFilename(), '.blade.php')) {
                yield substr($file->getPathname(), strlen($root) + 1) => [$file->getPathname()];
            }
        }
    }

    #[DataProvider('views')]
    public function test_view_compiles_to_valid_php(string $path): void
    {
        $compiler = new BladeCompiler(new Filesystem, sys_get_temp_dir());
        // Component tags (<x-...>) need a full container; they do not change the PHP syntax.
        $compiler->withoutComponentTags();
        $php = $compiler->compileString((string) file_get_contents($path));

        try {
            token_get_all($php, TOKEN_PARSE);
        } catch (\ParseError $e) {
            $this->fail(sprintf('%s compiles to invalid PHP: %s (compiled line %d)', $path, $e->getMessage(), $e->getLine()));
        }

        $this->addToAssertionCount(1);
    }
}
