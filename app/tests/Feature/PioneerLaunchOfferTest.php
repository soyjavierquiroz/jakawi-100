<?php
namespace Tests\Feature;

use App\Jobs\{ProcessGatewayEvent, SendPurchaseAccess};
use App\Models\{AppSetting, DigitalAccessGrant, DigitalGift, DigitalProduct, GatewayEvent, GatewayPayment, Membership, MembershipBankPayment, Partner, User};
use App\Notifications\PurchaseAccessReady;
use App\Payments\CobraFacil;
use App\Services\{DigitalGifts, GatewayCheckout, MembershipOffer, MembershipService, MembershipStatus, PioneerOffer};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Cache, DB, Http, Notification, Queue, Storage};
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PioneerLaunchOfferTest extends TestCase
{
    use RefreshDatabase;
    private DigitalProduct $product;
    protected function setUp(): void
    {
        parent::setUp();
        config(['jakawi.prelaunch_mode'=>false, 'jakawi.membership.official_launch_date'=>null, 'digital_gifts.enabled'=>false,
            'cobrafacil.enabled'=>true,'cobrafacil.api_key'=>'qa','cobrafacil.secret'=>'qa-only-secret','cobrafacil.account'=>'123','cobrafacil.holder'=>'QA']);
        Notification::fake(); Queue::fake(); Storage::fake('digital-private');
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        Cache::forever(app(CobraFacil::class)->verificationKey(),true);
        Http::preventStrayRequests();
        Http::fake(['https://api.cobrafacil.click/api/v1/payments/generate-qr'=>function($r){
            return Http::response(['success'=>true,'data'=>['paymentId'=>'PAY-'.GatewayPayment::max('id'),'orderId'=>$r['orderId'],
                'amount'=>$r['amount'],'currency'=>'BOB','status'=>'PENDING','qrImageBase64'=>'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a5S8AAAAASUVORK5CYII=', 'expiresAt'=>now()->addMinutes(30)->toIso8601String()]]);
        }]);
        $pdf="%PDF-1.4\nQA PIONERO\n%%EOF";
        Storage::disk('digital-private')->put('products/pioneer.pdf',$pdf);
        $this->product=DigitalProduct::create(['partner_id'=>Partner::where('slug','jakawi-digital')->value('id'),'name'=>'Bono Pionero QA','slug'=>'bono-pionero-qa',
            'status'=>'published','currency'=>'BOB','public_price'=>'49.00','welcome_gift_enabled'=>true,'file_path'=>'products/pioneer.pdf','file_sha256'=>hash('sha256',$pdf),'gift_pdf_sha256'=>hash('sha256',$pdf)]);
        AppSetting::updateOrCreate(['key'=>PioneerOffer::KEY],['value'=>['enabled'=>true,'amount'=>'100.00']]);
    }
    private function buy(string $email='pioneer@qa.invalid'): MembershipBankPayment
    {
        $this->get('/membresia/checkout?oferta=pioneer')->assertOk()->assertSee('1 PRODUCTO DIGITAL GRATIS')->assertSee('30%')->assertSee('Hasta 50% Partners')->assertSee('Completa tu compra Pionero')->assertSee('Ingresa tus datos para generar tu QR exclusivo de pago.')->assertSee('GENERAR MI QR DE PAGO')->assertSee('Pago seguro con CobraFácil · Confirmación automática · Sin comprobantes')->assertDontSee('QUIERO SER PIONERO POR');
        $response=$this->post('/membresia/checkout',['name'=>'Pionero QA','email'=>$email,'offer'=>'pioneer'])->assertSessionHasNoErrors();
        $order=MembershipBankPayment::latest('id')->firstOrFail();
        $response->assertRedirect('/membresia/checkout?orden='.$order->reference);
        return $order;
    }
    private function pay(MembershipBankPayment $order): void
    {
        $g=app(GatewayCheckout::class)->latest($order);
        $raw=json_encode(['event'=>'payment.success','data'=>['paymentId'=>$g->payment_id,'orderId'=>$g->order_key,
            'amount'=>$g->amount,'currency'=>'BOB','paidAt'=>now()->toIso8601String(),'bankTransactionId'=>'TX-'.$g->id]]);
        $this->call('POST','/payments/cobrafacil/webhook',[],[],[],['CONTENT_TYPE'=>'application/json','HTTP_X_GATEWAY_SIGNATURE'=>hash_hmac('sha256',$raw,'qa-only-secret')],$raw)->assertOk();
        $event=GatewayEvent::latest('id')->firstOrFail();
        (new ProcessGatewayEvent($event->id))->handle();
        $this->assertSame('processed',$event->fresh()->status,$event->fresh()->error_code??'');
        (new ProcessGatewayEvent($event->id))->handle();
    }
    public function test_guest_payment_delivers_one_membership_gift_and_permanent_terms_without_login(): void
    {
        $order=$this->buy();$this->assertNull($order->user_id);$this->assertGuest();
        $this->get('/membresia/checkout?orden='.$order->reference)->assertOk()->assertSee('QR dinámico CobraFácil')->assertSee('Pago único');
        if ($path=getenv('PIONEER_QA_HTML')) file_put_contents($path,$this->get('/membresia/checkout?orden='.$order->reference)->getContent());
        $this->pay($order);$m=$order->fresh()->membership;
        $this->assertSame('pioneer',$m->type);$this->assertTrue($m->isActive());$this->assertNull($m->effectiveEndsAt());
        $this->assertSame(15,$order->purchase_terms['duration_months']);$this->assertDatabaseCount('pioneer_entitlements',1);$this->assertDatabaseCount('digital_gifts',1);$this->assertDatabaseCount('memberships',1);
        $this->assertSame(30,$order->purchase_terms['commercial']['direct_membership_percent']);$this->assertSame(50,$order->purchase_terms['commercial']['partner_max_percent']);
        $this->assertDatabaseCount('reward_transactions',0);$this->assertGuest();
        $standardUser=User::factory()->create();app(MembershipService::class)->activate($standardUser,null);
        $this->assertSame(0,DigitalGift::where('user_id',$standardUser->id)->count(), 'Pionero must not enable standard gifts globally');
        $this->get('/membresia/checkout?orden='.$order->reference)->assertSee('¡Bienvenido a JAKAWI PIONERO!')->assertSee('ELEGIR MI REGALO DIGITAL');
        $this->actingAs($m->user)->get('/mi-jakawi')->assertInertia(fn(Assert $p)=>$p->where('membershipStatus.pioneer_badge',true)->where('hasWelcomeGift',true)->etc());
    }
    public function test_gift_is_selected_later_once_and_remains_after_membership_expiry(): void
    {
        $order=$this->buy();$this->pay($order);$owner=$order->fresh()->user;
        $this->actingAs($owner)->get(PioneerOffer::GIFT_URL)->assertRedirect('/explorar?type=digital&gifts=1');
        config(['jakawi.membership.official_launch_date'=>now()->subMonths(16)->toDateString()]);
        $this->assertFalse($order->fresh()->membership->isActive());
        $this->assertNotNull(app(DigitalGifts::class)->pending($owner));
        $this->post('/productos-digitales/'.$this->product->slug.'/regalo-bienvenida',['confirm'=>true])->assertRedirect('/mi-jakawi/productos-digitales');
        $this->post('/productos-digitales/'.$this->product->slug.'/regalo-bienvenida',['confirm'=>true])->assertStatus(409);
        $this->assertDatabaseCount('digital_access_grants',1);$this->assertSame('claimed',DigitalGift::sole()->status);
        $this->get(PioneerOffer::GIFT_URL)->assertRedirect('/mi-jakawi/productos-digitales');
        $grant=DigitalAccessGrant::sole();$this->get('/mi-jakawi/productos-digitales/accesos/'.$grant->id.'/pdf')->assertOk();
        $this->assertTrue(app(MembershipStatus::class)->for($owner)['pioneer_badge']);
    }
    public function test_issued_terms_survive_closure_and_price_change_but_new_pioneer_orders_close(): void
    {
        $order=$this->buy();AppSetting::where('key',PioneerOffer::KEY)->update(['value'=>json_encode(['enabled'=>false,'amount'=>'150.00'])]);
        $this->pay($order);$this->assertSame('100.00',$order->fresh()->amount);$this->assertSame('pioneer',$order->fresh()->membership->type);
        $this->flushSession();$this->post('/membresia/checkout',['name'=>'Other QA','email'=>'other@qa.invalid','offer'=>'pioneer'])->assertStatus(422);
        $this->assertDatabaseCount('memberships',1);
    }
    public function test_standard_is_preserved_and_referral_is_not_lost(): void
    {
        $this->get('/membresia/checkout?oferta=standard&club_ref=ABCDEFGHIJKL&utm_campaign=pionero')->assertOk()->assertSee('12 meses');
        $this->post('/membresia/checkout',['name'=>'Standard QA','email'=>'standard@qa.invalid','offer'=>'standard'])->assertRedirect();
        $order=MembershipBankPayment::sole();$this->pay($order);$m=$order->fresh()->membership;
        $this->assertSame('standard',$m->type);$this->assertEquals($m->starts_at->copy()->addMonthsNoOverflow(12),$m->ends_at);
        $this->assertDatabaseCount('pioneer_entitlements',0);
        $raw=DB::table('membership_acquisition_origins')->where('id',$order->acquisition_origin_id)->value('attribution');
        $this->assertSame('ABCDEFGHIJKL',json_decode($raw,true)['club_referral_code']);
        $this->assertDatabaseCount('reward_transactions',0);
    }
    public function test_two_historical_pioneers_keep_records_and_existing_claim_is_never_duplicated(): void
    {
        config(['digital_gifts.enabled'=>true]);$members=[];
        foreach ([1,2] as $i) $members[]=Membership::create(['user_id'=>User::factory()->create()->id,'type'=>'pioneer','status'=>'active','starts_at'=>now()->subYears(2),'ends_at'=>now()->subYear(),'amount_paid'=>'100.00','notes'=>'Original '.$i]);
        app(DigitalGifts::class)->backfillWelcome($members[0]->user);
        app(DigitalGifts::class)->claim($members[0]->user,$this->product);
        $before=array_map(fn($m)=>$m->fresh()->getAttributes(),$members);
        $this->artisan('pioneer:prepare-offer')->assertSuccessful();$this->artisan('pioneer:prepare-offer')->assertSuccessful();
        $this->assertSame($before,array_map(fn($m)=>$m->fresh()->getAttributes(),$members));
        $this->assertDatabaseCount('digital_gifts',2);$this->assertDatabaseCount('pioneer_entitlements',2);$this->assertDatabaseCount('digital_access_grants',1);
        $this->assertSame('claimed',DigitalGift::where('user_id',$members[0]->user_id)->sole()->status);
        $members[1]->update(['status'=>'cancelled']);$this->assertTrue(app(MembershipStatus::class)->for($members[1]->user)['pioneer_badge']);
    }
    public function test_existing_account_ses_access_returns_directly_to_gift_and_no_password_is_changed(): void
    {
        $owner=User::factory()->create(['email'=>'existing@qa.invalid']);$password=$owner->password;
        $order=$this->buy('EXISTING@qa.invalid');$this->pay($order);$this->assertSame($owner->id,$order->fresh()->user_id);$this->assertSame($password,$owner->fresh()->password);
        (new SendPurchaseAccess('membership',$order->id))->handle();(new SendPurchaseAccess('membership',$order->id))->handle();
        Notification::assertSentToTimes($owner,PurchaseAccessReady::class,1);$notice=Notification::sent($owner,PurchaseAccessReady::class)->first();
        $this->get($notice->url)->assertRedirect('/login');
        $this->assertSame(PioneerOffer::GIFT_URL,session('purchase.auth_return'));
        $this->actingAs($owner)->get($notice->url)->assertRedirect(PioneerOffer::GIFT_URL);
    }
    public function test_admin_price_and_switch_and_prelaunch_deadline_are_independent_from_standard(): void
    {
        $this->actingAs(User::factory()->create(['is_admin'=>true]))->put('/admin/settings',['show_demo_banner'=>false,'pioneer_amount'=>'125.50','pioneer_enabled'=>true])->assertRedirect()->assertSessionHasNoErrors();
        $this->get('/api/membresia/oferta/pionero')->assertJsonPath('amount','125.50')->assertJsonPath('enabled',true)->assertJsonPath('duration_months',15)->assertJsonPath('eligible_product_count',1);
        $this->get('/api/membresia/oferta')->assertJsonPath('duration_months',12)->assertJsonPath('amount','100.00');
        config(['jakawi.membership.official_launch_date'=>now('America/La_Paz')->toDateString()]);
        $this->assertFalse(app(PioneerOffer::class)->current()['enabled']);
    }

    private function fixture(string $name, $response): void
    {
        if ($dir = getenv('PIONEER_QA_DIR')) file_put_contents($dir.'/'.$name.'.html', $response->getContent());
    }
    public function test_guest_switching_offers_never_reuses_other_terms_or_duplicates_legacy_orders(): void
    {
        $this->withSession([])->withCookie(config('session.cookie'),session()->getId());
        $this->post('/membresia/checkout',['name'=>'Standard QA','email'=>'standard@qa.invalid','offer'=>'standard'])->assertRedirect();
        $standard=MembershipBankPayment::sole();
        // Reproduce the pre-fix session-only idempotency key.
        $standard->update(['checkout_key'=>hash_hmac('sha256','membership|'.session()->getId(),config('app.key'))]);
        $before=$standard->fresh()->getAttributes();
        $this->get('/membresia/checkout?oferta=pioneer')->assertOk()->assertSee('1 PRODUCTO DIGITAL GRATIS')->assertDontSee('12 meses de beneficios');
        $pioneer=$this->buy();
        $this->assertNotSame($standard->id,$pioneer->id);
        $this->assertSame(PioneerOffer::PRODUCT,$pioneer->purchase_terms['product_key']);
        $this->get('/membresia/checkout?oferta=standard')->assertSee('12 meses de beneficios')->assertDontSee('1 PRODUCTO DIGITAL GRATIS')->assertDontSee('30%')->assertDontSee('Hasta 50% Partners');
        foreach (['standard','pioneer','pioneer','standard'] as $offer) {
            $this->post('/membresia/checkout',['name'=>'QA','email'=>'qa@qa.invalid','offer'=>$offer])->assertRedirect('/membresia/checkout?orden='.($offer==='pioneer'?$pioneer:$standard)->reference);
        }
        $this->get('/membresia/checkout?orden='.$standard->reference.'&oferta=pioneer')->assertStatus(409);
        $this->post('/membresia/checkout?orden='.$pioneer->reference,['offer'=>'standard'])->assertStatus(409);
        $this->assertSame($before,$standard->fresh()->getAttributes());
        $this->assertDatabaseCount('membership_bank_payments',2);$this->assertDatabaseCount('gateway_payments',2);
        $this->pay($standard);$this->assertSame('standard',$standard->fresh()->membership->type);
        $this->pay($pioneer);$this->assertSame('pioneer',$pioneer->fresh()->membership->type);
        $this->assertDatabaseCount('pioneer_entitlements',1);$this->assertDatabaseCount('digital_gifts',1);
    }
    public function test_authenticated_pending_orders_are_isolated_in_both_directions(): void
    {
        $this->actingAs(User::factory()->create());
        $this->post('/membresia/checkout',['offer'=>'standard'])->assertRedirect();$standard=MembershipBankPayment::sole();$before=$standard->getAttributes();
        $this->get('/membresia/checkout?oferta=pioneer')->assertSee('1 PRODUCTO DIGITAL GRATIS')->assertDontSee('12 meses de beneficios');
        $this->post('/membresia/checkout',['offer'=>'pioneer'])->assertRedirect();$pioneer=MembershipBankPayment::latest('id')->first();
        $this->get('/membresia/checkout?oferta=standard')->assertSee('12 meses de beneficios')->assertDontSee('30%');
        $this->post('/membresia/checkout',['offer'=>'pioneer'])->assertRedirect('/membresia/checkout?orden='.$pioneer->reference);
        $this->post('/membresia/checkout',['offer'=>'standard'])->assertRedirect('/membresia/checkout?orden='.$standard->reference);
        $this->assertDatabaseCount('membership_bank_payments',2);$this->assertSame($before,$standard->fresh()->getAttributes());
        $this->pay($pioneer);$this->assertSame('pioneer',$pioneer->fresh()->membership->type);
    }
    public function test_old_manual_standard_order_is_preserved_without_blocking_pioneer_purchase(): void
    {
        $user=User::factory()->create();$this->actingAs($user);
        $old=MembershipBankPayment::create(['user_id'=>$user->id,'origin'=>'COM','reference'=>(string)\Illuminate\Support\Str::uuid(),'checkout_event_id'=>(string)\Illuminate\Support\Str::uuid(),'checkout_at'=>now(),'amount'=>'100.00','status'=>'awaiting_payment','purchase_terms'=>['duration_days'=>365,'currency'=>'BOB']]);
        $before=$old->fresh()->getAttributes();
        $this->withSession(['membership.checkout_reference'=>$old->reference])->get('/membresia/checkout?oferta=pioneer')->assertSee('GENERAR MI QR DE PAGO')->assertDontSee('CONSULTAR MI ORDEN ANTERIOR');
        $this->post('/membresia/checkout',['offer'=>'pioneer'])->assertRedirect();
        $this->assertDatabaseCount('membership_bank_payments',2);$this->assertSame($before,$old->fresh()->getAttributes());
        $this->get('/membresia/checkout?orden='.$old->reference)->assertSee('CONSULTAR MI ORDEN ANTERIOR')->assertDontSee('1 PRODUCTO DIGITAL GRATIS');
    }
    public function test_selected_offer_survives_login_and_closed_pioneer_never_falls_back_to_standard(): void
    {
        foreach (['standard','pioneer'] as $offer) {
            $this->get('/membresia/checkout/login?oferta='.$offer)->assertRedirect('/login');
            $this->assertSame('/membresia/checkout?oferta='.$offer,session('purchase.auth_return'));
        }
        AppSetting::where('key',PioneerOffer::KEY)->update(['value'=>json_encode(['enabled'=>false,'amount'=>'100.00'])]);
        $this->get('/membresia/checkout?oferta=pioneer')->assertSee('La oferta Pionero está cerrada.')->assertDontSee('GENERAR MI QR DE PAGO');
        $this->post('/membresia/checkout',['offer'=>'pioneer','name'=>'QA','email'=>'closed@qa.invalid'])->assertStatus(422);
        $this->assertDatabaseCount('membership_bank_payments',0);
    }
    public function test_order_snapshot_drives_premium_checkout_and_qr_recovery_keeps_one_order(): void
    {
        AppSetting::where('key',PioneerOffer::KEY)->update(['value'=>json_encode(['enabled'=>true,'amount'=>'125.50'])]);
        $this->get('/membresia/checkout?oferta=pioneer')->assertSee('Bs 125,50')->assertSee('Pago único');
        $order=$this->buy();
        AppSetting::where('key',PioneerOffer::KEY)->update(['value'=>json_encode(['enabled'=>false,'amount'=>'200.00'])]);
        $page=$this->get('/membresia/checkout?orden='.$order->reference)->assertOk()->assertSee('125,50')->assertDontSee('200,00')->assertSee('15 meses')->assertSee('Bs 49')->assertSee('Insignia Pionero de por vida')->assertSee('30%')->assertSee('Hasta 50% Partners')->assertSee('¡Ya casi eres Pionero!')->assertSee('PAGA CON QR COBRAFÁCIL')->assertSee('QR válido hasta las')->assertDontSee('Vencimiento del QR, independiente de la oferta.')->assertDontSee('Asegura hoy los beneficios especiales')->assertSee('QR dinámico CobraFácil')->assertSee('Sin comprobantes')->assertSee('GUARDAR QR')->assertDontSee('GENERAR MI QR DE PAGO')->assertDontSee('Ya pagué');
        $this->assertSame(1,substr_count($page->getContent(),'Pago seguro con CobraFácil · Confirmación automática · Sin comprobantes'));
        $this->assertStringContainsString(app(GatewayCheckout::class)->latest($order)->expires_at->timezone('America/La_Paz')->format('H:i'),$page->getContent());
        $this->fixture('pending',$page);
        $gateway=app(GatewayCheckout::class)->latest($order);
        $gateway->update(['status'=>'EXPIRED','qr_image'=>null]);
        $this->fixture('expired',$this->get('/membresia/checkout?orden='.$order->reference)->assertSee('GENERAR NUEVO QR'));
        $this->post('/membresia/checkout/'.$order->id.'/pago',['action'=>'generate'])->assertRedirect();
        $this->post('/membresia/checkout/'.$order->id.'/pago',['action'=>'generate'])->assertRedirect();
        $this->assertDatabaseCount('membership_bank_payments',1);$this->assertDatabaseCount('gateway_payments',2);
        $gateway=app(GatewayCheckout::class)->latest($order);$gateway->update(['status'=>'failed','qr_image'=>null,'error_code'=>'unavailable']);
        $this->fixture('error',$this->get('/membresia/checkout?orden='.$order->reference)->assertSee('No pudimos generar tu QR. Reintenta.')->assertSee('REINTENTAR'));
        $gateway->update(['status'=>'PENDING','error_code'=>null]);
        $this->pay($order);
        $this->get('/membresia/checkout/'.$order->id.'/pago')->assertJsonPath('paid',true)->assertJsonPath('gateway.status','PAID');
        $this->fixture('paid',$this->get('/membresia/checkout?orden='.$order->reference)->assertSee('¡Bienvenido a JAKAWI PIONERO!')->assertSee('ELEGIR MI REGALO DIGITAL')->assertDontSee('<figure class="payment-qr">',false));
        config(['jakawi.membership.official_launch_date'=>'2027-01-31']);
        $this->assertSame('2028-04-30',$order->fresh()->membership->effectiveEndsAt()->timezone('America/La_Paz')->toDateString());
        $rights=app(PioneerOffer::class)->entitlement($order->fresh()->user);
        $this->assertSame($order->purchase_terms,json_decode($rights->terms,true));
        $this->flushSession();
        $this->post('/membresia/checkout',['offer'=>'standard','name'=>'Standard QA','email'=>'standard-visual@qa.invalid'])->assertRedirect();
        $standard=MembershipBankPayment::latest('id')->first();
        $this->fixture('standard',$this->get('/membresia/checkout?orden='.$standard->reference)->assertSee('12 meses de beneficios')->assertDontSee('15 MESES')->assertDontSee('Bs 49')->assertDontSee('30%')->assertDontSee('Hasta 50% Partners'));
    }
}
