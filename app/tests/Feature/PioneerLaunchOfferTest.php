<?php
namespace Tests\Feature;

use App\Jobs\{ProcessGatewayEvent, SendPurchaseAccess};
use App\Models\{AppSetting, DigitalAccessGrant, DigitalGift, DigitalProduct, GatewayPayment, Membership, MembershipBankPayment, Partner, User};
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
        $this->get('/membresia/checkout?oferta=pioneer')->assertOk()->assertSee('1 PRODUCTO DIGITAL GRATIS')->assertSee('30%')->assertSee('HASTA 50%');
        $response=$this->post('/membresia/checkout',['name'=>'Pionero QA','email'=>$email,'offer'=>'pioneer'])->assertSessionHasNoErrors();
        $order=MembershipBankPayment::latest('id')->firstOrFail();
        $response->assertRedirect('/membresia/checkout?orden='.$order->reference);
        return $order;
    }
    private function pay(MembershipBankPayment $order): void
    {
        $g=app(GatewayCheckout::class)->latest($order);
        $event=app(GatewayCheckout::class)->record(json_encode(['event'=>'payment.success','data'=>['paymentId'=>$g->payment_id,'orderId'=>$g->order_key,
            'amount'=>$g->amount,'currency'=>'BOB','paidAt'=>now()->toIso8601String(),'bankTransactionId'=>'TX-'.$g->id]]),'webhook',$g->payment_id);
        (new ProcessGatewayEvent($event->id))->handle();
        $this->assertSame('processed',$event->fresh()->status,$event->fresh()->error_code??'');
        (new ProcessGatewayEvent($event->id))->handle();
    }
    public function test_guest_payment_delivers_one_membership_gift_and_permanent_terms_without_login(): void
    {
        $order=$this->buy();$this->assertNull($order->user_id);$this->assertGuest();
        $this->get('/membresia/checkout?orden='.$order->reference)->assertOk()->assertSee('QR dinámico CobraFácil')->assertSee('PAGO ÚNICO ANTICIPADO');
        if ($path=getenv('PIONEER_QA_HTML')) file_put_contents($path,$this->get('/membresia/checkout?orden='.$order->reference)->getContent());
        $this->pay($order);$m=$order->fresh()->membership;
        $this->assertSame('pioneer',$m->type);$this->assertTrue($m->isActive());$this->assertNull($m->effectiveEndsAt());
        $this->assertSame(15,$order->purchase_terms['duration_months']);$this->assertDatabaseCount('pioneer_entitlements',1);$this->assertDatabaseCount('digital_gifts',1);$this->assertDatabaseCount('memberships',1);
        $this->assertSame(30,$order->purchase_terms['commercial']['direct_membership_percent']);$this->assertSame(50,$order->purchase_terms['commercial']['partner_max_percent']);
        $this->assertDatabaseCount('reward_transactions',0);$this->assertGuest();
        $standardUser=User::factory()->create();app(MembershipService::class)->activate($standardUser,null);
        $this->assertSame(0,DigitalGift::where('user_id',$standardUser->id)->count(), 'Pionero must not enable standard gifts globally');
        $this->get('/membresia/checkout?orden='.$order->reference)->assertSee('¡BIENVENIDO A JAKAWI PIONERO!')->assertSee('ELEGIR MI PRODUCTO DIGITAL');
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
}
