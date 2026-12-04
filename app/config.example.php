<?php
// This template contains no live credentials or private device locations.
return [
    'google_project_id'=>'PROJECT_ID', 'client_id'=>'PROJECT_ID', 'client_secret'=>'REPLACE',
    'base_path'=>'/google-home/PROJECT_ID', 'agent_user_id'=>'REPLACE',
    'username'=>'dad', 'password_hash'=>'REPLACE', 'pin_hash'=>'REPLACE',
    'state_dir'=>'/opt/vapourforge-mqtt/google-home/data/PROJECT_ID',
    'autoload'=>'/opt/vapourforge-mqtt/vendor/autoload.php',
    'mqtt'=>['host'=>'localhost','port'=>1883,'username'=>'REPLACE','password'=>'REPLACE'],
    'devices'=>[
        'gate'=>['kind'=>'gate','name'=>'Back Gate','prefix'=>'simpleespbutton/GATE_SITE'],
        'ac'=>['kind'=>'ac','name'=>'Air Conditioner','prefix'=>'simpleespbutton/AC_SITE'],
    ],
];
