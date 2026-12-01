<?php
namespace Tests\Feature;

use App\Jobs\ValidateDigitalReceipt;
use App\Models\{AppSetting, DigitalAccessGrant, DigitalOrder, DigitalPayment, DigitalProduct, Membership, Partner, User};
use App\Services\{DigitalCheckout, DigitalCollection, DigitalFiles, DigitalPaymentVerification, HostedApps, MembershipReceiptVision};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{DB, Http, Notification, Storage};
use Illuminate\Support\Str;
use Tests\TestCase;

class DigitalAiCheckoutTest extends TestCase
{
    use RefreshDatabase;
    private array $aiData = [];
    private bool $providerFails = false;
    private User $buyer;
    private User $admin;
    private DigitalProduct $product;
    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();Storage::fake('digital-private');Storage::fake('membership-private');Http::preventStrayRequests();
        config(['jakawi.prelaunch_mode'=>false,'receipt_ai.api_key'=>'test-only','hosted_apps.secret'=>str_repeat('qa',32),
            'hosted_apps.apps'=>['qa-app'=>['entry'=>'https://jakawi.store/qa-app/_entry','health'=>'https://jakawi.store/qa-app/_health']]]);
        Http::fake(['https://api.openai.com/v1/responses'=>fn () => $this->providerFails ? Http::response([],503) : Http::response(['status'=>'completed','output'=>[['content'=>[['type'=>'output_text','text'=>json_encode($this->aiData)]]]]]), 'https://jakawi.store/qa-app/_health'=>Http::response(['protected'=>true,'functional'=>true]),'https://jakawi.store/qa-app/*'=>Http::response('',403)]);
        $this->buyer=User::factory()->create();$this->admin=User::factory()->create(['is_admin'=>true]);
        AppSetting::updateOrCreate(['key'=>DigitalCollection::KEY],['value'=>['enabled'=>true,'exclusive_account'=>true,'bank'=>'Banco Ganadero','account'=>'123456789','holder'=>'JAKAWI QA','currency'=>'BOB','version'=>'qa','account_key'=>hash('sha256','Banco Ganadero|123456789')]]);
        $this->product=DigitalProduct::create(['partner_id'=>Partner::where('slug','jakawi-digital')->value('id'),'name'=>'Aplicación QA','short_description'=>'Compra QA','description'=>'Aplicación QA controlada','category'=>'Bienestar','access_terms'=>'Uso QA','cover_path'=>'qa/cover.webp','slug'=>'qa-app','app_key'=>'qa-app','delivery_type'=>'hosted_app','status'=>'published','public_price'=>'59.90','member_price'=>'39.50','currency'=>'BOB','support_information'=>'Solicita una revisión mediante el canal de soporte JAKAWI.']);
        foreach (['public','member'] as $i=>$tier) app(\App\Services\DigitalProductQr::class)->save($this->product,$tier,UploadedFile::fake()->image($tier.'.png',20+$i,20),true,$this->admin->id);
        app(\App\Services\DigitalSaleAvailability::class)->configure($this->product,true,true,$this->admin->id);
    }
    private function receipt(string $id): UploadedFile { return UploadedFile::fake()->createWithContent($id.'.pdf',"%PDF-1.4\n% QA ONLY ".$id."\n%%EOF"); }
    private function order(bool $email=false): DigitalOrder
    {
        if ($email) {
            Membership::create(['user_id'=>$this->buyer->id,'status'=>'active','type'=>'standard','starts_at'=>now()->subDay(),'ends_at'=>now()->addDay(),'amount_paid'=>'100.00']);
            $this->post('/productos-digitales/qa-app/comprar',['email'=>$this->buyer->email])->assertSessionHasNoErrors();
        } else $this->actingAs($this->buyer)->post('/productos-digitales/qa-app/comprar',['name'=>'','email'=>''])->assertSessionHasNoErrors();
        return DigitalOrder::sole();
    }
    private function report(DigitalOrder $o, string $id='receipt'): DigitalPayment
    {
        $this->post('/mi-jakawi/productos-digitales/pedidos/'.$o->reference.'/comprobante',['receipt'=>$this->receipt($id)])->assertRedirect()->assertSessionHasNoErrors();
        return $o->payments()->latest('id')->firstOrFail();
    }
    private function data(DigitalPayment $p, array $override=[]): array
    {
        $data=[...array_fill_keys([...MembershipReceiptVision::FIELDS,...MembershipReceiptVision::DIGITAL_FIELDS],null),
            'reference'=>'TX-QA-000123','amount'=>$p->order->amount,'currency'=>'BOB','date'=>now()->timezone('America/La_Paz')->toDateString(),'time'=>now()->timezone('America/La_Paz')->format('H:i:s'),
            'recipient'=>'JAKAWI QA','destination_account'=>'123456789','destination_bank'=>'Banco Ganadero','transfer_status'=>'completed','alteration_status'=>'no_visible_signs','confidence'=>'high',...$override];
        $data['evidence']=array_map(fn($v)=>is_string($v)?$v:null,$data);
        return $data;
    }
    private function validateReceipt(DigitalPayment $p, array $override=[]): void
    {
        $this->aiData = $this->data($p,$override);
        (new ValidateDigitalReceipt($p->id,$p->validation_version))->handle(app(MembershipReceiptVision::class));
    }
    private function statement(DigitalPayment $p, bool $credit=true, bool $complete=true): int
    {
        $id=(string)Str::uuid();$path='statements/'.$id.'.pdf';$bytes='%PDF-1.4 QA STATEMENT '.$id;Storage::disk('membership-private')->put($path,$bytes);
        $date=$p->validation_result['extracted']['date'];
        $import=DB::table('membership_bank_imports')->insertGetId(['sha256'=>hash('sha256',$bytes),'account_key'=>'123456789','bank'=>'Banco Ganadero','path'=>$path,'admin_id'=>$this->admin->id,
            'period_start'=>$date,'period_end'=>$date,'document_metadata'=>json_encode(['account'=>'123456789','currency'=>'BOB','balance_verified'=>$complete]),'processing_status'=>'processed','created_at'=>now(),'updated_at'=>now()]);
        if ($credit) DB::table('membership_bank_movements')->insert(['import_id'=>$import,'account_key'=>'123456789','fingerprint'=>hash('sha256',$id),'paid_date'=>$date,'paid_time'=>$p->validation_result['extracted']['time'],
            'reference'=>$p->bank_reference,'description'=>'JAKAWI pago digital QA','amount'=>$p->order->amount,'credit'=>$p->order->amount,'debit'=>'0.00','reconciliation_hold'=>false,'created_at'=>now(),'updated_at'=>now()]);
        return $import;
    }
    public function test_valid_ai_immediately_grants_protected_app_without_marking_bank_confirmed_and_is_idempotent(): void
    {
        $this->get('/productos-digitales/qa-app/comprar')->assertOk();$this->assertDatabaseCount('digital_orders',0);
        $o=$this->order();$this->get('/mi-jakawi/productos-digitales/pedidos/'.$o->reference.'/qr')->assertOk();
        $p=$this->report($o);$this->assertSame('queued',$p->validation_status);$this->assertDatabaseCount('digital_access_grants',0);
        $this->validateReceipt($p);$p->refresh();$o->refresh();
        $this->assertSame('approved',$p->validation_status);$this->assertSame('pending',$p->reconciliation_status);$this->assertSame('under_review',$p->status);$this->assertSame('pending',$o->status);$this->assertNull($o->confirmed_at);
        $grant=$o->access;$this->assertSame('ready',$grant->delivery_status);$this->assertSame($this->buyer->id,$grant->user_id);
        $this->get('/mi-jakawi/productos-digitales/accesos/'.$grant->id.'/app')->assertOk();
        $this->validateReceipt($p);$this->report($o);$this->assertDatabaseCount('digital_access_grants',1);$this->assertDatabaseCount('digital_payments',1);
        Http::assertSent(fn($r)=>$r->url()==='https://api.openai.com/v1/responses' && $r['store']===false && !str_contains(json_encode($r->data()),$this->buyer->email));
        $this->assertNotEmpty($p->validation_result['extracted']['evidence']);
    }
    public function test_uncertain_receipt_requires_review_blurry_receipt_allows_replacement_and_no_right_is_granted(): void
    {
        $o=$this->order();$p=$this->report($o);$this->validateReceipt($p,['reference'=>null]);
        $this->assertSame('review_required',$p->fresh()->validation_status);$this->assertDatabaseCount('digital_access_grants',0);
        $this->actingAs($this->admin)->post('/admin/digital/pagos/'.$p->id.'/rechazar',['reason'=>'Solicitar imagen completa'])->assertRedirect();
        $this->actingAs($this->buyer);$next=$this->report($o,'blurry');$this->validateReceipt($next,['confidence'=>'low']);
        $this->assertSame('rejected',$next->fresh()->status);$this->report($o,'clear-replacement');$this->assertDatabaseCount('digital_orders',1);$this->assertDatabaseCount('digital_payments',3);
        Storage::disk('digital-private')->assertExists($p->receipt_path);$this->assertDatabaseCount('digital_access_grants',0);
    }
    public function test_email_beneficiary_gets_initial_access_but_payer_and_recovery_link_never_open_the_account(): void
    {
        $o=$this->order(true);$p=$this->report($o);$this->validateReceipt($p);$grant=$o->fresh()->access;$this->assertSame($this->buyer->id,$grant->user_id);$this->assertGuest();
        $base='/mi-jakawi/productos-digitales/pedidos/'.$o->reference;
        $r=$this->get($base)->assertInertia(fn($page)=>$page->where('order.access',null)->where('order.access_ready',true)->where('beneficiary.payer',true)->missing('order.user_id'));
        $url=$r->viewData('page')['props']['trackingUrl'];$this->flushSession();$this->get($url)->assertRedirect($base);$this->assertGuest();
        $this->get('/mi-jakawi/productos-digitales/accesos/'.$grant->id.'/app')->assertRedirect('/login');
        $this->actingAs(User::factory()->create())->get('/mi-jakawi/productos-digitales/accesos/'.$grant->id.'/app')->assertForbidden();
        $this->actingAs($this->buyer)->get('/mi-jakawi/productos-digitales/accesos/'.$grant->id.'/app')->assertOk();
    }
    public function test_different_receipt_cannot_reuse_same_bank_transaction_for_another_order(): void
    {
        $o=$this->order();$p=$this->report($o);$this->validateReceipt($p);
        $other=User::factory()->create();$this->actingAs($other)->post('/productos-digitales/qa-app/comprar')->assertSessionHasNoErrors();$o2=DigitalOrder::latest('id')->first();
        $p2=$this->report($o2,'duplicate-transaction');$this->validateReceipt($p2);
        $this->assertSame('review_required',$p2->fresh()->validation_status);$this->assertSame('duplicate',$p2->fresh()->validation_result['reason']);$this->assertDatabaseCount('digital_access_grants',1);
    }
    public function test_positive_statement_settles_financial_payment_without_duplicate_right_or_ready_notification(): void
    {
        $o=$this->order();$p=$this->report($o);$this->validateReceipt($p);$this->statement($p->fresh());
        $service=app(DigitalPaymentVerification::class);$this->assertSame(1,$service->reconcile());$this->assertSame(0,$service->reconcile());
        $this->assertSame('reconciled',$p->fresh()->reconciliation_status);$this->assertSame('confirmed',$o->fresh()->status);$this->assertNotNull($p->fresh()->bank_movement_id);$this->assertDatabaseCount('digital_access_grants',1);
        $this->actingAs($this->admin)->get('/admin/digital/pagos/'.$p->id.'/statement')->assertOk();
        Notification::assertSentOnDemand(\App\Notifications\DigitalOrderStatus::class, fn($n)=>$n->stage==='ready');
        $this->assertArrayHasKey('ready:default',$o->fresh()->notification_log);
    }
    public function test_partial_or_absent_statements_never_suspend_and_confirmed_discrepancy_only_suspends_its_right_then_restores(): void
    {
        $o=$this->order();$p=$this->report($o);$this->validateReceipt($p);$grant=$o->fresh()->access;
        $apps=app(HostedApps::class);
        $different=$this->product->replicate();$different->slug='qa-other';$different->app_key='qa-other';$different->name='Otra aplicación QA';$different->save();
        $other=$o->replicate();$other->digital_product_id=$different->id;$other->reference=(string)Str::uuid();$other->status='confirmed';$other->save();
        $otherGrant=DigitalAccessGrant::create(['digital_order_id'=>$other->id,'user_id'=>$this->buyer->id,'digital_product_id'=>$different->id,'status'=>'active','delivery_status'=>'ready']);
        $this->travel(2)->days();
        $credential=$apps->consume($apps->issue($grant),'qa-app')['credential'];$this->assertTrue($apps->check($credential,'qa-app'));
        $partial=$this->statement($p->fresh(),false,false);$service=app(DigitalPaymentVerification::class);$service->reconcile();$this->assertSame('active',$grant->fresh()->status);
        $this->actingAs($this->admin)->post('/admin/digital/pagos/'.$p->id.'/discrepancia',['import_id'=>$partial,'complete_statement'=>true,'reason'=>'QA parcial'])->assertUnprocessable();
        $full=$this->statement($p->fresh(),false,true);$service->reconcile();$this->assertSame('active',$grant->fresh()->status);
        $this->post('/admin/digital/pagos/'.$p->id.'/discrepancia',['import_id'=>$full,'complete_statement'=>false,'reason'=>'QA sin confirmar'])->assertSessionHasErrors('complete_statement');
        $this->post('/admin/digital/pagos/'.$p->id.'/discrepancia',['import_id'=>$full,'complete_statement'=>true,'reason'=>'QA extracto completo revisado'])->assertRedirect();
        $this->assertSame('suspended',$grant->fresh()->status);$this->assertSame('active',$otherGrant->fresh()->status);$this->assertFalse($apps->check($credential,'qa-app'));
        $this->postJson('/internal/hosted-app/exchange',['action'=>'check','app'=>'qa-app','credential'=>$credential],['Authorization'=>'Bearer '.config('hosted_apps.secret')])->assertJsonPath('authorized',false);
        $this->actingAs($this->buyer)->get('/mi-jakawi/productos-digitales/accesos/'.$grant->id.'/app')->assertForbidden();
        $this->get('/mi-jakawi/productos-digitales/pedidos/'.$o->reference)->assertInertia(fn($page)=>$page->where('order.restricted',true));
        $this->statement($p->fresh(),true,true);$this->assertSame(1,$service->reconcile());$this->assertSame('active',$grant->fresh()->status);$this->assertTrue($apps->check($credential,'qa-app'));$this->assertDatabaseCount('digital_access_grants',2);
    }
    public function test_provider_failure_keeps_receipt_for_review_without_denial_or_grant(): void
    {
        $o=$this->order();$p=$this->report($o);$this->providerFails=true;
        for($i=0;$i<3;$i++) try { (new ValidateDigitalReceipt($p->id,$p->validation_version))->handle(app(MembershipReceiptVision::class)); } catch(\RuntimeException $e) { $this->assertSame('digital_receipt_validation_retry',$e->getMessage()); }
        $this->assertSame('review_required',$p->fresh()->validation_status);$this->assertSame('under_review',$p->fresh()->status);$this->assertDatabaseCount('digital_access_grants',0);Storage::disk('digital-private')->assertExists($p->receipt_path);
    }
    public function test_receipt_mismatches_and_alterations_never_approve_and_reported_reference_cannot_contradict_ai(): void
    {
        $o=$this->order();$p=$this->report($o);$service=app(DigitalPaymentVerification::class);$vision=app(MembershipReceiptVision::class);
        foreach ([['amount'=>'1.00'],['currency'=>'USD'],['recipient'=>'Otra Persona'],['destination_account'=>'987654321'],['reference'=>'JK-000123'],['reference'=>'JAKAWI'],['transfer_status'=>'failed'],['alteration_status'=>'suspicious'],['date'=>null]] as $override) {
            $this->assertNotSame('approved',$service->decision($o,$vision->normalize($this->data($p,$override),true))['status']);
        }
        $p->update(['reported_bank_reference'=>'OTHER-TX']);$this->validateReceipt($p);$this->assertSame('review_required',$p->fresh()->validation_status);$this->assertDatabaseCount('digital_access_grants',0);
    }
    public function test_unknown_guest_receipt_can_be_validated_before_identity_and_grant_is_created_after_secure_completion(): void
    {
        $this->post('/productos-digitales/qa-app/comprar',['name'=>'Invitado QA','email'=>'new-digital-qa@qa.invalid'])->assertSessionHasNoErrors();$o=DigitalOrder::sole();$p=$this->report($o);$this->validateReceipt($p);
        $this->assertSame('approved',$p->fresh()->validation_status);$this->assertDatabaseCount('digital_access_grants',0);$this->assertGuest();
        $url=null;Notification::assertSentOnDemand(\App\Notifications\DigitalOrderStatus::class,function($n) use (&$url){ if($n->stage!=='confirmation')return false;$url=$n->url;return true;});
        $base='/mi-jakawi/productos-digitales/pedidos/'.$o->reference;$this->get($url)->assertRedirect($base);$this->post($base.'/verificar')->assertRedirect();$this->post($base.'/cuenta',['password'=>'legitimate-user-password-123'])->assertSessionHasNoErrors();
        $this->assertAuthenticated();$o->refresh();$this->assertNotNull($o->user_id);$this->assertSame($o->user_id,$o->access->user_id);$this->assertSame('ready',$o->access->delivery_status);$this->assertSame('pending',$o->status);$this->assertDatabaseCount('digital_access_grants',1);
    }

}
