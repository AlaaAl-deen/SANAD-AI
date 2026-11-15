<?php

namespace App\Modules\Notifications\Data;

enum AuthenticationEmailType: string
{
    case Verification = 'verification';
    case PasswordReset = 'password_reset';

    /**
     * The template key used in operational logs. Never the human subject.
     */
    public function template(): string
    {
        return $this->value;
    }
}
