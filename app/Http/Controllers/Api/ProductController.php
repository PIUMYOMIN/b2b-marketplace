<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductSlugAlias;
use App\Models\Category;
use App\Models\ProductReview;
use App\Models\Discount;
use App\Http\Resources\ProductResource;
use App\Http\Resources\ReviewResource;
use App\Http\Requests\Product\StoreProductRequest;
use App\Http\Requests\Product\UpdateProductRequest;
use App\Http\Resources\ProductListResource;
use App\Services\ImageOptimizationService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Str;
use App\Models\SubscriptionPlan;
use App\Notifications\ProductLimitWarning;
use App\Services\SellerProductLimit;
use App\Services\SellerProductLimitService;
use App\Support\ProductAccess;

class ProductController extends Controller
{
    /**
     * Display a listing of products with optional filters
     */
    public function indexPublic(Request $request): JsonResponse
    {
        $featuredPerPage = (int) $request->get('per_page', 20);

        if ($this->isFeaturedProductsCacheableRequest($request)) {
            $payload = Cache::remember("featured_products:{$featuredPerPage}", 120, function () use ($featuredPerPage) {
                $products = Product::approved()
                    ->with([
                        'seller.sellerProfile',
                        'category',
                        'wholesaleTiers' => fn($q) => $q->where('is_active', true)->orderBy('min_qty'),
                    ])
                    ->withListAggregates()
                    ->where('is_featured', true)
                    ->orderByDesc('listed_at')
                    ->paginate($featuredPerPage);

                return [
                    'success' => true,
                    'data'    => ProductListResource::collection($products)->resolve(),
                    'meta'    => [
                        'current_page' => $products->currentPage(),
                        'last_page'    => $products->lastPage(),
                        'total'        => $products->total(),
                        'per_page'     => $products->perPage(),
                    ],
                ];
            });

            return response()->json($payload)->header(
                'Cache-Control',
                'no-store, no-cache, must-revalidate'
            );
        }

        $query = Product::publiclyVisible()
            ->with([
                'seller.sellerProfile',
                'category',
                'wholesaleTiers' => fn($q) => $q->where('is_active', true)->orderBy('min_qty'),
            ])
            ->withListAggregates()
            ->orderByApprovalPriority();
 
        // ── Filters ──────────────────────────────────────────────────────────
        // Accept both 'category_id' (legacy) and 'category' (frontend param)
        $categoryId = $request->filled('category_id') ? $request->category_id : $request->category;
        if ($categoryId) {
            $categoryIds = $this->resolveCategoryTreeIds((int) $categoryId);
            $query->whereIn('category_id', $categoryIds);
        }
 
        if ($request->filled('product_type')) {
            $query->where('product_type', $request->product_type);
        }
 
        if ($request->filled('min_price')) {
            $query->where('price', '>=', $request->min_price);
        }
 
        if ($request->filled('max_price')) {
            $query->where('price', '<=', $request->max_price);
        }
 
        if ($request->boolean('in_stock')) {
            $query->where(function ($q) {
                $q->whereHas('activeVariants', fn($vq) => $vq->where('quantity', '>', 0))
                  ->orWhere(function ($simple) {
                      $simple->whereDoesntHave('variants')
                          ->where('quantity', '>', 0);
                  });
            });
        }
 
        if ($request->boolean('featured') || $request->boolean('is_featured')) {
            $query->where('is_featured', true);
        }
 
        if ($request->boolean('on_sale')) {
            $query->where('is_on_sale', true);
        }
 
        // ── Search ───────────────────────────────────────────────────────────
        // Accept both 'search' (frontend param) and 'q' (legacy param)
        $searchTerm = $this->normalizeSearchTerm(
            $request->filled('search') ? $request->search : $request->q
        );
        if ($searchTerm) {
            $this->applyPublicProductSearch($query, $searchTerm);
        }

        // ── Sorting ───────────────────────────────────────────────────────────
        // Accept sort_by/sort_order (frontend) or legacy 'sort' param
        $sortKey = 'newest';
        if ($request->filled('sort_by')) {
            $sortBy    = $request->sort_by;
            $sortOrder = $request->get('sort_order', 'desc');
            // Map frontend sort_by/sort_order to internal sort key
            if ($sortBy === 'price') {
                $sortKey = $sortOrder === 'asc' ? 'price_asc' : 'price_desc';
            } elseif ($sortBy === 'average_rating') {
                $sortKey = 'rating';
            } elseif ($sortBy === 'sales') {
                $sortKey = 'popular';
            } else {
                // created_at or any other column — honour the sort_order
                $query->orderBy($sortBy, $sortOrder);
                $sortKey = null; // handled above
            }
        } else {
            $sortKey = $request->get('sort', 'newest');
        }

        if ($sortKey !== null) {
            match ($sortKey) {
                'price_asc'  => $query->orderBy('price', 'asc'),
                'price_desc' => $query->orderBy('price', 'desc'),
                'popular'    => $query->orderByDesc('sales'),
                'rating'     => $query->orderByDesc('average_rating'),
                default      => $query->orderByDesc('listed_at'),
            };
        }
 
        $products = $query->paginate($request->get('per_page', 24));
 
        return response()->json([
            'success' => true,
            'data'    => ProductListResource::collection($products),
            'meta'    => [
                'current_page' => $products->currentPage(),
                'last_page'    => $products->lastPage(),
                'total'        => $products->total(),
                'per_page'     => $products->perPage(),
            ],
        ]);
    }

    /**
     * Admin: List all products with filters (for admin panel)
     */
    public function adminIndex(Request $request)
    {
        if (!Auth::user()->hasRole('admin')) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
        }

        $perPage = min(50, max(1, (int) $request->input('per_page', 10)));

        $query = Product::with(['category', 'seller'])
            ->withSum('activeVariants', 'quantity');
        $this->applyAdminProductFilters($query, $request, true);

        $summaryQuery = Product::query();
        $this->applyAdminProductFilters($summaryQuery, $request, false);

        $products = $query->latest()->paginate($perPage);
        $formatted = $products->getCollection()->map(
            fn ($product) => $this->formatAdminProductListItem($product)
        );

        $statusCounts = (clone $summaryQuery)
            ->select('status', DB::raw('COUNT(*) as aggregate'))
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        return response()->json([
            'success' => true,
            'data' => $formatted,
            'meta' => [
                'current_page' => $products->currentPage(),
                'per_page' => $products->perPage(),
                'total' => $products->total(),
                'last_page' => $products->lastPage(),
                'summary' => [
                    'total' => (int) $statusCounts->sum(),
                    'pending' => (int) ($statusCounts['pending'] ?? 0),
                    'approved' => (int) ($statusCounts['approved'] ?? 0),
                    'inactive' => (clone $summaryQuery)->where('is_active', false)->count(),
                ],
            ],
        ]);
    }

    /**
     * Approve a product (admin only)
     */
    public function approve(int $id)
    {
        // Resolve by primary key, not slug — bypass getRouteKeyName()
        $product = Product::withoutGlobalScopes()->findOrFail($id);

        if (!Auth::user()?->hasRole('admin')) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
        }

        if (!in_array($product->status, ['pending', 'rejected'])) {
            return response()->json([
                'success' => false,
                'message' => 'Only pending or rejected products can be approved',
            ], 422);
        }

        $product->update([
            'status' => 'approved',
            'approved_at' => now(),
            'listed_at' => now(),
            'rejection_reason' => null,
        ]);
        $this->flushPublicCatalogCaches();

        // Regenerate the static SEO HTML for this product immediately after
        // approval so crawlers don't have to wait until the nightly 02:20 run.
        $this->dispatchSeoRegenForProduct($product);

        $product->load(['category', 'seller'])->loadSum('activeVariants', 'quantity');

        return response()->json([
            'success' => true,
            'message' => 'Product approved',
            'data' => $this->formatAdminProduct($product),
        ]);
    }


    /**
     * Reject a product (admin only)
     */
    public function reject(Request $request, $id)
    {
        $product = Product::withoutGlobalScopes()->findOrFail($id);

        if (!Auth::user()?->hasRole('admin')) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
        }

        $request->validate(['reason' => 'nullable|string|max:500']);

        if ($product->status === 'rejected') {
            return response()->json([
                'success' => false,
                'message' => 'Product is already rejected',
            ], 422);
        }

        $product->update([
            'status' => 'rejected',
            'approved_at' => null,
            'listed_at' => null,
            'rejection_reason' => $request->reason ?: null,
        ]);
        $this->flushPublicCatalogCaches();

        // Remove the stale static SEO file so a rejected product is no longer
        // served to crawlers until it is re-approved.
        $this->purgeSeoStaticForProduct($product);

        $product->load(['category', 'seller'])->loadSum('activeVariants', 'quantity');

        return response()->json([
            'success' => true,
            'message' => 'Product rejected',
            'data' => $this->formatAdminProduct($product),
        ]);
    }

    /**
     * Display the specified product with reviews
     */
    public function showPublic(string $slugOrId): JsonResponse
    {
        $product = Product::publiclyVisible()
            ->with([
                'seller.sellerProfile' => fn ($query) => $query
                    ->withAvg('reviews', 'rating')
                    ->withCount('reviews'),
                'category',
                'options.values',
                'activeVariants.optionValues.option',
                // Wholesale tiers — product-level only (variant_id IS NULL) and active only.
                // Variant-level tiers are applied by CartController per-item and must not
                // appear in the product-detail pricing table, which is scoped to simple products.
                // Returned via ProductResource::wholesale_tiers using whenLoaded().
                'wholesaleTiers' => fn($q) => $q->where('is_active', true)->whereNull('variant_id')->orderBy('min_qty'),
                // Include approved reviews for product detail UI
                'reviews' => fn ($q) => $q->where('status', 'approved')
                    ->with('buyer')
                    ->latest()
                    ->take(20),
            ])
            // Compute rating + review count from product_reviews (source of truth)
            // and override any stored/stale columns on the model.
            ->withCount([
                'reviews as review_count' => fn ($q) => $q->where('status', 'approved')
            ])
            ->withAvg([
                'reviews as average_rating' => fn ($q) => $q->where('status', 'approved')
            ], 'rating')
            ->wherePublicRouteKey($slugOrId)
            ->firstOrFail();
 
        // Increment view count (fire-and-forget)
        $product->increment('views');
 
        return response()->json([
            'success' => true,
            'data'    => new ProductResource($product),
        ]);
    }

     /**
     * Store a newly created product (seller only).
     *
     * Enforces the product-count limit defined by the seller's active
     * subscription plan before persisting the new record.
     */
    public function store(StoreProductRequest $request): JsonResponse
    {
        $seller   = $request->user();
        $sellerId = $seller->id;
 
        $limits = app(SellerProductLimitService::class);
        $quota = $limits->forSeller((int) $sellerId);
        $plan = $quota->plan
            ?? SubscriptionPlan::where('slug', 'basic')->first()
            ?? new SubscriptionPlan(['product_limit' => 40, 'name' => 'Basic', 'slug' => 'basic']);

        if (! $quota->unlimited) {
            $activeCount = $limits->productCount((int) $sellerId);

            if ($quota->hasReached($activeCount)) {
                return response()->json([
                    'success' => false,
                    'message' => "You have reached the product limit ({$quota->total}) "
                        . "for your {$quota->planName} plan. "
                        . 'Please upgrade your subscription to add more products.',
                    'error'   => 'product_limit_reached',
                    'data'    => [
                        'current_count' => $activeCount,
                        'plan_limit'    => $quota->total,
                        'plan_name'     => $quota->planName,
                        'plan_slug'     => $quota->planSlug,
                        ...$quota->toUsageArray($activeCount),
                    ],
                ], 422);
            }
        }
 
        // ── 3. Create the product ─────────────────────────────────────────
        $data = $request->validated();
        $data['moq'] = max(1, (int) ($data['moq'] ?? 1));
        $data['quantity_step'] = $data['moq'];
        if (isset($data['images']) && is_array($data['images'])) {
            $data['images'] = $this->sanitizeProductImages($data['images'], $sellerId);
        }
 
        $data['seller_id'] = $sellerId;
        $data['slug_en']   = $this->generateSlug($data['name_en']);
        $data['slug_mm']   = filled($data['name_mm'] ?? null)
            ? $this->generateSlug($data['name_mm'], 'products', 'slug_mm')
            : null;
        $data['status']    = 'pending';
        $data['listed_at'] = now();
 
        $product = Product::create($data);
        $this->flushPublicCatalogCaches();

        if (! empty($data['images'])) {
            $stableImages = $this->moveTempProductImages($data['images'], $sellerId, (int) $product->id);
            if ($stableImages !== $data['images']) {
                $product->update(['images' => $stableImages]);
                $product->refresh();
                $this->flushPublicCatalogCaches();
            }
        }

        $currentCount = $limits->productCount((int) $sellerId);
        $this->notifyProductLimitWarningIfNeeded($seller, $plan, $currentCount, $quota);
 
        return response()->json([
            'success' => true,
            'message' => __('messages.products.published_pending_review'),
            'data'    => new ProductResource($product),
        ], 201);
    }

    /**
     * Transform product images to full URLs.
     *
     * @param Product $product
     * @return Product
     */
    protected function transformProductImages($product)
    {
        if (isset($product->images)) {
            $images = is_string($product->images)
                ? json_decode($product->images, true)
                : $product->images;

            if (is_array($images)) {
                $product->images = $this->formatImages($images);
            }
        }
        return $product;
    }

    /**
     * Upload image for a new product (temporary storage)
     */
    public function uploadImage(Request $request)
    {
        if (! ProductAccess::canCreate($request->user())) {
            return response()->json([
                'success' => false,
                'message' => __('messages.products.unauthorized_update'),
            ], 403);
        }

        $validator = Validator::make($request->all(), [
            'image' => 'required|image|mimes:jpeg,png,jpg,webp|max:5120',
            'angle' => 'sometimes|string|in:front,back,side,top,default'
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors()
            ], 422);
        }

        try {
            $user  = Auth::user();
            $angle = $request->angle ?? 'default';

            $result = app(ImageOptimizationService::class)->store(
                $request->file('image'),
                'products/temp/' . $user->id,
                'product'
            );

            return response()->json([
                'success' => true,
                'data'    => [
                    'url'         => $result['path'],
                    'angle'       => $angle,
                    'is_primary'  => false,
                    'width'       => $result['width'],
                    'height'      => $result['height'],
                    'uploaded_at' => now()->toISOString(),
                ],
                'message' => 'Image uploaded successfully'
            ]);
        } catch (\Exception $e) {
            \Log::error('Image upload error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to upload image: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Display the specified product
     */
    public function show(Product $product)
    {
        $product->load(['category', 'seller'])
            ->loadCount([
                'reviews as reviews_count' => function ($query) {
                    $query->where('status', 'approved');
                }
            ])
            ->loadAvg([
                'reviews as average_rating' => function ($query) {
                    $query->where('status', 'approved');
                }
            ], 'rating');

        return response()->json([
            'success' => true,
            'data' => new ProductResource($product)
        ]);
    }

    /**
     * Get product data for editing.
     */
    public function getProductForEdit($id)
    {
        $user = Auth::user();
        $query = Product::query();

        if ($user?->hasRole('admin') !== true) {
            abort_unless(
                $user && $user->hasRole('seller') && ! $user->hasRole('buyer'),
                403
            );
            $query->where('seller_id', $user->id);
        }

        $product = $query->findOrFail($id);
        abort_unless(ProductAccess::canManage($user, $product), 403);

        $data = $product->toArray();

        $rawImages = is_string($product->images)
            ? json_decode($product->images, true) ?? []
            : ($product->images ?? []);

        if (! is_array($rawImages)) {
            $rawImages = [];
        }

        $data['images'] = array_values(array_map(function ($img) {
            $stored = is_string($img)
                ? $img
                : (is_array($img) ? ($img['path'] ?? $img['url'] ?? $img['image'] ?? '') : '');

            // Normalise to a clean relative path regardless of whether the DB
            // holds a relative path (products/…) or a legacy absolute URL.
            if ($stored && str_starts_with($stored, 'http')) {
                $relativePath = preg_replace('#^https?://[^/]+/storage/#', '', $stored);
            } else {
                $relativePath = ltrim((string) $stored, '/');
            }

            $absoluteUrl = $relativePath
                ? \Illuminate\Support\Facades\Storage::disk('public')->url($relativePath)
                : '';

            return [
                'url'        => $absoluteUrl,
                'path'       => $relativePath,
                'angle'      => is_array($img) ? ($img['angle'] ?? 'default') : 'default',
                'is_primary' => is_array($img) ? (bool) ($img['is_primary'] ?? false) : false,
            ];
        }, $rawImages));

        return response()->json([
            'success' => true,
            'data' => $data
        ])->header('Cache-Control', 'no-store, no-cache, must-revalidate');
    }

    /**
     * Update the specified product.
     */
    public function update(UpdateProductRequest $request, string $slugOrId): JsonResponse
    {
        $product = Product::where(
            fn($q) => $q->where('slug_en', $slugOrId)->orWhere('id', $slugOrId)
        )->firstOrFail();
 
        if (! ProductAccess::canManage($request->user(), $product)) {
            return response()->json(['success' => false, 'message' => __('messages.products.unauthorized_update')], 403);
        }
 
        $data = $request->validated();
        $previousSlugs = [];
        $slugChanged = false;
        if (array_key_exists('slug_en', $data) && $data['slug_en'] !== $product->slug_en) {
            $nextSlug = $data['slug_en'];
            $slugAliasInUse = ProductSlugAlias::where('slug', $nextSlug)->exists();
            $myanmarSlugInUse = Product::where('slug_mm', $nextSlug)
                ->where('id', '!=', $product->id)
                ->exists();
            $oldSlugAliasOwner = ProductSlugAlias::where('slug', $product->slug_en)
                ->where('product_id', '!=', $product->id)
                ->exists();
            $oldSlugMyanmarOwner = Product::where('slug_mm', $product->slug_en)
                ->where('id', '!=', $product->id)
                ->exists();

            if ($slugAliasInUse || $myanmarSlugInUse) {
                throw ValidationException::withMessages([
                    'slug_en' => ['This URL slug is already in use.'],
                ]);
            }
            if ($oldSlugAliasOwner || $oldSlugMyanmarOwner) {
                throw ValidationException::withMessages([
                    'slug_en' => ['The current URL cannot be changed safely because it conflicts with another product URL.'],
                ]);
            }

            $slugChanged = true;
            if ($product->slug_en) {
                $previousSlugs[] = $product->slug_en;
            }
        } else {
            unset($data['slug_en']);
        }

        if (array_intersect(
            array_keys($data),
            ['discount_type', 'discount_price', 'discount_percentage', 'discount_start', 'discount_end', 'is_on_sale']
        )) {
            $data['discount_rule_id'] = null;
        }

        if (isset($data['images']) && is_array($data['images'])) {
            $data['images'] = $this->sanitizeProductImages($data['images'], (int) $product->seller_id, (int) $product->id);
            $data['images'] = $this->moveTempProductImages($data['images'], (int) $product->seller_id, (int) $product->id);
        }

        if (array_key_exists('moq', $data)) {
            $data['moq'] = max(1, (int) ($data['moq'] ?? 1));
            $data['quantity_step'] = $data['moq'];
        }
 
        if (array_key_exists('name_mm', $data) && $data['name_mm'] !== $product->name_mm) {
            $data['slug_mm'] = filled($data['name_mm'])
                ? $this->generateSlug($data['name_mm'], 'products', 'slug_mm', $product->id)
                : null;
            if ($product->slug_mm && $product->slug_mm !== $data['slug_mm']) {
                $previousSlugs[] = $product->slug_mm;
            }
        }
 
        // Changing product_type — reset type-specific fields
        if (isset($data['product_type']) && $data['product_type'] !== $product->product_type) {
            if ($data['product_type'] !== 'digital') {
                $data['file_url'] = null;
                $data['file_type'] = null;
                $data['file_size'] = null;
            }
        }
 
        $previousSlugs = array_values(array_unique(array_filter(
            $previousSlugs,
            fn (string $slug) => $slug !== ($data['slug_en'] ?? $product->slug_en)
        )));
        $previousSlugs = array_values(array_filter(
            $previousSlugs,
            function (string $previousSlug) use ($product) {
                $slugInUse = Product::where(function ($query) use ($previousSlug) {
                    $query->where('slug_en', $previousSlug)
                        ->orWhere('slug_mm', $previousSlug);
                })
                    ->where('id', '!=', $product->id)
                    ->exists();
                $aliasOwner = ProductSlugAlias::where('slug', $previousSlug)
                    ->where('product_id', '!=', $product->id)
                    ->exists();

                return ! $slugInUse && ! $aliasOwner;
            }
        ));

        if ($previousSlugs) {
            DB::transaction(function () use ($product, $data, $previousSlugs) {
                foreach ($previousSlugs as $previousSlug) {
                    ProductSlugAlias::firstOrCreate(
                        ['slug' => $previousSlug],
                        ['product_id' => $product->id],
                    );
                }
                $product->update($data);
            });
        } else {
            $product->update($data);
        }
        $this->flushPublicCatalogCaches();
        if ($slugChanged || $previousSlugs) {
            foreach ($previousSlugs as $previousSlug) {
                $this->purgeSeoStaticForProduct((object) [
                    'slug_en' => $previousSlug,
                    'slug_mm' => null,
                ]);
            }
            $this->purgeSeoStaticForProduct((object) [
                'slug_en' => null,
                'slug_mm' => $product->slug_mm,
            ]);
            $this->dispatchSeoRegenForProduct($product->fresh());
        }
 
        return response()->json([
            'success' => true,
            'message' => __('messages.products.updated'),
            'data'    => new ProductResource($product->fresh(['options.values', 'activeVariants.optionValues.option'])),
        ]);
    }

    private function sanitizeProductImages(array $images, int $sellerId, ?int $productId = null): array
    {
        $allowedPrefixes = ["products/temp/{$sellerId}/"];
        if ($productId) {
            $allowedPrefixes[] = "products/{$productId}/";
        }

        $sanitized = [];

        foreach ($images as $index => $image) {
            if (! is_array($image)) {
                continue;
            }

            $path = $image['path'] ?? $image['url'] ?? null;
            if (! is_string($path) || $path === '') {
                continue;
            }

            if (str_starts_with($path, 'http')) {
                $path = preg_replace('#^https?://[^/]+/storage/#', '', $path);
            }

            $path = ltrim($path, '/');
            if (
                str_starts_with($path, 'http')
                || ! preg_match('/\.(jpe?g|png|webp)$/i', $path)
                || ! collect($allowedPrefixes)->contains(fn ($prefix) => str_starts_with($path, $prefix))
            ) {
                continue;
            }

            $sanitized[] = [
                'url' => $path,
                'angle' => $image['angle'] ?? 'default',
                'is_primary' => (bool) ($image['is_primary'] ?? $index === 0),
                'uploaded_at' => $image['uploaded_at'] ?? now()->toISOString(),
            ];
        }

        if (! empty($sanitized) && ! collect($sanitized)->contains(fn ($image) => $image['is_primary'])) {
            $sanitized[0]['is_primary'] = true;
        }

        return $sanitized;
    }

    private function moveTempProductImages(array $images, int $sellerId, int $productId): array
    {
        $disk = Storage::disk('public');
        $tempPrefix = "products/temp/{$sellerId}/";
        $finalPrefix = "products/{$productId}/";

        return array_map(function (array $image) use ($disk, $tempPrefix, $finalPrefix) {
            $path = $image['url'] ?? '';

            if (! is_string($path) || ! str_starts_with($path, $tempPrefix)) {
                return $image;
            }

            if (! $disk->exists($path)) {
                return $image;
            }

            $extension = pathinfo($path, PATHINFO_EXTENSION);
            $basename = pathinfo($path, PATHINFO_FILENAME);
            $target = $finalPrefix . $basename . ($extension ? ".{$extension}" : '');

            if ($disk->exists($target)) {
                $target = $finalPrefix . $basename . '-' . Str::random(8) . ($extension ? ".{$extension}" : '');
            }

            $disk->move($path, $target);

            return [
                ...$image,
                'url' => $target,
            ];
        }, $images);
    }

    /**
     * Remove the specified product
     */
    public function destroy(Product $product)
    {
        if (! ProductAccess::canManage(Auth::user(), $product)) {
            return response()->json([
                'success' => false,
                'message' => __('messages.products.unauthorized_delete')
            ], 403);
        }

        try {
            // Capture slugs before deletion so we can purge the static SEO files.
            $slugEn = $product->slug_en;
            $slugMm = $product->slug_mm;

            $product->delete();
            $this->flushPublicCatalogCaches();

            // Remove static SEO HTML so deleted products aren't served to crawlers.
            $this->purgeSeoStaticForProduct((object) ['slug_en' => $slugEn, 'slug_mm' => $slugMm]);

            return response()->json([
                'success' => true,
                'message' => __('messages.products.deleted')
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to delete product: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get categories for product form
     */
    public function getProductCategories()
    {
        try {
            $categories = Category::with('children')
                ->whereNull('parent_id')
                ->get()
                ->toArray();
            return response()->json([
                'success' => true,
                'data' => $categories
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch categories'
            ], 500);
        }
    }

    /**
     * Get products for the authenticated seller
     */
    public function myProducts(Request $request)
    {
        try {
            $user = Auth::user();

            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'User not authenticated'
                ], 401);
            }

            if (!$user->hasRole('seller')) {
                return response()->json([
                    'success' => false,
                    'message' => 'Only sellers can access this endpoint'
                ], 403);
            }

            $perPage = $request->input('per_page', 15);
            $quota = app(SellerProductLimitService::class)->forSeller((int) $user->id);
            $plan = $quota->plan
                ?? SubscriptionPlan::where('slug', 'basic')->first()
                ?? new SubscriptionPlan(['product_limit' => 40, 'name' => 'Basic', 'slug' => 'basic']);

            $products = Product::where('seller_id', $user->id)
                ->with(['category', 'seller.sellerProfile'])
                ->withCount(['reviews as reviews_count'])
                ->withAvg(['reviews as average_rating'], 'rating')
                ->withSum('activeVariants', 'quantity')
                ->latest()
                ->paginate($perPage);

            // Use ProductListResource for consistent field shape (includes
            // `in_stock` and `total_stock` from the model helpers). Append
            // seller-only fields that the management UI needs.
            $formatted = $products->getCollection()->map(function ($product) {
                $base = (new ProductListResource($product))->toArray(request());

                return array_merge($base, [
                    // Identification & status — seller-facing fields
                    'sku'              => $product->sku,
                    'brand'            => $product->brand,
                    'model'            => $product->model,
                    'condition'        => $product->condition,
                    'status'           => $product->status,
                    'rejection_reason' => $product->rejection_reason,
                    'is_new'           => (bool) $product->is_new,
                    'description_en'   => $product->description_en,
                    'description_mm'   => $product->description_mm,
                    'specifications'   => $product->specifications,
                    // Discount detail
                    'discount_type'        => $product->discount_type,
                    'discount_percentage'  => $product->discount_percentage ? (float) $product->discount_percentage : null,
                    'discount_start'       => $product->discount_start,
                    'discount_end'         => $product->discount_end,
                    'compare_at_price'     => $product->compare_at_price ? (float) $product->compare_at_price : null,
                    // Stock — sum of all active variant quantities (null for non-physical)
                    'total_stock'      => $product->totalStock(),
                    // Timestamps
                    'created_at'       => $product->created_at?->toISOString(),
                    'updated_at'       => $product->updated_at?->toISOString(),
                    'listed_at'        => $product->listed_at?->toISOString(),
                ]);
            });

            return response()->json([
                'success' => true,
                'data' => $formatted,
                'meta' => [
                    'current_page' => $products->currentPage(),
                    'per_page'     => $products->perPage(),
                    'total'        => $products->total(),
                    'last_page'    => $products->lastPage(),
                    'subscription_usage' => $quota->toUsageArray((int) $products->total()),
                ]
            ]);
        } catch (\Exception $e) {
            \Log::error('My Products Error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch products: ' . $e->getMessage()
            ], 500);
        }
    }

    private function notifyProductLimitWarningIfNeeded(
        $seller,
        SubscriptionPlan $plan,
        int $currentCount,
        ?SellerProductLimit $quota = null,
    ): void {
        $planSlug = $quota?->planSlug ?? $plan->slug;
        $limit = $quota?->unlimited ? -1 : ($quota->total ?? $plan->product_limit);
        if ($limit === -1 || $currentCount !== $limit - 1) {
            return;
        }

        $alreadyNotified = $seller->notifications()
            ->where('type', ProductLimitWarning::class)
            ->where('data->plan_slug', $planSlug)
            ->where('data->current_count', $currentCount)
            ->exists();

        if ($alreadyNotified) {
            return;
        }

        try {
            $seller->notify(new ProductLimitWarning($currentCount, $plan, $limit));
        } catch (\Throwable $e) {
            \Log::warning('Product limit warning notification failed: ' . $e->getMessage(), [
                'seller_id' => $seller->id,
                'current_count' => $currentCount,
                'plan_slug' => $planSlug,
            ]);
        }
    }

    /**
     * Search products
     */
    public function searchPublic(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'query' => 'required|string|min:2',
            'per_page' => 'sometimes|integer|min:1|max:100'
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors()
            ], 422);
        }

        $perPage = $request->input('per_page', 15);

        $query = Product::with(['category', 'seller'])
            ->withCount([
                'reviews as reviews_count' => function ($query) {
                    $query->where('status', 'approved');
                }
            ])
            ->withAvg([
                'reviews as average_rating' => function ($query) {
                    $query->where('status', 'approved');
                }
            ], 'rating')
            // Public search: active listings awaiting or past admin approval.
            ->publiclyVisible()
            ->orderByApprovalPriority();

        if ($request->has('query')) {
            $searchTerm = $this->normalizeSearchTerm($request->input('query'));
            if ($searchTerm) {
                $this->applyPublicProductSearch($query, $searchTerm);
            }
        }

        $products = $query->latest()->paginate($perPage);

        $formattedProducts = $products->getCollection()->map(function ($product) {
            return [
                'id' => $product->id,
                'name_en' => $product->name_en,
                'name_mm' => $product->name_mm,
                'description_en' => $product->description_en,
                'description_mm' => $product->description_mm,
                'price' => (float) $product->price,
                'quantity' => $product->quantity,
                'category_id' => $product->category_id,
                'seller_id' => $product->seller_id,
                'average_rating' => (float) $product->average_rating,
                'review_count' => $product->reviews_count,
                'specifications' => $product->specifications,
                'images' => $this->formatImages($product->images),
                'is_active' => $product->is_active,
                'created_at' => $product->created_at,
                'updated_at' => $product->updated_at,
                'category' => $product->category,
                'seller' => $product->seller,
            ];
        });

        return response()->json([
            'success' => true,
            'data' => $formattedProducts,
            'meta' => [
                'current_page' => $products->currentPage(),
                'per_page' => $products->perPage(),
                'total' => $products->total(),
                'last_page' => $products->lastPage(),
            ]
        ]);
    }

    /**
     * Get products by category
     */
    public function categoryProducts(Request $request, int $categoryId): JsonResponse
    {
        $request->merge(['category_id' => $categoryId]);
        return $this->indexPublic($request);
    }

    /**
     * Get products by seller
     */
    public function sellerProducts($sellerId)
    {
        $products = Product::where('seller_id', $sellerId)
            ->with(['category', 'seller'])
            ->withCount(['reviews as reviews_count'])
            ->withAvg(['reviews as average_rating'], 'rating')
            ->latest()
            ->paginate(10);

        // ✅ Transform images for all products
        if ($products->count() > 0) {
            $products->getCollection()->transform(function ($product) {
                return $this->transformProductImages($product);
            });
        }

        return response()->json([
            'success' => true,
            'data' => ProductResource::collection($products),
            'meta' => [
                'current_page' => $products->currentPage(),
                'per_page' => $products->perPage(),
                'total' => $products->total(),
            ]
        ]);
    }



    /**
     * Get average rating for a product
     */
    public function averageRating(Product $product)
    {
        $averageRating = $product->reviews()
            ->where('status', 'approved')
            ->avg('rating');

        return response()->json([
            'success' => true,
            'data' => [
                'average_rating' => number_format($averageRating, 2)
            ]
        ]);
    }

    /**
     * Get review count for a product
     */
    public function reviewCount(Product $product)
    {
        $reviewCount = $product->reviews()
            ->where('status', 'approved')
            ->count();

        return response()->json([
            'success' => true,
            'data' => [
                'review_count' => $reviewCount
            ]
        ]);
    }

    /**
     * Get latest reviews for a product
     */
    public function latestReviews(Product $product)
    {
        $latestReviews = $product->reviews()
            ->where('status', 'approved')
            ->with('buyer')
            ->latest()
            ->take(5)
            ->get();

        return response()->json([
            'success' => true,
            'data' => ReviewResource::collection($latestReviews)
        ]);
    }

    /**
     * Get top reviews for a product
     */
    public function topReviews(Product $product)
    {
        $topReviews = $product->reviews()
            ->where('status', 'approved')
            ->with('buyer')
            ->orderBy('rating', 'desc')
            ->take(5)
            ->get();

        return response()->json([
            'success' => true,
            'data' => ReviewResource::collection($topReviews)
        ]);
    }

    /**
     * Get recent reviews for a product
     */
    public function recentReviews(Product $product)
    {
        $recentReviews = $product->reviews()
            ->where('status', 'approved')
            ->with('buyer')
            ->latest()
            ->take(5)
            ->get();

        return response()->json([
            'success' => true,
            'data' => ReviewResource::collection($recentReviews)
        ]);
    }

    /**
     * Get most helpful reviews for a product
     */
    public function mostHelpfulReviews(Product $product)
    {
        $mostHelpfulReviews = $product->reviews()
            ->where('status', 'approved')
            ->with('buyer')
            ->orderBy('helpful_count', 'desc')
            ->take(5)
            ->get();

        return response()->json([
            'success' => true,
            'data' => ReviewResource::collection($mostHelpfulReviews)
        ]);
    }

    public function toggleStatus(Request $request, $id)
    {
        // FIX: same slug-binding issue as approve() and reject().
        // Product::getRouteKeyName() returns 'slug_en', so implicit binding would
        // look up by slug. Admin sends numeric IDs — resolve by primary key directly.
        $product = Product::withoutGlobalScopes()->findOrFail($id);

        if (! ProductAccess::canManage(Auth::user(), $product)) {
            return response()->json([
                'success' => false,
                'message' => __('messages.products.unauthorized_update'),
            ], 403);
        }

        $nextStatus = $request->has('is_active')
            ? $request->boolean('is_active')
            : !$product->is_active;

        $product->update(['is_active' => $nextStatus]);
        $this->flushPublicCatalogCaches();

        return response()->json([
            'success' => true,
            'message' => 'Product status updated',
            'is_active' => $product->is_active,
        ]);
    }

    public function toggleFeatured(Request $request, $id)
    {
        $product = Product::withoutGlobalScopes()->findOrFail($id);

        $user = Auth::user();
        $isAdmin = $user && method_exists($user, 'hasRole') && $user->hasRole('admin');

        if (! $isAdmin) {
            return response()->json([
                'success' => false,
                'message' => __('messages.products.unauthorized_update'),
            ], 403);
        }

        $request->validate([
            'is_featured' => ['required', 'boolean'],
        ]);

        $nextFeatured = $request->boolean('is_featured');

        $product->update(['is_featured' => $nextFeatured]);
        $this->flushPublicCatalogCaches();

        return response()->json([
            'success' => true,
            'message' => $nextFeatured ? 'Product marked as featured' : 'Product removed from featured',
            'is_featured' => (bool) $product->is_featured,
        ]);
    }

    protected function applyAdminProductFilters($query, Request $request, bool $includeStatusFilters): void
    {
        if ($includeStatusFilters && $request->filled('status') && $request->status !== 'all') {
            $query->where('status', $request->status);
        }
        if ($request->filled('seller_id')) {
            $query->where('seller_id', $request->seller_id);
        }
        if ($includeStatusFilters && $request->has('is_active') && $request->input('is_active') !== '' && $request->input('is_active') !== 'all') {
            $query->where('is_active', $request->boolean('is_active'));
        }
        if ($request->filled('category_id') && $request->category_id !== 'all') {
            $query->where('category_id', $request->category_id);
        }
        if ($request->filled('search')) {
            $term = '%' . trim((string) $request->search) . '%';
            $query->where(function ($q) use ($term) {
                $q->where('name_en', 'like', $term)
                    ->orWhere('name_mm', 'like', $term)
                    ->orWhere('sku', 'like', $term);
            });
        }
    }

    protected function formatAdminProductListItem(Product $product): array
    {
        $primary = $this->formatPrimaryAdminImage($product->images);

        return [
            'id' => $product->id,
            'name_en' => $product->name_en,
            'name_mm' => $product->name_mm,
            'sku' => $product->sku,
            'moq' => $product->moq,
            'min_order' => $product->moq,
            'min_order_unit' => $product->min_order_unit,
            'price' => (float) $product->price,
            'selling_price' => $product->getSellingPrice(),
            'effective_discount_pct' => $product->getEffectiveDiscountPercentage(),
            'is_currently_on_sale' => $product->isCurrentlyOnSale(),
            'total_stock' => $product->totalStock(),
            'product_type' => $product->product_type,
            'status' => $product->status,
            'discount_price' => $product->discount_price ? (float) $product->discount_price : null,
            'discount_percentage' => $product->discount_percentage ? (float) $product->discount_percentage : null,
            'is_new' => (bool) $product->is_new,
            'is_on_sale' => (bool) $product->is_on_sale,
            'is_featured' => (bool) $product->is_featured,
            'discount_start' => $product->discount_start,
            'discount_end' => $product->discount_end,
            'is_active' => (bool) $product->is_active,
            'approved_at' => $product->approved_at,
            'rejection_reason' => $product->rejection_reason,
            'category' => $product->category ? [
                'id' => $product->category->id,
                'name_en' => $product->category->name_en,
            ] : null,
            'seller' => $product->seller ? [
                'id' => $product->seller->id,
                'name' => $product->seller->name,
            ] : null,
            'image' => $primary[0]['url'] ?? null,
            'images' => $primary,
            'created_at' => $product->created_at?->toISOString(),
            'updated_at' => $product->updated_at?->toISOString(),
        ];
    }

    protected function formatPrimaryAdminImage($images): array
    {
        if (empty($images)) {
            return [];
        }

        if (is_string($images)) {
            return $this->formatImages($images);
        }

        if (! is_array($images)) {
            return [];
        }

        $first = $images[0] ?? null;

        return $first === null ? [] : $this->formatImages([$first]);
    }

    protected function formatAdminProduct(Product $product): array
    {
        return [
            'id' => $product->id,
            'name_en' => $product->name_en,
            'name_mm' => $product->name_mm,
            'sku' => $product->sku,
            'moq' => $product->moq,
            'min_order' => $product->moq,
            'min_order_unit' => $product->min_order_unit,
            'price' => (float) $product->price,
            'selling_price' => $product->getSellingPrice(),
            'effective_discount_pct' => $product->getEffectiveDiscountPercentage(),
            'is_currently_on_sale' => $product->isCurrentlyOnSale(),
            'total_stock' => $product->totalStock(),
            'product_type' => $product->product_type,
            'status' => $product->status,
            'discount_price' => $product->discount_price ? (float) $product->discount_price : null,
            'discount_percentage' => $product->discount_percentage ? (float) $product->discount_percentage : null,
            'is_new' => (bool) $product->is_new,
            'is_on_sale' => (bool) $product->is_on_sale,
            'is_featured' => (bool) $product->is_featured,
            'discount_start' => $product->discount_start,
            'discount_end' => $product->discount_end,
            'is_active' => (bool) $product->is_active,
            'approved_at' => $product->approved_at,
            'rejection_reason' => $product->rejection_reason,
            'category' => $product->category ? [
                'id' => $product->category->id,
                'name_en' => $product->category->name_en,
            ] : null,
            'seller' => $product->seller ? [
                'id' => $product->seller->id,
                'name' => $product->seller->name,
            ] : null,
            'description_en' => $product->description_en,
            'description_mm' => $product->description_mm,
            'images'     => $this->formatImages($product->images),
            'created_at' => $product->created_at?->toISOString(),
            'updated_at' => $product->updated_at?->toISOString(),
        ];
    }

    protected function normalizeSearchTerm(?string $term): string
    {
        return trim((string) $term);
    }

    protected function isFeaturedProductsCacheableRequest(Request $request): bool
    {
        if (! ($request->boolean('featured') || $request->boolean('is_featured'))) {
            return false;
        }

        if (! in_array((int) $request->get('per_page', 20), [20, 80], true) || (int) $request->get('page', 1) !== 1) {
            return false;
        }

        foreach ([
            'category',
            'category_id',
            'product_type',
            'min_price',
            'max_price',
            'in_stock',
            'on_sale',
            'search',
            'q',
            'sort',
            'sort_by',
            'sort_order',
        ] as $filter) {
            if ($request->filled($filter) || $request->boolean($filter)) {
                return false;
            }
        }

        return true;
    }

    protected function flushPublicCatalogCaches(): void
    {
        Cache::forget('categories_tree');
        Cache::forget('categories_tree_v2');
        Cache::forget('featured_products');
        Cache::forget('featured_products:20');
        Cache::forget('featured_products:80');
    }

    protected function applyPublicProductSearch($query, string $searchTerm): void
    {
        $query->where(function ($q) use ($searchTerm) {
            if (preg_match('/[\x{1000}-\x{109F}\x{A9E0}-\x{A9FF}\x{AA60}-\x{AA7F}]/u', $searchTerm) === 1) {
                $likeTerm = '%' . $searchTerm . '%';

                $q->where('name_mm', 'like', $likeTerm)
                    ->orWhere('description_mm', 'like', $likeTerm);

                return;
            }

            $q->whereFullText(['name_en', 'description_en'], $searchTerm)
                ->orWhereFullText(['name_mm', 'description_mm'], $searchTerm);
        });
    }

    protected function resolveCategoryTreeIds(int $categoryId): array
    {
        $category = Category::find($categoryId);

        if (!$category) {
            return [$categoryId];
        }

        return $category->getDescendantIds()
            ->push($categoryId)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Show a single product for admin review/preview (bypasses approved() scope)
     */
    public function adminShow(int $id): JsonResponse
    {
        if (!Auth::user()?->hasRole('admin')) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
        }

        $product = Product::withoutGlobalScopes()
            ->with(['category', 'seller', 'options.values', 'activeVariants.optionValues.option'])
            ->withSum('activeVariants', 'quantity')
            ->findOrFail($id);

        return response()->json([
            'success' => true,
            'data'    => $this->formatAdminProduct($product),
        ]);
    }

    protected function formatImages($images)
    {
        if (empty($images)) {
            return [];
        }

        if (is_string($images)) {
            try {
                $images = json_decode($images, true);
            } catch (\Exception $e) {
                // If it's not valid JSON, treat it as a single image URL
                return [
                    [
                        'url' => Storage::disk('public')->exists($images) ?
                            Storage::disk('public')->url($images) : $images,
                        'angle' => 'default',
                        'is_primary' => true
                    ]
                ];
            }
        }

        $formattedImages = [];
        foreach ($images as $index => $image) {
            if (is_string($image)) {
                $formattedImages[] = [
                    'url' => Storage::disk('public')->exists($image) ?
                        Storage::disk('public')->url($image) : $image,
                    'angle' => 'default',
                    'is_primary' => $index === 0
                ];
            } else {
                $url = $image['url'] ?? $image['path'] ?? '';
                $formattedImages[] = [
                    'url' => Storage::disk('public')->exists($url) ?
                        Storage::disk('public')->url($url) : $url,
                    'angle' => $image['angle'] ?? 'default',
                    'is_primary' => $image['is_primary'] ?? ($index === 0)
                ];
            }
        }

        return $formattedImages;
    }

    /**
     * Upload image to an existing product
     */
    public function uploadImageToProduct(Request $request, Product $product)
    {
        if (! ProductAccess::canManage(Auth::user(), $product)) {
            return response()->json([
                'success' => false,
                'message' => __('messages.products.unauthorized_update')
            ], 403);
        }

        $request->validate([
            'image' => 'required|image|mimes:jpeg,png,jpg,webp|max:5120',
            'angle' => 'sometimes|string|in:front,back,side,top,default'
        ]);

        try {
            $angle = $request->angle ?? 'default';

            // Store optimized image in product-specific directory.
            $result = app(ImageOptimizationService::class)->store(
                $request->file('image'),
                'products/' . $product->id,
                'product'
            );

            // Get current images
            $images = $product->images ?? [];
            if (!is_array($images)) {
                $images = json_decode($images, true) ?? [];
            }

            // Add new image (not primary by default)
            $newImage = [
                'url' => $result['path'],
                'angle' => $angle,
                'is_primary' => empty($images), // Set as primary if no images exist
                'width' => $result['width'],
                'height' => $result['height'],
                'size_bytes' => $result['size_bytes'],
                'uploaded_at' => now()->toISOString()
            ];

            $images[] = $newImage;

            // Update product with new images array
            $product->update(['images' => $images]);
            $this->flushPublicCatalogCaches();

            return response()->json([
                'success' => true,
                'data' => $newImage,
                'message' => 'Image uploaded successfully'
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to upload image: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Delete an image from a product
     */
    public function deleteImage(Product $product, $imageIndex)
    {
        if (! ProductAccess::canManage(Auth::user(), $product)) {
            return response()->json([
                'success' => false,
                'message' => __('messages.products.unauthorized_update')
            ], 403);
        }

        try {
            $images = $product->images ?? [];
            if (!is_array($images)) {
                $images = json_decode($images, true) ?? [];
            }

            // Check if index exists
            if (!isset($images[$imageIndex])) {
                return response()->json([
                    'success' => false,
                    'message' => 'Image not found'
                ], 404);
            }

            $imageToDelete = $images[$imageIndex];

            // Delete the physical file
            if (Storage::disk('public')->exists($imageToDelete['url'])) {
                Storage::disk('public')->delete($imageToDelete['url']);
            }

            // Remove from array
            array_splice($images, $imageIndex, 1);

            // If we deleted the primary image and there are other images, set a new primary
            if ($imageToDelete['is_primary'] && count($images) > 0) {
                $images[0]['is_primary'] = true;
            }

            // Update product
            $product->update(['images' => $images]);
            $this->flushPublicCatalogCaches();

            return response()->json([
                'success' => true,
                'message' => 'Image deleted successfully'
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to delete image: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Set an image as primary
     */
    public function setPrimaryImage(Product $product, $imageIndex)
    {
        if (! ProductAccess::canManage(Auth::user(), $product)) {
            return response()->json([
                'success' => false,
                'message' => __('messages.products.unauthorized_update')
            ], 403);
        }

        try {
            $images = $product->images ?? [];
            if (!is_array($images)) {
                $images = json_decode($images, true) ?? [];
            }

            // Check if index exists
            if (!isset($images[$imageIndex])) {
                return response()->json([
                    'success' => false,
                    'message' => 'Image not found'
                ], 404);
            }

            // Update all images - set the specified one as primary, others as not primary
            foreach ($images as $index => &$image) {
                $image['is_primary'] = ($index == $imageIndex);
            }

            // Update product
            $product->update(['images' => $images]);
            $this->flushPublicCatalogCaches();

            return response()->json([
                'success' => true,
                'message' => 'Primary image updated successfully'
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to set primary image: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Apply or update product discount
     */
    public function applyProductDiscount(Request $request, $id)
    {
        // Find the product by ID
        $product = Product::find($id);
        if (!$product) {
            return response()->json([
                'success' => false,
                'message' => __('messages.products.not_found')
            ], 404);
        }

        // FIX: was checking hasRole('seller') as the fallback, which allowed any
        // seller to apply discounts to other sellers' products. Should check
        // ownership first, then allow admins as the override.
        if (! ProductAccess::canManage(Auth::user(), $product)) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized to apply discount to this product'
            ], 403);
        }

        $validator = Validator::make($request->all(), [
            'discount_type' => 'required|in:percentage,fixed,none',
            'discount_value' => [
                'required_if:discount_type,percentage,fixed',
                'numeric',
                'min:0',
                $request->discount_type === 'percentage' ? 'max:100' : 'nullable',
            ],
            'discount_start' => 'nullable|date',
            'discount_end' => 'nullable|date|after_or_equal:discount_start',
            'compare_at_price' => 'nullable|numeric|min:0',
            'sale_badge' => 'nullable|string|max:50',
            'sale_quantity' => 'nullable|integer|min:1',
            'is_on_sale' => 'boolean'
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors()
            ], 422);
        }

        try {
            $updateData = [
                'is_on_sale' => $request->get('is_on_sale', true),
                'discount_type' => $request->discount_type,
                'discount_rule_id' => null,
                'discount_start' => $request->discount_start,
                'discount_end' => $request->discount_end,
                'compare_at_price' => $request->compare_at_price,
                'sale_badge' => $request->sale_badge,
                'sale_quantity' => $request->sale_quantity,
                'sale_sold' => 0 // Reset sold count when updating sale
            ];

            if ($request->discount_type === 'percentage') {
                $updateData['discount_percentage'] = $request->discount_value;
                $updateData['discount_price'] = null;
            } elseif ($request->discount_type === 'fixed') {
                $updateData['discount_price'] = $request->discount_value;
                $updateData['discount_percentage'] = null;
            } else {
                $updateData['discount_price'] = null;
                $updateData['discount_percentage'] = null;
                $updateData['discount_type'] = 'none';
                $updateData['is_on_sale'] = false;
            }

            $product->update($updateData);
            $this->flushPublicCatalogCaches();

            return response()->json([
                'success' => true,
                'data' => new ProductResource($product->fresh()),
                'message' => 'Product discount updated successfully'
            ]);
        } catch (\Exception $e) {
            \Log::error('Product discount error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to apply discount: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Remove discount from product
     */
    public function removeDiscount($id)
    {
        $product = Product::find($id);
        if (!$product) {
            return response()->json([
                'success' => false,
                'message' => __('messages.products.not_found')
            ], 404);
        }
        // Authorization check - only seller or admin can update
        if (! ProductAccess::canManage(Auth::user(), $product)) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized to remove discount from this product'
            ], 403);
        }

        try {
            $product->update([
                'discount_price' => null,
                'discount_percentage' => null,
                'discount_type' => 'none',
                'discount_rule_id' => null,
                'discount_start' => null,
                'discount_end' => null,
                'compare_at_price' => null,
                'sale_badge' => null,
                'sale_quantity' => null,
                'sale_sold' => 0,
                'is_on_sale' => false
            ]);
            $this->flushPublicCatalogCaches();

            return response()->json([
                'success' => true,
                'message' => 'Discount removed from product successfully'
            ]);
        } catch (\Exception $e) {
            \Log::error('Remove discount error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to remove discount: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get active discounts for a product
     */
    public function productDiscounts($id)
    {
        $product = Product::findOrFail($id);
        $discounts = Discount::where('is_active', true)
            ->where('starts_at', '<=', now())
            ->where('expires_at', '>=', now())
            ->where(function ($query) use ($product) {
                $query->where('applicable_to', 'all_products')
                    ->orWhereJsonContains('applicable_product_ids', $product->id)
                    ->orWhereJsonContains('applicable_category_ids', $product->category_id)
                    ->orWhereJsonContains('applicable_seller_ids', $product->seller_id);
            })
            ->with('creator')
            ->get()
            ->filter(fn (Discount $discount) => $discount->isOwnedByProductSeller($product))
            ->values();

        return response()->json([
            'success' => true,
            'data' => $discounts
        ]);
    }

    /**
     * Dispatch an after-response job to regenerate the static SEO HTML for a
     * single product in both languages. Runs via seo:generate-static so the
     * logic stays in one place and the HTTP response is not delayed.
     */
    private function dispatchSeoRegenForProduct($product): void
    {
        $slug = $product->slug_en ?? $product->slug_mm;
        if (! $slug) {
            return;
        }

        dispatch(function () use ($slug) {
            \Artisan::call('seo:generate-static', [
                '--type' => 'products',
                '--slug' => $slug,
            ]);
        })->afterResponse();
    }

    /**
     * Delete the static SEO HTML files for a product so rejected or deleted
     * products are no longer served to crawlers.
     */
    private function purgeSeoStaticForProduct($product): void
    {
        $output = rtrim(
            env('SEO_STATIC_OUTPUT_PATH', public_path('seo-static')),
            DIRECTORY_SEPARATOR
        );

        $slugs = array_filter([$product->slug_en ?? null, $product->slug_mm ?? null]);

        foreach ($slugs as $slug) {
            foreach (['en', 'my'] as $locale) {
                $path = $output
                    . DIRECTORY_SEPARATOR . $locale
                    . DIRECTORY_SEPARATOR . 'products'
                    . DIRECTORY_SEPARATOR . $slug
                    . DIRECTORY_SEPARATOR . 'index.html';

                if (\Illuminate\Support\Facades\File::exists($path)) {
                    \Illuminate\Support\Facades\File::delete($path);
                }
            }
        }
    }

    /**
     * Generate a unique slug for the given text
     */
    private function generateSlug(
        string $text,
        string $table = 'products',
        string $column = 'slug_en',
        ?int $excludeId = null
        ): string {
        $base = Str::slug($text);
        if ($base === '') {
            $ascii = trim((string) preg_replace('/[^A-Za-z0-9]+/u', '-', $text), '-');
            $base = Str::lower($ascii);
        }
        // Burmese-only names have no Latin letters; keep a stable ASCII URL for sitemap/SEO.
        if ($base === '') {
            $base = 'p-' . substr(sha1($text), 0, 10);
        }
        if ($table === 'products' && $column === 'slug_en' && ctype_digit($base)) {
            $base = 'product-' . $base;
        }

        $slug = $base;
        $i    = 1;

        while ($this->slugExists($slug, $table, $column, $excludeId)) {
            $slug = "{$base}-{$i}";
            $i++;
        }

        return $slug;
    }

    private function slugExists(
        string $slug,
        string $table,
        string $column,
        ?int $excludeId
    ): bool {
        $query = DB::table($table)
            ->where($column, $slug)
            ->when($excludeId, fn ($query) => $query->where('id', '!=', $excludeId));

        if ($table !== 'products') {
            return $query->exists();
        }

        $otherSlugColumn = $column === 'slug_en' ? 'slug_mm' : 'slug_en';
        $productSlugExists = DB::table('products')
            ->where(fn ($query) => $query
                ->where($column, $slug)
                ->orWhere($otherSlugColumn, $slug))
            ->when($excludeId, fn ($query) => $query->where('id', '!=', $excludeId))
            ->exists();

        return $productSlugExists
            || ProductSlugAlias::where('slug', $slug)->exists();
    }
}