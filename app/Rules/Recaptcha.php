<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class Recaptcha implements ValidationRule
{
    /**
     * Run the validation rule.
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        // Skip Google web reCAPTCHA verification for trusted native app requests.
        // Mobile/Expo clients cannot generate domain-bound v3 web tokens.
        if (
            !app()->environment('production') ||
            request()->header('X-Pyonea-Client') === 'native'
        ) {
            return;
        }

        $secret = config('services.recaptcha.secret_key');
        if (!$secret) {
            Log::error('reCAPTCHA verification is not configured.');
            $fail('The reCAPTCHA service is temporarily unavailable. Please try again.');
            return;
        }

        try {
            $response = Http::asForm()
                ->connectTimeout(3)
                ->timeout(5)
                ->post('https://www.google.com/recaptcha/api/siteverify', [
                    'secret' => $secret,
                    'response' => $value,
                    'remoteip' => request()->ip(),
                ]);
        } catch (ConnectionException $exception) {
            Log::warning('reCAPTCHA verification could not reach Google.', [
                'error' => $exception->getMessage(),
            ]);
            $fail('The reCAPTCHA service is temporarily unavailable. Please try again.');
            return;
        }

        $body = $response->json();

        if (!($body['success'] ?? false)) {
            $fail('The reCAPTCHA verification failed. Please try again.');
            return;
        }

        // Optional: check score for reCAPTCHA v3
        if (isset($body['score']) && $body['score'] < 0.5) {
            $fail('Suspicious activity detected. Please try again.');
        }
    }
}
