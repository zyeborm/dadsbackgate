<?php
declare(strict_types=1);
// CLI only. Configuration is created in the private application directory.
if (PHP_SAPI!=='cli') exit(1);
umask(0077);
function failSetup(string $message): never { fwrite(STDERR,$message); exit(1); }
function prompt(string $label, string $default='', bool $hidden=false): string {
    fwrite(STDERR,$label.($default!==''?' ['.$default.']':'').': ');
    if ($hidden) { system('stty -echo'); }
    try { $line=fgets(STDIN); if ($line===false) throw new RuntimeException('Input ended'); }
    finally { if ($hidden) { system('stty echo'); fwrite(STDERR,"\n"); } }
    $v=trim($line); return $v===''?$default:$v;
}
$root='/opt/vapourforge-mqtt/google-home';
$project=prompt('Google project ID','dadsbackgate');
if (!preg_match('/^[a-z0-9][a-z0-9-]{0,62}$/D',$project)) failSetup("Invalid project ID\n");
$path=$root.'/config/'.$project.'.php'; if (file_exists($path)) failSetup("Config already exists; edit it privately instead.\n");
$c=require dirname(__DIR__).'/app/config.example.php';
$c['google_project_id']=$project; $c['client_id']=$project; $c['base_path']='/google-home/'.$project;
$c['state_dir']=$root.'/data/'.$project; $c['agent_user_id']=bin2hex(random_bytes(16));
$c['client_secret']=prompt('OAuth client secret (blank generates one)','',true) ?: bin2hex(random_bytes(32));
if (strlen($c['client_secret'])<24) failSetup("Use an OAuth secret of at least 24 characters.\n");
$c['username']=prompt('Linking username','dad'); $pw=prompt('Linking password (minimum 12 characters)','',true);
if (strlen($pw)<12) failSetup("Password too short\n"); $c['password_hash']=password_hash($pw,PASSWORD_DEFAULT);
$pin=prompt('Gate PIN (4-8 digits; blank generates six digits)','',true); if ($pin==='') $pin=(string)random_int(100000,999999);
if (!preg_match('/^[0-9]{4,8}$/D',$pin)) failSetup("Invalid PIN\n"); $c['pin_hash']=password_hash($pin,PASSWORD_DEFAULT);
$c['mqtt']['username']=prompt('MQTT username'); $c['mqtt']['password']=prompt('MQTT password','',true);
if ($c['mqtt']['username']==='' || $c['mqtt']['password']==='') failSetup("MQTT credentials required\n");
$local=dirname(__DIR__).'/deploy/device-defaults.php'; $defaults=is_file($local)?require $local:[];
$c['devices']['gate']['prefix']=prompt('Gate MQTT prefix',$defaults['gate']??'');
$c['devices']['ac']['prefix']=prompt('AC MQTT prefix',$defaults['ac']??'');
foreach ($c['devices'] as $d) if (!preg_match('~^[A-Za-z0-9_/-]+$~D',$d['prefix']) || str_ends_with($d['prefix'],'/')) failSetup("Invalid MQTT prefix\n");
foreach ([$root.'/config',$root.'/data',$c['state_dir']] as $dir) if (!is_dir($dir) && !mkdir($dir,0700,true)) failSetup("Cannot create $dir\n");
$f=fopen($path,'x'); if (!$f) failSetup("Cannot create config\n"); fwrite($f,"<?php\nreturn ".var_export($c,true).";\n"); fclose($f);
echo "Config: $path\nClient ID: {$c['client_id']}\nClient secret: {$c['client_secret']}\nGate PIN: $pin\n";
