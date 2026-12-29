<?php
date_default_timezone_set('Asia/Seoul');

require_once __DIR__ . '/../core/db.php';
require_once __DIR__ . '/../core/crypto.php';
require_once __DIR__ . '/../core/bot.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/guard.php';
require_once __DIR__ . '/lib/http.php';
require_once __DIR__ . '/lib/shares.php';
require_once __DIR__ . '/lib/weights.php';
require_once __DIR__ . '/lib/periods.php';
require_once __DIR__ . '/lib/collect.php';
require_once __DIR__ . '/lib/aliases.php';
require_once __DIR__ . '/lib/score.php';
require_once __DIR__ . '/lib/builds.php';
require_once __DIR__ . '/lib/cands.php';
require_once __DIR__ . '/lib/bonus.php';
require_once __DIR__ . '/lib/review.php';
require_once __DIR__ . '/lib/slackmap.php';
require_once __DIR__ . '/lib/passkey.php';
require_once __DIR__ . '/routes/periods.php';
require_once __DIR__ . '/routes/lock.php';
require_once __DIR__ . '/routes/review.php';
