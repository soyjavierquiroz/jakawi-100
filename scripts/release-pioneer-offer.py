#!/usr/bin/env python3
"""Explicit COM Pionero release; independent images, additive rights and image rollback."""
import datetime, fcntl, hashlib, json, os, pathlib, shutil, subprocess, sys, time, urllib.request
os.umask(0o077)
R=pathlib.Path(__file__).resolve().parents[1]
P=pathlib.Path('/opt/sites/jakawi.com')
W=pathlib.Path('/srv/workspaces/jakawi/com/pioneer-launch-evidence')
BASE='13d84c50dd7890f5f983a99d37f1952c04109218'
SERVICES=['app','web','worker','scheduler']
def run(args,data=None):
 p=subprocess.run(args,input=data,stdout=subprocess.PIPE,stderr=subprocess.PIPE)
 if p.returncode:
  (W/'last-error.private.log').write_bytes(p.stdout+p.stderr)
  raise RuntimeError('Command failed; private evidence: '+str(W/'last-error.private.log'))
 return p.stdout

def git(*args):return run(['git','-C',str(R),*args]).decode().strip()
def read(name):return json.loads((W/name).read_text())
def save(name,value):(W/name).write_text(json.dumps(value,indent=2)+'\n')
def compose(file=None):return ['docker','compose','--project-directory',str(P),'--env-file',str(P/'release.env'),'-f',str(file or P/'compose.yaml'),'--profile','production-jobs']
def state():
 data=json.loads(run(['docker','inspect',*['jakawi-'+s+'-1' for s in SERVICES]]))
 return [{'name':c['Name'],'id':c['Id'],'image':c['Image'],'revision':c['Config']['Labels'].get('org.opencontainers.image.revision'),'running':c['State']['Running']} for c in data]
def guard():
 assert not git('status','--porcelain'), 'Commit source first'
 assert git('merge-base',BASE,'HEAD')==BASE
 assert git('ls-remote','origin','refs/heads/main').split()[0] in [BASE,git('rev-parse','HEAD')]
 v=read('validation.json');assert v['revision']==git('rev-parse','HEAD') and v['result']=='PASS'
 assert v['manifest_sha256']==hashlib.sha256((R/'app/public/build/manifest.json').read_bytes()).hexdigest()
 assert 'OK (26 tests,' in (W/'tests.log').read_text()
 assert 'OK' in (W/'pioneer-tests-final.log').read_text() and 'Assertions: 301' in (W/'pioneer-tests-final.log').read_text()
 assert read('browser.json')['result']=='PASS'

def snapshot():
 php=r'''<?php require 'vendor/autoload.php';$a=require 'bootstrap/app.php';$a->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();$d=Illuminate\Support\Facades\DB::class;$d::beginTransaction();$d::statement('SET TRANSACTION READ ONLY');$result=[];foreach(['memberships','users','membership_bank_payments','digital_orders','digital_gifts','digital_access_grants','reward_transactions'] as $table){$rows=$d::table($table)->orderBy('id')->get();$result[$table]=['count'=>$rows->count(),'sha256'=>hash('sha256',json_encode($rows))];}$d::rollBack();echo json_encode($result);'''
 return json.loads(run(['docker','exec','--user','82:82','-i','jakawi-app-1','php'],php.encode()))
def install(src,dst):
 tmp=dst.with_suffix('.pioneer-tmp');shutil.copyfile(src,tmp);os.chmod(tmp,0o600);os.replace(tmp,dst)
def build():
 guard();before=state();assert all(s['revision']==BASE for s in before)
 context=W/'image-context';root=context/'root';root.mkdir(parents=True,exist_ok=True)
 for rel in git('diff','--name-only',BASE,'HEAD').splitlines():
  if rel.startswith(('app/app/','app/config/','app/routes/','app/database/migrations/','app/resources/views/')):
   dest=root/rel.removeprefix('app/');dest.parent.mkdir(parents=True,exist_ok=True);shutil.copy2(R/rel,dest)
 shutil.copytree(R/'app/public/build',root/'public/build',dirs_exist_ok=True)
 (context/'Dockerfile').write_text(f'''FROM {before[0]['image']} AS app
 ARG SOURCE_REVISION
 LABEL org.opencontainers.image.revision=$SOURCE_REVISION
 COPY --chown=www-data:www-data root/ /var/www/html/
 RUN sh scripts/check-production-artifact.sh public
 FROM {before[1]['image']} AS web
 ARG SOURCE_REVISION
 LABEL org.opencontainers.image.revision=$SOURCE_REVISION
 COPY root/public/build/ /var/www/html/public/build/
 RUN find /var/www/html/public/build -type d -exec chmod 755 {{}} \\; && find /var/www/html/public/build -type f -exec chmod 644 {{}} \\;
 ''')
 images={}
 for target in ['app','web']:
  tag='jakawi-'+target+':pioneer-launch-offer'
  (W/('image-'+target+'.log')).write_bytes(run(['env','DOCKER_BUILDKIT=0','docker','build','--network','none','--memory','256m','--memory-swap','256m','--cpu-period','100000','--cpu-quota','50000','--build-arg','SOURCE_REVISION='+git('rev-parse','HEAD'),'--target',target,'-t',tag,str(context)]))
  images[target]=run(['docker','image','inspect',tag,'--format','{{.Id}}']).decode().strip()
 save('images.json',images);print('COM images built')
def prepare():
 guard();before=state();assert all(s['revision']==BASE for s in before)
 assert not (W/'release.json').exists(), 'Already prepared'
 backup=pathlib.Path('/var/backups/jakawi.com')/(datetime.datetime.now(datetime.timezone.utc).strftime('%Y%m%dT%H%M%SZ')+'-pioneer-launch-offer')
 backup.mkdir(mode=0o700)
 for f in ['compose.yaml','release.env','release-control.py']:shutil.copy2(P/f,backup/f)
 with (backup/'database.dump').open('wb') as f:subprocess.run(['docker','exec','jakawi-db-1','pg_dump','-U','jakawi','-d','jakawi_final','--format=custom','--no-owner','--no-acl'],stdout=f,check=True)
 assert (backup/'database.dump').stat().st_size>0
 run(['docker','exec','-i','jakawi-db-1','pg_restore','--list'],(backup/'database.dump').read_bytes())
 with (backup/'images.tar.gz').open('wb') as f:
  producer=subprocess.Popen(['docker','image','save',*dict.fromkeys(s['image'] for s in before)],stdout=subprocess.PIPE)
  consumer=subprocess.run(['gzip','-1'],stdin=producer.stdout,stdout=f);producer.stdout.close()
  assert producer.wait()==0 and consumer.returncode==0
 with (backup/'images.tar.gz').open('rb') as f:(backup/'images.sha256').write_text(hashlib.file_digest(f,'sha256').hexdigest()+'  images.tar.gz\n')
 save('before.json',snapshot());save('runtime-before.json',before)
 candidate=json.loads((P/'compose.yaml').read_text());images=read('images.json')
 for service in SERVICES:
  candidate['services'][service]['image']=images['web' if service=='web' else 'app']
  if 'org.opencontainers.image.revision' in candidate['services'][service].get('labels',{}):candidate['services'][service]['labels']['org.opencontainers.image.revision']=git('rev-parse','HEAD')
 save('compose.candidate.json',candidate);run(compose(W/'compose.candidate.json')+['config','--quiet'])
 env=(P/'release.env').read_text().splitlines()
 (W/'release.env').write_text('\n'.join('APP_IMAGE='+images['app'] if l.startswith('APP_IMAGE=') else 'WEB_IMAGE='+images['web'] if l.startswith('WEB_IMAGE=') else l for l in env)+'\n')
 save('release.json',{'revision':git('rev-parse','HEAD'),'previous_sha':BASE,'backup':str(backup)})
 print('COM backup and exact rollback ready: '+str(backup))
def deploy():
 guard();assert read('release.json')['revision']==git('rev-parse','HEAD')
 assert [s['id'] for s in state()]==[s['id'] for s in read('runtime-before.json')], 'Runtime changed'
 # Candidate uses existing COM database and settings; only its additive migration runs before cutover.
 run(compose(W/'compose.candidate.json')+['run','--rm','--no-deps','--entrypoint','php','app','artisan','migrate','--force'])
 install(W/'compose.candidate.json',P/'compose.yaml');install(W/'release.env',P/'release.env')
 run(compose()+['up','-d','--no-deps','--no-build','--pull','never',*SERVICES])
 run(['docker','exec','--user','82:82','jakawi-app-1','php','artisan','view:clear'])
 run(['docker','exec','jakawi-web-1','nginx','-t']);run(['docker','exec','jakawi-web-1','nginx','-s','reload'])
 assert snapshot()==read('before.json'), 'Historical rows changed before provisioning'
 output=run(['docker','exec','--user','82:82','jakawi-app-1','php','artisan','pioneer:prepare-offer','--open'])
 (W/'provision.log').write_bytes(output)
 print('COM Pionero deployed and offer opened')
def verify():
 release=read('release.json')
 for attempt in range(60):
  try:
   assert all(s['running'] and s['revision']==release['revision'] for s in state())
   with urllib.request.urlopen('http://127.0.0.1:8080/up',timeout=4) as r:assert r.status==200
   break
  except Exception:
   if attempt==59:raise
   time.sleep(2)
 assert snapshot()==read('before.json'), 'Historical rows changed; review before promotion'
 checks={}
 for path in ['/up','/membresia','/membresia/checkout?oferta=pioneer','/membresia/checkout?oferta=standard','/api/membresia/oferta/pionero','/api/membresia/oferta']:
  with urllib.request.urlopen('https://jakawi.com'+path,timeout=30) as response:
   body=response.read().decode();assert response.status==200;checks[path]=response.status
   if path=='/membresia':assert 'pionero' in body and '127.0.0.1:' not in body and '@vite/client' not in body
   if 'checkout?oferta=pioneer' in path:assert '1 PRODUCTO DIGITAL GRATIS' in body and 'HASTA 50%' in body and '30%' in body and 'QUIERO SER PIONERO' in body
   if 'checkout?oferta=standard' in path:assert '12 meses de beneficios' in body
   if path=='/api/membresia/oferta/pionero':
    offer=json.loads(body);assert offer['enabled'] and offer['duration_months']==15 and offer['eligible_product_count']>100
   if path=='/api/membresia/oferta':assert json.loads(body)['duration_months']==12
 for service in ['app','web']:
  assert read('validation.json')['manifest_sha256']==run(['docker','exec','jakawi-'+service+'-1','sha256sum','/var/www/html/public/build/manifest.json']).decode().split()[0]
 save('LIVE.json',{'result':'PASS',**release,'public_checks':checks,'historical_records_unchanged':True,'eligible_gift_products':offer['eligible_product_count'],'bank_tests':False})
 print('COM LIVE PASS')
def promote():
 assert read('LIVE.json')['result']=='PASS';guard();git('push','origin','HEAD:refs/heads/main')
 assert git('ls-remote','origin','refs/heads/main').split()[0]==git('rev-parse','HEAD');print('COM main: '+git('rev-parse','HEAD'))
def rollback():
 backup=pathlib.Path(read('release.json')['backup'])
 # Keep all membership, gift and commercial rights. Never restore the database.
 for f in ['compose.yaml','release.env']:install(backup/f,P/f)
 run(compose()+['up','-d','--no-deps','--no-build','--pull','never',*SERVICES])
 run(['docker','exec','--user','82:82','jakawi-app-1','php','artisan','view:clear']);run(['docker','exec','jakawi-web-1','nginx','-s','reload'])
 print('COM runtime rolled back; additive rights and purchases retained')
if __name__=='__main__':
 W.mkdir(exist_ok=True)
 with (P/'.release-control.lock').open('a') as lock:
  fcntl.flock(lock,fcntl.LOCK_EX|fcntl.LOCK_NB)
  assert sys.argv[1] in ['build','prepare','deploy','verify','promote','rollback']
  globals()[sys.argv[1]]()
