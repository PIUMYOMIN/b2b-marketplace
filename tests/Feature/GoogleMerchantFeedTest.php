<?php

namespace Tests\Feature;

use DOMDocument;
use DOMXPath;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class GoogleMerchantFeedTest extends TestCase
{
    private const GOOGLE_NAMESPACE = 'http://base.google.com/ns/1.0';

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.frontend_url' => 'https://pyonea.com']);

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->softDeletes();
        });

        Schema::create('seller_profiles', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('status');
            $table->string('store_name');
            $table->softDeletes();
        });

        Schema::create('products', function (Blueprint $table): void {
            $table->id();
            $table->string('name_en');
            $table->string('name_mm')->nullable();
            $table->string('slug_en');
            $table->text('description_en')->nullable();
            $table->text('description_mm')->nullable();
            $table->string('product_type');
            $table->decimal('price', 12, 2);
            $table->decimal('quantity', 14, 3)->default(0);
            $table->unsignedBigInteger('seller_id');
            $table->json('images')->nullable();
            $table->string('barcode')->nullable();
            $table->string('brand')->nullable();
            $table->string('condition')->default('new');
            $table->decimal('discount_price', 12, 2)->nullable();
            $table->decimal('discount_percentage', 5, 2)->nullable();
            $table->date('discount_start')->nullable();
            $table->date('discount_end')->nullable();
            $table->string('status');
            $table->boolean('is_active')->default(true);
            $table->softDeletes();
        });

        Schema::create('product_options', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('product_id');
            $table->string('name');
            $table->string('type');
            $table->unsignedTinyInteger('position')->default(1);
            $table->boolean('is_required')->default(true);
        });

        Schema::create('product_option_values', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('option_id');
            $table->string('label');
            $table->string('value')->nullable();
            $table->json('meta')->nullable();
            $table->unsignedTinyInteger('position')->default(1);
        });

        Schema::create('product_variants', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('product_id');
            $table->string('sku')->nullable();
            $table->decimal('price', 12, 2);
            $table->decimal('quantity', 14, 3)->default(0);
            $table->string('image')->nullable();
            $table->unsignedTinyInteger('position')->default(1);
            $table->boolean('is_active')->default(true);
            $table->softDeletes();
        });

        Schema::create('product_variant_option_values', function (Blueprint $table): void {
            $table->unsignedBigInteger('variant_id');
            $table->unsignedBigInteger('option_value_id');
            $table->primary(['variant_id', 'option_value_id']);
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('product_variant_option_values');
        Schema::dropIfExists('product_variants');
        Schema::dropIfExists('product_option_values');
        Schema::dropIfExists('product_options');
        Schema::dropIfExists('products');
        Schema::dropIfExists('seller_profiles');
        Schema::dropIfExists('users');

        parent::tearDown();
    }

    public function test_it_returns_a_valid_burmese_feed_for_approved_physical_products(): void
    {
        $sellerId = $this->createSeller();
        $productId = $this->createProduct($sellerId, [
            'slug_en' => 'feed-product',
            'name_mm' => 'မြန်မာစာ & အမည်',
            'description_mm' => '<p>ကုန်ပစ္စည်း & ဖော်ပြချက်</p>',
            'images' => json_encode([
                ['url' => 'https://cdn.pyonea.com/products/item.jpg', 'is_primary' => true],
            ], JSON_UNESCAPED_UNICODE),
            'barcode' => '12345670',
            'brand' => 'Pyonea Brand',
        ]);
        $this->createProduct($sellerId, ['status' => 'pending', 'name_mm' => 'Pending product']);
        $this->createProduct($sellerId, ['product_type' => 'digital', 'slug_en' => 'digital-product']);
        $this->createProduct($sellerId, [
            'slug_en' => 'missing-description',
            'description_en' => null,
            'description_mm' => null,
        ]);

        $response = $this->get('/feeds/google-merchant.xml');

        $response->assertOk();
        $this->assertStringStartsWith('application/xml', (string) $response->headers->get('Content-Type'));

        $document = new DOMDocument;
        $this->assertTrue($document->loadXML($response->getContent()));
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('g', self::GOOGLE_NAMESPACE);

        $this->assertSame(1, $xpath->query('/rss/channel/item')->length);
        $this->assertSame(
            'product-'.$productId,
            $xpath->evaluate('string(/rss/channel/item/g:id)')
        );
        $this->assertSame(
            'မြန်မာစာ & အမည်',
            $xpath->evaluate('string(/rss/channel/item/g:title)')
        );
        $this->assertSame(
            'https://pyonea.com/products/feed-product?lang=my',
            $xpath->evaluate('string(/rss/channel/item/g:link)')
        );
        $this->assertSame('in_stock', $xpath->evaluate('string(/rss/channel/item/g:availability)'));
        $this->assertSame('12345670', $xpath->evaluate('string(/rss/channel/item/g:gtin)'));
    }

    public function test_it_emits_active_variants_with_their_own_stock_and_prices(): void
    {
        $sellerId = $this->createSeller();
        $productId = $this->createProduct($sellerId, [
            'quantity' => 0,
            'price' => 1000,
        ]);

        $optionId = DB::table('product_options')->insertGetId([
            'product_id' => $productId,
            'name' => 'Color',
            'type' => 'color',
        ]);
        $redValueId = DB::table('product_option_values')->insertGetId([
            'option_id' => $optionId,
            'label' => 'Red',
            'value' => 'red',
        ]);
        $blueValueId = DB::table('product_option_values')->insertGetId([
            'option_id' => $optionId,
            'label' => 'Blue',
            'value' => 'blue',
        ]);
        $redVariantId = DB::table('product_variants')->insertGetId([
            'product_id' => $productId,
            'price' => 1200,
            'quantity' => 0,
            'is_active' => true,
        ]);
        $blueVariantId = DB::table('product_variants')->insertGetId([
            'product_id' => $productId,
            'price' => 1500,
            'quantity' => 3,
            'is_active' => true,
        ]);
        DB::table('product_variant_option_values')->insert([
            ['variant_id' => $redVariantId, 'option_value_id' => $redValueId],
            ['variant_id' => $blueVariantId, 'option_value_id' => $blueValueId],
        ]);

        $response = $this->get('/feeds/google-merchant.xml');

        $document = new DOMDocument;
        $this->assertTrue($document->loadXML($response->getContent()));
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('g', self::GOOGLE_NAMESPACE);

        $this->assertSame(2, $xpath->query('/rss/channel/item')->length);
        $this->assertSame(
            'variant-'.$redVariantId,
            $xpath->evaluate('string(/rss/channel/item[1]/g:id)')
        );
        $this->assertSame('out_of_stock', $xpath->evaluate('string(/rss/channel/item[1]/g:availability)'));
        $this->assertSame('1200.00 MMK', $xpath->evaluate('string(/rss/channel/item[1]/g:price)'));
        $this->assertSame('Red', $xpath->evaluate('string(/rss/channel/item[1]/g:color)'));
        $this->assertSame('in_stock', $xpath->evaluate('string(/rss/channel/item[2]/g:availability)'));
        $this->assertSame('1500.00 MMK', $xpath->evaluate('string(/rss/channel/item[2]/g:price)'));
    }

    private function createSeller(): int
    {
        $sellerId = DB::table('users')->insertGetId([]);
        DB::table('seller_profiles')->insert([
            'user_id' => $sellerId,
            'status' => 'approved',
            'store_name' => 'Test Seller',
        ]);

        return $sellerId;
    }

    private function createProduct(int $sellerId, array $overrides = []): int
    {
        return DB::table('products')->insertGetId(array_merge([
            'name_en' => 'Test Product',
            'name_mm' => 'စမ်းသပ်ကုန်ပစ္စည်း',
            'slug_en' => 'product-'.uniqid(),
            'description_en' => 'A test product description',
            'description_mm' => 'စမ်းသပ်ဖော်ပြချက်',
            'product_type' => 'physical',
            'price' => 1000,
            'quantity' => 2,
            'seller_id' => $sellerId,
            'images' => json_encode([
                ['url' => 'https://cdn.pyonea.com/products/default.jpg', 'is_primary' => true],
            ], JSON_UNESCAPED_UNICODE),
            'condition' => 'new',
            'status' => 'approved',
            'is_active' => true,
        ], $overrides));
    }
}
