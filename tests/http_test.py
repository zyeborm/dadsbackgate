#!/usr/bin/env python3
"""End-to-end local HTTP test. Fake broker only; never connects to live systems."""
import json, os, pathlib, re, socket, subprocess, tempfile, time, urllib.error, urllib.parse, urllib.request
ROOT = pathlib.Path(__file__).resolve().parents[1]
class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self,*a,**k): return None
opener=urllib.request.build_opener(NoRedirect())
with tempfile.TemporaryDirectory() as t:
    d=pathlib.Path(t); (d/'app').symlink_to(ROOT/'app'); (d/'config').mkdir(); (d/'data').mkdir()
    mock=d/'mqtt.json';mock.write_text('{"ac":false,"pulses":[]}')
    cfg=d/'config'/'test.php'
    cfg.write_text("<?php $c=require "+repr(str(ROOT/'app'/'config.example.php'))+"; $c['google_project_id']='test'; $c['client_id']='test'; $c['client_secret']='test-client-secret'; $c['base_path']='/google-home/test'; $c['agent_user_id']='test-agent'; $c['password_hash']=password_hash('test-password',PASSWORD_DEFAULT); $c['pin_hash']=password_hash('123456',PASSWORD_DEFAULT); $c['state_dir']="+repr(str(d/'data'))+"; $c['autoload']="+repr(str(ROOT/'tests'/'fake_mqtt.php'))+"; return $c;")
    with socket.socket() as sock:sock.bind(('127.0.0.1',0));port=sock.getsockname()[1]
    env={**os.environ,'VF_GOOGLE_HOME_ROOT':str(d),'FAKE_MQTT_STATE':str(mock)}
    with open(d/'server.log','w+') as log:
        errors=d/'errors.log'
        command=['php','-d','log_errors=0','-d','display_errors=1','-d','error_log='+str(errors),'-S',f'127.0.0.1:{port}',str(ROOT/'public'/'index.php')]
        proc=subprocess.Popen(command,env=env,stdout=log,stderr=log)
        base=f'http://127.0.0.1:{port}/google-home/test'
        def call(path, form=None, body=None, headers=None):
            h=dict(headers or {}); data=None
            if form is not None: data=urllib.parse.urlencode(form).encode();h['Content-Type']='application/x-www-form-urlencoded'
            if body is not None:data=json.dumps(body).encode();h['Content-Type']='application/json'
            try:r=opener.open(urllib.request.Request(base+path,data=data,headers=h),timeout=5)
            except urllib.error.HTTPError as e:r=e
            return r.code,r.headers,r.read().decode()
        def decode(response, status=200):assert response[0]==status,response;return json.loads(response[2])
        try:
            for _ in range(50):
                try:
                    if decode(call('/health'))['ok']:break
                except OSError:time.sleep(.05)
            redirect='https://oauth-redirect.googleusercontent.com/r/test'
            q={'client_id':'test','redirect_uri':redirect,'state':'original-state','response_type':'code'}
            assert call('/oauth/authorize?'+urllib.parse.urlencode({**q,'redirect_uri':'https://evil.invalid'}))[0]==400
            status,h,html=call('/oauth/authorize?'+urllib.parse.urlencode(q));assert status==200
            nonce=re.search(r'name="nonce" value="([a-f0-9]+)"',html)[1]; cookie=h['Set-Cookie'].split(';')[0]
            form={'nonce':nonce,'username':'dad','password':'test-password','no_pin':'1'}
            assert call('/oauth/authorize',form=form)[0]==400
            status,h,_=call('/oauth/authorize',form=form,headers={'Cookie':cookie});assert status==303
            parsed=urllib.parse.parse_qs(urllib.parse.urlparse(h['Location']).query);assert parsed['state']==['original-state']
            form={'client_id':'test','client_secret':'test-client-secret','grant_type':'authorization_code','code':parsed['code'][0],'redirect_uri':redirect}
            tok=decode(call('/oauth/token',form=form));assert call('/oauth/token',form=form)[0]==400
            auth={'Authorization':'Bearer '+tok['access_token']}
            def intent(name,payload=None,rid='r1',header=auth):
                inp={'intent':'action.devices.'+name};
                if payload is not None:inp['payload']=payload
                return call('/fulfillment',body={'requestId':rid,'inputs':[inp]},headers=header)
            assert intent('SYNC',header={})[0]==401
            devices=decode(intent('SYNC'))['payload']['devices'];assert len(devices)==2
            query={'devices':[{'id':'gate'},{'id':'ac'}]};assert decode(intent('QUERY',query))['payload']['devices']['ac']['on'] is False
            def execute(id,command,params,rid):return decode(intent('EXECUTE',{'commands':[{'devices':[{'id':id}],'execution':[{'command':'action.devices.commands.'+command,'params':params}]}]},rid))['payload']['commands'][0]
            assert execute('gate','OpenClose',{'openPercent':100},'g')['status']=='SUCCESS'
            assert execute('gate','OpenClose',{'openPercent':100},'g')['status']=='SUCCESS'
            assert execute('ac','OnOff',{'on':True},'a')['states']['on'] is True
            assert execute('ac','OnOff',{'on':True},'a')['states']['on'] is True
            assert len(json.loads(mock.read_text())['pulses'])==2
            refresh={'client_id':'test','client_secret':'test-client-secret','grant_type':'refresh_token','refresh_token':tok['refresh_token']}
            tok2=decode(call('/oauth/token',form=refresh));auth2={'Authorization':'Bearer '+tok2['access_token']}
            assert intent('SYNC',header=auth2)[0]==200
            assert intent('DISCONNECT',header=auth2)[0]==200
            assert intent('SYNC',header=auth)[0]==401 and call('/oauth/token',form=refresh)[0]==400
            print('PASS: HTTP health, redirect validation, CSRF, account linking, single-use code, token refresh, authenticated SYNC/QUERY/EXECUTE, gate/AC dedup, unlink revocation')
            # Break only the temporary private app, never the repository or live config.
            (d/'app').unlink(); (d/'app').mkdir()
            sentinel='DO-NOT-LOG-test-credential'
            failures=[None, '<?php invalid syntax here',
                      '<?php throw new RuntimeException("'+sentinel+'");',
                      '<?php trigger_error("'+sentinel+'", E_USER_WARNING);']
            for source in failures:
                proc.terminate();proc.wait(timeout=5)
                if source is not None:(d/'app'/'bridge.php').write_text(source)
                proc=subprocess.Popen(command,env=env,stdout=log,stderr=log)
                for attempt in range(50):
                    try:response=call('/health');break
                    except OSError:time.sleep(.05)
                else:raise AssertionError('PHP test server did not start')
                assert decode(response,503)=={'error':'server_error'}
            logged=errors.read_text()
            for kind in ['ErrorException','ParseError','RuntimeException']:assert kind in logged,logged
            assert sentinel not in logged and 'Stack trace' not in logged,logged
            log.flush();log.seek(0);assert sentinel not in log.read()
            print('PASS: missing bootstrap, parse error, exception and warning return generic JSON 503 and log safe diagnostics')
        except Exception:
            log.seek(0);print(log.read());raise
        finally:proc.terminate();proc.wait(timeout=5)
