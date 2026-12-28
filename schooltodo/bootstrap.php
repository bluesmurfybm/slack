<?php

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/guard.php';
require_once __DIR__ . '/lib/http.php';
require_once __DIR__ . '/lib/access.php';
require_once __DIR__ . '/lib/sheets.php';
require_once __DIR__ . '/lib/stages.php';
require_once __DIR__ . '/lib/cells.php';
require_once __DIR__ . '/lib/schools.php';
require_once __DIR__ . '/lib/workers.php';
require_once __DIR__ . '/routes/identity.php';
require_once __DIR__ . '/routes/sheets.php';
require_once __DIR__ . '/routes/schools.php';

date_default_timezone_set('Asia/Seoul');
