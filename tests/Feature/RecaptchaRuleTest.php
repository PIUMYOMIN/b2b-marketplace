<?php

namespace Tests\Feature;

use App\Rules\Recaptcha;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class RecaptchaRuleTest extends TestCase
{
    public function test_connection_timeout_returns_validation_error_instead_of_server_error(): void
    {
        $this->app['env'] = 'production';
        config()->set('services.recaptcha.secret_key', 'test-secret');

        Http::fake(function () {
            throw new ConnectionException('cURL error 28: Operation timed out');
        });

        $failure = null;
        $rule = new Recaptcha;
        $rule->validate('recaptcha_token', 'test-token', function (string $message) use (&$failure) {
            $failure = $message;
        });

        $this->assertSame(
            'The reCAPTCHA service is temporarily unavailable. Please try again.',
            $failure
        );
    }

    public function test_successful_response_passes_validation(): void
    {
        $this->app['env'] = 'production';
        config()->set('services.recaptcha.secret_key', 'test-secret');

        Http::fake([
            'https://www.google.com/recaptcha/api/siteverify' => Http::response([
                'success' => true,
                'score' => 0.9,
            ]),
        ]);

        $failure = null;
        $rule = new Recaptcha;
        $rule->validate('recaptcha_token', 'test-token', function (string $message) use (&$failure) {
            $failure = $message;
        });

        $this->assertNull($failure);
    }
}
