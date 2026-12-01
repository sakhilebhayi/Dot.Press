<?php

namespace App\Services\Press;

use Illuminate\Notifications\Messages\MailMessage;

/**
 * EA-4: the frame of every Press notification mail. The sign-off names the product from config, never APP_NAME (E-07);
 * an optional mail ends by saying where that kind of mail is switched off (E-03).
 */
final class PressMail
{
    public static function message(): MailMessage
    {
        return (new MailMessage)->salutation(MailText::line("Regards,  \n".MailText::plain((string) config('mail.brand', 'Dot.Press'), 60)));
    }

    /** Call last (after the action), so the line lands under the button. */
    public static function optional(MailMessage $mail): MailMessage
    {
        if (! app('router')->has('profile.show')) {
            return $mail;
        }

        return $mail->line('You can choose which of these emails you get on [your profile]('.route('profile.show').'#email-preferences).');
    }
}
