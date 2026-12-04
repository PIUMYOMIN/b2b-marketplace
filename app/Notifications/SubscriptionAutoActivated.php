<?php

namespace App\Notifications;

use App\Models\SellerSubscription;
use App\Notifications\Concerns\SendsExpoPush;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class SubscriptionAutoActivated extends Notification
{
    use SendsExpoPush;

    public function __construct(public SellerSubscription $subscription) {}

    public function via($notifiable): array
    {
        $channels = ['database'];

        if (! empty($notifiable->email)) {
            $channels[] = 'mail';
        }

        return array_merge($channels, $this->mobilePushChannels($this->pushNotificationsEnabled($notifiable)));
    }

    public function toMail($notifiable): MailMessage
    {
        $seller = $this->subscription->user;
        $plan = $this->subscription->plan;
        $sellerName = $seller?->sellerProfile?->store_name ?? $seller?->name ?? 'A seller';
        $dashboard = rtrim(config('app.frontend_url'), '/') . '/admin/dashboard?tab=subscriptions';

        return (new MailMessage)
            ->subject("Subscription activated - {$plan?->name}")
            ->greeting('Seller Subscription Activated')
            ->line("{$sellerName}'s {$plan?->name} plan was activated automatically after payment confirmation.")
            ->line('Seller email: ' . ($seller?->email ?? 'Not provided'))
            ->line('Amount: ' . number_format((float) $this->subscription->amount_paid_mmk) . ' MMK')
            ->line('Payment method: ' . ($this->subscription->payment_method ?: 'Not provided'))
            ->line('Payment reference: ' . ($this->subscription->payment_reference ?: 'Not provided'))
            ->action('View Subscriptions', $dashboard);
    }

    public function toArray($notifiable): array
    {
        $seller = $this->subscription->user;
        $plan = $this->subscription->plan;
        $sellerName = $seller?->sellerProfile?->store_name ?? $seller?->name ?? 'A seller';
        $message = "{$sellerName}'s {$plan?->name} plan was activated automatically after payment confirmation.";

        return [
            'type' => 'subscription_activated',
            'subscription_id' => $this->subscription->id,
            'seller_id' => $this->subscription->user_id,
            'seller_name' => $sellerName,
            'plan_name' => $plan?->name,
            'amount_mmk' => $this->subscription->amount_paid_mmk,
            'payment_reference' => $this->subscription->payment_reference,
            'payment_method' => $this->subscription->payment_method,
            'url' => '/admin/dashboard?tab=subscriptions',
            'message' => $message,
        ];
    }

    public function toExpoPush($notifiable): array
    {
        $seller = $this->subscription->user;
        $planName = $this->subscription->plan?->name ?? 'a plan';
        $sellerName = $seller?->sellerProfile?->store_name ?? $seller?->name ?? 'A seller';
        $body = "{$sellerName}'s {$planName} plan was activated after payment confirmation.";

        return $this->expoPushPayload(
            'Subscription Activated',
            $body,
            'admin',
            [
                'type' => 'subscription_activated',
                'subscription_id' => (string) $this->subscription->id,
                'seller_id' => (string) $this->subscription->user_id,
                'plan_name' => (string) $planName,
                'message' => $body,
                'url' => '/admin/dashboard?tab=subscriptions',
            ],
        );
    }
}
