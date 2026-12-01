@component('mail::message')
{{-- The team name is typed by a member and the mail theme renders Markdown: MailText::plain makes it arrive as text (EA-1 X-07),
     already escaped, so the line goes out through MailText::line rather than being escaped a second time (R3-02). --}}
{{ \App\Services\Press\MailText::line(__('You have been invited to join :team on :product.', ['team' => \App\Services\Press\MailText::plain($invitation->team->name, 120), 'product' => \App\Services\Press\MailText::plain((string) config('mail.brand', 'Dot.Press'), 60)])) }}

@if (Laravel\Fortify\Features::enabled(Laravel\Fortify\Features::registration()))
{{ __('If you do not have an account, you may create one by clicking the button below. After creating an account, you may click the invitation acceptance button in this email to accept the team invitation:') }}

@component('mail::button', ['url' => route('register')])
{{ __('Create Account') }}
@endcomponent

{{ __('If you already have an account, you may accept this invitation by clicking the button below:') }}

@else
{{ __('You may accept this invitation by clicking the button below:') }}
@endif


@component('mail::button', ['url' => $acceptUrl])
{{ __('Accept Invitation') }}
@endcomponent

{{ __('If you did not expect to receive an invitation to this team, you may discard this email.') }}
@endcomponent
