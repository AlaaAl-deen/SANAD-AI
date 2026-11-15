@extends('notifications::mail.layout')

@section('title', 'Verify your email address')

@section('heading', 'Verify your email address')

@section('content')
    <p style="margin:0 0 16px 0;">Use the button below to verify your email address.</p>

    <table role="presentation" cellpadding="0" cellspacing="0" style="margin:0 0 16px 0;">
        <tr>
            <td style="border-radius:6px;background-color:#1d4ed8;">
                <a href="{{ $actionUrl }}" style="display:inline-block;padding:12px 22px;font-family:Arial,Helvetica,sans-serif;font-size:15px;font-weight:bold;color:#ffffff;text-decoration:none;border-radius:6px;">Verify email address</a>
            </td>
        </tr>
    </table>

    <p style="margin:0 0 8px 0;font-size:13px;color:#4b5563;">If the button does not work, copy and paste this address into your browser:</p>

    <p style="margin:0 0 16px 0;font-size:13px;word-break:break-all;color:#1d4ed8;">{{ $actionUrl }}</p>

    <p style="margin:0;font-size:13px;color:#4b5563;">If you did not request this message, no action is required.</p>
@endsection
