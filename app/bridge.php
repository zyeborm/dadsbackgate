<?php
declare(strict_types=1);

function secret(): string { return bin2hex(random_bytes(32)); }
function digest(string $s): string { return hash('sha256', $s); }
function field(array $a, string $k): string { return is_string($a[$k] ?? null) ? $a[$k] : ''; }
function esc(string $s): string { return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function jsonOut(array $a, int $status = 200): never {
    http_response_code($status); header('Content-Type: application/json');
    echo json_encode($a, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES); exit;
}
function oauthError(string $e, int $status = 400): never { jsonOut(['error'=>$e], $status); }

// Atomic JSON store, protected by a separate persistent flock inode. One project per directory.
final class Store {
    private $lock;
    public array $data;
    private string $path;
    public function __construct(string $dir) {
        if (!is_dir($dir)) throw new RuntimeException('State directory missing');
        $this->path = $dir.'/state.json';
        $this->lock = fopen($dir.'/state.lock', 'c');
        if (!$this->lock) throw new RuntimeException('Cannot open state lock');
        $until = microtime(true)+1.0;
        while (!flock($this->lock, LOCK_EX | LOCK_NB)) {
            if (microtime(true) >= $until) throw new RuntimeException('Project busy');
            usleep(20000);
        }
        $this->data = is_file($this->path) ? json_decode((string)file_get_contents($this->path), true, 512, JSON_THROW_ON_ERROR) : [];
        foreach (['login','codes','access','refresh','requests','lastPulse'] as $k) $this->data[$k] ??= [];
        foreach (['login','codes','access','requests'] as $k) {
            foreach ($this->data[$k] as $id=>$r) if ($r['expires'] <= time()) unset($this->data[$k][$id]);
        }
    }
    public function save(): void {
        $tmp = $this->path.'.tmp';
        $f = fopen($tmp, 'wb'); if (!$f) throw new RuntimeException('State write failed');
        try {
            chmod($tmp, 0600);
            $s = json_encode($this->data, JSON_THROW_ON_ERROR);
            if (fwrite($f, $s) !== strlen($s) || !fflush($f)) throw new RuntimeException('State write failed');
            if (function_exists('fsync') && !fsync($f)) throw new RuntimeException('State sync failed');
        } finally { fclose($f); }
        if (!rename($tmp, $this->path)) throw new RuntimeException('State rename failed');
    }
    public function __destruct() { if (is_resource($this->lock)) fclose($this->lock); }
}
function redirectAllowed(array $c, string $uri): bool {
    return in_array($uri, [
        'https://oauth-redirect.googleusercontent.com/r/'.$c['google_project_id'],
        'https://oauth-redirect-sandbox.googleusercontent.com/r/'.$c['google_project_id'],
    ], true);
}
function loginPage(string $nonce, string $base, string $error = ''): never {
    $passwordToggle = <<<'JS'
    const password = document.getElementById('link-password');
    const showPassword = document.getElementById('show-password');
    showPassword.checked = false;
    showPassword.addEventListener('change', () => {
        password.type = showPassword.checked ? 'text' : 'password';
    });
    document.getElementById('password-toggle').hidden = false;
    JS;
    $scriptHash = base64_encode(hash('sha256', $passwordToggle, true));
    header('Content-Type: text/html; charset=utf-8');
    header("Content-Security-Policy: default-src 'none'; script-src 'sha256-$scriptHash'; style-src 'unsafe-inline'; form-action 'self' https://oauth-redirect.googleusercontent.com https://oauth-redirect-sandbox.googleusercontent.com; base-uri 'none'; frame-ancestors 'none'");
    echo '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>MQTT Control</title><style>body{font:16px system-ui;max-width:440px;margin:40px auto;padding:20px;color:#17332b}input:not([type=checkbox]),button{box-sizing:border-box;width:100%;padding:12px;margin:8px 0 18px}button{background:#17634b;color:white;border:0;border-radius:6px;font-weight:bold}label{display:block}small{display:block;margin:12px 0}</style><h1>MQTT Control</h1><p>Link Google Home to your authorised devices.</p>';
    if ($error !== '') echo '<p role="alert">'.esc($error).'</p>';
    echo '<form method="post" action="'.esc($base.'/oauth/authorize').'"><input type="hidden" name="nonce" value="'.esc($nonce).'">';
    echo '<label>Account<input name="username" autocomplete="username" required></label>';
    echo '<label>Password<input id="link-password" name="password" type="password" autocomplete="current-password" required></label>';
    echo '<div id="password-toggle" hidden><label><input id="show-password" type="checkbox" autocomplete="off" aria-controls="link-password"> Show password</label></div>';
    echo '<label><input type="checkbox" name="no_pin" value="1"> Allow gate operation without a spoken PIN</label><small>Without a PIN, anyone able to issue commands through your linked Google Home account may actuate the gate. The gate has no reliable position feedback; an open command sends a pulse and may stop or close a gate that is already moving or open.</small><button>Sign in and authorise Google Home</button></form>';
    echo '<script>'.$passwordToggle.'</script></html>';
    exit;
}
function authorize(array $c, Store $s, string $method): never {
    $cookie = 'vf_google_link'; $path = $c['base_path'].'/oauth/authorize';
    if ($method === 'GET') {
        $redirect = field($_GET,'redirect_uri'); $state = field($_GET,'state');
        if (field($_GET,'client_id') !== $c['client_id'] || field($_GET,'response_type') !== 'code' || !redirectAllowed($c,$redirect) || $state === '' || strlen($state)>4096) oauthError('invalid_request');
        if (field($_GET,'scope') !== '') oauthError('invalid_scope');
        if (count($s->data['login']) >= 100) oauthError('temporarily_unavailable',429);
        $nonce = secret(); $browser = secret();
        $s->data['login'][digest($nonce)] = ['expires'=>time()+600,'redirect'=>$redirect,'state'=>$state,'browser'=>digest($browser)]; $s->save();
        setcookie($cookie,$browser,['expires'=>time()+600,'path'=>$path,'secure'=>true,'httponly'=>true,'samesite'=>'Lax']);
        loginPage($nonce,$c['base_path']);
    }
    if ($method !== 'POST') oauthError('invalid_request',405);
    $nonce = field($_POST,'nonce'); $key = digest($nonce); $r = $s->data['login'][$key] ?? null;
    if (!$r || !hash_equals($r['browser'],digest(field($_COOKIE,$cookie)))) oauthError('invalid_request');
    $attempts = array_values(array_filter($s->data['loginFailures'] ?? [],fn($t)=>$t>time()-300));
    if (count($attempts)>=8) oauthError('temporarily_unavailable',429);
    if (field($_POST,'username') !== $c['username'] || !password_verify(field($_POST,'password'),$c['password_hash'])) {
        $attempts[]=time(); $s->data['loginFailures']=$attempts; $s->save(); loginPage($nonce,$c['base_path'],'Incorrect account or password.');
    }
    unset($s->data['login'][$key]); $s->data['loginFailures']=[];
    $code=secret(); $s->data['codes'][digest($code)]=['expires'=>time()+300,'redirect'=>$r['redirect'],'no_pin'=>field($_POST,'no_pin')==='1']; $s->save();
    setcookie($cookie,'',['expires'=>1,'path'=>$path,'secure'=>true,'httponly'=>true,'samesite'=>'Lax']);
    header('Location: '.$r['redirect'].'?'.http_build_query(['code'=>$code,'state'=>$r['state']],'','&',PHP_QUERY_RFC3986),true,303); exit;
}
function token(array $c, Store $s, string $method): never {
    if ($method !== 'POST') oauthError('invalid_request',405);
    if (!hash_equals($c['client_id'],field($_POST,'client_id')) || !hash_equals($c['client_secret'],field($_POST,'client_secret'))) oauthError('invalid_client',401);
    $type=field($_POST,'grant_type'); $refresh=null;
    if ($type==='authorization_code') {
        $k=digest(field($_POST,'code')); $r=$s->data['codes'][$k] ?? null;
        if (!$r || !hash_equals($r['redirect'],field($_POST,'redirect_uri'))) oauthError('invalid_grant');
        unset($s->data['codes'][$k]); $refresh=secret(); $grant=digest($refresh);
        $s->data['refresh'][$grant]=['no_pin'=>$r['no_pin']];
    } elseif ($type==='refresh_token') {
        $grant=digest(field($_POST,'refresh_token'));
        if (!isset($s->data['refresh'][$grant])) oauthError('invalid_grant');
    } else oauthError('unsupported_grant_type');
    $access=secret(); $s->data['access'][digest($access)]=['expires'=>time()+3600,'grant'=>$grant]; $s->save();
    $out=['token_type'=>'Bearer','access_token'=>$access,'expires_in'=>3600];
    if ($refresh!==null) $out['refresh_token']=$refresh;
    jsonOut($out);
}
function syncDevices(array $c): array {
    $out=[];
    foreach ($c['devices'] as $id=>$d) {
        $gate=$d['kind']==='gate';
        $out[]=['id'=>$id,'type'=>'action.devices.types.'.($gate?'GATE':'AC_UNIT'),
            'traits'=>['action.devices.traits.'.($gate?'OpenClose':'OnOff')],
            'name'=>['name'=>$d['name']],'willReportState'=>false,
            'attributes'=>$gate?['discreteOnlyOpenClose'=>true,'commandOnlyOpenClose'=>true]:(object)[]];
    } return $out;
}
function online(array $r, int $age=30): bool {
    $p=$r['ping']??''; return ctype_digit($p) && (int)$p>=time()-$age && (int)$p<=time()+10;
}
function acState(array $r): ?bool {
    if (!preg_match('/^\s*(On|Off)\s*:/i',$r['monitored']??'',$m)) return null;
    return strtolower($m[1])==='on';
}
interface DeviceBus {
    public function snapshot(array $d): array;
    public function pulse(array $d): void;
    public function confirm(array $d, bool $target): bool;
}
final class MqttBus implements DeviceBus {
    public function __construct(private array $c) { require_once $c['autoload']; }
    private function connect(): \PhpMqtt\Client\MqttClient {
        $m=$this->c['mqtt'];
        $settings=(new \PhpMqtt\Client\ConnectionSettings())->setUsername($m['username'])->setPassword($m['password'])->setConnectTimeout(1)->setSocketTimeout(1)->setKeepAliveInterval(10);
        $client=new \PhpMqtt\Client\MqttClient($m['host'],(int)$m['port']); $client->connect($settings,true); return $client;
    }
    private function collect(array $d, array $keys, float $timeout, ?bool $target=null): array {
        $client=$this->connect(); $r=[]; $deadline=microtime(true)+$timeout;
        try {
            foreach ($keys as $k) $client->subscribe($d['prefix'].'/'.$k, function($topic,$msg,$retained=false) use (&$r,$k,$keys,$target,$client) {
                if ($target!==null && $retained) return;
                $r[$k]=$msg;
                if (count($r)===count($keys) && ($target===null || acState($r)===$target)) $client->interrupt();
            },1);
            $client->registerLoopEventHandler(function($mqtt) use ($deadline) { if (microtime(true)>=$deadline) $mqtt->interrupt(); });
            $client->loop(true); return $r;
        } finally { if ($client->isConnected()) $client->disconnect(); }
    }
    public function snapshot(array $d): array { return $this->collect($d,$d['kind']==='gate'?['ping']:['ping','monitored'],0.8); }
    public function pulse(array $d): void {
        $client=$this->connect(); try { $client->publish($d['prefix'].'/actuate','Actuate',0,false); }
        finally { if ($client->isConnected()) $client->disconnect(); }
    }
    public function confirm(array $d,bool $target): bool {
        // Wait for a live, non-retained monitored message following publication.
        return acState($this->collect($d,['monitored'],2.8,$target))===$target;
    }
}
function failed(string $id,string $code): array { return ['ids'=>[$id],'status'=>'ERROR','errorCode'=>$code]; }
function succeeded(string $id,array $state): array { return ['ids'=>[$id],'status'=>'SUCCESS','states'=>['online'=>true]+$state]; }
function queryDevice(array $d, DeviceBus $bus): array {
    try { $r=$bus->snapshot($d); if (!online($r)) return ['online'=>false,'status'=>'OFFLINE'];
        if ($d['kind']==='gate') return ['online'=>true,'status'=>'SUCCESS'];
        $on=acState($r); return $on===null?['online'=>true,'status'=>'ERROR','errorCode'=>'deviceNotReady']:['online'=>true,'status'=>'SUCCESS','on'=>$on];
    } catch (Throwable $e) { return ['online'=>false,'status'=>'OFFLINE']; }
}
function executeDevice(array $c, Store $s, DeviceBus $bus, string $id, array $e, array $grant, string $requestId): array {
    $d=$c['devices'][$id]??null; if (!$d) return failed($id,'deviceNotFound');
    $gate=$d['kind']==='gate'; $p=$e['params']??[];
    if ($gate) {
        if (($e['command']??'')!=='action.devices.commands.OpenClose' || ($p['openPercent']??null)!==100) return failed($id,'functionNotSupported');
        if (!$grant['no_pin']) {
            $pin=field(is_array($e['challenge']??null)?$e['challenge']:[],'pin');
            $attempts=array_values(array_filter($s->data['pinFailures']??[],fn($t)=>$t>time()-300));
            if (count($attempts)>=5) return failed($id,'tooManyFailedAttempts');
            if ($pin==='' || !password_verify($pin,$c['pin_hash'])) {
                if ($pin!=='') { $attempts[]=time(); $s->data['pinFailures']=$attempts; $s->save(); }
                return failed($id,'challengeNeeded')+['challengeNeeded'=>['type'=>$pin===''?'pinNeeded':'challengeFailedPinNeeded']];
            }
        }
        $target=null;
    } else {
        if (($e['command']??'')!=='action.devices.commands.OnOff' || !is_bool($p['on']??null)) return failed($id,'functionNotSupported');
        $target=$p['on'];
    }
    // Claim and persist before issuing a pulse; a crash or timeout cannot cause a replay.
    $key=digest($requestId."\0".$id); $fingerprint=digest(json_encode([$e['command'],$p],JSON_THROW_ON_ERROR));
    $prior=$s->data['requests'][$key]??null;
    if ($prior) return hash_equals($prior['fingerprint'],$fingerprint)?$prior['result']:failed($id,'functionNotSupported');
    try {
        $r=$bus->snapshot($d); if (!online($r)) return failed($id,'deviceOffline');
        if (!$gate) {
            $on=acState($r); if ($on===null) return failed($id,'deviceNotReady');
            if ($on===$target) {
                $result=succeeded($id,['on'=>$on]);
                $s->data['requests'][$key]=['expires'=>time()+86400,'fingerprint'=>$fingerprint,'result'=>$result];
                $s->save(); return $result;
            }
        }
        if (($s->data['lastPulse'][$id]??0)>time()-($gate?5:12)) return failed($id,'deviceNotReady');
        $s->data['lastPulse'][$id]=time();
        $s->data['requests'][$key]=['expires'=>time()+86400,'fingerprint'=>$fingerprint,'result'=>failed($id,'transientError')]; $s->save();
        $bus->pulse($d);
        $result=$gate?succeeded($id,[]):($bus->confirm($d,$target)?succeeded($id,['on'=>$target]):failed($id,'deviceNotReady'));
        $s->data['requests'][$key]['result']=$result; $s->save(); return $result;
    } catch (Throwable $ex) { error_log('Google Home device operation failed: '.get_class($ex)); return failed($id,'transientError'); }
}
function fulfillment(array $c, Store $s, string $method): never {
    if ($method!=='POST') oauthError('invalid_request',405);
    $auth=$_SERVER['HTTP_AUTHORIZATION']??$_SERVER['REDIRECT_HTTP_AUTHORIZATION']??'';
    if (!preg_match('/^Bearer ([a-f0-9]{64})$/i',$auth,$m)) { header('WWW-Authenticate: Bearer'); oauthError('invalid_token',401); }
    $access=$s->data['access'][digest($m[1])]??null; $grant=$access?$s->data['refresh'][$access['grant']]??null:null;
    if (!$grant) { header('WWW-Authenticate: Bearer'); oauthError('invalid_token',401); }
    $raw=file_get_contents('php://input',false,null,0,65537); if ($raw===false || strlen($raw)>65536) oauthError('invalid_request');
    try { $req=json_decode($raw,true,64,JSON_THROW_ON_ERROR); } catch (Throwable $e) { oauthError('invalid_request'); }
    if (!is_array($req) || !is_string($req['requestId']??null) || $req['requestId']==='' || strlen($req['requestId'])>256 || count($req['inputs']??[])!==1) oauthError('invalid_request');
    $id=$req['requestId']; $input=$req['inputs'][0]; $intent=$input['intent']??''; $p=$input['payload']??[];
    switch ($intent) {
        case 'action.devices.SYNC': jsonOut(['requestId'=>$id,'payload'=>['agentUserId'=>$c['agent_user_id'],'devices'=>syncDevices($c)]]);
        case 'action.devices.DISCONNECT':
            unset($s->data['refresh'][$access['grant']]);
            foreach ($s->data['access'] as $k=>$a) if ($a['grant']===$access['grant']) unset($s->data['access'][$k]);
            $s->save(); http_response_code(200); exit;
        case 'action.devices.QUERY':
            $bus=new MqttBus($c); $out=[];
            foreach ($p['devices']??[] as $dev) { $did=field($dev,'id'); $out[$did]=isset($c['devices'][$did])?queryDevice($c['devices'][$did],$bus):['online'=>false,'status'=>'ERROR','errorCode'=>'deviceNotFound']; }
            jsonOut(['requestId'=>$id,'payload'=>['devices'=>(object)$out]]);
        case 'action.devices.EXECUTE':
            $bus=new MqttBus($c); $out=[]; $seen=[];
            foreach ($p['commands']??[] as $group) foreach ($group['devices']??[] as $dev) {
                $did=field($dev,'id'); if (isset($seen[$did])) continue; $seen[$did]=true;
                $ex=$group['execution']??[];
                $out[]=count($ex)===1?executeDevice($c,$s,$bus,$did,$ex[0],$grant,$id):failed($did,'functionNotSupported');
            }
            jsonOut(['requestId'=>$id,'payload'=>['commands'=>$out]]);
        default: oauthError('invalid_request');
    }
}
