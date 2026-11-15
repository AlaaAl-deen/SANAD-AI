<?php

namespace App\Modules\Notifications\Mail;

class VerificationEmail extends AuthenticationMail
{
    protected function subjectLine(): string
    {
        return 'Verify your email address';
    }

    protected function htmlView(): string
    {
        return 'notifications::mail.verification';
    }

    protected function textView(): string
    {
        return 'notifications::mail.text.verification';
    }
}
