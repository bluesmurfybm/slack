<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }

require_once dirname(__DIR__) . '/bootstrap.php';

$lock = fopen(sys_get_temp_dir() . '/schooltodo_workers.lock', 'c');
if (!flock($lock, LOCK_EX | LOCK_NB)) exit(0);

$config = schooltodo_config_from_portal();
$pdo = schooltodo_connect($config);
schooltodo_migrate($pdo);

$counts = schooltodo_workers_tick(
    ['config' => $config, 'pdo' => $pdo],
    fn($worker, $input) => schooltodo_worker_exec($config['python'], dirname(__DIR__) . '/workers', $worker, $input),
    date('Y-m-d H:i:s')
);
if (array_sum($counts)) echo date('Y-m-d H:i:s') . ' ' . json_encode($counts) . "\n";
