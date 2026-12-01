<?php

namespace App\Services\Press;

use App\Models\User;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\URL;
use Symfony\Component\Mime\Email;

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

    /**
     * Call last (after the action), so the line lands under the button. With the recipient and the category (mentions,
     * reviews, shares) it also adds the RFC 2369 / RFC 8058 headers (R3-11): List-Unsubscribe names a URL signed for this
     * person and category, and List-Unsubscribe-Post makes it one-click. Account and security mail never comes through
     * here, so it never carries them.
     */
    public static function optional(MailMessage $mail, ?object $notifiable = null, ?string $category = null): MailMessage
    {
        if (! app('router')->has('profile.show')) {
            return $mail;
        }

        if ($notifiable instanceof User && $category !== null && isset(User::EMAIL_CATEGORIES[$category]) && app('router')->has('press.email.unsubscribe')) {
            $url = URL::signedRoute('press.email.unsubscribe', ['user' => $notifiable->id, 'category' => $category]);
            $mail->withSymfonyMessage(function (Email $message) use ($url): void {
                $message->getHeaders()->addTextHeader('List-Unsubscribe', '<'.$url.'>');
                $message->getHeaders()->addTextHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
            });
        }

        return $mail->line('You can choose which of these emails you get on [your profile]('.route('profile.show').'#email-preferences).');
    }
}
