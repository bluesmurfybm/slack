<?php
$qs = $_SERVER['QUERY_STRING'] ?? '';
header('Location: ../stats.php' . ($qs !== '' ? "?{$qs}" : ''));
exit;
