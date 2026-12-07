<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Port\Out;

/**
 * What the second step of a sign-on exchanges with the browser.
 */
interface LoginStepPort
{
    /**
     * The token the browser sent back, `null` when it sent none.
     */
    public function token(): ?string;

    public function giveToken(string $token, int $expiresAt): void;

    public function takeTokenBack(): void;

    /**
     * The token of trust the browser holds for that account, `null` when it holds none.
     */
    public function trustedToken(int $userId): ?string;

    public function giveTrustedToken(int $userId, string $token, int $expiresAt): void;

    /**
     * Sends the browser elsewhere, on this site or an allowed host, and stops.
     */
    public function redirect(string $url): never;

    /**
     * Ends the response once a screen has been drawn.
     */
    public function stop(): never;
}
