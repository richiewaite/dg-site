<?php
// Temporary: reports why PHP can't store uploaded files (error 6). Remove once uploads work again.
header('Content-Type: application/json');
header('Cache-Control: no-store');
if (!hash_equals('a63c6062259b33f441b83d4bdc31400f68f92849df7b3a301a90f005b1ee112a', hash('sha256', (string)($_POST['key'] ?? '')))) { http_response_code(404); exit; }
function look($d) {
    if (!$d) return ['dir' => $d];
    $r = ['dir' => $d, 'is_dir' => is_dir($d), 'parent' => is_dir(dirname($d)), 'writable' => is_writable($d)];
    $f = rtrim($d, '/\\') . DIRECTORY_SEPARATOR . 'dgchk' . bin2hex(random_bytes(4));
    $r['write'] = @file_put_contents($f, 'x') === 1;
    if (!$r['write']) $r['err'] = error_get_last()['message'] ?? null;
    @unlink($f);
    $r['free_mb'] = ($x = @disk_free_space($d)) === false ? null : round($x / 1048576);
    return $r;
}
echo json_encode([
    'php' => PHP_VERSION, 'sapi' => PHP_SAPI,
    'upload' => look(ini_get('upload_tmp_dir')), 'sys' => look(sys_get_temp_dir()),
    'env' => [getenv('TEMP'), getenv('TMP')], 'basedir' => ini_get('open_basedir'),
    'site' => look(__DIR__), 'home' => look(dirname(__DIR__, 2)),
    'max' => [ini_get('upload_max_filesize'), ini_get('post_max_size'), ini_get('memory_limit')],
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
