<?php

namespace App\Notifications;

use App\Support\MailIdentity;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class VerifyEmailChange extends Notification
{
    use Queueable;

    public function __construct(
        private readonly string $userName,
        public readonly string $code,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return MailIdentity::applyToMailMessage(
            (new MailMessage)
                ->subject('Confirm your new Pyonea email address')
                ->greeting('Hello '.$this->userName.',')
                ->line('Use this verification code to confirm your new email address:')
                ->line($this->code)
                ->line('This code expires in 15 minutes. If you did not request this change, you can ignore this email.'),
            'transactional'
        );
    }
}
