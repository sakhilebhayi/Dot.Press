<?php

namespace App\Notifications;

use App\Services\Press\MailText;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * EA-4 E-05: the password reset mail, sent by the queue worker instead of inside the request, so a slow or failing SMTP
 * server never turns "send me a reset link" into an error page. The link is built by the worker from APP_URL (never
 * from the request's Host header). Account mail: not subject to the email preferences.
 */
class QueuedResetPassword extends ResetPassword implements ShouldQueue
{
    use Queueable;

    /** @param  mixed  $notifiable */
    public function toMail($notifiable)
    {
        $mail = parent::toMail($notifiable);

        return $mail instanceof MailMessage
            ? $mail->salutation(MailText::line("Regards,  \n".MailText::plain((string) config('mail.brand', 'Dot.Press'), 60)))
            : $mail;
    }
}
