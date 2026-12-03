<?php
namespace Tests\Feature;

use App\Jobs\{ProcessGatewayEvent, SendPurchaseAccess};
use App\Models\{AppSetting, Benefit, DigitalOrder, DigitalProduct, GatewayEvent, GatewayPayment, Membership, MembershipBankPayment, Partner, User};
use App\Notifications\PurchaseAccessReady;
use App\Payments\CobraFacil;
use App\Services\{DigitalCheckout, DigitalCollection, DigitalFiles, DigitalGuestCheckout, DigitalSaleAvailability, GatewayCheckout, MembershipBankCheckout, MembershipGuestCheckout, MembershipOffer, PaidAccount};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{Cache, DB, Http, Notification, Queue, Storage};
use Tests\TestCase;

class UnifiedMembershipTest extends TestCase
{
    use RefreshDatabase;
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a5S8AAAAASUVORK5CYII=';

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake(); Queue::fake(); Storage::fake('digital-private'); Storage::fake('minio-media');
        config(['cobrafacil.enabled'=>true,'cobrafacil.api_key'=>'qa','cobrafacil.secret'=>'qa-only-secret','cobrafacil.account'=>'123','cobrafacil.holder'=>'QA']);
        Cache::forever(app(CobraFacil::class)->verificationKey(), true);
        Http::preventStrayRequests();
        Http::fake(['https://api.cobrafacil.click/api/v1/payments/generate-qr' => function ($r) {
            return Http::response(['success'=>true,'data'=>['paymentId'=>'PAY-'.GatewayPayment::max('id'),'orderId'=>$r['orderId'],
                'amount'=>$r['amount'],'currency'=>'BOB','status'=>'PENDING','qrImageBase64'=>self::PNG,'expiresAt'=>now()->addMinutes(30)->toIso8601String()]]);
        }]);
    }

    private function buy(string $email = 'new@qa.invalid'): MembershipBankPayment
    {
        $this->post('/membresia/checkout', ['name'=>'Comprador QA','email'=>$email])->assertRedirect();
        return MembershipBankPayment::latest('id')->firstOrFail();
    }

    private function pay(MembershipBankPayment|DigitalOrder $order, bool $repeat = false): void
    {
        $gateway = app(GatewayCheckout::class)->latest($order) ?? app(GatewayCheckout::class)->generate($order);
        $payload = ['event'=>'payment.success', 'data'=>['paymentId'=>$gateway->payment_id,'orderId'=>$gateway->order_key,
            'amount'=>$gateway->amount,'currency'=>'BOB','paidAt'=>now()->toIso8601String(),'bankTransactionId'=>'TX-'.$gateway->id]];
        $event = app(GatewayCheckout::class)->record(json_encode($payload), 'webhook', $gateway->payment_id);
        (new ProcessGatewayEvent($event->id))->handle();
        $this->assertSame('processed', $event->fresh()->status, $event->fresh()->error_code ?? '');
        if ($repeat) (new ProcessGatewayEvent($event->id))->handle();
    }

    public function test_guest_pays_without_account_then_gets_one_pending_owner_and_no_session(): void
    {
        $before = User::count();
        $this->get('/membresia/checkout?oferta=standard')->assertOk()->assertSee('GENERAR MI QR DE PAGO');
        $this->assertDatabaseCount('membership_bank_payments', 0);
        $payment = $this->buy();
        $this->assertSame($before, User::count());
        $this->assertNull($payment->user_id);
        $this->pay($payment, true);
        $owner = $payment->fresh()->user;
        $this->assertSame($before + 1, User::count());
        $this->assertTrue($owner->purchase_access_pending);
        $this->assertNull($owner->email_verified_at);
        $this->assertGuest();
        $this->assertTrue($owner->hasActiveMembership());
        $this->assertSame(12, $payment->purchase_terms['duration_months']);
        $this->assertDatabaseCount('memberships', 1);
        $this->get('/mi-jakawi')->assertRedirect('/login');
        (new SendPurchaseAccess('membership', $payment->id))->handle();
        (new SendPurchaseAccess('membership', $payment->id))->handle();
        Notification::assertSentToTimes($owner, PurchaseAccessReady::class, 1);
    }

    public function test_existing_email_reuses_owner_without_changing_password_or_granting_login(): void
    {
        $owner = User::factory()->create(['email'=>'existing@qa.invalid']);
        $password = $owner->password;
        $payment = $this->buy('EXISTING@qa.invalid');
        $this->pay($payment);
        $this->assertSame($owner->id, $payment->fresh()->user_id);
        $this->assertSame($password, $owner->fresh()->password);
        $this->assertFalse($owner->fresh()->purchase_access_pending);
        $this->assertGuest();
        $this->assertSame(1, User::whereRaw('lower(email) = ?', ['existing@qa.invalid'])->count());
        // A fresh browser has neither the purchase capability nor the account session.
        $this->flushSession();
        $this->get('/membresia/checkout?orden='.$payment->reference)->assertNotFound();
    }

    public function test_annual_calendar_snapshot_and_renewal_extend_one_membership_once(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2027-03-01 12:00:00', 'UTC'));
        $buyer = User::factory()->create();
        $this->actingAs($buyer);
        $payment = app(MembershipBankCheckout::class)->start($buyer);
        AppSetting::where('key', MembershipOffer::KEY)->update(['value'=>json_encode(['amount'=>'130.00'])]);
        $this->pay($payment);
        $membership = $payment->fresh()->membership;
        $this->assertSame('2028-03-01', $membership->ends_at->toDateString());
        $this->assertSame('100.00', $payment->fresh()->amount);
        $this->travelTo($membership->ends_at->copy()->subDays(20));
        $renewal = app(MembershipBankCheckout::class)->start($buyer, true);
        $this->assertSame('130.00', $renewal->amount);
        $this->pay($renewal, true);
        $this->assertSame($membership->id, $renewal->fresh()->membership_id);
        $this->assertSame('2029-03-01', $membership->fresh()->ends_at->toDateString());
        $this->assertSame('100.00', $membership->fresh()->amount_paid);
        $this->assertDatabaseCount('memberships', 1);
        $this->assertSame(2, DB::table('commercial_outbox')->where('event_id','like','%:activated')->count());
        $this->travelTo($membership->fresh()->ends_at->copy()->addDays(3));
        $expiredRenewal = app(MembershipBankCheckout::class)->start($buyer);
        $this->pay($expiredRenewal, true);
        $this->assertSame($membership->id, $expiredRenewal->fresh()->membership_id);
        $this->assertSame('2030-03-04', $membership->fresh()->ends_at->toDateString());
        $this->assertDatabaseCount('memberships', 1);
    }

    public function test_admin_offer_is_public_and_active_pioneer_is_unchanged(): void
    {
        $admin = User::factory()->create(['is_admin'=>true]);
        $this->actingAs($admin)->put('/admin/settings', ['show_demo_banner'=>false,'membership_amount'=>'125.50'])->assertRedirect();
        $this->get('/api/membresia/oferta')->assertOk()->assertJsonPath('amount','125.50')->assertJsonPath('duration_months',12);
        $pioneer = Membership::create(['user_id'=>$admin->id,'type'=>'pioneer','status'=>'active','starts_at'=>now()->subMonth(),'ends_at'=>now()->addMonth(),'amount_paid'=>'100.00']);
        $before = $pioneer->fresh()->getAttributes();
        $this->get('/membresia/checkout')->assertOk()->assertSee('condiciones de miembro pionero')->assertDontSee('RENOVAR POR');
        $this->assertSame($before, $pioneer->fresh()->getAttributes());
        $this->assertDatabaseCount('membership_bank_payments', 0);
    }

    public function test_referral_and_marketing_reach_order_activation_without_duplicate_facts(): void
    {
        $this->get('/membresia/checkout?club_ref=ABCDEFGHIJKL&utm_source=meta&utm_campaign=club-anual&source=club')->assertOk();
        $payment = $this->buy();
        $this->assertSame('club-anual', $payment->purchase_terms['marketing']['utm_campaign']);
        $this->pay($payment, true);
        $raw = DB::table('membership_acquisition_origins')->where('id',$payment->acquisition_origin_id)->value('attribution');
        $this->assertSame('ABCDEFGHIJKL', json_decode($raw,true)['club_referral_code']);
        $this->assertSame(1, DB::table('commercial_outbox')->where('event_id','com:membership:'.$payment->reference.':activated')->count());
        $this->assertSame(1, DB::table('commercial_outbox')->where('event_id','com:membership:'.$payment->reference.':attribution-identity-linked')->count());
        $this->assertDatabaseCount('reward_transactions', 0);
    }

    public function test_payment_returns_to_content_without_performing_a_redemption(): void
    {
        $partner = Partner::factory()->create(['status'=>'published']);
        $benefit = Benefit::factory()->create(['partner_id'=>$partner->id,'status'=>'published']);
        $this->get('/membresia/checkout?journey=BENEFIT&action=REDEEM&resource_id='.$benefit->id)->assertOk();
        $payment = $this->buy();
        $this->pay($payment);
        $this->actingAs($payment->fresh()->user)->get('/membresia/checkout?orden='.$payment->reference)->assertOk()
            ->assertSee('CONTINUAR DONDE ESTABA')->assertSee('/beneficios/'.$benefit->slug.'/canjear', false);
        $this->assertDatabaseCount('redemptions', 0);
        $this->assertDatabaseCount('experience_reservations', 0);
        $this->assertDatabaseCount('challenge_participations', 0);
    }

    public function test_emailed_access_uses_existing_fortify_and_returns_to_purchase(): void
    {
        $payment = $this->buy(); $this->pay($payment);
        (new SendPurchaseAccess('membership', $payment->id))->handle();
        $owner = $payment->fresh()->user;
        $notice = Notification::sent($owner, PurchaseAccessReady::class)->first();
        $this->get($notice->url)->assertRedirect();
        parse_str(parse_url($notice->url, PHP_URL_QUERY), $query);
        $this->post('/reset-password', ['token'=>$query['access'],'email'=>$owner->email,'password'=>'A-strong-purchase-42!','password_confirmation'=>'A-strong-purchase-42!'])->assertSessionHasNoErrors();
        $this->assertFalse($owner->fresh()->purchase_access_pending);
        $this->assertNotNull($owner->fresh()->email_verified_at);
        $this->post('/login', ['email'=>$owner->email,'password'=>'A-strong-purchase-42!'])->assertRedirect('/membresia/checkout?orden='.$payment->reference);
    }

    public static function digitalOwners(): array { return [[false], [true]]; }

    #[\PHPUnit\Framework\Attributes\DataProvider('digitalOwners')]
    public function test_paid_digital_guest_is_delivered_to_one_free_account_without_membership(bool $existing): void
    {
        if ($existing) $previousOwner = User::factory()->create(['email'=>'digital@qa.invalid']);
        $admin = User::factory()->create(['is_admin'=>true]);
        $pdf = app(DigitalFiles::class)->store(UploadedFile::fake()->createWithContent('qa.pdf', "%PDF-1.4\nQA\n%%EOF"), 'products');
        $product = DigitalProduct::create(['partner_id'=>Partner::where('slug','jakawi-digital')->value('id'),'name'=>'QA Digital','slug'=>'gluteo-perfecto','status'=>'published','public_price'=>'49.00','member_price'=>'29.00','currency'=>'BOB','file_path'=>$pdf['path'],'file_sha256'=>$pdf['sha256']]);
        AppSetting::updateOrCreate(['key'=>DigitalCollection::KEY],['value'=>['enabled'=>true,'bank'=>'Banco Económico','account'=>'123','holder'=>'QA','currency'=>'BOB','version'=>'qa','account_key'=>app(CobraFacil::class)->collection()['account_key']]]);
        foreach (['public','member'] as $tier) app(\App\Services\DigitalProductQr::class)->save($product,$tier,UploadedFile::fake()->image($tier.'.png',$tier==='public'?10:12,10),true,$admin->id);
        app(DigitalSaleAvailability::class)->configure($product,true,true,$admin->id);
        $order = app(DigitalCheckout::class)->start(null,$product,['name'=>'Digital QA','email'=>'digital@qa.invalid'],hash('sha256','guest-digital'));
        $this->pay($order, true);
        $order->refresh();
        $this->assertNotNull($order->user_id);
        $this->assertSame(!$existing, $order->user->purchase_access_pending);
        if ($existing) $this->assertSame($previousOwner->id, $order->user_id);
        $this->assertFalse($order->user->hasActiveMembership());
        $this->assertSame('ready', $order->access->delivery_status);
        $this->assertDatabaseCount('digital_access_grants', 1);
        $this->assertGuest();
        (new SendPurchaseAccess('digital', $order->id))->handle();
        $notice = Notification::sent($order->user, PurchaseAccessReady::class)->first();
        $this->get($notice->url)->assertRedirect();
    }
}
