<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\URL;

class CustomerAccessMail extends Notification
{
    public function __construct(private ?string $token = null) {}

    public function via(object $notifiable): array { return ['mail']; }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)->mailer(config('commerce.mailer'))->greeting('Здравствуйте!');
        if ($this->token !== null) {
            // Fragments never reach HTTP access logs or Referer headers.
            $url = url('/reset-password').'#'.http_build_query(['token' => $this->token, 'email' => $notifiable->email]);
            return $mail->subject('Восстановление доступа — Алтех')
                ->line('Получен запрос на смену пароля вашего аккаунта.')
                ->action('Задать новый пароль', $url)
                ->line('Ссылка действует 30 минут. Если вы не запрашивали смену пароля, ничего делать не нужно.');
        }
        $url = URL::temporarySignedRoute('customer.verify', now()->addMinutes(60), [
            'id' => $notifiable->id, 'hash' => sha1($notifiable->email),
        ]);
        return $mail->subject('Подтвердите email — Алтех')
            ->action('Подтвердить email', $url)->line('Ссылка действует 60 минут.');
    }
}
