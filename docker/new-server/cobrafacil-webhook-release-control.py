#!/usr/bin/env python3
"""Focused COM release: dispatch the first durable CobraFacil event immediately."""
import datetime,fcntl,hashlib,json,os,pathlib,shutil,subprocess,sys,urllib.request
os.umask(0o077)
R=pathlib.Path(os.environ.get('JAKAWI_REPOSITORY','/srv/workspaces/jakawi/com/cobrafacil-webhook-instant'))
P=pathlib.Path('/opt/sites/jakawi.com')
W=pathlib.Path(os.environ.get('JAKAWI_RELEASE_EVIDENCE','/srv/workspaces/jakawi/com/cobrafacil-webhook-instant-evidence'))
BASE=os.environ.get('JAKAWI_RUNTIME_BASE','9abac3431080bab7c1710fa0387cbe1d0bdef9e4')
SOURCE_BASE=os.environ.get('JAKAWI_SOURCE_BASE','9abac3431080bab7c1710fa0387cbe1d0bdef9e4')
SERVICES=['app','web','worker','scheduler']
S=P/'cobrafacil-webhook-instant-release-private'
def run(args,data=None):
 p=subprocess.run(args,input=data,stdout=subprocess.PIPE,stderr=subprocess.PIPE)
 with (W/'operations.private.log').open('a') as f:f.write(json.dumps({'command':args[0], 'returncode':p.returncode})+'\n')
 if p.returncode:
  (W/'last-failure.private.log').write_bytes(p.stderr+p.stdout)
  raise RuntimeError('Operation failed: '+args[0]+'; inspect private operations log')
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
 allowed={'docker/new-server/cobrafacil-webhook-release-control.py', 'app/app/Services/GatewayCheckout.php', 'docs/payments/cobrafacil.md', 'app/resources/js/lib/gateway-status.ts', 'app/app/Jobs/ProcessGatewayEvent.php', 'app/resources/js/components/gateway-payment.tsx', 'app/tests/browser/gateway-webhook.test.cjs', 'app/tests/Feature/CobraFacilTest.php', 'artifacts/cobrafacil-webhook-instant/REPORT.md', 'app/tests/browser/gateway-payment.test.cjs'}
 assert set(git('diff','--name-only',SOURCE_BASE,'HEAD').splitlines())<=allowed
 v=read('validation.json');assert v['result']=='PASS' and v['revision']==git('rev-parse','HEAD')
 assert v['manifest_sha256']==hashlib.sha256((R/'app/public/build/manifest.json').read_bytes()).hexdigest()
 assert v['checks']['backend_regression']=={'tests':1,'assertions':5}
 assert v['checks']['other_backend_cases']==17
 assert v['checks']['e2e_scenarios']==8 and v['checks']['browser_scenarios']==16
 for rel,digest in v['source_sha256'].items():assert hashlib.sha256((R/rel).read_bytes()).hexdigest()==digest
def build():
 guard_source();images={};revision=git('rev-parse','HEAD');state=inspect()
 assert all(c['Config']['Labels']['org.opencontainers.image.revision']==BASE for c in state)
 context=W/'build-context';context.mkdir(exist_ok=True)
 public=context/'build'
 if public.exists():shutil.rmtree(public)
 shutil.copytree(R/'app/public/build',public)
 for rel in ['app/Services/GatewayCheckout.php','app/Jobs/ProcessGatewayEvent.php']:
  (context/pathlib.Path(rel).name).write_bytes(run(['git','-C',str(R),'show','HEAD:app/'+rel]))
 app_image=state[0]['Image'];web_image=state[1]['Image']
 dockerfile=f"""FROM {app_image} AS app
ARG SOURCE_REVISION
LABEL org.opencontainers.image.revision=$SOURCE_REVISION
COPY --chown=www-data:www-data GatewayCheckout.php /var/www/html/app/Services/
COPY --chown=www-data:www-data ProcessGatewayEvent.php /var/www/html/app/Jobs/
COPY --chown=www-data:www-data build /var/www/html/public/build
RUN sh scripts/check-production-artifact.sh public
FROM {web_image} AS web
ARG SOURCE_REVISION
LABEL org.opencontainers.image.revision=$SOURCE_REVISION
COPY build /var/www/html/public/build
RUN find /var/www/html/public/build -type d -exec chmod 755 {{}} \\; && find /var/www/html/public/build -type f -exec chmod 644 {{}} \\;
"""
 (context/'Dockerfile').write_text(dockerfile)
 for target in ['app','web']:
  tag='jakawi-'+target+':cobrafacil-webhook-instant'
  output=run(['env','DOCKER_BUILDKIT=0','docker','build','--network','none','--memory','256m','--memory-swap','256m','--cpu-period','100000','--cpu-quota','50000','--build-arg','SOURCE_REVISION='+revision,'--target',target,'-t',tag,str(context)])
  (W/('build-'+target+'.log')).write_bytes(output)
  images[target]=run(['docker','image','inspect',tag,'--format','{{.Id}}']).decode().strip()
 save('images.json',images);print('Build PASS; first-event dispatch fix, UTC payment time and compiled checkout assets')
def snapshot():
 # Issued financial terms and credentials must stay unchanged. No bank probes.
 php=b"""<?php require 'vendor/autoload.php';$a=require 'bootstrap/app.php';$a->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();$d=Illuminate\\Support\\Facades\\DB::class;$limits=json_decode($argv[1],true);$state=[];foreach(['digital_orders'=>['id','reference','product_name','buyer_name','amount','currency'],'membership_bank_payments'=>['id','reference','amount','purchase_terms'],'gateway_payments'=>['id','order_key','payment_id','digital_order_id','membership_bank_payment_id','amount','currency','expires_at','collection']] as $table=>$fields){$q=$d::table($table);if($limits===null)$state[$table]=$q->max('id')??0;else $state[$table]=hash('sha256',json_encode($q->where('id','<=',$limits[$table])->orderBy('id')->get($fields)));}$state['jk_000015']=hash('sha256',json_encode([$d::table('digital_orders')->where('id',15)->first(),$d::table('digital_payments')->where('digital_order_id',15)->orderBy('id')->get(),$d::table('digital_access_grants')->where('digital_order_id',15)->orderBy('id')->get(),$d::table('gateway_payments')->where('digital_order_id',15)->orderBy('id')->get()]));echo json_encode($state);"""
 limits=read('protected-limits.private.json') if (W/'protected-limits.private.json').exists() else None
 result=json.loads(run(['docker','exec','--user','82:82','-i','jakawi-app-1','php','/dev/stdin',json.dumps(limits)],php))
 if limits is None:
  save('protected-limits.private.json',result)
  return snapshot()
 result['provider_configuration_sha256']=hashlib.sha256((P/'cobrafacil.env').read_bytes()).hexdigest()
 return result
def prepare():
 guard_source();state=inspect();assert all(c['Config']['Labels']['org.opencontainers.image.revision']==BASE for c in state)
 assert not (W/'release-metadata.json').exists(), 'Prepare already exists; do not overwrite its baseline.'
 b=pathlib.Path('/var/backups/jakawi.com')/(datetime.datetime.now(datetime.timezone.utc).strftime('%Y%m%dT%H%M%SZ')+'-cobrafacil-webhook-instant')
 b.mkdir(mode=0o700)
 for name in ['compose.yaml','release.env']:shutil.copyfile(P/name,b/name)
 shutil.copyfile(W/'release-control.previous.py',b/'release-control.py')
 with (b/'database.dump').open('wb') as f:subprocess.run(['docker','exec','jakawi-db-1','pg_dump','-U','jakawi','-d','jakawi_final','--format=custom','--no-owner','--no-acl'],stdout=f,check=True)
 run(['docker','exec','-i','jakawi-db-1','pg_restore','--list'],(b/'database.dump').read_bytes())
 with (b/'images.tar').open('wb') as f:subprocess.run(['docker','image','save',*dict.fromkeys(c['Image'] for c in state)],stdout=f,check=True)
 with (b/'images.tar').open('rb') as f:(b/'images.sha256').write_text(hashlib.file_digest(f,'sha256').hexdigest()+'  images.tar\n')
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
 run(compose()+['up','-d','--no-deps','--no-build','--pull','never','web'])
 run(compose()+['up','-d','--no-deps','--no-build','--pull','never','app','worker','scheduler'])
 run(['docker','exec','--user','82:82','jakawi-app-1','php','artisan','view:clear'])
 run(['docker','exec','jakawi-web-1','nginx','-s','reload']);print('Deploy PASS')
def verify():
 m=read('release-metadata.json');assert all(c['State']['Running'] and c['Config']['Labels']['org.opencontainers.image.revision']==m['revision'] for c in inspect())
 with urllib.request.urlopen('https://jakawi.com/up',timeout=20) as r:assert r.status==200
 before=read('protected-before.private.json');after=snapshot()
 assert before==after, 'Reported order, product, payment terms or private provider configuration changed'
 for rel in ['app/Services/GatewayCheckout.php','app/Jobs/ProcessGatewayEvent.php']:
  assert hashlib.sha256((R/'app'/rel).read_bytes()).hexdigest()==run(['docker','exec','jakawi-app-1','sha256sum',rel]).decode().split()[0]
 for service in ['app','web']:
  assert read('validation.json')['manifest_sha256']==run(['docker','exec','jakawi-'+service+'-1','sha256sum','/var/www/html/public/build/manifest.json']).decode().split()[0]
 smoke=read('live-smoke.json');assert smoke['result']=='PASS' and smoke['revision']==m['revision']
 assert smoke['e2e']['result']=='PASS' and len(smoke['e2e']['results'])==8
 assert smoke['existing_order_status']['result']=='PASS'
 assert all(s['processed_to_screen_ms']<8000 and s['user_clicks']==0 for s in smoke['e2e']['results'])
 with urllib.request.urlopen('https://jakawi.com/explorar',timeout=20) as r:assert r.status==200
 save('LIVE.json',{'result':'PASS','revision':m['revision'],'rollback':BASE,'backup':m['backup'],'issued_financial_terms_provider_configuration':'UNCHANGED','schema':'NO CHANGES','live_checks':smoke,'scope':'First event immediately dispatched to existing worker; automatic checkout; durable recovery and manual flow retained'})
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
 run(['docker','exec','--user','82:82','jakawi-app-1','php','artisan','view:clear'])
 run(['docker','exec','jakawi-web-1','nginx','-s','reload'])
 print('Rollback PASS; current metadata, prices, orders and rights retained; no DB restore')
if __name__=='__main__':
 W.mkdir(exist_ok=True)
 with (P/'.release-control.lock').open('a') as f:
  fcntl.flock(f,fcntl.LOCK_EX|fcntl.LOCK_NB)
  {'build':build,'prepare':prepare,'migrate':migrate,'deploy':deploy,'verify':verify,'promote':promote,'rollback':rollback}[sys.argv[1]]()
