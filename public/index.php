<?php
declare(strict_types=1);
ini_set('display_errors','0'); ini_set('log_errors','1'); error_reporting(E_ALL); umask(0077);
// Turn warnings into catchable failures before loading any private code. Do not
// log exception messages, traces, request data or configuration (they may contain secrets).
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) return false;
    throw new ErrorException('Application warning', 0, $severity, $file, $line);
});
$serverError=static function (): never {
    http_response_code(503); header('Content-Type: application/json');
    echo '{"error":"server_error"}'; exit;
};
register_shutdown_function(static function () use ($serverError): void {
    $e=error_get_last();
    if ($e && in_array($e['type'],[E_ERROR,E_PARSE,E_CORE_ERROR,E_COMPILE_ERROR],true)) {
        error_log('Google Home fatal error: type '.$e['type'].' at '.basename($e['file']).':'.$e['line']);
        $serverError();
    }
});
header('Cache-Control: no-store'); header('X-Content-Type-Options: nosniff'); header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');
$root=getenv('VF_GOOGLE_HOME_ROOT') ?: '/opt/vapourforge-mqtt/google-home';
try {
    require_once $root.'/app/bridge.php';
    $path=parse_url($_SERVER['REQUEST_URI']??'',PHP_URL_PATH);
    if (!is_string($path) || !preg_match('~^/google-home/([a-z0-9][a-z0-9-]{0,62})/(oauth/authorize|oauth/token|fulfillment|health)$~D',$path,$m)) jsonOut(['error'=>'not_found'],404);
    $cfg=$root.'/config/'.$m[1].'.php';
    if (!is_file($cfg)) jsonOut(['error'=>'not_found'],404);
    $c=require $cfg; $method=$_SERVER['REQUEST_METHOD']??'';
    if ($m[2]==='health' && $method==='GET') jsonOut(['ok'=>is_dir($c['state_dir']) && is_writable($c['state_dir']) && is_readable($c['autoload'])]);
    $s=new Store($c['state_dir']);
    match($m[2]) { 'oauth/authorize'=>authorize($c,$s,$method),'oauth/token'=>token($c,$s,$method),'fulfillment'=>fulfillment($c,$s,$method),default=>jsonOut(['error'=>'not_found'],404) };
} catch (Throwable $e) {
    error_log('Google Home request failed: '.get_class($e).' at '.basename($e->getFile()).':'.$e->getLine());
    $serverError();
}
