<?php

namespace App\Notifications;

use App\Models\Order;
use App\Notifications\Channels\ExpoPushChannel;
use App\Notifications\Concerns\SendsExpoPush;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class NewOrderForAdmin extends Notification
{
    use SendsExpoPush;

    public function __construct(public Order $order) {}

    public function via($notifiable): array
    {
        $channels = ['database'];

        if (!empty($notifiable->email)) {
            $channels[] = 'mail';
        }

        return array_merge($channels, $this->mobilePushChannels(true));
    }

    public function toMail($notifiable): MailMessage
    {
        $dashboard = rtrim((string) config('app.frontend_url', 'https://pyonea.com'), '/')
            . '/admin/dashboard?tab=orders';

        return (new MailMessage)
            ->subject("New Order Created - #{$this->order->order_number}")
            ->greeting('A new order has been placed')
            ->line("**Order:** #{$this->order->order_number}")
            ->line('**Buyer:** ' . $this->buyerName())
            ->line('**Order total:** ' . number_format((float) $this->order->total_amount) . ' MMK')
            ->line('**Payment method:** ' . str_replace('_', ' ', $this->order->payment_method ?? 'N/A'))
            ->line('**Payment status:** ' . ucfirst($this->order->payment_status ?? 'pending'))
            ->action('View Orders', $dashboard);
    }

    public function toArray($notifiable): array
    {
        $buyerName = $this->buyerName();
        $message = "New order #{$this->order->order_number} from {$buyerName}.";

        return [
            'type' => 'new_order',
            'order_id' => $this->order->id,
            'order_number' => $this->order->order_number,
            'buyer_name' => $buyerName,
            'total_amount' => (float) $this->order->total_amount,
            'payment_status' => $this->order->payment_status,
            'url' => '/admin/dashboard?tab=orders',
            'message' => $message,
        ];
    }

    public function toExpoPush($notifiable): array
    {
        $body = "Order #{$this->order->order_number} from {$this->buyerName()} - "
            . number_format((float) $this->order->total_amount) . ' MMK';

        return $this->expoPushPayload(
            'New Order',
            $body,
            'admin',
            [
                'type' => 'new_order',
                'order_id' => (string) $this->order->id,
                'order_number' => $this->order->order_number,
                'buyer_name' => $this->buyerName(),
                'url' => '/admin/dashboard?tab=orders',
                'message' => $body,
            ],
        );
    }

    private function buyerName(): string
    {
        return $this->order->buyer?->name ?? "Buyer #{$this->order->buyer_id}";
    }
}
