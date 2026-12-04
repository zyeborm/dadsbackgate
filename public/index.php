<?php
declare(strict_types=1);
ini_set('display_errors','0'); error_reporting(E_ALL); umask(0077);
header('Cache-Control: no-store'); header('X-Content-Type-Options: nosniff'); header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');
$root=getenv('VF_GOOGLE_HOME_ROOT') ?: '/opt/vapourforge-mqtt/google-home';
require_once $root.'/app/bridge.php';
try {
    $path=parse_url($_SERVER['REQUEST_URI']??'',PHP_URL_PATH);
    if (!is_string($path) || !preg_match('~^/google-home/([a-z0-9][a-z0-9-]{0,62})/(oauth/authorize|oauth/token|fulfillment|health)$~D',$path,$m)) jsonOut(['error'=>'not_found'],404);
    $cfg=$root.'/config/'.$m[1].'.php';
    if (!is_file($cfg)) jsonOut(['error'=>'not_found'],404);
    $c=require $cfg; $method=$_SERVER['REQUEST_METHOD']??'';
    if ($m[2]==='health' && $method==='GET') jsonOut(['ok'=>is_dir($c['state_dir']) && is_writable($c['state_dir']) && is_readable($c['autoload'])]);
    $s=new Store($c['state_dir']);
    match($m[2]) { 'oauth/authorize'=>authorize($c,$s,$method),'oauth/token'=>token($c,$s,$method),'fulfillment'=>fulfillment($c,$s,$method),default=>jsonOut(['error'=>'not_found'],404) };
} catch (Throwable $e) { error_log('Google Home request failed: '.get_class($e)); jsonOut(['error'=>'server_error'],503); }
