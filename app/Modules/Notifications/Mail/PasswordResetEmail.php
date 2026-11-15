<?php

namespace App\Modules\Notifications\Mail;

class PasswordResetEmail extends AuthenticationMail
{
    protected function subjectLine(): string
    {
        return 'Reset your password';
    }

    protected function htmlView(): string
    {
        return 'notifications::mail.password-reset';
    }

    protected function textView(): string
    {
        return 'notifications::mail.text.password-reset';
    }
}
