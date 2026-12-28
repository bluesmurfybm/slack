<?php

namespace Core\Tests;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class api_scopes_test extends TestCase
{
    /**
     * PORTAL_API_SCOPES 를 선언한 파일 목록.
     * @return array[]
     */
    public static function declared_files()
    {
        return [
            'api/me.php' => ['api/me.php'],
            'schooltodo/api.php' => ['schooltodo/api.php'],
            'access/access_api.php' => ['access/access_api.php'],
        ];
    }

    /** PORTAL_API_SCOPES: 저장소(vendor·tests·숨은 폴더 제외)에서 이 세 파일만 이 값으로 선언 */
    public function test_선언_파일()
    {
        $root = dirname(__DIR__, 2);
        $files = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            fn($f) => $f->isDir()
                ? $f->getFilename()[0] !== '.' && !in_array($f->getFilename(), ['vendor', 'tests', 'var', 'node_modules'], true)
                : str_ends_with($f->getFilename(), '.php')
        ));

        $found = [];
        foreach ($files as $file) {
            if (preg_match_all('/^.*\b(?:const\s+PORTAL_API_SCOPES\b|define\s*\(\s*[\'"]PORTAL_API_SCOPES\b).*$/m', file_get_contents($file->getPathname()), $m)) {
                $found[substr($file->getPathname(), strlen($root) + 1)] = $m[0];
            }
        }
        ksort($found);

        $this->assertSame([
            'access/access_api.php' => ["const PORTAL_API_SCOPES = ['GET' => 'envhub.read'];"],
            'api/me.php' => ["const PORTAL_API_SCOPES = ['GET' => 'me'];"],
            'schooltodo/api.php' => ["const PORTAL_API_SCOPES = ['GET' => 'tasksheet.read'];"],
        ], $found);
    }

    /** PORTAL_API_SCOPES: 선언이 그 파일의 어떤 require·include 보다 앞 */
    #[DataProvider('declared_files')]
    public function test_선언_require_앞($file)
    {
        $src = file_get_contents(dirname(__DIR__, 2) . '/' . $file);
        preg_match('/\b(?:require|include)(?:_once)?\b/', $src, $m, PREG_OFFSET_CAPTURE);

        $this->assertLessThan($m[0][1], strpos($src, 'const PORTAL_API_SCOPES'));
    }
}
