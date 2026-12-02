<?php
namespace Tests\Feature;

use App\Jobs\{ProcessGatewayEvent, SendPurchaseAccess};
use App\Models\{AppSetting, GatewayEvent, GatewayPayment, Membership, MembershipBankPayment, User};
use App\Payments\CobraFacil;
use App\Services\{GatewayCheckout, MembershipBankQr, MembershipOffer};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{Cache, Http, Notification, Queue, Storage};
use Illuminate\Support\Str;
use Tests\TestCase;

class MembershipCheckoutPresentationTest extends TestCase
{
    use RefreshDatabase;
    private const PNG='iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a5S8AAAAASUVORK5CYII=';
    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake(); Queue::fake(); Storage::fake('minio-media');
        config(['cobrafacil.enabled'=>true,'cobrafacil.api_key'=>'qa','cobrafacil.secret'=>'qa-only-secret','cobrafacil.account'=>'123','cobrafacil.holder'=>'QA']);
        Cache::forever(app(CobraFacil::class)->verificationKey(),true);
        Http::preventStrayRequests();
        Http::fake(['https://api.cobrafacil.click/api/v1/payments/generate-qr'=>function($r){
            return Http::response(['success'=>true,'data'=>['paymentId'=>'PAY-'.GatewayPayment::max('id'),'orderId'=>$r['orderId'],
                'amount'=>$r['amount'],'currency'=>'BOB','status'=>'PENDING','qrImageBase64'=>getenv('MEMBERSHIP_QA_QR') ?: self::PNG,'expiresAt'=>now()->addMinutes(30)->toIso8601String()]]);
        }]);
    }
    private function cleanCheckout($response): void
    {
        $response->assertOk()->assertSee('MEMBRESÍA ANUAL JAKAWI CLUB')->assertSee('12 meses de beneficios')
            ->assertDontSee('Ya pagué')->assertDontSee('payment_confirmed')->assertDontSee('Banco Ganadero')->assertDontSee('PAGAR CON COBRAFÁCIL')->assertDontSee('/checkout/qr');
    }
    public function test_club_guest_gets_dynamic_qr_and_signed_paid_event_activates_membership(): void
    {
        AppSetting::where('key',MembershipOffer::KEY)->update(['value'=>json_encode(['amount'=>'125.50'])]);
        $this->cleanCheckout($this->get('/membresia/checkout?source=club&utm_campaign=annual'));
        $this->assertDatabaseCount('membership_bank_payments',0);
        $before=User::count();
        $this->post('/membresia/checkout',['name'=>'Cliente QA','email'=>'guest-presentation@qa.invalid'])->assertRedirect();
        $payment=MembershipBankPayment::latest('id')->firstOrFail();
        $page=$this->get('/membresia/checkout?orden='.$payment->reference);$this->cleanCheckout($page);
        if (getenv('MEMBERSHIP_PREVIEW_DIR')) file_put_contents(getenv('MEMBERSHIP_PREVIEW_DIR').'/pending.html', $page->getContent());
        $page->assertSee('data:image/png;base64,',false)->assertSee('QR dinámico CobraFácil')->assertSee('Esperando tu pago')->assertDontSee('GENERAR MI QR DE PAGO')->assertSee('GUARDAR QR')->assertSee('Válido hasta el')->assertSee('125,50')->assertSee('JKM-');
        $this->assertStringNotContainsString($payment->reference, strip_tags($page->getContent()));
        $this->assertSame('annual',$payment->purchase_terms['marketing']['utm_campaign']);
        $this->assertSame($before,User::count());
        $this->get('/membresia/checkout/'.$payment->id.'/pago')->assertOk()->assertJsonPath('paid',false)->assertJsonPath('gateway.status','PENDING');
        $gateway=app(GatewayCheckout::class)->latest($payment);
        $raw=json_encode(['event'=>'payment.success','data'=>['paymentId'=>$gateway->payment_id,'orderId'=>$gateway->order_key,'amount'=>$gateway->amount,'currency'=>'BOB','paidAt'=>now()->toIso8601String(),'bankTransactionId'=>'TX-TEST-'.$gateway->id]]);
        $this->call('POST','/payments/cobrafacil/webhook',[],[],[],['CONTENT_TYPE'=>'application/json','HTTP_X_GATEWAY_SIGNATURE'=>hash_hmac('sha256',$raw,'qa-only-secret')],$raw)->assertOk();
        $event=GatewayEvent::latest('id')->firstOrFail();(new ProcessGatewayEvent($event->id))->handle();
        $this->assertSame('processed',$event->fresh()->status);
        $this->get('/membresia/checkout?orden='.$payment->reference)->assertOk()->assertSee('¡Tu membresía está activa!')->assertDontSee('Ya pagué')->assertDontSee('data:image/png;base64,');
        $this->assertTrue($payment->fresh()->user->purchase_access_pending);$this->assertGuest();
        Queue::assertPushed(SendPurchaseAccess::class);
        $this->assertDatabaseCount('memberships',1);
    }
    public function test_free_account_uses_same_com_form_and_one_order_without_a_provider_switch(): void
    {
        $user=User::factory()->create();$this->actingAs($user);
        $page=$this->get('/membresia/checkout');$this->cleanCheckout($page);
        $page->assertSee($user->email)->assertSee('GENERAR MI QR DE PAGO')->assertDontSee('name="email"',false)->assertDontSee('name="name"',false);
        $this->assertDatabaseCount('membership_bank_payments',0);
        $this->post('/membresia/checkout')->assertRedirect();
        $payment=MembershipBankPayment::latest('id')->firstOrFail();
        $this->cleanCheckout($this->get('/membresia/checkout?orden='.$payment->reference));
        $this->post('/membresia/checkout')->assertRedirect();
        $this->assertDatabaseCount('membership_bank_payments',1);$this->assertDatabaseCount('gateway_payments',1);
        $this->post('/membresia/checkout/'.$payment->id.'/pago',['action'=>'manual'])->assertSessionHasErrors('action');
        $this->assertSame('cobrafacil',$payment->fresh()->payment_provider);
        Http::assertSentCount(1);
    }
    public function test_active_standard_and_pioneer_are_shown_before_stale_pending_orders(): void
    {
        foreach(['standard','pioneer'] as $type){
            $user=User::factory()->create();
            $membership=Membership::create(['user_id'=>$user->id,'type'=>$type,'status'=>'active','starts_at'=>now()->subMonth(),'ends_at'=>now()->addMonths(6),'amount_paid'=>'100.00']);
            $old=MembershipBankPayment::create(['user_id'=>$user->id,'origin'=>'COM','reference'=>(string)Str::uuid(),'checkout_event_id'=>(string)Str::uuid(),'checkout_at'=>now(),'amount'=>'100.00','status'=>'awaiting_payment']);
            $before=$membership->fresh()->getAttributes();
            $this->actingAs($user)->withSession(['membership.checkout_reference'=>$old->reference])->get('/membresia/checkout')->assertOk()->assertSee('Tu membresía está activa')->assertDontSee('GENERAR MI QR DE PAGO')->assertDontSee('RENOVAR POR')->assertDontSee('/checkout/qr');
            $this->assertSame($before,$membership->fresh()->getAttributes());
        }
        $this->assertDatabaseCount('membership_bank_payments',2);
    }
    public function test_historical_manual_order_has_separate_tracking_and_is_never_replaced(): void
    {
        $user=User::factory()->create(['is_admin'=>true]);
        app(MembershipBankQr::class)->save(UploadedFile::fake()->image('original.png',128,128),$user);
        $payment=MembershipBankPayment::create(['user_id'=>$user->id,'origin'=>'COM','reference'=>(string)Str::uuid(),'checkout_event_id'=>(string)Str::uuid(),'checkout_at'=>now(),'amount'=>'100.00','status'=>'awaiting_payment','purchase_terms'=>['duration_days'=>365,'currency'=>'BOB']]);
        $before=$payment->fresh()->getAttributes();
        $this->actingAs($user);
        $page=$this->get('/membresia/checkout');$this->cleanCheckout($page);
        $page->assertSee('CONSULTAR MI ORDEN ANTERIOR')->assertDontSee('GENERAR MI QR DE PAGO');
        $this->post('/membresia/checkout')->assertRedirect();
        $this->get('/membresia/checkout/historico/'.$payment->reference)->assertOk()->assertSee('Orden histórica')->assertSee('Ya pagué')->assertSee('/membresia/checkout/qr?orden=',false)->assertDontSee('PAGAR CON COBRAFÁCIL')->assertDontSee('QR dinámico CobraFácil');
        $this->get('/membresia/checkout/qr?orden='.$payment->reference)->assertOk()->assertHeader('Content-Type','image/png');
        $this->assertSame($before,$payment->fresh()->getAttributes());
        $this->assertDatabaseCount('membership_bank_payments',1);$this->assertDatabaseCount('gateway_payments',0);
    }
}
