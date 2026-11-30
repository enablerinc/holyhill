<?php
// GitHub → NAS 배포 (deploy_hook.php, deploy_admin.php 에서만 사용)
// - 반영된 버전과 GitHub main 사이에 바뀐 파일만 받아 덮어씀 (git 불필요)
// - 대상: 저장소의 app/html/ 아래 코드만. data/, config.php 는 절대 건드리지 않음
// - 순서: 전부 내려받기 → 쓰기 가능 확인 → 기존 파일 백업 → 교체 (중간 실패 시 아무것도 안 바꿈)
// - 직전 배포 되돌리기 지원, 기록은 data/deploy/log.txt
if (!defined('_GNUBOARD_')) exit;

define('DEPLOY_REPO', 'enablerinc/holyhill');
define('DEPLOY_BRANCH', 'main');
define('DEPLOY_DIR', G5_DATA_PATH.'/deploy');
define('DEPLOY_CONFIG', G5_DATA_PATH.'/deploy_config.php');
define('DEPLOY_KEEP_BACKUPS', 5);

function deploy_config()
{
    $cfg = array('secret' => '', 'token' => '', 'deployed_sha' => '', 'deployed_at' => '');
    if (is_file(DEPLOY_CONFIG)) {
        $c = include DEPLOY_CONFIG;
        if (is_array($c)) $cfg = array_merge($cfg, $c);
    }
    return $cfg;
}

function deploy_save_config($cfg)
{
    $php = "<?php\nif (!defined('_GNUBOARD_')) exit;\n// 배포 설정 (deploy_admin.php 에서 관리)\nreturn ".var_export($cfg, true).";\n";
    $tmp = DEPLOY_CONFIG.'.'.getmypid().'.tmp';
    if (@file_put_contents($tmp, $php, LOCK_EX) === false) return false;
    @chmod($tmp, 0600);
    return @rename($tmp, DEPLOY_CONFIG);
}

function deploy_log($line)
{
    @mkdir(DEPLOY_DIR, 0755, true);
    @file_put_contents(DEPLOY_DIR.'/log.txt', date('Y-m-d H:i:s').' '.$line."\n", FILE_APPEND | LOCK_EX);
}

function deploy_recent_log($n = 15)
{
    $f = DEPLOY_DIR.'/log.txt';
    if (!is_file($f)) return array();
    $lines = file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    return array_reverse(array_slice($lines, -$n));
}

// 저장소 경로 → 서버 경로 (허용되지 않으면 null)
function deploy_target_path($repo_path)
{
    if (strpos($repo_path, 'app/html/') !== 0) return null;
    $rel = substr($repo_path, strlen('app/html/'));
    if ($rel === '' || strpos($rel, '..') !== false || $rel[0] === '/' || strpos($rel, "\0") !== false) return null;
    if ($rel === 'config.php' || strpos($rel, 'data/') === 0 || strpos($rel, '.git/') === 0) return null;
    return G5_PATH.'/'.$rel;
}

function deploy_http($url, $cfg, $accept = 'application/vnd.github+json')
{
    $headers = array('Accept: '.$accept, 'User-Agent: holyhill-deploy', 'X-GitHub-Api-Version: 2022-11-28');
    if (!empty($cfg['token']) && strpos($url, 'https://api.github.com/') === 0) $headers[] = 'Authorization: Bearer '.$cfg['token'];
    $ch = curl_init($url);
    curl_setopt_array($ch, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_CONNECTTIMEOUT => 10,
                                 CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => $headers));
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return array($code, $body);
}

function deploy_head_sha($cfg)
{
    list($code, $body) = deploy_http('https://api.github.com/repos/'.DEPLOY_REPO.'/commits/'.DEPLOY_BRANCH, $cfg, 'application/vnd.github.sha');
    $sha = trim((string)$body);
    return ($code === 200 && preg_match('/^[0-9a-f]{40}$/', $sha)) ? $sha : null;
}

// base..head 사이에 바뀐 파일 → array(array('path','target','action'=>'write|delete'))
function deploy_changed_files($cfg, $base, $head, &$error)
{
    $list = array();
    for ($page = 1; $page <= 30; $page++) {
        list($code, $body) = deploy_http('https://api.github.com/repos/'.DEPLOY_REPO.'/compare/'.$base.'...'.$head.'?per_page=100&page='.$page, $cfg);
        $d = json_decode((string)$body, true);
        if ($code !== 200 || !is_array($d)) {
            $error = 'GitHub 비교 실패 (HTTP '.$code.')'.(isset($d['message']) ? ': '.$d['message'] : '');
            return null;
        }
        $files = isset($d['files']) ? $d['files'] : array();
        foreach ($files as $f) {
            if ($f['status'] === 'renamed' && !empty($f['previous_filename'])) {
                $list[$f['previous_filename']] = 'delete';
            }
            $list[$f['filename']] = ($f['status'] === 'removed') ? 'delete' : 'write';
        }
        if (count($files) < 100) break;
    }
    $out = array();
    foreach ($list as $path => $action) {
        $target = deploy_target_path($path);
        if ($target) $out[] = array('path' => $path, 'target' => $target, 'action' => $action);
    }
    return $out;
}

// 파일 내용을 동시에 내려받기 (raw.githubusercontent.com, 커밋 고정)
function deploy_download($files, $sha, $staging, &$error)
{
    $todo = array();
    foreach ($files as $i => $f) if ($f['action'] === 'write') $todo[$i] = $f;
    foreach (array_chunk($todo, 8, true) as $chunk) {
        $mh = curl_multi_init();
        $hs = array();
        foreach ($chunk as $i => $f) {
            $url = 'https://raw.githubusercontent.com/'.DEPLOY_REPO.'/'.$sha.'/'.implode('/', array_map('rawurlencode', explode('/', $f['path'])));
            $ch = curl_init($url);
            curl_setopt_array($ch, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 120,
                                         CURLOPT_HTTPHEADER => array('User-Agent: holyhill-deploy')));
            curl_multi_add_handle($mh, $ch);
            $hs[$i] = $ch;
        }
        do { $st = curl_multi_exec($mh, $running); if ($running) curl_multi_select($mh, 1.0); } while ($running && $st === CURLM_OK);
        foreach ($hs as $i => $ch) {
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $body = curl_multi_getcontent($ch);
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
            if ($code !== 200 || $body === null || $body === false) {
                curl_multi_close($mh);
                $error = '내려받기 실패: '.$files[$i]['path'].' (HTTP '.$code.')';
                return false;
            }
            $file = $staging.'/'.$i;
            if (@file_put_contents($file, $body) === false) { curl_multi_close($mh); $error = '임시 저장 실패'; return false; }
        }
        curl_multi_close($mh);
    }
    return true;
}

// 쓸 수 없는 경로 목록 (비어 있으면 OK)
function deploy_unwritable($files)
{
    $bad = array();
    foreach ($files as $f) {
        $t = $f['target'];
        if (file_exists($t)) {
            if (!is_writable($t) || !is_writable(dirname($t))) $bad[] = $f['path'];
        } else if ($f['action'] === 'write') {
            $d = dirname($t);
            while (!is_dir($d) && $d !== dirname($d)) $d = dirname($d);
            if (!is_writable($d)) $bad[] = $f['path'];
        }
    }
    return $bad;
}

// 코드 폴더 쓰기 권한 점검 (관리 화면용)
function deploy_write_check()
{
    $probe = array(G5_PATH, G5_PATH.'/bbs', G5_PATH.'/extend', G5_PATH.'/js', G5_PATH.'/img', G5_PATH.'/bbs/index.php');
    $bad = array();
    foreach ($probe as $p) if (file_exists($p) && !is_writable($p)) $bad[] = str_replace(G5_PATH, 'app/html', $p);
    if (!is_dir(DEPLOY_DIR)) @mkdir(DEPLOY_DIR, 0755, true);
    if (!is_writable(DEPLOY_DIR)) $bad[] = 'app/html/data/deploy';
    return $bad;
}

function deploy_rrmdir($dir)
{
    if (!is_dir($dir)) return;
    foreach (scandir($dir) as $e) {
        if ($e === '.' || $e === '..') continue;
        $p = $dir.'/'.$e;
        is_dir($p) && !is_link($p) ? deploy_rrmdir($p) : @unlink($p);
    }
    @rmdir($dir);
}

function deploy_opcache_reset($path)
{
    if (function_exists('opcache_invalidate') && substr($path, -4) === '.php') @opcache_invalidate($path, true);
}

// 배포 실행. $base 를 주면 그 버전을 기준으로 (처음 한 번)
// 반환: array('ok'=>bool, 'message'=>..., 'from'=>sha, 'to'=>sha, 'count'=>n)
function deploy_run($trigger, $head = null, $base = null, $wait = 0)
{
    @mkdir(DEPLOY_DIR, 0755, true);
    $lock = @fopen(DEPLOY_DIR.'/lock', 'c');
    $got = $lock && flock($lock, LOCK_EX | LOCK_NB);
    // 앞선 배포가 끝나길 기다림 (연달아 올라온 경우)
    for ($t = 0; !$got && $lock && $t < $wait; $t += 2) { sleep(2); $got = flock($lock, LOCK_EX | LOCK_NB); }
    if (!$got) return array('ok' => false, 'message' => '다른 배포가 진행 중입니다.');
    @set_time_limit(300);

    $result = deploy_run_locked($trigger, $head, $base);
    deploy_log(($result['ok'] ? '성공' : '실패').' ['.$trigger.'] '
        .(isset($result['from']) ? substr($result['from'], 0, 7) : '-').' → '.(isset($result['to']) ? substr($result['to'], 0, 7) : '-')
        .' 파일 '.(isset($result['count']) ? $result['count'] : 0).'개: '.$result['message']);

    flock($lock, LOCK_UN);
    fclose($lock);
    return $result;
}

function deploy_run_locked($trigger, $head, $base)
{
    $cfg = deploy_config();
    $from = $base ? $base : $cfg['deployed_sha'];
    if (!$from) return array('ok' => false, 'message' => '기준 버전이 없습니다. 관리 화면에서 처음 한 번 기준 버전을 정해주세요.');

    if (!$head) $head = deploy_head_sha($cfg);
    if (!$head || !preg_match('/^[0-9a-f]{40}$/', $head)) return array('ok' => false, 'message' => 'GitHub 최신 버전을 확인하지 못했습니다.', 'from' => $from);
    if ($head === $from) return array('ok' => true, 'message' => '이미 최신입니다.', 'from' => $from, 'to' => $head, 'count' => 0);

    $error = '';
    $files = deploy_changed_files($cfg, $from, $head, $error);
    if ($files === null) return array('ok' => false, 'message' => $error, 'from' => $from, 'to' => $head);

    $result = array('from' => $from, 'to' => $head, 'count' => count($files));
    if (!$files) {
        $cfg['deployed_sha'] = $head; $cfg['deployed_at'] = date('Y-m-d H:i:s');
        deploy_save_config($cfg);
        return $result + array('ok' => true, 'message' => '사이트 코드 변경 없음 (버전만 갱신)');
    }

    $bad = deploy_unwritable($files);
    if ($bad) return $result + array('ok' => false, 'message' => '쓰기 권한이 없습니다: '.implode(', ', array_slice($bad, 0, 5)));

    // 1) 전부 내려받기 (실패하면 아무것도 바꾸지 않음)
    $stamp = date('Ymd-His').'-'.substr($head, 0, 7);
    $staging = DEPLOY_DIR.'/staging-'.$stamp;
    @mkdir($staging, 0755, true);
    if (!deploy_download($files, $head, $staging, $error)) {
        deploy_rrmdir($staging);
        return $result + array('ok' => false, 'message' => $error);
    }

    // 2) 기존 파일 백업
    $backup = DEPLOY_DIR.'/backup-'.$stamp;
    $manifest = array('from' => $from, 'to' => $head, 'at' => date('Y-m-d H:i:s'), 'restore' => array(), 'remove' => array());
    foreach ($files as $f) {
        if (is_file($f['target'])) {
            $b = $backup.'/'.$f['path'];
            @mkdir(dirname($b), 0755, true);
            if (!@copy($f['target'], $b)) {
                deploy_rrmdir($staging); deploy_rrmdir($backup);
                return $result + array('ok' => false, 'message' => '백업 실패: '.$f['path']);
            }
            $manifest['restore'][] = $f['path'];
        } else if ($f['action'] === 'write') {
            $manifest['remove'][] = $f['path'];   // 새로 생기는 파일 (되돌릴 때 지움)
        }
    }
    @mkdir($backup, 0755, true);
    file_put_contents($backup.'/manifest.json', json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

    // 3) 교체 (파일마다 임시 파일에 쓰고 이름 바꾸기)
    $done = 0;
    foreach ($files as $i => $f) {
        $t = $f['target'];
        if ($f['action'] === 'delete') {
            if (is_file($t)) @unlink($t);
        } else {
            @mkdir(dirname($t), 0755, true);
            $tmp = $t.'.deploy-tmp';
            $perm = is_file($t) ? (fileperms($t) & 0777) : 0644;
            if (!@copy($staging.'/'.$i, $tmp) || !@rename($tmp, $t)) {
                @unlink($tmp);
                deploy_rrmdir($staging);
                $restored = deploy_restore($backup);
                return $result + array('ok' => false, 'message' => '교체 중 실패: '.$f['path'].($restored ? ' (원래대로 되돌림)' : ' (되돌리기도 실패 - 확인 필요)'));
            }
            @chmod($t, $perm);
        }
        deploy_opcache_reset($t);
        $done++;
    }
    deploy_rrmdir($staging);

    $cfg = deploy_config();
    $cfg['deployed_sha'] = $head;
    $cfg['deployed_at'] = date('Y-m-d H:i:s');
    deploy_save_config($cfg);
    deploy_prune_backups();

    return $result + array('ok' => true, 'message' => '반영 완료');
}

// 백업 폴더 내용으로 되돌리기
function deploy_restore($backup)
{
    $m = @json_decode(@file_get_contents($backup.'/manifest.json'), true);
    if (!is_array($m)) return false;
    $ok = true;
    foreach ($m['restore'] as $path) {
        $t = deploy_target_path($path);
        if (!$t) continue;
        @mkdir(dirname($t), 0755, true);
        if (!@copy($backup.'/'.$path, $t)) $ok = false;
        deploy_opcache_reset($t);
    }
    foreach ($m['remove'] as $path) {
        $t = deploy_target_path($path);
        if ($t && is_file($t)) { @unlink($t); deploy_opcache_reset($t); }
    }
    return $ok ? $m : false;
}

function deploy_backups()
{
    $list = glob(DEPLOY_DIR.'/backup-*', GLOB_ONLYDIR);
    rsort($list);
    return $list ? $list : array();
}

function deploy_prune_backups()
{
    foreach (array_slice(deploy_backups(), DEPLOY_KEEP_BACKUPS) as $old) deploy_rrmdir($old);
}

// 직전 배포 되돌리기
function deploy_rollback()
{
    @mkdir(DEPLOY_DIR, 0755, true);
    $lock = @fopen(DEPLOY_DIR.'/lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) return array('ok' => false, 'message' => '다른 배포가 진행 중입니다.');

    $backups = deploy_backups();
    $cfg = deploy_config();
    $res = array('ok' => false, 'message' => '되돌릴 배포가 없습니다.');
    foreach ($backups as $b) {
        $m = @json_decode(@file_get_contents($b.'/manifest.json'), true);
        if (!is_array($m) || $m['to'] !== $cfg['deployed_sha']) continue;   // 지금 반영된 버전의 백업만
        if (deploy_restore($b)) {
            $cfg['deployed_sha'] = $m['from'];
            $cfg['deployed_at'] = date('Y-m-d H:i:s');
            deploy_save_config($cfg);
            deploy_rrmdir($b);
            $res = array('ok' => true, 'message' => substr($m['to'], 0, 7).' → '.substr($m['from'], 0, 7).' 로 되돌림');
        } else {
            $res = array('ok' => false, 'message' => '되돌리기 실패');
        }
        break;
    }
    deploy_log(($res['ok'] ? '성공' : '실패').' [되돌리기] '.$res['message']);
    flock($lock, LOCK_UN);
    fclose($lock);
    return $res;
}
