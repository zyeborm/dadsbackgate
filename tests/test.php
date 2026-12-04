<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bridge.php';
function check(bool $v,string $msg): void { if (!$v) throw new RuntimeException($msg); }
final class FakeBus implements DeviceBus {
    public array $r; public int $pulses=0; public bool $confirmed=true;
    public function snapshot(array $d): array { return $this->r; }
    public function pulse(array $d): void { $this->pulses++; }
    public function confirm(array $d,bool $target): bool { return $this->confirmed; }
}
$dir=sys_get_temp_dir().'/vf-'.secret(); mkdir($dir,0700);
try {
    $c=require dirname(__DIR__).'/app/config.example.php'; $c['pin_hash']=password_hash('123456',PASSWORD_DEFAULT);
    $b=new FakeBus(); $s=new Store($dir); $grant=['no_pin'=>true];
    $b->r=['ping'=>(string)time(),'monitored'=>'Off : ADC 3988'];
    $open=['command'=>'action.devices.commands.OpenClose','params'=>['openPercent'=>100]];
    $close=['command'=>'action.devices.commands.OpenClose','params'=>['openPercent'=>0]];
    $on=['command'=>'action.devices.commands.OnOff','params'=>['on'=>true]];
    $off=['command'=>'action.devices.commands.OnOff','params'=>['on'=>false]];
    check(acState($b->r)===false,'parse off'); check(acState(['monitored'=>'On : ADC 5'])===true,'parse on'); check(acState(['monitored'=>'invalid'])===null,'parse invalid');
    check(redirectAllowed($c,'https://oauth-redirect.googleusercontent.com/r/PROJECT_ID'),'redirect'); check(!redirectAllowed($c,'https://evil.example/r/PROJECT_ID'),'reject redirect');
    check(syncDevices($c)[0]['attributes']['commandOnlyOpenClose'],'gate sync');
    check(executeDevice($c,$s,$b,'gate',$open,['no_pin'=>false],'g1')['errorCode']==='challengeNeeded','pin challenge');
    check(executeDevice($c,$s,$b,'gate',$close,$grant,'g2')['errorCode']==='functionNotSupported','close rejected');
    check(executeDevice($c,$s,$b,'gate',$open,$grant,'g3')['status']==='SUCCESS','gate pulse');
    check(executeDevice($c,$s,$b,'gate',$open,$grant,'g3')['status']==='SUCCESS' && $b->pulses===1,'dedup gate');
    check(executeDevice($c,$s,$b,'gate',$open,$grant,'g4')['errorCode']==='deviceNotReady','cooldown');
    check(executeDevice($c,$s,$b,'ac',$off,$grant,'a1')['status']==='SUCCESS' && $b->pulses===1,'AC no-op');
    $b->r['monitored']='On : ADC 100';
    check(executeDevice($c,$s,$b,'ac',$off,$grant,'a1')['status']==='SUCCESS' && $b->pulses===1,'AC no-op replay');
    $b->r['monitored']='Off : ADC 3988'; $b->confirmed=false;
    check(executeDevice($c,$s,$b,'ac',$on,$grant,'a2')['errorCode']==='deviceNotReady' && $b->pulses===2,'AC unconfirmed');
    unset($s); $s=new Store($dir);
    check(executeDevice($c,$s,$b,'ac',$on,$grant,'a2')['errorCode']==='deviceNotReady' && $b->pulses===2,'persistent dedup');
    $b->r['ping']=(string)(time()-60);
    check(queryDevice($c['devices']['ac'],$b)['online']===false,'stale offline');
    echo "PASS: parsing, redirect validation, sync, gate challenge, close rejection, cooldown, no-op and persistent dedup, AC confirmation, stale ping\n";
} finally { unset($s); foreach(glob($dir.'/*') as $f) unlink($f); rmdir($dir); }
