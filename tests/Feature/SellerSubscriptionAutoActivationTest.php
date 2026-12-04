<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\SubscriptionController;
use App\Models\PaymentSetting;
use App\Models\SellerSubscription;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Notifications\SubscriptionApproved;
use App\Notifications\SubscriptionAutoActivated;
use App\Notifications\SubscriptionRequestSubmitted;
use App\Services\SellerProductLimitService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class SellerSubscriptionAutoActivationTest extends TestCase
{
    use RefreshDatabase;

    public function test_confirmed_payment_activates_plan_and_notifies_seller_and_admin(): void
    {
        Notification::fake();

        [$seller, $admin, $basic, $professional, $payment] = $this->createPaidUpgradeScenario('paid', true);

        $response = $this->upgrade($seller, $professional, $payment);

        $response->assertOk()
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.plan.slug', 'professional');

        $active = SellerSubscription::where('user_id', $seller->id)
            ->where('status', 'active')
            ->sole();
        $this->assertSame($professional->id, $active->plan_id);
        $this->assertDatabaseHas('seller_subscriptions', [
            'user_id' => $seller->id,
            'plan_id' => $basic->id,
            'status' => 'cancelled',
        ]);
        $this->assertDatabaseCount('seller_subscriptions', 2);

        Notification::assertSentTo($seller, SubscriptionApproved::class);
        Notification::assertSentTo($admin, SubscriptionAutoActivated::class);
        Notification::assertNotSentTo($admin, SubscriptionRequestSubmitted::class);

        $retryResponse = $this->upgrade($seller, $professional, $payment, $payment->gateway_reference);
        $retryResponse->assertOk()->assertJsonPath('data.status', 'active');
        $this->assertDatabaseCount('seller_subscriptions', 2);
        Notification::assertSentToTimes($seller, SubscriptionApproved::class, 1);
        Notification::assertSentToTimes($admin, SubscriptionAutoActivated::class, 1);
    }

    public function test_paid_payment_cannot_be_reused_after_its_subscription_expires(): void
    {
        Notification::fake();

        [$seller, $admin, , $professional, $payment] = $this->createPaidUpgradeScenario('paid');

        $this->upgrade($seller, $professional, $payment)
            ->assertOk();

        SellerSubscription::where('user_id', $seller->id)
            ->where('plan_id', $professional->id)
            ->where('status', 'active')
            ->update(['status' => 'expired']);
        SellerSubscription::create([
            'user_id' => $seller->id,
            'plan_id' => $professional->id,
            'status' => 'pending_payment',
            'starts_at' => today(),
            'amount_paid_mmk' => 50000,
            'payment_reference' => $payment->order_id,
            'payment_method' => $payment->payment_method,
        ]);

        $response = $this->upgrade($seller, $professional, $payment, $payment->gateway_reference);

        $response->assertStatus(409)
            ->assertJsonPath('error', 'payment_already_used');
        $this->assertDatabaseCount('seller_subscriptions', 3);
        $this->assertDatabaseHas('seller_subscriptions', [
            'user_id' => $seller->id,
            'plan_id' => $professional->id,
            'status' => 'expired',
        ]);
        $this->assertDatabaseHas('seller_subscriptions', [
            'user_id' => $seller->id,
            'plan_id' => $professional->id,
            'status' => 'pending_payment',
        ]);
        Notification::assertSentToTimes($seller, SubscriptionApproved::class, 1);
        Notification::assertSentToTimes($admin, SubscriptionAutoActivated::class, 1);
    }

    public function test_unconfirmed_payment_does_not_activate_paid_plan(): void
    {
        Notification::fake();

        [$seller, $admin, $basic, $professional, $payment] = $this->createPaidUpgradeScenario('pending');

        $response = $this->upgrade($seller, $professional, $payment);

        $response->assertUnprocessable()
            ->assertJsonPath('error', 'payment_not_confirmed');
        $this->assertDatabaseHas('seller_subscriptions', [
            'user_id' => $seller->id,
            'plan_id' => $basic->id,
            'status' => 'active',
        ]);
        $this->assertDatabaseMissing('seller_subscriptions', [
            'user_id' => $seller->id,
            'plan_id' => $professional->id,
            'status' => 'active',
        ]);
        Notification::assertNothingSent();
    }

    private function createPaidUpgradeScenario(string $paymentStatus, bool $withPendingRequest = false): array
    {
        $seller = $this->createUser('seller', 'seller@example.test');
        $admin = $this->createUser('admin', 'admin@example.test');
        $basic = $this->createPlan('basic', 'Basic', 0, 40);
        $professional = $this->createPlan('professional', 'Professional', 50000, 100);

        SellerSubscription::create([
            'user_id' => $seller->id,
            'plan_id' => $basic->id,
            'status' => 'active',
            'starts_at' => today(),
            'amount_paid_mmk' => 0,
        ]);

        PaymentSetting::create([
            'method' => 'mmqr',
            'enabled' => true,
            'label' => 'MMQR',
        ]);

        $payment = SubscriptionPayment::create([
            'user_id' => $seller->id,
            'plan_id' => $professional->id,
            'order_id' => 'SUB-TEST-1001',
            'gateway_reference' => 'GW-TEST-1001',
            'amount_mmk' => 50000,
            'payment_method' => 'mmqr',
            'status' => $paymentStatus,
        ]);

        if ($withPendingRequest) {
            SellerSubscription::create([
                'user_id' => $seller->id,
                'plan_id' => $professional->id,
                'status' => 'pending_payment',
                'starts_at' => today(),
                'amount_paid_mmk' => 50000,
                'payment_reference' => $payment->order_id,
                'payment_method' => $payment->payment_method,
            ]);
        }

        return [$seller, $admin, $basic, $professional, $payment];
    }

    private function createUser(string $type, string $email): User
    {
        return User::create([
            'name' => ucfirst($type),
            'user_id' => "{$type}-test-user",
            'email' => $email,
            'password' => 'test-password',
            'type' => $type,
        ]);
    }

    private function createPlan(string $slug, string $name, int $price, int $productLimit): SubscriptionPlan
    {
        return SubscriptionPlan::create([
            'slug' => $slug,
            'name' => $name,
            'price_mmk' => $price,
            'product_limit' => $productLimit,
            'is_active' => true,
        ]);
    }

    private function upgrade(
        User $seller,
        SubscriptionPlan $plan,
        SubscriptionPayment $payment,
        ?string $reference = null,
    ): TestResponse
    {
        $request = Request::create('/api/v1/seller/subscription/upgrade', 'POST', [
            'plan_slug' => $plan->slug,
            'payment_reference' => $reference ?? $payment->order_id,
            'payment_method' => $payment->payment_method,
        ]);
        $request->setUserResolver(static fn () => $seller);

        $response = (new SubscriptionController(new SellerProductLimitService()))->upgrade($request);

        return $this->createTestResponse($response);
    }
}
