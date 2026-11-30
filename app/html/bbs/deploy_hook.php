<?php
// GitHub 웹훅 → 자동 배포
// GitHub 이 main 에 새 커밋이 올라올 때만 호출. 비밀값 서명(X-Hub-Signature-256)이 맞아야 동작
include_once('./_common.php');
include_once(G5_BBS_PATH.'/deploy.lib.php');

function hook_reply($code, $text)
{
    http_response_code($code);
    header('Content-Type: text/plain; charset=utf-8');
    echo $text;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') { hook_reply(405, 'POST only'); exit; }

$cfg = deploy_config();
$body = file_get_contents('php://input');
$sig = isset($_SERVER['HTTP_X_HUB_SIGNATURE_256']) ? $_SERVER['HTTP_X_HUB_SIGNATURE_256'] : '';
if (!$cfg['secret'] || !$sig || !hash_equals('sha256='.hash_hmac('sha256', $body, $cfg['secret']), $sig)) {
    deploy_log('거부 [웹훅] 서명 불일치');
    hook_reply(403, 'invalid signature');
    exit;
}

$event = isset($_SERVER['HTTP_X_GITHUB_EVENT']) ? $_SERVER['HTTP_X_GITHUB_EVENT'] : '';
if ($event === 'ping') { hook_reply(200, 'pong'); exit; }
if ($event !== 'push') { hook_reply(202, 'ignored event'); exit; }

$payload = json_decode($body, true);
if (!is_array($payload) || (isset($payload['ref']) ? $payload['ref'] : '') !== 'refs/heads/'.DEPLOY_BRANCH) {
    hook_reply(202, 'ignored branch');
    exit;
}

// GitHub 은 10초 안에 응답을 기다리므로 먼저 응답하고 배포는 그 뒤에
hook_reply(202, 'deploy started');
if (session_status() === PHP_SESSION_ACTIVE) @session_write_close();
if (function_exists('fastcgi_finish_request')) @fastcgi_finish_request();
@ignore_user_abort(true);

// 웹훅에 적힌 커밋이 아니라 그 시점의 GitHub 최신 버전으로 (연달아 올라와도 결국 최신으로 맞춰짐)
deploy_run('웹훅', null, null, 90);
