<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\User;
use App\Notifications\Channels\ExpoPushChannel;
use App\Notifications\NewOrderForAdmin;
use App\Services\AdminNotificationDispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class NewOrderForAdminNotificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_order_notification_uses_admin_channels_and_route(): void
    {
        $buyer = new User(['name' => 'Buyer Example']);
        $order = new Order([
            'order_number' => 'ORD-1001',
            'buyer_id' => 42,
            'total_amount' => 125000,
            'payment_method' => 'cash_on_delivery',
            'payment_status' => 'pending',
        ]);
        $order->id = 1001;
        $order->setRelation('buyer', $buyer);

        $notification = new NewOrderForAdmin($order);
        $admin = new User(['email' => 'admin@example.test']);
        $data = $notification->toArray($admin);
        $push = $notification->toExpoPush($admin);

        $this->assertSame(
            ['database', 'mail', ExpoPushChannel::class],
            $notification->via($admin)
        );
        $this->assertSame('new_order', $data['type']);
        $this->assertSame('/admin/dashboard?tab=orders', $data['url']);
        $this->assertSame('Buyer Example', $data['buyer_name']);
        $this->assertSame('admin', $push['channelId']);
        $this->assertSame('/admin/dashboard?tab=orders', $push['data']['url']);
    }

    public function test_dispatcher_notifies_admins_by_type_or_role_once(): void
    {
        Notification::fake();

        $typedAdmin = $this->createUser('admin', 'typed-admin@example.test');
        $roleAdmin = $this->createUser('seller', 'role-admin@example.test');
        $nonAdmin = $this->createUser('seller', 'seller@example.test');
        $adminRole = Role::findOrCreate('admin', 'sanctum');
        $typedAdmin->assignRole($adminRole);
        $roleAdmin->assignRole($adminRole);

        $order = new Order([
            'order_number' => 'ORD-1002',
            'buyer_id' => 42,
            'total_amount' => 80000,
        ]);
        $order->id = 1002;

        app(AdminNotificationDispatcher::class)->notifyAdmins(
            new NewOrderForAdmin($order),
            'Admin new-order notification failed for test order.'
        );

        Notification::assertSentToTimes($typedAdmin, NewOrderForAdmin::class, 1);
        Notification::assertSentToTimes($roleAdmin, NewOrderForAdmin::class, 1);
        Notification::assertNotSentTo($nonAdmin, NewOrderForAdmin::class);
    }

    private function createUser(string $type, string $email): User
    {
        return User::create([
            'name' => ucfirst($type),
            'user_id' => str_replace(['@', '.'], '-', $email),
            'email' => $email,
            'password' => 'test-password',
            'type' => $type,
        ]);
    }
}
