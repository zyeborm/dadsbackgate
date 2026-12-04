<?php
// HTTP test double only; never installed.
namespace PhpMqtt\Client;
class ConnectionSettings { public function __call($name,$args) { return $this; } }
class MqttClient {
    private array $callbacks=[]; private bool $stop=false;
    public function __construct($host,$port) {}
    public function connect($settings,$clean) {}
    public function isConnected(){return true;}
    public function disconnect(){}
    public function subscribe($topic,$cb,$qos){$this->callbacks[$topic]=$cb;}
    public function registerLoopEventHandler($cb){}
    public function interrupt(){$this->stop=true;}
    public function loop($flag){
        $file=getenv('FAKE_MQTT_STATE'); $state=json_decode(file_get_contents($file),true);
        foreach ([true,false] as $retained) foreach ($this->callbacks as $topic=>$cb) {
            $v=str_ends_with($topic,'/ping')?(string)time():($state['ac']?'On : ADC 100':'Off : ADC 3988');
            $cb($topic,$v,$retained); if($this->stop)return;
        }
    }
    public function publish($topic,$payload,$qos,$retain){
        if($payload!=='Actuate'||$qos!==0||$retain!==false)throw new \RuntimeException('Invalid pulse');
        $file=getenv('FAKE_MQTT_STATE');$s=json_decode(file_get_contents($file),true);$s['pulses'][]=$topic;
        if(str_contains($topic,'AC_SITE'))$s['ac']=!$s['ac'];file_put_contents($file,json_encode($s));
    }
}
