#!/usr/bin/env python3
"""Shared CobraFacil integration for existing digital and membership payments; private credentials disabled by default."""
import base64,datetime,fcntl,hashlib,json,os,pathlib,shutil,subprocess,sys,urllib.request
os.umask(0o077)
R=pathlib.Path(os.environ.get('JAKAWI_REPOSITORY','/srv/workspaces/jakawi/com/cobrafacil'))
P=pathlib.Path('/opt/sites/jakawi.com')
W=pathlib.Path(os.environ.get('JAKAWI_RELEASE_EVIDENCE','/srv/workspaces/jakawi/com/cobrafacil-evidence'))
BASE=os.environ.get('JAKAWI_RUNTIME_BASE','80b2c8d064720a7017347387acbf516562e84243')
SOURCE_BASE=os.environ.get('JAKAWI_SOURCE_BASE','80b2c8d064720a7017347387acbf516562e84243')
SERVICES=['app','web','worker','scheduler']
S=P/'cobrafacil-release-private'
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
 allowed=set(['app/app/Http/Controllers/AdminDigitalSalesController.php', 'app/app/Http/Controllers/DigitalOrderController.php', 'app/app/Http/Controllers/GatewayController.php', 'app/app/Http/Controllers/MembershipBankController.php', 'app/app/Jobs/ProcessGatewayEvent.php', 'app/app/Jobs/ReconcileJakawiBank.php', 'app/app/Jobs/SendDigitalOrderEmail.php', 'app/app/Jobs/ValidateDigitalReceipt.php', 'app/app/Models/DigitalOrder.php', 'app/app/Models/DigitalPayment.php', 'app/app/Models/GatewayEvent.php', 'app/app/Models/GatewayPayment.php', 'app/app/Models/MembershipBankPayment.php', 'app/app/Notifications/DigitalOrderStatus.php', 'app/app/Payments/CobraFacil.php', 'app/app/Payments/CobraFacilException.php', 'app/app/Services/BankPaymentReference.php', 'app/app/Services/DigitalCheckout.php', 'app/app/Services/DigitalGuestCheckout.php', 'app/app/Services/DigitalPaymentVerification.php', 'app/app/Services/DigitalProductQr.php', 'app/app/Services/DigitalSaleAvailability.php', 'app/app/Services/GatewayCheckout.php', 'app/app/Services/HostedApps.php', 'app/app/Services/MembershipBankCheckout.php', 'app/app/Services/MembershipBankImport.php', 'app/app/Services/MembershipReceiptVision.php', 'app/app/Services/MembershipService.php', 'app/bootstrap/app.php', 'app/config/cobrafacil.php', 'app/database/migrations/2026_12_01_000002_add_digital_receipt_validation.php', 'app/database/migrations/2026_12_01_000003_add_cobrafacil.php', 'app/resources/js/components/digital-state.ts', 'app/resources/js/components/gateway-payment.tsx', 'app/resources/js/pages/admin/digital/order.tsx', 'app/resources/js/pages/admin/digital/orders.tsx', 'app/resources/js/pages/digital/library.tsx', 'app/resources/js/pages/digital/order.tsx', 'app/resources/views/membership-bank/admin.blade.php', 'app/resources/views/membership-bank/checkout.blade.php', 'app/resources/views/membership-bank/gateway.blade.php', 'app/resources/views/membership-bank/payment-detail.blade.php', 'app/routes/console.php', 'app/routes/digital.php', 'app/routes/gateway.php', 'app/tests/Feature/CobraFacilTest.php', 'app/tests/Feature/DigitalAiCheckoutTest.php', 'docker/new-server/cobrafacil-release-control.py', 'docker/new-server/digital-ai-checkout-release-control.py', 'docs/payments/cobrafacil.md'])
 assert set(git('diff','--name-only',SOURCE_BASE,'HEAD').splitlines())<=allowed
 v=read('validation.json');assert v['result']=='PASS' and v['revision']==git('rev-parse','HEAD')
 assert v['manifest_sha256']==hashlib.sha256((R/'app/public/build/manifest.json').read_bytes()).hexdigest()
def build():
 guard_source();images={};revision=git('rev-parse','HEAD')
 for target in ['app','web']:
  tag='jakawi-'+target+':cobrafacil'
  run(['env','DOCKER_BUILDKIT=0','docker','build','--network','none','--memory','768m','--memory-swap','768m','--cpu-period','100000','--cpu-quota','75000','--build-arg','SOURCE_REVISION='+revision,'--target',target,'-f',str(R/'docker/new-server/Dockerfile'),'-t',tag,str(R)])
  images[target]=run(['docker','image','inspect',tag,'--format','{{.Id}}']).decode().strip()
 save('images.json',images);print('Build PASS')
def snapshot():
 php=b"<?php require 'vendor/autoload.php';$a=require 'bootstrap/app.php';$a->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();$d=Illuminate\\Support\\Facades\\DB::class;$out=['products'=>$d::table('digital_products')->orderBy('id')->get()];$exclude=json_decode('{\"digital_orders\":[\"payment_provider\",\"notification_log\"],\"membership_bank_payments\":[\"payment_provider\",\"purchase_terms\"],\"digital_payments\":[\"gateway_payment_id\",\"receipt_mime\",\"validation_status\",\"validation_version\",\"validation_result\",\"validation_attempts\",\"validation_claimed_at\",\"validated_at\",\"reconciliation_status\",\"bank_movement_id\",\"reconciliation_evidence\",\"reconciliation_reviewed_at\",\"statement_disk\"]}',true);foreach(['digital_orders','digital_payments','digital_order_links','digital_access_grants','digital_gifts','app_settings','users','memberships','membership_bank_payments','membership_bank_imports','membership_bank_movements','bank_statement_entries','jakawi_bank_reconciliations','landing_presentations'] as $t)$out[$t]=hash('sha256',json_encode($d::table($t)->select(array_values(array_diff($a->make('db')->getSchemaBuilder()->getColumnListing($t),$exclude[$t]??[])))->orderBy($t==='jakawi_bank_reconciliations'?'movement_id':'id')->get()));echo json_encode($out);"
 state=json.loads(run(['docker','exec','-i','jakawi-app-1','php'],php))
 store=pathlib.Path('/srv/sites/jakawi.store/apps')
 state['store_files']={str(p.relative_to(store)):hashlib.sha256(p.read_bytes()).hexdigest() for p in store.rglob('*') if p.is_file()}
 state['smtp_configuration_sha256']=hashlib.sha256((P/'transactional-mail.env').read_bytes()).hexdigest()
 state['other_services']={c['Name']:c['Id'] for c in json.loads(run(['docker','inspect','jakawi-club-app','crm-jakawi-private-app-1']))}
 state['store_runtime']={f:hashlib.sha256((pathlib.Path('/opt/sites/jakawi.store')/f).read_bytes()).hexdigest() for f in ['compose.yaml','nginx.conf','php.ini']}
 return state
def prepare():
 guard_source();state=inspect();assert all(c['Config']['Labels']['org.opencontainers.image.revision']==BASE for c in state)
 assert not (W/'release-metadata.json').exists(), 'Prepare already exists; do not overwrite its baseline.'
 b=pathlib.Path('/var/backups/jakawi.com')/(datetime.datetime.now(datetime.timezone.utc).strftime('%Y%m%dT%H%M%SZ')+'-cobrafacil')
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
  if s!='web':candidate['services'][s].setdefault('env_file',[]).append('/opt/sites/jakawi.com/cobrafacil.env')
 S.mkdir(mode=0o700,exist_ok=True)
 (S/'compose.candidate.json').write_text(json.dumps(candidate))
 run(compose(S/'compose.candidate.json')+['config','--quiet'])
 env=(P/'release.env').read_text().splitlines()
 (W/'release.env').write_text('\n'.join('APP_IMAGE='+images['app'] if l.startswith('APP_IMAGE=') else 'WEB_IMAGE='+images['web'] if l.startswith('WEB_IMAGE=') else l for l in env)+'\n')
 save('release-metadata.json',{'revision':git('rev-parse','HEAD'),'base':BASE,'backup':str(b),'canonical_base':git('ls-remote','origin','refs/heads/main').split()[0]})
 print('Backup and rollback PASS: '+str(b))
def migrate():
 guard_source()
 for migration in ['2026_12_01_000002_add_digital_receipt_validation.php','2026_12_01_000003_add_cobrafacil.php']:
  run(compose(S/'compose.candidate.json')+['run','--rm','--no-deps','--pull','never','app','php','artisan','migrate','--path=database/migrations/'+migration,'--force'])
 assert snapshot()==read('protected-before.private.json'), 'Existing data changed during additive migration'
 save('migration.json',{'result':'PASS','revision':git('rev-parse','HEAD'),'mode':'ADDITIVE; existing columns and rows preserved'})
 print('Additive migration PASS')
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
 assert before==after, 'Protected products, QR settings, prices, historical orders, rights or STORE changed'
 assert read('validation.json')['manifest_sha256']==run(['docker','exec','jakawi-app-1','sha256sum','public/build/manifest.json']).decode().split()[0]
 smoke=read('live-smoke.json');assert smoke['result']=='PASS' and smoke['revision']==m['revision']
 with urllib.request.urlopen('https://jakawi.com/explorar',timeout=20) as r:assert r.status==200
 save('LIVE.json',{'result':'PASS','revision':m['revision'],'rollback':BASE,'backup':m['backup'],'products_settings_historical_orders_rights_store_club_crm':'UNCHANGED','schema':'New provider attempts and durable events; optional columns; membership renewal reference index; existing rows unchanged','mail':'UNCHANGED: existing SES SMTP and database queue','explore':'PASS'})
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
