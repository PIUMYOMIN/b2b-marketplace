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
                ->view('emails.email-change-confirmation', [
                    'userName' => $this->userName,
                    'code' => $this->code,
                ]),
            'transactional'
        );
    }
}
