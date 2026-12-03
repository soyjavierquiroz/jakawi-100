<?php

namespace Tests\Feature;

use App\Models\{DigitalAccessGrant, DigitalProduct, Partner, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class DigitalLibraryQueriesTest extends TestCase
{
    use RefreshDatabase;

    public function test_gift_library_batches_product_reads_and_preserves_pagination_and_private_fields(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $partner = Partner::where('slug', 'jakawi-digital')->sole();
        foreach (range(1, 27) as $n) {
            $product = DigitalProduct::create(['partner_id' => $partner->id, 'name' => 'Library '.$n,
                'slug' => 'library-'.$n, 'delivery_type' => $n % 2 ? 'pdf' : 'hosted_app',
                'app_key' => $n % 2 ? null : 'library-'.$n,
                'status' => 'draft', 'file_path' => 'products/private.pdf']);
            DigitalAccessGrant::create(['user_id' => $n === 27 ? $other->id : $user->id,
                'digital_product_id' => $product->id, 'source' => 'gift', 'status' => $n === 26 ? 'revoked' : 'active',
                'granted_at' => now(), 'gift_file_path' => 'products/private.pdf',
                'gift_file_sha256' => str_repeat('a', 64), 'gift_product_name' => $product->name,
                'gift_product_slug' => $product->slug]);
        }

        $productQueries = [];
        DB::listen(function ($query) use (&$productQueries) {
            if (str_contains($query->sql, 'from "digital_products"')) $productQueries[] = $query->sql;
        });
        $this->actingAs($user)->get('/mi-jakawi/productos-digitales')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->component('digital/library')->has('giftAccess.data', 25)->where('giftAccess.total', 26)
            ->where('giftAccess.data.0.gift_product_name', 'Library 26')->where('giftAccess.data.0.status', 'revoked')
            ->where('giftAccess.data.0.delivery_type', 'hosted_app')->where('giftAccess.data.1.delivery_type', 'pdf')
            ->missing('giftAccess.data.0.product')->missing('giftAccess.data.0.gift_file_path')
            ->missing('giftAccess.data.0.gift_file_sha256'));
        fwrite(STDERR, "\nLibrary product SELECTs (25 gifts): ".count($productQueries)."\n");
        $this->assertCount(1, $productQueries, 'Product reads must be constant per library page.');

        $productQueries = [];
        $this->get('/mi-jakawi/productos-digitales?gifts_page=2')->assertInertia(fn (Assert $p) => $p
            ->has('giftAccess.data', 1)->where('giftAccess.data.0.gift_product_name', 'Library 1'));
        $this->assertCount(1, $productQueries);
        $productQueries = [];
        $this->actingAs(User::factory()->create())->get('/mi-jakawi/productos-digitales')
            ->assertInertia(fn (Assert $p) => $p->has('giftAccess.data', 0));
        $this->assertCount(0, $productQueries);
    }
}
