<?php

declare(strict_types=1);

// Run in a process of its own, after the constant of an API request was defined: `$root` is the package root.

use Pollora\Portcullis\Adapter\In\WordPress\PasswordlessLogin;
use Pollora\Portcullis\Adapter\Out\WebAuthn\LibraryPasskeyVerifier;
use Pollora\Portcullis\Adapter\Out\WordPress\EnvironmentTwoFactorSettings;
use Pollora\Portcullis\Adapter\Out\WordPress\FilteredSecondFactorMethods;
use Pollora\Portcullis\Adapter\Out\WordPress\KeyedCodeHasher;
use Pollora\Portcullis\Adapter\Out\WordPress\SodiumSecretCipher;
use Pollora\Portcullis\Adapter\Out\WordPress\WordPressHookRegistrar;
use Pollora\Portcullis\Adapter\Out\WordPress\WordPressRecoveryCodeHasher;
use Pollora\Portcullis\Application\Service\AnonymousPasskeyChallenges;
use Pollora\Portcullis\Application\Service\DeriveSubjects;
use Pollora\Portcullis\Application\Service\EmailCodes;
use Pollora\Portcullis\Application\Service\ResolveTwoFactorPolicy;
use Pollora\Portcullis\Application\Service\SecondFactorRequirement;
use Pollora\Portcullis\Application\Service\SignInWithoutPassword;
use Pollora\Portcullis\Application\Service\VerifySecondFactor;
use Pollora\Portcullis\Tests\Support\FakePasskeyLoginToken;
use Pollora\Portcullis\Tests\Support\FixedPasskeyRelyingParty;
use Pollora\Portcullis\Tests\Support\FrozenClock;
use Pollora\Portcullis\Tests\Support\InMemoryAnonymousChallengeStore;
use Pollora\Portcullis\Tests\Support\InMemoryAttemptStore;
use Pollora\Portcullis\Tests\Support\InMemorySecondFactorStore;
use Pollora\Portcullis\Tests\Support\RecordingMailbox;
use Pollora\Portcullis\Tests\Support\RecordingSecondFactorEvents;
use Pollora\Portcullis\Tests\Support\SwitchablePasswordlessSetting;

require __DIR__.'/login-fakes.php';

$_ENV['PORTCULLIS_2FA'] = 'true';
$_POST[PasswordlessLogin::FIELD] = '{}';
$_SERVER['REQUEST_METHOD'] = 'POST';
$GLOBALS['pagenow'] = 'wp-login.php';
$secret = str_repeat('s', 40);
$clock = new FrozenClock(1_000_000);
$factors = new InMemorySecondFactorStore;
$hooks = new WordPressHookRegistrar;
$verify = new VerifySecondFactor($factors, new SodiumSecretCipher($secret), new WordPressRecoveryCodeHasher, new InMemoryAttemptStore, new DeriveSubjects($secret), $clock, new RecordingSecondFactorEvents, new EmailCodes($factors, new KeyedCodeHasher($secret), new RecordingMailbox, $clock), new FilteredSecondFactorMethods($hooks));
$signIn = new SignInWithoutPassword($factors, $factors, new LibraryPasskeyVerifier, new AnonymousPasskeyChallenges(new InMemoryAnonymousChallengeStore, $clock), $clock);
$requirement = new SecondFactorRequirement(new ResolveTwoFactorPolicy([new EnvironmentTwoFactorSettings]), $factors, $clock);
$login = new PasswordlessLogin($signIn, $verify, new FixedPasskeyRelyingParty, $requirement, new FakePasskeyLoginToken, new SwitchablePasswordlessSetting, $hooks, static function (): void {});

echo var_export($login->authenticate(null), true);
