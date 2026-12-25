<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\CommissionRuleController;
use App\Http\Controllers\Api\NewsletterController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\PasswordResetController;
use App\Http\Controllers\Api\VerificationController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\ProductController;
use App\Http\Controllers\Api\ContactMessageController;
use App\Http\Controllers\Api\ConversationController;
use App\Http\Controllers\Api\RealtimeController;
use App\Http\Controllers\Api\CategoryController;
use App\Http\Controllers\Api\OrderController;
use App\Http\Controllers\Api\PaymentController;
use App\Http\Controllers\Api\ProductReviewController;
use App\Http\Controllers\Api\SellerReviewController;
use App\Http\Controllers\Api\WishlistController;
use App\Http\Controllers\Api\SellerController;
use App\Http\Controllers\Api\DeliveryController;
use App\Http\Controllers\Api\DeliveryAreaController;
use App\Http\Controllers\Api\CartController;
use App\Http\Controllers\Api\FollowController;
use App\Http\Controllers\Api\BusinessTypeController;
use App\Http\Controllers\Api\DiscountController;
use App\Http\Controllers\Api\CouponController;
use App\Http\Controllers\Api\OrderTrackingController;
use App\Http\Controllers\Api\RevenueExportController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\PushTokenController;
use App\Http\Controllers\Api\AnnouncementController;
use App\Http\Controllers\Api\BulkImportController;
use App\Http\Controllers\Api\LocalDealController;
use App\Http\Controllers\Api\WalletController;
use App\Http\Controllers\Api\ReferralController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\RfqController;
use App\Http\Controllers\Api\SellerExportController;
use App\Http\Controllers\Api\ProductOptionController;
use App\Http\Controllers\Api\ProductVariantController;
use App\Http\Controllers\Api\WholesaleTierController;
use App\Http\Controllers\Api\PaymentSettingController;
use App\Http\Controllers\Api\SubscriptionController;
use App\Http\Controllers\Api\BlogPostController;
use Laravel\Socialite\Facades\Socialite;


/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
*/

Route::group([
    'prefix' => 'v1',
    'middleware' => 'api'
], function () {

    // --------------------
    // Authentication
    // --------------------
    Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:register');
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');

    Route::prefix('auth')->group(function () {
        Route::post('/refresh-token', [AuthController::class, 'refreshToken']);

        Route::middleware('auth:sanctum')->group(function () {
            Route::get('/me', [AuthController::class, 'me']);
            Route::post('/logout', [AuthController::class, 'logout']);
        });
    });

    Route::prefix('email')->group(function () {
        Route::get('/verify/{id}/{hash}', [VerificationController::class, 'verify'])
            ->name('verification.verify')
            ->withoutMiddleware(['auth', 'auth:sanctum', 'verified']);
        Route::post('/resend', [VerificationController::class, 'resend'])->middleware('auth:sanctum');
        Route::post('/verify-code', [VerificationController::class, 'verifyCode'])->middleware('auth:sanctum');
    });

    // Password Reset
    Route::post('/forgot-password', [PasswordResetController::class, 'sendResetLink'])->middleware('throttle:password-reset')->name('password.reset');
    Route::post('/reset-password', [PasswordResetController::class, 'reset'])->middleware('throttle:password-reset');

    //Contact
    Route::post('/contact', [ContactMessageController::class, 'submit'])->middleware('throttle:3,1');

    // ── Reports / Support Tickets (guest-allowed for safety/fraud) ──────────
    Route::post('/reports', [ReportController::class, 'store'])->middleware('throttle:5,10');

    // Newsletter (public)
    Route::post('/newsletter/subscribe', [NewsletterController::class, 'subscribe'])->middleware('throttle:5,1');
    Route::get('/newsletter/confirm', [NewsletterController::class, 'confirm']);
    Route::match(['get', 'post'], '/newsletter/unsubscribe', [NewsletterController::class, 'unsubscribe']);

    // Referral validation (public for register page)
    Route::post('/referral/validate', [ReferralController::class, 'validate']);

    // Announcements (public — visible to all visitors)
    Route::get('/announcements', [AnnouncementController::class, 'index']);
    Route::post('/guest-push-tokens', [PushTokenController::class, 'storeGuest'])->middleware('throttle:10,1');

    // Active seller coupons for the storefront Local Deals page
    Route::get('/local-deals', [LocalDealController::class, 'index']);

    // Subscription plans — public listing for the Pricing page
    Route::get('/subscription-plans', [SubscriptionController::class, 'publicPlans']);

    // Blog / guides — public SEO content
    Route::get('/blog', [BlogPostController::class, 'index']);
    Route::get('/blog/{slug}', [BlogPostController::class, 'show']);

    // Checkout locations — aggregated states/cities from seller delivery zones
    Route::get('/checkout-locations', [DeliveryAreaController::class, 'getCheckoutLocations']);

    //Order Tracking
    Route::get('/track/{orderNumber}', [OrderTrackingController::class, 'track'])
        ->where('orderNumber', '[A-Za-z0-9\-]+');

    // --------------------
    // Public Routes
    // --------------------

    Route::get('/seller-documents/{sellerProfile}/{documentType}', [SellerController::class, 'downloadDocument'])
        ->middleware(['signed', 'throttle:10,1'])
        ->name('seller.documents.download');

    // Seller Routes (Public)
    Route::prefix('sellers')->group(function () {
        Route::get('/', [SellerController::class, 'index']);
        Route::get('/policies', [SellerController::class, 'checkoutPolicies']);
        // Delivery zones must be defined before the /{seller} wildcard
        Route::get('/{seller}/delivery-areas', [SellerController::class, 'deliveryAreasPublic']);
        Route::get('/{seller}', [SellerController::class, 'show']);
        Route::get('/{seller}/products', [SellerController::class, 'sellerProducts']);
        Route::get('/{seller}/reviews', [SellerController::class, 'sellerReviews']);
    });

    // Public Routes For Products
    Route::prefix('products')->group(function () {
        Route::get('/', [ProductController::class, 'indexPublic']);
        Route::get('/search/public', [ProductController::class, 'searchPublic']);
        Route::get('/category/{categoryId}', [ProductController::class, 'categoryProducts']);
        Route::get('/{slugOrId}', [ProductController::class, 'showPublic']);
    });

    // Categories
    Route::prefix('categories')->group(function () {
        Route::get('/', [CategoryController::class, 'index']);
        Route::get('/all', [CategoryController::class, 'all']);
        Route::get('/for-filter', [CategoryController::class, 'forFilter']);
        Route::get('/{category}/descendants', [CategoryController::class, 'descendants']);
        Route::get('/{category}', [CategoryController::class, 'show']);
    });

    // Reviews
    Route::prefix('reviews')->group(function () {
        Route::get('/products/{product}', [ProductReviewController::class, 'productReviews']);
        Route::get('/sellers/{slug}', [SellerReviewController::class, 'sellerReviews']);
    });

    //Google OAuth Routes
    Route::prefix('auth')->group(function () {
        // Step 1: verify token → login OR return temp token for role selection
        Route::post('/{provider}', [AuthController::class, 'handleSocialToken'])
            ->whereIn('provider', ['google', 'facebook', 'huawei']);

        // Step 2: complete registration (choose buyer/seller) using temp token abilities
        Route::post('/{provider}/complete', [AuthController::class, 'completeSocialRegistration'])
            ->whereIn('provider', ['google', 'facebook', 'huawei'])
            ->middleware(['auth:sanctum', 'abilities:social-pending']);
    });
    //Facebook OAuth Routes

    // --------------------
    // Authenticated Routes
    // --------------------
    Route::middleware(['auth:sanctum', 'account.not_pending_deletion'])->group(function () {

        // Dashboard — all admin routes require the admin role
        Route::prefix('admin')->middleware('role:admin')->group(function () {
            Route::get('/', [DashboardController::class, 'index']);
            Route::post('/{seller}/reject', [DashboardController::class, 'adminReject']);
            Route::get('/sellers', [DashboardController::class, 'getSellers']);
            Route::get('/stats', [DashboardController::class, 'stats']);
            Route::get('/sales-report', [DashboardController::class, 'salesReport']);
            Route::get('/top-sellers', [DashboardController::class, 'topSellers']);
            Route::get('/user-registrations', [DashboardController::class, 'userRegistrationsOverTime']);
            Route::get('/order-status-summary', [DashboardController::class, 'orderStatusSummary']);
            Route::get('/monthly-revenue', [DashboardController::class, 'monthlyRevenueTrend']);
            Route::get('/recent-orders', [DashboardController::class, 'recentOrders']);
            Route::get('/commission-summary', [DashboardController::class, 'commissionSummary']);
            Route::get('/revenue/export', [RevenueExportController::class, 'adminExport']);
            Route::get('/categories', [CategoryController::class, 'indexAdmin'])->middleware('role:admin');
            Route::post('/categories', [CategoryController::class, 'store'])->middleware('role:admin');
            Route::get('/categories/{category}', [CategoryController::class, 'showAdmin'])->middleware('role:admin');
            Route::put('/categories/{id}', [CategoryController::class, 'update'])->middleware('role:admin');
            Route::delete('/categories/{category}', [CategoryController::class, 'destroy'])->middleware('role:admin');
            Route::get('/users-by-role', [DashboardController::class, 'usersCountByRole']);
            Route::get('/recent-users', [DashboardController::class, 'recentUsers']);
            Route::get('/active-inactive-users', [DashboardController::class, 'activeInactiveUsers']);
            Route::get('/revenue-breakdown', [DashboardController::class, 'revenueBreakdown']);
            Route::get('/financial-report',  [DashboardController::class, 'financialReport']);

            // Admin newsletter + campaigns
            Route::prefix('newsletter')->middleware('role:admin')->group(function () {
                Route::get('/subscribers', [NewsletterController::class, 'subscribers']);
                Route::get('/campaigns', [NewsletterController::class, 'campaigns']);
                Route::post('/campaigns', [NewsletterController::class, 'createCampaign']);
                Route::put('/campaigns/{id}', [NewsletterController::class, 'updateCampaign']);
                Route::post('/campaigns/{id}/send', [NewsletterController::class, 'sendCampaign']);
                Route::get('/campaigns/{id}/preview', [NewsletterController::class, 'previewCampaign']);
            });

            // Blog management
            Route::prefix('blog')->group(function () {
                Route::get('/', [BlogPostController::class, 'adminIndex']);
                Route::post('/', [BlogPostController::class, 'store']);
                Route::put('/{post}', [BlogPostController::class, 'update']);
                Route::delete('/{post}', [BlogPostController::class, 'destroy']);
                Route::post('/{post}/publish', [BlogPostController::class, 'publish']);
                Route::post('/{post}/archive', [BlogPostController::class, 'archive']);
            });

            // Commission Rules (admin CRUD)
            // Announcement management (admin only)
            Route::prefix('announcements')->middleware('role:admin')->group(function () {
                Route::get('/', [AnnouncementController::class, 'adminIndex']);
                Route::post('/', [AnnouncementController::class, 'store']);
                Route::put('/{id}', [AnnouncementController::class, 'update']);
                Route::delete('/{id}', [AnnouncementController::class, 'destroy']);
                Route::patch('/{id}/toggle', [AnnouncementController::class, 'toggle']);
            });

            // Commission Rules (admin CRUD)
            Route::prefix('commission-rules')->group(function () {
                Route::get('/', [CommissionRuleController::class, 'index']);
                Route::post('/', [CommissionRuleController::class, 'store']);
                Route::put('/{id}', [CommissionRuleController::class, 'update']);
                Route::delete('/{id}', [CommissionRuleController::class, 'destroy']);
            });

            Route::get('/user-growth', [DashboardController::class, 'userGrowthLast30Days']);
            Route::get('/seller-sales-summary', [DashboardController::class, 'sellerSalesSummary']);
            Route::get('/seller-top-products', [DashboardController::class, 'sellerTopProducts']);
            Route::get('/seller-recent-orders', [DashboardController::class, 'sellerRecentOrders']);

            // ── Admin Seller Management ─────────────────────────────────────────
            Route::prefix('sellers')->group(function () {
                // List all sellers (paginated, filterable by status/search)
                Route::get('/', [DashboardController::class, 'getSellers']);
            });

            Route::prefix('seller')->group(function () {
                // Verification queue
                Route::get('/verification-review', [SellerController::class, 'getSellersForVerificationReview']);
                Route::get('/pending-verification', [SellerController::class, 'getPendingVerification']);
                Route::get('/sellers-with-documents', [SellerController::class, 'getSellersWithDocuments']);

                // ── Verified Seller List & Export ──────────────────────────
                Route::get('/verified-list', [SellerController::class, 'getVerifiedSellerList']);
                Route::get('/verified-list/export', [SellerController::class, 'exportVerifiedSellers']);

                // Full detail view (profile + documents + history)
                Route::get('/{id}/detail', [SellerController::class, 'getSellerDetail']);

                // Documents & status reads
                Route::get('/{id}/documents', [SellerController::class, 'getSellerDocuments']);
                Route::get('/{id}/status', [SellerController::class, 'getSellerStatus']);
                Route::get('/{id}/verification-status', [SellerController::class, 'getSellerStatus']);

                // Verification actions
                Route::post('/{id}/verify', [SellerController::class, 'verifySeller']);
                Route::post('/{id}/reject', [SellerController::class, 'rejectVerification']);
                Route::put('/{id}/verification-status', [SellerController::class, 'updateVerificationStatus']);

                // Store status management
                Route::put('/{id}/status', [SellerController::class, 'updateStatus']);
                Route::put('/{id}/approve', [SellerController::class, 'sellerApprove']);
                Route::post('/{id}/suspend', [SellerController::class, 'suspendSeller']);
                Route::post('/{id}/reactivate', [SellerController::class, 'reactivateSeller']);
                // NRC verification + quick status toggle
                Route::patch('/{id}/nrc', [SellerController::class, 'updateSellerNrc']);
                Route::post('/{id}/verify-nrc', [SellerController::class, 'verifyNrc']);
                Route::patch('/{id}/set-status', [SellerController::class, 'setSellerStatus']);
            });

            // ── Admin Reports / Support Tickets ─────────────────────────────
            Route::prefix('reports')->group(function () {
                Route::get('/', [ReportController::class, 'adminIndex']);
                Route::get('/{ticket_id}', [ReportController::class, 'adminShow']);
                Route::patch('/{ticket_id}', [ReportController::class, 'adminUpdate']);
                Route::post('/{ticket_id}/comments', [ReportController::class, 'adminComment']);
            });

            Route::prefix('/business-types')->middleware('role:admin')->group(function () {
                Route::get('/', [BusinessTypeController::class, 'adminIndex']);
                Route::post('/', [BusinessTypeController::class, 'store']);
                Route::put('/{id}', [BusinessTypeController::class, 'update']);
                Route::patch('/{id}/toggle', [BusinessTypeController::class, 'toggleStatus']);
                Route::delete('/{id}', [BusinessTypeController::class, 'destroy']);
            });


            //Review management by admin
            Route::prefix('reviews')->group(function () {
                Route::get('/', [ProductReviewController::class, 'index']);
                Route::get('/pending', [ProductReviewController::class, 'pendingReviews']);
                Route::post('/{review}/approve', [ProductReviewController::class, 'approve']);
                Route::post('/{review}/reject', [ProductReviewController::class, 'reject']);
                Route::put('/{review}/status', [ProductReviewController::class, 'updateStatus']);
                Route::delete('/{review}', [ProductReviewController::class, 'destroy']);
            });

            Route::prefix('seller-reviews')->group(function () {
                Route::get('/', [SellerReviewController::class, 'adminIndex']);
                Route::get('/pending', [SellerReviewController::class, 'pendingReviews']);
                Route::post('/{review}/approve', [SellerReviewController::class, 'approve']);
                Route::post('/{review}/reject', [SellerReviewController::class, 'reject']);
                Route::put('/{review}/status', [SellerReviewController::class, 'updateStatus']);
                Route::delete('/{review}', [SellerReviewController::class, 'destroy']);
            });


            //Product management by admin
            Route::prefix('products')->group(function () {
                Route::get('/', [ProductController::class, 'adminIndex']);
                Route::get('/{id}/edit', [ProductController::class, 'getProductForEdit'])
                    ->whereNumber('id');
                Route::get('/{id}', [ProductController::class, 'adminShow'])
                    ->whereNumber('id');
                Route::put('/{slugOrId}', [ProductController::class, 'update']);
                Route::post('/{product}/upload-image', [ProductController::class, 'uploadImageToProduct'])
                    ->whereNumber('product');
                Route::post('/{id}/approve', [ProductController::class, 'approve'])
                    ->whereNumber('id');
                Route::post('/{id}/reject', [ProductController::class, 'reject'])
                    ->whereNumber('id');
                Route::patch('/{id}/toggle-status', [ProductController::class, 'toggleStatus'])
                    ->whereNumber('id');
                Route::patch('/{id}/toggle-featured', [ProductController::class, 'toggleFeatured'])
                    ->whereNumber('id');
                Route::delete('/{product}', [ProductController::class, 'destroy'])
                    ->whereNumber('product');
            });

            Route::prefix('contact-messages')->group(function () {
                Route::get('/', [ContactMessageController::class, 'index']);
                Route::get('/{id}', [ContactMessageController::class, 'show']);
                Route::put('/{id}/read', [ContactMessageController::class, 'markAsRead']);
                Route::delete('/{id}', [ContactMessageController::class, 'destroy']);
            });

            // ── Admin: platform delivery fee management ────────────────────────
            Route::prefix('delivery-fees')->middleware('role:admin')->group(function () {
                Route::get('/', [DashboardController::class, 'adminListDeliveryFees']);
                Route::get('/pending', [DashboardController::class, 'adminPendingDeliveryFees']);
            });

            Route::prefix('deliveries')->middleware('role:admin')->group(function () {
                Route::post('/{id}/collect-fee', [DashboardController::class, 'adminCollectDeliveryFee']);
                Route::patch('/{id}/confirm-fee', [DashboardController::class, 'adminConfirmDeliveryFee']);
                Route::patch('/{id}/platform-fee', [DashboardController::class, 'adminAdjustPlatformDeliveryFee']);
            });

            // ── Admin: COD commission invoice management ───────────────────────
            Route::prefix('cod-invoices')->middleware('role:admin')->group(function () {
                Route::get('/', [DashboardController::class, 'adminListCodInvoices']);
                Route::post('/{id}/confirm-payment', [DashboardController::class, 'adminConfirmCodPayment']);
                Route::post('/{id}/waive', [DashboardController::class, 'adminWaiveCodInvoice']);
            });

            Route::prefix('payout-requests')->middleware('role:admin')->group(function () {
                Route::get('/', [WalletController::class, 'adminPayoutRequests']);
                Route::patch('/{payout}/status', [WalletController::class, 'updatePayoutRequest']);
            });

            // Admin referral stats
            Route::middleware('role:admin')->group(function () {
                Route::get('/referrals', [ReferralController::class, 'adminIndex']);
            });

            // Payment method settings (admin toggle per method)
            Route::prefix('payment-settings')->group(function () {
                Route::get('/', [PaymentSettingController::class, 'adminIndex']);
                Route::patch('/{method}', [PaymentSettingController::class, 'adminToggle']);
                Route::put('/', [PaymentSettingController::class, 'adminBulkUpdate']);
            });

            Route::prefix('subscriptions')->group(function () {
                Route::get('/', [SubscriptionController::class, 'adminIndex']);
                Route::put('/{userId}', [SubscriptionController::class, 'adminAssign']);
                Route::post('/requests/{subscriptionId}/approve', [SubscriptionController::class, 'adminApproveRequest']);
                Route::post('/requests/{subscriptionId}/reject', [SubscriptionController::class, 'adminRejectRequest']);
                Route::get('/plans', [SubscriptionController::class, 'adminPlans']);
                Route::put('/plans/{id}', [SubscriptionController::class, 'adminUpdatePlan']);
            });
        });

        Route::prefix('seller')->middleware('role:seller|admin')->group(function () {
            Route::get('/subscriptions', [SubscriptionController::class, 'history']);

            // Logo & Banner endpoints (outside onboarding)
            Route::post('/logo', [SellerController::class, 'updateLogo']);
            Route::delete('/logo', [SellerController::class, 'removeLogo']);
            Route::post('/banner', [SellerController::class, 'updateBanner']);
            Route::delete('/banner', [SellerController::class, 'removeBanner']);

            Route::post('/init-profile', [SellerController::class, 'initProfile']);

            Route::prefix('onboarding')->group(function () {
                // Onboarding Status
                Route::get('/status', [SellerController::class, 'getOnboardingStatus']);
                Route::get('/check-status', [SellerController::class, 'checkProfileStatus']);

                // Onboarding Steps
                // Store logo and banner upload endpoints
                Route::post('/storeLogo', [SellerController::class, 'uploadStoreLogo']);
                Route::post('/storeBanner', [SellerController::class, 'uploadStoreBanner']);

                // Basic store info save endpoint
                Route::post('/store-basic', [SellerController::class, 'updateStoreBasic']);
                //Business save endpoint
                Route::post('/business-details', [SellerController::class, 'updateBusinessDetails']);
                // Address save endpoint
                Route::post('/address', [SellerController::class, 'updateAddress']);
                // Document upload endpoint
                Route::post('/documents', [SellerController::class, 'uploadDocument']);
                // Document completion endpoint
                Route::post('/mark-documents-complete', [SellerController::class, 'markDocumentsComplete']);

                Route::post('/step/{step}', [SellerController::class, 'saveStep']);

                // Get current onboarding data
                Route::get('/data', [SellerController::class, 'getOnboardingData']);

                // Final submission endpoint
                Route::post('/submit', [SellerController::class, 'submitOnboarding']);
                // 3-step flow: quick-complete after store-basic (no address/docs required)
                Route::post('/quick-complete', [SellerController::class, 'quickCompleteOnboarding']);
                Route::post('/upload-document', [SellerController::class, 'uploadDocument']);
            });

            // Document Upload & Management
            Route::get('/document-requirements', [SellerController::class, 'getDocumentRequirements']);
            Route::get('/documents', [SellerController::class, 'getUploadedDocuments']);
            Route::delete('/documents/{documentId}', [SellerController::class, 'deleteDocument']);

            // Complete Onboarding
            Route::post('/complete-onboarding', [SellerController::class, 'completeOnboardingWithDocuments']);

            // Verification Status
            Route::get('/verification-status', [SellerController::class, 'getVerificationStatus']);
            Route::get('/verification-history', [SellerController::class, 'getVerificationHistory']);

            // Seller Dashboard
            Route::get('/my-store', [SellerController::class, 'myStore']);
            Route::get('/dashboard', [SellerController::class, 'dashboard']);
            Route::get('/recent-orders', [SellerController::class, 'recentOrders']);
            // Customer management is available on every seller plan.
            Route::get('/customers/export', [SellerController::class, 'exportCustomers']);
            Route::get('/customers', [SellerController::class, 'customers']);

            // Analytics — Pro & Enterprise only
            Route::middleware('plan.feature:analytics_enabled')->group(function () {
                Route::get('/sales-summary',       [SellerController::class, 'salesSummary']);
                Route::get('/top-products',        [SellerController::class, 'topProducts']);
                Route::get('/performance-metrics', [SellerController::class, 'performanceMetrics']);
                Route::get('/delivery-stats',      [SellerController::class, 'deliveryStats']);
                Route::get('/revenue/seller-export', [RevenueExportController::class, 'sellerExport']);
                Route::get('/financial-report',      [RevenueExportController::class, 'sellerExport']);
            });

            Route::put('/my-store/update', [SellerController::class, 'updateMyStore']);

            //Product
            Route::prefix('products')->group(function () {

                // Seller Product Management
                Route::post('/', [ProductController::class, 'store'])
                    ->middleware(['role:seller', 'plan.product_limit']);
                Route::get('/', [ProductController::class, 'myProducts']);

                // Bulk Import — Enterprise & Pro only
                Route::middleware('plan.feature:bulk_import_enabled')->group(function () {
                    Route::post('/bulk-import', [BulkImportController::class, 'store']);
                    Route::get('/bulk-import/template', [BulkImportController::class, 'template']);
                });

                Route::get('/{id}/edit', [ProductController::class, 'getProductForEdit']);
                Route::put('/{slugOrId}', [ProductController::class, 'update']);
                Route::delete('/{product}', [ProductController::class, 'destroy']);
                Route::get('/search', [ProductController::class, 'search']);

                Route::get('/{product}/options', [ProductOptionController::class, 'index']);
                Route::post('/{product}/options', [ProductOptionController::class, 'store']);
                Route::delete('/{product}/options', [ProductOptionController::class, 'destroyAll']);
                
                Route::get('/{product}/variants', [ProductVariantController::class, 'index']);
                Route::post('/{product}/variants/generate', [ProductVariantController::class, 'generate']);
                Route::post('/{product}/variants',[ProductVariantController::class, 'store']);
                Route::put('/{product}/variants/{variant}', [ProductVariantController::class, 'update']);
                Route::delete('/{product}/variants/{variant}', [ProductVariantController::class, 'destroy']);
                Route::patch('/{product}/variants/{variant}/toggle', [ProductVariantController::class, 'toggle']);

                // ── Wholesale Tiers ────────────────────────────────────────────────────
                // POST  /sync  must be registered BEFORE /{tier} to avoid Laravel
                // treating "sync" as a tier ID on the destroy route.
                Route::get('/{product}/wholesale-tiers',            [WholesaleTierController::class, 'index']);
                Route::post('/{product}/wholesale-tiers/sync',      [WholesaleTierController::class, 'sync']);
                Route::post('/{product}/wholesale-tiers',           [WholesaleTierController::class, 'store']);
                Route::put('/{product}/wholesale-tiers/{tier}',     [WholesaleTierController::class, 'update']);
                Route::delete('/{product}/wholesale-tiers/{tier}',  [WholesaleTierController::class, 'destroy']);

                // Image Management
                Route::post('/upload-image', [ProductController::class, 'uploadImage'])
                    ->middleware(['role:seller', 'throttle:30,1']);
                Route::post('/{product}/upload-image', [ProductController::class, 'uploadImageToProduct'])
                    ->middleware('throttle:30,1');
                Route::delete('/{product}/images/{imageIndex}', [ProductController::class, 'deleteImage']);
                Route::post('/{product}/set-primary-image/{imageIndex}', [ProductController::class, 'setPrimaryImage']);
                Route::post('/{id}/apply-discount', [ProductController::class, 'applyProductDiscount']);
                Route::post('/{id}/remove-discount', [ProductController::class, 'removeDiscount']);
                Route::get('/{id}/discounts', [ProductController::class, 'productDiscounts']);
                Route::get('/reviews', [ProductReviewController::class, 'sellerReviews']);
            });

            Route::prefix('discounts')->group(function () {
                Route::get('/', [DiscountController::class, 'index']);
                Route::post('/', [DiscountController::class, 'store']);
                Route::get('/{discount}', [DiscountController::class, 'show']);
                Route::put('/{discount}', [DiscountController::class, 'update']);
                Route::delete('/{discount}', [DiscountController::class, 'destroy']);
                Route::post('/validate', [DiscountController::class, 'validateDiscount']);
                Route::get('/product/{productId}', [DiscountController::class, 'getProductDiscounts']);
                Route::match(['put', 'patch'], '/{discount}/toggle-status', [DiscountController::class, 'toggleStatus']);
            });

            // Seller coupon management (buyer-entered codes at checkout)
            Route::prefix('coupons')->group(function () {
                Route::get('/', [CouponController::class, 'index']);
                Route::post('/', [CouponController::class, 'store']);
                Route::get('/{coupon}', [CouponController::class, 'show']);
                Route::put('/{coupon}', [CouponController::class, 'update']);
                Route::delete('/{coupon}', [CouponController::class, 'destroy']);
                Route::patch('/{coupon}/toggle-status', [CouponController::class, 'toggleStatus']);
            });

            //Delivery management
            Route::prefix('delivery')->group(function () {
                // Order delivery method selection
                Route::get('/{order}/platform-fee-quote', [DeliveryController::class, 'platformFeeQuote']);
                Route::post('/{order}/delivery-method', [DeliveryController::class, 'chooseDeliveryMethod']);
            });

            // Delivery Areas
            Route::prefix('delivery-areas')->group(function () {
                Route::get('/', [DeliveryAreaController::class, 'index']);
                Route::post('/', [DeliveryAreaController::class, 'store']);
                Route::post('/sync', [DeliveryAreaController::class, 'sync']);
                Route::get('/location-options', [DeliveryAreaController::class, 'getLocationOptions']);
                Route::post('/check-shipping-fee', [DeliveryAreaController::class, 'checkShippingFee']);
                Route::put('/{id}', [DeliveryAreaController::class, 'update']);
                Route::delete('/{id}', [DeliveryAreaController::class, 'destroy']);
            });

            //Seller Wallet
            Route::get('/wallet', [WalletController::class, 'sellerSummary']);
            Route::post('/wallet/withdrawal-requests', [WalletController::class, 'createPayoutRequest']);
            Route::get('/wallet/withdrawal-requests', [WalletController::class, 'sellerPayoutRequests']);
            Route::prefix('cod-invoices')->group(function () {
                Route::get('/', [WalletController::class, 'sellerCodInvoices']);
                Route::post('/{invoice}/submit-payment', [WalletController::class, 'submitCodPayment']);
            });


            // Settings routes
            Route::prefix('settings')->group(function () {
                Route::get('/', [SellerController::class, 'getSettings']);
                Route::put('/', [SellerController::class, 'updateSettings']);
                Route::get('/store-stats', [SellerController::class, 'getStoreStats']);
            });

            Route::prefix('subscription')->group(function () {
                Route::get('/plans', [SubscriptionController::class, 'plans']);
                Route::get('/history', [SubscriptionController::class, 'history']);
                Route::get('/', [SubscriptionController::class, 'current']);
                Route::post('/payment-session', [SubscriptionController::class, 'initiatePayment']);
                Route::post('/payment-session/verify', [SubscriptionController::class, 'verifyPayment'])->middleware('throttle:30,1');
                Route::post('/upgrade',[SubscriptionController::class, 'upgrade']);
            });

            // Business hours
            Route::put('/business-hours', [SellerController::class, 'updateBusinessHours']);

            // Store policies
            Route::put('/policies', [SellerController::class, 'updatePolicies']);
        });

        Route::prefix('buyer')->middleware('role:buyer')->group(function () {

            // ✅ Product reviews – buyers can submit (rate limited: 3/hour)
            Route::prefix('reviews')->group(function () {
                Route::prefix('product')->group(function () {
                    Route::post('/{product}', [ProductReviewController::class, 'store'])
                        ->middleware('throttle:reviews');
                    Route::put('/{review}', [ProductReviewController::class, 'update']);
                    Route::delete('/{review}', [ProductReviewController::class, 'destroy']);
                });
            });

            // ✅ Seller reviews – buyers can submit
            Route::prefix('seller-reviews')->group(function () {
                Route::post('/{seller}', [SellerReviewController::class, 'store']);
                Route::put('/{review}', [SellerReviewController::class, 'update']);
                Route::delete('/{review}', [SellerReviewController::class, 'destroy']);
            });

            // ✅ Wishlist management
            Route::prefix('wishlist')->group(function () {
                Route::get('/', [WishlistController::class, 'index']);
                Route::post('/', [WishlistController::class, 'store']);
                Route::get('/count', [WishlistController::class, 'count']);
                Route::get('/check/{productId}', [WishlistController::class, 'check']);
                Route::delete('/{productId}', [WishlistController::class, 'destroy']);
            });

            // Buyer Cart Management
            Route::prefix('cart')->group(function () {
                Route::get('/', [CartController::class, 'index']);
                Route::post('/', [CartController::class, 'store']);
                Route::get('/recommendations', [CartController::class, 'recommendations']);
                Route::put('/{id}', [CartController::class, 'update']);
                Route::delete('/{id}', [CartController::class, 'destroy']);
                Route::post('/clear', [CartController::class, 'clear']);
                Route::get('/count', [CartController::class, 'count']);
            });

            // Buyer coupon validation at checkout
            Route::prefix('coupons')->group(function () {
                Route::post('/validate', [CouponController::class, 'validate']);
            });
        });

        // Notification preferences (all auth users)
        Route::put('/notification-preferences', [UserController::class, 'updateNotificationPreferences']);

        // ── Mobile push tokens (Expo) ───────────────────────────────────────
        Route::post('/push-tokens', [PushTokenController::class, 'store']);
        Route::delete('/push-tokens/{token}', [PushTokenController::class, 'destroy'])
            ->where('token', '.*');
        Route::post('/device-tokens', [PushTokenController::class, 'store']);
        Route::delete('/device-tokens/{token}', [PushTokenController::class, 'destroy'])
            ->where('token', '.*');
        Route::post('/notifications/push-tokens', [PushTokenController::class, 'store']);
        Route::delete('/notifications/push-tokens/{token}', [PushTokenController::class, 'destroy'])
            ->where('token', '.*');

        // ── In-app notifications (Laravel DB notifications) ───────────────
        Route::prefix('notifications')->group(function () {
            Route::get('/', [NotificationController::class, 'index']);
            Route::post('/{id}/read', [NotificationController::class, 'markRead']);
            Route::post('/read-all', [NotificationController::class, 'markAllRead']);
            Route::delete('/{id}', [NotificationController::class, 'destroy']);
            Route::delete('/', [NotificationController::class, 'destroyAll']);
        });

        // Business Types
        Route::group(['prefix' => 'business-types'], function () {
            Route::get('/', [BusinessTypeController::class, 'index']);
            Route::get('/{slug}', [BusinessTypeController::class, 'show']);
        });

        // Delivery Management
        Route::prefix('deliveries')->group(function () {
            Route::get('/', [DeliveryController::class, 'index']);
            Route::get('/{delivery}/tracking', [DeliveryController::class, 'getTrackingUpdates']);
            Route::post('/{delivery}/status', [DeliveryController::class, 'updateStatus']);
            Route::post('/{delivery}/proof', [DeliveryController::class, 'uploadDeliveryProof']);
            Route::post('/{delivery}/assign-courier', [DeliveryController::class, 'assignCourier']);
            Route::patch('/{id}/submit-fee', [DashboardController::class, 'sellerSubmitDeliveryFee']);
        });

        // ✅ SELLER MANAGEMENT ROUTES (Admin + Seller)
        Route::prefix('sellers')->group(function () {

            // Admin only routes
            Route::middleware('role:admin|seller')->group(function () {
                Route::put('/{seller}', [SellerController::class, 'update']);
                Route::delete('/{seller}', [SellerController::class, 'destroy']);
            });

            // Seller reviews (buyers can review sellers)
            Route::post('/{seller:store_slug}/reviews', [SellerReviewController::class, 'store'])->middleware('role:buyer|admin');
            Route::get('/my-reviews', [SellerReviewController::class, 'myReviews'])->middleware('role:buyer|admin');
            Route::put('/{review}', [SellerReviewController::class, 'update'])->middleware('role:buyer|admin');
            Route::delete('/{review}', [SellerReviewController::class, 'destroy'])->middleware('role:buyer|admin');
        });

        // Users
        Route::prefix('users')->group(function () {
            Route::get('/', [UserController::class, 'index'])->middleware('role:admin');

            // ── Static routes must come before /{user} wildcard ──────────────
            // Profile (authenticated user — no {user} param needed)
            Route::put('/newsletter/preferences', [NewsletterController::class, 'updatePreferences']);

            Route::prefix('profile')->group(function () {
                Route::get('/', [UserController::class, 'showProfile']);
                Route::put('/', [UserController::class, 'updateProfile']);
                Route::post('/email-change', [UserController::class, 'requestEmailChange'])->middleware('throttle:5,1');
                Route::post('/email-change/confirm', [UserController::class, 'confirmEmailChange'])->middleware('throttle:10,1');
                Route::put('/password', [UserController::class, 'changePassword']);
                Route::delete('/', [UserController::class, 'destroyProfile']);
                Route::post('/cancel-deletion', [UserController::class, 'cancelAccountDeletion']);
                Route::post('/photo', [UserController::class, 'uploadProfilePhoto']);
                Route::delete('/photo', [UserController::class, 'deleteProfilePhoto']);
                Route::post('/identity', [UserController::class, 'uploadIdentityDocument']);
            });

            // Roles list
            Route::get('/roles/list', [UserController::class, 'getRoles'])->middleware('role:admin');

            // ── Wildcard routes last ──────────────────────────────────────────
            Route::get('/{user}', [UserController::class, 'show']);
            Route::put('/{user}', [UserController::class, 'update']);
            Route::delete('/{user}', [UserController::class, 'destroy'])->middleware('role:admin');
            Route::post('/{user}/assign-roles', [UserController::class, 'assignRoles'])->middleware('role:admin');
        });

        // Reviews
        Route::prefix('reviews')->group(function () {
            Route::get('/my-reviews', [ProductReviewController::class, 'myReviews']);

            Route::middleware('role:admin')->group(function () {
                Route::post('/{review}/approve', [ProductReviewController::class, 'approve']);
                Route::post('/{review}/reject', [ProductReviewController::class, 'reject']);
                Route::put('/{review}/status', [ProductReviewController::class, 'updateStatus']);
                Route::delete('/{review}', [ProductReviewController::class, 'destroy']);
            });
        });

        // Categories
        Route::prefix('categories')->group(function () {
            Route::post('/', [CategoryController::class, 'store'])->middleware('role:admin');
            Route::put('/{id}', [CategoryController::class, 'update'])->middleware('role:admin');
            Route::delete('/{category}', [CategoryController::class, 'destroy'])->middleware('role:admin');
        });

        // Orders
        Route::prefix('orders')->group(function () {
            Route::get('/', [OrderController::class, 'index']);
            // Static paths MUST come BEFORE /{order} wildcard
            Route::get('/checkout-fees', [OrderController::class, 'checkoutFees'])->middleware('role:buyer|admin');
            Route::post('/request-otp', [OrderController::class, 'requestOtp'])
                ->middleware(['role:buyer|admin', 'buyer.email.verified']);
            Route::post('/verify-otp', [OrderController::class, 'verifyOtp'])
                ->middleware(['role:buyer|admin', 'buyer.email.verified']);
            Route::post('/', [OrderController::class, 'store'])
                ->middleware(['role:buyer|admin', 'buyer.email.verified', 'throttle:checkout']);
            Route::get('/{order}', [OrderController::class, 'show']);
            Route::post('/{order}/cancel', [OrderController::class, 'cancel']);
            Route::patch('/{order}/payment', [OrderController::class, 'updatePayment'])
                ->middleware('role:admin');

            // Seller order management
            Route::middleware('role:seller|admin')->group(function () {
                Route::post('/{order}/confirm', [OrderController::class, 'confirm']);
                Route::post('/{order}/process', [OrderController::class, 'process']);
                Route::post('/{order}/ship', [OrderController::class, 'ship']);
            });

            // Buyer order management
            Route::middleware('role:buyer|admin')->group(function () {
                Route::post('/{order}/confirm-delivery', [OrderController::class, 'confirmDelivery']);
            });
        });

        // In api.php
        Route::prefix('wishlist')->middleware('auth:sanctum')->group(function () {
            Route::get('/', [WishlistController::class, 'index']);
            Route::post('/', [WishlistController::class, 'store']);
            Route::get('/count', [WishlistController::class, 'count']);
            Route::get('/check/{productId}', [WishlistController::class, 'check']);
            Route::delete('/{productId}', [WishlistController::class, 'destroy']);
        });

        // Follow routes
        Route::prefix('follow')->middleware(['auth:sanctum', 'throttle:follows'])->group(function () {
            Route::post('/seller/{seller}', [FollowController::class, 'followSeller']);
            Route::delete('/seller/{seller}', [FollowController::class, 'unfollowSeller']);
            Route::post('/seller/{seller}/toggle', [FollowController::class, 'toggleFollow']);
            Route::get('/seller/{seller}/status', [FollowController::class, 'checkFollowStatus']);
            Route::get('/my-sellers', [FollowController::class, 'getFollowedSellers']);
            Route::get('/seller/{seller}/followers', [FollowController::class, 'getSellerFollowers']);
        });

        // Reports — authenticated user
        Route::prefix('reports')->group(function () {
            Route::get('/',                    [ReportController::class, 'index']);
            Route::get('/{ticket_id}',         [ReportController::class, 'show']);
            Route::post('/{ticket_id}/comments', [ReportController::class, 'addComment']);
        });

        // ── Platform messaging (buyer ↔ seller, contextual threads) ───────────
        Route::prefix('conversations')->middleware('role:buyer|seller')->group(function () {
            Route::get('/', [ConversationController::class, 'index']);
            Route::post('/', [ConversationController::class, 'store'])->middleware('throttle:30,1');
            Route::get('/{id}', [ConversationController::class, 'show'])->whereNumber('id');
            Route::get('/{id}/messages', [ConversationController::class, 'messages'])->whereNumber('id');
            Route::post('/{id}/messages', [ConversationController::class, 'sendMessage'])
                ->whereNumber('id')
                ->middleware('throttle:60,1');
            Route::post('/{id}/typing', [ConversationController::class, 'typing'])
                ->whereNumber('id')
                ->middleware('throttle:120,1');
            Route::patch('/{id}/read', [ConversationController::class, 'markRead'])->whereNumber('id');
            Route::patch('/{id}/close', [ConversationController::class, 'close'])->whereNumber('id');
        });

        Route::get('/realtime/config', [RealtimeController::class, 'config'])
            ->middleware('role:buyer|seller');

        // ── RFQ (Request For Quotation) ────────────────────────────────────────
        Route::prefix('rfq')->group(function () {

            // ── Buyer/admin read route ─────────────────────────────────────
            Route::get('/sent', [RfqController::class, 'listSent'])->middleware('role:buyer|admin');

            // ── Buyer-only routes ──────────────────────────────────────────
            Route::middleware('role:buyer')->group(function () {
                Route::post('/',                             [RfqController::class, 'create'])->middleware('throttle:10,1');
                Route::patch('/{id}/close',                  [RfqController::class, 'close']);
                Route::patch('/{id}/cancel',                 [RfqController::class, 'cancel']);
                Route::patch('/{rfqId}/quotes/{quoteId}/accept', [RfqController::class, 'acceptQuote']);
                Route::patch('/{rfqId}/quotes/{quoteId}/reject', [RfqController::class, 'rejectQuote']);
            });

            // ── Seller/admin read route ────────────────────────────────────
            Route::get('/received', [RfqController::class, 'listReceived'])->middleware('role:seller|admin');

            // ── Seller-only routes ─────────────────────────────────────────
            Route::middleware('role:seller')->group(function () {
                Route::post('/{id}/quotes',                  [RfqController::class, 'submitQuote'])->middleware('throttle:30,1');
            });

            // ── Both buyer and seller — controller enforces per-record auth ─
            Route::get('/{id}',                              [RfqController::class, 'show']);
        });

        // Payments
        Route::prefix('payments')->group(function () {
            Route::post('/initiate', [PaymentController::class, 'initiate']);
            Route::post('/verify', [PaymentController::class, 'verify'])->middleware('throttle:30,1');
            Route::get('/history', [PaymentController::class, 'history']);
        });

        // User referral link (auth required)
        Route::get('/referral/my-link', [ReferralController::class, 'myLink']);
    });

    // --------------------
    // Public: Payment methods (no auth required - checkout page reads this)
    // --------------------
    Route::get('/payment-methods', [PaymentSettingController::class, 'publicIndex']);

    // --------------------
    // Webhooks (no auth)
    // --------------------
    Route::prefix('webhooks')->group(function () {
        Route::post('/myanpay',    [PaymentController::class, 'handleMyanPayWebhook']);
        Route::post('/mmqr',    [PaymentController::class, 'handleMMQRWebhook']);
        Route::post('/kbzpay',  [PaymentController::class, 'handleKBZPayWebhook']);
        Route::post('/wavepay', [PaymentController::class, 'handleWavePayWebhook']);
    });

    // --------------------
    // Fallback
    // --------------------
    Route::fallback(function () {
        return response()->json([
            'success' => false,
            'message' => 'API endpoint not found'
        ], 404);
    });

    Route::get('/sentry-test', function () {
        throw new Exception('Pyonea Production Test');
    });
});
