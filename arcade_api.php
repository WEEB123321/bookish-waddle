<?php

/* ============================================================
 * BETA CELESTIAL · ARCADE API
 * Shared game store: everyone sees everyone's uploaded games.
 *  - ?act=list                         -> all games metadata
 *  - ?act=upload (chunked POST body)   -> store game html
 *  - ?act=file&id=xx                   -> serve game html
 *  - ?act=play&id=xx                   -> +1 view
 *  - ?act=delete&id=xx&uid=xx          -> delete own game
 * ============================================================ */

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('Access-Control-Allow-Origin: *');

$DIR = __DIR__ . '/arcade_data';
$IDX = $DIR . '/index.json';
$MAX = 30 * 1024 * 1024;   // 30MB
$CHUNK = 1024 * 1024;      // 1MB

if (!is_dir($DIR)) @mkdir($DIR, 0755, true);

function idxRead() {
    global $IDX;
    $j = @file_get_contents($IDX);
    $a = $j ? json_decode($j, true) : [];
    return is_array($a) ? $a : [];
}

function idxWrite($a) {
    global $IDX;
    $fp = @fopen($IDX, 'c');
    if (!$fp) return false;
    flock($fp, LOCK_EX);
    ftruncate($fp, 0);
    fwrite($fp, json_encode($a, JSON_UNESCAPED_UNICODE));
    flock($fp, LOCK_UN);
    fclose($fp);
    return true;
}

function clean($s, $max = 64) {
    $s = preg_replace('/[\x00-\x1F<>"\'\\\\\x7F]/u', '', (string)$s);
    $s = trim($s);
    return mb_strlen($s) > $max ? mb_substr($s, 0, $max) : $s;
}

$act = isset($_GET['act']) ? $_GET['act'] : 'list';

switch ($act) {

    case 'list': {
        $a = idxRead();
        usort($a, function ($x, $y) { return (int)($y['ts'] ?? 0) - (int)($x['ts'] ?? 0); });
        echo json_encode(array('ok' => true, 'games' => $a));
        break;
    }

    case 'upload': {
        $id = preg_replace('/[^a-zA-Z0-9\-]/', '', (string)($_GET['id'] ?? ''));
        $chunk = isset($_GET['chunk']) ? (int)$_GET['chunk'] : -1;
        $total = isset($_GET['total']) ? (int)$_GET['total'] : 0;
        if ($id === '' || strlen($id) > 64 || $chunk < 0 || $total < 1) {
            echo json_encode(array('ok' => false, 'error' => 'bad params'));
            break;
        }
        $body = @file_get_contents('php://input');
        if ($body === false) {
            echo json_encode(array('ok' => false, 'error' => 'read fail'));
            break;
        }
        if (strlen($body) > 2 && $body[0] === '{') {
            $j = json_decode($body, true);
            if (is_array($j) && isset($j['b64']) && is_string($j['b64'])) {
                $body = @base64_decode($j['b64'], true);
                if ($body === false) {
                    echo json_encode(array('ok' => false, 'error' => 'bad body'));
                    break;
                }
            }
        }
        if (strlen($body) > $CHUNK + 4096) {
            echo json_encode(array('ok' => false, 'error' => 'chunk too large'));
            break;
        }
        $tmp = $DIR . '/' . $id . '.tmp';
        if ($chunk === 0) @unlink($tmp);
        $fp = @fopen($tmp, 'ab');
        if (!$fp) {
            echo json_encode(array('ok' => false, 'error' => 'write fail'));
            break;
        }
        flock($fp, LOCK_EX);
        fwrite($fp, $body);
        flock($fp, LOCK_UN);
        fclose($fp);
        $size = @filesize($tmp);
        if ($size === false || $size > $MAX) {
            @unlink($tmp);
            echo json_encode(array('ok' => false, 'error' => 'too large'));
            break;
        }
        if ($chunk < $total - 1) {
            echo json_encode(array('ok' => true, 'progress' => $chunk + 1));
            break;
        }
        if ($size < 1) {
            @unlink($tmp);
            echo json_encode(array('ok' => false, 'error' => 'empty'));
            break;
        }
        $name = clean(isset($_GET['name']) ? $_GET['name'] : 'game.html', 120);
        $author = clean(isset($_GET['author']) ? $_GET['author'] : '匿名', 40);
        $uid = clean(isset($_GET['uid']) ? $_GET['uid'] : '', 40);
        if (!preg_match('/\.(html?|xhtml)$/i', $name)) $name .= '.html';
        $html = $DIR . '/' . $id . '.html';
        rename($tmp, $html);
        $g = array(
            'id' => $id, 'name' => $name, 'author' => $author, 'uid' => $uid,
            'ts' => time() * 1000, 'size' => $size, 'views' => 0, 'server' => true
        );
        $a = idxRead();
        $a[] = $g;
        idxWrite($a);
        echo json_encode(array('ok' => true, 'game' => $g));
        break;
    }

    case 'file': {
        $id = preg_replace('/[^a-zA-Z0-9\-]/', '', (string)($_GET['id'] ?? ''));
        $p = $DIR . '/' . $id . '.html';
        if (!is_file($p)) {
            http_response_code(404);
            echo 'not found';
            break;
        }
        header('Content-Type: text/html; charset=utf-8');
        readfile($p);
        break;
    }

    case 'play': {
        $id = preg_replace('/[^a-zA-Z0-9\-]/', '', (string)($_GET['id'] ?? ''));
        $a = idxRead();
        $views = 0;
        $found = false;
        foreach ($a as $i => $g) {
            if ($g['id'] === $id) {
                $views = (int)($g['views'] ?? 0) + 1;
                $a[$i]['views'] = $views;
                $found = true;
                break;
            }
        }
        if ($found) idxWrite($a);
        echo json_encode(array('ok' => true, 'views' => $views));
        break;
    }

    case 'delete': {
        $id = preg_replace('/[^a-zA-Z0-9\-]/', '', (string)($_GET['id'] ?? ''));
        $uid = clean(isset($_GET['uid']) ? $_GET['uid'] : '', 40);
        $a = idxRead();
        $ok = false;
        foreach ($a as $i => $g) {
            if ($g['id'] === $id) {
                if ((string)($g['uid'] ?? '') !== $uid) break;
                @unlink($DIR . '/' . $id . '.html');
                @unlink($DIR . '/' . $id . '.tmp');
                array_splice($a, $i, 1);
                $ok = true;
                break;
            }
        }
        if ($ok) idxWrite($a);
        echo json_encode(array('ok' => $ok));
        break;
    }

    default:
        echo json_encode(array('ok' => false, 'error' => 'bad act'));
}
