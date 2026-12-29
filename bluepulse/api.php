<?php
/** 경로는 lib/http.php 의 bpulse_route() 를 본다. 브라우저 로그인만 받는다. */
require_once __DIR__ . '/bootstrap.php';

try {
    $req = bpulse_request_from_globals();
} catch (BpulseError $e) {
    bpulse_send(bpulse_json(['detail' => $e->getMessage()], $e->status));
    exit;
}

$identity = bpulse_identity();
if ($identity) bpulse_migrate(portal_db());
bpulse_send(bpulse_handle(bpulse_ctx($identity), $req));
