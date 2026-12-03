<?php

namespace Tests\Feature;
use App\Models\AnalyticsEvent;
use App\Models\AppSetting;
use App\Models\DigitalOrder;
use App\Models\DigitalPayment;
use App\Models\DigitalProduct;
use App\Models\Membership;
use App\Models\Partner;
use App\Models\User;
use App\Services\DigitalCheckout;
use App\Services\DigitalCollection;
use App\Services\DigitalFiles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class DigitalCheckoutTest extends TestCase
{
    use RefreshDatabase;

    private User $buyer;

    private User $admin;

    private DigitalProduct $product;

    protected function setUp(): void
    {
        parent::setUp();
        config(['jakawi.prelaunch_mode' => false, 'jakawi.analytics.enabled' => true]);
        Storage::fake('digital-private');
        $this->buyer = User::factory()->create();
        $this->admin = User::factory()->create(['is_admin' => true]);
        $pdf = app(DigitalFiles::class)->store($this->pdf('product'), 'products');
        $this->product = DigitalProduct::create(['partner_id' => Partner::where('slug', 'jakawi-digital')->value('id'), 'name' => 'PDF QA', 'slug' => 'gluteo-perfecto', 'status' => 'published', 'public_price' => '20.00', 'member_price' => '12.50', 'currency' => 'BOB', 'file_path' => $pdf['path'], 'file_sha256' => $pdf['sha256']]);
        $this->collection();
        app(\App\Services\DigitalSaleAvailability::class)->configure($this->product,true,true,$this->admin->id);
    }

    private function pdf(string $text = 'statement'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($text.'.pdf', "%PDF-1.4\n1 0 obj <</Type /Catalog>> endobj\n% ".$text."\n%%EOF");
    }

    private function collection(): void
    {
        AppSetting::updateOrCreate(['key' => DigitalCollection::KEY], ['value' => ['enabled' => true, 'exclusive_account' => true, 'bank' => 'BANCO QA NO REAL', 'account' => 'QA-000', 'holder' => 'QA', 'currency' => 'BOB', 'version' => 'qa-v1', 'account_key' => hash('sha256', 'BANCO QA NO REAL|QA000')]]);
        foreach (['public','member'] as $tier) app(\App\Services\DigitalProductQr::class)->save($this->product, $tier, UploadedFile::fake()->image('QA-ONLY-'.$tier.'.png', $tier === 'public' ? 10 : 12, 10), true, $this->admin->id);
    }

    private function order(): DigitalOrder
    {
        return app(DigitalCheckout::class)->start($this->buyer, $this->product);
    }

    private function payment(?DigitalOrder $order = null, string $receipt = 'receipt'): DigitalPayment
    {
        return app(DigitalCheckout::class)->report($order ?? $this->order(), $this->buyer, $this->pdf($receipt));
    }

    private function evidence(string $ref = 'BANK-QA-1234'): array
    {
        return ['bank_reference' => $ref, 'bank_date' => now()->timezone('America/La_Paz')->toDateString(), 'received_amount' => '20.00', 'currency' => 'BOB', 'account_key' => hash('sha256', 'BANCO QA NO REAL|QA000'), 'bank_verified' => true, 'statement' => $this->pdf()];
    }

    public function test_order_uses_backend_price_snapshot_and_is_idempotent(): void
    {
        $order = $this->order();
        $this->assertSame('20.00', $order->amount);
        $this->assertFalse($order->member_at_purchase);
        $this->product->update(['public_price' => '30.00']);
        $this->assertSame($order->id, $this->order()->id);
        $this->assertSame('20.00', $order->fresh()->amount);
        $this->actingAs($this->buyer)->post('/productos-digitales/gluteo-perfecto/comprar', ['amount' => '0.01'])->assertSessionHasErrors('amount');
    }

    public function test_active_and_expired_membership_prices_use_real_policy(): void
    {
        $member = Membership::create(['user_id' => $this->buyer->id, 'status' => 'active', 'type' => 'standard', 'starts_at' => now()->subDay(), 'ends_at' => now()->addDay(), 'amount_paid' => '100.00']);
        $order = $this->order();
        $this->assertSame('12.50', $order->amount);
        $this->assertTrue($order->member_at_purchase);
        $order->update(['status' => 'expired']);
        $member->update(['ends_at' => now()->subHour()]);
        $order = $this->order();
        $this->assertSame('20.00', $order->amount);
        $this->assertFalse($order->member_at_purchase);
    }

    public function test_pioneer_membership_uses_effective_end_and_missing_member_price_blocks_new_sales(): void
    {
        config(['jakawi.membership.official_launch_date' => null]);
        Membership::create(['user_id' => $this->buyer->id, 'status' => 'active', 'type' => 'pioneer', 'starts_at' => now()->subDays(5), 'ends_at' => now()->subDay(), 'amount_paid' => '100.00']);
        $this->product->update(['member_price' => null]);
        try { $this->order(); $this->fail('Member price is required for fixed QR sales'); }
        catch (\Illuminate\Validation\ValidationException $e) { $this->assertArrayHasKey('product', $e->errors()); }
        $this->product->update(['member_price'=>'12.50']);
        $this->collection();
        $order = $this->order();
        $this->assertTrue($order->member_at_purchase);
        $this->assertSame('12.50', $order->amount);
        $this->assertSame('member', $order->collection_snapshot['qr_tier']);
    }

    public function test_premium_detail_preserves_both_fields_and_admin_preview_cannot_collect(): void
    {
        $this->product->update(['short_description'=>'Promesa breve', 'description'=>"Descripción completa.\n\nSegundo párrafo.", 'commercial_content'=>"Beneficios prácticos.\n\nInvitación comercial.", 'gallery_paths'=>[], 'cover_path'=>'digital-products/22/image/00000000-0000-4000-8000-000000000002.webp']);
        config(['media.imgproxy_url'=>'https://images.example.test', 'media.imgproxy_key'=>str_repeat('ab',32), 'media.imgproxy_salt'=>str_repeat('cd',32)]);
        $before = $this->product->fresh()->getAttributes();
        $this->get('/productos-digitales/gluteo-perfecto')->assertOk()->assertInertia(fn (\Inertia\Testing\AssertableInertia $page) => $page
            ->component('digital/show')->where('memberActive',false)->where('canCollect',true)
            ->where('pendingOrderPrice',null)->where('product.member_saving',['amount'=>'7.50','percent'=>38])->where('product.description',$this->product->description)
            ->where('product.commercial_content',$this->product->commercial_content)->has('product.gallery_urls',0)
            ->where('product.cover_url',fn ($url) => str_contains($url,'/rs:fit:1200:1500/'))
            ->has('product.cover_srcset',4));
        $this->actingAs($this->admin)->get('/admin/productos-digitales/gluteo-perfecto/preview')->assertOk()
            ->assertInertia(fn (\Inertia\Testing\AssertableInertia $page) => $page->component('digital/show')->where('preview',true)->where('canCollect',false)->where('product.member_saving',['amount'=>'7.50','percent'=>38]));
        $this->assertSame($before,$this->product->fresh()->getAttributes());
        $this->assertDatabaseCount('digital_orders',0);
    }

    public function test_member_saving_is_a_display_projection_without_catalog_writes(): void
    {
        $before = $this->product->fresh()->getAttributes();
        foreach ([
            ['49.00','29.00',['amount'=>'20.00','percent'=>41]],
            ['59.90','39.50',['amount'=>'20.40','percent'=>34]],
            ['49.00','49.00',null],
            ['49.00',null,null],
            ['49.00','59.00',null],
        ] as [$public,$member,$expected]) {
            $this->product->forceFill(['public_price'=>$public,'member_price'=>$member]);
            $this->assertSame($expected,app(\App\Services\DigitalCatalog::class)->present($this->product)['member_saving']);
        }
        $this->assertSame($before,$this->product->fresh()->getAttributes());
        $this->assertDatabaseCount('digital_orders',0);
    }

    public function test_premium_purchase_rechecks_membership_after_view_and_continues_pending_amount(): void
    {
        $this->actingAs($this->buyer)->get('/productos-digitales/gluteo-perfecto')->assertOk()
            ->assertInertia(fn (\Inertia\Testing\AssertableInertia $page) => $page->where('memberActive',false)->where('pendingOrderPrice',null));
        Membership::create(['user_id'=>$this->buyer->id,'status'=>'active','type'=>'standard','starts_at'=>now()->subDay(),'ends_at'=>now()->addDay(),'amount_paid'=>'100.00']);
        $this->post('/productos-digitales/gluteo-perfecto/comprar')->assertRedirect();
        $order = DigitalOrder::sole();
        $this->assertSame('12.50',$order->amount);
        $this->assertTrue($order->member_at_purchase);
        $this->get('/productos-digitales/gluteo-perfecto')->assertOk()
            ->assertInertia(fn (\Inertia\Testing\AssertableInertia $page) => $page->where('memberActive',true)->where('pendingOrderPrice','12.50'));
        $this->post('/productos-digitales/gluteo-perfecto/comprar')->assertRedirect();
        $this->assertDatabaseCount('digital_orders',1);
    }

    public function test_unconfigured_qr_prevents_order_without_writes(): void
    {
        AppSetting::where('key', DigitalCollection::KEY)->delete();
        $this->actingAs($this->buyer)->post('/productos-digitales/gluteo-perfecto/comprar')->assertSessionHasErrors('product');
        $this->assertDatabaseCount('digital_orders', 0);
        $this->actingAs($this->admin)->get('/admin/digital/cobro')->assertOk();
    }

    public function test_account_and_currency_must_match(): void
    {
        $this->product->update(['currency' => 'USD']);
        $this->actingAs($this->buyer)->post('/productos-digitales/gluteo-perfecto/comprar')->assertSessionHasErrors('product');
    }

    public function test_pending_has_no_access_then_confirm_creates_one_grant_and_download_survives_expiry(): void
    {
        $order = $this->order();
        $payment = $this->payment($order);
        $this->assertDatabaseCount('digital_access_grants', 0);
        app(DigitalCheckout::class)->confirm($payment, $this->admin, $this->evidence());
        app(DigitalCheckout::class)->confirm($payment, $this->admin, $this->evidence());
        $this->assertDatabaseCount('digital_access_grants', 1);
        $grant = $order->access()->first();
        $this->assertSame('ready', $grant->delivery_status);
        $this->actingAs($this->buyer)->get('/mi-jakawi/productos-digitales/accesos/'.$grant->id.'/pdf')->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertHeader('Cache-Control', 'no-store, private');
        $this->assertDatabaseCount('memberships', 0);
        $this->assertDatabaseCount('membership_bank_payments', 0);
        $this->assertDatabaseCount('commercial_outbox', 0);
        $this->assertDatabaseCount('conversions', 0);
        $this->assertSame(1, AnalyticsEvent::where('event_name', 'digital_purchase_confirmed')->count());
        $this->actingAs(User::factory()->create())->get('/mi-jakawi/productos-digitales/accesos/'.$grant->id.'/pdf')->assertForbidden();
        $this->get('/mi-jakawi/productos-digitales/pedidos/'.$order->reference)->assertNotFound();
    }

    public function test_receipt_does_not_confirm_payment_and_mismatched_bank_evidence_is_rejected(): void
    {
        $p = $this->payment();
        $this->assertSame('under_review', $p->status);
        $bad = $this->evidence();
        $bad['received_amount'] = '19.99';
        try {
            app(DigitalCheckout::class)->confirm($p, $this->admin, $bad);
            $this->fail();
        } catch (HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
        }
        $this->assertDatabaseCount('digital_access_grants', 0);
        $this->assertSame('pending', $p->order->status);
        $bad = $this->evidence();
        unset($bad['statement']);
        try {
            app(DigitalCheckout::class)->confirm($p, $this->admin, $bad);
            $this->fail();
        } catch (HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
        }
    }

    public function test_reject_retry_and_receipt_duplicate_do_not_create_duplicate_payment(): void
    {
        $order = $this->order();
        $p = $this->payment($order);
        $this->assertSame($p->id, $this->payment($order)->id);
        app(DigitalCheckout::class)->reject($p, $this->admin, 'No consta el abono');
        $p2 = $this->payment($order, 'receipt-corrected');
        $this->assertNotSame($p->id, $p2->id);
        $order->update(['status' => 'expired']);
        $other = $this->order();
        try {
            $this->payment($other, 'receipt-corrected');
            $this->fail();
        } catch (HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
        }
    }

    public function test_bank_credit_cannot_pay_two_orders_even_after_refund(): void
    {
        $first = $this->order();
        $p = $this->payment($first);
        app(DigitalCheckout::class)->confirm($p, $this->admin, $this->evidence());
        app(DigitalCheckout::class)->refund($first, $this->admin, 'REFUND-QA', 'QA only');
        $second = $this->order();
        $p2 = $this->payment($second, 'new-receipt');
        try {
            app(DigitalCheckout::class)->confirm($p2, $this->admin, $this->evidence());
            $this->fail();
        } catch (HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
        }
        $this->assertDatabaseCount('digital_access_grants', 1);
    }

    public function test_refund_revokes_download_preserves_history_and_allows_later_purchase(): void
    {
        $order = $this->order();
        $p = $this->payment($order);
        app(DigitalCheckout::class)->confirm($p, $this->admin, $this->evidence());
        $id = $order->access()->value('id');
        app(DigitalCheckout::class)->refund($order, $this->admin, 'REFUND-QA', 'Devolución QA');
        app(DigitalCheckout::class)->refund($order, $this->admin, 'REFUND-QA', 'Devolución QA');
        $this->actingAs($this->buyer)->get('/mi-jakawi/productos-digitales/accesos/'.$id.'/pdf')->assertForbidden();
        $this->assertSame('refunded', $order->fresh()->status);
        $this->assertSame('20.00', $p->fresh()->refund_amount);
    }

    public function test_failed_delivery_does_not_undo_payment_and_retry_is_unique(): void
    {
        $order = $this->order();
        $p = $this->payment($order);
        $bytes = Storage::disk('digital-private')->get($order->file_path);
        Storage::disk('digital-private')->delete($order->file_path);
        app(DigitalCheckout::class)->confirm($p, $this->admin, $this->evidence());
        $grant = $order->access()->first();
        $this->assertSame('confirmed', $order->fresh()->status);
        $this->assertSame('failed', $grant->delivery_status);
        Storage::disk('digital-private')->put($order->file_path, $bytes);
        app(DigitalCheckout::class)->deliver($grant, $this->admin);
        app(DigitalCheckout::class)->deliver($grant, $this->admin);
        $this->assertSame('ready', $grant->fresh()->delivery_status);
        $this->assertDatabaseCount('digital_access_grants', 1);
    }

    public function test_product_file_changes_do_not_replace_purchased_pdf(): void
    {
        $order = $this->order();
        $p = $this->payment($order);
        $old = $order->file_path;
        $new = app(DigitalFiles::class)->store($this->pdf('new-version'), 'products');
        $this->product->update(['file_path' => $new['path'], 'file_sha256' => $new['sha256']]);
        app(DigitalCheckout::class)->confirm($p, $this->admin, $this->evidence());
        $this->assertSame($old, $order->fresh()->file_path);
    }

    public function test_admin_staff_permissions_and_unauthenticated_buy(): void
    {
        $this->post('/productos-digitales/gluteo-perfecto/comprar')->assertSessionHasErrors('email');
        $staff = User::factory()->create();
        $staff->partners()->attach($this->product->partner_id,['role' => 'staff']);
        foreach (['/admin/digital/cobro', '/admin/digital/pedidos', '/admin/productos-digitales'] as $url) {
            $this->actingAs($staff)->get($url)->assertForbidden();
        }
        $this->post('/admin/digital/cobro')->assertForbidden();
    }

    public function test_admin_product_publication_and_private_pdf_upload(): void
    {
        $this->actingAs($this->admin)->post('/admin/productos-digitales', [
            'name'=>'Nuevo PDF QA','slug'=>'nuevo-gluteo-perfecto','status'=>'published','currency'=>'BOB','delivery_type'=>'pdf',
            'public_price'=>'15.00','member_price'=>'10.00','description'=>'Solo QA',
            'support_information'=>'QA','access_terms'=>'Solo pruebas','pdf'=>$this->pdf('new-product'),'cover'=>UploadedFile::fake()->image('cover.jpg'),
        ])->assertRedirect('/admin/productos-digitales');
        $p=DigitalProduct::where('slug','nuevo-gluteo-perfecto')->firstOrFail();
        Storage::disk('digital-private')->assertExists($p->file_path);
        $this->get('/admin/productos-digitales/nuevo-gluteo-perfecto/pdf')->assertOk();
    }
    public function test_admin_qr_configuration_accepts_shared_account_and_preserves_membership_settings(): void
    {
        $before=DB::table('app_settings')->where('key','!=',DigitalCollection::KEY)->get()->toJson();
        $this->actingAs($this->admin)->post('/admin/digital/cobro',[
            'bank'=>'Banco QA','account'=>'QA-ONLY','holder'=>'QA','currency'=>'BOB','enabled'=>true,
            'exclusive_account'=>false,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->post('/admin/digital/cobro',[
            'bank'=>'Banco QA','account'=>'QA-ONLY','holder'=>'QA','currency'=>'BOB','enabled'=>true,
            'exclusive_account'=>true,
        ])->assertRedirect();
        $this->assertTrue(app(DigitalCollection::class)->readyFor('BOB'));
        $this->assertSame($before,DB::table('app_settings')->where('key','!=',DigitalCollection::KEY)->get()->toJson());
    }
    public function test_order_price_is_immutable_and_access_does_not_depend_on_membership_renewal(): void
    {
        $m=Membership::create(['user_id'=>$this->buyer->id,'status'=>'active','type'=>'standard','starts_at'=>now()->subDay(),'ends_at'=>now()->addDay(),'amount_paid'=>'100.00']);
        $order=$this->order();$p=$this->payment($order);$e=$this->evidence();$e['received_amount']='12.50';
        app(DigitalCheckout::class)->confirm($p,$this->admin,$e);
        $m->update(['status'=>'cancelled']);$this->assertFalse($this->buyer->hasActiveMembership());
        $this->actingAs($this->buyer)->get('/mi-jakawi/productos-digitales/accesos/'.$order->access()->value('id').'/pdf')->assertOk();
        try{$order->update(['amount'=>'1.00']);$this->fail('Order price changed');}catch(\DomainException){$this->assertSame('12.50',$order->fresh()->amount);}
    }
    public function test_fixed_qr_selection_reuses_membership_policy_and_preserves_valid_order_after_expiry(): void
    {
        $qrs=app(\App\Services\DigitalProductQr::class);
        foreach (['free','standard','expired','pioneer','pioneer_expired'] as $kind) {
            config(['jakawi.membership.official_launch_date'=>$kind==='pioneer_expired' ? now()->subMonths(16)->toDateString() : now()->subMonth()->toDateString()]);
            $buyer=User::factory()->create();
            if ($kind!=='free') Membership::create(['user_id'=>$buyer->id,'status'=>'active','type'=>str_starts_with($kind,'pioneer')?'pioneer':'standard','starts_at'=>now()->subDays(10),'ends_at'=>$kind==='standard'?now()->addMinute():now()->subDay(),'amount_paid'=>'100.00']);
            $active=in_array($kind,['standard','pioneer'],true);
            $this->assertSame($active,$buyer->hasActiveMembership(),$kind);
            $this->assertSame($active,app(\App\Services\MembershipStatus::class)->for($buyer)['is_active']);
            $order=app(DigitalCheckout::class)->start($buyer,$this->product);
            $this->assertSame($active?'12.50':'20.00',$order->amount);
            $this->assertSame($active?'member':'public',$order->collection_snapshot['qr_tier']);
            $this->assertSame($qrs->settings($this->product)[$active?'member':'public']['qr_path'],$order->collection_snapshot['qr_path']);
            $this->assertArrayNotHasKey($active?'public':'member',$order->collection_snapshot);
            $this->actingAs($buyer)->get('/mi-jakawi/productos-digitales/pedidos/'.$order->reference.'/qr')->assertOk()->assertStreamedContent(Storage::disk('digital-private')->get($order->collection_snapshot['qr_path']));
            $this->post('/productos-digitales/gluteo-perfecto/comprar',['qr_tier'=>'member','member_at_purchase'=>true,'amount'=>'0.01'])->assertSessionHasErrors(['qr_tier','member_at_purchase','amount']);
            if ($kind==='standard') {
                $this->travel(2)->minutes();
                $this->assertFalse($buyer->hasActiveMembership());
                $same=app(DigitalCheckout::class)->start($buyer,$this->product);
                $this->assertSame($order->id,$same->id);
                $this->assertSame('12.50',$same->amount);
                $this->assertTrue($qrs->orderReady($same));
                $this->post('/mi-jakawi/productos-digitales/pedidos/'.$order->reference.'/comprobante',['receipt'=>$this->pdf('expired-after-valid-order')])->assertRedirect();
                $this->travelBack();
            }
        }
    }

    public function test_fixed_qr_price_currency_or_account_changes_require_reconfirmation(): void
    {
        $qrs=app(\App\Services\DigitalProductQr::class);
        $this->assertTrue($qrs->verified($this->product,'public'));
        $this->product->update(['public_price'=>'30.00']);
        $this->assertFalse($qrs->verified($this->product,'public'));
        $this->assertTrue($qrs->verified($this->product,'member'));
        $this->product->update(['public_price'=>'20.00']);
        $this->assertFalse($qrs->verified($this->product,'public'),'Reverting price must not silently reverify');
        $qrs->save($this->product,'public',null,true,$this->admin->id);
        $old=app(DigitalCollection::class)->current();
        $data=array_intersect_key($old,array_flip(['bank','account','holder','currency','enabled','exclusive_account']));
        $this->actingAs($this->admin)->post('/admin/digital/cobro',$data)->assertRedirect();
        $this->assertSame($old['version'],app(DigitalCollection::class)->current()['version']);
        $this->assertTrue($qrs->verified($this->product,'public'));
        $data['account']='NEW-QA-ONLY';
        $this->post('/admin/digital/cobro',$data)->assertRedirect();
        foreach(['public','member'] as $tier) $this->assertFalse($qrs->verified($this->product,$tier));
        foreach(['public','member'] as $tier) $qrs->save($this->product,$tier,null,true,$this->admin->id);
        $this->product->update(['currency'=>'USD']);$this->product->update(['currency'=>'BOB']);
        foreach(['public','member'] as $tier) $this->assertFalse($qrs->verified($this->product,$tier));
        $this->actingAs($this->buyer)->post('/productos-digitales/gluteo-perfecto/comprar')->assertSessionHasErrors('product');
        $this->assertDatabaseCount('digital_orders',0);
        $this->actingAs($this->admin)->post('/admin/digital/cobro',$data+['qr'=>UploadedFile::fake()->image('LEGACY-NOT-ALLOWED.png')])->assertSessionHasErrors('qr');
    }

    public function test_checkout_ux_summary_receipt_approval_and_pending_gift_are_preserved(): void
    {
        config(['digital_gifts.enabled' => true]);
        $this->product->update(['public_price'=>'49.00','member_price'=>'29.00','welcome_gift_enabled'=>true,'gift_pdf_sha256'=>$this->product->file_sha256]);
        $this->collection();
        $free = $this->order();
        $this->assertSame('49.00', $free->amount);
        $this->assertSame('public', $free->collection_snapshot['qr_tier']);
        $free->update(['status'=>'expired']);
        Membership::create(['user_id'=>$this->buyer->id,'status'=>'active','type'=>'pioneer','starts_at'=>now()->subDay(),'ends_at'=>now()->subHour(),'amount_paid'=>'100.00']);
        config(['jakawi.membership.official_launch_date'=>null]);
        $gift = app(\App\Services\DigitalGifts::class)->backfillWelcome($this->buyer);
        $this->actingAs($this->buyer)->get('/productos-digitales/gluteo-perfecto')->assertInertia(fn ($p) => $p->where('giftAction.kind','welcome')->where('canCollect',true)->etc());
        $order = $this->order();
        $this->assertSame('29.00',$order->amount);
        $this->assertSame('member',$order->collection_snapshot['qr_tier']);
        $this->assertSame('pending',$gift->fresh()->status);
        $this->get('/mi-jakawi/productos-digitales/pedidos/'.$order->reference)->assertInertia(fn ($p) => $p->where('order.public_price','49.00')->where('order.amount','29.00')->has('order.cover_url')->etc());
        $payment = $this->payment($order);
        $this->get('/mi-jakawi/productos-digitales/pedidos/'.$order->reference)->assertInertia(fn ($p) => $p->where('order.status','pending')->where('order.payments.0.status','under_review')->where('order.access',null)->etc());
        $evidence = $this->evidence(); $evidence['received_amount']='29.00';
        app(DigitalCheckout::class)->confirm($payment,$this->admin,$evidence);
        $this->get('/mi-jakawi/productos-digitales/pedidos/'.$order->reference)->assertInertia(fn ($p) => $p->where('order.status','confirmed')->where('order.access.delivery_status','ready')->etc());
        $this->get('/mi-jakawi/productos-digitales')->assertInertia(fn ($p) => $p->where('orders.data.0.status','confirmed')->etc());
        $this->get('/mi-jakawi/productos-digitales/accesos/'.$order->access()->value('id').'/pdf')->assertOk();
        $this->assertSame('pending',$gift->fresh()->status);
    }

    public function test_guest_login_and_registration_return_to_any_product_purchase(): void
    {
        $this->product->update(['slug'=>'otra-app-qa']);
        $url='/productos-digitales/otra-app-qa/comprar';
        $this->get($url)->assertOk()->assertSessionHas('url.intended', url($url))
            ->assertInertia(fn ($page) => $page->component('digital/purchase')->where('authenticated', false));
        $this->post('/login',['email'=>$this->buyer->email,'password'=>'password'])->assertRedirect(url($url));
        $this->get($url)->assertOk()->assertInertia(fn ($page) => $page->component('digital/purchase')->where('authenticated', true));
        $this->post('/logout');
        $this->get($url)->assertOk()->assertSessionHas('url.intended', url($url))
            ->assertInertia(fn ($page) => $page->component('digital/purchase')->where('authenticated', false));
        $this->post('/register',['name'=>'Compra QA','email'=>'checkout-register@qa.invalid','whatsapp'=>'71234567'])->assertRedirect(url($url));
        $this->get($url)->assertOk()->assertInertia(fn ($page) => $page->component('digital/purchase')->where('authenticated', true));
        $this->assertDatabaseCount('digital_orders',0);
    }

    public function test_purchase_screen_never_creates_orders_and_keeps_write_routes_protected(): void
    {
        $before = $this->product->fresh()->getAttributes();
        $url = '/productos-digitales/gluteo-perfecto/comprar';
        $this->get($url)->assertOk()->assertInertia(fn ($page) => $page->component('digital/purchase')->where('canCollect', true));
        $this->post($url)->assertSessionHasErrors('email');
        $this->actingAs($this->buyer)->get($url)->assertOk();
        $this->assertDatabaseCount('digital_orders', 0);
        $this->assertSame($before, $this->product->fresh()->getAttributes());
        $this->product->update(['status' => 'draft']);
        $this->get($url)->assertNotFound();
    }

    public function test_purchase_return_rejects_external_destinations(): void
    {
        $this->withSession(['url.intended' => 'https://other.example/productos-digitales/otra-app/comprar'])
            ->post('/login', ['email' => $this->buyer->email, 'password' => 'password'])
            ->assertRedirect('/mi-jakawi');
        $this->post('/logout');
        $this->withSession(['url.intended' => 'https://other.example/productos-digitales/otra-app/comprar'])
            ->post('/register', ['name' => 'Compra QA', 'email' => 'external-return@qa.invalid', 'whatsapp' => '71234567'])
            ->assertRedirect(config('fortify.home'));
    }


    private function guestPurchase(string $email = 'guest@qa.invalid'): DigitalOrder
    {
        \Illuminate\Support\Facades\Notification::fake();
        $this->product->update(['public_price'=>'49.00', 'member_price'=>'29.00']);
        $this->collection();
        $this->post('/productos-digitales/gluteo-perfecto/comprar', ['name'=>'Invitado QA', 'email'=>$email])->assertRedirect()->assertSessionHasNoErrors();
        return DigitalOrder::latest('id')->firstOrFail();
    }

    private function verifyGuest(DigitalOrder $order): void
    {
        $url = null;
        \Illuminate\Support\Facades\Notification::assertSentOnDemand(\App\Notifications\DigitalOrderStatus::class, function ($notification) use (&$url) { if ($notification->stage !== 'confirmation') return false; $url = $notification->url; return true; });
        $this->assertNotNull($url);
        $this->get($url)->assertRedirect();
        $this->post('/mi-jakawi/productos-digitales/pedidos/'.$order->reference.'/verificar')->assertRedirect();
    }

    public function test_guest_creates_public_order_before_qr_without_account_and_resumes_without_duplicates(): void
    {
        $users = User::count();
        $this->get('/productos-digitales/gluteo-perfecto/comprar')->assertInertia(fn ($p) => $p->component('digital/purchase')->where('authenticated',false));
        $this->assertDatabaseCount('digital_orders',0);
        $o = $this->guestPurchase('  GUEST@qa.invalid  ');
        $this->assertNull($o->user_id);
        $this->assertSame('guest@qa.invalid',$o->buyer_email);
        $this->assertSame('49.00',$o->amount);
        $this->assertSame('public',$o->collection_snapshot['qr_tier']);
        $this->assertFalse($o->member_at_purchase);
        $this->assertNull($o->expires_at, 'Reusable QR has no invented payment deadline');
        $this->assertSame($users, User::count());
        $base = '/mi-jakawi/productos-digitales/pedidos/'.$o->reference;
        $this->get($base.'/qr')->assertOk();
        $this->get($base.'/qr?download=1')->assertOk()->assertHeader('Content-Disposition', 'attachment; filename=qr-jakawi-JK-'.str_pad((string)$o->id,6,'0',STR_PAD_LEFT).'.png');
        $this->post('/productos-digitales/gluteo-perfecto/comprar',['name'=>'Invitado QA','email'=>'guest@qa.invalid'])->assertRedirect($base);
        $this->get($base)->assertInertia(fn ($p) => $p->where('guest.verified',false)->where('order.amount','49.00')->where('order.access',null));
        $this->assertDatabaseCount('digital_orders',1);
        $this->assertDatabaseCount('digital_access_grants',0);
    }

    public function test_guest_order_and_receipt_are_private_and_reported_details_do_not_approve_payment(): void
    {
        $o = $this->guestPurchase(); $base='/mi-jakawi/productos-digitales/pedidos/'.$o->reference;
        $this->post($base.'/comprobante',['receipt'=>$this->pdf('guest-receipt'),'reported_bank_reference'=>'CLIENT-123','reported_paid_at'=>now()->subMinute()->timezone('America/La_Paz')->format('Y-m-d\TH:i')])->assertRedirect()->assertSessionHasNoErrors();
        $p=$o->payments()->sole();
        $this->assertSame('CLIENT-123',$p->reported_bank_reference);
        $this->assertNotNull($p->reported_paid_at);
        $this->assertNull($p->bank_reference);
        $this->assertSame('under_review',$p->status);
        $this->assertSame('pending',$o->fresh()->status);
        $this->assertDatabaseCount('digital_access_grants',0);
        $this->withSession(['digital.orders.'.$o->id=>false])->get($base)->assertNotFound();
        $this->get($base.'/qr')->assertNotFound();
        $this->post($base.'/comprobante',['receipt'=>$this->pdf('attacker')])->assertNotFound();
        $this->actingAs($this->buyer)->get($base)->assertNotFound();
        $this->actingAs($this->admin)->get('/admin/digital/pedidos/'.$o->reference)->assertInertia(fn ($p) => $p->where('order.buyer.email','guest@qa.invalid')->where('order.payments.0.reported_bank_reference','CLIENT-123'));
        $this->get('/admin/digital/pedidos')->assertOk();
        $short=app(\App\Services\DigitalGuestCheckout::class)->shortReference($o);
        $this->get('/admin/digital/pedidos?q='.$short)->assertInertia(fn ($p) => $p->has('orders.data',1)->where('orders.data.0.reference',$o->reference));
        $this->get('/admin/digital/pedidos?q=guest%40qa.invalid')->assertInertia(fn ($p) => $p->has('orders.data',1));
    }

    public function test_saved_guest_link_recovers_only_its_order_and_cannot_verify_email(): void
    {
        $o=$this->guestPurchase();$g=app(\App\Services\DigitalGuestCheckout::class);$link=$g->link($o,'recovery')['url'];
        $base=$g->orderPath($o);
        $this->withSession(['digital.orders.'.$o->id=>false])->get($base)->assertNotFound();
        $this->get($link)->assertRedirect($base);
        $this->get($base)->assertOk();
        $this->post($base.'/verificar')->assertForbidden();
        $this->post($base.'/cuenta',['password'=>'a-real-secret-123'])->assertForbidden();
        $this->get($link.'x')->assertForbidden();
        $this->travel(49)->hours();
        $this->get($link)->assertForbidden();
    }

    public function test_verified_new_guest_chooses_real_password_and_paid_order_gets_access_only_after_identity(): void
    {
        $o=$this->guestPurchase();$base='/mi-jakawi/productos-digitales/pedidos/'.$o->reference;
        $this->post($base.'/comprobante',['receipt'=>$this->pdf('paid-guest')])->assertRedirect();
        $e=$this->evidence('GUEST-BANK-001');$e['received_amount']='49.00';
        app(DigitalCheckout::class)->confirm($o->payments()->sole(),$this->admin,$e);
        $this->assertSame('confirmed',$o->fresh()->status);
        // Confirmed payment prepares one owner; only the emailed Fortify token activates access.
        $u=$o->fresh()->user;$grant=$o->fresh()->access;$users=User::count();
        $this->assertTrue($u->purchase_access_pending);$this->assertFalse($u->hasVerifiedEmail());$this->assertGuest();
        $this->assertDatabaseCount('digital_access_grants',1);$this->assertSame($u->id,$grant->user_id);
        $this->post('/productos-digitales/gluteo-perfecto/comprar',['name'=>'Invitado QA','email'=>'guest@qa.invalid'])->assertRedirect($base);
        $this->assertDatabaseCount('digital_orders',1);
        $this->post($base.'/verificar')->assertForbidden();
        $this->post($base.'/cuenta',['password'=>'a-real-secret-123'])->assertForbidden();
        $this->get($base)->assertInertia(fn($p)=>$p->where('order.access',null)->where('beneficiary.payer',true));
        $this->get('/mi-jakawi/productos-digitales/accesos/'.$grant->id.'/pdf')->assertRedirect('/login');
        \Illuminate\Support\Facades\Notification::fake();
        (new \App\Jobs\SendPurchaseAccess('digital',$o->id))->handle();
        (new \App\Jobs\SendPurchaseAccess('digital',$o->id))->handle();
        \Illuminate\Support\Facades\Notification::assertSentToTimes($u,\App\Notifications\PurchaseAccessReady::class,1);
        $notice=\Illuminate\Support\Facades\Notification::sent($u,\App\Notifications\PurchaseAccessReady::class)->first();
        $this->get($notice->url)->assertRedirect();
        parse_str(parse_url($notice->url,PHP_URL_QUERY),$query);
        $reset=['token'=>$query['access'],'email'=>$u->email,'password'=>'a-real-secret-123','password_confirmation'=>'a-real-secret-123'];
        $this->post('/reset-password',[...$reset,'token'=>'invalid-token'])->assertSessionHasErrors('email');
        $this->assertTrue($u->fresh()->purchase_access_pending);$this->assertGuest();
        $this->post('/reset-password',[...$reset,'email'=>$this->buyer->email])->assertSessionHasErrors('email');
        $this->assertTrue($u->fresh()->purchase_access_pending);
        $this->post('/reset-password',$reset)->assertSessionHasNoErrors();
        $u->refresh();$this->assertFalse($u->purchase_access_pending);
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check('a-real-secret-123',$u->password));
        $this->assertTrue($u->hasVerifiedEmail());$this->assertSame($users,User::count());
        $this->post('/reset-password',$reset)->assertSessionHasErrors('email'); // token is one-use
        $this->post('/login',['email'=>$u->email,'password'=>'a-real-secret-123'])->assertRedirect($base);
        $this->assertSame($u->id,$o->fresh()->user_id);$this->assertSame('ready',$grant->delivery_status);
        $this->get('/mi-jakawi/productos-digitales')->assertInertia(fn ($p) => $p->where('orders.data.0.reference',$o->reference));
        $this->get('/mi-jakawi/productos-digitales/accesos/'.$grant->id.'/pdf')->assertOk();
        $this->assertDatabaseCount('digital_access_grants',1);
    }

    public function test_existing_email_does_not_link_or_duplicate_account_and_requires_inbox_proof_and_login(): void
    {
        $o=$this->guestPurchase($this->buyer->email);$base='/mi-jakawi/productos-digitales/pedidos/'.$o->reference;$users=User::count();
        $this->assertNull($o->user_id);
        $this->actingAs($this->buyer)->post($base.'/cuenta')->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->verifyGuest($o);
        $this->post($base.'/cuenta',['password'=>'do-not-create-123'])->assertSessionHasErrors('account');
        $this->assertSame($users,User::count());
        $this->actingAs(User::factory()->create())->post($base.'/cuenta')->assertForbidden();
        $this->actingAs($this->buyer)->post($base.'/cuenta')->assertRedirect();
        $this->assertSame($this->buyer->id,$o->fresh()->user_id);
        $this->assertDatabaseCount('digital_access_grants',0);
    }

    public function test_login_before_order_recalculates_membership_and_after_order_never_reprices_silently(): void
    {
        $this->product->update(['public_price'=>'49.00','member_price'=>'29.00']);$this->collection();
        Membership::create(['user_id'=>$this->buyer->id,'status'=>'active','type'=>'standard','starts_at'=>now()->subDay(),'ends_at'=>now()->addDay(),'amount_paid'=>'100.00']);
        $this->get('/productos-digitales/gluteo-perfecto/comprar')->assertOk();
        $this->post('/login',['email'=>$this->buyer->email,'password'=>'password'])->assertRedirect('/productos-digitales/gluteo-perfecto/comprar');
        $this->get('/productos-digitales/gluteo-perfecto/comprar')->assertInertia(fn ($p) => $p->where('memberActive',true));
        $this->post('/productos-digitales/gluteo-perfecto/comprar')->assertRedirect();
        $this->assertSame('29.00',DigitalOrder::sole()->amount);
    }

    public function test_guest_public_order_can_be_explicitly_replaced_before_payment_only(): void
    {
        $o=$this->guestPurchase();$base='/mi-jakawi/productos-digitales/pedidos/'.$o->reference;
        Membership::create(['user_id'=>$this->buyer->id,'status'=>'active','type'=>'standard','starts_at'=>now()->subDay(),'ends_at'=>now()->addDay(),'amount_paid'=>'100.00']);
        $this->get($base.'/login')->assertRedirect('/login');
        $this->post('/login',['email'=>$this->buyer->email,'password'=>'password'])->assertRedirect($base);
        $this->get($base)->assertInertia(fn ($p) => $p->where('order.amount','49.00')->where('canReplace',true));
        $this->post('/productos-digitales/gluteo-perfecto/comprar')->assertRedirect($base);
        $this->assertDatabaseCount('digital_orders',1);
        $this->post($base.'/sustituir',['not_paid'=>true])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('49.00',$o->fresh()->amount);$this->assertSame('expired',$o->fresh()->status);
        $new=DigitalOrder::latest('id')->first();$this->assertSame('29.00',$new->amount);$this->assertSame('member',$new->collection_snapshot['qr_tier']);
        $this->post($base.'/sustituir',['not_paid'=>true])->assertUnprocessable();
        $this->assertDatabaseCount('digital_orders',2);
    }

    public function test_guest_qr_is_not_issued_when_shared_resource_has_expired(): void
    {
        // Save a real fixture in the shared mode, then expire its existing configuration.
        $this->product->update(['public_price'=>'49.00','member_price'=>'29.00']);
        $qrs=app(\App\Services\DigitalProductQr::class);
        foreach(['49.00','29.00'] as $amount) $qrs->saveShared(['amount'=>$amount,'currency'=>'BOB'],UploadedFile::fake()->image('shared-'.$amount.'.png', (int)$amount, 20),$this->admin->id);
        $qrs->setShared($this->product,true);
        $setting=AppSetting::where('key','like',\App\Services\DigitalProductQr::SHARED_PREFIX.'%')->first();$v=$setting->value;$v['valid_until']=now()->subMinute()->toIso8601String();$setting->update(['value'=>$v]);
        $this->post('/productos-digitales/gluteo-perfecto/comprar',['name'=>'QA','email'=>'qa@qa.invalid'])->assertSessionHasErrors('product');
        $this->assertDatabaseCount('digital_orders',0);
    }

    public function test_mail_log_fallback_keeps_guest_order_and_never_claims_message_sent(): void
    {
        config(['mail.default'=>'log']);
        $o=$this->guestPurchase();
        $this->get('/mi-jakawi/productos-digitales/pedidos/'.$o->reference)->assertInertia(fn ($p) => $p->where('guest.email_sent',false)->where('guest.verified',false)->has('guest.recovery_url'));
        $this->assertDatabaseCount('digital_order_links',1); // recovery only; no verification token in logs
        \Illuminate\Support\Facades\Notification::assertNothingSent();
    }

    public function test_receipt_can_be_reported_after_qr_retirement_without_enabling_new_collection(): void
    {
        $o=$this->guestPurchase();$base='/mi-jakawi/productos-digitales/pedidos/'.$o->reference;
        $setting=AppSetting::where('key',DigitalCollection::KEY)->first();$value=$setting->value;$value['enabled']=false;$setting->update(['value'=>$value]);
        $this->get($base.'/qr')->assertUnprocessable();
        $this->post($base.'/comprobante',['receipt'=>$this->pdf('paid-before-retirement')])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('under_review',$o->payments()->sole()->status);
        $this->assertDatabaseCount('digital_access_grants',0);
    }

    public function test_pending_linked_guest_has_no_right_until_bank_approval_and_old_email_returns_to_login(): void
    {
        $o=$this->guestPurchase($this->buyer->email);$base='/mi-jakawi/productos-digitales/pedidos/'.$o->reference;
        $link=null;\Illuminate\Support\Facades\Notification::assertSentOnDemand(\App\Notifications\DigitalOrderStatus::class,function($n) use (&$link) { $link=$n->url;return true; });
        $this->verifyGuest($o);
        $this->actingAs($this->buyer)->post($base.'/cuenta')->assertRedirect();
        $this->assertDatabaseCount('digital_access_grants',0);
        $this->post($base.'/comprobante',['receipt'=>$this->pdf('linked-before-bank')])->assertRedirect();
        $e=$this->evidence('LINKED-GUEST-001');$e['received_amount']='49.00';app(DigitalCheckout::class)->confirm($o->payments()->sole(),$this->admin,$e);
        $this->assertSame($this->product->id,$o->access()->sole()->digital_product_id);
        $this->assertSame('ready',$o->access()->sole()->delivery_status);
        $this->app['auth']->forgetGuards();
        $this->get($link)->assertRedirect('/login');
        $this->post('/login',['email'=>$this->buyer->email,'password'=>'password'])->assertRedirect($base);
        $this->get($base)->assertOk();
        $this->assertDatabaseCount('digital_orders',1);
        $this->assertDatabaseCount('digital_access_grants',1);
    }

    public function test_guest_recovery_resends_after_expiry_without_exposing_account_or_creating_orders(): void
    {
        $o=$this->guestPurchase();$short=app(\App\Services\DigitalGuestCheckout::class)->shortReference($o);
        $this->travel(49)->hours();
        $this->post('/compras-digitales/recuperar',['email'=>'guest@qa.invalid','reference'=>$short])->assertRedirect()->assertSessionHas('success');
        $this->post('/compras-digitales/recuperar',['email'=>'nobody@qa.invalid','reference'=>$short])->assertRedirect()->assertSessionHas('success');
        $this->post('/compras-digitales/recuperar',['email'=>'guest@qa.invalid','reference'=>'not-a-reference'])->assertSessionHasErrors('reference');
        $this->assertDatabaseCount('digital_orders',1);
        $this->assertDatabaseCount('digital_order_links',2);
    }

    public function test_guest_inbox_proof_is_order_scoped_and_bank_review_blocks_member_replacement(): void
    {
        $o=$this->guestPurchase();$base='/mi-jakawi/productos-digitales/pedidos/'.$o->reference;
        $this->verifyGuest($o);
        $this->post($base.'/comprobante',['receipt'=>$this->pdf('cannot-reprice-paid')])->assertRedirect();
        Membership::create(['user_id'=>$this->buyer->id,'status'=>'active','type'=>'standard','starts_at'=>now()->subDay(),'ends_at'=>now()->addDay(),'amount_paid'=>'100.00']);
        $this->actingAs($this->buyer)->post($base.'/sustituir',['not_paid'=>true])->assertUnprocessable();
        $this->assertSame('49.00',$o->fresh()->amount);
        $this->assertDatabaseCount('digital_orders',1);
        $this->withSession(['digital.verified.'.$o->id=>['email'=>'other@qa.invalid','until'=>now()->addMinute()->timestamp]])->post($base.'/cuenta')->assertForbidden();
    }

    public function test_concurrent_guest_requests_with_unsaved_session_data_reuse_one_order(): void
    {
        $guests=app(\App\Services\DigitalGuestCheckout::class);$checkout=app(DigitalCheckout::class);
        $orders=[];
        // Separate request/session objects model two clicks that read the same original cookie
        // before either response saves its checkout data.
        for($i=0;$i<2;$i++) {
            $request=\Illuminate\Http\Request::create('/productos-digitales/gluteo-perfecto/comprar','POST');
            $session=new \Illuminate\Session\Store('guest-race',new \Illuminate\Session\ArraySessionHandler(120));
            $session->setId(str_repeat('a',40));$session->start();$request->setLaravelSession($session);
            $orders[]=$checkout->start(null,$this->product,['name'=>'Guest race','email'=>'race@qa.invalid'],$guests->checkoutKey($request,$this->product->id));
        }
        $this->assertSame($orders[0]->id,$orders[1]->id);
        $this->assertDatabaseCount('digital_orders',1);
        $this->assertDatabaseCount('digital_access_grants',0);
    }

    public function test_buy_intent_and_email_quote_are_read_only_until_order_submission(): void
    {
        \Illuminate\Support\Facades\Notification::fake();
        $users=User::count();$product=$this->product->fresh()->getAttributes();$url='/productos-digitales/gluteo-perfecto/comprar';
        $this->get('/productos-digitales/gluteo-perfecto')->assertOk();
        $this->get($url)->assertInertia(fn ($p) => $p->component('digital/purchase')->where('authenticated',false)->where('product.public_price','20.00')->where('product.member_price','12.50')->missing('order'));
        $this->get($url.'?invitado=1')->assertInertia(fn ($p) => $p->component('digital/purchase')->where('product.member_saving.amount','7.50')->missing('order'));
        $this->postJson('/productos-digitales/gluteo-perfecto/cotizar',['email'=>$this->buyer->email])->assertOk()->assertExactJson(['memberActive'=>false,'amount'=>'20.00','currency'=>'BOB']);
        foreach(['digital_orders','digital_payments','digital_order_links','digital_access_grants'] as $table) $this->assertDatabaseCount($table,0);
        \Illuminate\Support\Facades\Notification::assertNothingSent();
        $this->post($url,['name'=>'Invitado'])->assertSessionHasErrors('email');
        $this->assertDatabaseCount('digital_orders',0);
        $this->post($url,['name'=>'Invitado','email'=>$this->buyer->email])->assertRedirect()->assertSessionHasNoErrors();
        $order=DigitalOrder::sole();$base='/mi-jakawi/productos-digitales/pedidos/'.$order->reference;
        $this->assertNull($order->user_id);$this->assertSame('20.00',$order->amount);$this->assertSame('public',$order->collection_snapshot['qr_tier']);
        $this->assertSame($users,User::count());$this->assertSame($product,$this->product->fresh()->getAttributes());
        $this->get($base.'/qr')->assertOk();
        $this->post($url,['name'=>'Invitado','email'=>$this->buyer->email])->assertRedirect($base);
        $this->get($base)->assertInertia(fn ($p) => $p->where('order.amount','20.00')->where('order.access',null));
        $this->assertDatabaseCount('digital_orders',1);
    }

    public function test_authenticated_member_confirms_dynamic_price_then_generates_order_with_correct_qr(): void
    {
        Membership::create(['user_id'=>$this->buyer->id,'status'=>'active','type'=>'standard','starts_at'=>now()->subDay(),'ends_at'=>now()->addDay(),'amount_paid'=>'100.00']);
        $this->actingAs($this->buyer)->get('/productos-digitales/gluteo-perfecto')->assertOk();
        $this->get('/productos-digitales/gluteo-perfecto/comprar')->assertInertia(fn ($p) => $p->component('digital/purchase')->where('authenticated',true)->where('memberActive',true)->where('buyerName',$this->buyer->name)->where('product.member_price','12.50'));
        $this->assertDatabaseCount('digital_orders',0);
        $this->post('/productos-digitales/gluteo-perfecto/comprar',['name'=>'','email'=>''])->assertRedirect()->assertSessionHasNoErrors();
        $order=DigitalOrder::sole();$this->assertSame('12.50',$order->amount);$this->assertSame('member',$order->collection_snapshot['qr_tier']);
        $this->get('/mi-jakawi/productos-digitales/pedidos/'.$order->reference.'/qr')->assertOk()->assertStreamedContent(Storage::disk('digital-private')->get($order->collection_snapshot['qr_path']));
        $this->assertDatabaseCount('digital_access_grants',0);
    }

    public function test_authenticated_free_account_goes_straight_to_public_confirmation_even_with_guest_query(): void
    {
        $this->actingAs($this->buyer)->get('/productos-digitales/gluteo-perfecto/comprar?invitado=1')->assertInertia(fn ($p) => $p->component('digital/purchase')->where('authenticated',true)->where('memberActive',false)->where('buyerName',$this->buyer->name)->where('product.public_price','20.00'));
        $this->assertDatabaseCount('digital_orders',0);
        $this->post('/productos-digitales/gluteo-perfecto/comprar',['name'=>null,'email'=>null])->assertRedirect()->assertSessionHasNoErrors();
        $order=DigitalOrder::sole();$this->assertSame('20.00',$order->amount);$this->assertFalse($order->member_at_purchase);$this->assertSame($this->buyer->id,$order->user_id);
    }

    public function test_email_member_discount_creates_beneficiary_order_without_login_or_inbox_proof(): void
    {
        \Illuminate\Support\Facades\Notification::fake();
        Membership::create(['user_id'=>$this->buyer->id,'status'=>'active','type'=>'standard','starts_at'=>now()->subDay(),'ends_at'=>now()->addDay(),'amount_paid'=>'100.00']);
        $users=User::count();$email=mb_strtoupper($this->buyer->email);$url='/productos-digitales/gluteo-perfecto/comprar';
        $this->get($url)->assertOk();
        $this->postJson('/productos-digitales/gluteo-perfecto/cotizar',['email'=>$email])->assertExactJson(['memberActive'=>true,'amount'=>'12.50','currency'=>'BOB']);
        $this->assertDatabaseCount('digital_orders',0);$this->assertDatabaseCount('digital_order_links',0);
        $this->post($url,['email'=>$email])->assertRedirect()->assertSessionHasNoErrors();
        $o=DigitalOrder::sole();$base='/mi-jakawi/productos-digitales/pedidos/'.$o->reference;
        $this->assertSame($this->buyer->id,$o->user_id);$this->assertSame('12.50',$o->amount);$this->assertTrue($o->hasEmailBeneficiary());
        $this->assertSame('member',$o->collection_snapshot['qr_tier']);$this->assertNotNull($o->checkout_key);$this->assertNull($o->buyer_verified_at);
        $this->assertGuest();$this->assertSame($users,User::count());$this->assertDatabaseCount('digital_access_grants',0);
        $this->get($base)->assertInertia(fn ($p) => $p->where('beneficiary.payer',true)->where('beneficiary.email',mb_strtolower($email))->where('order.access',null)->where('guest',null)->missing('order.user_id')->missing('order.membership_id')->missing('order.buyer_name'));
        $this->get($base.'/qr')->assertOk();
        $this->post($url,['email'=>$email])->assertRedirect($base);$this->assertDatabaseCount('digital_orders',1);
        $this->post($base.'/verificar')->assertForbidden();$this->post($base.'/cuenta',['password'=>'secret-choice-123'])->assertForbidden();
    }

    public function test_email_payer_receipt_and_bank_approval_deliver_exclusively_to_beneficiary(): void
    {
        \Illuminate\Support\Facades\Notification::fake();
        Membership::create(['user_id'=>$this->buyer->id,'status'=>'active','type'=>'standard','starts_at'=>now()->subDay(),'ends_at'=>now()->addDay(),'amount_paid'=>'100.00']);
        $this->post('/productos-digitales/gluteo-perfecto/comprar',['email'=>$this->buyer->email])->assertSessionHasNoErrors();
        $o=DigitalOrder::sole();$base='/mi-jakawi/productos-digitales/pedidos/'.$o->reference;
        $response=$this->get($base)->assertOk();
        $recovery=$response->viewData('page')['props']['beneficiary']['recovery_url'];
        $this->post($base.'/comprobante',['receipt'=>$this->pdf('third-party-payer')])->assertRedirect();
        $this->assertDatabaseCount('digital_access_grants',0);$this->assertSame('pending',$o->fresh()->status);
        $payment=DigitalPayment::sole();$this->assertSame($o->id,$payment->digital_order_id);
        app(DigitalCheckout::class)->confirm($payment,$this->admin,array_replace($this->evidence('EMAIL-MEMBER-BANK'),['received_amount'=>'12.50']));
        $grant=$o->fresh()->access;$this->assertSame($this->buyer->id,$grant->user_id);$this->assertSame($this->product->id,$grant->digital_product_id);$this->assertSame('ready',$grant->delivery_status);
        $this->get($base)->assertInertia(fn ($p) => $p->where('order.status','confirmed')->where('order.access',null)->where('beneficiary.payer',true));
        $this->assertGuest();$this->get('/mi-jakawi/productos-digitales/accesos/'.$grant->id.'/pdf')->assertRedirect('/login');
        $this->flushSession();$this->get($base)->assertNotFound();
        $this->get($recovery)->assertRedirect($base);$this->get($base)->assertInertia(fn ($p) => $p->where('order.access',null));$this->assertGuest();
        $outsider=User::factory()->create();$this->actingAs($outsider)->get('/mi-jakawi/productos-digitales/accesos/'.$grant->id.'/pdf')->assertForbidden();
        $this->get('/mi-jakawi/productos-digitales/accesos/'.$grant->id.'/app')->assertForbidden();
        $this->get('/mi-jakawi/productos-digitales')->assertInertia(fn ($p) => $p->has('orders.data',0));
        $this->actingAs($this->buyer)->get('/mi-jakawi/productos-digitales')->assertInertia(fn ($p) => $p->where('orders.data.0.access.user_id',$this->buyer->id));
        $this->get('/mi-jakawi/productos-digitales/accesos/'.$grant->id.'/pdf')->assertOk();
    }

    public function test_knowing_member_email_does_not_authorize_an_existing_order_or_its_qr(): void
    {
        \Illuminate\Support\Facades\Notification::fake();
        Membership::create(['user_id'=>$this->buyer->id,'status'=>'active','type'=>'standard','starts_at'=>now()->subDay(),'ends_at'=>now()->addDay(),'amount_paid'=>'100.00']);
        $this->post('/productos-digitales/gluteo-perfecto/comprar',['email'=>$this->buyer->email])->assertSessionHasNoErrors();
        $o=DigitalOrder::sole();$base='/mi-jakawi/productos-digitales/pedidos/'.$o->reference;
        $this->flushSession();
        $this->postJson('/productos-digitales/gluteo-perfecto/cotizar',['email'=>$this->buyer->email])->assertOk();
        $this->get($base)->assertNotFound();$this->get($base.'/qr')->assertNotFound();
        $this->post($base.'/comprobante',['receipt'=>$this->pdf('other-payer')])->assertNotFound();
        $this->post('/productos-digitales/gluteo-perfecto/comprar',['email'=>$this->buyer->email])->assertSessionHasErrors('email');
        $this->get($base)->assertNotFound();$this->assertDatabaseCount('digital_orders',1);$this->assertDatabaseCount('digital_access_grants',0);$this->assertGuest();
    }

    public function test_email_quote_rechecks_membership_and_public_guest_needs_name_only_at_confirmation(): void
    {
        \Illuminate\Support\Facades\Notification::fake();
        $m=Membership::create(['user_id'=>$this->buyer->id,'status'=>'active','type'=>'standard','starts_at'=>now()->subDay(),'ends_at'=>now()->addDay(),'amount_paid'=>'100.00']);
        $quote='/productos-digitales/gluteo-perfecto/cotizar';$url='/productos-digitales/gluteo-perfecto/comprar';
        $this->postJson($quote,['email'=>$this->buyer->email])->assertJsonPath('amount','12.50');
        $m->update(['ends_at'=>now()->subMinute()]);
        $this->post($url,['email'=>$this->buyer->email])->assertSessionHasErrors('name');$this->assertDatabaseCount('digital_orders',0);
        $this->postJson($quote,['email'=>$this->buyer->email])->assertExactJson(['memberActive'=>false,'amount'=>'20.00','currency'=>'BOB']);
        $this->post($url,['name'=>'Pagador invitado','email'=>$this->buyer->email])->assertSessionHasNoErrors();
        $o=DigitalOrder::sole();$this->assertNull($o->user_id);$this->assertSame('20.00',$o->amount);$this->assertFalse($o->hasEmailBeneficiary());
        $this->assertDatabaseCount('digital_access_grants',0);$this->assertGuest();
    }

    public function test_authenticated_identity_ignores_submitted_buyer_fields_and_foreign_member_email(): void
    {
        \Illuminate\Support\Facades\Notification::fake();
        $other=User::factory()->create();Membership::create(['user_id'=>$other->id,'status'=>'active','type'=>'standard','starts_at'=>now()->subDay(),'ends_at'=>now()->addDay(),'amount_paid'=>'100.00']);
        $this->actingAs($this->buyer)->postJson('/productos-digitales/gluteo-perfecto/cotizar',['email'=>$other->email])->assertExactJson(['memberActive'=>false,'amount'=>'20.00','currency'=>'BOB']);
        $this->post('/productos-digitales/gluteo-perfecto/comprar',['name'=>['untrusted'],'email'=>$other->email])->assertRedirect()->assertSessionHasNoErrors();
        $o=DigitalOrder::sole();$this->assertSame($this->buyer->id,$o->user_id);$this->assertSame($this->buyer->name,$o->buyer_name);$this->assertSame($this->buyer->email,$o->buyer_email);$this->assertSame('20.00',$o->amount);
    }

}
