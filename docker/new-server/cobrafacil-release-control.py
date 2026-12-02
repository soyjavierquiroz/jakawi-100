#!/usr/bin/env python3
"""Focused COM release: CobraFacil QR expiration and digital order presentation."""
import base64,datetime,fcntl,hashlib,json,os,pathlib,shutil,subprocess,sys,urllib.request
os.umask(0o077)
R=pathlib.Path(os.environ.get('JAKAWI_REPOSITORY','/srv/workspaces/jakawi/com/cobrafacil-qr-fix'))
P=pathlib.Path('/opt/sites/jakawi.com')
W=pathlib.Path(os.environ.get('JAKAWI_RELEASE_EVIDENCE','/srv/workspaces/jakawi/com/cobrafacil-qr-fix-evidence/final-release'))
BASE=os.environ.get('JAKAWI_RUNTIME_BASE','2e01940b2bd73b4df0444d8c1b66c9ad41c7431b')
SOURCE_BASE=os.environ.get('JAKAWI_SOURCE_BASE','5af1aa47e801857abf58abba4630845734a2a4b7')
SERVICES=['app','web','worker','scheduler']
S=P/'cobrafacil-qr-fix-release-private'
def run(args,data=None):
 p=subprocess.run(args,input=data,stdout=subprocess.PIPE,stderr=subprocess.PIPE)
 with (W/'operations.private.log').open('a') as f:f.write(json.dumps({'command':args[0], 'returncode':p.returncode})+'\n')
 if p.returncode:raise RuntimeError('Operation failed: '+args[0]+'; inspect private operations log')
 return p.stdout

def git(*args):return run(['git','-C',str(R),*args]).decode().strip()
def save(name,value):(W/name).write_text(json.dumps(value,indent=2))
def read(name):return json.loads((W/name).read_text())
def compose(file=None):return ['docker','compose','--project-directory',str(P),'--env-file',str(P/'release.env'),'-f',str(file or P/'compose.yaml'),'--profile','production-jobs']
def inspect():
 raw=json.loads(run(['docker','inspect',*['jakawi-'+s+'-1' for s in SERVICES]]))
 return [{'Id':c['Id'],'Image':c['Image'],'State':{'Running':c['State']['Running']},'Config':{'Labels':{'org.opencontainers.image.revision':c['Config']['Labels'].get('org.opencontainers.image.revision')}}} for c in raw]
def guard_source():
 assert not git('status','--porcelain')
 assert git('merge-base',BASE,'HEAD')==BASE
 remote=git('ls-remote','origin','refs/heads/main').split()[0]
 assert git('merge-base',remote,'HEAD')==remote
 allowed={'app/app/Http/Controllers/DigitalOrderController.php','app/app/Services/GatewayCheckout.php','app/resources/js/components/gateway-payment.tsx','app/resources/js/pages/digital/order.tsx','app/tests/Feature/CobraFacilTest.php','docker/new-server/cobrafacil-release-control.py'}
 assert set(git('diff','--name-only',SOURCE_BASE,'HEAD').splitlines())<=allowed
 v=read('validation.json');assert v['result']=='PASS' and v['revision']==git('rev-parse','HEAD')
 assert v['manifest_sha256']==hashlib.sha256((R/'app/public/build/manifest.json').read_bytes()).hexdigest()
def build():
 guard_source();images={};revision=git('rev-parse','HEAD')
 for target in ['app','web']:
  tag='jakawi-'+target+':cobrafacil-qr-fix'
  run(['env','DOCKER_BUILDKIT=0','docker','build','--network','none','--memory','768m','--memory-swap','768m','--cpu-period','100000','--cpu-quota','75000','--build-arg','SOURCE_REVISION='+revision,'--target',target,'-f',str(R/'docker/new-server/Dockerfile'),'-t',tag,str(R)])
  images[target]=run(['docker','image','inspect',tag,'--format','{{.Id}}']).decode().strip()
 save('images.json',images);print('Build PASS')
def snapshot():
 # Only the reported order, its product and immutable payment details. Live
 # confirmation and the customer's normal status polling may continue.
 php=b"<?php require 'vendor/autoload.php';$a=require 'bootstrap/app.php';$a->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();$d=Illuminate\\Support\\Facades\\DB::class;$o=(array)$d::table('digital_orders')->where('id',7)->first();$pid=$o['digital_product_id'];foreach(['status','confirmed_at','refunded_at','updated_at','notification_log'] as $k)unset($o[$k]);echo json_encode(['order'=>hash('sha256',json_encode($o)),'product'=>hash('sha256',json_encode($d::table('digital_products')->where('id',$pid)->first())),'payment_terms'=>hash('sha256',json_encode($d::table('gateway_payments')->where('digital_order_id',7)->orderBy('id')->get(['id','order_key','payment_id','amount','currency','expires_at'])))]);"
 state=json.loads(run(['docker','exec','--user','82:82','-i','jakawi-app-1','php'],php))
 state['provider_configuration_sha256']=hashlib.sha256((P/'cobrafacil.env').read_bytes()).hexdigest()
 return state
def prepare():
 guard_source();state=inspect();assert all(c['Config']['Labels']['org.opencontainers.image.revision']==BASE for c in state)
 assert not (W/'release-metadata.json').exists(), 'Prepare already exists; do not overwrite its baseline.'
 b=pathlib.Path('/var/backups/jakawi.com')/(datetime.datetime.now(datetime.timezone.utc).strftime('%Y%m%dT%H%M%SZ')+'-cobrafacil-qr-fix')
 b.mkdir(mode=0o700)
 for name in ['compose.yaml','release.env']:shutil.copyfile(P/name,b/name)
 shutil.copyfile(W/'release-control.previous.py',b/'release-control.py')
 with (b/'database.dump').open('wb') as f:subprocess.run(['docker','exec','jakawi-db-1','pg_dump','-U','jakawi','-d','jakawi_final','--format=custom','--no-owner','--no-acl'],stdout=f,check=True)
 run(['docker','exec','-i','jakawi-db-1','pg_restore','--list'],(b/'database.dump').read_bytes())
 save('runtime-before.private.json',state);save('protected-before.private.json',snapshot())
 candidate=json.loads((P/'compose.yaml').read_text());images=read('images.json')
 for s in SERVICES:
  candidate['services'][s]['image']=images['web' if s=='web' else 'app']
  if 'org.opencontainers.image.revision' in candidate['services'][s].get('labels',{}):candidate['services'][s]['labels']['org.opencontainers.image.revision']=git('rev-parse','HEAD')
 S.mkdir(mode=0o700,exist_ok=True)
 (S/'compose.candidate.json').write_text(json.dumps(candidate))
 run(compose(S/'compose.candidate.json')+['config','--quiet'])
 env=(P/'release.env').read_text().splitlines()
 (W/'release.env').write_text('\n'.join('APP_IMAGE='+images['app'] if l.startswith('APP_IMAGE=') else 'WEB_IMAGE='+images['web'] if l.startswith('WEB_IMAGE=') else l for l in env)+'\n')
 save('release-metadata.json',{'revision':git('rev-parse','HEAD'),'base':BASE,'backup':str(b),'canonical_base':git('ls-remote','origin','refs/heads/main').split()[0]})
 print('Backup and rollback PASS: '+str(b))
def migrate():
 guard_source()
 assert not git('diff','--name-only',SOURCE_BASE,'HEAD','app/database/migrations')
 assert snapshot()==read('protected-before.private.json')
 save('migration.json',{'result':'PASS','revision':git('rev-parse','HEAD'),'mode':'NO SCHEMA CHANGES'})
 print('No schema changes PASS')
def install(src,dst):
 tmp=dst.with_suffix('.plr-tmp');shutil.copyfile(src,tmp);os.chmod(tmp,0o600);os.replace(tmp,dst)
def deploy():
 guard_source()
 assert read('migration.json')['result']=='PASS' and read('migration.json')['revision']==git('rev-parse','HEAD')
 assert [c['Id'] for c in inspect()]==[c['Id'] for c in read('runtime-before.private.json')]
 install(S/'compose.candidate.json',P/'compose.yaml');install(W/'release.env',P/'release.env')
 run(compose()+['up','-d','--no-deps','--no-build','--pull','never',*SERVICES]);print('Deploy PASS')
def verify():
 m=read('release-metadata.json');assert all(c['State']['Running'] and c['Config']['Labels']['org.opencontainers.image.revision']==m['revision'] for c in inspect())
 with urllib.request.urlopen('https://jakawi.com/up',timeout=20) as r:assert r.status==200
 before=read('protected-before.private.json');after=snapshot()
 assert before==after, 'Reported order, product, payment terms or private provider configuration changed'
 assert read('validation.json')['manifest_sha256']==run(['docker','exec','jakawi-app-1','sha256sum','public/build/manifest.json']).decode().split()[0]
 smoke=read('live-smoke.json');assert smoke['result']=='PASS' and smoke['revision']==m['revision']
 with urllib.request.urlopen('https://jakawi.com/explorar',timeout=20) as r:assert r.status==200
 save('LIVE.json',{'result':'PASS','revision':m['revision'],'rollback':BASE,'backup':m['backup'],'reported_order_product_payment_terms_provider_configuration':'UNCHANGED','schema':'NO CHANGES','live_browser':smoke,'scope':'UTC persistence, digital QR rendering and order header only'})
 print('LIVE PASS')
def promote():
 guard_source();verify();git('push','origin','HEAD:refs/heads/main')
 assert git('ls-remote','origin','refs/heads/main').split()[0]==git('rev-parse','HEAD')
 git('update-ref','refs/heads/main',git('rev-parse','HEAD'))
 print('Main promotion PASS')
def rollback():
 b=pathlib.Path(read('release-metadata.json')['backup'])
 for f in ['compose.yaml','release.env']:install(b/f,P/f)
 run(compose()+['up','-d','--no-deps','--no-build','--pull','never',*SERVICES])
 print('Rollback PASS; current metadata, prices, orders and rights retained; no DB restore')
if __name__=='__main__':
 W.mkdir(exist_ok=True)
 with (P/'.release-control.lock').open('a') as f:
  fcntl.flock(f,fcntl.LOCK_EX|fcntl.LOCK_NB)
  {'build':build,'prepare':prepare,'migrate':migrate,'deploy':deploy,'verify':verify,'promote':promote,'rollback':rollback}[sys.argv[1]]()
