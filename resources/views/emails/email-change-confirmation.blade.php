{{-- resources/views/emails/email-change-confirmation.blade.php --}}
@extends('emails.layout')

@section('content')
<p class="greeting">Confirm your new email address</p>
<p class="text">
    Hi {{ $userName }}, use the verification code below to confirm that this email address should be associated with your Pyonea account.
</p>

<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin: 20px 0;">
    <tr>
        <td align="center" style="background: #f0fdf4; border: 2px dashed #10b981; border-radius: 14px; padding: 24px;">
            <p style="color: #6b7280; font-size: 12px; font-weight: 600; letter-spacing: 1px; margin: 0 0 10px; text-transform: uppercase;">
                Your verification code
            </p>
            <p style="color: #059669; font-family: 'Courier New', Courier, monospace; font-size: 36px; font-weight: 800; letter-spacing: 8px; margin: 0;">
                {{ $code }}
            </p>
            <p style="color: #9ca3af; font-size: 12px; margin: 8px 0 0;">
                Expires in 15 minutes
            </p>
        </td>
    </tr>
</table>

<div class="warning-box">
    <p><strong>Never share this code.</strong> Pyonea staff will never ask for it.</p>
</div>

<p class="text">
    If you did not request this change, you can ignore this email. Your current email address will stay active unless you confirm the change.
</p>
@endsection
