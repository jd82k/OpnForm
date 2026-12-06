<?php

use App\Models\UserInvite;
use App\Service\License\LicenseService;

beforeEach(function () {
    config(['app.self_hosted' => true, 'cashier.key' => null, 'opnform.unlock_self_hosted' => true]);
    $this->user = $this->actingAsUser();
    $this->workspace = $this->createUserWorkspace($this->user);
});

it('unlocks the licensed self-hosted features but single sign-on when no license key is stored', function () {
    $license = app(LicenseService::class);

    expect($license->checkLicense()->isActive())->toBeTrue()
        ->and($license->hasAppFeature('custom_smtp'))->toBeTrue()
        ->and($license->hasAppFeature('custom_code'))->toBeTrue()
        ->and($license->hasAppFeature('branding.removal'))->toBeTrue()
        ->and($license->hasAppFeature('workspaces.multiple'))->toBeTrue()
        ->and($license->hasAppFeature('sso.saml'))->toBeFalse()
        ->and($license->hasFeature('sso'))->toBeFalse();
});

it('lets a workspace save its own email settings and invite more than the free seats', function () {
    $this->putJson(route('open.workspaces.save-email-settings', ['workspace' => $this->workspace]), [
        'host' => 'smtp.example.com',
        'port' => 587,
        'encryption' => 'tls',
        'username' => 'user@example.com',
        'password' => 'secret123',
        'sender_address' => 'noreply@example.com',
    ])->assertSuccessful();

    foreach (['first@example.com', 'second@example.com'] as $email) {
        UserInvite::create([
            'email' => $email,
            'role' => 'user',
            'workspace_id' => $this->workspace->id,
            'token' => 'test_token_' . md5($email) . str_repeat('a', 58),
            'status' => UserInvite::PENDING_STATUS,
            'valid_until' => now()->addDays(7),
        ]);
    }

    $this->postJson(route('open.workspaces.users.add', ['workspace' => $this->workspace]), [
        'email' => 'third@example.com',
        'role' => 'user',
    ])->assertSuccessful();
});

it('reports the unlocked license in the feature flags', function () {
    $this->getJson(route('content.feature-flags'))
        ->assertSuccessful()
        ->assertJsonPath('license.status', 'active')
        ->assertJsonPath('license.features.custom_smtp', true)
        ->assertJsonMissingPath('license.features.sso');
});
