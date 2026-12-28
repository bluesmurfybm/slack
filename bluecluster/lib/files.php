<?php
/**
 * 시도 결과 원본 파일.
 */

/**
 * 시도 결과를 쌓는 폴더.
 * @param array|null $portal 포털 설정
 * @return string
 */
function bcl_files_dir($portal = null)
{
    $portal = $portal ?? require __DIR__ . '/../../config.php';
    return rtrim($portal['bluecluster']['files_dir'] ?? BCL_FILES_DIR_DEFAULT, '/');
}

/**
 * 결과 폴더를 준비한다.
 * @param string $dir
 * @return bool 쓸 수 있으면 true
 */
function bcl_files_prepare_dir($dir)
{
    @mkdir($dir, 0775, true);
    return is_dir($dir) && is_writable($dir);
}

/**
 * 시도 결과 원본을 저장한다.
 * @param string $files_dir
 * @param string $job_key
 * @param string $piece_key
 * @param int $attempt_no
 * @param string $result
 * @param string $patch
 * @param string $log_json
 * @return string[] ['result_path' => 경로, 'patch_path' => 경로, 'log_path' => 경로]
 * @throws BclApiError 폴더나 파일에 쓸 수 없을 때
 */
function bcl_files_save_attempt($files_dir, $job_key, $piece_key, $attempt_no, $result, $patch, $log_json)
{
    $dir = $files_dir . '/' . $job_key;
    if (!bcl_files_prepare_dir($dir)) {
        error_log('[bluecluster] 결과 폴더에 쓸 수 없음: ' . $dir);
        throw new BclApiError(500, '결과 파일을 저장하지 못했습니다');
    }

    $stem = "{$dir}/{$piece_key}-{$attempt_no}";
    $files = [
        'result_path' => [$stem . '.result.txt', $result],
        'patch_path' => [$stem . '.patch', $patch],
        'log_path' => [$stem . '.log.json', $log_json],
    ];
    foreach ($files as [$path, $bytes]) {
        if (@file_put_contents($path, $bytes) !== strlen($bytes)) {
            error_log('[bluecluster] 결과 파일을 쓰지 못함: ' . $path);
            throw new BclApiError(500, '결과 파일을 저장하지 못했습니다');
        }
    }

    return array_map(fn($file) => $file[0], $files);
}

/**
 * 시도의 실시간 출력 파일 경로.
 * @param string $files_dir
 * @param string $job_key
 * @param string $piece_key
 * @param int $attempt_no
 * @return string
 */
function bcl_files_live_path($files_dir, $job_key, $piece_key, $attempt_no)
{
    return "{$files_dir}/{$job_key}/{$piece_key}-{$attempt_no}.live.txt";
}

/**
 * 실시간 출력 파일의 크기.
 * @param string $path
 * @return int 파일이 없으면 0
 */
function bcl_files_live_size($path)
{
    clearstatcache(true, $path);
    return is_file($path) ? filesize($path) : 0;
}

/**
 * 실시간 출력 끝에 글을 붙인다.
 * @param string $path
 * @param int $offset 붙일 자리(바이트)
 * @param string $text UTF-8 글
 * @return array{size: int, full: bool}
 * @throws BclApiError 폴더나 파일에 쓸 수 없을 때
 */
function bcl_files_live_append($path, $offset, $text)
{
    if (!bcl_files_prepare_dir(dirname($path))) {
        error_log('[bluecluster] 결과 폴더에 쓸 수 없음: ' . dirname($path));
        throw new BclApiError(500, '실시간 출력을 저장하지 못했습니다');
    }

    $size = bcl_files_live_size($path);
    if ($offset === $size && $size < BCL_LIVE_MAX_BYTES) {
        $bytes = mb_strcut($text, 0, BCL_LIVE_MAX_BYTES - $size, 'UTF-8');
        if (@file_put_contents($path, $bytes, FILE_APPEND) !== strlen($bytes)) {
            error_log('[bluecluster] 실시간 출력을 쓰지 못함: ' . $path);
            throw new BclApiError(500, '실시간 출력을 저장하지 못했습니다');
        }
        $size = bcl_files_live_size($path);
    }

    // 글자 경계에서 자르면 한도보다 몇 바이트 모자란 채로 더 못 붙일 수 있다
    return ['size' => $size, 'full' => $size > BCL_LIVE_MAX_BYTES - 4];
}

/**
 * 저장된 경로가 기준 폴더 안의 실제 파일이면 그 경로를 돌려준다.
 * @param string|null $stored 저장된 경로
 * @param string|false $base 기준 폴더의 realpath
 * @return string|null
 */
function bcl_files_safe_path($stored, $base)
{
    if (!$stored || $base === false) return null;

    $path = realpath($stored);
    if ($path === false) return null;

    return strpos($path, $base . DIRECTORY_SEPARATOR) === 0 && is_file($path) ? $path : null;
}

/**
 * 글의 뒤쪽 $max 바이트만 남긴다. 글자 중간에서 자르지 않는다.
 * @param string $text UTF-8 글
 * @param int $max 남길 최대 바이트
 * @return array{text: string, truncated: bool}
 */
function bcl_files_tail($text, $max)
{
    if (strlen($text) <= $max) return ['text' => $text, 'truncated' => false];

    // 잘린 글자의 남은 바이트가 앞에 붙어 있으면 버린다
    return ['text' => preg_replace('/^[\x80-\xBF]+/', '', substr($text, -$max)), 'truncated' => true];
}
