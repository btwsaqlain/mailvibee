<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('APP_SECRET', bin2hex(random_bytes(32)));
require __DIR__ . '/../includes/worker_auth.php';
require __DIR__ . '/../includes/mail_body.php';

function checkResult(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException($label);
}

$now = time();
$_SERVER['HTTP_X_WORKER_TIME'] = (string)$now;
$_SERVER['HTTP_X_WORKER_SIGNATURE'] = workerSignature(7, $now);
checkResult(signedWorkerRequest(7), 'Matching campaign');
checkResult(!signedWorkerRequest(8), 'Campaign isolation');
$_SERVER['HTTP_X_WORKER_TIME'] = (string)($now - 120);
$_SERVER['HTTP_X_WORKER_SIGNATURE'] = workerSignature(7, $now - 120);
checkResult(!signedWorkerRequest(7), 'Expired request');

$body = renderMailBody('<p class="blue">Hello <b>Alex</b></p>');
checkResult(strpos($body, 'Alex') !== false && strpos($body, 'class=') === false, 'Message formatting');
checkResult(renderMailBody('') === '', 'Empty message');
echo "Smoke checks passed.\n";