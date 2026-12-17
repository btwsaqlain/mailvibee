<?php
function workerSignature(int $id, int $time): string {
    return hash_hmac('sha256', "worker-resume:$id:$time", APP_SECRET);
}

function workerHeaders(int $id): array {
    $time = time();
    return ["X-Worker-Time: $time", 'X-Worker-Signature: ' . workerSignature($id, $time)];
}

function signedWorkerRequest(int $id): bool {
    $time = (int)($_SERVER['HTTP_X_WORKER_TIME'] ?? 0);
    return abs(time() - $time) <= 60
        && hash_equals(workerSignature($id, $time), $_SERVER['HTTP_X_WORKER_SIGNATURE'] ?? '');
}

function requireWorkerPost(): void {
    if (empty($_SESSION['user_id'])) jsonResponse(['error' => 'Sign in required'], 401);
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        header('Allow: POST');
        jsonResponse(['error' => 'POST required'], 405);
    }
    verifyCsrf();
    session_write_close();
}