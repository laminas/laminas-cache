<?php

declare(strict_types=1);

namespace LaminasTest\Cache\Pattern;

use DirectoryIterator;
use Laminas\Cache;
use Laminas\Cache\Exception\LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

use function error_get_last;
use function file_exists;
use function mkdir;
use function rmdir;
use function str_replace;
use function sys_get_temp_dir;
use function tempnam;
use function umask;
use function unlink;

use const DIRECTORY_SEPARATOR;

#[Group('Laminas_Cache')]
#[CoversClass(Cache\Pattern\CaptureCache::class)]
final class CaptureCacheTest extends AbstractCommonPatternTestCase
{
    /** @var string */
    protected $tmpCacheDir;

    /** @var int */
    protected $umask;

    /** @var array<string,mixed> */
    protected $bufferedServerSuperGlobal;

    public function setUp(): void
    {
        $this->bufferedServerSuperGlobal = $_SERVER;
        $this->umask                     = umask();

        $tmpCacheDir = @tempnam(sys_get_temp_dir(), 'laminas_cache_test_');
        if ($tmpCacheDir === false) {
            $err = error_get_last();
            self::fail("Can't create temporary cache directory-file: {$err['message']}");
        } elseif (! @unlink($tmpCacheDir)) {
            $err = error_get_last();
            self::fail("Can't remove temporary cache directory-file: {$err['message']}");
        } elseif (! @mkdir($tmpCacheDir, 0777)) {
            $err = error_get_last();
            self::fail("Can't create temporary cache directory: {$err['message']}");
        }

        $this->tmpCacheDir = $tmpCacheDir;

        $this->options = new Cache\Pattern\PatternOptions([
            'public_dir' => $this->tmpCacheDir,
        ]);
        $this->pattern = new Cache\Pattern\CaptureCache($this->options);

        parent::setUp();
    }

    public function tearDown(): void
    {
        $_SERVER = $this->bufferedServerSuperGlobal;

        $this->removeRecursive($this->tmpCacheDir);

        if ($this->umask !== umask()) {
            umask($this->umask);
            self::fail("Umask wasn't reset");
        }

        parent::tearDown();
    }

    protected function removeRecursive(string $dir): void
    {
        if (file_exists($dir)) {
            $dirIt = new DirectoryIterator($dir);
            foreach ($dirIt as $entry) {
                $fname = $entry->getFilename();
                if ($fname === '.' || $fname === '..') {
                    continue;
                }

                if ($entry->isFile()) {
                    unlink($entry->getPathname());
                } else {
                    $this->removeRecursive($entry->getPathname());
                }
            }

            rmdir($dir);
        }
    }

    public function getCommonPatternNamesProvider(): array
    {
        return [
            'lowercase' => ['capture'],
            'lcfirst'   => ['Capture'],
        ];
    }

    public function testSetThrowsLogicExceptionOnMissingPublicDir(): void
    {
        $captureCache = new Cache\Pattern\CaptureCache();

        $this->expectException(LogicException::class);
        $captureCache->set('content', '/pageId');
    }

    public function testSetWithNormalPageId(): void
    {
        $this->pattern->set('content', '/dir1/dir2/file');
        self::assertFileExists($this->tmpCacheDir . '/dir1/dir2/file');
        self::assertStringEqualsFile($this->tmpCacheDir . '/dir1/dir2/file', 'content');
    }

    public function testSetWithIndexFilename(): void
    {
        $this->options->setIndexFilename('test.html');

        $this->pattern->set('content', '/dir1/dir2/');
        self::assertFileExists($this->tmpCacheDir . '/dir1/dir2/test.html');
        self::assertStringEqualsFile($this->tmpCacheDir . '/dir1/dir2/test.html', 'content');
    }

    public function testSetDoesNotWriteOutsidePublicDirForTraversalPageId(): void
    {
        // Keep the whole scenario inside tmpCacheDir so that tearDown() cleans
        // up anything written above public_dir. public_dir itself is nested
        // three levels deep, like the documented Quick Start deployment.
        $publicDir = $this->tmpCacheDir . '/wwwroot/static/public';
        self::assertTrue(mkdir($publicDir, 0777, true));

        $captureCache = new Cache\Pattern\CaptureCache(
            new Cache\Pattern\PatternOptions(['public_dir' => $publicDir])
        );

        $outsideFile = $this->tmpCacheDir . '/wwwroot/static/t3.php';

        // Control: an ordinary page id still writes inside public_dir.
        $captureCache->set('inside', '/dir1/dir2/file.html');
        self::assertFileExists($publicDir . '/dir1/dir2/file.html');
        self::assertStringEqualsFile($publicDir . '/dir1/dir2/file.html', 'inside');

        // Web servers do not normalise dot segments in the query string, so
        // REQUEST_URI can carry them into the auto-detected page id. The
        // unfixed code needs two requests: the first creates a directory
        // literally named "x?q=.." and then fails at the following mkdir();
        // the second takes the early return in createDirectoryStructure()
        // and writes the file.
        $_SERVER['REQUEST_URI'] = '/x?q=../../../t3.php';
        for ($request = 1; $request <= 2; $request++) {
            try {
                $captureCache->set('response body');
            } catch (Cache\Exception\RuntimeException | Cache\Exception\InvalidArgumentException) {
                // A fix may reject the traversal outright instead of writing.
            }
        }

        // Document the exploit: when the boundary is broken, the artefact is
        // the response body at a path above public_dir.
        if (file_exists($outsideFile)) {
            self::assertStringEqualsFile($outsideFile, 'response body');
        }

        // Security property: public_dir is a hard write boundary.
        self::assertFileDoesNotExist($outsideFile);
    }

    /** @return array<string, array{string}> */
    public static function traversalPageIdProvider(): array
    {
        return [
            'query string traversal' => ['/x?q=../../../t3.php'],
            'root traversal'         => ['/../../../t3.php'],
            'nested traversal'       => ['/dir/../../../t3.php'],
            'relative traversal'     => ['../t3.php'],
            'index filename'         => ['/dir/../../'],
        ];
    }

    #[DataProvider('traversalPageIdProvider')]
    public function testSetRejectsExplicitTraversalPageId(string $pageId): void
    {
        $publicDir = $this->tmpCacheDir . '/wwwroot/static/public';
        self::assertTrue(mkdir($publicDir, 0777, true));

        $captureCache = new Cache\Pattern\CaptureCache(
            new Cache\Pattern\PatternOptions(['public_dir' => $publicDir])
        );

        $rejected = false;
        try {
            $captureCache->set('response body', $pageId);
        } catch (Cache\Exception\InvalidArgumentException $exception) {
            $rejected = true;
            self::assertStringContainsString('resolves outside of public directory', $exception->getMessage());
        }

        self::assertTrue($rejected, 'Traversal page id was not rejected');
        self::assertFileDoesNotExist($this->tmpCacheDir . '/wwwroot/static/t3.php');
        self::assertDirectoryDoesNotExist($publicDir . DIRECTORY_SEPARATOR . 'x?q=..');
    }

    public function testReadOperationsRejectTraversalPageId(): void
    {
        $captureCache = new Cache\Pattern\CaptureCache($this->options);

        $operations = [
            'get'         => static function () use ($captureCache): void {
                $captureCache->get('/../../../t3.php');
            },
            'has'         => static function () use ($captureCache): void {
                $captureCache->has('/../../../t3.php');
            },
            'remove'      => static function () use ($captureCache): void {
                $captureCache->remove('/../../../t3.php');
            },
            'getFilename' => static function () use ($captureCache): void {
                $captureCache->getFilename('/../../../t3.php');
            },
        ];

        foreach ($operations as $name => $operation) {
            try {
                $operation();
            } catch (Cache\Exception\InvalidArgumentException $exception) {
                self::assertStringContainsString('resolves outside of public directory', $exception->getMessage());
                continue;
            }

            self::fail("{$name}() did not reject a traversal page id");
        }
    }

    public function testGetFilenameWithoutPublicDirRejectsTraversalPageId(): void
    {
        $captureCache = new Cache\Pattern\CaptureCache();

        $this->expectException(Cache\Exception\InvalidArgumentException::class);
        $captureCache->getFilename('/../../../t3.php');
    }

    public function testDotSegmentsInsidePublicDirAreNormalized(): void
    {
        $captureCache = new Cache\Pattern\CaptureCache($this->options);
        $captureCache->set('c', '/dir/../file.html');

        self::assertFileExists($this->tmpCacheDir . '/file.html');
        self::assertStringEqualsFile($this->tmpCacheDir . '/file.html', 'c');
        self::assertDirectoryDoesNotExist($this->tmpCacheDir . '/dir');
        self::assertEquals(
            $this->tmpCacheDir . DIRECTORY_SEPARATOR . 'file.html',
            $captureCache->getFilename('/dir/../file.html')
        );
    }

    public function testEncodedDotSegmentsRemainLiteral(): void
    {
        $captureCache = new Cache\Pattern\CaptureCache($this->options);
        $captureCache->set('c', '/%2e%2e/%2e%2e/t3.php');

        $literal = $this->tmpCacheDir . '/%2e%2e/%2e%2e/t3.php';
        self::assertFileExists($literal);
        self::assertStringEqualsFile($literal, 'c');
        self::assertFileDoesNotExist($this->tmpCacheDir . '/t3.php');
    }

    public function testLiteralDotNameStaysInside(): void
    {
        $captureCache = new Cache\Pattern\CaptureCache($this->options);
        $captureCache->set('c', '/x?q=..');

        $literal = $this->tmpCacheDir . '/x?q=..';
        self::assertFileExists($literal);
        self::assertStringEqualsFile($literal, 'c');
    }

    public function testGetThrowsLogicExceptionOnMissingPublicDir(): void
    {
        $captureCache = new Cache\Pattern\CaptureCache();

        $this->expectException(LogicException::class);
        $captureCache->get('/pageId');
    }

    public function testHasThrowsLogicExceptionOnMissingPublicDir(): void
    {
        $captureCache = new Cache\Pattern\CaptureCache();

        $this->expectException(LogicException::class);
        $captureCache->has('/pageId');
    }

    public function testRemoveThrowsLogicExceptionOnMissingPublicDir(): void
    {
        $captureCache = new Cache\Pattern\CaptureCache();

        $this->expectException(LogicException::class);
        $captureCache->remove('/pageId');
    }

    public function testGetFilenameWithoutPublicDir(): void
    {
        $captureCache = new Cache\Pattern\CaptureCache();
        self::assertEquals(
            str_replace('/', DIRECTORY_SEPARATOR, '/index.html'),
            $captureCache->getFilename('/')
        );
        self::assertEquals(
            str_replace('/', DIRECTORY_SEPARATOR, '/dir1/test'),
            $captureCache->getFilename('/dir1/test')
        );
        self::assertEquals(
            str_replace('/', DIRECTORY_SEPARATOR, '/dir1/test.html'),
            $captureCache->getFilename('/dir1/test.html')
        );
        self::assertEquals(
            str_replace('/', DIRECTORY_SEPARATOR, '/dir1/dir2/test.html'),
            $captureCache->getFilename('/dir1/dir2/test.html')
        );
    }

    public function testGetFilenameWithoutPublicDirAndNoPageId(): void
    {
        $_SERVER['REQUEST_URI'] = '/dir1/test.html';
        $captureCache           = new Cache\Pattern\CaptureCache();
        self::assertEquals(
            str_replace('/', DIRECTORY_SEPARATOR, '/dir1/test.html'),
            $captureCache->getFilename()
        );
    }

    public function testGetFilenameWithPublicDir(): void
    {
        $options = new Cache\Pattern\PatternOptions([
            'public_dir' => $this->tmpCacheDir,
        ]);

        $captureCache = new Cache\Pattern\CaptureCache($options);

        self::assertEquals(
            $this->tmpCacheDir . str_replace('/', DIRECTORY_SEPARATOR, '/index.html'),
            $captureCache->getFilename('/')
        );
        self::assertEquals(
            $this->tmpCacheDir . str_replace('/', DIRECTORY_SEPARATOR, '/dir1/test'),
            $captureCache->getFilename('/dir1/test')
        );
        self::assertEquals(
            $this->tmpCacheDir . str_replace('/', DIRECTORY_SEPARATOR, '/dir1/test.html'),
            $captureCache->getFilename('/dir1/test.html')
        );
        self::assertEquals(
            $this->tmpCacheDir . str_replace('/', DIRECTORY_SEPARATOR, '/dir1/dir2/test.html'),
            $captureCache->getFilename('/dir1/dir2/test.html')
        );
    }

    public function testGetFilenameWithPublicDirAndNoPageId(): void
    {
        $_SERVER['REQUEST_URI'] = '/dir1/test.html';

        $options      = new Cache\Pattern\PatternOptions([
            'public_dir' => $this->tmpCacheDir,
        ]);
        $captureCache = new Cache\Pattern\CaptureCache($options);

        self::assertEquals(
            $this->tmpCacheDir . str_replace('/', DIRECTORY_SEPARATOR, '/dir1/test.html'),
            $captureCache->getFilename()
        );
    }
}
