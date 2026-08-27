<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('Access-Control-Allow-Origin: *');

$host = 'frp-web.com';
$port = 46873;
$timeout = 4;

$fp = @fsockopen($host, $port, $errno, $errstr, $timeout);
if (!$fp) {
    echo json_encode(array('online' => false, 'error' => 'connect failed'));
    exit;
}
stream_set_timeout($fp, $timeout);


@fwrite($fp, "\xFE");
$data = '';
while (strlen($data) < 2048 && !feof($fp)) {
    $chunk = @fread($fp, 2048);
    if ($chunk === false || $chunk === '') break;
    $data .= $chunk;
}
fclose($fp);

if ($data === false || strlen($data) < 3 || $data[0] !== "\xFF") {
    echo json_encode(array('online' => false, 'error' => 'no legacy response'));
    exit;
}


$raw = substr($data, 1);
$text = @iconv('UTF-16BE', 'UTF-8//IGNORE', $raw);
if ($text === false) $text = $raw;


$text = str_replace("\xC2\xA7", "\xA7", $text);


if (strpos($text, "\x00") !== false) {
    $segs = explode("\x00", $text);
    $nums = array();
    foreach ($segs as $s) {
        $s = trim($s);
        if (preg_match('/^\d{1,7}$/', $s)) $nums[] = (int)$s;
    }
    $online = count($nums) >= 2 ? $nums[count($nums) - 2] : (count($nums) === 1 ? $nums[0] : null);
    $max = count($nums) >= 2 ? $nums[count($nums) - 1] : null;
    $ver = '';
    $motd = '';
    foreach ($segs as $s) {
        $s2 = trim($s);
        if (stripos($s2, 'beta') !== false || stripos($s2, '1.7') !== false) $ver = $s2;
        elseif ($s2 !== '' && $ver === '') $motd = $s2;
    }
    echo json_encode(array(
        'online'  => true,
        'players' => array('online' => $online, 'max' => $max),
        'version' => array('name' => $ver !== '' ? $ver : 'Beta 1.7.3'),
        'motd'    => array('clean' => $motd),
    ));
    exit;
}


if (strlen($text) > 0) {
    echo json_encode(array(
        'online'  => true,
        'players' => array('online' => null, 'max' => null),
        'version' => array('name' => 'Beta 1.7.3'),
        'motd'    => array('clean' => $text),
    ));
    exit;
}

echo json_encode(array('online' => false, 'error' => 'unparseable response'));
