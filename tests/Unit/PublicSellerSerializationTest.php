<?php

namespace Tests\Unit;

use App\Http\Controllers\Api\SellerController;
use App\Http\Resources\ProductResource;
use App\Http\Resources\ReviewResource;
use App\Models\Product;
use App\Models\ProductReview;
use App\Models\SellerProfile;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class PublicSellerSerializationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('seller_profiles', function (Blueprint $table): void {
            $table->id();
            $table->string('identity_document_front')->nullable();
            $table->string('status')->nullable();
            $table->string('store_name')->nullable();
            $table->softDeletes();
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('seller_profiles');

        parent::tearDown();
    }

    public function test_public_seller_data_excludes_private_documents_and_loaded_relations(): void
    {
        $seller = new SellerProfile;
        $seller->forceFill([
            'id' => 12,
            'store_name' => 'Public Store',
            'store_slug' => 'public-store',
            'store_logo' => 'sellers/12/logo.png',
            'identity_document_front' => 'sellers/12/documents/id-front.png',
            'business_registration_document' => 'sellers/12/documents/registration.pdf',
            'additional_documents' => [
                ['path' => 'sellers/12/documents/private.pdf'],
            ],
            'account_number' => 'private-account',
            'nrc_number' => 'private-nrc',
        ]);
        $seller->setRelation('user', new User(['email' => 'private@example.test']));
        $seller->setRelation('reviews', collect([['review' => 'private relation']]));

        $publicData = (new PublicSellerSerializationController)->serializePublicSeller($seller);

        $this->assertSame('Public Store', $publicData['store_name']);
        $this->assertSame(url('storage/sellers/12/logo.png'), $publicData['store_logo']);
        $this->assertArrayNotHasKey('identity_document_front', $publicData);
        $this->assertArrayNotHasKey('business_registration_document', $publicData);
        $this->assertArrayNotHasKey('additional_documents', $publicData);
        $this->assertArrayNotHasKey('account_number', $publicData);
        $this->assertArrayNotHasKey('nrc_number', $publicData);
        $this->assertArrayHasKey('user', $publicData);
        $this->assertArrayNotHasKey('email', $publicData['user']);
        $this->assertArrayNotHasKey('reviews', $publicData);
    }

    public function test_seller_list_can_include_public_profiles_under_review(): void
    {
        DB::table('seller_profiles')->insert([
            ['status' => 'approved', 'store_name' => 'Approved Store'],
            ['status' => 'under_review', 'store_name' => 'Under Review Store'],
            ['status' => 'rejected', 'store_name' => 'Rejected Store'],
            ['status' => 'suspended', 'store_name' => 'Suspended Store'],
            ['status' => 'active', 'store_name' => ''],
        ]);

        $controller = new PublicSellerSerializationController;

        $this->assertSame(
            [1, 5],
            $controller->visibleSellerIds(false),
        );
        $this->assertSame(
            [1, 2],
            $controller->visibleSellerIds(true),
        );
    }

    public function test_document_urls_are_temporary_signed_links_without_file_paths(): void
    {
        $seller = new SellerProfile;
        $seller->forceFill([
            'id' => 12,
            'identity_document_front' => 'sellers/12/documents/id-front.png',
            'additional_documents' => [
                ['path' => 'sellers/12/documents/additional/private.pdf'],
            ],
        ]);

        $identityUrl = $seller->getDocumentUrl('identity_document_front');
        $additionalUrl = $seller->getDocumentUrl('sellers/12/documents/additional/private.pdf');

        $this->assertNotNull($identityUrl);
        $this->assertTrue(URL::hasValidSignature(Request::create($identityUrl)));
        $this->assertStringNotContainsString('id-front.png', $identityUrl);
        $this->assertNotNull($additionalUrl);
        $this->assertTrue(URL::hasValidSignature(Request::create($additionalUrl)));
        $this->assertStringNotContainsString('private.pdf', $additionalUrl);
    }

    public function test_signed_document_url_downloads_from_private_storage(): void
    {
        Storage::fake('local');
        $path = 'sellers/12/documents/identity_document_front/id-front.png';
        Storage::disk('local')->put($path, 'private document contents');

        DB::table('seller_profiles')->insert([
            'id' => 12,
            'identity_document_front' => $path,
        ]);
        $seller = SellerProfile::findOrFail(12);

        $this->get($seller->getDocumentUrl('identity_document_front'))
            ->assertOk()
            ->assertHeader('content-disposition');
    }

    public function test_public_product_serialization_keeps_checkout_checks_before_seller_allowlisting(): void
    {
        $profile = new SellerProfile;
        $profile->forceFill([
            'id' => 12,
            'status' => SellerProfile::STATUS_ACTIVE,
            'store_name' => 'Public Store',
            'identity_document_front' => 'sellers/12/documents/private.png',
        ]);

        $seller = new User;
        $seller->forceFill(['id' => 34, 'name' => 'Public Seller']);
        $seller->setRelation('sellerProfile', $profile);

        $product = new Product;
        $product->forceFill([
            'id' => 56,
            'status' => 'approved',
            'is_active' => true,
        ]);
        $product->setRelation('seller', $seller);

        $formatted = (new PublicSellerSerializationController)->serializeProduct($product);

        $this->assertTrue($formatted->getAttribute('can_checkout'));
        $this->assertNull($formatted->getAttribute('checkout_blocked_reason'));
        $this->assertSame('Public Seller', $formatted->getRelation('seller')['name']);
        $this->assertArrayNotHasKey(
            'identity_document_front',
            $formatted->getRelation('seller')['seller_profile']
        );
    }

    public function test_product_detail_resource_includes_public_store_logo_url(): void
    {
        Schema::create('product_variants', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('product_id');
            $table->decimal('price', 10, 2)->nullable();
            $table->decimal('quantity', 10, 2)->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('position')->default(0);
            $table->softDeletes();
        });

        try {
            $logoPath = 'sellers/12/logo.png';
            $profile = new SellerProfile;
            $profile->forceFill([
                'id' => 12,
                'status' => SellerProfile::STATUS_ACTIVE,
                'store_name' => 'Public Store',
                'store_logo' => $logoPath,
                'reviews_avg_rating' => 5,
                'reviews_count' => 1,
            ]);

            $seller = new User;
            $seller->forceFill(['id' => 34, 'name' => 'Public Seller']);
            $seller->setRelation('sellerProfile', $profile);

            $product = new Product;
            $product->forceFill([
                'id' => 56,
                'status' => 'approved',
                'is_active' => true,
                'product_type' => 'physical',
                'price' => 100,
                'quantity' => 1,
                'images' => [],
            ]);
            $product->setRelation('seller', $seller);

            $data = (new ProductResource($product))->resolve(Request::create('/'));

            $this->assertSame(
                Storage::disk('public')->url($logoPath),
                $data['seller']['logo']
            );
            $this->assertSame(5, $data['seller']['average_rating']);
            $this->assertSame(1, $data['seller']['reviews_count']);
        } finally {
            Schema::dropIfExists('product_variants');
        }
    }

    public function test_product_review_resource_includes_public_buyer_profile_photo(): void
    {
        $buyer = new User;
        $buyer->forceFill([
            'id' => 7,
            'name' => 'Aye Aye',
            'profile_photo' => 'buyers/7/profile.png',
        ]);

        $review = new ProductReview;
        $review->forceFill([
            'id' => 3,
            'rating' => 5,
            'comment' => 'Great product',
            'created_at' => now(),
        ]);
        $review->setRelation('buyer', $buyer);

        $data = (new ReviewResource($review))->resolve(Request::create('/'));

        $this->assertSame('Aye Aye', $data['buyer']['name']);
        $this->assertSame(
            url('storage/buyers/7/profile.png'),
            $data['buyer']['profile_photo']
        );
    }
}

final class PublicSellerSerializationController extends SellerController
{
    public function visibleSellerIds(bool $includePending): array
    {
        return $this->applyPublicSellerVisibilityFilter(
            SellerProfile::query(),
            $includePending,
        )->orderBy('id')->pluck('id')->all();
    }

    public function serializePublicSeller(SellerProfile $seller): array
    {
        return $this->formatPublicSeller($seller);
    }

    public function serializeProduct(Product $product): Product
    {
        return $this->formatPublicStorefrontProduct($product);
    }
}
