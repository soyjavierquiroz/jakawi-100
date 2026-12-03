<?php
namespace Tests\Feature;

use App\Jobs\{ProcessGatewayEvent, ValidateDigitalReceipt};
use App\Models\{AppSetting, DigitalAccessGrant, DigitalOrder, DigitalPayment, DigitalProduct, GatewayEvent, GatewayPayment, Membership, MembershipBankPayment, Partner, User};
use App\Payments\{CobraFacil, CobraFacilException};
use App\Services\{BankPaymentReference, DigitalCheckout, DigitalCollection, DigitalFiles, DigitalSaleAvailability, GatewayCheckout, MembershipBankCheckout};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{Cache, DB, Http, Notification, Queue, Storage};
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CobraFacilTest extends TestCase
{
    use RefreshDatabase;
    private User $buyer;
    private DigitalProduct $product;
    private array $states = [];
    private int $generationCode = 200;
    private int $cancellationCode = 200;
    private int $generations = 0;
    private bool $lost = false;
    private bool $malformedStatus = false;
    private string $expirationFormat = 'utc';
    private bool $invalidQr = false;
    private array $sent = [];
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a5S8AAAAASUVORK5CYII=';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush(); Notification::fake(); Queue::fake(); Storage::fake('digital-private');
        config(['jakawi.prelaunch_mode'=>false,'cobrafacil.enabled'=>true,'cobrafacil.api_key'=>'pk_QA_ONLY','cobrafacil.secret'=>'sk_QA_ONLY', 'cobrafacil.account'=>'123456789','cobrafacil.holder'=>'JAKAWI QA']);
        Cache::forever(app(CobraFacil::class)->verificationKey(),true);
        $this->buyer = User::factory()->create();
        $admin = User::factory()->create(['is_admin'=>true]);
        $pdf = app(DigitalFiles::class)->store(UploadedFile::fake()->createWithContent('qa.pdf',"%PDF-1.4\nQA ONLY\n%%EOF"),'products');
        $this->product = DigitalProduct::create(['partner_id'=>Partner::where('slug','jakawi-digital')->value('id'),'name'=>'QA PDF','slug'=>'gluteo-perfecto','status'=>'published','public_price'=>'49.90','member_price'=>'29.50','currency'=>'BOB','file_path'=>$pdf['path'],'file_sha256'=>$pdf['sha256']]);
        AppSetting::updateOrCreate(['key'=>DigitalCollection::KEY],['value'=>['enabled'=>true,'bank'=>'Banco Económico','account'=>'123456789','holder'=>'JAKAWI QA','currency'=>'BOB','version'=>'qa','account_key'=>app(CobraFacil::class)->collection()['account_key']]]);
        foreach (['public','member'] as $tier) app(\App\Services\DigitalProductQr::class)->save($this->product,$tier,UploadedFile::fake()->image($tier.'.png',$tier==='public'?10:12,10),true,$admin->id);
        app(DigitalSaleAvailability::class)->configure($this->product,true,true,$admin->id);
        Http::preventStrayRequests();
        Http::fake(['https://api.cobrafacil.click/api/v1/*'=>function ($request) {
            $this->sent[] = $request;
            if (str_ends_with($request->url(),'/generate-qr')) {
                $this->generations++;
                if ($this->lost) throw new \Illuminate\Http\Client\ConnectionException('QA lost response');
                if ($this->generationCode !== 200) return Http::response(['success'=>false,'secret'=>'NEVER SHOW'], $this->generationCode);
                $expires = now()->addMinutes(30);
                if ($this->expirationFormat !== 'utc') $expires = $expires->timezone('America/La_Paz');
                $rawExpires = $this->expirationFormat === 'bolivia_naive' ? $expires->format('Y-m-d H:i:s') : $expires->toIso8601String();
                return Http::response(['success'=>true,'data'=>['paymentId'=>'PAY_QA_'.$this->generations,'orderId'=>$request['orderId'],'amount'=>$request['amount'],'currency'=>'BOB','status'=>'PENDING','qrImageBase64'=>$this->invalidQr ? 'invalid' : self::PNG,'expiresAt'=>$rawExpires]]);
            }
            if (str_ends_with($request->url(),'/cancel')) return Http::response(['success'=>$this->cancellationCode === 200], $this->cancellationCode);
            if ($this->malformedStatus) return Http::response(['success'=>true,'data'=>'invalid']);
            preg_match('~/payments/([^/]+)/status$~',$request->url(),$m);
            $g=GatewayPayment::where('payment_id',$m[1])->firstOrFail();
            return Http::response(['success'=>true,'data'=>['paymentId'=>$g->payment_id,'orderId'=>$g->order_key,'amount'=>$g->amount,'currency'=>$g->currency,'status'=>$this->states[$g->payment_id] ?? 'PENDING','paidAt'=>now()->timezone('America/La_Paz')->format('Y-m-d H:i:s'),'bankTransactionId'=>'TX-'.$g->id]]);
        }]);
    }
    private function order(bool $member=false): DigitalOrder
    {
        if ($member) Membership::create(['user_id'=>$this->buyer->id,'status'=>'active','starts_at'=>now()->subDay(),'ends_at'=>now()->addDay(),'amount_paid'=>'100.00']);
        return app(DigitalCheckout::class)->start($this->buyer,$this->product);
    }
    private function generate(DigitalOrder|MembershipBankPayment $o): GatewayPayment { return app(GatewayCheckout::class)->generate($o); }

    public static function descriptionNames(): array
    {
        return [
            'first name and first surname' => ['Javier Quiroz Arce', 'JAVIER Q'],
            'accents and enye' => ['  Jávier   Ñúñez  🍑 ', 'JAVIER N'],
            'decomposed accents' => ["Ja\u{0301}vier Nu\u{0303}n\u{0303}ez", 'JAVIER N'],
            'one name' => ['María', 'MARIA'],
            'name separator' => ['Javier - Quiroz', 'JAVIER Q'],
            'apostrophe in surname' => ["Ana O’Connor", 'ANA O'],
            'no usable name' => ['🍑 76543210 guest@qa.invalid 12345678-abcd-1234-abcd-123456789abc', 'CLIENTE'],
        ];
    }

    #[DataProvider('descriptionNames')]
    public function test_digital_description_is_personal_ascii_and_keeps_the_full_technical_order(string $name, string $short): void
    {
        $this->buyer->update(['name'=>$name]);
        $this->product->update(['name'=>'Glúteos Perfectos 🍑™']);
        $o = $this->order();
        // The issued beneficiary/product snapshot wins over later profile/catalog edits.
        $this->buyer->update(['name'=>'Otra Persona']);
        $this->product->update(['name'=>'Otro producto']);
        $g = $this->generate($o);
        $r = $this->sent[0];
        $reference = 'JK-'.str_pad((string) $o->id, 6, '0', STR_PAD_LEFT);
        $this->assertSame('GLUTEOS PERFECTOS - '.$short.' - '.$reference, $r['description']);
        $this->assertSame('JK-D-'.$o->reference, $r['orderId']);
        $this->assertSame($r['orderId'], $g->order_key);
        $this->assertSame('PAY_QA_1', $g->payment_id);
        $this->assertSame($o->amount, $g->amount);
        $this->assertStringNotContainsString($o->reference, $r['description']);
        $this->assertStringNotContainsString($this->buyer->email, $r['description']);
        $this->assertSame('PENDING', $g->status);
    }

    public function test_guest_description_uses_the_entered_name_without_contact_details(): void
    {
        $o = app(DigitalCheckout::class)->start(null, $this->product,
            ['name'=>'María Peña 76543210 CI 1234567 guest@qa.invalid', 'email'=>'guest@qa.invalid'], hash('sha256', 'description-guest'));
        $this->generate($o);
        $this->assertSame('QA PDF - MARIA P - JK-'.str_pad((string) $o->id, 6, '0', STR_PAD_LEFT), $this->sent[0]['description']);
    }

    public function test_legacy_order_without_a_name_snapshot_uses_its_beneficiary(): void
    {
        $this->buyer->update(['name'=>'Javier Quiroz']);
        $o = $this->order();
        // Historical rows predate buyer_name; no production row is backfilled.
        DB::table('digital_orders')->where('id', $o->id)->update(['buyer_name'=>null]);
        $this->generate($o);
        $this->assertSame('QA PDF - JAVIER Q - JK-'.str_pad((string) $o->id, 6, '0', STR_PAD_LEFT), $this->sent[0]['description']);
    }

    public function test_description_is_bounded_at_word_boundaries_and_never_truncates_the_reference(): void
    {
        $this->buyer->update(['name'=>str_repeat('Á', 90).' Ñúñez']);
        $this->product->update(['name'=>'Glúteos Perfectos '.str_repeat('Entrenamiento en casa ', 8)]);
        $o = $this->order();
        $this->generate($o);
        $description = $this->sent[0]['description'];
        $this->assertLessThanOrEqual(80, strlen($description));
        $this->assertMatchesRegularExpression('/^[A-Z0-9 -]+$/D', $description);
        $this->assertStringStartsWith('GLUTEOS PERFECTOS ENTRENAMIENTO EN CASA - ', $description);
        $this->assertStringEndsWith(' N - JK-'.str_pad((string) $o->id, 6, '0', STR_PAD_LEFT), $description);
    }

    public function test_membership_description_has_its_own_short_reference_on_generation_and_regeneration(): void
    {
        $this->buyer->update(['name'=>'Jávier Quiroz']);
        $o = app(MembershipBankCheckout::class)->start($this->buyer);
        $before = $o->fresh()->getAttributes();
        $g = $this->generate($o);
        $this->travel(31)->minutes();
        $this->states[$g->payment_id] = 'EXPIRED';
        $this->clearRate();
        $next = $this->generate($o);
        $requests = array_values(array_filter($this->sent, fn ($r) => str_ends_with($r->url(), '/generate-qr')));
        foreach ($requests as $r) {
            $this->assertSame('MEMBRESIA JAKAWI - JAVIER Q - JKM-'.str_pad((string) $o->id, 6, '0', STR_PAD_LEFT), $r['description']);
            $this->assertSame('JK-M-'.$o->reference, $r['orderId']);
        }
        $this->assertCount(2, $requests);
        $this->assertNotSame($g->payment_id, $next->payment_id);
        $this->assertSame($g->order_key, $next->order_key);
        $this->assertSame($before, $o->fresh()->getAttributes());
    }

    public function test_already_issued_qr_is_reused_without_a_post_or_payment_changes(): void
    {
        $o = $this->order();
        // An attempt emitted before this description change has no local description field.
        $g = GatewayPayment::create(['digital_order_id'=>$o->id, 'order_key'=>'JK-D-'.$o->reference,
            'beneficiary_id'=>$o->user_id, 'amount'=>$o->amount, 'currency'=>'BOB',
            'collection'=>app(CobraFacil::class)->collection(), 'status'=>'PENDING', 'payment_id'=>'LEGACY_PAYMENT_ID',
            'qr_image'=>self::PNG, 'expires_at'=>now()->addMinutes(30)]);
        $before = $g->fresh()->getAttributes();
        $this->assertSame($g->id, $this->generate($o)->id);
        $this->assertSame($before, $g->fresh()->getAttributes());
        $this->assertCount(0, $this->sent);
        $this->assertDatabaseCount('gateway_payments', 1);
    }

    public function test_payment_confirmation_uses_technical_references_regardless_of_description(): void
    {
        $o = $this->order();
        $g = $this->generate($o);
        $description = $this->sent[0]['description'];
        $bad = $this->event($g, ['description'=>$description, 'orderId'=>'OTHER-TECHNICAL-ORDER']);
        $this->process($bad);
        $this->assertSame('review', $bad->fresh()->status);
        $this->assertSame('pending', $o->fresh()->status);
        $this->process($this->event($g, ['description'=>'TEXTO DISTINTO']));
        $this->assertSame('confirmed', $o->fresh()->status);
        $this->assertSame('TX-'.$g->id, DigitalPayment::sole()->bank_reference);
        $this->assertDatabaseCount('digital_access_grants', 1);
    }

    public function test_bolivia_offset_qr_survives_database_and_inertia_reload(): void
    {
        $this->assertBolivianQrSurvivesReload('bolivia_offset');
    }

    public function test_naive_bolivia_qr_survives_database_and_inertia_reload(): void
    {
        $this->assertBolivianQrSurvivesReload('bolivia_naive');
    }

    private function assertBolivianQrSurvivesReload(string $format): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-12-02 00:21:00', 'UTC'));
        $this->expirationFormat = $format;
        $this->actingAs($this->buyer)->post('/productos-digitales/'.$this->product->slug.'/comprar')->assertRedirect();
        $o = DigitalOrder::sole();
        $g = GatewayPayment::sole();
        $this->assertSame('PENDING', $g->status, (string) $g->error_code);
        $this->assertSame('2026-12-02T00:51:00+00:00', \Carbon\Carbon::parse(DB::table('gateway_payments')->value('expires_at'), 'UTC')->toIso8601String());
        $this->assertSame(self::PNG, $g->qr_image);
        $url = '/mi-jakawi/productos-digitales/pedidos/'.$o->reference;
        for ($reload = 0; $reload < 2; $reload++) {
            $this->get($url)->assertOk()->assertInertia(fn (\Inertia\Testing\AssertableInertia $page) => $page
                ->component('digital/order')->where('gateway.status', 'PENDING')
                ->where('gateway.qr', 'data:image/png;base64,'.self::PNG)
                ->where('gateway.expires_at', '2026-12-02T00:51:00+00:00')
                ->where('gateway.collection.bank', 'Banco Económico')->where('gateway.collection.holder', 'JAKAWI QA'));
        }
        $this->assertSame(1, $this->generations);
        $this->assertDatabaseCount('digital_orders', 1);
        $this->assertDatabaseCount('gateway_payments', 1);
    }

    public function test_invalid_qr_is_an_error_and_retains_the_identifier_without_another_charge(): void
    {
        $this->invalidQr = true;
        $o = $this->order();
        $g = $this->generate($o);
        $this->assertSame('uncertain', $g->status);
        $this->assertNotEmpty($g->payment_id);
        $view = app(GatewayCheckout::class)->view($o);
        $this->assertNull($view['qr']);
        $this->assertNotEmpty($view['error']);
        $this->assertSame($g->id, $this->generate($o)->id);
        $this->assertSame(1, $this->generations);
    }
    private function data(GatewayPayment $g, array $extra=[]): array
    {
        return ['paymentId'=>$g->payment_id,'orderId'=>$g->order_key,'amount'=>$g->amount,'currency'=>'BOB','paidAt'=>now()->timezone('America/La_Paz')->format('Y-m-d H:i:s'),'bankTransactionId'=>'TX-'.$g->id,'commissionCharged'=>'0.96','netAmountReceived'=>'48.94',...$extra];
    }
    private function event(GatewayPayment $g,array $extra=[]): GatewayEvent
    {
        return app(GatewayCheckout::class)->record(json_encode(['event'=>'payment.success','data'=>$this->data($g,$extra)]),'webhook',$g->payment_id);
    }
    private function process(GatewayEvent $e): void { (new ProcessGatewayEvent($e->id))->handle(); }
    private function clearRate(): void { foreach (['next','calls'] as $key) Cache::forget('cobrafacil:api:'.hash('sha256',config('cobrafacil.api_key')).':'.$key); }

    public function test_first_webhook_persists_and_dispatches_without_waiting_for_recovery(): void
    {
        $o = $this->order(); $g = $this->generate($o);
        $raw = json_encode(['event'=>'payment.success', 'data'=>$this->data($g)]);
        $this->call('POST', '/payments/cobrafacil/webhook', [], [], [], [
            'CONTENT_TYPE'=>'application/json', 'HTTP_X_GATEWAY_SIGNATURE'=>hash_hmac('sha256', $raw, 'sk_QA_ONLY'),
        ], $raw)->assertOk();
        $event = GatewayEvent::sole();
        $this->assertSame('pending', $event->status);
        Queue::assertPushedOn('membership-notifications', ProcessGatewayEvent::class, fn ($job) =>
            $job->eventId === $event->id && $job->connection === 'database');
        $this->process($event);
        $this->assertSame(\Carbon\Carbon::parse(json_decode($raw, true)['data']['paidAt'], 'America/La_Paz')->utc()->toIso8601String(), $g->fresh()->paid_at->toIso8601String());
        $this->assertSame('confirmed', $o->fresh()->status);
    }

    public function test_exact_signature_backend_member_price_and_single_use_idempotent_generation(): void
    {
        $o=$this->order(true); $g=$this->generate($o); $again=$this->generate($o);
        $this->assertSame($g->id,$again->id); $this->assertSame(1,$this->generations);$this->assertSame('29.50',$g->amount);
        $r=$this->sent[0];$this->assertSame(hash_hmac('sha256',$r->body().$r->header('X-Timestamp')[0],'sk_QA_ONLY'),$r->header('X-Signature')[0]);
        $this->assertSame(29.5,$r['amount']);$this->assertTrue($r['singleUse']);$this->assertFalse($r['modifyAmount']);$this->assertSame(30,$r['expirationMinutes']);
        $this->assertStringNotContainsString($this->buyer->email,$r->body());$this->assertStringNotContainsString(self::PNG,DB::table('gateway_payments')->value('qr_image'));
    }
    public function test_signed_webhook_is_durable_fast_and_activates_product_exactly_once_without_ai(): void
    {
        $o=$this->order();$g=$this->generate($o);$raw=json_encode(['event'=>'payment.success','data'=>$this->data($g)],JSON_PRETTY_PRINT);
        $server=['CONTENT_TYPE'=>'application/json','HTTP_X_GATEWAY_SIGNATURE'=>hash_hmac('sha256',$raw,'sk_QA_ONLY')];
        $this->call('POST','/payments/cobrafacil/webhook',[],[],[],$server,$raw)->assertOk();
        $this->assertSame('pending',$o->fresh()->status);$this->assertDatabaseCount('gateway_events',1);$e=GatewayEvent::sole();$this->process($e);$this->process($e);
        $this->assertSame('confirmed',$o->fresh()->status);$this->assertSame('ready',$o->fresh()->access->delivery_status);$this->assertSame($this->buyer->id,$o->fresh()->access->user_id);
        $this->assertDatabaseCount('digital_access_grants',1);$this->assertDatabaseCount('digital_payments',1);$p=DigitalPayment::sole();$this->assertNull($p->receipt_path);$this->assertNull($p->validation_status);Queue::assertNotPushed(ValidateDigitalReceipt::class);
        $this->assertSame('49.90',$p->received_amount);$this->assertSame('0.96',$g->fresh()->commission);
        $this->call('POST','/payments/cobrafacil/webhook',[],[],[],$server,$raw)->assertOk();$this->assertDatabaseCount('gateway_events',1);
    }
    public function test_invalid_webhook_signature_and_timestamp_construction_are_rejected(): void
    {
        $raw='{"event":"payment.success","data":{"paymentId":"unknown"}}';
        foreach (['',str_repeat('a',64),hash_hmac('sha256',$raw.time(),'sk_QA_ONLY')] as $signature) $this->call('POST','/payments/cobrafacil/webhook',[],[],[],['CONTENT_TYPE'=>'application/json','HTTP_X_GATEWAY_SIGNATURE'=>$signature],$raw)->assertUnauthorized();
        $this->assertDatabaseCount('gateway_events',0);
    }
    public function test_membership_paid_uses_snapshot_and_immediately_qualifies_for_member_price(): void
    {
        // The current annual offer lives in AppSetting; issued terms survive later edits.
        AppSetting::where('key', \App\Services\MembershipOffer::KEY)->update(['value'=>json_encode(['amount'=>'125.50'])]);
        $m=app(MembershipBankCheckout::class)->start($this->buyer);$g=$this->generate($m);
        AppSetting::where('key', \App\Services\MembershipOffer::KEY)->update(['value'=>json_encode(['amount'=>'130.00'])]);
        $e=$this->event($g);$this->process($e);$this->process($e);
        $m->refresh();$this->assertSame('approved',$m->status);$this->assertTrue($this->buyer->fresh()->hasActiveMembership());
        $this->assertSame('125.50',$m->amount);$this->assertSame('125.50',$g->fresh()->amount);
        $this->assertSame(12,$m->purchase_terms['duration_months']);
        $this->assertTrue($m->membership->starts_at->copy()->addMonthsNoOverflow(12)->equalTo($m->membership->ends_at));
        $this->assertDatabaseCount('memberships',1);
        $this->assertSame('29.50',$this->order()->amount);
    }
    public function test_lost_webhook_recovery_uses_signed_empty_body_get_and_same_processor(): void
    {
        $o=$this->order();$g=$this->generate($o);$this->states[$g->payment_id]='PAID';$this->clearRate();
        app(GatewayCheckout::class)->refresh($g,true);$this->assertDatabaseCount('gateway_events',1);$this->process(GatewayEvent::sole());$this->assertSame('confirmed',$o->fresh()->status);
        Queue::assertPushedOn('membership-notifications', ProcessGatewayEvent::class);
        $r=end($this->sent);$this->assertSame('',$r->body());$this->assertSame(hash_hmac('sha256',$r->header('X-Timestamp')[0],'sk_QA_ONLY'),$r->header('X-Signature')[0]);
    }
    public function test_expired_qr_is_checked_before_regeneration_for_same_order(): void
    {
        $o=$this->order();$g=$this->generate($o);$this->travel(31)->minutes();$this->states[$g->payment_id]='EXPIRED';$this->clearRate();$n=$this->generate($o);
        $this->assertNotSame($g->id,$n->id);$this->assertSame($g->order_key,$n->order_key);$this->assertSame('EXPIRED',$g->fresh()->status);$this->assertSame(2,$this->generations);
        $requests = array_values(array_filter($this->sent, fn ($r) => str_ends_with($r->url(), '/generate-qr')));
        $this->assertSame($requests[0]['description'], $requests[1]['description']);
        $this->assertStringEndsWith(' - JK-'.str_pad((string) $o->id, 6, '0', STR_PAD_LEFT), $requests[1]['description']);
    }
    public function test_elapsed_pending_qr_is_cancelled_before_generating_another_for_the_same_order(): void
    {
        $o=$this->order();$g=$this->generate($o);$this->travel(31)->minutes();$this->clearRate();
        $n=$this->generate($o);
        $this->assertNotSame($g->id,$n->id);
        $this->assertSame('CANCELLED',$g->fresh()->status);
        $this->assertNull($g->fresh()->qr_image);
        $this->assertSame($g->order_key,$n->order_key);
        $this->assertSame(2,$this->generations);
        $this->assertDatabaseCount('digital_orders',1);
        $this->assertStringEndsWith('/cancel',$this->sent[count($this->sent)-2]->url());
    }
    public function test_elapsed_pending_qr_cannot_be_replaced_without_confirmed_cancellation(): void
    {
        $o=$this->order();$g=$this->generate($o);$this->travel(31)->minutes();$this->clearRate();$this->cancellationCode=502;
        $n=$this->generate($o);
        $this->assertSame($g->id,$n->id);
        $this->assertSame('PENDING',$g->fresh()->status);
        $this->assertSame('http_502',$g->fresh()->error_code);
        $this->assertSame(1,$this->generations);
        $this->assertDatabaseCount('gateway_payments',1);
    }
    public function test_lost_generate_response_never_repeats_post_on_reload_or_double_click(): void
    {
        $this->lost=true;$o=$this->order();$g=$this->generate($o);$this->assertSame('uncertain',$g->status);$this->assertSame($g->id,$this->generate($o)->id);$this->assertSame(1,$this->generations);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);app(GatewayCheckout::class)->switch($o,'manual');
    }
    public function test_switch_to_manual_cancels_remote_qr_and_manual_receipts_remain_available(): void
    {
        $o=$this->order();$g=$this->generate($o);$this->clearRate();app(GatewayCheckout::class)->switch($o,'manual');$this->assertSame('CANCELLED',$g->fresh()->status);$this->assertSame('manual',$o->fresh()->payment_provider);
        $this->actingAs($this->buyer)->get('/mi-jakawi/productos-digitales/pedidos/'.$o->reference.'/qr')->assertOk();
        $this->actingAs($this->buyer)->post('/mi-jakawi/productos-digitales/pedidos/'.$o->reference.'/comprobante',['receipt'=>UploadedFile::fake()->image('receipt.png')])->assertRedirect()->assertSessionHasNoErrors();Queue::assertPushed(ValidateDigitalReceipt::class);
    }
    public function test_unconfirmed_provider_order_hides_manual_qr_and_does_not_trust_user_amount(): void
    {
        $o=$this->order();$this->generate($o);$base='/mi-jakawi/productos-digitales/pedidos/'.$o->reference;
        $this->actingAs($this->buyer)->get($base.'/qr')->assertUnprocessable();
        $this->actingAs(User::factory()->create())->get($base.'/pago')->assertNotFound();
        $this->assertDatabaseCount('digital_access_grants',0);
    }
    public function test_amount_currency_order_and_payment_mismatches_never_grant_access(): void
    {
        $o=$this->order();$g=$this->generate($o);
        foreach ([['amount'=>'48.94'],['currency'=>'USD'],['orderId'=>'OTHER'],['paidAt'=>'invalid-date']] as $bad) {$e=$this->event($g,$bad);$this->process($e);$this->assertSame('review',$e->fresh()->status);}
        $this->assertDatabaseCount('digital_access_grants',0);$this->assertSame('pending',$o->fresh()->status);
    }
    public function test_global_reference_cannot_pay_both_membership_and_digital(): void
    {
        $o=$this->order();$g=$this->generate($o);$this->process($this->event($g,['bankTransactionId'=>'GLOBAL-DUPLICATE']));
        $other=User::factory()->create();$m=app(MembershipBankCheckout::class)->start($other);$this->clearRate();$mg=$this->generate($m);$e=$this->event($mg,['bankTransactionId'=>'GLOBAL-DUPLICATE']);$this->process($e);
        $this->assertSame('review',$e->fresh()->status);$this->assertFalse($other->fresh()->hasActiveMembership());
        $this->expectException(\Illuminate\Validation\ValidationException::class);DB::transaction(fn()=>app(BankPaymentReference::class)->forDigital(app(CobraFacil::class)->collection(),'GLOBAL-DUPLICATE'));
    }
    public function test_pending_status_calls_are_moderated_across_reloads(): void
    {
        $o=$this->order();$g=$this->generate($o);$this->clearRate();$this->travel(21)->seconds();for($i=0;$i<20;$i++)app(GatewayCheckout::class)->refresh($g);$this->assertCount(2,$this->sent);
    }
    public function test_401_402_422_429_and_502_do_not_create_rights_or_expose_response(): void
    {
        foreach ([401,402,422,429,502] as $code) {
            $this->clearRate();$this->generationCode=$code;
            try {app(CobraFacil::class)->generate(['orderId'=>'QA','amount'=>1]);$this->fail();}
            catch(CobraFacilException $e){$this->assertSame('http_'.$code,$e->reason);$this->assertStringNotContainsString('NEVER SHOW',$e->getMessage());}
        }
        $this->assertDatabaseCount('digital_access_grants',0);$this->assertFalse(app(CobraFacil::class)->ready());
    }
    public function test_missing_or_unverified_credentials_cannot_enable_real_collections(): void
    {
        Cache::forget(app(CobraFacil::class)->verificationKey());$this->assertFalse(app(CobraFacil::class)->ready());config(['cobrafacil.secret'=>null]);$this->assertFalse(app(CobraFacil::class)->ready());
        $this->assertSame('manual',$this->order()->payment_provider);
    }
    public function test_guest_email_beneficiary_receives_grant_but_payer_cannot_open_it(): void
    {
        $this->buyer->update(['name'=>'Javier Quiroz']);
        Membership::create(['user_id'=>$this->buyer->id,'status'=>'active','starts_at'=>now()->subDay(),'ends_at'=>now()->addDay(),'amount_paid'=>'100.00']);
        $this->post('/productos-digitales/gluteo-perfecto/comprar',['email'=>$this->buyer->email])->assertRedirect()->assertSessionHasNoErrors();$o=DigitalOrder::sole();$g=GatewayPayment::sole();$this->process($this->event($g));
        $this->assertSame('QA PDF - JAVIER Q - JK-'.str_pad((string) $o->id, 6, '0', STR_PAD_LEFT), $this->sent[0]['description']);
        $base='/mi-jakawi/productos-digitales/pedidos/'.$o->reference;$this->get($base)->assertInertia(fn($page)=>$page->where('order.access',null)->where('beneficiary.payer',true));
        $this->get('/mi-jakawi/productos-digitales/accesos/'.$o->fresh()->access->id.'/pdf')->assertRedirect('/login');
    }
    public function test_explicit_renewal_extends_one_standard_membership_exactly_once(): void
    {
        $m=app(MembershipBankCheckout::class)->start($this->buyer);$g=$this->generate($m);$this->process($this->event($g));
        $before=$m->fresh()->membership->ends_at->copy();
        // Standard renewals open only in the final 30 days; early attempts create no order.
        try { app(MembershipBankCheckout::class)->start($this->buyer,true);$this->fail('Early renewal accepted'); }
        catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) { $this->assertSame(422,$e->getStatusCode()); }
        $this->assertDatabaseCount('membership_bank_payments',1);
        $this->travelTo($before->copy()->subDays(20));
        $renew=app(MembershipBankCheckout::class)->start($this->buyer,true);
        $this->clearRate();$g2=$this->generate($renew);$e=$this->event($g2);$this->process($e);$this->process($e);
        $this->assertSame('approved',$renew->fresh()->status);$this->assertSame($m->fresh()->membership_id,$renew->fresh()->membership_id);
        $this->assertTrue($before->copy()->addMonthsNoOverflow(12)->equalTo($renew->fresh()->membership->ends_at));$this->assertDatabaseCount('memberships',1);
    }
    public function test_optional_bank_reference_can_be_enriched_by_a_later_webhook(): void
    {
        $o=$this->order();$g=$this->generate($o);$this->process($this->event($g,['bankTransactionId'=>null]));
        $this->assertNull(DigitalPayment::sole()->bank_reference);$this->process($this->event($g,['bankTransactionId'=>'LATE-TX-123']));
        $this->assertSame('LATE-TX-123',DigitalPayment::sole()->bank_reference);$this->assertDatabaseCount('digital_access_grants',1);
    }
    public function test_late_payment_and_second_paid_attempt_never_grant_twice(): void
    {
        $o=$this->order();$g=$this->generate($o);$this->travel(31)->minutes();$this->states[$g->payment_id]='EXPIRED';$this->clearRate();$next=$this->generate($o);
        $this->process($this->event($g));$this->assertSame('confirmed',$o->fresh()->status);
        $e=$this->event($next);$this->process($e);$this->assertSame('order_already_paid',$e->fresh()->error_code);
        $this->assertDatabaseCount('digital_access_grants',1);$this->assertDatabaseCount('digital_payments',1);
    }
    public function test_public_guest_payment_waits_for_verified_account_and_never_assigns_another_account(): void
    {
        $this->post('/productos-digitales/gluteo-perfecto/comprar',['email'=>'guest@qa.invalid','name'=>'Invitado QA'])->assertRedirect()->assertSessionHasNoErrors();
        $o=DigitalOrder::sole();$this->assertNull($o->user_id);$this->process($this->event(GatewayPayment::sole()));
        // PaidAccount prepares the recipient, but the payer capability never authenticates it.
        $this->process($this->event(GatewayPayment::sole()));
        $o->refresh();$owner=$o->user;$grant=$o->access;
        $this->assertSame('confirmed',$o->status);$this->assertTrue($owner->purchase_access_pending);
        $this->assertNull($owner->email_verified_at);$this->assertGuest();
        $this->assertDatabaseCount('digital_access_grants',1);$this->assertSame($owner->id,$grant->user_id);
        $this->assertSame($owner->id,GatewayPayment::sole()->beneficiary_id);
        $base='/mi-jakawi/productos-digitales/pedidos/'.$o->reference;
        $this->get($base)->assertInertia(fn($p)=>$p->where('order.access',null)->where('beneficiary.payer',true));
        $this->post($base.'/cuenta',['password'=>'do-not-claim-123'])->assertForbidden();
        $this->get('/mi-jakawi/productos-digitales/accesos/'.$grant->id.'/pdf')->assertRedirect('/login');
        $other=User::factory()->create();
        $this->actingAs($other)->get($base.'/pago')->assertOk();
        $this->get('/mi-jakawi/productos-digitales/accesos/'.$grant->id.'/pdf')->assertForbidden();
        $this->assertSame($owner->id,$o->fresh()->user_id);
        $this->flushSession();$this->get($base)->assertNotFound();
    }
    public function test_invalid_credentials_revoke_primary_without_affecting_existing_paid_memberships(): void
    {
        $m=Membership::create(['user_id'=>$this->buyer->id,'status'=>'active','type'=>'pioneer','starts_at'=>now()->subDay(),'ends_at'=>now()->addDay(),'amount_paid'=>'100.00']);
        $before=$m->fresh()->toArray();Cache::forget(app(CobraFacil::class)->verificationKey());
        $this->assertFalse(app(CobraFacil::class)->ready());$this->assertSame($before,$m->fresh()->toArray());
    }

    public function test_signed_notification_recovers_identifier_after_lost_generation_response(): void
    {
        $this->lost=true;$o=$this->order();$g=$this->generate($o);$this->assertNull($g->payment_id);
        $e=app(GatewayCheckout::class)->record(json_encode(['event'=>'payment.success','data'=>$this->data($g,['paymentId'=>'PAY_LOST_QA','metadata'=>['attempt'=>$g->id]])]),'webhook','PAY_LOST_QA');
        $this->process($e);$this->assertSame('confirmed',$o->fresh()->status);$this->assertSame('PAY_LOST_QA',$g->fresh()->payment_id);
        $this->assertDatabaseCount('digital_access_grants',1);
    }

    public function test_membership_get_requires_confirmation_before_generating_and_hides_manual_qr(): void
    {
        // GET is read-only; the explicit standard form POST creates one exclusive QR.
        $this->actingAs($this->buyer)->get('/membresia/checkout?oferta=standard')->assertOk()->assertSee('GENERAR MI QR DE PAGO')->assertDontSee('type="file"',false);
        $this->assertDatabaseCount('gateway_payments',0);$this->assertDatabaseCount('membership_bank_payments',0);
        $this->post('/membresia/checkout',['offer'=>'standard'])->assertRedirect()->assertSessionHasNoErrors();
        $m=MembershipBankPayment::sole();$path='/membresia/checkout?orden='.$m->reference;
        $this->get($path)->assertOk()->assertSee('GUARDAR QR')->assertDontSee('type="file"',false);
        $this->get($path)->assertOk();$this->post('/membresia/checkout',['offer'=>'standard'])->assertRedirect($path);
        $this->assertDatabaseCount('membership_bank_payments',1);$this->assertDatabaseCount('gateway_payments',1);
        $this->assertSame(1,$this->generations);
        $this->get('/membresia/checkout/qr')->assertUnprocessable();
    }

    public function test_malformed_provider_status_keeps_order_pending_without_access(): void
    {
        $o=$this->order();$g=$this->generate($o);$this->clearRate();
        $this->malformedStatus=true;
        app(GatewayCheckout::class)->refresh($g,true);
        $this->assertSame('pending',$o->fresh()->status);$this->assertSame('invalid_response',$g->fresh()->error_code);$this->assertDatabaseCount('digital_access_grants',0);
    }


    public function test_status_endpoint_pending_keeps_the_same_qr_and_creates_no_rights(): void
    {
        $o = $this->order(); $g = $this->generate($o);
        $this->travel(21)->seconds(); $this->clearRate();
        $path = '/mi-jakawi/productos-digitales/pedidos/'.$o->reference.'/pago';
        $qr = app(GatewayCheckout::class)->view($o)['qr'];
        $this->actingAs($this->buyer)->getJson($path)->assertOk()->assertJsonPath('paid', false)
            ->assertJsonPath('gateway.status', 'PENDING')->assertJsonPath('gateway.qr', $qr)
            ->assertJsonPath('gateway.payment_id', $g->payment_id)->assertJsonPath('gateway.error', null);
        $this->assertSame('pending', $o->fresh()->status);
        $this->assertDatabaseCount('digital_payments', 0); $this->assertDatabaseCount('digital_access_grants', 0);
        // Reloading the actual checkout recovers the existing attempt, never a new QR.
        $this->get('/mi-jakawi/productos-digitales/pedidos/'.$o->reference)->assertOk()
            ->assertInertia(fn ($page) => $page->where('gateway.status', 'PENDING')->where('gateway.qr', $qr));
        $this->assertSame(1, $this->generations);
    }

    public function test_five_second_browser_reads_share_the_existing_remote_cadence(): void
    {
        $o = $this->order(); $g = $this->generate($o); $this->clearRate();
        $this->actingAs($this->buyer);
        for ($i = 0; $i < 12; $i++) {
            $this->travel(5)->seconds();
            $this->getJson('/mi-jakawi/productos-digitales/pedidos/'.$o->reference.'/pago')
                ->assertOk()->assertJsonPath('paid', false)->assertJsonPath('gateway.status', 'PENDING');
        }
        $this->assertSame(1, $g->fresh()->checks);
        $this->assertCount(2, $this->sent); // one generation, one remote status in a minute
        $this->assertDatabaseCount('digital_access_grants', 0);
    }

    public function test_status_endpoint_paid_uses_the_existing_processor_once(): void
    {
        $o = $this->order(); $g = $this->generate($o); $this->clearRate();
        $this->states[$g->payment_id] = 'PAID'; $this->travel(21)->seconds();
        $path = '/mi-jakawi/productos-digitales/pedidos/'.$o->reference.'/pago';
        $this->actingAs($this->buyer)->getJson($path)->assertOk()->assertJsonPath('paid', false);
        $event = GatewayEvent::sole(); $this->process($event); $this->process($event);
        $this->getJson($path)->assertOk()->assertJsonPath('paid', true)->assertJsonPath('gateway.status', 'PAID');
        $this->getJson($path)->assertOk()->assertJsonPath('paid', true);
        $this->assertDatabaseCount('digital_access_grants', 1); $this->assertDatabaseCount('digital_payments', 1);
    }

    public function test_status_endpoint_expired_and_cancelled_preserve_the_order_for_recovery(): void
    {
        foreach (['EXPIRED', 'CANCELLED'] as $state) {
            $this->buyer = User::factory()->create();
            $this->clearRate(); $o = $this->order(); $g = $this->generate($o);
            $this->states[$g->payment_id] = $state; $this->travel(21)->seconds(); $this->clearRate();
            $this->actingAs($this->buyer)->getJson('/mi-jakawi/productos-digitales/pedidos/'.$o->reference.'/pago')
                ->assertOk()->assertJsonPath('paid', false)->assertJsonPath('gateway.status', $state)->assertJsonPath('gateway.qr', null);
            $this->assertSame('pending', $o->fresh()->status);
            $this->clearRate(); $new = $this->generate($o);
            $this->assertNotSame($g->id, $new->id); $this->assertSame($g->order_key, $new->order_key);
            $this->assertSame($o->amount, $new->amount);
        }
        $this->assertDatabaseCount('digital_access_grants', 0);
    }

    public function test_status_api_budget_returns_recoverable_error_without_rejecting_payment(): void
    {
        $o = $this->order(); $g = $this->generate($o); $this->travel(21)->seconds();
        $key = 'cobrafacil:api:'.hash('sha256', config('cobrafacil.api_key'));
        Cache::put($key.':calls', array_fill(0, 48, microtime(true)), 120);
        Cache::forget($key.':next');
        $path = '/mi-jakawi/productos-digitales/pedidos/'.$o->reference.'/pago';
        $response = $this->actingAs($this->buyer)->getJson($path)->assertOk()->assertJsonPath('paid', false)
            ->assertJsonPath('gateway.status', 'PENDING');
        $this->assertNotNull($response->json('gateway.error'));
        $this->assertNotNull($response->json('gateway.qr'));
        $this->assertSame('rate_limited', $g->fresh()->error_code); $this->assertCount(1, $this->sent);
        $this->travel(3)->minutes(); $this->clearRate();
        $this->getJson($path)->assertOk()->assertJsonPath('gateway.error', null)->assertJsonPath('gateway.status', 'PENDING');
        $this->assertSame('pending', $o->fresh()->status); $this->assertDatabaseCount('digital_access_grants', 0);
    }

    public function test_status_membership_checkout_waits_automatically_and_applies_payment_once(): void
    {
        $m = app(MembershipBankCheckout::class)->start($this->buyer); $g = $this->generate($m);
        $this->actingAs($this->buyer)->get('/membresia/checkout?orden='.$m->reference)->assertOk()
            ->assertSee('Esperando tu pago')->assertSee('Al confirmarse, esta página se actualizará automáticamente.')
            ->assertSee('Verificar ahora')->assertDontSee('Ya pagué')->assertDontSee('<form id="payment-report"', false);
        $this->travel(21)->seconds(); $this->clearRate();
        $path = '/membresia/checkout/'.$m->id.'/pago';
        $this->getJson($path)->assertOk()->assertJsonPath('paid', false)->assertJsonPath('gateway.status', 'PENDING');
        $this->assertFalse($this->buyer->fresh()->hasActiveMembership());
        $this->states[$g->payment_id] = 'PAID'; $this->travel(46)->seconds(); $this->clearRate();
        $this->getJson($path)->assertOk(); $event = GatewayEvent::sole(); $this->process($event); $this->process($event);
        $this->getJson($path)->assertOk()->assertJsonPath('paid', true);
        $this->assertDatabaseCount('memberships', 1);
        $this->get('/membresia/checkout?orden='.$m->reference)->assertOk()->assertSee('¡Tu membresía está activa!')->assertDontSee('GUARDAR QR');
    }
}
