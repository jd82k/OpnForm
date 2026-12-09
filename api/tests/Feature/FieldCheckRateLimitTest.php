<?php

use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\RateLimiter;

function fieldCheckLimit(string $method, string $name, array $headers)
{
    $request = Request::create('/fixture', $method, server: ['REMOTE_ADDR' => '172.18.0.4']);
    foreach ($headers as $header => $value) {
        $request->headers->set($header, $value);
    }
    $route = (new Route($method, '/fixture', fn () => null))->name($name);
    $request->setRouteResolver(fn () => $route);

    return RateLimiter::limiter('internal-api')($request);
}

it('gives checks of named fields of a form a bucket of their own', function () {
    $limit = fieldCheckLimit('POST', 'forms.answer', ['Precognition' => 'true', 'Precognition-Validate-Only' => 'name,email']);
    expect($limit->maxAttempts)->toBe(600)->and($limit->key)->toBe('field-check:|172.18.0.4');
});

it('keeps the ordinary bucket for submissions, whole-form checks and other routes', function ($method, $name, $headers) {
    $limit = fieldCheckLimit($method, $name, $headers);
    expect($limit->maxAttempts)->toBe(100)->and($limit->key)->toBe('|172.18.0.4');
})->with([
    'a submission' => ['POST', 'forms.answer', []],
    'a check of the whole form' => ['POST', 'forms.answer', ['Precognition' => 'true']],
    'fields named without Precognition' => ['POST', 'forms.answer', ['Precognition-Validate-Only' => 'name']],
    'Precognition not exactly true' => ['POST', 'forms.answer', ['Precognition' => '1', 'Precognition-Validate-Only' => 'name']],
    'another route' => ['POST', 'forms.view', ['Precognition' => 'true', 'Precognition-Validate-Only' => 'name']],
    'a check of a captcha' => ['POST', 'forms.answer', ['Precognition' => 'true', 'Precognition-Validate-Only' => 'name,h-captcha-response']],
]);

it('counts the field checks of a real form in their own bucket', function () {
    // The production kernel, which throttles the API (as SsrReadRateLimitTest does)
    $previousEnv = $_ENV['APP_ENV'] ?? null;
    $_ENV['APP_ENV'] = 'production';
    try {
        app()->instance(\Illuminate\Contracts\Http\Kernel::class, new \App\Http\Kernel(app(), app('router')));
    } finally {
        if ($previousEnv === null) {
            unset($_ENV['APP_ENV']);
        } else {
            $_ENV['APP_ENV'] = $previousEnv;
        }
    }
    $this->withMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);

    $user = $this->createUser();
    $form = $this->createForm($user, $this->createUserWorkspace($user));
    $url = route('forms.answer', $form->slug);
    $fieldId = $form->properties[0]['id'];

    $this->withHeaders(['Precognition' => 'true', 'Precognition-Validate-Only' => $fieldId])
        ->postJson($url, [])->assertHeader('X-RateLimit-Limit', '600')->assertHeader('X-RateLimit-Remaining', '599');
    $this->withHeaders(['Precognition' => 'true', 'Precognition-Validate-Only' => $fieldId])
        ->postJson($url, [])->assertHeader('X-RateLimit-Remaining', '598');
    $this->flushHeaders()->postJson($url, [])->assertHeader('X-RateLimit-Limit', '100')->assertHeader('X-RateLimit-Remaining', '99');
});
