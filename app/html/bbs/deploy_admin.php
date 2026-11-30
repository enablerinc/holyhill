<?php
// 배포 관리 (최고관리자 전용): 상태, 업데이트 적용, 되돌리기, 웹훅 설정
include_once('./_common.php');
include_once(G5_BBS_PATH.'/deploy.lib.php');

if ($is_admin !== 'super') {
    alert('최고관리자만 사용할 수 있습니다.', G5_BBS_URL.'/index.php');
}

$cfg = deploy_config();
// 웹훅 비밀값은 처음 열 때 자동 생성
if (!$cfg['secret']) {
    $cfg['secret'] = bin2hex(random_bytes(20));
    deploy_save_config($cfg);
}

$msg = '';
$msg_ok = true;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = isset($_POST['token']) ? $_POST['token'] : '';
    if (!$token || !hash_equals((string)get_session('ss_deploy_token'), $token)) {
        $msg = '보안 확인에 실패했습니다. 화면을 새로고침한 뒤 다시 시도해 주세요.'; $msg_ok = false;
    } else {
        $action = isset($_POST['action']) ? $_POST['action'] : '';
        if ($action === 'base') {
            $ref = preg_replace('/[^0-9a-f]/', '', strtolower(isset($_POST['base']) ? $_POST['base'] : ''));
            list($code, $body) = deploy_http('https://api.github.com/repos/'.DEPLOY_REPO.'/commits/'.$ref, $cfg, 'application/vnd.github.sha');
            $sha = trim((string)$body);
            if (strlen($ref) >= 7 && $code === 200 && preg_match('/^[0-9a-f]{40}$/', $sha)) {
                $cfg['deployed_sha'] = $sha; $cfg['deployed_at'] = date('Y-m-d H:i:s');
                deploy_save_config($cfg);
                deploy_log('설정 [기준 버전] '.substr($sha, 0, 7));
                $msg = '기준 버전을 '.substr($sha, 0, 7).' 로 정했습니다.';
            } else {
                $msg = 'GitHub 에서 그 버전을 찾지 못했습니다.'; $msg_ok = false;
            }
        } else if ($action === 'deploy') {
            $r = deploy_run('수동');
            $msg = $r['message'].(isset($r['count']) && $r['count'] ? ' (파일 '.$r['count'].'개)' : ''); $msg_ok = $r['ok'];
        } else if ($action === 'rollback') {
            $r = deploy_rollback();
            $msg = $r['message']; $msg_ok = $r['ok'];
        } else if ($action === 'secret') {
            $cfg['secret'] = bin2hex(random_bytes(20));
            deploy_save_config($cfg);
            deploy_log('설정 [웹훅 비밀값 변경]');
            $msg = '웹훅 비밀값을 새로 만들었습니다. GitHub 웹훅 설정의 Secret 도 바꿔주세요.';
        }
        $cfg = deploy_config();
    }
}

set_session('ss_deploy_token', $form_token = bin2hex(random_bytes(16)));

// 상태
$write_bad = deploy_write_check();
$head = deploy_head_sha($cfg);
$pending = array();
$pending_error = '';
if ($cfg['deployed_sha'] && $head && $head !== $cfg['deployed_sha']) {
    $pending = deploy_changed_files($cfg, $cfg['deployed_sha'], $head, $pending_error);
}
$can_rollback = false;
foreach (deploy_backups() as $b) {
    $m = @json_decode(@file_get_contents($b.'/manifest.json'), true);
    if (is_array($m) && $m['to'] === $cfg['deployed_sha']) { $can_rollback = $m; break; }
}
// 사이트는 https 로 서비스되므로 웹훅 주소도 https
$hook_url = 'https://'.preg_replace('/[^a-z0-9.\-:]/i', '', $_SERVER['HTTP_HOST']).holyhill_url_path(G5_BBS_URL.'/deploy_hook.php');
$short = function ($s) { return $s ? substr($s, 0, 7) : '-'; };
$commit_link = function ($s) use ($short) {
    return $s ? '<a class="font-mono text-purple-700 underline" target="_blank" rel="noopener" href="https://github.com/'.DEPLOY_REPO.'/commit/'.$s.'">'.$short($s).'</a>' : '-';
};
?>
<!DOCTYPE html>
<html lang="ko">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>배포 관리</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script>window.FontAwesomeConfig = { autoReplaceSvg: 'nest' };</script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/js/all.min.js" crossorigin="anonymous" referrerpolicy="no-referrer"></script>
    <link href="https://fonts.googleapis.com/css2?family=Pretendard:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <style>body { font-family: 'Pretendard', -apple-system, BlinkMacSystemFont, sans-serif; background: #EEF3F8; }</style>
</head>
<body class="min-h-screen">
<header class="fixed top-0 w-full bg-white/95 backdrop-blur-sm z-50 border-b border-gray-200">
    <div class="max-w-2xl mx-auto flex items-center justify-between px-4 py-3">
        <a href="<?php echo G5_BBS_URL; ?>/mypage.php" class="w-8 text-gray-700"><i class="fa-solid fa-arrow-left text-xl"></i></a>
        <h1 class="text-base font-semibold text-gray-800">배포 관리</h1>
        <div class="w-8"></div>
    </div>
</header>

<main class="pt-16 pb-24 max-w-2xl mx-auto px-4 space-y-4">

    <?php if ($msg) { ?>
    <div class="mt-4 rounded-xl p-3 text-sm <?php echo $msg_ok ? 'bg-green-50 text-green-800 border border-green-200' : 'bg-red-50 text-red-800 border border-red-200'; ?>">
        <?php echo get_text($msg); ?>
    </div>
    <?php } ?>

    <!-- 상태 -->
    <section class="mt-4 bg-white rounded-2xl shadow-sm p-4 text-sm">
        <h2 class="font-semibold text-gray-800 mb-3"><i class="fa-solid fa-server text-purple-600 mr-1"></i> 상태</h2>
        <dl class="grid grid-cols-[7rem_1fr] gap-y-2">
            <dt class="text-gray-500">서버에 반영됨</dt>
            <dd><?php echo $commit_link($cfg['deployed_sha']); ?> <span class="text-gray-400"><?php echo get_text($cfg['deployed_at']); ?></span></dd>
            <dt class="text-gray-500">GitHub 최신</dt>
            <dd><?php echo $head ? $commit_link($head) : '<span class="text-red-600">확인 실패 (서버의 인터넷 연결 확인)</span>'; ?></dd>
            <dt class="text-gray-500">코드 폴더 쓰기</dt>
            <dd><?php echo $write_bad ? '<span class="text-red-600 font-medium">권한 없음: '.get_text(implode(', ', $write_bad)).'</span>' : '<span class="text-green-700 font-medium">가능</span>'; ?></dd>
        </dl>
        <?php if ($write_bad) { ?>
        <p class="mt-3 text-xs text-red-700 bg-red-50 rounded-lg p-2">NAS 에서 프로젝트의 app/html 폴더에 웹 서버(PHP 컨테이너) 쓰기 권한을 주어야 자동 반영이 됩니다. 이 화면을 캡처해서 보내주시면 방법을 안내해 드리겠습니다.</p>
        <?php } ?>
    </section>

    <?php if (!$cfg['deployed_sha']) { ?>
    <!-- 처음 한 번: 기준 버전 -->
    <section class="bg-white rounded-2xl shadow-sm p-4 text-sm">
        <h2 class="font-semibold text-gray-800 mb-1"><i class="fa-solid fa-flag text-purple-600 mr-1"></i> 처음 한 번: 기준 버전 정하기</h2>
        <p class="text-gray-600 mb-3">지금 서버에 올라가 있는 버전입니다. 이 버전 이후에 바뀐 파일만 받아옵니다.
            마지막으로 직접 올리신 압축 파일(4단계 푸시 알림)의 버전 <b class="font-mono">7158512</b> 을 넣어 두었습니다.</p>
        <form method="post" class="flex gap-2">
            <input type="hidden" name="token" value="<?php echo $form_token; ?>">
            <input type="hidden" name="action" value="base">
            <input name="base" value="7158512" class="flex-1 font-mono border rounded-lg px-3 py-2">
            <button class="px-4 py-2 rounded-lg bg-purple-600 text-white font-semibold">정하기</button>
        </form>
    </section>
    <?php } else { ?>
    <!-- 업데이트 -->
    <section class="bg-white rounded-2xl shadow-sm p-4 text-sm">
        <h2 class="font-semibold text-gray-800 mb-3"><i class="fa-solid fa-cloud-arrow-down text-purple-600 mr-1"></i> 업데이트</h2>
        <?php if ($pending_error) { ?>
            <p class="text-red-600"><?php echo get_text($pending_error); ?></p>
        <?php } else if ($head && $head !== $cfg['deployed_sha']) { ?>
            <p class="text-gray-700 mb-2">반영할 파일 <b><?php echo count($pending); ?></b>개</p>
            <ul class="max-h-48 overflow-y-auto text-xs font-mono bg-gray-50 rounded-lg p-2 mb-3 space-y-0.5">
                <?php foreach ($pending as $f) { ?>
                <li><?php echo $f['action'] === 'delete' ? '<span class="text-red-600">삭제</span>' : '<span class="text-green-700">반영</span>'; ?> <?php echo get_text(substr($f['path'], strlen('app/html/'))); ?></li>
                <?php } ?>
            </ul>
        <?php } else if ($head) { ?>
            <p class="text-green-700 mb-3">최신 버전입니다.</p>
        <?php } ?>
        <div class="flex gap-2">
            <form method="post" class="flex-1" onsubmit="this.querySelector('button').disabled=true; this.querySelector('button').textContent='적용 중…';">
                <input type="hidden" name="token" value="<?php echo $form_token; ?>">
                <input type="hidden" name="action" value="deploy">
                <button class="w-full py-2.5 rounded-xl bg-purple-600 text-white font-semibold disabled:opacity-60" <?php echo ($write_bad || !$head || $head === $cfg['deployed_sha']) ? 'disabled' : ''; ?>>업데이트 적용</button>
            </form>
            <form method="post" class="flex-1" onsubmit="return confirm('직전 배포 전 상태로 되돌릴까요?');">
                <input type="hidden" name="token" value="<?php echo $form_token; ?>">
                <input type="hidden" name="action" value="rollback">
                <button class="w-full py-2.5 rounded-xl border border-gray-300 text-gray-700 font-semibold disabled:opacity-40" <?php echo $can_rollback ? '' : 'disabled'; ?>>
                    되돌리기<?php echo $can_rollback ? ' ('.$short($can_rollback['from']).')' : ''; ?>
                </button>
            </form>
        </div>
    </section>
    <?php } ?>

    <!-- 자동 반영 (GitHub 웹훅) -->
    <section class="bg-white rounded-2xl shadow-sm p-4 text-sm">
        <h2 class="font-semibold text-gray-800 mb-1"><i class="fa-brands fa-github text-purple-600 mr-1"></i> 자동 반영 (GitHub 웹훅)</h2>
        <p class="text-gray-600 mb-3">GitHub 저장소 → Settings → Webhooks → <b>Add webhook</b> 에 아래 값을 넣으면, main 에 새 버전이 올라올 때마다 자동으로 반영됩니다.</p>
        <label class="block text-xs text-gray-500">Payload URL</label>
        <div class="flex gap-2 mb-2"><input readonly id="hook-url" value="<?php echo get_text($hook_url); ?>" class="flex-1 font-mono text-xs border rounded-lg px-2 py-2 bg-gray-50">
            <button type="button" onclick="copyVal('hook-url', this)" class="px-3 rounded-lg border text-xs">복사</button></div>
        <label class="block text-xs text-gray-500">Content type</label>
        <p class="font-mono text-xs mb-2">application/json</p>
        <label class="block text-xs text-gray-500">Secret</label>
        <div class="flex gap-2 mb-2"><input readonly id="hook-secret" value="<?php echo get_text($cfg['secret']); ?>" class="flex-1 font-mono text-xs border rounded-lg px-2 py-2 bg-gray-50">
            <button type="button" onclick="copyVal('hook-secret', this)" class="px-3 rounded-lg border text-xs">복사</button></div>
        <p class="text-xs text-gray-500 mb-3">이벤트는 <b>Just the push event</b> 를 선택하세요. 이 비밀값은 다른 사람에게 보여주지 마세요.</p>
        <form method="post" onsubmit="return confirm('비밀값을 바꾸면 GitHub 웹훅의 Secret 도 바꿔야 합니다. 계속할까요?');">
            <input type="hidden" name="token" value="<?php echo $form_token; ?>">
            <input type="hidden" name="action" value="secret">
            <button class="text-xs text-gray-500 underline">비밀값 새로 만들기</button>
        </form>
    </section>

    <!-- 기록 -->
    <section class="bg-white rounded-2xl shadow-sm p-4 text-sm">
        <h2 class="font-semibold text-gray-800 mb-2"><i class="fa-solid fa-clock-rotate-left text-purple-600 mr-1"></i> 최근 기록</h2>
        <?php $log = deploy_recent_log(); if (!$log) { ?>
            <p class="text-gray-400">아직 기록이 없습니다.</p>
        <?php } else { ?>
            <ul class="text-xs font-mono space-y-1 text-gray-700">
                <?php foreach ($log as $line) { ?>
                <li class="<?php echo strpos($line, ' 실패 ') !== false || strpos($line, ' 거부 ') !== false ? 'text-red-600' : ''; ?>"><?php echo get_text($line); ?></li>
                <?php } ?>
            </ul>
        <?php } ?>
    </section>
</main>

<script>
function copyVal(id, btn) {
    const el = document.getElementById(id);
    el.select();
    (navigator.clipboard ? navigator.clipboard.writeText(el.value) : Promise.reject()).catch(() => document.execCommand('copy'));
    btn.textContent = '복사됨';
    setTimeout(() => btn.textContent = '복사', 1500);
}
</script>
</body>
</html>
